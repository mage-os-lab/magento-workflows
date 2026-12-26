/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { booleanValueOptions, nodeDefaultAttributeMeta, type AttributeMeta, type MetaOption, type NodeMeta } from '../../conditionTree';
import type { Variable } from '../../flow/variables';

const TYPES: Record<string, string> = { date: 'date', time: 'date', money: 'numeric', number: 'numeric' };

/**
 * How any value of the workflow can be compared. Its choices, such as the names
 * of countries, come from the condition of the record with the same name.
 *
 * @param record what is known about the conditions of the record
 */
export function metaOfValue(path: string, variable: Variable | undefined, meta: NodeMeta | null, record: readonly NodeMeta[]): AttributeMeta | undefined {
  const own = nodeDefaultAttributeMeta(meta);
  const kind = variable?.type === 'list' ? 'list' : variable?.kind;
  if (own === undefined || variable === undefined || kind === undefined) {
    return own;
  }
  const options = variable.options ?? (kind === 'yesno' ? booleanValueOptions() : choicesOf(path, kind, variable.raw, record));
  return {
    ...own,
    operators: meta?.operators_by_kind?.[kind] ?? own.operators,
    ...(options.length > 0 ? { input_type: 'select', value_element: 'select', value_options: options } : TYPES[kind] ? { input_type: TYPES[kind], kind } : {}),
  };
}

function choicesOf(path: string, kind: string, raw: string | null | undefined, record: readonly NodeMeta[]): MetaOption[] {
  if (kind !== 'choice' && kind !== 'country') {
    return [];
  }
  const [root, ...parts] = path.split('.');
  const known = record.flatMap((node) => Object.entries(node.attributes ?? {}));
  const same = root === 'trigger' ? known.find(([code]) => code === parts.join('_')) : undefined;
  const options = (same ?? (kind === 'country' ? known.find(([code]) => /country/.test(code)) : undefined))?.[1].value_options ?? [];
  // Another record may use the same name for something else
  return !raw || options.some((o) => String(o.value) === raw) ? options : [];
}
