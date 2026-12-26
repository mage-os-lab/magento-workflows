/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { attributeTypes, kindOf, type AttributeMeta, type NodeMeta } from './conditionTree';
import { loadNodeMeta } from './conditionsClient';
import { variableKind } from './flow/variables';
import { t } from './i18n';
import type { NumberKind } from './numbers';
import type { MountConfig } from './types';

/**
 * Names for what conditions store as codes: "Customer Group is General", not
 * "customer_group_id is 1". The names come from the shop's condition classes.
 * Card texts are made deep inside plain functions, so this is a registry like
 * t(). Until something is loaded the codes are shown.
 */
let names: Record<string, string> = {};
let values: Record<string, Record<string, string>> = {};
let comparisons: Record<string, Record<string, string>> = {};
let numbers: Record<string, NumberKind> = {};

/** Two kinds of records can both have a "status". */
const keyOf = (scope: string, type: string, code: string): string => `${scope}/${type}|${code}`;

export function resetConditionLabels(): void {
  names = {};
  values = {};
  comparisons = {};
  numbers = {};
}

export function addConditionLabels(scope: string, meta: NodeMeta): void {
  for (const relation of meta.relations ?? []) {
    names[keyOf(scope, meta.type, relation.value)] = relation.label;
  }
  if (kindOf(meta) !== 'leaf') {
    return;
  }
  for (const [code, attribute] of Object.entries(meta.attributes ?? {})) {
    const key = keyOf(scope, meta.type, code);
    names[key] = attribute.label;
    values[key] = Object.fromEntries((attribute.value_options ?? []).map((o) => [String(o.value), o.label]));
    if (['tags', 'date'].includes(attribute.input_type ?? '')) {
      // "()" means "is one of" for other fields, and ">" is "is more than"
      comparisons[key] = Object.fromEntries((attribute.operators ?? []).map((o) => [o.value, o.label]));
    }
    if (attribute.input_type === 'numeric') {
      numbers[key] = kindOfNumber(attribute);
    }
    if (attribute.input_type === 'boolean') {
      values[key] = { 1: t('Yes'), 0: t('No') };
    }
  }
}

/** The name of a field or related record, or null when it isn't known. */
export function conditionName(scope: string, type: string, code: string): string | null {
  return names[keyOf(scope, type, code)] ?? null;
}

export function conditionValue(scope: string, type: string, code: string, value: string): string {
  // "Any other value" is known by its path. What it can be is known from the record's own condition.
  const field = /^trigger\.([\w.]+)$/.exec(code)?.[1].replace(/\./g, '_');
  const same = field === undefined ? undefined : Object.keys(values).find((key) => key.startsWith('/') && key.endsWith(`|${field}`));
  return values[keyOf(scope, type, code)]?.[value] ?? values[same ?? '']?.[value] ?? value;
}

export const kindOfNumber = (field: AttributeMeta | undefined): NumberKind => (field?.kind === 'money' ? 'money' : 'number');

/** Whether a field is an amount or another number, null for everything else and as long as nobody knows. */
export function numberKind(scope: string, type: string, code: string): NumberKind | null {
  const kind = type.endsWith('\\CompareValue') ? variableKind(code) : undefined;
  return numbers[keyOf(scope, type, code)] ?? (kind === 'money' || kind === 'number' ? kind : null);
}

/** How a list or a date is compared, such as "contains any of", or null for the usual words. */
export function conditionComparison(scope: string, type: string, code: string, operator: string): string | null {
  return comparisons[keyOf(scope, type, code)]?.[operator] ?? null;
}

/**
 * Load the names for these conditions. They are cached and shared with the
 * condition editor. One request at a time: the server handles those of one
 * session in turn, and refuses them when too many are waiting.
 */
export async function loadConditionLabels(config: MountConfig, used: Array<{ scope: string; entity: string; type: string }>): Promise<void> {
  for (const { scope, entity, type } of used) {
    const meta = await loadNodeMeta(config, entity, type);
    if (meta) {
      addConditionLabels(scope, meta);
    }
    if (meta?.compares_variable) {
      for (const own of attributeTypes(await loadNodeMeta(config, entity, ''))) {
        const fields = await loadNodeMeta(config, entity, own);
        if (fields) {
          addConditionLabels('', fields);
        }
      }
    }
  }
}
