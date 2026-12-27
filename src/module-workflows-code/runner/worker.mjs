// One request per process. Only this fixed launcher runs in Node.
import { readFileSync } from 'node:fs';
import { performance } from 'node:perf_hooks';
import variant from '@jitl/quickjs-wasmfile-release-sync';
import { DefaultIntrinsics, newQuickJSWASMModuleFromVariant } from 'quickjs-emscripten-core';

const deadline = performance.now() + 4500;
const bootstrap = readFileSync(new URL('./guest.js', import.meta.url), 'utf8');
const errors = new Set(['export', 'runtime', 'output', 'size']);

async function transform(request) {
    const { operation, source, input } = request;
    if (!['check', 'run'].includes(operation) || typeof source !== 'string'
        || !source.trim() || source.includes('\0') || Buffer.byteLength(source) > 50000) {
        return { error: 'source' };
    }
    const engine = await newQuickJSWASMModuleFromVariant(variant);
    const runtime = engine.newRuntime();
    runtime.setMemoryLimit(10 * 1024 * 1024);
    runtime.setMaxStackSize(384 * 1024);
    runtime.setInterruptHandler(() => performance.now() >= deadline);
    // No module loader, host handles, file API, timers or network API.
    const vm = runtime.newContext({ intrinsics: { ...DefaultIntrinsics, Date: false } });
    const handles = [];
    function take(result) {
        if (result.error) {
            result.error.dispose();
            return null;
        }
        handles.push(result.value);
        return result.value;
    }
    try {
        const check = operation === 'check';
        const invoke = take(vm.evalCode(bootstrap, 'setup.js', { type: 'global' }));
        if (!invoke) {
            return { error: 'unavailable' };
        }
        const module = take(vm.evalCode(source, 'workflow.mjs', { type: 'module', compileOnly: check }));
        if (!module) {
            return { error: check ? 'syntax' : 'runtime' };
        }
        if (check) {
            return { ok: true };
        }
        const data = vm.newString(JSON.stringify(input));
        handles.push(data);
        const result = take(vm.callFunction(invoke, vm.undefined, module, data));
        if (!result || vm.typeof(result) !== 'string') {
            return { error: 'runtime' };
        }
        const text = vm.getString(result);
        if (errors.has(text)) {
            return { error: text };
        }
        return Buffer.byteLength(text) <= 50000 ? JSON.parse(text) : { error: 'size' };
    } finally {
        for (const handle of handles.reverse()) {
            handle.dispose();
        }
        vm.dispose();
        runtime.dispose();
    }
}

async function main() {
    try {
        const payload = readFileSync(0);
        if (payload.length > 524288) {
            return { error: 'size' };
        }
        const result = await transform(JSON.parse(payload));
        return performance.now() >= deadline ? { error: 'timeout' } : result;
    } catch {
        return { error: 'runtime' };
    }
}

process.stdout.write(JSON.stringify(await main()));
