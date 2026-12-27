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

/** The picker only needs names. Never send WHERE values, dates or the query itself for a variable lookup. */
export function queryShape(step?: StepNode): { source: string; measures: string[]; dimension?: string } | undefined {
  if (!step?.action || !groupedReport(step.action) || step.config?.report_mode !== 'query') return undefined;
  const query = String(step.config.query ?? '').slice(0, 2000).replace(/'[^']*'/g, ' ').toLowerCase();
  const match = /^\s*from\s+([a-z]\w*)\s+show\s+([a-z]\w*(?:\s*,\s*[a-z]\w*)*)/.exec(query);
  if (!match) return undefined;
  const dimension = /\b(?:group\s+by|timeseries)\s+([a-z]\w*)/.exec(query)?.[1];
  return { source: match[1], measures: match[2].split(/\s*,\s*/), dimension };
}

export function queryOutput(step: StepNode): Record<string, string> {
  const shape = queryShape(step);
  if (!shape) return { report_mode: 'query', query: '' };
  const group = shape.dimension ? ' GROUP BY ' + shape.dimension : '';
  const period = step.action === 'data.inventory_report' ? '' : ' DURING today';
  return { report_mode: 'query', query: 'FROM ' + shape.source + ' SHOW ' + shape.measures.join(', ') + group + period };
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
    if (spec.measures.includes(column)) fields[column] = action.itemFields?.[spec.aliases[column] ?? column] ?? column;
  }
  return fields;
}
