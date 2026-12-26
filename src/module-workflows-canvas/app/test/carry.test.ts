/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { carryText, toHtml, toText } from '../src/flow/carry';
import { describeStep } from '../src/flow/describe';
import type { ConfigField, StepNode } from '../src/types';
import { action, makeConfig } from './support';

const form: ConfigField[] = [
  { name: 'content', label: 'Content', type: 'select', required: false, default: 'text' },
  { name: 'body', label: 'Text', type: 'textarea', required: true, content: 'message', depends: { content: ['text'] } },
  { name: 'body_html', label: 'HTML', type: 'textarea', required: true, content: 'html', depends: { content: ['html'] } },
  { name: 'template', label: 'Template', type: 'select', required: true, depends: { content: ['template'] } },
];
const text = 'Hello {{ trigger.name | default: "you & me" }},\nR&D <3\n\n{{ trigger.items | table: "name: Name" }}\n\nBye';
const html = '<p>Hello {{ trigger.name | default: "you & me" }},<br>R&amp;D &lt;3</p>\n{{ trigger.items | table: "name: Name" }}\n<p>Bye</p>';

describe('switching between text and HTML', () => {
  it('goes there and back without a loss', () => {
    expect(toHtml(text)).toBe(html);
    expect(toText(html)).toBe(text);
    const asHtml = carryText(form, { body: text }, { body: text, content: 'html' });
    expect(asHtml).toEqual({ content: 'html', body_html: html });
    expect(carryText(form, asHtml, { ...asHtml, content: 'text' })).toEqual({ content: 'text', body: text });
  });

  it('keeps markup that a text can’t show', () => {
    const own = '<h2 style="color:red">Sale</h2><ul><li>One</li><li>Two</li></ul><style>p { margin: 0 }</style>';
    expect(carryText(form, { content: 'html', body_html: own }, { content: 'text', body_html: own })).toEqual({ content: 'text', body: 'Sale\n\n- One\n- Two', body_html: own });
  });

  it('never replaces what is already there', () => {
    const both = { body: 'Text', body_html: '<p>HTML</p>', content: 'html' };
    expect(carryText(form, { ...both, content: 'text' }, both)).toBe(both);
    const template = { body: 'Text', content: 'template' };
    expect(carryText(form, { body: 'Text' }, template)).toBe(template);
    const empty = { content: 'html' };
    expect(carryText(form, {}, empty)).toBe(empty);
  });
});

describe('what a card says about it', () => {
  it('names what is used, not the text that was left behind', () => {
    const meta = [action({ code: 'mail', configForm: form })];
    const config = makeConfig({ actionsMeta: meta, actions: { mail: { label: 'Send Email', group: 'Notify' } } });
    const step = (settings: Record<string, unknown>): StepNode => ({ type: 'action', action: 'mail', config: settings, next: null });
    expect(describeStep(step({ content: 'html', body: 'Old', body_html: '<b>New</b>' }), config).text).toBe('New');
  });
});
