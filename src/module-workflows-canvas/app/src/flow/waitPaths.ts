/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { declaredSeconds } from '../duration';
import type { Graph } from '../types';
import { connectedOutputs, findStep, readingOrder } from './flow';

/** See WaitLimitCheck. A long pinned path must not count against a shorter branch at a join. */
export function overlongWaits(graph: Graph, days?: number): Set<string> {
  const over = new Set<string>();
  if (!days || !graph.entry || !graph.nodes.some(({ data }) => data.step.type === 'delay' && data.step.config?.follow_changes)) return over;

  const longest = new Map([[graph.entry, 0]]);
  const following = new Map<string, number>();
  for (const id of readingOrder(graph)) {
    const before = longest.get(id);
    if (before === undefined) continue;
    const step = findStep(graph, id)?.data.step;
    const delay = step?.type === 'delay' ? step.config : undefined;
    const length = delay ? declaredSeconds(String(delay.duration), Boolean(delay.business_days)) : 0;
    const total = before + length;
    const tracked = delay?.follow_changes ? total : following.has(id) ? (following.get(id) as number) + length : undefined;
    if (tracked !== undefined && tracked > days * 86400) {
      over.add(id);
      continue;
    }
    for (const { target } of connectedOutputs(graph, id)) {
      longest.set(target, Math.max(longest.get(target) ?? 0, total));
      if (tracked !== undefined) following.set(target, Math.max(following.get(target) ?? 0, tracked));
    }
  }
  return over;
}
