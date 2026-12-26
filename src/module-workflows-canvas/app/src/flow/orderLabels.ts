/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { parseConditionTree } from '../conditionTree';
import type { Doc } from './doc';

/** Only a single, comparable amount. A group of conditions might contain several different limits. */
function threshold(raw?: string | null): { key: string; value: string } | null {
  const { root } = parseConditionTree(raw);
  if (!root || root.children?.length !== 1 || root.props.value === '0') return null;
  const { props, children } = root.children[0];
  const value = String(props.value ?? '');
  const field = String(props.attribute ?? '');
  if (children || !/^(?:base_)?(?:grand_total|subtotal)$/.test(field) || !/^\d+(?:\.0+)?$/.test(value)) return null;
  return { key: [field, props.operator, props.type].join(':'), value: value.split('.')[0] };
}

/**
 * Offer to keep a name like "Hold orders over 500" consistent with a changed threshold.
 * Skip ambiguous labels, formatted amounts, identifiers and numbers inside other words.
 */
function replaceAmount(label: string, from: string, to: string): string {
  const numbers = label.match(/\p{N}+/gu);
  if (numbers?.length !== 1 || numbers[0] !== from) return label;
  const at = label.indexOf(from);
  const end = at + from.length;
  const joined = /[\p{L}\p{N}_#.,%+-]/u;
  if (joined.test(label.charAt(at - 1)) || joined.test(label.charAt(end))) return label;
  return label.slice(0, at) + to + label.slice(end);
}

/** Only suggest titles the assistant left as they were. A merchant can decline the renaming in the preview. */
export function alignOrderLabels(before: Doc, after: Doc): Doc {
  if (before.meta.entityType !== 'sales_order' || after.meta.entityType !== 'sales_order') return after;
  const limits: { from: string; to: string }[] = [];
  const steps = new Map(before.graph.nodes.map((node) => [node.id, node.data.step]));
  let labels = after.labels;
  for (const node of after.graph.nodes) {
    if (node.data.step.type !== 'branch') continue;
    const old = steps.get(node.id);
    if (old?.type !== 'branch') continue;
    const a = threshold(old.conditions_serialized);
    const b = threshold(node.data.step.conditions_serialized);
    if (!a || !b || a.key !== b.key || a.value === b.value) continue;
    limits.push({ from: a.value, to: b.value });
    const title = labels[node.id]?.title;
    if (title && title === before.labels[node.id]?.title) {
      const updated = replaceAmount(title, a.value, b.value);
      if (updated !== title) labels = { ...labels, [node.id]: { ...labels[node.id], title: updated } };
    }
  }
  let meta = after.meta;
  if (limits.length === 1 && meta.name === before.meta.name) {
    const { from, to } = limits[0];
    const name = replaceAmount(meta.name, from, to);
    if (name !== meta.name && name.length <= 120) meta = { ...meta, name };
  }
  return labels === after.labels && meta === after.meta ? after : { ...after, labels, meta };
}
