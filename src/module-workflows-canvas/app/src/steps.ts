/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { groupedReport, queryOutput } from './flow/reports';
import { references } from './flow/references';
import { blankCase } from './switchCases';
import type { ConfigField, Graph, MountConfig, PaletteAction, StepNode, StepType } from './types';

let nodeSeq = 0;

/** A new step key: s<n>, neither used nor still mentioned. A value of a deleted step must not turn into one of the new step. */
export function nextStepKey(graph: Graph): string {
  const used = new Set(graph.nodes.flatMap(({ id, data }) => [id, ...references(data.step).flatMap((path) => /^steps\.([\w-]+)/.exec(path)?.[1] ?? [])]));
  do {
    nodeSeq += 1;
  } while (used.has(`s${nodeSeq}`));
  return `s${nodeSeq}`;
}

/** What a step looks like right after it was added. */
export function blankStep(type: StepType, action?: string): StepNode {
  switch (type) {
    case 'action':
      return { type: 'action', action: action ?? '', config: {}, next: null };
    case 'delay':
      return { type: 'delay', config: { duration: 'PT1H' }, next: null };
    case 'branch':
      return { type: 'branch', conditions_serialized: null, on_true: null, on_false: null };
    case 'wait':
      return {
        type: 'wait',
        config: { event: '', timeout: 'P1D' },
        on_event: null,
        on_timeout: null,
      };
    case 'switch':
      return { type: 'switch', cases: [blankCase('case_1'), blankCase('case_2')], default: null };
    case 'foreach':
      return { type: 'foreach', list: '', config: { stop_on_overflow: true }, body: null, next: null };
    case 'approval':
      return {
        type: 'approval',
        config: { title: '', timeout: 'P7D' },
        on_approved: null,
        on_rejected: null,
        on_timeout: null,
      };
    case 'stop':
    default:
      return { type: 'stop' };
  }
}

/** A count includes every match, without a list or a first record for later steps. */
export function countsOnly(code?: string, settings?: Record<string, unknown>): boolean {
  return !!code?.startsWith('data.find_') && settings?.result === 'count';
}

/** Only the choices that affect available outputs. Exclude filters, recipients and other user input. */
export function outputSettings(step: StepNode): Record<string, string> {
  if (step.action && groupedReport(step.action) && step.config?.report_mode === 'query') return queryOutput(step);
  if (step.action === 'flow.run_code' && typeof step.config?.outputs === 'string') return { outputs: step.config.outputs };
  if (countsOnly(step.action, step.config)) return { result: 'count' };
  if (step.action === 'data.find_orders' && step.config?.result === 'with_lines') return { result: 'with_lines' };
  const comparison = step.config?.comparison;
  if (step.action === 'data.sales_figures' && typeof comparison === 'string'
    && ['previous_period', 'previous_month', 'previous_year', 'custom'].includes(comparison)) {
    return { comparison };
  }
  return {};
}

/** What an action says about itself, also one that this person may only look at. */
export function actionOf(config: MountConfig, code: string | undefined): PaletteAction | undefined {
  return config.actionsMeta.find((a) => a.code === code) ?? config.actionsToRead?.find((a) => a.code === code);
}

export function mayUse(config: MountConfig, step: StepNode): boolean {
  return step.type !== 'action' || !(config.actionsToRead ?? []).some((a) => a.code === step.action);
}

/** The settings of an action, none for other steps. */
export function formOf(config: MountConfig, code: string | undefined): ConfigField[] {
  return actionOf(config, code)?.configForm ?? [];
}

/** Whether a switch is on. Templates and older workflows store it as a text. */
export function isTurnedOn(value: unknown): boolean {
  return !['', '0', 'false'].includes(String(value ?? ''));
}

/** Whether an action node references a code the server did not register. */
export function isDegraded(step: StepNode, actions: MountConfig['actions']): boolean {
  if (step.type !== 'action') {
    return false;
  }
  const code = String(step.action ?? '');
  return code === '' || !(code in actions);
}
