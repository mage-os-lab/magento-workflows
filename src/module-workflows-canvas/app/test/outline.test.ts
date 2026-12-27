/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { outline, type OutlineRow } from '../src/flow/outline';
import { withValues } from '../src/flow/useTesting';
import type { StepNode } from '../src/types';
import { makeGraph } from './support';

const run = (next: string | null = null): StepNode => ({ type: 'action', action: 'order.hold', config: {}, next });
const visited = (step_key: string, edge_taken: string | null = 'next', iteration: number | null = null) => ({ step_key, edge_taken, iteration });

/** "wait[If it happens: a | If it doesn’t happen in time: b] end" */
const text = (rows: OutlineRow<{ step_key: string }>[]): string =>
  rows.map((r) => `${r.isAfterwards ? 'then ' : ''}${r.step.step_key}${r.way ? `(${r.way})` : ''}${r.paths.length > 0 ? `[${r.paths.map((p) => `${p.label}: ${text(p.rows) || (p.isEnd ? 'end' : 'below')}`).join(' | ')}]` : ''}`).join(' ');

describe('the steps of a test', () => {
  it('keeps the first line of each order with the correct order', () => {
    const graph = makeGraph({
      schema: 5, entry: 'orders', steps: {
        orders: { type: 'foreach', list: 'trigger.orders', body: 'lines', next: 'end' },
        lines: { type: 'foreach', list: 'item.lines', body: 'line', next: null },
        line: run(), end: run(),
      },
    });
    const steps = [visited('orders'), visited('lines', 'next', 0), { ...visited('line', 'next', 0), parent_iteration: 0 },
      { ...visited('line', 'next', 1), parent_iteration: 0 }, visited('lines', 'next', 1),
      { ...visited('line', 'next', 0), parent_iteration: 1 }, visited('end')];
    const rows = outline(steps, graph);
    expect(text(rows)).toBe('orders[Item 1: lines[Item 1: line | Item 2: line] | Item 2: lines[Item 1: line]] end');
    expect(rows[0].paths[0].rows[0].paths[0].rows[0].step).toBe(steps[2]);
    expect(rows[0].paths[1].rows[0].paths[0].rows[0].step).toBe(steps[5]);
  });

  it('stand side by side when only one path happens, and the common rest comes after them', () => {
    const graph = makeGraph({
      schema: 5,
      entry: 'ask',
      steps: {
        ask: { type: 'approval', config: { title: 'Cancel?' }, on_approved: 'cancel', on_rejected: 'note', on_timeout: null },
        cancel: run('mail'), mail: run('end'), note: run('end'), end: run(),
      },
    });
    const steps = [visited('ask', null), visited('cancel'), visited('mail'), visited('end'), visited('note')];
    expect(text(outline(steps, graph))).toBe('ask[If approved: cancel mail | If rejected: note | If nobody decides in time: end] then end');
  });

  it('name the way a check took', () => {
    const graph = makeGraph({ schema: 5, entry: 'check', steps: { check: { type: 'branch', conditions_serialized: null, on_true: 'a', on_false: 'b' }, a: run('c'), b: run('c'), c: run() } });
    expect(text(outline([visited('check', 'on_false'), visited('b'), visited('c')], graph))).toBe('check(No) b c');
  });

  it('are grouped by item in a loop', () => {
    const graph = makeGraph({
      schema: 5,
      entry: 'loop',
      steps: { loop: { type: 'foreach', list: 'trigger.items', body: 'check', next: 'end' }, check: { type: 'branch', conditions_serialized: null, on_true: 'a', on_false: null }, a: run(), end: run() },
    });
    const steps = [visited('loop'), visited('check', 'on_true', 0), visited('a', 'next', 0), visited('check', 'on_false', 1), visited('end')];
    expect(text(outline(steps, graph))).toBe('loop[Item 1: check(Yes) a | Item 2: check(No)] end');
  });

  it('may lead directly to what all paths have in common', () => {
    const graph = makeGraph({ schema: 5, entry: 'wait', steps: { wait: { type: 'wait', config: { event: 'x' }, on_event: 'end', on_timeout: 'a' }, a: run('end'), end: run() } });
    expect(text(outline([visited('wait', null), visited('end'), visited('a')], graph))).toBe('wait[If it happens: below | If it doesn’t happen in time: a] then end');
  });
});

describe('values for a test', () => {
  it('replace those of the record, also inside of others', () => {
    expect(withValues({ rating: 4, member: { email: 'a@example.com', role: 'buyer' } }, { rating: '1', 'member.role': 'admin', 'new.name': 'x' })).toEqual({
      rating: '1',
      member: { email: 'a@example.com', role: 'admin' },
      new: { name: 'x' },
    });
  });
});
