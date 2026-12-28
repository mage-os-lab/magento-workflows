/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type Page } from '@playwright/test';
import { comment, config, EditorPage } from './page';

const action = {
  code: 'flow.run_code', label: 'Run Code', group: 'Flow', applicableEntities: [], outputFields: { console: 'Console log' },
  configForm: [
    { name: 'inputs', label: 'Inputs', type: 'textarea', content: 'literal', required: true, default: '{}' },
    { name: 'outputs', label: 'Results', type: 'textarea', content: 'literal', required: true, default: '{"value":"number"}' },
    { name: 'code', label: 'JavaScript', type: 'textarea', content: 'literal', required: true },
  ],
};

async function open(page: Page, values: object = { inputs: '{}', outputs: '{"value":"number"}' }) {
  const editor = new EditorPage(page);
  editor.eventValues.push({ path: 'trigger.total_qty_ordered', label: 'Number of items', group: 'Order', common: true, type: 'text', sample: '7' });
  await editor.openSteps({
    s1: { type: 'action', action: action.code, config: values, next: 's2' }, s2: comment('Next'),
  }, 's1', {}, {
    actions: { ...config.actions, [action.code]: { label: action.label, group: action.group } },
    actionsMeta: [...config.actionsMeta, action], secrets: ['private_key'],
  });
  await editor.card('Run Code').click();
  return editor;
}

test('a loop can use a simple value from Run Code without a missing variable warning', async ({ page }) => {
  const editor = new EditorPage(page);
  await editor.openSteps({
    s1: { type: 'action', action: action.code, config: { inputs: '{}', outputs: '{"numbers":"integer[]"}', code: 'export default function main() { return { numbers: [1, 2, 3] }; }' }, next: 's2' },
    s2: { type: 'foreach', list: 'steps.s1.numbers', body: 's3', next: null },
    s3: comment('Packing label {{ item }}'),
  }, 's1', {}, {
    actions: { ...config.actions, [action.code]: { label: action.label, group: action.group } },
    actionsMeta: [...config.actionsMeta, action],
  });
  const body = page.locator('[data-wf-card="s3"]');
  await expect(body).toContainText('Packing label [Current item]');
  await expect(body).not.toContainText('Needs attention');
});

test('Run Code starts with the order example and keeps the source out of value lookups', async ({ page }) => {
  const editor = await open(page);
  await expect(page.getByText('How many cartons do I need?')).toBeVisible();
  await page.getByRole('button', { name: 'Use this example' }).click();
  await expect(editor.card('Run Code')).toContainText('Returns Cartons');
  await expect(page.getByLabel('JavaScript', { exact: true })).toHaveValue(/Math.ceil/);
  const editorSize = await page.locator('.wfe-script textarea').evaluate((area) => [area.clientHeight, area.scrollHeight]);
  expect(editorSize[0]).toBeGreaterThanOrEqual(editorSize[1] - 1);
  const saved = (await editor.saved()).steps.s1.config;
  expect(saved).toMatchObject({ inputs: '{"units":"trigger.total_qty_ordered"}', outputs: '{"cartons":"integer"}' });
  await editor.card('Add Order Comment').click();
  await expect.poll(() => editor.posted.filter((p) => p.kind === 'variables').some((p) => p.fields.get('definition')?.includes('cartons'))).toBe(true);
  for (const request of editor.posted.filter((p) => p.kind === 'variables')) {
    const definition = request.fields.get('definition') ?? '';
    expect(definition).not.toContain('Math.ceil');
    expect(definition).not.toContain('trigger.total_qty_ordered');
  }
});

test('Run Code names inputs and list columns without editing JSON', async ({ page }) => {
  const editor = await open(page);
  await page.getByRole('button', { name: 'Add input' }).click();
  await page.getByRole('textbox', { name: 'Input name 1' }).fill('number');
  await page.getByRole('button', { name: 'Value for number' }).click();
  await expect(page.getByText('private_key')).toHaveCount(0);
  await page.getByRole('option', { name: 'Order number' }).click();
  await page.getByLabel('JavaScript', { exact: true }).fill('export default function main(input) { return { boxes: [{ label: input.number, qty: 1 }] }; }');
  await page.getByRole('textbox', { name: 'Result name 1' }).fill('boxes');
  await page.getByRole('combobox', { name: 'Type of boxes' }).selectOption('rows');
  await page.getByRole('button', { name: 'Add column' }).click();
  const next = page.getByRole('textbox', { name: 'Column name 2' });
  await next.fill('label');
  await expect(page.getByText('This name is already in use.')).toBeVisible();
  await next.fill('qty');
  await page.getByRole('combobox', { name: 'Type of qty' }).selectOption('integer');
  expect((await editor.saved()).steps.s1.config).toMatchObject({ inputs: '{"number":"trigger.increment_id"}', outputs: '{"boxes":[{"label":"string","qty":"integer"}]}' });
});

test('Run Code preserves unfinished declarations for repair and JavaScript literals for the worker', async ({ page }) => {
  const code = 'export default function main() { return { title: "{{ steps.missing.x }}" }; }';
  const editor = await open(page, { inputs: '{}', outputs: '{"title":', code });
  await expect(page.getByRole('button', { name: 'Use this example' })).toHaveCount(0);
  await page.locator('[data-field="outputs"] textarea').fill('{"title":"string"}');
  await expect(page.getByRole('textbox', { name: 'Result name 1' })).toHaveValue('title');
  await expect(editor.card('Run Code')).toContainText('Returns Title');
  expect((await editor.saved()).steps.s1.config).toEqual({ inputs: '{}', outputs: '{"title":"string"}', code });
});

test('Run Code displays results named checks or cases as values in the test panel', async ({ page }) => {
  const editor = await open(page, {
    inputs: '{}', outputs: '{"checks":"string","cases":"string"}',
    code: 'export default function main() { return { checks: "Passed", cases: "Two" }; }',
  });
  editor.testResult = {
    messages: [], matched: true, entity: null, truncated: false,
    steps: [{
      step_key: 's1', type: 'action', status: 'would_run', would: 'Calculated the declared results.', edge_taken: 'next',
      output: { checks: 'Passed', cases: 'Two' }, details: { input: {}, output: { checks: 'Passed', cases: 'Two' } },
    }],
  };
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(page.locator('.wfe-run dd')).toHaveText(['Passed', 'Two']);
  await expect(page.locator('.wfe-run dd').first()).toBeVisible();
});

test('Run Code keeps the phone panel anchored when the editor scrolls to the function', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await open(page, {
    inputs: '{"units":"trigger.total_qty_ordered"}', outputs: '{"cartons":"integer"}',
    code: 'export default function main(input) {\n  const qty = Number(input.units);\n  return { cartons: Math.ceil(qty / 6) };\n}',
  });
  const panel = page.locator('.wfe-panel');
  await expect(panel).toBeVisible();
  await panel.locator('.wfe-script').evaluate((area) => area.scrollIntoView({ block: 'center', behavior: 'instant' }));
  const bottom = await panel.evaluate((el) => el.getBoundingClientRect().bottom);
  expect(bottom).toBeCloseTo(await page.locator('.wfe-main').evaluate((el) => el.getBoundingClientRect().bottom), 0);
});

test('a name that starts with a digit never ends up in another result', async ({ page }) => {
  const editor = await open(page, { inputs: '{}', outputs: '{"total":"number","rate":"number"}', code: 'x' });
  const second = page.getByRole('textbox', { name: 'Result name 2' });
  await second.press('ControlOrMeta+a');
  await page.keyboard.type('2');
  await expect(page.locator('.wfe-entries [role=alert]')).toContainText('Start names with a letter.');
  await page.keyboard.type('nd_rate');
  await expect(second).toHaveValue('2nd_rate');
  expect((await editor.saved()).steps.s1.config).toMatchObject({ outputs: '{"total":"number","2nd_rate":"number"}' });
});
