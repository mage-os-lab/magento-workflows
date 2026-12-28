/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { edgeHandles, getStepEdges } from '../edges';
import { isDegraded, nextStepKey } from '../steps';
import type { Graph, GraphEdge, GraphNode, MountConfig, StepNode } from '../types';

/**
 * Editing a workflow as a flow instead of as loose boxes and lines.
 *
 * Everything happens at a POINT: one output of a step, or the start. Inserting
 * at a point puts the step between what was connected there, moving takes it
 * out and closes the gap, deleting closes the gap too. A merchant never has to
 * draw a line to get a working path.
 *
 * Pure: every function returns a new graph.
 */

/** The output of the trigger. Not a step, so it needs its own source name. */
export const START = '__trigger__';

export interface Point {
  source: string;
  handle: string;
}

export const START_POINT: Point = { source: START, handle: 'next' };

export function pointKey(point: Point): string {
  return `${point.source}|${point.handle}`;
}

export function parsePoint(key: string): Point {
  const at = key.indexOf('|');
  return { source: key.slice(0, at), handle: key.slice(at + 1) };
}

const answers = new WeakMap<Graph, Map<string, unknown>>();

/** Graphs never change, so what was worked out once stays right. */
export function once<T>(graph: Graph, question: string, answer: () => T): T {
  const known = answers.get(graph) ?? new Map<string, unknown>();
  answers.set(graph, known);
  if (!known.has(question)) {
    known.set(question, answer());
  }
  return known.get(question) as T;
}

export function findStep(graph: Graph, id: string): GraphNode | undefined {
  return once(graph, 'steps', () => new Map(graph.nodes.map((n) => [n.id, n]))).get(id);
}

export function withStep(graph: Graph, id: string, step: StepNode): Graph {
  return { ...graph, nodes: graph.nodes.map((n) => (n.id === id ? { ...n, data: { ...n.data, step } } : n)) };
}

export function targetAt(graph: Graph, point: Point): string | null {
  return point.source === START ? graph.entry : (once(graph, 'targets', () => new Map(graph.edges.map((e) => [pointKey({ source: e.source, handle: e.sourceHandle }), e.target]))).get(pointKey(point)) ?? null);
}

/** Every output of a step, in the order it is drawn. */
export function outputsOf(graph: Graph, id: string): Array<Point & { target: string | null }> {
  const node = findStep(graph, id);
  if (!node) {
    return [];
  }
  return edgeHandles(node.data.step).map((handle) => ({
    source: id,
    handle,
    target: targetAt(graph, { source: id, handle }),
  }));
}

/** Every point of the flow: the start and all outputs. */
export function allPoints(graph: Graph): Point[] {
  return [START_POINT, ...graph.nodes.flatMap((n) => outputsOf(graph, n.id))];
}

/** Points whose target is this step. */
export function incomingPoints(graph: Graph, id: string): Point[] {
  const points: Point[] = graph.edges
    .filter((e) => e.target === id)
    .map((e) => ({ source: e.source, handle: e.sourceHandle }));
  return graph.entry === id ? [START_POINT, ...points] : points;
}

/** The step and everything that can run after it. */
export function reachableFrom(graph: Graph, id: string | null): Set<string> {
  return walk(graph, id === null ? [] : [id]);
}

function walk(graph: Graph, from: string[], without?: string): Set<string> {
  const seen = new Set<string>();
  const stack = [...from];
  while (stack.length > 0) {
    const current = stack.pop() as string;
    if (seen.has(current) || current === without) {
      continue;
    }
    seen.add(current);
    for (const output of outputsOf(graph, current)) {
      if (output.target !== null) {
        stack.push(output.target);
      }
    }
  }
  return seen;
}

export function isConnected(graph: Graph, id: string): boolean {
  return once(graph, 'connected', () => reachableFrom(graph, graph.entry)).has(id);
}

/** Point one output at a step, or at nothing. */
export function setTarget(graph: Graph, point: Point, target: string | null): Graph {
  if (point.source === START) {
    return withEntry(graph, target);
  }
  const edges = graph.edges.filter(
    (e) => !(e.source === point.source && e.sourceHandle === point.handle),
  );
  if (target !== null) {
    edges.push(makeEdge(point, target));
  }
  return { ...graph, edges };
}

/** Would connecting this output to the step send a run in a circle? */
function wouldLoop(graph: Graph, point: Point, target: string): boolean {
  return point.source !== START && reachableFrom(graph, target).has(point.source);
}

/** Connect an output to an existing step. Null when that isn't possible. */
export function connectTo(graph: Graph, point: Point, target: string): Graph | null {
  if (!findStep(graph, target) || point.source === target || wouldLoop(graph, point, target)) {
    return null;
  }
  // The first step is reached from the start only
  if (graph.entry === target && point.source !== START) {
    return null;
  }
  return setTarget(graph, point, target);
}

/** The output the following steps continue on when a step is put in between. */
export function primaryHandle(step: StepNode): string | null {
  const handles = edgeHandles(step);
  if (step.type === 'foreach') {
    return 'next';
  }
  return handles[0] ?? null;
}

export function makeNode(id: string, step: StepNode, config: MountConfig): GraphNode {
  return { id, data: { step, degraded: isDegraded(step, config.actions) } };
}

/** Put a new step at a point. What was connected there comes after it. */
export function insertStep(
  graph: Graph,
  step: StepNode,
  point: Point,
  config: MountConfig,
): { graph: Graph; id: string } {
  const id = nextStepKey(graph);
  const next = targetAt(graph, point);
  let result: Graph = { ...graph, nodes: [...graph.nodes, makeNode(id, step, config)] };
  result = setTarget(result, point, id);
  const primary = primaryHandle(step);
  if (next !== null && primary !== null) {
    result = setTarget(result, { source: id, handle: primary }, next);
  }
  return { graph: result, id };
}

/** Outputs of a step that lead somewhere. */
export function connectedOutputs(graph: Graph, id: string): Array<Point & { target: string }> {
  return outputsOf(graph, id).filter(
    (o): o is Point & { target: string } => o.target !== null,
  );
}

/**
 * Delete a step. What comes before it is connected to the path that is kept;
 * paths nothing else leads to are deleted with it.
 *
 * @param keep the output whose path stays, or null to delete everything below
 */
export function removeStep(graph: Graph, id: string, keep?: string | null): Graph {
  const outputs = connectedOutputs(graph, id);
  const kept = keep === undefined ? (outputs[0]?.handle ?? null) : keep;
  const continuation = outputs.find((o) => o.handle === kept)?.target ?? null;

  let result = graph;
  for (const point of incomingPoints(graph, id)) {
    result = setTarget(result, point, continuation);
  }
  const wasReachable = reachableFrom(graph, id);
  result = {
    ...result,
    nodes: result.nodes.filter((n) => n.id !== id),
    edges: result.edges.filter((e) => e.source !== id && e.target !== id),
  };
  // Steps that hung below the deleted one and that nothing leads to any more
  const entries = [
    result.entry,
    continuation,
    ...result.nodes.map((n) => n.id).filter((n) => !wasReachable.has(n)),
  ];
  const alive = new Set<string>();
  for (const entry of entries) {
    for (const reachable of reachableFrom(result, entry)) {
      alive.add(reachable);
    }
  }
  return {
    ...result,
    nodes: result.nodes.filter((n) => alive.has(n.id)),
    edges: result.edges.filter((e) => alive.has(e.source) && alive.has(e.target)),
  };
}

/** Delete several steps. One that still has more than one path takes them along. */
export function removeSteps(graph: Graph, ids: string[]): Graph {
  // From the bottom up, so the paths of a check are as empty as they get
  return readingOrder(graph)
    .filter((id) => ids.includes(id))
    .reverse()
    .reduce((g, id) => (connectedOutputs(g, id).length > 1 ? without(g, [unitOf(g, id)]) : removeStep(g, id)), graph);
}

/** Steps that would be deleted together with this one. */
export function removedWith(graph: Graph, id: string, keep?: string | null): string[] {
  const left = new Set(removeStep(graph, id, keep).nodes.map((n) => n.id));
  return graph.nodes.map((n) => n.id).filter((n) => n !== id && !left.has(n));
}

/** A step and what goes along with it. */
interface Unit {
  id: string;
  steps: Set<string>;
  /** Where the workflow goes on after it, */
  next: string | null;
  /** and the outputs that lead there. None when every path has ended. */
  exits: Point[];
  /** Steps it can't be put behind. */
  below: Set<string>;
}

/**
 * What is dragged, cut and copied as one: a step with one way out alone, a
 * loop with the steps inside it, a check or split with all its paths up to
 * where they meet again.
 */
function unitOf(graph: Graph, id: string): Unit {
  if (outputsOf(graph, id).some((o) => o.handle === 'next')) {
    return trunkOf(graph, id);
  }
  const all = reachableFrom(graph, id);
  const outside = reachedWithout(graph, id, all);
  const next = meetingPoint(graph, id, all);
  const rest = reachableFrom(graph, next);
  const paths = new Set([...all].filter((n) => !rest.has(n)));
  const joined = next !== null && ![...paths].some((n) => outside.has(n));
  const steps = joined ? paths : new Set([...all].filter((n) => !outside.has(n)));
  const inside = outline(graph).filter((p) => steps.has(p.source));
  if (joined) {
    return { id, steps, next, exits: inside.filter((p) => targetAt(graph, p) === next), below: steps };
  }
  // The free paths of the step itself come first
  const open = [...inside.filter((p) => p.source === id), ...inside].find((p) => targetAt(graph, p) === null);
  return { id, steps, next: null, exits: open ? [open] : [], below: all };
}

/** What the keyboard moves as one: the first path of a check stays where it is, the others go along. */
function trunkOf(graph: Graph, id: string): Unit {
  const [handle, ...others] = [...edgeHandles((findStep(graph, id) as GraphNode).data.step)].sort((a, b) => Number(b === 'next') - Number(a === 'next'));
  if (handle === undefined) {
    return { id, steps: new Set([id]), next: null, exits: [], below: new Set([id]) };
  }
  const exit = { source: id, handle };
  const next = targetAt(graph, exit);
  const side = walk(graph, others.flatMap((h) => targetAt(graph, { source: id, handle: h }) ?? []));
  const outside = new Set([...reachedWithout(graph, id, side), ...reachableFrom(graph, next)]);
  return { id, steps: new Set([id, ...[...side].filter((n) => !outside.has(n))]), next, exits: [exit], below: new Set([id, ...side]) };
}

/** Steps that are also reached without passing the given one. */
function reachedWithout(graph: Graph, id: string, below: Set<string>): Set<string> {
  return walk(graph, graph.nodes.map((n) => n.id).filter((n) => !below.has(n) || n === graph.entry), id);
}

/** The first step that every path of a check leads to. Null when one of them ends before. */
function meetingPoint(graph: Graph, id: string, all: Set<string>): string | null {
  const incoming = new Map<string, number>();
  for (const { target } of [...all].flatMap((n) => outputsOf(graph, n))) {
    if (target !== null) {
      incoming.set(target, (incoming.get(target) ?? 0) + 1);
    }
  }
  const missing = new Map(incoming);
  const ready = [id];
  let underway = 0;
  while (ready.length > 0) {
    const current = ready.pop() as string;
    underway -= incoming.get(current) ?? 0;
    if (current !== id && underway === 0) {
      return current;
    }
    const outputs = outputsOf(graph, current);
    if (outputs.length === 0 || outputs.some((o) => o.target === null)) {
      return null;
    }
    for (const { target } of connectedOutputs(graph, current)) {
      underway += 1;
      missing.set(target, (missing.get(target) as number) - 1);
      if (missing.get(target) === 0) {
        ready.push(target);
      }
    }
  }
  return null;
}

/** The chosen steps in reading order, without those that go along anyway. One that ends its path comes last. */
function unitsOf(graph: Graph, ids: string[], unit = unitOf): Unit[] {
  const units: Unit[] = [];
  for (const id of readingOrder(graph)) {
    if (ids.includes(id) && !units.some((u) => u.steps.has(id))) {
      units.push(unit(graph, id));
    }
  }
  return [...units.filter((u) => u.exits.length > 0), ...units.filter((u) => u.exits.length === 0)];
}

/**
 * Where something can go that is put behind a step. One entry is one place, also
 * when several points lead to what follows there. In front of a step that ends its path,
 * and nowhere if nothing leads to that one.
 */
export function placesAfter(graph: Graph, id: string): Point[][] {
  const { steps, next, exits } = unitOf(graph, id);
  if (next === null && !outputsOf(graph, id).some((o) => o.handle === 'next')) {
    const open = outline(graph).filter((p) => steps.has(p.source) && targetAt(graph, p) === null);
    if (open.length > 0) {
      // Its own free paths first
      return [...open.filter((p) => p.source === id), ...open.filter((p) => p.source !== id)].map((p) => [p]);
    }
  }
  const points = exits.length > 0 ? exits : incomingPoints(graph, id);
  return points.length > 0 ? [points] : [];
}

/** How many steps move, are cut or copied when these are chosen. */
export function stepsWith(graph: Graph, ids: string[]): Set<string> {
  return new Set(unitsOf(graph, ids).flatMap((u) => [...u.steps]));
}

function setTargets(graph: Graph, points: Point[], target: string | null): Graph {
  return points.reduce((g, p) => setTarget(g, p, target), graph);
}

/** Close the gap where the steps were. They are still there, but nothing leads to them. */
function takeOut(graph: Graph, units: Unit[]): Graph {
  return units.reduce((g, u) => setTargets(g, incomingPoints(g, u.id), u.next === null ? null : targetAt(g, u.exits[0])), graph);
}

function without(graph: Graph, units: Unit[]): Graph {
  const gone = new Set(units.flatMap((u) => [...u.steps]));
  const rest = takeOut(graph, units);
  return {
    ...rest,
    nodes: rest.nodes.filter((n) => !gone.has(n.id)),
    edges: rest.edges.filter((e) => !gone.has(e.source) && !gone.has(e.target)),
  };
}

/** Why steps can't go to a place: they're there already, they would come after themselves, something follows that can't, or a loop. */
export type Obstacle = 'here' | 'itself' | 'end' | 'loop';

/** Tries places for steps, one after the other in the order they have now. */
export function moving(graph: Graph, ids: string[]): { steps: Set<string>; to: (point: Point) => Graph | Obstacle } {
  const units = unitsOf(graph, ids);
  return { steps: new Set(units.flatMap((u) => [...u.steps])), to: (point) => put(graph, units, point) };
}

/** Null when that isn't possible or changes nothing. */
export function moveSteps(graph: Graph, ids: string[], point: Point): Graph | null {
  return changed(moving(graph, ids).to(point));
}

const changed = (result: Graph | Obstacle): Graph | null => (typeof result === 'string' ? null : result);

function put(graph: Graph, units: Unit[], place: Point): Graph | Obstacle {
  // Behind a step that moves is where that step was
  const own = units.find((u) => u.exits.length === 1 && pointKey(u.exits[0]) === pointKey(place));
  const before = own ? incomingPoints(graph, own.id) : [];
  const point = before.length === 1 ? before[0] : place;
  if (units.length === 0 || units.some((u) => u.steps.has(point.source))) {
    return 'here';
  }
  // Nothing can be put behind itself
  if (units.some((u, i) => u.below.has(point.source) || units.slice(0, i).some((above) => u.below.has(above.id)))) {
    return 'itself';
  }
  let result = takeOut(graph, units);
  const after = targetAt(result, point);
  // "Stop" can't have anything after it
  if (units.some((u, i) => u.exits.length === 0 && (after !== null || i < units.length - 1))) {
    return 'end';
  }
  if (after !== null && units.some((u) => u.below.has(after))) {
    return 'itself';
  }
  let from = [point];
  for (const unit of units) {
    result = setTargets(result, from, unit.id);
    from = unit.exits;
  }
  result = setTargets(result, from, after);
  const lines = (g: Graph): string => allPoints(g).map((p) => targetAt(g, p)).join();
  return lines(result) === lines(graph) ? 'here' : keepingLoops(graph, result) === null ? 'loop' : result;
}

/**
 * Move steps to the next possible place above or below, through the paths.
 *
 * @param skips whether to go past a place, with what is in the way there or null
 */
export function shiftSteps(graph: Graph, ids: string[], direction: 1 | -1, skips: (point: Point, why: Obstacle | null) => boolean = () => false): Graph | null {
  const units = unitsOf(graph, ids, trunkOf);
  if (units.length === 0) {
    return null;
  }
  const running = reachableFrom(graph, graph.entry);
  const points = outline(graph).filter((p) => p.source === START || running.has(p.source));
  const [first, last] = [units[0], units[units.length - 1]];
  const top = points.findIndex((p) => targetAt(graph, p) === first.id);
  const end = last.exits.length > 0 ? pointKey(last.exits[0]) : null;
  const bottom = points.findIndex((p) => (end === null ? targetAt(graph, p) === last.id : pointKey(p) === end));
  const places = direction === 1 ? points.slice(bottom + 1) : points.slice(0, top === -1 ? undefined : top).reverse();
  for (const place of places) {
    const result = put(graph, units, place);
    if (!skips(place, typeof result === 'string' ? result : null) && typeof result !== 'string') {
      return result;
    }
  }
  return null;
}

/** Copied steps, independent of the workflow they came from. */
export interface Clip {
  format: 'mageos-workflow-steps/1';
  entityType: string;
  steps: Record<string, StepNode>;
  entry: string;
  /** Outputs that what follows is connected to, as keys of points. */
  ends?: string[];
  /** Own names and remarks of the steps. */
  labels?: Record<string, { title?: string; note?: string }>;
  /** Notes that belong to them. */
  notes?: Array<{ id: string; step?: string; x: number; y: number; width: number; text: string }>;
}

/** @param alone leave out the paths of a check or split */
export function copySteps(graph: Graph, ids: string[], entityType: string, alone = false): Clip | null {
  const units: Unit[] = alone
    ? ids.filter((id) => findStep(graph, id)).map((id) => ({ ...unitOf(graph, id), steps: new Set([id]) }))
    : unitsOf(graph, ids);
  if (units.length === 0) {
    return null;
  }
  // What ends a path can only be the last one
  const chain = units.filter((_, i) => i === 0 || units[i - 1].exits.length > 0);
  const chosen = readingOrder(graph).filter((id) => chain.some((u) => u.steps.has(id)));
  let piece: Graph = { ...graph, edges: graph.edges.filter((e) => chain.some((u) => u.steps.has(e.source) && u.steps.has(e.target))) };
  for (const [i, unit] of chain.entries()) {
    piece = setTargets(piece, unit.exits, chain[i + 1]?.id ?? null);
  }
  return {
    format: 'mageos-workflow-steps/1',
    entityType,
    steps: Object.fromEntries(chosen.map((id) => [id, withTargets((findStep(piece, id) as GraphNode).data.step, piece, id)])),
    entry: chain[0].id,
    ...(alone ? {} : { ends: chain[chain.length - 1].exits.map(pointKey) }),
  };
}

/** Copy steps and take exactly these out. */
export function cutSteps(graph: Graph, ids: string[], entityType: string): { graph: Graph; clip: Clip } | null {
  const clip = copySteps(graph, ids, entityType);
  if (clip === null) {
    return null;
  }
  return { clip, graph: without(graph, unitsOf(graph, Object.keys(clip.steps))) };
}

export function parseClip(text: string): Clip | null {
  try {
    const clip = JSON.parse(text) as Clip;
    return clip?.format === 'mageos-workflow-steps/1' && clip.steps && clip.entry in clip.steps
      ? clip
      : null;
  } catch {
    return null;
  }
}

/** How many loops of the copied steps are inside each other. */
export function loopLevels({ steps }: Clip): number {
  const levels = (id: string | null, seen: Set<string>): number => {
    if (id === null || !(id in steps) || seen.has(id)) {
      return 0;
    }
    seen.add(id);
    const { body = null, ...ways } = getStepEdges(steps[id]);
    return Math.max(steps[id].type === 'foreach' ? 1 + levels(body, new Set()) : 0, ...Object.values(ways).map((way) => levels(way, seen)));
  };
  return Math.max(...Object.keys(steps).map((id) => levels(id, new Set())));
}

/** Paste copied steps at a point, or at several that lead to the same step. Null when what follows there can't follow them. */
export function pasteSteps(
  graph: Graph,
  clip: Clip,
  place: Point | Point[],
  config: MountConfig,
): { graph: Graph; ids: string[] } | null {
  const points = Array.isArray(place) ? place : [place];
  const next = targetAt(graph, points[0]);
  let result = graph;
  const names = new Map<string, string>();
  for (const key of Object.keys(clip.steps)) {
    const id = nextStepKey(result);
    names.set(key, id);
    result = { ...result, nodes: [...result.nodes, makeNode(id, clip.steps[key], config)] };
  }
  // Values of copied steps refer to each other by key
  result = {
    ...result,
    nodes: result.nodes.map((n) =>
      [...names.values()].includes(n.id)
        ? { ...n, data: { ...n.data, step: renameReferences(n.data.step, names) } }
        : n,
    ),
  };
  for (const [key, step] of Object.entries(clip.steps)) {
    for (const [handle, target] of Object.entries(getStepEdges(step))) {
      const renamed = target === null ? undefined : names.get(target);
      if (renamed !== undefined) {
        result = setTarget(result, { source: names.get(key) as string, handle }, renamed);
      }
    }
  }
  const first = names.get(clip.entry) as string;
  if (next !== null) {
    const ends = clip.ends?.map(parsePoint).map((p) => ({ ...p, source: names.get(p.source) ?? '' })) ?? unitOf(result, first).exits;
    if (ends.length === 0) {
      return null;
    }
    result = setTargets(result, ends, next);
  }
  return { graph: setTargets(result, points, first), ids: [...names.values()] };
}

/** Every point from top to bottom, path by path. What follows where paths meet comes after all of them. */
export function outline(graph: Graph): Point[] {
  return traverse(graph).points;
}

/** The steps in the same order, those that aren't connected last. */
export function readingOrder(graph: Graph): string[] {
  return traverse(graph).steps;
}

function traverse(graph: Graph): { points: Point[]; steps: string[] } {
  const missing = new Map<string, number>();
  for (const point of allPoints(graph)) {
    const target = targetAt(graph, point);
    if (target !== null) {
      missing.set(target, (missing.get(target) ?? 0) + 1);
    }
  }
  const points: Point[] = [];
  const steps: string[] = [];
  const enter = (id: string): void => {
    steps.push(id);
    for (const { source, handle } of outputsOf(graph, id)) {
      visit({ source, handle });
    }
  };
  const visit = (point: Point): void => {
    points.push(point);
    const target = targetAt(graph, point);
    if (target !== null) {
      missing.set(target, (missing.get(target) as number) - 1);
      if (missing.get(target) === 0) {
        enter(target);
      }
    }
  };
  const loose = graph.nodes.filter((n) => !missing.has(n.id));
  visit(START_POINT);
  loose.forEach((n) => enter(n.id));
  return { points, steps };
}

function withEntry(graph: Graph, entry: string | null): Graph {
  return { ...graph, entry };
}

function makeEdge(point: Point, target: string): GraphEdge {
  return {
    id: `${point.source}::${point.handle}`,
    source: point.source,
    target,
    sourceHandle: point.handle,
  };
}

/** A copy of the step that leads where the graph says. */
function withTargets(step: StepNode, graph: Graph, id: string): StepNode {
  const copy = structuredClone(step);
  for (const { handle, target } of outputsOf(graph, id)) {
    if (handle.startsWith('case:')) {
      const key = handle.slice('case:'.length);
      copy.cases = (copy.cases ?? []).map((c) => (c.key === key ? { ...c, next: target } : c));
    } else {
      copy[handle] = target;
    }
  }
  return copy;
}

function renameReferences(step: StepNode, names: Map<string, string>): StepNode {
  // A copied function is literal source. Only its named inputs refer to the copied steps.
  if (step.action === 'flow.run_code') {
    if (typeof step.config?.inputs !== 'string') return step;
    const inputs = step.config.inputs.replace(/\bsteps\.([\w-]+)\./g, (original, key: string) => names.has(key) ? 'steps.' + names.get(key) + '.' : original);
    return { ...step, config: { ...step.config, inputs } };
  }
  let json = JSON.stringify(step);
  for (const [from, to] of names) {
    json = json.replace(new RegExp(`\\bsteps\\.${from}(?![\\w-])`, 'g'), `steps.@${to}`);
  }
  return JSON.parse(json.replace(/steps\.@/g, 'steps.')) as StepNode;
}

/** Match the same keys that the step menu uses when moving and pasting. */
export const stepChoice = (step: StepNode): string => step.type === 'action' ? 'action:' + step.action : step.type;
export const NOT_IN_LOOPS: readonly string[] = ['delay', 'wait', 'approval', 'action:flow.run_code'];

function loopBody(graph: Graph, loop: string): Set<string> {
  return reachableFrom(graph, targetAt(graph, { source: loop, handle: 'body' }));
}

/** Steps that can't be where they are: pausing inside a loop, or shared by a loop and the steps around it. */
export function misplacedInLoops(graph: Graph): string[] {
  const wrong = new Set<string>();
  const nested = new Set<string>();
  for (const loop of graph.nodes.filter((n) => n.data.step.type === 'foreach')) {
    const body = loopBody(graph, loop.id);
    for (const id of body) {
      const outside = (p: Point): boolean =>
        !body.has(p.source) && !(p.source === loop.id && p.handle === 'body');
      const step = findStep(graph, id)?.data.step;
      const type = step ? stepChoice(step) : '';
      if (NOT_IN_LOOPS.includes(type) || nested.has(id) || incomingPoints(graph, id).some(outside)) {
        wrong.add(id);
      }
      if (type === 'foreach') nested.add(id);
    }
  }
  return [...wrong];
}

/** Null unless the change leaves every loop in order. */
export function keepingLoops(before: Graph, after: Graph | null): Graph | null {
  return after !== null && misplacedInLoops(after).length <= misplacedInLoops(before).length ? after : null;
}

/** For another kind of record: conditions belong to one. */
export function withoutConditions(graph: Graph): Graph {
  return {
    ...graph,
    nodes: graph.nodes.map((n) => {
      const { step } = n.data;
      return step.type === 'branch' || step.type === 'switch'
        ? {
            ...n,
            data: {
              ...n.data,
              step: {
                ...step,
                ...(step.type === 'branch' ? { conditions_serialized: null } : {}),
                ...(step.cases ? { cases: step.cases.map((c) => ({ ...c, conditions_serialized: null })) } : {}),
              },
            },
          }
        : n;
    }),
  };
}
