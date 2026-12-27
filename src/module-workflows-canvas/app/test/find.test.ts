/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, it } from 'vitest';
import { action, makeConfig } from './support';
import { describeStep } from '../src/flow/describe';
import { docFrom } from '../src/flow/doc';
import { stepFinder } from '../src/flow/find';
import type { Definition, WorkflowMeta } from '../src/types';

it('finds steps by everything they say, from top to bottom', () => {
  const email = action({ code: 'notify.email', label: 'Send Email', group: 'Notify', configForm: [{ name: 'to', label: 'To', type: 'text' }, { name: 'subject', label: 'Subject', type: 'text' }, { name: 'body', label: 'Text', type: 'textarea' }] });
  const config = makeConfig({ actionsMeta: [email] });
  const step = (body: string, next: string | null): object => ({ type: 'action', action: 'notify.email', config: { to: 'a@example.com', subject: 'Hello', body }, next });
  const definition = {
    schema: 5, entry: 's1',
    steps: { s1: step('<b>Dear</b> {{ trigger.customer_firstname }}', 's2'), s2: step('Call the warehouse', 's3'), s3: { type: 'stop' } },
    ui: { nodes: { s1: { title: 'Thank you', note: 'Ask Jo first' } }, canvas: { notes: [{ id: 'n1', step: 's3', text: 'Until spring', x: 0, y: 0, width: 200, height: 80 }] } },
  } as unknown as Definition;
  const doc = docFrom(config, { ...(config.workflow as WorkflowMeta), definition });
  const cards = Object.fromEntries(doc.graph.nodes.map(({ id, data }) => [id, { ...describeStep(data.step, config), ...(doc.labels[id]?.title ? { title: doc.labels[id].title as string } : {}) }]));
  const find = stepFinder(['s1', 's2', 's3'], doc, cards, config);
  expect(find('send email')).toEqual(['s1', 's2']); // also by the name it had before
  expect(find('THANK')).toEqual(['s1']);
  expect(find('ask jo')).toEqual(['s1']);
  expect(find('warehouse')).toEqual(['s2']); // not on the card
  expect(find('spring')).toEqual(['s3']);
  expect(find('trigger')).toEqual([]); // nobody sees that
  expect(find('  ')).toEqual([]);
  const revised = stepFinder(['s3', 's2', 's1'], { ...doc, notes: [
    { ...doc.notes[0], text: 'Restock in autumn' }, { ...doc.notes[0], id: 'n2', text: 'Call Jo' },
  ] }, cards, config);
  expect(revised('spring')).toEqual([]);
  expect(revised('autumn Jo')).toEqual(['s3']);
  expect(revised('Jo')).toEqual(['s3', 's1']);
  expect(find('autumn')).toEqual([]);
});
