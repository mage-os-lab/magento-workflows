/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { caseName } from './edges';
import { t } from './i18n';
import { inRange, moveItem, removeAt, replaceAt } from './listEdit';
import { plainLetters } from './plainLetters';
import type { Graph, GraphEdge, StepNode, SwitchCase } from './types';

/**
 * The paths of "Split into several paths". A path is a case of the step and a
 * line that leaves it, and the name of the case is part of the line: both
 * change together. The server checks the same rules, see
 * Definition::assertSwitchStep().
 */

/** The server's case-key grammar (Definition::assertSwitchStep). */
const CASE_KEY_PATTERN = /^[a-zA-Z0-9_\-]{1,64}$/;

/** Longest key the server accepts. */
const CASE_KEY_MAX_LENGTH = 64;

export interface CaseOpResult {
  graph: Graph;
  /** For the person who tried it. Null when it worked, or when there is nothing to do. */
  error: string | null;
}

export function isValidCaseKey(key: unknown): boolean {
  return typeof key === 'string' && CASE_KEY_PATTERN.test(key);
}

/** The server only takes plain letters: "Größe" becomes "Groesse", "déjà vu" "dejavu". */
export function sanitizeCaseKey(raw: string): string {
  return plainLetters(raw)
    .replace(/[^a-zA-Z0-9_-]/g, '')
    .slice(0, CASE_KEY_MAX_LENGTH);
}

/** The step's case list, tolerant of a hand-edited definition. */
export function casesOf(step: StepNode | null | undefined): SwitchCase[] {
  return step && Array.isArray(step.cases) ? step.cases : [];
}

/** `case_<n>`: the first such key not already used by the step. */
export function nextCaseKey(cases: readonly SwitchCase[]): string {
  const used = new Set(cases.map((c) => String(c?.key ?? '')));
  let n = cases.length + 1;
  while (used.has(`case_${n}`)) {
    n += 1;
  }
  return `case_${n}`;
}

/** Without conditions it always fits. */
export function blankCase(key: string): SwitchCase {
  return { key, conditions_serialized: null, next: null };
}

/** Append a new case with a generated key. */
export function addCase(
  graph: Graph,
  stepKey: string,
): CaseOpResult {
  const step = stepOf(graph, stepKey);
  if (!step || step.type !== 'switch') {
    return { graph, error: null };
  }
  const cases = casesOf(step);
  return {
    graph: withCases(graph, stepKey, step, [...cases, blankCase(nextCaseKey(cases))]),
    error: null,
  };
}

/** The last one stays: the server takes no step without paths. */
export function removeCase(
  graph: Graph,
  stepKey: string,
  index: number,
): CaseOpResult {
  const step = stepOf(graph, stepKey);
  if (!step || step.type !== 'switch') {
    return { graph, error: null };
  }
  const cases = casesOf(step);
  if (!inRange(cases, index)) {
    return { graph, error: null };
  }
  if (cases.length === 1) {
    return { graph, error: t('One path has to stay.') };
  }
  const removedKey = String(cases[index]?.key ?? '');
  const next = withCases(graph, stepKey, step, removeAt(cases, index));
  return {
    graph: {
      ...next,
      edges: next.edges.filter(
        (e) => !(e.source === stepKey && e.sourceHandle === `case:${removedKey}`),
      ),
    },
    error: null,
  };
}

/**
 * Any text is a name. The key follows as far as it can, for texts that only know
 * the key. Conditions, and where the path leads to, go along.
 */
export function renameCase(graph: Graph, stepKey: string, index: number, name: string): Graph {
  const step = stepOf(graph, stepKey);
  const cases = casesOf(step);
  const old = cases[index];
  if (step?.type !== 'switch' || !old) {
    return graph;
  }
  const wanted = sanitizeCaseKey(name.replace(/\s+/g, '_'));
  const key = isValidCaseKey(wanted) && !cases.some((c, i) => i !== index && c.key === wanted) ? wanted : old.key;
  const { label, ...others } = old;
  const named = caseName(key) === name ? { ...others, key } : { ...others, key, label: name };
  if (key === old.key && (named as SwitchCase).label === label) {
    return graph;
  }
  const next = withCases(graph, stepKey, step, replaceAt(cases, index, named));
  return { ...next, edges: rehandle(next.edges, stepKey, old.key, key) };
}

/** The first path that fits is taken, so the order matters. */
export function moveCase(
  graph: Graph,
  stepKey: string,
  index: number,
  delta: number,
): CaseOpResult {
  const step = stepOf(graph, stepKey);
  if (!step || step.type !== 'switch') {
    return { graph, error: null };
  }
  const cases = casesOf(step);
  const moved = moveItem(cases, index, delta);
  if (moved === cases) {
    return { graph, error: null };
  }
  return { graph: withCases(graph, stepKey, step, moved), error: null };
}

// ---- internals ----------------------------------------------------------

function stepOf(graph: Graph, stepKey: string): StepNode | null {
  return graph.nodes.find((n) => n.id === stepKey)?.data.step ?? null;
}

/**
 * Commit a new case list onto the node, refreshing the node summary (it counts
 * cases) so the canvas label never lags the panel.
 */
function withCases(
  graph: Graph,
  stepKey: string,
  step: StepNode,
  cases: SwitchCase[],
): Graph {
  const next: StepNode = { ...step, cases };
  return {
    ...graph,
    nodes: graph.nodes.map((n) =>
      n.id === stepKey
        ? { ...n, data: { ...n.data, step: next } }
        : n,
    ),
  };
}

/** Re-point the step's `case:<old>` edge (id, handle and label) at `<new>`. */
function rehandle(
  edges: GraphEdge[],
  stepKey: string,
  oldKey: string,
  newKey: string,
): GraphEdge[] {
  const from = `case:${oldKey}`;
  const to = `case:${newKey}`;
  return edges.map((e) =>
    e.source === stepKey && e.sourceHandle === from
      ? { ...e, id: `${stepKey}::${to}`, sourceHandle: to }
      : e,
  );
}
