/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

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
