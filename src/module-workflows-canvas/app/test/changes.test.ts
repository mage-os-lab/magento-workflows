/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { changeRows, isSameWorkflow, merge, SETTINGS } from '../src/flow/compare';
import { docFrom, type Doc } from '../src/flow/doc';
import { START } from '../src/flow/flow';
import type { MountConfig, StepNode } from '../src/types';
import { action, makeConfig } from './support';

const config = makeConfig({
  knownSchemaVersion: 5,
  actions: { 'order.add_comment': { label: 'Add Order Comment', group: 'Sales' } },
  actionsMeta: [action({ configForm: [{ name: 'comment', label: 'Comment', type: 'textarea' }, { name: 'visible', label: 'Show it', type: 'boolean' }] })],
  workflowOptions: { entityTypes: [], websites: [{ value: '1', label: 'Main' }, { value: '2', label: 'Outlet' }] },
});
const comment = (text: string, next: string | null = null, visible = ''): StepNode => ({ type: 'action', action: 'order.add_comment', config: { comment: text, visible }, next });
const doc = (steps: Record<string, StepNode>, rest: object = {}): Doc => docFrom(config, { ...(config.workflow as NonNullable<MountConfig['workflow']>), definition: { schema: 5, entry: 's1', steps }, ...rest });

describe('what changed', () => {
  it('is said with old and new values, in the words of the form', () => {
    const rows = changeRows(doc({ s1: comment('Hello', 's2'), s2: comment('Bye') }), doc({ s1: comment('Good morning', 's3', '1'), s3: comment('New') }, { name: 'Greeting', websiteIds: [2, 1] }), config);
    expect(rows).toEqual([
      { id: SETTINGS, kind: 'changed', title: 'Settings', details: [{ label: 'Name', from: 'W', to: 'Greeting' }, { label: 'Websites', from: 'All', to: 'Main, Outlet' }] },
      { id: 's1', kind: 'changed', title: 'Add Order Comment', details: [{ label: 'Comment', from: 'Hello', to: 'Good morning' }, { label: 'Show it', from: 'No', to: 'Yes' }] },
      { id: 's3', kind: 'new', title: 'Add Order Comment', details: [] },
      { id: 's2', kind: 'removed', title: 'Add Order Comment', details: [] },
    ]);
  });

  it('names the steps a line went to and goes to now, remarks and notes', () => {
    const steps = { s1: comment('Hello', 's2'), s2: comment('Bye') };
    const ui = { nodes: { s2: { title: 'Farewell', note: 'Keep it short' } }, canvas: { notes: [{ id: 'n1', text: 'Ask Tom', x: 0, y: 0, width: 1, height: 1 }] } };
    expect(changeRows(doc(steps), doc({}, { definition: { schema: 5, entry: 's2', steps: { s1: comment('Hello'), s2: comment('Bye', 's1') }, ui } }), config)).toEqual([
      { id: SETTINGS, kind: 'changed', title: 'Settings', details: [{ label: 'Notes', from: '', to: 'Ask Tom' }] },
      { id: START, kind: 'changed', title: 'Start', details: [{ label: 'Goes on with', from: 'Add Order Comment', to: 'Farewell' }] },
      { id: 's1', kind: 'changed', title: 'Add Order Comment', details: [{ label: 'Goes on with', from: 'Add Order Comment', to: 'nothing' }] },
      { id: 's2', kind: 'changed', title: 'Farewell', details: [{ label: 'Remark for your team', from: '', to: 'Keep it short' }, { label: 'Goes on with', from: 'nothing', to: 'Add Order Comment' }] },
    ]);
  });
});

describe('changes of two people', () => {
  const base = doc({ s1: comment('Hello', 's2'), s2: comment('Bye') });
  const theirs = doc({ s1: comment('Good morning', 's2'), s2: comment('Bye') });

  it('fit together when they are about different steps, whoever changed the way', () => {
    const mine = doc({ s1: comment('Hello', 's3'), s3: comment('New', 's2'), s2: comment('See you') }, { name: 'Greeting' });
    const both = doc({ s1: comment('Good morning', 's3'), s3: comment('New', 's2'), s2: comment('See you') }, { name: 'Greeting' });
    expect(isSameWorkflow(merge(base, theirs, mine) as Doc, both)).toBe(true);
    expect(isSameWorkflow(merge(base, mine, theirs) as Doc, both)).toBe(true);
  });

  it('don’t fit together when one would be lost', () => {
    expect(merge(base, theirs, doc({ s1: comment('Hi', 's2'), s2: comment('Bye') }))).toBeNull();
    expect(merge(base, theirs, doc({ s2: comment('Bye') }, { definition: { schema: 5, entry: 's2', steps: { s2: comment('Bye') } } }))).toBeNull();
    expect(merge(base, doc({ s1: comment('Hello') }), doc({ s1: comment('Hello', 's2'), s2: comment('Bye', 's3'), s3: comment('New') }))).toBeNull();
  });

  it('are none when only the format differs', () => {
    expect(isSameWorkflow(base, doc({ s2: comment('Bye'), s1: comment('Hello', 's2') }))).toBe(true);
    expect(isSameWorkflow(base, theirs)).toBe(false);
    expect(isSameWorkflow(base, doc({ s1: comment('Hello'), s2: comment('Bye') }))).toBe(false);
  });
});
