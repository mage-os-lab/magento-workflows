/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type Page } from '@playwright/test';
import { config, EditorPage } from './page';

const step = {
  ...config.actionsMeta[1], code: 'data.customer_segment', label: 'Check Customer Segment',
  configForm: [{ name: 'segment', label: 'Customer segment', type: 'select', required: true }],
};

async function open(page: Page, delay = false) {
  const calls: URLSearchParams[] = [];
  let generation = 0;
  const editor = await new EditorPage(page).open({
    actionsMeta: [...config.actionsMeta, step],
    actions: { ...config.actions, 'data.customer_segment': { label: 'Check Customer Segment', group: 'Get Data' } },
    workflow: { ...config.workflow, websiteIds: [2] },
    endpoints: { ...config.endpoints, segments: '/__segments' },
  });
  await page.route('**/__segments', async (route) => {
    const form = new URLSearchParams(route.request().postData() ?? '');
    calls.push(form);
    const task = form.get('task');
    const data = JSON.parse(form.get('criteria') ?? '{}');
    if (task === 'choices') return route.fulfill({ json: {
      websites: [{ value: '1', label: 'Main store', currency: 'USD' }, { value: '2', label: 'Outlet', currency: 'EUR' }],
      groups: [{ value: '1', label: 'General' }], countries: [{ value: 'DE', label: 'Germany' }], maxRules: 20, canPreview: true,
    } });
    if (task === 'read') return route.fulfill({ json: { segment: {
      name: 'Returning', websiteId: 2, match: 'all', rules: [{ field: 'orders', operator: 'gte', value: '2' }],
    } } });
    if (task === 'preview') {
      if (delay && data.rules[0].field === 'orders') await new Promise((done) => setTimeout(done, 1800));
      return route.fulfill({ json: { count: data.rules[0].field === 'orders' ? 24 : 1, more: false } });
    }
    if (task === 'save') {
      const code = 'sg' + ++generation;
      return route.fulfill({ json: { code, options: [{ value: code, label: data.name + ' · Outlet', websiteId: 2 }] } });
    }
    if (task === 'remove') return route.fulfill({ status: 422, json: { error: 'Another workflow still uses this segment.' } });
    return route.fulfill({ json: { options: [] } });
  });
  await editor.startWith('Order Created');
  expect(calls).toHaveLength(0);
  await editor.add('Check Customer Segment');
  await page.getByRole('button', { name: 'New segment' }).press('Enter');
  const dialog = page.getByRole('dialog', { name: 'New customer segment' });
  await expect(dialog.getByRole('textbox', { name: 'Segment name' })).toBeFocused();
  return { calls, dialog, editor };
}

test('creates a customer segment by keyboard and stores only its code', async ({ page }) => {
  const { editor, dialog, calls } = await open(page);
  await expect(dialog.getByRole('combobox', { name: 'Website' })).toHaveValue('2');
  await dialog.getByRole('button', { name: 'High spenders' }).press('Enter');
  await dialog.getByLabel('Value for condition 1').fill('350,50');
  await dialog.getByRole('button', { name: 'Add condition' }).press('Enter');
  const field = dialog.getByLabel('Field for condition 2');
  await expect(field).toBeFocused();
  await field.selectOption('country');
  const save = dialog.getByRole('button', { name: 'Save segment' });
  await expect(save).toBeDisabled();
  await dialog.getByLabel('Value for condition 2').selectOption('DE');
  await expect(dialog.getByRole('status')).toHaveText('1 customer');
  const preview = JSON.parse(calls.filter((c) => c.get('task') === 'preview').at(-1)?.get('criteria') ?? '{}');
  expect(preview).toEqual({ websiteId: 2, match: 'all', rules: [
    { field: 'spent', operator: 'gte', value: '350.50' }, { field: 'country', operator: 'eq', value: 'DE' },
  ] });
  await save.press('Enter');
  await expect(dialog).toHaveCount(0);
  await expect(editor.card('Check Customer Segment')).toContainText('High spenders · Outlet');
  const definition = await editor.saved();
  expect(definition.steps[definition.entry].config).toEqual({ segment: 'sg1' });
  expect(JSON.stringify(definition)).not.toContain('High spenders');
});

test('segment counts ignore a late answer, a changed website and incomplete rules', async ({ page }) => {
  const { dialog, calls } = await open(page, true);
  await expect.poll(() => calls.some((c) => c.get('task') === 'preview')).toBe(true);
  await dialog.getByRole('button', { name: 'Lapsed buyers' }).click();
  await expect(dialog.getByRole('status')).toHaveText('1 customer');
  await page.waitForTimeout(1500);
  await expect(dialog.getByRole('status')).toHaveText('1 customer');
  await dialog.getByLabel('Website').selectOption('1');
  await expect(dialog.getByRole('button', { name: 'Save segment' })).toBeDisabled();
  await expect(dialog.getByRole('status')).not.toContainText('1 customer');
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  expect(calls.some((c) => c.get('task') === 'save')).toBe(false);
});

test('a saved segment can be inspected and copied on a phone, never edited in place', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 680 });
  const { dialog, calls } = await open(page);
  await dialog.getByLabel('Segment name').fill('Returning');
  await expect(dialog.getByRole('status')).toHaveText('24 customers');
  await expect(dialog.getByRole('button', { name: 'Save segment' })).toBeInViewport({ ratio: 1 });
  expect(await dialog.evaluate((node) => [node, ...node.querySelectorAll('.wfe-segment__body,.wfe-segment__row,footer')]
    .every((el) => el.scrollWidth <= el.clientWidth))).toBe(true);
  await dialog.getByRole('button', { name: 'Save segment' }).click();
  await page.getByRole('button', { name: 'View conditions' }).click();
  const saved = page.getByRole('dialog', { name: 'Saved segment' });
  await expect(saved.getByLabel('Segment name')).toBeDisabled();
  await saved.getByRole('button', { name: 'Remove', exact: true }).click();
  const cancel = saved.getByRole('button', { name: 'Keep segment' });
  await expect(cancel).toBeFocused();
  await saved.getByRole('button', { name: 'Remove segment' }).click();
  await expect(saved.getByRole('alert')).toHaveText('Another workflow still uses this segment.');
  await cancel.click();
  await saved.getByRole('button', { name: 'Make a copy' }).click();
  const copy = page.getByRole('dialog', { name: 'Copy customer segment' });
  await expect(copy.getByLabel('Segment name')).toHaveValue('');
  await copy.getByLabel('Segment name').fill('Regulars');
  await copy.getByLabel('Value for condition 1').fill('3');
  await copy.getByRole('button', { name: 'Save copy' }).click();
  await expect(copy).toHaveCount(0);
  await expect(page.getByRole('combobox', { name: 'Customer segment' })).toHaveValue('sg2');
  expect(calls.filter((c) => c.get('task') === 'save').map((c) => c.get('code'))).toEqual([null, null]);
});

for (const [direction, label] of [['joined', 'Customer Joined Segment'], ['left', 'Customer Left Segment']]) {
  test(label + ' starts only for the chosen segment and stores its reference', async ({ page }) => {
    const source = {
      event: 'customer.segment_' + direction, entity: 'customer', label, group: 'Customer', available: true,
      fields: [{ ...step.configForm[0], help: 'The first check records current members without starting a run.' }],
    };
    const editor = await new EditorPage(page).open({
      triggers: [...config.triggers, source],
      endpoints: { ...config.endpoints, segments: '/__segments' },
      actionsMeta: config.actionsMeta.map((item) => item.code === 'notify.webhook' ? { ...item, applicableEntities: [] } : item),
      workflow: { ...config.workflow, websiteIds: [2] },
    });
    await page.route('**/__segments', (route) => route.fulfill({ json: { options: [
      { value: 'sg1', label: 'Lapsed customers · Main', websiteId: 1 },
      { value: 'sg2', label: 'Buyers · Outlet', websiteId: 2 },
    ] } }));
    await editor.startWith(label);
    const panel = page.getByRole('complementary', { name: label });
    await expect(panel).toContainText('The first check records current members');
    const select = panel.getByLabel('Customer segment');
    await expect(select.locator('option[value="sg1"]')).toBeDisabled();
    await expect(panel.getByRole('button', { name: 'New segment' })).toBeVisible();
    await select.selectOption('sg2');
    await expect(editor.card(label)).toContainText('Buyers · Outlet');
    await expect(editor.card(label)).not.toContainText('sg2');
    await editor.add('http request');
    const definition = await editor.saved();
    expect(definition.trigger_config).toEqual({ segment: 'sg2' });
    expect(JSON.stringify(definition)).not.toContain('Buyers');
    await editor.card(label).click();
    await expect(select).toHaveValue('sg2');
    await expect(panel).not.toContainText('Choose an available option');
  });
}

test('Mago proposes segment conditions for review and cannot choose a website or save the segment', async ({ page }) => {
  const calls: URLSearchParams[] = [];
  const source = {
    event: 'customer.segment_joined', entity: 'customer', label: 'Customer Joined Segment',
    group: 'Customer', available: true, fields: step.configForm,
  };
  const editor = await new EditorPage(page).open({
    suggestion: { prompt: 'Log customers who have spent at least 250 after their third order.', source: 'Mago' },
    triggers: [...config.triggers, source],
    endpoints: { ...config.endpoints, segments: '/__segments' },
    actionsMeta: config.actionsMeta.map((item) => item.code === 'order.add_comment' ? { ...item, applicableEntities: [] } : item),
    workflow: { ...config.workflow, websiteIds: [2] },
  });
  await page.route('**/__segments', (route) => {
    const form = new URLSearchParams(route.request().postData() ?? '');
    calls.push(form);
    const task = form.get('task');
    if (task === 'choices') return route.fulfill({ json: {
      websites: [{ value: '1', label: 'Main store', currency: 'USD' }, { value: '2', label: 'Outlet', currency: 'EUR' }],
      groups: [], countries: [], maxRules: 20, canPreview: true,
    } });
    if (task === 'preview') return route.fulfill({ json: { count: 15, more: false } });
    if (task === 'save') return route.fulfill({ json: { code: 'sg4', options: [
      { value: 'sg4', label: 'Loyal shoppers · Outlet', websiteId: 2 },
    ] } });
    return route.fulfill({ json: { options: [] } });
  });
  const criteria = { match: 'all', rules: [
    { field: 'orders', operator: 'gte', value: '3' },
    { field: 'spent', operator: 'gte', value: '250' },
  ] };
  editor.drafts.push({
    ok: true, summary: 'Check the suggested segment.', open_points: ['Discuss timing with the team.'], messages: [],
    setup_notes: ['Choose the saved segment to watch.'],
    trigger_suggestion: { segment: criteria },
    workflow: {
      name: 'Loyal shoppers', entity_type: 'customer', trigger_type: 'event', trigger_ref: source.event,
      conditions_serialized: null, definition: JSON.stringify({ schema: 5, entry: 'note', steps: {
        note: { type: 'action', action: 'order.add_comment', config: { comment: 'Returning buyer' }, next: null },
      } }),
    },
  });
  await page.getByRole('button', { name: 'Build a draft' }).click();
  await expect(page.getByText('Review the suggested conditions or choose a saved segment.').first()).toBeVisible();
  await expect(page.getByRole('button', { name: 'Done: Discuss timing with the team.' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Done: Choose the saved segment to watch.' })).toHaveCount(0);
  const notes = page.getByText('Notes from the original suggestion');
  await expect(page.getByText('Choose the saved segment to watch.', { exact: true })).not.toBeVisible();
  await notes.press('Enter');
  await expect(page.getByText('Choose the saved segment to watch.', { exact: true })).toBeVisible();
  await notes.press('Enter');
  const before = await editor.saved();
  expect(before.trigger_config).toBeUndefined();
  expect(JSON.stringify(before)).not.toContain('spent');
  expect(calls.map((call) => call.get('task'))).not.toContain('save');
  await editor.card(source.label).click();
  const review = page.getByRole('button', { name: 'Review suggested conditions' });
  await review.press('Enter');
  const dialog = page.getByRole('dialog', { name: 'Review suggested segment' });
  await expect(dialog.getByLabel('Website')).toHaveCSS('border-top-color', 'rgb(181, 181, 181)');
  await expect(dialog.getByLabel('Segment name')).toHaveValue('');
  await expect(dialog.getByLabel('Website')).toHaveValue('2');
  await expect(dialog.getByLabel('Value for condition 1')).toHaveValue('3');
  await expect(dialog.getByLabel('Value for condition 2')).toHaveValue('250');
  await expect(dialog.getByRole('status')).toHaveText('15 customers');
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  expect(calls.some((call) => call.get('task') === 'save')).toBe(false);
  await page.setViewportSize({ width: 390, height: 844 });
  await review.click();
  await dialog.getByLabel('Segment name').fill('Loyal shoppers');
  await dialog.getByLabel('Value for condition 2').fill('300');
  await dialog.getByRole('button', { name: 'Save segment' }).click();
  await expect(dialog).toHaveCount(0);
  await expect(review).toHaveCount(0);
  const saves = calls.filter((call) => call.get('task') === 'save');
  expect(saves).toHaveLength(1);
  expect(JSON.parse(saves[0].get('criteria') ?? '{}')).toEqual({
    websiteId: 2, name: 'Loyal shoppers', match: 'all', rules: [criteria.rules[0], { ...criteria.rules[1], value: '300' }],
  });
  expect((await editor.saved()).trigger_config).toEqual({ segment: 'sg4' });
  await expect(editor.card(source.label)).not.toContainText('Needs attention');
  expect(editor.posted.some((post) => post.kind === 'toggle' || post.kind === 'apply')).toBe(false);
});
