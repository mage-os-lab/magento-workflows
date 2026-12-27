/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { availableInput, codeExample, codeProblems, inputs, nextName, results } from '../src/flow/code';
import { copySteps, misplacedInLoops, pasteSteps } from '../src/flow/flow';
import { fieldWith, references } from '../src/flow/references';
import { EMPTY_CATALOG, variablesFor, type Variable } from '../src/flow/variables';
import { outputSettings } from '../src/steps';
import type { StepNode } from '../src/types';
import { makeConfig, makeGraph } from './support';

const shop = makeConfig({
  actions: { 'flow.run_code': { label: 'Run Code', group: 'Flow' } },
  actionsMeta: [{ code: 'flow.run_code', label: 'Run Code', group: 'Flow', configForm: [], applicableEntities: [], outputFields: {} }],
});
const settings = {
  code: 'export default function main() { return { msg: "{{ steps.a.keep }}" }; }',
  inputs: '{"ref":"steps.a.amount"}',
  outputs: '{"msg":"string","tags":"string[]","packages":[{"sku":"string","qty":"integer"}]}',
};
const script: StepNode = { type: 'action', action: 'flow.run_code', config: settings, next: null };

describe('Run Code', () => {
  it('only treats chosen inputs as paths and only sends the result declaration to load fields', () => {
    expect(references(script)).toEqual(['steps.a.amount']);
    expect(fieldWith(script, 'steps.a.amount')).toBe('inputs');
    expect(outputSettings(script)).toEqual({ outputs: settings.outputs });
    const paths = ['secrets.foo', 'workflow.name', 'steps.first.total', 'trigger.items', 'trigger.other', 'item.name', 'loop.index', 'workflow.other'];
    expect(paths.filter((path) => availableInput({ path, secret: path === 'trigger.other' } as Variable))).toEqual(['workflow.name', 'steps.first.total', 'trigger.items']);
  });

  it('remaps the inputs of a copy without changing the source', () => {
    const g = makeGraph({ schema: 5, entry: 'a', steps: { a: { ...script, config: codeExample(true), next: 'b' }, b: script } }, shop);
    const clip = copySteps(g, ['a', 'b'], 'sales_order')!;
    const { graph, ids } = pasteSteps(g, clip, { source: 'b', handle: 'next' }, shop)!;
    const saved = graph.nodes.find((n) => n.id === ids[1])?.data.step;
    expect(saved?.config).toEqual({ ...settings, inputs: JSON.stringify({ ref: 'steps.' + ids[0] + '.amount' }) });
  });

  it('offers the value of a scalar list at each loop level before the server replies', () => {
    const graph = makeGraph({ schema: 5, entry: 'script', steps: {
      script: { ...script, next: 'outer' },
      outer: { type: 'foreach', list: 'steps.script.tags', body: 'inner', next: null },
      inner: { type: 'foreach', list: 'steps.script.tags', body: 'body', next: null },
      body: { type: 'stop' },
    } }, shop);
    const values = variablesFor(EMPTY_CATALOG, graph, 'body', shop, String);
    expect(values.filter((v) => ['item', 'loop.parent'].includes(v.path)).map((v) => [v.path, v.label]))
      .toEqual([['item', 'Current item'], ['loop.parent', 'Outer item']]);
  });

  it('offers typed lists and row columns while waiting for the server', () => {
    const graph = makeGraph({ schema: 5, entry: 'script', steps: {
      script: { ...script, next: 'loop' },
      loop: { type: 'foreach', list: 'steps.script.packages', body: 'body', next: null },
      body: { type: 'stop' },
    } }, shop);
    const values = variablesFor(EMPTY_CATALOG, graph, 'body', shop, (id) => id);
    expect(values.filter((v) => v.type === 'list').map((v) => v.path)).toEqual(['steps.script.tags', 'steps.script.packages']);
    expect(values.map((v) => v.path)).toEqual(expect.arrayContaining(['steps.script.msg', 'steps.script.console', 'item.sku', 'item.qty']));
    expect(misplacedInLoops(graph)).toEqual([]);
    const loop = makeGraph({ schema: 5, entry: 'loop', steps: { loop: { type: 'foreach', list: 'trigger.items', body: 'fn', next: null }, fn: script } }, shop);
    expect(misplacedInLoops(loop)).toEqual(['fn']);
  });

  it('validates names, input paths, result types, record bindings and UTF-8 byte limits', () => {
    for (const draft of [settings, codeExample(true), codeExample(false)]) expect(codeProblems(draft)).toEqual({});
    for (const inputs of ['null', '{"constructor":"workflow.id"}', '{"x":"secrets.foo"}', '{"x":""}', '{"a":1}', '{"1ref":"trigger.name"}']) {
      expect(codeProblems({ ...settings, inputs }).inputs).toBeTruthy();
    }
    for (const outputs of ['{}', '[]', '{"console":"string"}', '{"x":[]}', '{"x":"date"}', '{"items":[{"order_id":"integer"}]}', '{"x":[{"nested":"number[]"}]}']) {
      expect(codeProblems({ ...settings, outputs }).outputs).toBeTruthy();
    }
    expect(codeProblems({ ...settings, code: 'ä'.repeat(25001) }).code).toBeTruthy();
    expect(codeProblems({ ...settings, code: 'ä'.repeat(25000) })).toEqual({});
  });

  it('keeps damaged declarations available for repair and generates unique starter names', () => {
    expect(inputs('[{}]')).toBeNull();
    expect(results('{"x":[')).toBeNull();
    expect(results('{"x":"new-type"}')).toBeNull();
    expect(nextName([['column2', 'string'], ['column1', 'number']], 'column')).toBe('column3');
  });
});
