/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { docFrom, type Doc } from '../src/flow/doc';
import { alignOrderLabels } from '../src/flow/orderLabels';
import type { WorkflowMeta } from '../src/types';
import { makeConfig } from './support';

function order(value: string, title = 'Is the order over 500?', name = 'Hold orders over 500'): Doc {
  const config = makeConfig();
  const workflow = docFrom(config, {
    ...(config.workflow as WorkflowMeta), name, entityType: 'sales_order',
    definition: {
      schema: 5, entry: 'check', steps: {
        check: {
          type: 'branch', on_true: null, on_false: null,
          conditions_serialized: JSON.stringify({
            type: 'Combine', aggregator: 'all', value: '1',
            conditions: [{ type: 'Attribute', attribute: 'grand_total', operator: '>', value }],
          }),
        },
      },
    },
  });
  workflow.labels.check = { title, note: 'Ask purchasing about 500' };
  return workflow;
}

describe('amounts in a proposed workflow', () => {
  it('updates titles in the proposal alone and leaves notes and order data alone', () => {
    const current = order('500');
    const proposed = order('750.00');
    const updated = alignOrderLabels(current, proposed);

    expect(updated.meta.name).toBe('Hold orders over 750');
    expect(updated.labels.check).toEqual({ title: 'Is the order over 750?', note: 'Ask purchasing about 500' });
    expect(updated.graph).toBe(proposed.graph);
    expect(current).toEqual(order('500'));
    expect(proposed).toEqual(order('750.00'));
  });

  it('keeps new titles and leaves identifiers, formatted amounts and ambiguous numbers to the merchant', () => {
    for (const label of ['Hold #500', '5000 orders', 'Group B500', 'Over 500.00', '500 to 700', '1,500', '500%']) {
      const proposed = order('750', label, label);
      expect(alignOrderLabels(order('500', label, label), proposed)).toBe(proposed);
    }
    const proposed = order('750', 'Large order', 'Ask 500');
    expect(alignOrderLabels(order('500'), proposed)).toBe(proposed);
  });

  it('leaves different operators, partial values and unrelated record types alone', () => {
    const old = order('500');
    const proposed = order('750');
    const step = proposed.graph.nodes[0].data.step;
    step.conditions_serialized = step.conditions_serialized?.replace('>', '<');
    expect(alignOrderLabels(old, proposed)).toBe(proposed);
    for (const value of ['500.5', 'not an amount', '{{ trigger.price }}']) {
      const next = order(value);
      expect(alignOrderLabels(old, next)).toBe(next);
    }
    const next = order('750');
    next.meta.entityType = 'customer';
    expect(alignOrderLabels(old, next)).toBe(next);
  });
});
