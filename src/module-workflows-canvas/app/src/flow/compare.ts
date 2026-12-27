/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import { formOf, isTurnedOn } from '../steps';
import type { ConfigField, EdgeMap, MountConfig, StepNode } from '../types';
import { edgeLabel, getStepEdges } from '../edges';
import { EDGE_KEYS, toDefinition } from '../mapping';
import { describeConditions, describeStep, describeTrigger, plain } from './describe';
import type { Doc } from './doc';
import { findStep, incomingPoints, outputsOf, pointKey, readingOrder, START, targetAt } from './flow';
import type { RunOverlay } from './overlays';

export interface Changes {
  added: string[];
  changed: string[];
  /** Steps of the old workflow that the new one doesn't have. */
  removed: string[];
}

/** What turns one workflow into the other. The start counts as a step. */
export function compare(from: Doc, to: Doc): Changes {
  const old = parts(from);
  const next = parts(to);
  return {
    added: Object.keys(next).filter((id) => old[id] === undefined),
    changed: Object.keys(next).filter((id) => old[id] !== undefined && old[id] !== next[id]),
    removed: Object.keys(old).filter((id) => next[id] === undefined),
  };
}

/**
 * Where a change is and which steps it is about. The place is a card that is there now, or null for the name and the like.
 *
 * @param likely of two steps that changed places, the one that was moved
 */
export function whatChanged(from: Doc, to: Doc, likely: string[] = []): { kind: 'back' | 'gone' | 'changed' | 'other'; ids: string[]; at: string | null } {
  const { added, changed, removed } = compare(from, to);
  const order = [START, ...readingOrder(to.graph)];
  const first = (ids: string[]): string | null => order.find((id) => ids.includes(id)) ?? null;
  if (added.length > 0) {
    return { kind: 'back', ids: added, at: first(added) };
  }
  if (removed.length > 0) {
    let at: string | undefined = readingOrder(from.graph).find((id) => removed.includes(id));
    for (let steps = 0; at !== undefined && removed.includes(at) && steps <= removed.length; steps++) {
      at = incomingPoints(from.graph, at)[0]?.source;
    }
    return { kind: 'gone', ids: removed, at: first(at === undefined ? [START] : [at]) };
  }
  // A step that was moved has other lines on both sides
  const lines = (doc: Doc, id: string): string => [...incomingPoints(doc.graph, id).map(pointKey), '>', ...outputsOf(doc.graph, id).map((p) => targetAt(doc.graph, p))].join();
  const moved = order.filter((id) => id !== START && lines(from, id).split('>')[0] !== lines(to, id).split('>')[0]);
  const both = moved.filter((id) => lines(from, id).split('>')[1] !== lines(to, id).split('>')[1]);
  const own = both.length > 0 ? both : moved;
  const ids = changed.length > 0 ? changed : (own.some((id) => likely.includes(id)) ? own.filter((id) => likely.includes(id)) : own).slice(0, 1);
  return { kind: ids.length > 0 ? 'changed' : 'other', ids, at: first(ids) };
}

export interface Detail {
  label: string;
  from: string;
  to: string;
}

/** Where two texts differ: "Order Total is more than" $1,000.00 or $1,500.00. Without at least two words in common, everywhere. */
export function difference(from: string, to: string): { start: string; from: string; to: string; end: string } {
  const [one, other] = [from.split(/(?<=\s)/), to.split(/(?<=\s)/)];
  const shorter = Math.min(one.length, other.length);
  let start = 0;
  while (start < shorter && one[start] === other[start]) {
    start++;
  }
  let end = 0;
  while (end < shorter - start && one[one.length - 1 - end] === other[other.length - 1 - end]) {
    end++;
  }
  return start + end < 2
    ? { start: '', from, to, end: '' }
    : { start: one.slice(0, start).join(''), from: one.slice(start, one.length - end).join(''), to: other.slice(start, other.length - end).join(''), end: one.slice(one.length - end).join('') };
}

/** What is different in one step, in the words of its form. */
export function detailsOf(from: Doc, to: Doc, id: string, config: MountConfig): Detail[] {
  const rows = [
    ...(id === START ? startRows(from, to, config) : settingRows(findStep(from.graph, id)?.data.step, findStep(to.graph, id)?.data.step, config)),
    { label: t('Remark for your team'), from: from.labels[id]?.note ?? '', to: to.labels[id]?.note ?? '' },
  ].filter((row) => row.from !== row.to);
  const [before, after] = [summary(from, id, config), summary(to, id, config)];
  // The row already names the step. Compare the condition itself when a custom title follows its amount.
  const renamedCondition = from.labels[id]?.title && to.labels[id]?.title && before.text !== after.text
    && findStep(from.graph, id)?.data.step.type === 'branch' && findStep(to.graph, id)?.data.step.type === 'branch';
  const lead = before.title === after.title || renamedCondition ? 'text' : 'whole';
  return rows.length > 0 || before.whole === after.whole ? rows : [{ label: '', from: before[lead], to: after[lead] }];
}

function settingRows(from: StepNode | undefined, to: StepNode | undefined, config: MountConfig): Detail[] {
  const form = from?.type === 'action' && from.action === to?.action ? formOf(config, to?.action) : [];
  return form.map((field) => {
    const show = (step: StepNode | undefined): string => {
      const value = String(step?.config?.[field.name] ?? '');
      if (field.type === 'conditions') {
        return describeConditions(value, step?.action) ?? '';
      }
      return field.type === 'boolean' ? (isTurnedOn(value) ? t('Yes') : t('No')) : (field.options?.find((o) => String(o.value) === value)?.label ?? plain(value));
    };
    return { label: field.label, from: show(from), to: show(to) };
  });
}

/** The number a start has, with the one of the shop where it has none of its own. */
function startRows(from: Doc, to: Doc, config: MountConfig): Detail[] {
  const fields = from.meta.triggerRef === to.meta.triggerRef && isSame(from.conditions, to.conditions) ? (config.triggers.find((trigger) => trigger.event === to.meta.triggerRef)?.fields ?? []) : [];
  const show = (doc: Doc, { name, placeholder }: ConfigField): string => String(doc.startConfig[name] || placeholder || '');
  return fields.map((field) => ({ label: field.label, from: show(from, field), to: show(to, field) }));
}

const isSame = (one: string | null, other: string | null): boolean => stable(treeOf(one)) === stable(treeOf(other));

function summary(doc: Doc, id: string, config: MountConfig): { title: string; text: string; whole: string } {
  const step = findStep(doc.graph, id)?.data.step;
  if (id !== START && !step) {
    return { title: '', text: '', whole: '' };
  }
  const card = step ? describeStep(step, config) : describeTrigger({ ...doc.meta, conditions: doc.conditions, config: doc.startConfig }, config);
  // All conditions, not only those that fit on the card
  const [title, text] = [doc.labels[id]?.title || card.title, card.full ?? card.text];
  return { title, text, whole: [title, text].filter((part) => part !== '').join(': ') };
}

export interface ChangeRow {
  id: string;
  kind: 'new' | 'changed' | 'removed';
  title: string;
  details: Detail[];
}

/** Not a step: name, websites and notes. */
export const SETTINGS = 'settings';

/** Everything that is different, one entry per step, with the old and the new values. */
export function changeRows(from: Doc, to: Doc, config: MountConfig): ChangeRow[] {
  const { added, changed, removed } = compare(from, to);
  const titleIn = (doc: Doc, id: string): string => {
    const step = findStep(doc.graph, id)?.data.step;
    return doc.labels[id]?.title || (step ? describeStep(step, config).title : t('Start'));
  };
  const [oldExits, newExits] = [exits(from), exits(to)];
  /** Lines between steps that both have. The others are explained by the new or removed step. */
  const lines = (id: string): Detail[] =>
    Object.keys(newExits[id])
      .map((name) => ({ name, old: oldExits[id][name] ?? null, next: newExits[id][name] ?? null }))
      .filter(({ old, next }) => old !== next && !(old !== null && removed.includes(old)) && !(next !== null && added.includes(next)))
      .map(({ name, old, next }) => ({
        label: [name === 'next' ? '' : edgeLabel(name, findStep(to.graph, id)?.data.step), t('Goes on with')].filter(Boolean).join(': '),
        from: old === null ? t('nothing') : titleIn(from, old),
        to: next === null ? t('nothing') : titleIn(to, next),
      }));
  const websites = ({ meta }: Doc): string => meta.websiteIds.map((id) => config.workflowOptions.websites.find((o) => Number(o.value) === id)?.label ?? `#${id}`).sort().join(', ') || t('All');
  const settings = [
    { label: t('Name'), from: from.meta.name, to: to.meta.name },
    { label: t('Websites'), from: websites(from), to: websites(to) },
    { label: t('Notes'), from: notesOf(from), to: notesOf(to) },
  ].filter((d) => d.from !== d.to);
  return [
    ...(settings.length > 0 ? [{ id: SETTINGS, kind: 'changed' as const, title: t('Settings'), details: settings }] : []),
    ...Object.keys(newExits)
      .filter((id) => !added.includes(id))
      .map((id) => ({ id, kind: 'changed' as const, title: titleIn(to, id), details: [...(changed.includes(id) ? detailsOf(from, to, id, config) : []), ...lines(id)] }))
      .filter(({ id, details }) => details.length > 0 || changed.includes(id)),
    ...added.map((id) => ({ id, kind: 'new' as const, title: titleIn(to, id), details: [] })),
    ...removed.map((id) => ({ id, kind: 'removed' as const, title: titleIn(from, id), details: [] })),
  ];
}

/** Whether both do and say the same. */
export function isSameWorkflow(one: Doc, other: Doc): boolean {
  const all = (doc: Doc): string => stable([doc.meta.name, [...doc.meta.websiteIds].sort(), notesOf(doc), parts(doc), exits(doc)]);
  return all(one) === all(other);
}

/**
 * The changes of two people in one workflow. Null if they changed the same step,
 * or both changed the way through the workflow.
 */
export function merge(base: Doc, one: Doc, other: Doc): Doc | null {
  const [a, b] = [one, other].map((doc) => {
    const { added, changed, removed } = compare(base, doc);
    const [before, after] = [base, doc].map((d) => JSON.stringify(Object.entries(exits(d)).map(([id, edges]) => [id, ...Object.entries(edges).flat()].join('|')).sort()));
    const hasOthers = stable([base.meta.name, base.meta.websiteIds, notesOf(base)]) !== stable([doc.meta.name, doc.meta.websiteIds, notesOf(doc)]);
    // Only settings of steps, which fit into any other version
    return { doc, changed, touched: [...changed, ...removed], isSimple: added.length + removed.length === 0 && before === after && !hasOthers && !changed.includes(START) };
  });
  const [into, from] = a.isSimple ? [b, a] : [a, b];
  if (!from.isSimple || from.changed.some((id) => into.touched.includes(id))) {
    return null;
  }
  const { graph, labels } = into.doc;
  return {
    ...into.doc,
    graph: { ...graph, nodes: graph.nodes.map((node) => (from.changed.includes(node.id) ? { ...node, data: { ...node.data, step: findStep(from.doc.graph, node.id)?.data.step ?? node.data.step } } : node)) },
    labels: { ...labels, ...Object.fromEntries(from.changed.map((id) => [id, from.doc.labels[id] ?? {}])) },
  };
}

export function overlayOfChanges({ added, changed }: Changes): RunOverlay {
  const marks: RunOverlay['marks'] = {};
  added.forEach((id) => (marks[id] = { mark: 'new', text: t('New') }));
  changed.forEach((id) => (marks[id] = { mark: 'changed', text: t('Changed') }));
  return { marks, taken: new Set(), started: true };
}

/** The content of every step, without the lines: a step that only moved is still the same. */
function parts(doc: Doc): Record<string, string> {
  const { steps } = toDefinition(doc.graph);
  const { triggerType, triggerRef, entityType } = doc.meta;
  return {
    [START]: stable([triggerType, triggerRef, entityType, treeOf(doc.conditions), doc.startConfig]),
    ...Object.fromEntries(
      Object.entries(steps).map(([id, step]) => [
        id,
        stable({
          ...step,
          ...Object.fromEntries(EDGE_KEYS.map((key) => [key, null])),
          conditions_serialized: treeOf(step.conditions_serialized),
          cases: step.cases?.map((c) => ({ ...c, next: null, conditions_serialized: treeOf(c.conditions_serialized) })),
          title: doc.labels[id]?.title,
          remark: doc.labels[id]?.note,
        }),
      ]),
    ),
  };
}

/** Where the start and every step go on. */
function exits(doc: Doc): Record<string, EdgeMap> {
  const { entry, steps } = toDefinition(doc.graph);
  return { [START]: { next: entry }, ...Object.fromEntries(Object.entries(steps).map(([id, step]) => [id, getStepEdges(step)])) };
}

const notesOf = ({ notes }: Doc): string => notes.map((note) => note.text).join(' / ');

function treeOf(conditions: string | null | undefined): unknown {
  try {
    return conditions ? JSON.parse(conditions) : null;
  } catch {
    return conditions;
  }
}

/** JSON that doesn't depend on the order of keys, on empty settings or on "500" being a text. */
function stable(value: unknown): string {
  return JSON.stringify(value, (_, v: unknown) =>
    v !== null && typeof v === 'object' && !Array.isArray(v)
      ? Object.fromEntries(
          Object.entries(v)
            .filter(([, entry]) => entry !== null && entry !== undefined && entry !== '')
            .sort(([a], [b]) => (a < b ? -1 : 1)),
        )
      : typeof v === 'number' || typeof v === 'boolean'
        ? String(Number(v))
        : v,
  );
}
