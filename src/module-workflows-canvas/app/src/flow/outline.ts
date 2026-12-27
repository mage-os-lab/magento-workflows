/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { edgeLabel } from '../edges';
import { t } from '../i18n';
import type { Graph, StepNode } from '../types';
import { findStep, outputsOf, START_POINT, targetAt } from './flow';

/** The steps of a test in the order they run, with those that exclude each other side by side. */

interface Visited {
  step_key: string;
  edge_taken: string | null;
  iteration?: number | null;
  parent_iteration?: number | null;
}

export interface OutlineRow<S> {
  step: S;
  /** Where a check went on. */
  way?: string;
  /** Steps below run in every case, whichever path came before. */
  isAfterwards?: boolean;
  /** Only one of them happens, or for a loop: one per item. */
  paths: Array<{ label: string; rows: OutlineRow<S>[]; isEnd: boolean }>;
}

export function outline<S extends Visited>(steps: S[], graph: Graph): OutlineRow<S>[] {
  const once: S[] = [];
  const byParent = new Map<number | null, S[]>();
  for (const step of steps) {
    if (typeof step.iteration !== 'number') {
      once.push(step);
    } else {
      const parent = step.parent_iteration ?? null;
      const group = byParent.get(parent) ?? [];
      group.push(step);
      byParent.set(parent, group);
    }
  }
  const rows = walk(targetAt(graph, START_POINT), new Map(once.map((s) => [s.step_key, s])), new Set(), null);
  return rows;

  function walk(from: string | null, known: Map<string, S>, done: Set<string>, allowed: Set<string> | null): OutlineRow<S>[] {
    const found: OutlineRow<S>[] = [];
    let isAfterwards = false;
    let id = from;
    while (id !== null && !done.has(id) && (allowed === null || allowed.has(id))) {
      const step = known.get(id);
      if (!step) {
        break;
      }
      done.add(id);
      const row: OutlineRow<S> = { step, paths: [], ...(isAfterwards ? { isAfterwards } : {}) };
      found.push(row);
      isAfterwards = false;
      const node = findStep(graph, id)?.data.step;
      const outputs = outputsOf(graph, id);
      if (node?.type === 'foreach') {
        row.paths = items(id, step.iteration ?? null);
        id = targetAt(graph, { source: id, handle: 'next' });
      } else if (outputs.length < 2 || step.edge_taken) {
        const handle = step.edge_taken ?? outputs[0]?.handle;
        if (outputs.length > 1) {
          row.way = edgeLabel(handle, node);
        }
        id = handle === undefined ? null : targetAt(graph, { source: id, handle });
      } else {
        const targets = outputs.map((point) => ({ handle: point.handle, target: targetAt(graph, point) }));
        const reach = targets.map(({ target }) => reachable(target, known));
        const isShared = (key: string): boolean => reach.filter((r) => r.has(key)).length > 1;
        row.paths = targets.map(({ handle, target }, i) => ({
          label: wayLabel(handle, node),
          isEnd: target === null,
          rows: walk(target, known, done, new Set([...reach[i]].filter((key) => !isShared(key) && (allowed === null || allowed.has(key))))),
        }));
        id = [...known.keys()].find((key) => isShared(key) && !done.has(key)) ?? null;
        isAfterwards = true;
      }
    }
    return found;
  }

  function items(loop: string, parent: number | null): OutlineRow<S>['paths'] {
    const body = targetAt(graph, { source: loop, handle: 'body' });
    const inside = reachable(body, null);
    const visits = new Map<number, Map<string, S>>();
    for (const step of byParent.get(parent) ?? []) {
      if (!inside.has(step.step_key) || typeof step.iteration !== 'number') continue;
      const group = visits.get(step.iteration) ?? new Map<string, S>();
      group.set(step.step_key, step);
      visits.set(step.iteration, group);
    }
    return [...visits].map(([iteration, group]) => ({
      label: t('Item %1').replace('%1', String(iteration + 1)),
      isEnd: false,
      rows: walk(body, group, new Set(), null),
    }));
  }

  /** @param known only steps that were visited, or null for all */
  function reachable(from: string | null, known: Map<string, S> | null): Set<string> {
    const reached = new Set<string>();
    const open = from === null ? [] : [from];
    for (let id = open.pop(); id !== undefined; id = open.pop()) {
      if (!reached.has(id) && (known === null || known.has(id))) {
        reached.add(id);
        outputsOf(graph, id).forEach((point) => {
          const target = targetAt(graph, point);
          if (target !== null) {
            open.push(target);
          }
        });
      }
    }
    return reached;
  }
}

function wayLabel(handle: string, step: StepNode | undefined): string {
  switch (handle) {
    case 'on_true':
      return t('If yes');
    case 'on_false':
      return t('If no');
    case 'on_event':
      return t('If it happens');
    case 'on_timeout':
      return step?.type === 'approval' ? t('If nobody decides in time') : t('If it doesn’t happen in time');
    case 'on_approved':
      return t('If approved');
    case 'on_rejected':
      return t('If rejected');
    default:
      return edgeLabel(handle, step);
  }
}
