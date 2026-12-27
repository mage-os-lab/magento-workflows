/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { queryFields } from './reports';
import { columns, results } from './code';
import { readPayloadFields } from '../approvalFields';
import { t } from '../i18n';
import { groupBy } from '../listEdit';
import { actionOf, countsOnly, outputSettings } from '../steps';
import type { Graph, MountConfig, PaletteAction, StepNode } from '../types';
import { findStep, once, reachableFrom, readingOrder, START, targetAt, type Point } from './flow';
import { expiredAt } from './waitPaths';
import { ask } from './http';

/**
 * Values a step can use: everything the trigger delivers, results of the
 * steps before it, the current item inside a loop, and stored passwords by
 * name. The trigger's part comes from the server (VariableCatalog), which
 * builds it from the same data a run gets.
 */
export interface Variable {
  path: string;
  label: string;
  /** The label without the step it comes from, where the shop has put that behind it: "Note (Ask a colleague)" */
  name?: string;
  group: string;
  /** What most people look for. */
  common: boolean;
  type: 'text' | 'list';
  /** How it reads in an email: "$129.00". */
  sample: string | null;
  /** How programs and conditions get it: "129.0000". */
  raw?: string | null;
  /** What it means: money, date, time, yesno, choice, country, number, link, text or list. A "list" of the kind record is one, with a line per column. */
  kind?: string;
  /** One of the few most texts need. */
  often?: boolean;
  /** The filter it's inserted with when it isn't to appear as it is: 'button: "Open my cart"'. */
  format?: string;
  /** false = only known by its code */
  named?: boolean;
  /** The record has the same: "Hold Order" gives its status once more. */
  isTwice?: boolean;
  /** What to know before using it. */
  remark?: string;
  /** A stored password or key. Only fields that need one may offer it. */
  secret?: boolean;
  /** Lists only: fields of an entry, and what kinds of records the entries are. */
  columns?: string[];
  column_labels?: Record<string, string>;
  record_types?: string[];
  /** Lists only: what "lines" and "table" show, "[qty] × [name]" and "name: Name, sku: SKU". */
  usual_line?: string;
  usual_columns?: string;
  /** What else people call it. */
  words?: string;
  /** What it can be, for values that are chosen from a list. */
  options?: Array<{ value: string; label: string }>;
}

export interface RecentRecord {
  id: number;
  label: string;
  /** What tells it apart: "2 stars, by Ben" */
  hint?: string | null;
  /** Values the event would add, such as the stars of a review. */
  payload?: Record<string, unknown> | null;
  /** The search that found it */
  query?: string;
}

export interface Catalog {
  variables: Variable[];
  recent: RecentRecord[];
  /** false = there may be more values than these */
  complete: boolean;
}

/** Their tables have far more columns than the list names without a real record. */
const WIDE_RECORDS = ['sales_order', 'quote', 'customer', 'catalog_product', 'catalog_category', 'salesrule', 'cms_page', 'cms_block'];

export const EMPTY_CATALOG: Catalog = { variables: [], recent: [], complete: false };

// Labels are needed deep inside card texts; same approach as t()
let labels: Record<string, string> = {};
let kinds: Record<string, string | undefined> = {};

export function setVariableLabels(variables: readonly Variable[]): void {
  // Next to the values of the record, "Name" alone doesn't say whose name it is
  labels = Object.fromEntries(variables.map((v) => [v.path, v.path.startsWith('item.') && v.type !== 'list' && v.path !== 'item.lines' ? `${t('Item')} · ${v.label}` : v.label]));
  const known = [...new Map(variables.map((v) => [v.path, v])).values()];
  for (const [label, same] of groupBy(known, (v) => v.label)) {
    if (same.length < 2) {
      continue;
    }
    // "Note (Ask a colleague)". Two steps of the same name are told apart by their order.
    for (const [group, steps] of groupBy(same, (v) => v.group)) {
      steps.forEach(({ path }, index) => {
        if (group && path.startsWith('steps.')) {
          labels[path] = `${label} (${group}${steps.length > 1 ? ` ${index + 1}` : ''})`;
        }
      });
    }
  }
  kinds = Object.fromEntries(variables.map((v) => [v.path, v.kind]));
}

/** What a value means, see Variable.kind */
export const variableKind = (path: string): string | undefined => kinds[path];

export function variableLabel(path: string): string {
  const known = labels[path];
  if (known !== undefined) {
    return known;
  }
  if (path === 'item') return t('Current item');
  if (path === 'loop.parent') return t('Outer item');
  if (path.startsWith('secrets.')) {
    return path.slice('secrets.'.length); // a name somebody gave it
  }
  return (path.startsWith('item.') ? `${t('Item')} · ` : '') + humanize(path);
}

function humanize(path: string): string {
  const last = (path.split('.').pop() ?? path).replace(/_/g, ' ');
  if (last === 'sku') return 'SKU';
  if (last === 'qty ordered') return t('Quantity ordered');
  return last.charAt(0).toUpperCase() + last.slice(1);
}

export async function fetchCatalog(
  config: MountConfig,
  fields: { triggerType: string; triggerRef: string; entityType: string },
): Promise<Catalog> {
  if (fields.entityType === '' || !config.endpoints.variables) {
    return EMPTY_CATALOG;
  }
  const { ok, status, body } = await ask<Partial<Catalog> & { entity_id?: number | null }>(config.endpoints.variables, {
    trigger_type: fields.triggerType,
    trigger_ref: fields.triggerRef,
    entity_type: fields.entityType,
  });
  if (status >= 500) {
    throw new Error(body.error);
  }
  if (!ok) {
    return EMPTY_CATALOG; // a trigger the shop doesn't have
  }
  return { variables: body.variables ?? [], recent: body.recent ?? [], complete: Boolean(body.entity_id) || (config.grants.dryRun && !WIDE_RECORDS.includes(fields.entityType)) };
}

/**
 * Everything the given step can use. What is closest comes first: the current
 * item, results of the steps before, then the record that started it all.
 */
export function variablesFor(
  catalog: Catalog,
  graph: Graph,
  stepId: string | null,
  config: MountConfig,
  titleOf: (stepId: string) => string,
  known?: Variable[],
): Variable[] {
  const result = [...catalog.variables];
  const expired = stepId === null ? undefined : expiredAt(graph, stepId);
  const results: Variable[] = [];
  if (known !== undefined) {
    result.unshift(
      ...known.filter((v) => !v.path.startsWith('steps.')),
      // The shop was asked without own names and settings, so it may know the step by another title
      ...known.filter((v) => v.path.startsWith('steps.') && !expired?.has(v.path.split('.')[1])).map((v) => ({ ...v, label: v.name ?? v.label, group: titleOf(v.path.split('.')[1]) })),
    );
  } else if (stepId !== null) {
    const loops = enclosingLoops(graph, stepId);
    loops.forEach((loop, i) => result.unshift(...itemsOf(graph, loop, config, result, i < loops.length - 1)));
    if (loops.length === 1 && orderLines(graph, loops[0])) {
      result.unshift({ ...variable('item.lines', t('Line items'), t('Current item')), type: 'list', record_types: ['sales_order', 'catalog_product'] });
    }
    const available = stepsBefore(graph, stepId).filter((id) => !expired?.has(id) && !loops.includes(id) && enclosingLoops(graph, id).every((loop) => loops.includes(loop)));
    results.push(...available.flatMap((id) => resultsOf(graph, id, config, titleOf, catalog.variables)));
  }
  // Behind the item of a loop
  result.splice(result.findIndex((v) => !v.path.startsWith('item') && !v.path.startsWith('loop.')) >>> 0, 0, ...results);
  result.push(...config.secrets.map((name) => ({ ...variable(`secrets.${name}`, name, t('Passwords and keys')), secret: true })));
  const own = new Set(catalog.variables.map((v) => v.path));
  // Hardly anybody needs the subject of an email that was sent before
  const isOfEmail = ({ path }: Variable): boolean => path.startsWith('steps.') && config.emailActions?.[String(findStep(graph, path.split('.')[1])?.data.step.action)] === true;
  return [...result.filter((v) => !isOfEmail(v)), ...result.filter(isOfEmail)].map((v) => ({ ...v, words: wordsFor(v.path, config), isTwice: own.has(`trigger.${/^steps\.([\w-]+)\.(\w+)$/.exec(v.path)?.[2]}`) && changesRecord(graph, v.path.split('.')[1], config) }));
}

/** A step that does something with the record itself, not one that gets another. */
function changesRecord(graph: Graph, step: string, config: MountConfig): boolean {
  const code = findStep(graph, step)?.data.step.action;
  return (actionOf(config, code)?.applicableEntities ?? []).length > 0;
}

/** Everyday words for a value, by the names of its parts: "billing_address.city" is an address and a town. */
function wordsFor(path: string, config: MountConfig): string {
  const words = config.searchWords?.values ?? {};
  return path.split('.').slice(1).flatMap((part) => words[part] ?? []).join(', ');
}

/** What any step of the workflow can use, for the names of values on the cards. */
export function allVariables(catalog: Catalog, graph: Graph, config: MountConfig, titleOf: (stepId: string) => string): Variable[] {
  return [
    ...catalog.variables,
    ...graph.nodes.flatMap(({ id, data }) => [
      ...(data.step.type === 'foreach' ? itemsOf(graph, id, config, catalog.variables) : []),
      ...(data.step.type === 'foreach' && orderLines(graph, id)
        ? [variable('item.lines', t('Line items'), t('Current item')), ...itemsOf(graph, id, config, catalog.variables, true)]
        : []),
      ...resultsOf(graph, id, config, titleOf, []),
    ]),
    ...config.secrets.map((name) => ({ ...variable(`secrets.${name}`, name, t('Passwords and keys')), secret: true })),
  ];
}

/** What the steps inside a loop know about the current item. */
function itemsOf(graph: Graph, loop: string, config: MountConfig, variables: Variable[], parent = false): Variable[] {
  const list = String(findStep(graph, loop)?.data.step.list ?? '');
  const source = listVariable(variables, graph, list, config);
  const columns = source?.columns ?? [];
  const group = parent ? t('Outer item') : t('Current item');
  const prefix = parent ? 'loop.parent' : 'item';
  return [
    ...(source && !columns.length ? [variable(prefix, group, group)] : []),
    ...columns.map((c) => variable(prefix + '.' + c, source?.column_labels?.[c] ?? humanize(c), group)),
    variable(parent ? 'loop.parent_index' : 'loop.index', t('Position (1, 2, 3 …)'), group),
  ];
}

function resultsOf(graph: Graph, id: string, config: MountConfig, titleOf: (stepId: string) => string, record: Variable[]): Variable[] {
  const step = findStep(graph, id)?.data.step;
  const action = actionOf(config, step?.action);
  if (step?.action === 'flow.run_code' && action) {
    const prefix = 'steps.' + id + '.';
    const fields = results(step.config?.outputs) ?? [];
    return [
      ...fields.map(([name, type]): Variable => {
        const list = columns(type);
        return { ...variable(prefix + name, humanize(name), titleOf(id)), ...(list ? { type: 'list', columns: list } : {}) };
      }),
      variable(prefix + 'console', t('Console log'), titleOf(id)),
    ];
  }
  const projected = queryFields(action, step);
  // The same names the server has, or the cards would change with the step that is open
  const own: Array<[string, string]> =
    step?.type === 'foreach'
      ? [['count', t('Number of items')], ['succeeded', t('Items without a problem')], ['failed', t('Items that failed')]]
      : step?.type === 'approval'
        ? [['decided_by', t('Decided by')], ['note', t('Note about the decision')], ...readPayloadFields(step.config?.payload_fields).map(({ key, label }): [string, string] => [`payload.${key}`, label || key])]
        : [];
  return [
    ...own.map(([name, label]) => variable(`steps.${id}.${name}`, label, titleOf(id))),
    ...outputs(action, step).map(([name, label]): Variable => {
      const list = name === 'items' && step?.action !== 'data.sales_figures';
      return {
        ...variable(`steps.${id}.${name}`, label, titleOf(id)),
        type: list ? 'list' : 'text',
        columns: list ? (projected ? Object.keys(projected) : columnsOfData(action, record)) : undefined,
        ...(list && projected ? { column_labels: projected } : {}),
      };
    }),
  ];
}

/** Keep a line list tied to the Get Orders step that supplies the enclosing loop. */
export function orderLines(graph: Graph, outer?: string): boolean | null {
  if (outer === undefined) return null;
  const list = String(findStep(graph, outer)?.data.step.list ?? '');
  const source = /^steps\.([^.]+)\.items$/.exec(list)?.[1];
  const step = source && findStep(graph, source)?.data.step;
  return step && step.action === 'data.find_orders' ? step.config?.result === 'with_lines' : null;
}

/** A new loop goes through what the closest "Get data" step found, or the only list the event has. */
export function withLikelyList(graph: Graph, loopId: string, config: MountConfig, variables: Variable[]): Graph {
  // Don't multiply the same list by itself just because the outer loop uses it.
  const outer = enclosingLoops(graph, loopId)[0];
  const nested = outer !== undefined;
  const expired = expiredAt(graph, loopId);
  const before = nested ? [] : stepsBefore(graph, loopId).filter((id) => !expired.has(id));
  const source = readingOrder(graph)
    .filter((id) => before.includes(id))
    .reverse()
    .find((id) => {
      const step = findStep(graph, id)?.data.step;
      return !countsOnly(step?.action, step?.config) && Object.keys(actionOf(config, step?.action)?.itemFields ?? {}).length > 0;
    });
  const lists = variables.filter((v) => !(v.path.startsWith('steps.') && expired.has(v.path.split('.')[1])) && v.type === 'list' && v.kind !== 'record' && (nested ? v.path.startsWith('item.') : v.common));
  const list = orderLines(graph, outer) ? 'item.lines' : source !== undefined ? `steps.${source}.items` : lists.length === 1 ? lists[0].path : null;
  return list === null
    ? graph
    : { ...graph, nodes: graph.nodes.map((n) => (n.id === loopId ? { ...n, data: { ...n.data, step: { ...n.data.step, list } } } : n)) };
}

/** Values only the event knows, such as the previous status. Not those of the record itself. */
export function eventValues(variables: Variable[]): Variable[] {
  const values = variables.filter((v) => v.path.startsWith('trigger.') && v.common);
  const own = new Set(values.map((v) => v.group)).size > 1 ? values.filter((v) => v.group === values[0].group && v.type === 'text') : [];
  // Conditions and tests work with the plain value
  return own.map((v) => ({ ...v, sample: v.raw ?? v.sample }));
}

/** Steps that always or sometimes ran when this one starts. */
export function stepsBefore(graph: Graph, stepId: string): string[] {
  const sources = once(graph, 'sources', () => {
    const map = new Map<string, string[]>();
    for (const e of graph.edges) {
      map.set(e.target, [...(map.get(e.target) ?? []), e.source]);
    }
    return map;
  });
  const before = new Set<string>();
  const open = [stepId];
  for (let id = open.pop(); id !== undefined; id = open.pop()) {
    for (const source of sources.get(id) ?? []) {
      if (!before.has(source)) {
        before.add(source);
        open.push(source);
      }
    }
  }
  return graph.nodes.map((n) => n.id).filter((id) => id !== stepId && before.has(id));
}

export function enclosingLoops(graph: Graph, stepId: string): string[] {
  const loops = once(graph, 'loops', () =>
    graph.nodes
      .filter((n) => n.data.step.type === 'foreach')
      .map(({ id }) => ({ id, inside: reachableFrom(graph, targetAt(graph, { source: id, handle: 'body' })) }))
      .sort((a, b) => b.inside.size - a.inside.size),
  );
  return loops.filter(({ inside }) => inside.has(stepId)).map(({ id }) => id);
}

/** The loops a step added here would be in, innermost first for the drop target. */
export function loopsAt(graph: Graph, point: Point): string[] {
  const own = point.handle === 'body' ? [point.source] : [];
  return point.source === START ? [] : [...own, ...enclosingLoops(graph, point.source).reverse()];
}

function listVariable(
  variables: Variable[],
  graph: Graph,
  path: string,
  config: MountConfig,
): Pick<Variable, 'columns' | 'column_labels'> | undefined {
  const known = variables.find((v) => v.path === path);
  if (known) {
    return known;
  }
  const result = /^steps\.([^.]+)\.(\w+)$/.exec(path);
  const from = result && findStep(graph, result[1])?.data.step;
  if (from && from.action === 'flow.run_code') {
    const field = results(from.config?.outputs)?.find(([name]) => name === result[2]);
    return field ? { columns: columns(field[1]) } : undefined;
  }
  const match = /^steps\.([^.]+)\.items$/.exec(path);
  const step = match && findStep(graph, match[1])?.data.step;
  if (!step || countsOnly(step.action, step.config)) return undefined;
  const action = actionOf(config, step.action);
  const selected = queryFields(action, step);
  if (selected) return { columns: Object.keys(selected), column_labels: selected };
  return { columns: columnsOfData(action, variables), column_labels: action?.itemFields };
}

/** "Get data" steps say what one entry looks like in their metadata. */
function columnsOfData(action: PaletteAction | undefined, variables: Variable[]): string[] {
  const described = action?.itemFields;
  if (described) {
    return Object.keys(described);
  }
  return action ? variables.filter((v) => v.common && /^trigger\.\w+$/.test(v.path)).map((v) => v.path.slice(8)) : [];
}

function outputs(action?: PaletteAction, step?: StepNode): Array<[string, string]> {
  const fields = Object.entries(action?.outputFields ?? {});
  if (countsOnly(step?.action, step?.config)) return fields.filter(([name]) => name === 'count');
  if (step?.action === 'data.sales_figures' && !outputSettings(step).comparison) {
    return fields.filter(([name]) => !name.startsWith('comparison_') && !name.includes('_change'));
  }
  return fields;
}

function variable(path: string, label: string, group: string): Variable {
  return { path, label, group, common: true, type: 'text', sample: null };
}

/** What kinds of records the steps of a loop work on, besides the workflow's own. */
export function loopRecordTypes(graph: Graph, loopIds: string[], variablesAt: (loopId: string) => Variable[]): string[] {
  return loopIds.flatMap((id) => {
    const list = graph.nodes.find((n) => n.id === id)?.data.step.list;
    return variablesAt(id).find((v) => v.path === list)?.record_types ?? [];
  });
}
