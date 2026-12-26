/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { initMeta, type EditableMeta } from '../workflowMeta';
import { toDefinition, toGraph } from '../mapping';
import type { Definition, Graph, MountConfig, UiBlock, WorkflowMeta } from '../types';
import type { XY } from './tidy';
import type { SegmentSuggestion } from './segmentRules';

/** A sticky note on the canvas. */
export interface Note extends XY {
  id: string;
  /** The step it belongs to. Its place is measured from there. */
  step?: string;
  text: string;
  /** It's as high as its text. */
  width: number;
}

/**
 * Everything undo, saving and the test run work on. One object, so a change of
 * the trigger is undone the same way as a moved step.
 */
export interface Doc {
  meta: EditableMeta;
  /** Conditions of the start: "only run if". */
  conditions: string | null;
  /** Settings of the start, see TriggerMeta.fields */
  startConfig: Record<string, unknown>;
  /** Editor only. Never part of definitionOf, tests or exports. */
  triggerSuggestion?: { segment?: SegmentSuggestion };
  graph: Graph;
  notes: Note[];
  /** Own names and remarks of steps. */
  labels: Record<string, { title?: string; note?: string }>;
  /** What the AI or an opened file left for the merchant. Isn't stored. */
  todo?: string[];
}

export function docFrom(config: MountConfig, workflow: WorkflowMeta): Doc {
  const definition = workflow.definition as Definition;
  const canvas = (definition.ui?.canvas ?? {}) as { notes?: Note[] };
  const labels: Doc['labels'] = {};
  for (const [id, node] of Object.entries(definition.ui?.nodes ?? {})) {
    const title = typeof node.title === 'string' ? node.title : undefined;
    const note = typeof node.note === 'string' ? node.note : undefined;
    if (title !== undefined || note !== undefined) {
      labels[id] = { title, note };
    }
  }
  return {
    meta: initMeta(workflow),
    conditions: workflow.conditionsSerialized,
    // PHP writes an empty one as []
    startConfig: Array.isArray(definition.trigger_config) ? {} : (definition.trigger_config ?? {}),
    graph: toGraph(definition, config),
    notes: Array.isArray(canvas.notes) ? canvas.notes : [],
    labels,
  };
}

/** The editor places the cards itself, so only names, remarks and notes are stored with the steps. */
export function definitionOf(doc: Doc): Definition {
  const ui: UiBlock = {};
  const named = doc.graph.nodes.flatMap(({ id }) => (doc.labels[id]?.title || doc.labels[id]?.note ? [[id, doc.labels[id]] as const] : []));
  if (named.length > 0) {
    ui.nodes = Object.fromEntries(named);
  }
  if (doc.notes.length > 0) {
    ui.canvas = { notes: doc.notes };
  }
  return { ...toDefinition(doc.graph), ...(Object.keys(doc.startConfig).length > 0 ? { trigger_config: doc.startConfig } : {}), ...(Object.keys(ui).length > 0 ? { ui } : {}) };
}

export function fingerprint(doc: Doc): string {
  return JSON.stringify([doc.meta, doc.conditions, definitionOf(doc)]);
}
