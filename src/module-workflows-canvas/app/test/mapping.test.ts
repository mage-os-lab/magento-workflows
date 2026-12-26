/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { isReadOnly, toDefinition, toGraph } from '../src/mapping';
import type { Definition, MountConfig } from '../src/types';

// test dir -> app -> module-workflows-canvas -> src -> repo root -> spec/fixtures
const FIXTURES_DIR = resolve(dirname(fileURLToPath(import.meta.url)), '../../../../spec/fixtures');

/** Extract the definition object whether the fixture is raw or an envelope. */
function extractDefinition(fixture: Record<string, unknown>): Definition {
  const def = ('definition' in fixture ? fixture.definition : fixture) as Definition;
  return def;
}

function config(def: Definition, knownSchemaVersion = 3): MountConfig {
  // Register every action code so nothing is marked degraded for the round-trip.
  const actions: MountConfig['actions'] = {};
  for (const step of Object.values(def.steps ?? {})) {
    if (step.type === 'action' && typeof step.action === 'string') {
      actions[step.action] = { label: step.action, group: 'Test' };
    }
  }
  return {
    workflowId: 1,
    executionId: null,
    knownSchemaVersion,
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

function stripUi(def: Definition): Omit<Definition, 'ui'> {
  const { ui, ...rest } = def;
  void ui;
  return rest;
}

const fixtureFiles = readdirSync(FIXTURES_DIR).filter((f) => f.endsWith('.json'));

describe('mapping — round-trips every spec/fixtures file (modulo ui)', () => {
  it('discovers the fixtures (guards against an empty glob)', () => {
    expect(fixtureFiles.length).toBeGreaterThan(0);
  });

  for (const file of fixtureFiles) {
    it(`round-trips ${file} losslessly`, () => {
      const fixture = JSON.parse(readFileSync(`${FIXTURES_DIR}/${file}`, 'utf8'));
      const def = extractDefinition(fixture);

      const graph = toGraph(def, config(def));
      const rebuilt = toDefinition(graph);

      // Every declared field survives; only `ui` is out of scope.
      expect(stripUi(rebuilt)).toEqual(stripUi(def));
    });
  }
});

describe('mapping — version gate', () => {
  it('schema > known forces read-only', () => {
    expect(isReadOnly(4, 3)).toBe(true);
    expect(isReadOnly(3, 3)).toBe(false);
    expect(isReadOnly(1, 3)).toBe(false);
  });

  it('a schema-4 document maps to a read-only graph', () => {
    const def: Definition = {
      schema: 4,
      entry: 's1',
      steps: { s1: { type: 'stop' } },
    };
    const graph = toGraph(def, config(def, 3));
    expect(graph.readOnly).toBe(true);
    // It still renders (nodes present) — read-only view, not a blank page.
    expect(graph.nodes).toHaveLength(1);
  });
});

describe('mapping — degraded definition', () => {
  it('renders an unregistered action code as an error node', () => {
    const def: Definition = {
      schema: 1,
      entry: 's1',
      steps: {
        s1: { type: 'action', action: 'vendor.removed_action', next: 's2' },
        s2: { type: 'stop' },
      },
    };
    const graph = toGraph(def, config(def)); // config registers only present codes...
    // ...but override: no actions registered -> the code is degraded.
    const graphNoActions = toGraph(def, { ...config(def), actions: {} });
    const node = graphNoActions.nodes.find((n) => n.id === 's1');
    expect(node?.data.degraded).toBe(true);
    // Round-trip is still lossless for a degraded node.
    expect(stripUi(toDefinition(graph))).toEqual(stripUi(def));
  });
});

describe('empty settings from PHP', () => {
  it('reads [] as no settings, so a field called "sort" is empty', () => {
    const def: Definition = { schema: 5, entry: 'a', steps: { a: { type: 'action', action: 'data.find_orders', config: [] as unknown as Record<string, unknown>, next: null } } };
    expect(toGraph(def, config(def)).nodes[0].data.step.config).toEqual({});
    expect(Array.isArray(toGraph(def, config(def)).nodes[0].data.step.config)).toBe(false);
  });
});
