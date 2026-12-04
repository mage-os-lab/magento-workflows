/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { act, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { ConfigPanel } from '../src/components/ConfigPanel';
import type { Definition, Graph, StepNode } from '../src/types';
import { action, makeConfig, makeGraph } from './support';

/**
 * Regression: typing in ANY field of the config panel re-fired the live search of
 * every options_search field. The panel re-normalizes the action's form on each
 * render, so the search field received a brand-new `field` object per keystroke,
 * and the fetch effect listed that object in its deps.
 */

declare global {
  // eslint-disable-next-line no-var
  var IS_REACT_ACT_ENVIRONMENT: boolean | undefined;
}
globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const CONFIG = makeConfig({
  actionsMeta: [
    action({
      code: 'product.set_attribute',
      label: 'Set Product Attribute',
      group: 'Catalog',
      configForm: [
        { name: 'value', label: 'Value', type: 'textarea', required: true },
        {
          name: 'attribute_code',
          label: 'Attribute Code',
          type: 'select',
          options_search: { source: 'product_attributes', min_chars: 0 },
        },
      ],
    }),
  ],
});

const DEFINITION: Definition = {
  schema: 3,
  entry: 'ask',
  steps: { ask: { type: 'action', action: 'product.set_attribute', config: {} } },
};

let container: HTMLDivElement;
let root: Root;
let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
  vi.useFakeTimers();
  fetchMock = vi.fn(async () => new Response(JSON.stringify({ options: [{ value: 'a', label: 'A' }] })));
  vi.stubGlobal('fetch', fetchMock);
  container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

/** Hosts the panel the way the editor does: onChange commits the new step back into the graph. */
function Host({ initial }: { initial: Graph }): JSX.Element {
  const [graph, setGraph] = useState(initial);
  const node = graph.nodes[0];
  return (
    <ConfigPanel
      node={node}
      config={CONFIG}
      graph={graph}
      readOnly={false}
      onChange={(key: string, step: StepNode) =>
        setGraph({
          ...graph,
          nodes: graph.nodes.map((n) => (n.id === key ? { ...n, data: { ...n.data, step } } : n)),
        })
      }
      onGraphChange={setGraph}
      onDelete={() => undefined}
      onEditConditions={() => undefined}
    />
  );
}

async function settle(): Promise<void> {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(1000);
  });
}

function optionFetches(): number {
  return fetchMock.mock.calls.filter(([url]) => String(url).includes('source=product_attributes')).length;
}

describe('ConfigPanel search field', () => {
  it('does not search again when the user types in another field', async () => {
    act(() => root.render(<Host initial={makeGraph(DEFINITION, CONFIG)} />));
    await settle();
    const initial = optionFetches();
    expect(initial).toBeGreaterThan(0);

    const field = container.querySelector('textarea')!;
    const setter = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value')!.set!;
    for (const text of ['H', 'He', 'Hel', 'Hell', 'Hello']) {
      act(() => {
        setter.call(field, text);
        field.dispatchEvent(new Event('input', { bubbles: true }));
      });
      await settle();
    }

    expect(container.querySelector('textarea')!.value).toBe('Hello');
    expect(optionFetches()).toBe(initial);
  });
});
