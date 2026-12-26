/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { renderToStaticMarkup } from 'react-dom/server';
import { describe as group, expect, it } from 'vitest';
import { TestOutcome } from '../src/components/Results';
import type { TestResult } from '../src/flow/api';
import type { Doc } from '../src/flow/doc';

const doc = { graph: { entry: 's1', nodes: [{ id: 's1', data: { step: { type: 'action', action: 'data.find_stock', config: {}, next: null } } }], edges: [] } } as unknown as Doc;

const show = (result: Partial<TestResult>): string =>
  renderToStaticMarkup(
    <TestOutcome
      result={{ messages: [], matched: true, conditions: [], steps: [], truncated: false, entity: null, ...result } as TestResult}
      doc={doc}
      describe={() => ({ title: 'Find the mugs', icon: 'get', tone: 'data' }) as never}
      onSelect={() => undefined}
    />,
  );

group('result of a test', () => {
  it('shows settings and findings in the words of the server', () => {
    const step = { step_key: 's1', type: 'action', status: 'would_run', would: 'Stock: 1 found', edge_taken: 'next', details: { input: { Maximum: '10' }, output: { Stock: 'Mug (24-MB01): 4' } } };
    const html = show({ steps: [step] as TestResult['steps'] });
    expect(html).toContain('Stock: 1 found');
    expect(html).toContain('Mug (24-MB01): 4');
    expect(html).toContain('Maximum');
  });

  it('says when another condition was enough', () => {
    const check = { path: '0', label: 'Country', operator: 'is', expected: 'Germany', actual: null, matched: false };
    const html = show({ conditions: [{ ...check, group_matched: true }] });
    expect(html).toContain('It’s empty. Another condition of the group was enough.');
    expect(html).not.toContain('is-no');
    expect(show({ conditions: [check] })).toContain('is-no');
  });

  it('names the step of a problem', () => {
    const message = { severity: 'error', code: 'X', message: 'Choose a list.', edge: null };
    expect(show({ messages: [{ ...message, step_key: 's1' }] as TestResult['messages'] })).toContain('<strong>Find the mugs</strong><span>Choose a list.</span>');
    expect(show({ messages: [{ ...message, step_key: null }] as TestResult['messages'] })).not.toContain('Find the mugs');
  });
});
