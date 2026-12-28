/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { makeConfig, makeGraph } from './support';
import {
  allPoints,
  connectTo,
  connectedOutputs,
  copySteps,
  cutSteps,
  insertStep,
  isConnected,
  keepingLoops,
  moveSteps,
  moving,
  outline,
  pointKey,
  placesAfter,
  parseClip,
  pasteSteps,
  reachableFrom,
  readingOrder,
  removedWith,
  removeStep,
  removeSteps,
  shiftSteps,
  START,
  START_POINT,
  targetAt,
} from '../src/flow/flow';
import { isShown, withDefaults } from '../src/flow/issues';
import { CARD_H, CARD_W, GAP_Y, tidy } from '../src/flow/tidy';
import { stepsBefore } from '../src/flow/variables';
import { toDefinition } from '../src/mapping';
import type { Definition, Graph, StepNode } from '../src/types';

const act = (next: string | null, config: Record<string, unknown> = {}): StepNode => ({
  type: 'action',
  action: 'a',
  config,
  next,
});
const check = (yes: string | null, no: string | null): StepNode => ({
  type: 'branch',
  conditions_serialized: null,
  on_true: yes,
  on_false: no,
});
const config = makeConfig({ actions: { a: { label: 'A', group: 'G' } } });
const graphOf = (entry: string | null, steps: Record<string, StepNode>): Graph =>
  makeGraph({ schema: 4, entry, steps } as Definition, config);
/** "a>b" for every connection, the start as "^". */
const lines = (g: Graph): string[] =>
  allPoints(g)
    .filter((p) => targetAt(g, p) !== null)
    .map((p) => `${p.source === START ? '^' : p.source}${p.handle === 'next' ? '' : `.${p.handle}`}>${targetAt(g, p)}`);

describe('inserting', () => {
  it('starts a workflow at the trigger', () => {
    const { graph, id } = insertStep(graphOf(null, {}), act(null), START_POINT, config);
    expect(lines(graph)).toEqual([`^>${id}`]);
    expect(graph.entry).toBe(graph.nodes[0].id);
  });

  it('puts a step in between and keeps what follows', () => {
    const g = graphOf('a', { a: act('b'), b: act(null) });
    const { graph, id } = insertStep(g, act(null), { source: 'a', handle: 'next' }, config);
    expect(lines(graph)).toEqual(['^>a', `a>${id}`, `${id}>b`]);
  });

  it('continues on the yes path of a check and after a loop', () => {
    const g = graphOf('a', { a: act(null) });
    const branch = insertStep(g, check(null, null), START_POINT, config);
    expect(lines(branch.graph)).toEqual([`^>${branch.id}`, `${branch.id}.on_true>a`]);
    const loop = insertStep(g, { type: 'foreach', list: '', body: null, next: null }, START_POINT, config);
    expect(lines(loop.graph)).toEqual([`^>${loop.id}`, `${loop.id}>a`]);
    expect(toDefinition(loop.graph).schema).toBe(5);
  });
});

describe('the key of a new step', () => {
  it('is never one that a value of a deleted step still mentions', () => {
    const { id } = insertStep(graphOf(null, {}), act(null), START_POINT, config);
    const deleted = `s${Number(id.slice(1)) + 1}`;
    const g = graphOf('a', { a: act(null, { text: `{{ steps.${deleted}.count }}` }) });
    expect(insertStep(g, act(null), START_POINT, config).id).not.toBe(deleted);
  });
});

describe('deleting', () => {
  it('closes the gap', () => {
    const g = graphOf('a', { a: act('b'), b: act('c'), c: act(null) });
    expect(lines(removeStep(g, 'b'))).toEqual(['^>a', 'a>c']);
    expect(lines(removeStep(g, 'a'))).toEqual(['^>b', 'b>c']);
  });

  it('keeps one path of a check and deletes the other', () => {
    const g = graphOf('i', { i: check('y', 'n'), y: act(null), n: act('m'), m: act(null) });
    expect(lines(removeStep(g, 'i', 'on_true'))).toEqual(['^>y']);
    expect(removedWith(g, 'i', 'on_true')).toEqual(['n', 'm']);
    expect(lines(removeStep(g, 'i', 'on_false'))).toEqual(['^>n', 'n>m']);
    expect(removeStep(g, 'i', null).nodes).toEqual([]);
  });

  it('never deletes a step that is still reached another way', () => {
    const g = graphOf('i', { i: check('y', 'n'), y: act('m'), n: act('m'), m: act(null) });
    expect(lines(removeStep(g, 'n'))).toEqual(['^>i', 'i.on_true>y', 'i.on_false>m', 'y>m']);
    expect(removedWith(g, 'i', 'on_true')).toEqual(['n']);
  });

  it('leaves steps alone that were never connected', () => {
    const g = graphOf('a', { a: act(null), loose: act(null) });
    expect(removeStep(g, 'a').nodes.map((n) => n.id)).toEqual(['loose']);
  });
});

describe('moving', () => {
  const g = graphOf('a', { a: act('b'), b: act('c'), c: act(null) });

  it('moves a single step and closes the gap', () => {
    expect(lines(moveSteps(g, ['a'], { source: 'b', handle: 'next' }) as Graph)).toEqual(['^>b', 'a>c', 'b>a']);
    expect(lines(moveSteps(g, ['c'], START_POINT) as Graph)).toEqual(['^>c', 'a>b', 'c>a']);
  });

  it('does nothing where the step already is', () => {
    expect(moveSteps(g, ['b'], { source: 'a', handle: 'next' })).toBeNull();
    expect(moveSteps(g, ['b'], { source: 'b', handle: 'next' })).toBeNull();
  });

  it('takes the paths of a check along', () => {
    const h = graphOf('i', { i: check('y', 'n'), y: act(null), n: check(null, null) });
    const moved = moveSteps(h, ['n'], { source: 'y', handle: 'next' }) as Graph;
    expect(lines(moved)).toEqual(['^>i', 'i.on_true>y', 'y>n']);
    expect(moveSteps(h, ['i'], { source: 'y', handle: 'next' })).toBeNull();
  });

  it('refuses to put "Stop" in front of other steps', () => {
    const h = graphOf('a', { a: act('s'), s: { type: 'stop' } });
    expect(moveSteps(h, ['s'], START_POINT)).toBeNull();
  });
});

describe('moving several steps', () => {
  const g = graphOf('a', { a: act('b'), b: act('c'), c: act('i'), i: check('y', 'n'), y: act(null), n: act(null) });

  it('keeps their order, wherever they were', () => {
    expect(lines(moveSteps(g, ['b', 'a'], { source: 'n', handle: 'next' })!)).toEqual(['^>c', 'a>b', 'c>i', 'i.on_true>y', 'i.on_false>n', 'n>a']);
    expect(lines(moveSteps(g, ['a', 'y'], { source: 'n', handle: 'next' })!)).toEqual(['^>b', 'a>y', 'b>c', 'c>i', 'i.on_false>n', 'n>a']);
    // The first one is already there
    expect(lines(moveSteps(g, ['a', 'c'], START_POINT)!)).toEqual(['^>a', 'a>c', 'b>i', 'c>b', 'i.on_true>y', 'i.on_false>n']);
  });

  it('changes nothing where they are, and refuses their own outputs', () => {
    expect(moveSteps(g, ['a', 'b'], START_POINT)).toBeNull();
    expect(moveSteps(g, ['a', 'b'], { source: 'a', handle: 'next' })).toBeNull();
  });

  it('counts a step in a path of a moved check only once', () => {
    expect(lines(moveSteps(g, ['i', 'y'], START_POINT)!)).toEqual(['^>i', 'a>b', 'b>c', 'i.on_true>y', 'i.on_false>n', 'y>a']);
  });

  it('joins the paths of a check again at the new place', () => {
    const h = graphOf('i', { i: check('y', 'n'), y: act('m'), n: act('m'), m: act('z'), z: act(null) });
    expect(lines(moveSteps(h, ['i'], { source: 'm', handle: 'next' })!)).toEqual(['^>m', 'i.on_true>y', 'i.on_false>n', 'y>z', 'n>z', 'm>i']);
  });

  it('takes the steps of a loop along, but not what comes after it', () => {
    const h = graphOf('l', { l: { type: 'foreach', list: '', body: 'x', next: 'z' }, x: act(null), z: act(null) });
    expect(lines(moveSteps(h, ['l'], { source: 'z', handle: 'next' })!)).toEqual(['^>z', 'l.body>x', 'z>l']);
  });

  it('puts "Stop" at the end', () => {
    const h = graphOf('i', { i: check('s', 'n'), s: { type: 'stop' }, n: act(null) });
    expect(lines(moveSteps(h, ['s', 'n'], { source: 'i', handle: 'on_true' })!)).toEqual(['^>i', 'i.on_true>n', 'n>s']);
  });
});

describe('moving up and down', () => {
  const g = graphOf('a', { a: act('i'), i: check('y', 'n'), y: act(null), n: act(null) });
  const walk = (id: string, direction: 1 | -1): string[][] => {
    const seen: string[][] = [];
    for (let now = shiftSteps(g, [id], direction); now !== null; now = shiftSteps(now, [id], direction)) {
      seen.push(lines(now));
    }
    return seen;
  };

  it('says why a place refuses steps', () => {
    const g = graphOf('i', { i: check('w', 'l'), w: { type: 'delay', config: {}, next: 'e' }, e: { type: 'stop' }, l: { type: 'foreach', list: 'x', body: 'x', next: null }, x: act(null) });
    const why = (id: string, source: string, handle = 'next'): unknown => {
      const result = moving(g, [id]).to({ source, handle });
      return typeof result === 'string' ? result : 'ok';
    };
    expect([why('w', 'w'), why('w', 'i', 'on_true')]).toEqual(['here', 'here']);
    expect([why('w', 'x'), why('w', 'l', 'body'), why('w', 'l')]).toEqual(['loop', 'loop', 'ok']);
    expect([why('x', 'x'), why('x', 'w')]).toEqual(['here', 'ok']);
    expect([why('e', 'l'), why('e', 'i', 'on_false')]).toEqual(['ok', 'end']);
    // Steps from different places are put next to the first of them
    const h = graphOf('a', { a: act('b'), b: act('c'), c: act(null) });
    expect(lines(moveSteps(h, ['a', 'c'], { source: 'a', handle: 'next' }) as Graph)).toEqual(['^>a', 'a>c', 'c>b'].sort((p, q) => 'abc'.indexOf(p[0]) - 'abc'.indexOf(q[0])));
  });

  it('lists the places path by path', () => {
    expect(outline(g).map(pointKey)).toEqual(['__trigger__|next', 'a|next', 'i|on_true', 'y|next', 'i|on_false', 'n|next']);
  });

  it('goes through the paths of a check', () => {
    expect(walk('a', 1)).toEqual([
      ['^>i', 'a>y', 'i.on_true>a', 'i.on_false>n'],
      ['^>i', 'i.on_true>y', 'i.on_false>n', 'y>a'],
      ['^>i', 'a>n', 'i.on_true>y', 'i.on_false>a'],
      ['^>i', 'i.on_true>y', 'i.on_false>n', 'n>a'],
    ]);
    expect(walk('n', -1)).toHaveLength(4);
    expect(walk('n', -1)[3]).toEqual(['^>n', 'a>i', 'i.on_true>y', 'n>a']);
  });

  it('visits what follows two paths after both', () => {
    const h = graphOf('i', { i: check('y', 'n'), y: act('m'), n: act('m'), m: act(null) });
    expect(outline(h).map(pointKey)).toEqual(['__trigger__|next', 'i|on_true', 'y|next', 'i|on_false', 'n|next', 'm|next']);
  });
});

describe('connecting by hand', () => {
  const g = graphOf('i', { i: check('y', null), y: act('z'), z: act(null) });

  it('lets paths meet again', () => {
    expect(lines(connectTo(g, { source: 'i', handle: 'on_false' }, 'z') as Graph)).toContain('i.on_false>z');
  });

  it('refuses circles', () => {
    expect(connectTo(g, { source: 'z', handle: 'next' }, 'y')).toBeNull();
    expect(connectTo(g, { source: 'z', handle: 'next' }, 'i')).toBeNull();
    expect(connectTo(g, { source: 'z', handle: 'next' }, 'z')).toBeNull();
  });
});

describe('copy and paste', () => {
  it('tells keys apart that start the same', () => {
    const g = graphOf('check', { check: act('check-total'), 'check-total': act('mail'), mail: act(null, { text: '{{ steps.check-total.count }} {{ steps.check.count }}' }) });
    const { graph, ids } = pasteSteps(g, copySteps(g, ['check', 'check-total', 'mail'], 'sales_order')!, { source: 'mail', handle: 'next' }, config)!;
    expect(graph.nodes.find((n) => n.id === ids[2])?.data.step.config?.text).toBe(`{{ steps.${ids[1]}.count }} {{ steps.${ids[0]}.count }}`);
  });

  it('keeps the connections and references between copied steps', () => {
    const g = graphOf('a', { a: act('b'), b: act('c', { text: '{{ steps.a.code }} {{ steps.c.x }}' }), c: act(null) });
    const clip = parseClip(JSON.stringify(copySteps(g, ['a', 'b'], 'sales_order')));
    const { graph, ids } = pasteSteps(g, clip!, { source: 'c', handle: 'next' }, config)!;
    expect(lines(graph)).toEqual(['^>a', 'a>b', 'b>c', `c>${ids[0]}`, `${ids[0]}>${ids[1]}`]);
    expect(graph.nodes.find((n) => n.id === ids[1])?.data.step.config?.text).toBe(
      `{{ steps.${ids[0]}.code }} {{ steps.c.x }}`,
    );
    expect(parseClip('{"format":"something"}')).toBeNull();
  });

  const chain = graphOf('a', { a: act('b'), b: act('c'), c: act('d'), d: act(null) });
  const keys = (cut: ReturnType<typeof cutSteps>): string[] => Object.keys(cut!.clip.steps);

  it('cuts exactly what it copies and closes the gap', () => {
    const cut = cutSteps(chain, ['b'], '');
    expect(keys(cut)).toEqual(['b']);
    expect(lines(cut!.graph)).toEqual(['^>a', 'a>c', 'c>d']);
    const { graph, ids } = pasteSteps(cut!.graph, cut!.clip, placesAfter(cut!.graph, 'd')[0], config)!;
    expect(lines(graph)).toEqual(['^>a', 'a>c', 'c>d', `d>${ids[0]}`]);
  });

  it('cuts a check with its paths and connects what follows both', () => {
    const g = graphOf('a', { a: act('i'), i: check('y', 'n'), y: act('m'), n: act('m'), m: act(null) });
    const cut = cutSteps(g, ['i'], '');
    expect(keys(cut)).toEqual(['i', 'y', 'n']);
    expect(lines(cut!.graph)).toEqual(['^>a', 'a>m']);
    const { graph, ids } = pasteSteps(cut!.graph, cut!.clip, START_POINT, config)!;
    const [i, y, n] = ids;
    expect(lines(graph)).toEqual([`^>${i}`, 'a>m', `${i}.on_true>${y}`, `${i}.on_false>${n}`, `${y}>a`, `${n}>a`]);
  });

  it('chains copied steps that were apart', () => {
    const clip = copySteps(chain, ['c', 'a'], '');
    const { graph, ids } = pasteSteps(chain, clip!, placesAfter(chain, 'd')[0], config)!;
    expect(lines(graph).slice(4)).toEqual([`d>${ids[0]}`, `${ids[0]}>${ids[1]}`]);
    expect(lines(cutSteps(chain, ['a', 'c'], '')!.graph)).toEqual(['^>b', 'b>d']);
  });

  it('never copies a step twice or leaves one behind', () => {
    const g = graphOf('i', { i: check('s', 't'), s: { type: 'stop' }, t: { type: 'stop' } });
    const cut = cutSteps(g, ['s', 't'], '');
    expect(keys(cut)).toEqual(['s']);
    expect(cut!.graph.nodes.map((n) => n.id)).toEqual(['i', 't']);
  });

  it('copies a check without its paths when asked to', () => {
    const g = graphOf('i', { i: check('y', 'n'), y: act(null), n: act(null) });
    const clip = copySteps(g, ['i'], '', true);
    expect(clip!.steps.i).toMatchObject({ on_true: null, on_false: null });
    expect(lines(pasteSteps(g, clip!, START_POINT, config)!.graph)[1]).toMatch(/^i.on_true>y$/);
  });

  it('doesn’t put "Stop" in front of other steps', () => {
    const g = graphOf('a', { a: act('s'), s: { type: 'stop' } });
    const clip = copySteps(g, ['s'], '');
    expect(pasteSteps(g, clip!, START_POINT, config)).toBeNull();
    expect(placesAfter(g, 's')).toEqual([[{ source: 'a', handle: 'next' }]]);
  });

  it('knows one place behind a step, or several to choose from', () => {
    const g = graphOf('w', { w: { type: 'switch', cases: [{ key: 'a', next: 'x' }, { key: 'b', next: 'y' }], default: null }, x: act(null), y: act(null) });
    expect(placesAfter(g, 'w').flat().map(pointKey)).toEqual(['w|default', 'x|next', 'y|next']);
    const met = graphOf('i', { i: check('y', 'n'), y: act('m'), n: act('m'), m: act(null) });
    expect(placesAfter(met, 'i').map((place) => place.map(pointKey))).toEqual([['y|next', 'n|next']]);
  });
});

describe('deleting several steps', () => {
  it('closes every gap', () => {
    const g = graphOf('a', { a: act('i'), i: check('y', 'n'), y: act(null), n: act('m'), m: act(null) });
    expect(lines(removeSteps(g, ['i', 'y']))).toEqual(['^>a', 'a>n', 'n>m']);
    expect(lines(removeSteps(g, ['a', 'i', 'y', 'n']))).toEqual(['^>m']);
    expect(lines(removeSteps(g, ['a', 'i']))).toEqual([]);
  });

  it('keeps what comes after a loop', () => {
    const g = graphOf('l', { l: { type: 'foreach', list: '', body: 'x', next: 'z' }, x: act(null), z: act('q'), q: act(null) });
    expect(lines(removeSteps(g, ['l', 'q']))).toEqual(['^>z']);
  });
});

describe('tidy', () => {
  const overlaps = (g: Graph): string[] => {
    const boxes = Object.entries(tidy(g).nodes);
    return boxes.flatMap(([a, p], i) =>
      boxes
        .slice(i + 1)
        .filter(([, q]) => Math.abs(p.x - q.x) < CARD_W && Math.abs(p.y - q.y) < CARD_H)
        .map(([b]) => `${a}/${b}`),
    );
  };

  it('stacks a simple flow under the trigger', () => {
    const { nodes, trigger, open } = tidy(graphOf('a', { a: act('b'), b: act(null) }));
    expect(nodes.a).toEqual({ x: trigger.x, y: CARD_H + GAP_Y });
    expect(nodes.b).toEqual({ x: trigger.x, y: 2 * (CARD_H + GAP_Y) });
    expect(open['b|next']).toEqual({ x: 0, y: 3 * (CARD_H + GAP_Y) });
  });

  it('leaves the same room below a card, no matter how high it is', () => {
    const high: Record<string, number> = { [START]: 130, i: 60, y: 140 };
    const { nodes, loops } = tidy(graphOf('i', { i: check('y', 'l'), y: act('m'), l: { type: 'foreach', list: '', body: 'b', next: 'm' }, b: act(null), m: act(null) }), (id) => high[id] ?? 80);
    expect(nodes.i.y).toBe(130 + GAP_Y);
    expect(nodes.y.y).toBe(nodes.i.y + 60 + GAP_Y);
    expect(nodes.l.y).toBe(nodes.y.y);
    expect(nodes.m.y).toBeGreaterThanOrEqual(Math.max(nodes.y.y + 140, loops.l.y + loops.l.height) + GAP_Y);
  });

  it('puts the paths side by side and the meeting point below both', () => {
    const { nodes } = tidy(graphOf('i', { i: check('y', 'n'), y: act('m'), n: act('o'), o: act('m'), m: act(null) }));
    expect(nodes.y.y).toBe(nodes.n.y);
    expect(nodes.y.x).toBeLessThan(nodes.n.x);
    expect(nodes.m.y).toBeGreaterThan(nodes.o.y);
    expect(nodes.m.x).toBe(nodes.i.x);
  });

  it('keeps the steps of a loop inside its frame and the rest below it', () => {
    const { nodes, loops } = tidy(
      graphOf('l', {
        l: { type: 'foreach', list: 'trigger.items', body: 'c', next: 'z' },
        c: check('x', null),
        x: act(null),
        z: act(null),
      }),
    );
    for (const id of ['c', 'x']) {
      expect(nodes[id].x).toBeGreaterThan(loops.l.x);
      expect(nodes[id].x + CARD_W).toBeLessThan(loops.l.x + loops.l.width);
      expect(nodes[id].y + CARD_H).toBeLessThan(loops.l.y + loops.l.height);
    }
    expect(nodes.z.y).toBeGreaterThan(loops.l.y + loops.l.height);
  });

  it('fits a complete inner frame and its last card inside the outer frame', () => {
    const { nodes, loops } = tidy(graphOf('outer', {
      outer: { type: 'foreach', list: 'trigger.orders', body: 'inner', next: 'z' },
      inner: { type: 'foreach', list: 'item.lines', body: 'x', next: 'after' },
      x: act(null), after: act(null), z: act(null),
    }));
    expect(loops.inner.x).toBeGreaterThan(loops.outer.x);
    expect(loops.inner.x + loops.inner.width).toBeLessThan(loops.outer.x + loops.outer.width);
    expect(nodes.x.y + CARD_H).toBeLessThan(loops.inner.y + loops.inner.height);
    expect(nodes.after.y).toBeGreaterThan(loops.inner.y + loops.inner.height);
    expect(nodes.after.y + CARD_H).toBeLessThan(loops.outer.y + loops.outer.height);
    expect(nodes.z.y).toBeGreaterThan(loops.outer.y + loops.outer.height);
  });

  it('never puts two cards on top of each other', () => {
    // Every shape of up to seven steps built from random edits
    let seed = 7;
    const random = (n: number): number => {
      seed = (seed * 1103515245 + 12345) % 2147483648;
      return seed % n;
    };
    for (let round = 0; round < 300; round++) {
      let g = graphOf(null, {});
      for (let i = 0; i < 9; i++) {
        const points = allPoints(g);
        const kinds: StepNode[] = [
          act(null),
          check(null, null),
          { type: 'foreach', list: '', body: null, next: null },
          { type: 'switch', cases: [{ key: 'a' }, { key: 'b' }], default: null },
        ];
        g = insertStep(g, kinds[random(4)], points[random(points.length)], config).graph;
        const target = g.nodes[random(g.nodes.length)].id;
        g = connectTo(g, allPoints(g)[random(allPoints(g).length)], target) ?? g;
      }
      expect(overlaps(g)).toEqual([]);
      expect(readingOrder(g)).toHaveLength(g.nodes.length);
      for (const { id } of g.nodes) {
        const leadsHere = g.nodes.map((n) => n.id).filter((n) => n !== id && reachableFrom(g, n).has(id));
        expect(stepsBefore(g, id)).toEqual(leadsHere);
      }
      expect(g.nodes.filter((n) => isConnected(g, n.id)).length).toBeGreaterThan(0);
    }
  });
});

describe('any change of any workflow', () => {
  it('loses no step, makes no circle and undoes itself', () => {
    let seed = 11;
    const random = (n: number): number => {
      seed = (seed * 1103515245 + 12345) % 2147483648;
      return (seed >> 8) % n;
    };
    const names = (g: Graph): string => g.nodes.map((n) => n.id).sort().join();
    const circle = (g: Graph): boolean => g.nodes.some((n) => connectedOutputs(g, n.id).some((o) => reachableFrom(g, o.target).has(n.id)));
    for (let round = 0; round < 400; round++) {
      let g = graphOf(null, {});
      for (let i = 0; i < 10; i++) {
        const points = allPoints(g);
        const kinds: StepNode[] = [act(null), act(null), check(null, null), { type: 'foreach', list: '', body: null, next: null }, { type: 'switch', cases: [{ key: 'a' }], default: null }, { type: 'stop' }];
        const kind = kinds[random(kinds.length)];
        const point = points[random(points.length)];
        if (kind.type !== 'stop' || targetAt(g, point) === null) {
          g = insertStep(g, kind, point, config).graph;
        }
        g = keepingLoops(g, connectTo(g, allPoints(g)[random(allPoints(g).length)], g.nodes[random(g.nodes.length)]?.id ?? '')) ?? g;
      }
      const ids = g.nodes.map((n) => n.id).filter(() => random(4) === 0);
      const cut = cutSteps(g, ids, '');
      if (cut) {
        expect(names({ ...g, nodes: [...cut.graph.nodes, ...g.nodes.filter((n) => n.id in cut.clip.steps)] })).toBe(names(g));
        expect(cut.graph.nodes).toHaveLength(g.nodes.length - Object.keys(cut.clip.steps).length);
        const places = allPoints(cut.graph).filter((p) => p.source === START || isConnected(cut.graph, p.source));
        const pasted = pasteSteps(cut.graph, cut.clip, places[random(places.length)], config);
        if (pasted) {
          expect(circle(pasted.graph)).toBe(false);
          expect(pasted.ids.filter((id) => !isConnected(pasted.graph, id))).toEqual([]);
        }
      }
      for (const point of allPoints(g).filter((p) => p.source === START || isConnected(g, p.source))) {
        const moved = moveSteps(g, ids, point);
        if (moved) {
          expect(names(moved)).toBe(names(g));
          expect(circle(moved)).toBe(false);
          // Nothing that ran before is cut off
          expect(g.nodes.filter((n) => isConnected(g, n.id) && !isConnected(moved, n.id))).toEqual([]);
        }
      }
      for (const id of ids.filter((n) => isConnected(g, n))) {
        const down = shiftSteps(g, [id], 1);
        if (down) {
          expect(names(down)).toBe(names(g));
          expect(shiftSteps(down, [id], -1)).not.toBeNull();
        }
      }
    }
  });
});

describe('settings of a form', () => {
  const form = [{ name: 'content', default: 'text', default_if_set: { template_id: 'template' } }, { name: 'end' }];

  it('shows defaults where nothing is set', () => {
    expect(withDefaults(form, {}).content).toBe('text');
    expect(withDefaults(form, { content: 'html' }).content).toBe('html');
  });

  it('recognizes older steps by another setting', () => {
    expect(withDefaults(form, { template_id: '7' }).content).toBe('template');
    expect(withDefaults(form, { template_id: '7', content: 'text' }).content).toBe('text');
    expect(withDefaults(form, { template_id: '' }).content).toBe('text');
  });

  it('treats a switch that was never touched like one that is off', () => {
    const depends = { end: ['', '0', 'false'] };
    expect([{}, { end: false }, { end: '0' }, { end: true }].map((s) => isShown(depends, withDefaults(form, s)))).toEqual([true, true, true, false]);
  });
});
