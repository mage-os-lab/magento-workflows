/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { initMeta, toggleWebsite } from '../src/workflowMeta';
import { makeConfig } from './support';

describe('initMeta', () => {
  it('projects the bootstrap workflow into the editable fields', () => {
    const meta = initMeta(makeConfig().workflow);
    expect(meta).toEqual({
      name: 'W',
      status: 2,
      entityType: 'sales_order',
      triggerType: 'event',
      triggerRef: 'sales.order.created',
      websiteIds: [],
    });
  });

  it('defaults a null workflow to the server blank-workflow shape', () => {
    expect(initMeta(null)).toEqual({
      name: '',
      status: 0,
      entityType: '',
      triggerType: 'event',
      triggerRef: '',
      websiteIds: [],
    });
  });

  it('copies websiteIds so panel edits never mutate the bootstrap', () => {
    const workflow = { ...makeConfig().workflow!, websiteIds: [1] };
    const meta = initMeta(workflow);
    meta.websiteIds.push(2);
    expect(workflow.websiteIds).toEqual([1]);
  });
});

describe('toggleWebsite', () => {
  it('adds, removes, dedupes and keeps a sorted stable order', () => {
    expect(toggleWebsite([], 2, true)).toEqual([2]);
    expect(toggleWebsite([2], 1, true)).toEqual([1, 2]);
    expect(toggleWebsite([1, 2], 1, true)).toEqual([1, 2]);
    expect(toggleWebsite([1, 2], 1, false)).toEqual([2]);
    expect(toggleWebsite([2], 1, false)).toEqual([2]);
  });
});
