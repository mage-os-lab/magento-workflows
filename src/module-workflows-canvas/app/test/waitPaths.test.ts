/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { declaredSeconds } from '../src/duration';
import { overlongWaits } from '../src/flow/waitPaths';
import type { StepNode } from '../src/types';
import { makeGraph } from './support';

const delay = (duration: string, next: string | null, follow = false): StepNode => ({
  type: 'delay', config: { duration, follow_changes: follow }, next,
});

describe('timed waits on a path', () => {
  it('uses the same reference Monday as the shop, including partial days and working weeks', () => {
    expect(declaredSeconds('P1Y')).toBe(365 * 86400);
    expect(declaredSeconds('P1M')).toBe(31 * 86400);
    expect(declaredSeconds('P1DT23H59M59S')).toBe(2 * 86400 - 1);
    expect(declaredSeconds('P5D', true)).toBe(7 * 86400);
    expect(declaredSeconds('P1M2D', true)).toBe(35 * 86400);
    expect(declaredSeconds('')).toBe(0);
  });

  it('counts earlier waits when the last step follows publications and accepts the exact limit', () => {
    const graph = makeGraph({ schema: 5, entry: 'a', steps: { a: delay('P60D', 'b'), b: delay('P31D', 'c'), c: delay('PT1S', null, true) } });
    expect([...overlongWaits(graph, 91)]).toEqual(['c']);
    expect([...overlongWaits(graph, 92)]).toEqual([]);
    expect([...overlongWaits(graph)]).toEqual([]);
  });

  it('counts parallel branches separately and only reports a shared wait once', () => {
    const graph = (right: StepNode, tail: StepNode) => makeGraph({ schema: 5, entry: 'split', steps: {
      split: { type: 'branch', on_true: 'left', on_false: 'right' },
      tail, left: delay('P90D', 'tail', true), right,
      loose: delay('P123D', null, true),
    } });
    expect([...overlongWaits(graph(delay('P160D', 'tail'), delay('P1D', null)), 91)]).toEqual([]);
    expect([...overlongWaits(graph(delay('P160D', 'tail'), delay('P1D', null, true)), 91)]).toEqual(['tail']);
    expect([...overlongWaits(graph(delay('P90D', 'tail', true), delay('P2D', null)), 91)]).toEqual(['tail']);
  });
});
