/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { PaletteAction, StepNode } from '../types';

/** Report types mirror the small allowlists on the preview routes. */
const reports = {
  'data.sales_report': { kind: 'sales', defaultMetric: 'revenue', endpoint: 'salesPreview' },
  'data.product_report': { kind: 'products', defaultMetric: 'quantity', endpoint: 'salesPreview' },
  'data.inventory_report': { kind: 'inventory', defaultMetric: 'quantity', endpoint: 'inventoryPreview' },
  'data.product_visits': { kind: 'visits', defaultMetric: 'visits', endpoint: 'productVisitsPreview' },
} as const;

export function groupedReport(action: string): (typeof reports)[keyof typeof reports] | undefined {
  return Object.prototype.hasOwnProperty.call(reports, action) ? reports[action as keyof typeof reports] : undefined;
}

export function previewableReport(action: string): boolean {
  return action === 'data.sales_figures' || groupedReport(action) !== undefined;
}

interface SelectedMeasure { key: string; name?: string }

export function measureLabel(action: PaletteAction, { key, name }: SelectedMeasure): string {
  const aliases = action.configForm.find((f) => f.name === 'query')?.analytics?.aliases;
  const metric = aliases && Object.prototype.hasOwnProperty.call(aliases, key) ? aliases[key] : key;
  const label = action.itemFields && Object.prototype.hasOwnProperty.call(action.itemFields, metric) ? action.itemFields[metric] : key;
  return name ? name[0].toUpperCase() + name.slice(1).replace(/_/g, ' ') + ' (' + label + ')' : label;
}

/** The picker only needs names. Never send WHERE values, dates or the query itself for a variable lookup. */
export function queryShape(step?: StepNode): { source: string; measures: SelectedMeasure[]; dimension?: string } | undefined {
  if (!step?.action || !groupedReport(step.action) || step.config?.report_mode !== 'query') return undefined;
  const query = String(step.config.query ?? '').slice(0, 2000).replace(/'[^']*'/g, ' ').toLowerCase();
  const match = /^\s*from\s+([a-z]\w*)\s+show\s+/.exec(query);
  if (!match) return undefined;
  const measures: SelectedMeasure[] = [];
  const column = /([a-z]\w*)(?:\s+as\s+([a-z]\w*))?\s*(,\s*)?/y;
  column.lastIndex = match[0].length;
  for (;;) {
    const part = column.exec(query);
    if (!part || (part[2] && (part[2].length > 48 || ['constructor', 'prototype'].includes(part[2])))) return undefined;
    measures.push({ key: part[1], name: part[2] });
    if (!part[3]) break;
  }
  const dimension = /\b(?:group\s+by|timeseries)\s+([a-z]\w*)/.exec(query)?.[1];
  return { source: match[1], measures, dimension };
}

export function queryOutput(step: StepNode): Record<string, string> {
  const shape = queryShape(step);
  if (!shape) return { report_mode: 'query', query: '' };
  const group = shape.dimension ? ' GROUP BY ' + shape.dimension : '';
  const period = step.action === 'data.inventory_report' ? '' : ' DURING today';
  const measures = shape.measures.map(({ key, name }) => name ? key + ' AS ' + name : key);
  return { report_mode: 'query', query: 'FROM ' + shape.source + ' SHOW ' + measures.join(', ') + group + period };
}

/** Before the server answers, offer the selected names from the report's own vocabulary. */
export function queryFields(action?: PaletteAction, step?: StepNode): Record<string, string> | undefined {
  if (step?.config?.report_mode !== 'query' || !action || !groupedReport(action.code)) return undefined;
  const fields: Record<string, string> = {};
  const spec = action.configForm.find((f) => f.name === 'query')?.analytics;
  const shape = queryShape(step);
  if (!spec || !shape || !spec.datasets.includes(shape.source)) return fields;
  const group = shape.dimension;
  if (group && spec.groups.includes(group)) {
    fields[group] = action.configForm.find((f) => f.name === 'group_by')?.options?.find((o) => o.value === group)?.label ?? group;
    fields.label = action.itemFields?.label ?? 'label';
  }
  for (const column of shape.measures) {
    if (!spec.measures.includes(column.key)) continue;
    if (column.name && (spec.measures.includes(column.name) || spec.groups.includes(column.name) || column.name === 'label')) continue;
    fields[column.name ?? column.key] = measureLabel(action, column);
  }
  return fields;
}
