/**
 * Pure overlay math: given execution step rows or a dry-run trace, compute the
 * node tints, taken-edge ids, and per-step durations the viewer paints on the
 * graph. No React, no DOM — unit-testable.
 *
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { Check } from './flow/api';

export interface ExecutionStepRow {
  step_key: string;
  status: string;
  started_at: string | null;
  finished_at: string | null;
  edge_taken: string | null;
  error_summary: string | null;
  /** Only for steps outside of loops, and only for people who may see the record of the run. */
  resume_at?: string | null;
  /** What happened in words, such as who approved. */
  note?: string;
  checks?: { title: string; checks: Check[] }[];
  /** Attempts that failed, oldest first, the last one included. */
  attempts?: { at: string; error: string; continued_by: string | null; continued_at: string | null }[];
}

/** The same words as in the lists of the shop, see RunSummary. */
export interface RunResult {
  level: 'done' | 'nothing' | 'problem' | 'waiting' | 'canceled';
  text: string;
}

/** Everything the picture of a run shows. */
export interface RunPath {
  /** What it did, or why nothing happened, in one sentence. */
  result?: RunResult | null;
  /** pending, running, waiting, complete, skipped, failed or cancelled */
  status: string;
  waiting_for: string | null;
  /** Those of the start. */
  conditions: Check[];
  steps: ExecutionStepRow[];
}

/** Milliseconds between two ISO dates, or null. */
export function durationMs(startedAt: string | null, finishedAt: string | null): number | null {
  if (!startedAt || !finishedAt) {
    return null;
  }
  const start = Date.parse(startedAt);
  const end = Date.parse(finishedAt);
  if (Number.isNaN(start) || Number.isNaN(end)) {
    return null;
  }
  return Math.max(0, end - start);
}
