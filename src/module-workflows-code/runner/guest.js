// This file is evaluated only within the new QuickJS context, before the merchant module.
// Nothing in the context is a callback into Node. Input and output cross as JSON strings.
(() => {
    'use strict';
    const parse = JSON.parse;
    const stringify = JSON.stringify;
    const isArray = Array.isArray;
    const isFinite = Number.isFinite;
    const asString = String;
    const logs = [];
    let length = 0;
    let overflow = false;

    const log = (...args) => {
        const line = args.map(value => typeof value === 'string' ? value : stringify(value)).join(' ');
        length += line.length + 1;
        if (length > 50000 || logs.length >= 100) {
            overflow = true;
            throw new RangeError();
        }
        logs.push(line);
    };
    Object.defineProperty(globalThis, 'console', { value: Object.freeze({ log }) });
    Object.defineProperty(Math, 'random', { value: undefined, configurable: false, writable: false });

    // Capture the implementation before the module runs. The wrapper never
    // concatenates an input value, error message or source into another script.
    return (module, json) => {
        if (typeof module.default !== 'function') {
            return 'export';
        }
        let output;
        try {
            output = module.default(parse(json));
        } catch {
            return overflow ? 'size' : 'runtime';
        }
        if (overflow) {
            return 'size';
        }
        if (!output || typeof output !== 'object' || isArray(output) || typeof output.then === 'function') {
            return 'output';
        }
        try {
            const result = stringify({ __proto__: null, output, logs }, (key, value) => {
                if (typeof value === 'number' && !isFinite(value)) {
                    throw new TypeError();
                }
                if (['bigint', 'function', 'undefined', 'symbol'].includes(typeof value)) {
                    throw new TypeError();
                }
                return value;
            });
            return result.length > 50000 ? 'size' : asString(result);
        } catch {
            return 'output';
        }
    };
})();
