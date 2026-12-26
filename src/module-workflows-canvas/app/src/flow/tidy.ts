/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { outputsOf, pointKey, reachableFrom, START, START_POINT, type Point } from './flow';
import type { Graph } from '../types';

/**
 * Places every card so the flow reads from top to bottom: paths of a check
 * side by side, the step where they meet again below both, a loop's steps
 * inside the loop. Deterministic and synchronous, so it can run on every edit.
 */

export const CARD_W = 288;
/** A card with one line of text, as long as nothing was measured. */
export const CARD_H = 80;
/** Space between two cards; the line, its label and the "+" live here. */
export const GAP_Y = 72;
const GAP_X = 40;
const OPEN_W = 144;
const PASS_W = 72;
const LOOP_PAD = 24;
/** Room for the title next to the line */
const LOOP_MIN_W = 256;
const LOOP_HEAD = 20;

export interface XY {
  x: number;
  y: number;
}

export interface Tidy {
  nodes: Record<string, XY>;
  /** Where the "+" of an output without a next step goes (its center top). */
  open: Record<string, XY>;
  /** Center of the free column for outputs that lead past other steps. */
  via: Record<string, number>;
  /** Frames around the steps of a loop. */
  loops: Record<string, XY & { width: number; height: number }>;
  trigger: XY;
}

interface Block {
  width: number;
  height: number;
  /** Center of the first card, measured from the block's left edge. */
  center: number;
  place: (x: number, y: number) => void;
}

export function tidy(graph: Graph, heightOf: (id: string) => number = () => CARD_H): Tidy {
  const result: Tidy = { nodes: {}, open: {}, via: {}, loops: {}, trigger: { x: -CARD_W / 2, y: 0 } };
  const done = new Set<string>();
  const top = heightOf(START) + GAP_Y;
  let right = CARD_W / 2;
  if (graph.entry !== null && reachableFrom(graph, graph.entry).size > 0) {
    const whole = tree(graph, graph.entry, done, result, heightOf);
    whole.place(-whole.center, top);
    right = Math.max(right, whole.width - whole.center);
  } else {
    result.open[pointKey(START_POINT)] = { x: 0, y: top };
  }

  // Steps that aren't connected yet wait on the right, with everything below them
  let y = 0;
  const reached = new Set(graph.edges.map((e) => e.target));
  for (const { id } of graph.nodes.filter((n) => !reached.has(n.id) && !done.has(n.id))) {
    const part = tree(graph, id, done, result, heightOf);
    part.place(right + 2 * GAP_X, y);
    y += part.height + 2 * GAP_X;
  }
  return result;
}

/** The block of a step and everything below it that isn't placed yet. */
function tree(graph: Graph, root: string, done: Set<string>, result: Tidy, heightOf: (id: string) => number): Block {
  const connected = new Set([...reachableFrom(graph, root)].filter((id) => !done.has(id)));
  const parent = dominators(graph, [...connected], root);
  const incoming = countIncoming(graph, connected);

  const openBlock = (point: Point): Block => ({
    width: OPEN_W,
    height: 32,
    center: OPEN_W / 2,
    place: (x, y) => {
      result.open[pointKey(point)] = { x: x + OPEN_W / 2, y };
    },
  });
  const passBlock = (point: Point): Block => ({
    width: PASS_W,
    height: 0,
    center: PASS_W / 2,
    place: (x) => {
      result.via[pointKey(point)] = x + PASS_W / 2;
    },
  });

  const block = (id: string): Block => {
    done.add(id);
    const outputs = outputsOf(graph, id);
    const isLoop = outputs.some((o) => o.handle === 'body');
    const side = isLoop ? outputs.filter((o) => o.handle === 'body') : outputs;
    const row = side.map((o) => {
      if (o.target === null) {
        return openBlock(o);
      }
      // A step several paths lead to is placed below all of them
      return parent.get(o.target) === id && incoming.get(o.target) === 1 && !done.has(o.target)
        ? block(o.target)
        : passBlock(o);
    });
    const meeting = [...connected].filter(
      (n) => n !== id && parent.get(n) === id && !done.has(n),
    );
    const below: Block[] = [];
    if (isLoop) {
      const after = outputs.find((o) => o.handle === 'next') as Point & { target: string | null };
      if (after.target === null) {
        below.push(openBlock(after));
      } else if (!done.has(after.target)) {
        below.push(block(after.target));
      }
    }
    for (const n of meeting) {
      if (!done.has(n)) {
        below.push(block(n));
      }
    }

    const pad = isLoop ? LOOP_PAD : 0;
    const rowWidth = row.reduce((w, b) => w + b.width, 0) + GAP_X * Math.max(0, row.length - 1);
    const rowHeight = row.reduce((h, b) => Math.max(h, b.height), 0);
    // The card sits above the middle of its first and last path
    const first = row[0];
    const last = row[row.length - 1];
    const rowCenter =
      row.length === 0
        ? CARD_W / 2
        : row.length === 1
          ? first.center
          : (first.center + (rowWidth - last.width + last.center)) / 2;
    const left = Math.max(CARD_W / 2, rowCenter + pad, ...below.map((b) => b.center));
    const right = Math.max(
      CARD_W / 2,
      rowWidth - rowCenter + pad,
      ...below.map((b) => b.width - b.center),
    );
    const frame = isLoop ? LOOP_HEAD + LOOP_PAD : 0;
    const card = heightOf(id);
    const rowBottom = card + (row.length > 0 ? GAP_Y + rowHeight + frame : 0);
    const height = below.reduce((h, b) => h + GAP_Y + b.height, rowBottom);

    return {
      width: left + right,
      height,
      center: left,
      place: (x, y) => {
        const middle = x + left;
        result.nodes[id] = { x: middle - CARD_W / 2, y };
        let at = middle - rowCenter;
        const top = y + card + GAP_Y + (isLoop ? LOOP_HEAD : 0);
        for (const b of row) {
          b.place(at, top);
          at += b.width + GAP_X;
        }
        if (isLoop) {
          const width = Math.max(LOOP_MIN_W, rowWidth + 2 * pad);
          result.loops[id] = {
            x: middle - rowCenter - pad - (width - rowWidth - 2 * pad) / 2,
            y: y + card + GAP_Y / 2,
            width,
            height: GAP_Y / 2 + LOOP_HEAD + rowHeight + LOOP_PAD,
          };
        }
        let next = y + rowBottom + GAP_Y;
        for (const b of below) {
          b.place(middle - b.center, next);
          next += b.height + GAP_Y;
        }
      },
    };
  };

  return block(root);
}

/** For every step the last step each run passes before it (its parent when paths meet). */
function dominators(graph: Graph, ids: string[], root: string): Map<string, string | null> {
  const before = new Map<string, string[]>(ids.map((id) => [id, []]));
  for (const e of graph.edges) {
    if (before.has(e.source)) {
      before.get(e.target)?.push(e.source);
    }
  }
  const all = new Set(ids);
  const sets = new Map<string, Set<string>>(
    ids.map((id) => [id, id === root ? new Set([id]) : new Set(all)]),
  );
  for (let changed = true; changed; ) {
    changed = false;
    for (const id of ids) {
      if (id === root) {
        continue;
      }
      const parents = before.get(id) ?? [];
      const common = parents.length
        ? new Set([...(sets.get(parents[0]) as Set<string>)].filter((n) => parents.every((p) => sets.get(p)?.has(n))))
        : new Set<string>();
      common.add(id);
      if (common.size !== sets.get(id)?.size) {
        sets.set(id, common);
        changed = true;
      }
    }
  }
  const parent = new Map<string, string | null>();
  for (const id of ids) {
    const candidates = [...(sets.get(id) as Set<string>)].filter((n) => n !== id);
    // The closest one is dominated by all others
    parent.set(
      id,
      candidates.sort((a, b) => (sets.get(b)?.size ?? 0) - (sets.get(a)?.size ?? 0))[0] ?? null,
    );
  }
  return parent;
}

function countIncoming(graph: Graph, connected: Set<string>): Map<string, number> {
  const count = new Map<string, number>();
  for (const e of graph.edges) {
    if (connected.has(e.source)) {
      count.set(e.target, (count.get(e.target) ?? 0) + 1);
    }
  }
  return count;
}
