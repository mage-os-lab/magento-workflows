/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { declaredSeconds } from '../duration';
import type { Graph } from '../types';
import { connectedOutputs, findStep, once, readingOrder } from './flow';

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

/** A Get, report, Sum or Count reflects one moment in the shop. */
export function expires(action?: string): boolean {
  return !!action?.startsWith('data.') || action === 'flow.sum' || action === 'flow.count';
}

/** Like WaitResults on the server. At a join, keep only values that are safe on every incoming path. */
export function expiredAt(graph: Graph, id: string): ReadonlySet<string> {
  const expired = once(graph, 'expiredResults', () => {
    const seen = new Map<string, Set<string>>();
    const lost = new Map<string, Set<string>>();
    if (!graph.nodes.some(({ data }) => data.step.type === 'delay' && data.step.config?.follow_changes)) return lost;
    for (const key of readingOrder(graph)) {
      const step = findStep(graph, key)?.data.step;
      const sources = seen.get(key) ?? new Set<string>();
      seen.delete(key);
      if (step?.type === 'action' && expires(step.action)) sources.add(key);
      if (sources.size === 0) continue;
      const gone = step?.type === 'delay' && step.config?.follow_changes ? sources : lost.get(key);
      for (const { target } of connectedOutputs(graph, key)) {
        seen.set(target, new Set([...(seen.get(target) ?? []), ...sources]));
        if (gone) lost.set(target, new Set([...(lost.get(target) ?? []), ...gone]));
      }
    }
    return lost;
  });
  return expired.get(id) ?? new Set<string>();
}
