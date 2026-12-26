/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 *
 * @vitest-environment jsdom
 */

import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { describe, expect, it } from 'vitest';
import { addConditionLabels } from '../src/conditionLabels';
import { useAttention, type Attention } from '../src/flow/attention';
import { docFrom, type Doc } from '../src/flow/doc';
import { addServerFindings, findIssues, NOWHERE, type Issue } from '../src/flow/issues';
import type { MountConfig, StepNode, ValidationMessage } from '../src/types';
import { action, makeConfig } from './support';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const config = makeConfig({
  knownSchemaVersion: 5,
  limits: { waitDays: 365 },
  actions: { mail: { label: 'Send Email', group: 'Notify' } },
  triggers: [{ event: 'sales.order.created', entity: 'sales_order', label: 'Order Created', group: 'Sales' }],
  actionsMeta: [action({ code: 'mail', configForm: [{ name: 'to', label: 'To', type: 'text', required: true }, { name: 'text', label: 'Text', type: 'textarea', required: true }, { name: 'rule', label: 'Rule', type: 'select', options_search: { source: 'rules' } }] })],
});
const docOf = (s1: StepNode, conditions: string | null = null): Doc => ({
  ...docFrom(config, { ...(config.workflow as NonNullable<MountConfig['workflow']>), definition: { schema: 5, entry: 's1', steps: { s1 } } }),
  conditions,
});
const mail = (settings: Record<string, unknown>): Doc => docOf({ type: 'action', action: 'mail', config: settings, next: null });

describe('when something missing is pointed out', () => {
  const issue = (field: string | undefined, step = 's1'): Issue => ({ step, field, text: `${step}.${field}`, blocking: true });
  const all = [issue('to'), issue('text'), issue(undefined, 's0')];

  const open = (): { attention: () => Attention; said: () => string[]; go: (step: string | null) => void; run: (change: (a: Attention) => void) => void } => {
    let latest = {} as Attention;
    let said: Issue[] = [];
    const root = createRoot(document.createElement('div'));
    const Probe = ({ step }: { step: string | null }): null => {
      latest = useAttention(step);
      said = latest.of(all);
      return null;
    };
    const go = (step: string | null): void => act(() => root.render(<Probe step={step} />));
    go('s1');
    return { attention: () => latest, said: () => said.map((i) => i.text), go, run: (change) => act(() => change(latest)) };
  };

  it('waits until a field of a new step was left', () => {
    const { said, run, go } = open();
    expect(said()).toHaveLength(3);
    run((a) => a.added('s1'));
    expect(said()).toEqual(['s0.undefined']);
    run((a) => a.enter('s1', 'to'));
    run((a) => a.leave('s1', 'to'));
    expect(said()).toEqual(['s1.to', 's0.undefined']);
    go('s2');
    expect(said()).toHaveLength(3);
  });

  it('never holds back what is about the whole workflow', () => {
    const { attention } = open();
    const point: Issue = { step: NOWHERE, text: 'Tell your team', blocking: false };
    expect(attention().of([point])).toEqual([point]);
  });

  it('says everything once somebody wants to turn the workflow on', () => {
    const { said, run } = open();
    run((a) => a.added('s1'));
    run((a) => a.askForAll());
    expect(said()).toHaveLength(3);
  });

  it('waits with the next gap of a field that is being filled in', () => {
    let latest = {} as Attention;
    let said: string[] = [];
    const root = createRoot(document.createElement('div'));
    const Probe = ({ text }: { text: string }): null => {
      latest = useAttention('s1');
      said = latest.of([{ step: 's1', field: 'conditions', text, blocking: true }]).map((i) => i.text);
      return null;
    };
    const say = (text: string): void => act(() => root.render(<Probe text={text} />));
    say('Add a condition.');
    act(() => latest.enter('s1', 'conditions'));
    expect(said).toHaveLength(1);
    say('It has no value.');
    expect(said).toEqual([]);
    act(() => latest.leave('s1', 'conditions'));
    expect(said).toHaveLength(1);
  });

  it('keeps saying what it said when somebody clicks into the field to fix it', () => {
    const { said, run } = open();
    run((a) => a.enter('s1', 'to'));
    expect(said()).toContain('s1.to');
    run((a) => a.added('s1'));
    run((a) => a.enter('s1', 'text'));
    expect(said()).not.toContain('s1.text');
  });
});

describe('where something missing is pointed out', () => {
  it('names the field, in the same words everywhere', () => {
    expect(findIssues(mail({}), config).map((i) => [i.field, i.text, i.atField])).toEqual([
      ['to', 'Fill in: To', 'Please fill this in.'],
      ['text', 'Fill in: Text', 'Please fill this in.'],
    ]);
  });

  it('leaves empty fields to the editor, and forgets old findings about the conditions of the start', () => {
    const found = (code: string, step_key: string | null): ValidationMessage => ({ severity: 'error', code, message: code, step_key, edge: null });
    const messages = [found('STEP_INCOMPLETE', 's1'), found('OTHER', 's1'), found('CONDITION_UNFINISHED', null)];
    const checked = mail({ to: 'a@example.com', text: 'Hi' });
    expect(addServerFindings([], messages, checked, undefined, checked).map((i) => [i.text, i.below])).toEqual([['OTHER', true], ['CONDITION_UNFINISHED', true]]);
    expect(addServerFindings([], messages, { ...checked, conditions: '{}' }, undefined, checked).map((i) => i.text)).toEqual(['OTHER']);
  });

  it('notices half a value', () => {
    const broken = (to: string): string[] => findIssues(mail({ to, text: 'Hi' }), config).map((i) => `${i.field}: ${i.text}`);
    expect(broken('{{')).toEqual(['to: “{{” isn’t a complete value. Delete it, or pick the value with “+”.']);
    expect(broken('{{ trigger.name')).toHaveLength(1);
    expect(broken('{{ trigger name }}')).toHaveLength(1);
    expect(broken('{"a": {"b": {{ trigger.id | default: "{x}" }}}}')).toEqual([]);
    expect(broken('{% if trigger.a %}{{ trigger.a | table: "name: Name" }}{% endif %}')).toEqual([]);
  });

  it('knows how long a step can wait', () => {
    const wait = (duration: string, business_days = false): string[] => findIssues(docOf({ type: 'delay', config: { duration, business_days }, next: null }), config).map((i) => i.atField ?? '');
    expect(wait('P365D')).toEqual([]);
    expect(wait('P366D')).toEqual(['At most 365 days']);
    expect(wait('P365D', true)).toEqual(['At most 365 days']);
    expect(wait('PT8760H')).toEqual([]);
    expect(wait('P2Y')).toHaveLength(1);
  });

  it('doesn’t let a condition without a value go live', () => {
    const tree = (value: unknown, operator = '=='): string => JSON.stringify({ type: 'All', conditions: [{ type: 'A', attribute: 'status', operator, value }] });
    const issues = (conditions: string): Issue[] => findIssues({ ...mail({ to: 'a@example.com', text: 'Hi' }), conditions }, config);
    expect(issues(tree(''))).toEqual([{ step: null, field: 'conditions', isCheck: true, text: 'A condition has no value yet.', atField: '', blocking: true }]);
    expect(issues(tree([]))).toHaveLength(1);
    expect(issues(tree('0'))).toEqual([]);
    expect(issues(tree('', 'empty'))).toEqual([]);
  });

  it('wants a number where one is compared', () => {
    addConditionLabels('', { type: 'Order', kind: 'leaf', label: 'Order', attributes: { grand_total: { label: 'Order Total', input_type: 'numeric', value_element: 'text', operators: [] } } });
    const issues = (value: string, operator = '>='): string[] =>
      findIssues({ ...mail({ to: 'a@example.com', text: 'Hi' }), conditions: JSON.stringify({ type: 'All', conditions: [{ type: 'Order', attribute: 'grand_total', operator, value }] }) }, config).map((i) => i.text);
    expect(issues('1.000,50')).toEqual(['“1.000,50” isn’t a number. Write it like 1,000.50.']);
    expect([issues('1000.50'), issues('{{ steps.s1.total }}'), issues('10, 20', '()')]).toEqual([[], [], []]);
  });

  it('knows an address that can’t be one', () => {
    const form = (settings: Record<string, unknown>): string[] =>
      findIssues(mail(settings), {
        ...config,
        actionsMeta: [action({ code: 'mail', configForm: [{ name: 'to', label: 'To', type: 'text', placeholder: 'name@example.com' }, { name: 'reply_to', label: 'Answers go to', type: 'text' }, { name: 'url', label: 'Address', type: 'text', content: 'address' }, { name: 'price', label: 'Price', type: 'text', placeholder: '19.90' }] })],
      }).map((i) => `${i.field}: ${i.text}`);
    expect(form({ to: 'emma' })).toEqual(['to: "emma" is not an email address.']);
    expect(form({ to: 'a@example.com, {{ trigger.email }}; team@{{ trigger.host }}', reply_to: 'b@example.com' })).toEqual([]);
    expect(form({ reply_to: 'b@example' })).toHaveLength(1);
    expect(form({ url: 'example.com' })).toEqual(['url: Enter a whole address, such as https://example.com/orders.']);
    expect(form({ url: 'http://example.com' })[0]).toContain('must start with https://');
    expect(form({ url: 'http://example.com', allow_http: true })).toEqual([]);
    expect(form({ url: '{{ secrets.SHOP }}/orders', price: '{{ trigger.price }}' })).toEqual([]);
    expect(form({ price: 'cheap' })[0]).toContain('“cheap” isn’t a number');
  });
});
