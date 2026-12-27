/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 *
 * @vitest-environment jsdom
 */

import { describe, expect, it } from 'vitest';
import { neighbour } from '../src/flow/focus';
import { START } from '../src/flow/flow';
import { keyLabel } from '../src/keys';
import type { Definition, StepNode } from '../src/types';
import { makeGraph } from './support';

describe('shortcuts', () => {
  it('are written like on the keyboard', () => {
    expect(keyLabel('Ctrl+Shift+Z', false)).toBe('Ctrl+Shift+Z');
    expect(keyLabel('Ctrl+Shift+Z', true)).toBe('⌘⇧Z');
    expect(keyLabel('Alt+Up', false)).toBe('Alt+↑');
    expect(keyLabel('+', false)).toBe('+');
    expect(keyLabel('Ctrl++', false)).toBe('Ctrl++');
  });
});

describe('the arrows', () => {
  const act = (next: string | null): StepNode => ({ type: 'action', action: 'a', config: {}, next });
  const graph = makeGraph({ schema: 4, entry: 'a', steps: { a: act('i'), i: { type: 'branch', conditions_serialized: null, on_true: 'y', on_false: null }, y: act(null), s: { type: 'stop' } } } as Definition);

  it('follow the lines up and down', () => {
    expect(neighbour(graph, 'ArrowDown', { id: START })).toEqual({ id: 'a' });
    expect(neighbour(graph, 'ArrowDown', { id: 'i' })).toEqual({ id: 'y' });
    expect(neighbour(graph, 'ArrowDown', { id: 'y' })).toEqual({ point: 'y|next' });
    expect(neighbour(graph, 'ArrowUp', { point: 'y|next' })).toEqual({ id: 'y' });
    expect(neighbour(graph, 'ArrowUp', { id: 'a' })).toEqual({ id: START });
  });

  it('stay where nothing follows, and begin at the start', () => {
    expect(neighbour(graph, 'ArrowDown', { point: 'y|next' })).toEqual({ point: 'y|next' });
    expect(neighbour(graph, 'ArrowDown', { id: 's' })).toEqual({ id: 's' });
    expect(neighbour(graph, 'ArrowUp', { id: START })).toEqual({ id: START });
    expect(neighbour(graph, 'ArrowDown', {})).toEqual({ id: START });
  });
});
