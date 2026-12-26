/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from './i18n';
import type { EdgeMap, StepNode } from './types';

/**
 * The step's full declared edge map, read from step data — a faithful port of
 * PHP Definition::getStepEdges (F1). This MUST stay byte-identical in naming to
 * the server helper: consumers (mapping, overlay, plain language) route on
 * these exact edge names.
 *
 *   action/delay => { next }
 *   branch       => { on_true, on_false }
 *   wait         => { on_event, on_timeout }
 *   switch       => { 'case:<key>': …, …, default }
 *   approval     => { on_approved, on_rejected, on_timeout }
 *   stop         => {}
 */
export function getStepEdges(step: StepNode): EdgeMap {
  const edge = (v: unknown): string | null =>
    v !== undefined && v !== null ? String(v) : null;

  switch (step.type) {
    case 'action':
    case 'delay':
      return { next: edge(step.next) };
    case 'branch':
      return { on_true: edge(step.on_true), on_false: edge(step.on_false) };
    case 'foreach':
      return { body: edge(step.body), next: edge(step.next) };
    case 'wait':
      return { on_event: edge(step.on_event), on_timeout: edge(step.on_timeout) };
    case 'approval':
      return {
        on_approved: edge(step.on_approved),
        on_rejected: edge(step.on_rejected),
        on_timeout: edge(step.on_timeout),
      };
    case 'switch': {
      const edges: EdgeMap = {};
      for (const c of step.cases ?? []) {
        if (c && typeof c === 'object' && typeof c.key === 'string') {
          edges[`case:${c.key}`] = edge(c.next);
        }
      }
      edges.default = edge(step.default);
      return edges;
    }
    case 'stop':
    default:
      return {};
  }
}

/** The names of all ways out of a step, whether they lead anywhere or not. */
export function edgeHandles(step: StepNode): string[] {
  return Object.keys(getStepEdges(step));
}

/**
 * Human label for an edge name, for edge rendering. Resolved through t() at
 * call time (the phrase map is installed before anything renders); the EDGE
 * NAMES themselves are machine values and never translated.
 *
 * @param step knows how somebody called its paths
 */
export function edgeLabel(edgeName: string, step?: StepNode): string {
  switch (edgeName) {
    case 'next':
      return '';
    case 'body':
      return t('For each item');
    case 'on_true':
      return t('Yes');
    case 'on_false':
      return t('No');
    case 'on_event':
      return t('It happened');
    case 'on_timeout':
      return t('Time is up');
    case 'on_approved':
      return t('Approved');
    case 'on_rejected':
      return t('Rejected');
    case 'default':
      return t('Everything else');
    default:
      return edgeName.startsWith('case:') ? pathName(edgeName.slice('case:'.length), step) : edgeName;
  }
}

function pathName(key: string, step: StepNode | undefined): string {
  return caseName(key, step?.cases?.find((c) => c.key === key)?.label);
}

/** Paths are stored by a key without spaces. "case_2" is one without a name. */
export function caseName(key: string, label?: string | null): string {
  if (label) {
    return label;
  }
  const numbered = /^(?:case|path)_(\d+)$/.exec(key);
  return numbered ? `${t('Path')} ${numbered[1]}` : key.replace(/_/g, ' ');
}
