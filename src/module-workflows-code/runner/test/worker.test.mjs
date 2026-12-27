import { strict as assert } from 'node:assert';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const cwd = fileURLToPath(new URL('../', import.meta.url));

function request(source, input = {}, operation = 'run') {
    const result = spawnSync(process.execPath, [
        '--permission', '--allow-fs-read=' + cwd, '--no-addons', '--max-old-space-size=64', 'worker.mjs',
    ], {
        cwd, env: {}, input: JSON.stringify({ operation, source, input }),
        timeout: 7000, maxBuffer: 65536, encoding: 'utf8',
    });
    assert.equal(result.status, 0, String(result.error || result.stderr));
    assert.equal(result.stderr, '');
    return JSON.parse(result.stdout);
}

test('the syntax check compiles without calling the module or the function', () => {
    const source = 'throw new Error(); export default function main() { throw new Error(); }';
    assert.deepEqual(request(source, {}, 'check'), { ok: true });
    assert.deepEqual(request('export default (', {}, 'check'), { error: 'syntax' });
    assert.deepEqual(request('x'.repeat(50001)), { error: 'source' });
});

test('native types, unicode, quotes and template syntax cross as data', () => {
    const input = {
        rows: [{ qty: 1 }, { qty: 2 }],
        title: 'Winter "sale" {{ trigger.name }} ' + String.fromCharCode(10) + '🪴',
        open: false, due: null,
    };
    assert.deepEqual(request(
        'export default function main(input) { console.log("Rows", input.rows.length);'
        + ' return { ...input, units: input.rows.reduce((s, row) => s + row.qty, 0) }; }',
        input
    ), { output: { ...input, units: 3 }, logs: ['Rows 2'] });
});

test('no host, loader, clock, random or I/O interfaces are supplied to the function', () => {
    const result = request(
        'export default () => ({ available: [typeof Date, typeof Math.random, typeof performance,'
        + ' typeof setTimeout, typeof fetch, typeof process, typeof require, typeof WebAssembly] })'
    );
    assert.deepEqual(result.output.available, Array(8).fill('undefined'));
    assert.deepEqual(request('import x from "./helper.mjs"; export default () => ({ x });'), { error: 'runtime' });
});

test('nothing from an exception is sent back, even after logging', () => {
    assert.deepEqual(
        request('export default () => { console.log("discarded"); throw new Error("private input"); }'),
        { error: 'runtime' }
    );
    assert.deepEqual(request('export const total = 4'), { error: 'export' });
    for (const expression of ['3', '[]', 'null', '({ total: NaN })', '({ first: undefined })', 'Promise.resolve({})']) {
        assert.deepEqual(request('export default () => ' + expression), { error: 'output' });
    }
});

test('output and log share a byte budget and have a separate line limit', () => {
    assert.deepEqual(request('export default () => ({ msg: "é".repeat(25001) })'), { error: 'size' });
    assert.deepEqual(request('export default () => { console.log("a".repeat(30000));'
        + ' return { msg: "b".repeat(20000) }; }'), { error: 'size' });
    assert.deepEqual(request('export default () => { for (let i=0;i<101;i++) console.log(i); return {}; }'),
        { error: 'size' });
});

test('a guest allocation over the budget stops only this request', () => {
    assert.deepEqual(request('export default () => ({ bytes: new Uint8Array(12000000).length })'), { error: 'runtime' });
    assert.deepEqual(request('export default () => ({ ready: true })'), { output: { ready: true }, logs: [] });
});

test('the deadline interrupts a long computation', () => {
    assert.deepEqual(request('export default () => { let n = 0; while (true) n++; }'), { error: 'timeout' });
});
