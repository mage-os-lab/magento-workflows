/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { Definition, MountConfig, TemplateSetup, WorkflowMeta } from '../types';
import type { VersionFields } from './api';
import { definitionOf, docFrom, type Doc } from './doc';

/** The format of "Save as file" in the list, see WorkflowExporter. */
const FORMAT = 'mageos-workflow-export/1';

/** A workflow as a file, with changes that aren't live yet. */
export function toFile(doc: Doc, { loopGuardDepth, fanOutRelation, fanOutCap, aggregation }: WorkflowMeta): string {
  const { meta } = doc;
  return `${JSON.stringify(
    {
      format: FORMAT,
      name: meta.name,
      entity_type: meta.entityType,
      trigger_type: meta.triggerType,
      trigger_ref: meta.triggerRef,
      conditions_serialized: doc.conditions || null,
      definition: definitionOf(doc),
      loop_guard_depth: loopGuardDepth,
      ...(fanOutRelation ? { fan_out: { relation: fanOutRelation, ...(Number(fanOutCap) > 0 ? { cap: Number(fanOutCap) } : {}) } } : {}),
      ...(aggregation ? { aggregation } : {}),
    },
    null,
    2,
  )}\n`;
}

/** A template with the answers filled in, or the defaults where there are none yet. */
export function fromTemplate(template: TemplateSetup, answers: Record<string, unknown>, config: MountConfig): Doc | null {
  const fill = (node: unknown, key = ''): unknown => {
    if (typeof node === 'string') {
      // Without an answer there is no key: "{{ secrets. }}" can't be read
      return node.replace(/\{\{\s*secrets\.%param\.([a-z0-9_]+)%\s*\}\}/g, (key, name: string) => (String(answers[name] ?? '') === '' ? '' : key)).replace(/%param\.([a-z0-9_]+)%/g, (_, name: string) => {
        const answer = String(answers[name] ?? '');
        // Conditions are JSON inside JSON
        return key === 'conditions_serialized' || node.startsWith('{"type"') ? JSON.stringify(answer).slice(1, -1) : answer;
      });
    }
    if (Array.isArray(node)) {
      return node.map((n) => fill(n));
    }
    return node !== null && typeof node === 'object' ? Object.fromEntries(Object.entries(node).map(([k, v]) => [k, fill(v, k)])) : node;
  };
  return fromFields(fill(template.workflow) as Partial<VersionFields>, config);
}

function fromFields(fields: Partial<VersionFields> | undefined, config: MountConfig): Doc | null {
  try {
    const definition = fields?.definition;
    if (!fields || typeof definition !== 'object' || definition === null || typeof definition.steps !== 'object') {
      return null;
    }
    return docOf(
      {
        name: String(fields.name ?? ''),
        entity_type: String(fields.entity_type ?? ''),
        trigger_type: String(fields.trigger_type ?? 'event'),
        trigger_ref: String(fields.trigger_ref ?? ''),
        conditions_serialized: fields.conditions_serialized ?? null,
        definition,
      },
      config,
    );
  } catch {
    return null;
  }
}

/** The document of stored fields. */
export function docOf(fields: VersionFields, config: MountConfig): Doc {
  const definition = (typeof fields.definition === 'string' ? JSON.parse(fields.definition) : fields.definition) as Definition;
  return docFrom(config, {
    ...(config.workflow as WorkflowMeta),
    name: fields.name,
    entityType: fields.entity_type,
    triggerType: fields.trigger_type,
    triggerRef: fields.trigger_ref ?? '',
    conditionsSerialized: fields.conditions_serialized,
    definition,
    ...(fields.website_ids ? { websiteIds: fields.website_ids.map(Number) } : {}),
  });
}

export function download(name: string, text: string): void {
  const link = document.createElement('a');
  link.href = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
  link.download = `${name.replace(/[^\w-]+/g, '-').toLowerCase() || 'workflow'}.json`;
  link.click();
  setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}
