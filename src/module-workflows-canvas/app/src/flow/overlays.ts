/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { outputsOf, START, START_POINT, parsePoint, pointKey } from './flow';
import type { Graph } from '../types';
import { roughDuration } from '../duration';
import { durationMs, type ExecutionStepRow, type RunPath } from '../overlay';
import { plural, t } from '../i18n';
import type { TestResult } from './api';

export type Mark = 'done' | 'skipped' | 'failed' | 'waiting' | 'new' | 'changed';

/** What a test or a real run did, or what a version changed, drawn onto the flow. */
export interface RunOverlay {
  marks: Record<string, { mark: Mark; text: string }>;
  taken: Set<string>;
  started: boolean;
}

const RANK: Mark[] = ['failed', 'waiting', 'done', 'skipped'];

/** A step in a loop reports once per item. The card shows the most important one. */
function put(marks: RunOverlay['marks'], id: string, mark: Mark, text: string): void {
  const known = marks[id];
  if (!known || RANK.indexOf(mark) < RANK.indexOf(known.mark)) {
    marks[id] = { mark, text };
  }
}

/** Only branches and loops say where they went. Everything else is a line between two steps that ran. */
function followLines(overlay: RunOverlay, graph: Graph, wasReached: (id: string) => boolean): RunOverlay {
  const routed = new Set([...overlay.taken].map((key) => parsePoint(key).source));
  for (const edge of graph.edges) {
    if ((!routed.has(edge.source) || edge.sourceHandle === 'body') && wasReached(edge.source) && wasReached(edge.target)) {
      overlay.taken.add(pointKey({ source: edge.source, handle: edge.sourceHandle }));
    }
  }
  return overlay;
}

/** The answer of a check. No is no mistake, but also nothing to celebrate. */
export function answerOf(edge: string | null): { mark: Mark; text: string } | null {
  return edge === 'on_true' ? { mark: 'done', text: t('Yes, it fits.') } : edge === 'on_false' ? { mark: 'skipped', text: t('No, it doesn’t fit.') } : null;
}

export function testMark(status: string): Mark {
  return /fail|error|invalid/.test(status) ? 'failed' : /skip|stops/.test(status) ? 'skipped' : 'done';
}

export function overlayOfTest(result: TestResult, graph: Graph): RunOverlay {
  const overlay: RunOverlay = { marks: {}, taken: new Set(), started: result.matched };
  // A real run ends before these
  const reached = new Set(result.steps.filter((s) => !/stops/.test(s.status)).map((s) => s.step_key));
  for (const step of result.steps) {
    const mark = testMark(step.status);
    put(overlay.marks, step.step_key, mark === 'done' ? (answerOf(step.edge_taken)?.mark ?? mark) : mark, step.would ?? '');
    if (step.edge_taken && reached.has(step.step_key) && testMark(step.status) !== 'failed') {
      overlay.taken.add(pointKey({ source: step.step_key, handle: step.edge_taken }));
    } else if (!step.edge_taken && reached.has(step.step_key) && ['wait', 'approval', 'branch', 'switch'].includes(step.type)) {
      outputsOf(graph, step.step_key).forEach((point) => overlay.taken.add(pointKey(point))); // all of them are possible
    }
  }
  followLines(overlay, graph, (id) => reached.has(id));
  if (result.steps.length > 0) {
    overlay.taken.add(pointKey(START_POINT));
  }
  if ((result.conditions ?? []).length > 0) {
    overlay.marks[START] = result.matched ? { mark: 'done', text: t('It fits your conditions') } : { mark: 'skipped', text: t('It doesn’t fit your conditions') };
  }
  return overlay;
}

const RUN_MARKS: Record<string, Mark> = { complete: 'done', failed: 'failed', skipped: 'skipped' };

export function overlayOfRun({ steps: rows, conditions, status, waiting_for }: RunPath, graph: Graph): RunOverlay {
  const overlay: RunOverlay = { marks: {}, taken: new Set(), started: true };
  const byStep = new Map<string, ExecutionStepRow[]>();
  for (const row of rows) {
    const known = byStep.get(row.step_key);
    if (known) {
      known.push(row);
    } else {
      byStep.set(row.step_key, [row]);
    }
  }
  const texts = new Map([...byStep].map(([id, items]) => [id, items.length > 1 ? describeItems(items) : describeOutcome(items[0], waiting_for === 'approval')]));
  for (const row of rows) {
    const text = texts.get(row.step_key) ?? '';
    const answer = byStep.get(row.step_key)?.length === 1 && row.status === 'complete' ? answerOf(row.edge_taken) : null;
    put(overlay.marks, row.step_key, answer?.mark ?? RUN_MARKS[row.status] ?? 'waiting', text);
    if (row.edge_taken) {
      overlay.taken.add(pointKey({ source: row.step_key, handle: row.edge_taken }));
    }
  }
  followLines(overlay, graph, (id) => byStep.has(id));
  if (rows.length > 0) {
    overlay.taken.add(pointKey(START_POINT));
  }
  if (conditions.length > 0) {
    overlay.marks[START] = status === 'skipped' ? { mark: 'skipped', text: t('It didn’t fit your conditions.') } : { mark: 'done', text: t('It fit your conditions.') };
  }
  return overlay;
}

/** A step in a loop: how many items it worked for */
function describeItems(rows: ExecutionStepRow[]): string {
  const failed = rows.filter((r) => r.status === 'failed');
  return failed.length === 0
    ? plural(rows.length, t('Done'), t('Done for %1 items'))
    : `${t('Failed for %1 of %2 items:').replace('%1', String(failed.length)).replace('%2', String(rows.length))} ${failed[0].error_summary ?? ''}`;
}

function describeOutcome(row: ExecutionStepRow, isDecision: boolean): string {
  switch (row.status) {
    case 'complete':
      return answerOf(row.edge_taken)?.text ?? [t('Done'), roughDuration(durationMs(row.started_at, row.finished_at))].filter(Boolean).join(', ');
    case 'failed':
      return row.error_summary ? `${t('Failed:')} ${row.error_summary}` : t('Failed');
    case 'skipped':
      return row.error_summary ? `${t('Skipped:')} ${row.error_summary}` : t('Skipped');
    case 'running':
      return t('Running');
    default: {
      const attempt = row.attempts?.[row.attempts.length - 1];
      if (attempt && attempt.continued_at === null) {
        return `${t('Didn’t work yet:')} ${attempt.error}`;
      }
      return isDecision ? t('Needs a decision') : t('Waiting');
    }
  }
}
