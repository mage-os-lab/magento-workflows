/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { toDefinition, toGraph } from '../src/mapping';
import { removeStep } from '../src/flow/flow';
import type { Definition, MountConfig } from '../src/types';

/**
 * Degraded install: an action code
 * present in a definition but no longer registered (its module removed). It must
 * render as an error node — deletable, not configurable — and still round-trip
 * losslessly (so it can be removed and saved).
 */
const FIXTURE = resolve(
  dirname(fileURLToPath(import.meta.url)),
  'fixtures/degraded-unregistered-action.json',
);

function config(actions: MountConfig['actions']): MountConfig {
  return {
    workflowId: 1,
    executionId: null,
    knownSchemaVersion: 3,
    grants: { manage: true, dryRun: true },
    endpoints: { executionSteps: '/steps', options: '/options', conditionMeta: '/conditionMeta' },
    formKey: 'k',
    workflow: null,
    actions,
    actionsMeta: [],
    triggers: [],
    secrets: [],
    workflowOptions: { entityTypes: [], websites: [] },
    i18n: {},
    approvalsAvailable: false,
  };
}

describe('degraded definition (unregistered action code)', () => {
  const def = JSON.parse(readFileSync(FIXTURE, 'utf8')) as Definition;

  it('renders the unregistered action as a degraded error node', () => {
    // The action registry does NOT contain vendor_removed.deprecated_action.
    const graph = toGraph(def, config({ 'order.add_comment': { label: 'x', group: 'Sales' } }));
    const node = graph.nodes.find((n) => n.id === 's1');
    expect(node?.data.degraded).toBe(true);
    // The stop node is unaffected.
    expect(graph.nodes.find((n) => n.id === 's2')?.data.degraded).toBe(false);
  });

  it('round-trips losslessly so the node can be deleted and saved', () => {
    const graph = toGraph(def, config({}));
    const rebuilt = toDefinition(graph);
    const { ui: _a, ...rebuiltNoUi } = rebuilt;
    const { ui: _b, ...defNoUi } = def;
    void _a;
    void _b;
    expect(rebuiltNoUi).toEqual(defNoUi);
  });
});

describe('degraded step in the editor', () => {
  const def = JSON.parse(readFileSync(FIXTURE, 'utf8')) as Definition;

  it('can be deleted: that removes the degraded node + its edges and the save omits it', () => {
    const graph = toGraph(def, config({}));
    expect(graph.nodes.find((n) => n.id === 's1')?.data.degraded).toBe(true);

    const afterDelete = removeStep(graph, 's1');
    expect(afterDelete.nodes.find((n) => n.id === 's1')).toBeUndefined();
    expect(afterDelete.edges.filter((e) => e.source === 's1' || e.target === 's1')).toEqual([]);
    // s1 was the entry; deletion re-assigns it so the document stays saveable.
    expect(afterDelete.entry).toBe('s2');

    const rebuilt = toDefinition(afterDelete);
    expect(rebuilt.steps.s1).toBeUndefined();
    expect(rebuilt.entry).toBe('s2');
    expect(JSON.stringify(rebuilt)).not.toContain('vendor_removed.deprecated_action');
  });
});
