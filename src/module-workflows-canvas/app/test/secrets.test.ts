/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { areLocked, isLocked } from '../src/flow/secrets';
import type { StepNode } from '../src/types';
import { action, makeConfig } from './support';

const webhook = action({ code: 'notify.webhook', configForm: [{ name: 'key', label: 'Key', type: 'secret', stores: 'name' }] });
const config = makeConfig({ grants: { manage: true, dryRun: true, secrets: false }, actionsMeta: [webhook] });
const step = (settings: Record<string, unknown>): StepNode => ({ type: 'action', action: 'notify.webhook', config: settings, next: null });

describe('steps that use a stored key', () => {
  it.each([
    [{ body: 'Token {{ secrets.erp }}' }],
    [{ body: '{% if secrets.erp %}x{% endif %}' }],
    [{ body: '{{ "x" | append: secrets.erp }}' }],
    [{ headers: [{ name: 'A', value: '{{secrets.erp}}' }] }],
    [{ key: 'erp' }],
  ])('are locked: %j', (settings) => {
    expect(isLocked(config, step(settings))).toBe(true);
    expect(isLocked(makeConfig({ actionsMeta: [webhook] }), step(settings))).toBe(false);
  });

  it.each([[{ body: 'We keep secrets. {{ trigger.name }}' }], [{ body: '{{ trigger.secrets.x }}' }], [{ key: '' }], [{}]])('leaves others alone: %j', (settings) => {
    expect(isLocked(config, step(settings))).toBe(false);
  });

  it('also looks at conditions', () => {
    const conditions = JSON.stringify({ type: 'All', conditions: [{ type: 'CompareValue', attribute: 'trigger.token', operator: '==', value: '{{ secrets.erp }}' }] });
    expect(isLocked(config, { type: 'branch', conditions_serialized: conditions })).toBe(true);
    expect(isLocked(config, { type: 'switch', cases: [{ key: 'a', conditions_serialized: conditions }] })).toBe(true);
    expect(areLocked(config, conditions)).toBe(true);
    expect(areLocked(config, null)).toBe(false);
  });
});
