/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type Page } from '@playwright/test';
import { check, comment, config, EditorPage, hold, ORDER, type Posted } from './page';

/**
 * What a merchant does with a workflow as a whole: turn it on and off, test it,
 * look at versions, save files, and work on it with somebody else.
 */

test.describe.configure({ mode: 'parallel' });

let editor: EditorPage;
const errors: string[] = [];

test.beforeEach(({ page }) => {
  errors.length = 0;
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => m.type() === 'error' && !/\b(400|401|403|404|409|422)\b/.test(m.text()) && errors.push(m.text()));
  editor = new EditorPage(page);
});

test.afterEach(() => expect(errors).toEqual([]));

/** Replaces the comment of the step that is open. */
const rewrite = async (page: Page, text: string): Promise<void> => {
  await page.getByRole('textbox', { name: 'Comment' }).press('ControlOrMeta+a');
  await page.keyboard.type(text);
};
const status = (value: string): string => JSON.stringify({ type: `${ORDER}Combine`, aggregator: 'all', value: '1', conditions: [{ type: `${ORDER}Attribute`, attribute: 'status', operator: '==', value }] });
const kinds = (): string[] => editor.posted.map((p) => p.kind);

test('what the shop has to say about a workflow is there when it opens', async ({ page }) => {
  const about = (step_key: string, message: string): object => ({ severity: 'warning', code: 'X', message, step_key, edge: null, field: 'comment' });
  const editor = await new EditorPage(page).openSteps({ s1: comment('Hello', 's2'), s2: hold() }, 's1', {}, { messages: [about('s1', 'Nobody can stop these emails.')] });
  await expect(editor.card('Add Order Comment')).toContainText('Needs attention');
  await editor.card('Add Order Comment').click();
  await expect(page.locator('[data-field=comment]')).toContainText('Nobody can stop these emails.');
  // It's about what was stored
  await page.locator('[data-field=comment] [contenteditable]').fill('Something else');
  await expect(editor.card('Needs attention')).toHaveCount(0);
});

test('a workflow that was deleted leads back to the others', async ({ page }) => {
  await new EditorPage(page).open({ workflow: null });
  await expect(page.getByText('This workflow doesn’t exist any more.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'All workflows' })).toHaveAttribute('href', '/__list');
});

test('turning on leads to what is missing, one after the other', async ({ page }) => {
  await editor.openSteps({ s1: comment('', 's2'), s2: hold('s3'), s3: comment('') });
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('2 things are still missing before it can go live. This is the first one.');
  await expect(page.getByRole('textbox', { name: 'Comment' })).toBeFocused();
  await page.keyboard.type('First');
  await expect(page.locator('.wfe-notice p')).toHaveCount(0);
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('This is still missing before it can go live.');
  await expect(page.getByRole('textbox', { name: 'Comment' })).toHaveText('');
  await page.keyboard.type('Second');
  expect(kinds()).not.toContain('toggle');
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('The workflow is on. It runs from now on, not for what happened before.');
});

test('a workflow without steps says what to do', async ({ page }) => {
  await editor.open();
  await editor.startWith('Order Paid');
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('Add at least one step.');
  await expect(page.getByRole('button', { name: 'Add the first step' })).toBeVisible();
});

test('a start that is gone is named where people look', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello') }, 's1', { triggerRef: 'acme.gone' });
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText(
    'This is still missing before it can go live. This start doesn’t work any more. The extension it belongs to is missing.'
  );
  expect(kinds()).not.toContain('toggle');
});

test('turning off asks about the runs that are going, and they can be stopped later', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', { status: 1, version: 1 });
  editor.openRuns = { going: 2, retrying: 1 };
  await page.getByRole('button', { name: 'Turn off' }).click();
  const question = page.getByRole('dialog', { name: 'The workflow is off' });
  await expect(question).toContainText('3 runs are still waiting or running and will finish. Cancel them?');
  await question.getByRole('button', { name: 'Let them finish' }).click();
  expect(kinds()).not.toContain('cancelOpen');
  await expect(page.locator('.wfe-state')).toHaveText('Off');
  await page.getByRole('button', { name: '3 runs still going' }).click();
  await question.getByRole('button', { name: 'Cancel the runs' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('3 runs are canceled.');
  await expect(page.getByRole('button', { name: /still going/ })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Turn on' })).toBeVisible();
});

test('the publication notice distinguishes waits that check the new version', async ({ page }) => {
  await editor.openSteps({ s1: comment('One') }, 's1', { status: 1, version: 1 });
  editor.openRuns = { going: 3, retrying: 0, following: 2 };
  await editor.add('hold');
  await page.getByRole('button', { name: 'Apply changes' }).click();
  await expect(page.locator('.wfe-banner')).toContainText('2 waiting runs will check your published changes');
  await expect(page.locator('.wfe-banner')).not.toContainText('go on without them');
  await page.getByRole('button', { name: 'Let them finish' }).click();
  await expect(page.locator('.wfe-banner')).toHaveCount(0);
});

test('applying changes says what happens to runs that already started, until somebody decides', async ({ page }) => {
  await editor.openSteps({ s1: comment('One') }, 's1', { status: 1, version: 1 });
  editor.openRuns = { going: 3, retrying: 2 };
  await editor.add('hold');
  await page.getByRole('button', { name: 'Apply changes' }).click();
  const [going, retrying] = [page.locator('.wfe-banner').nth(0), page.locator('.wfe-banner').nth(1)];
  await expect(going).toContainText('Your changes are live for new runs. 3 runs that already started go on without them.');
  await retrying.getByRole('button', { name: 'Try again now' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('The runs are tried again now.');
  await expect(page.locator('.wfe-notice').getByRole('button', { name: 'Show runs' })).toBeVisible();
  await expect(page.locator('.wfe-banner')).toHaveCount(1);
  await going.getByRole('button', { name: 'Let them finish' }).click();
  await expect(page.locator('.wfe-banner')).toHaveCount(0);
  expect(editor.posted.find((p) => p.kind === 'apply')?.fields.get('expected_version')).toBe('1');
});

test('runs that failed can be tried again after a repair', async ({ page }) => {
  await editor.openSteps({ s1: comment('One') }, 's1', { status: 1, version: 1 });
  editor.openRuns = { going: 0, retrying: 0, failed: 2 };
  await editor.add('hold');
  await page.getByRole('button', { name: 'Apply changes' }).click();
  await expect(page.locator('.wfe-banner')).toContainText('2 runs stopped with an error. Try them again right now, with your changes?');
  await page.locator('.wfe-banner').getByRole('button', { name: 'Try again now' }).click();
  await expect(page.locator('.wfe-banner')).toHaveCount(0);
  expect(editor.posted.find((p) => p.kind === 'retryNow')?.fields.get('failed')).toBe('1');
});

test('canceling the runs of before leaves those alone that started since', async ({ page }) => {
  await editor.openSteps({ s1: comment('One') }, 's1', { status: 1, version: 1 });
  editor.openRuns = { going: 1, retrying: 0 };
  await editor.add('hold');
  await page.getByRole('button', { name: 'Apply changes' }).click();
  await page.locator('.wfe-banner').getByRole('button', { name: 'Cancel the run' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('1 run is canceled.');
  expect(editor.posted.find((p) => p.kind === 'cancelOpen')?.fields.get('before_version')).toBe('2');
});

test('nothing goes live that somebody else changed', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', { version: 1, updatedAt: '2026-12-24T10:00:00Z' });
  await page.route('**/__toggle', (route) => route.fulfill({ status: 409, json: { conflict: { updatedAt: '2026-12-24T11:00:00Z', updatedBy: 'joe' } } }));
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-panel')).toContainText('joe changed this workflow in the meantime');
  await expect(page.locator('.wfe-changes').first()).toContainText('Add Order Comment');
  await expect(page.locator('.wfe-panel')).toContainText('You have nothing to lose');
  await expect(page.locator('.wfe-state')).toHaveText('Off');
  await expect(page.getByRole('button', { name: 'Turn on' })).toBeDisabled();
});

test('turning off and discarding never cost what somebody else changed', async ({ page }) => {
  await editor.openSteps({ s1: comment('Mine') }, 's1', { status: 1, version: 2, hasDraft: true, updatedAt: 'seen' });
  await page.getByRole('button', { name: 'Turn off' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('The workflow is off.');
  await editor.card('Add Order Comment').click();
  await rewrite(page, 'Still mine');
  await editor.saved();
  // The answer said that the workflow is newer, which nobody has looked at
  expect(editor.posted.find((p) => p.kind === 'saveJson')?.fields.get('expected_updated_at')).toBe('seen');

  await editor.openSteps({ s1: comment('Mine') }, 's1', { status: 1, version: 2, hasDraft: true, updatedAt: 'seen' });
  await page.route('**/__discardDraft', (route) => {
    expect(new URLSearchParams(route.request().postData() ?? '').get('expected_updated_at')).toBe('seen');
    return route.fulfill({ status: 409, json: { conflict: { updatedAt: '2026-12-24T11:00:00Z', updatedBy: 'joe' } } });
  });
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Discard changes' }).click();
  await expect(page.locator('.wfe-panel')).toContainText('joe changed this workflow in the meantime');
  await expect(editor.card('Add Order Comment')).toContainText('Mine');
});

test('a workflow can be deleted where it is', async ({ page }) => {
  await editor.openSteps({ s1: hold() });
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Delete workflow' }).click();
  await page.getByRole('dialog', { name: 'Delete “Saved”?' }).getByRole('button', { name: 'Delete workflow' }).click();
  await expect(page).toHaveTitle('Workflows');
  expect(editor.posted[0].fields.get('workflow_id')).toBe('7');
});

test('says that all workflows are paused, and starts them again', async ({ page }) => {
  await editor.open({
    notices: { paused: 'All workflows are paused since 10:00 AM by joe.' },
    workflow: { ...config.workflow, id: 7, name: 'Saved', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps: { s1: hold() } } },
  });
  await expect(page.getByRole('alert')).toContainText('All workflows are paused since 10:00 AM by joe.');
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('The workflow is on. It starts nothing yet, because all workflows are paused.');
  await page.getByRole('button', { name: 'Start them again' }).click();
  await expect(page.locator('.wfe-banner')).toContainText('The workflows start again.');
  await page.getByRole('button', { name: 'Close' }).click();
  await expect(page.locator('.wfe-banner')).toHaveCount(0);
});

test('a workflow that was turned off by its errors says so', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', { status: 3, version: 1 });
  await expect(page.locator('.wfe-state')).toHaveText('Off after errors');
  await expect(page.getByRole('alert')).toContainText('This workflow was turned off because its runs kept failing.');
  await expect(page.getByRole('link', { name: 'Show runs' })).toBeVisible();
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.getByRole('alert')).toHaveCount(0);
});

test('in a narrow window with long words, every button can be reached', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 720 });
  await editor.openSteps({ s1: hold() }, 's1', { status: 1, version: 1, hasDraft: true }, { i18n: { 'Apply changes': 'Änderungen übernehmen', 'Turn off': 'Ausschalten' } });
  for (const name of ['Test', 'More', 'Änderungen übernehmen', 'Ausschalten']) {
    await expect(page.getByRole('button', { name, exact: true })).toBeInViewport({ ratio: 1 });
  }
  await editor.openSteps({ s1: hold() }, 's1', { status: 1, version: 1, hasDraft: true });
  // Short words still fit into one line
  expect((await page.locator('.wfe-top').boundingBox())?.height).toBe(56);
});

test('a branch with one action fits across a phone without reducing the text size', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await editor.openSteps({ s1: check('s2'), s2: hold() }, 's1');
  await expect.poll(() => page.locator('.react-flow__node').evaluateAll((nodes) =>
    nodes.length >= 4 && nodes.every((node) => {
      const box = node.getBoundingClientRect();
      return box.left >= 0 && box.right <= innerWidth;
    }),
  )).toBe(true);
  expect((await page.locator('.wfe-card').first().boundingBox())?.width).toBeGreaterThan(250);
});

test('the workflow state stays visible on a phone and hidden shortcuts move to More', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', { status: 1, version: 1, hasDraft: true });
  for (const width of [320, 390, 490, 540, 620, 920]) {
    await page.setViewportSize({ width, height: 800 });
    const header = page.locator('.wfe-top');
    await expect(header.locator('.wfe-state')).toBeInViewport({ ratio: 1 });
    await expect(header.locator('.wfe-saving')).toBeInViewport({ ratio: 1 });
    await expect(header.locator('.wfe-saving__short')).toBeVisible();
    await expect.poll(() => header.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
    await expect.poll(() => page.locator('.wfe-tools').evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
    const arrow = header.getByRole('button', { name: 'Undo', exact: true });
    const visible = await arrow.isVisible();
    await header.getByRole('button', { name: 'More', exact: true }).click();
    await expect(page.getByRole('menu')).toBeVisible();
    for (const name of ['Undo', 'Redo']) {
      await expect(page.getByRole('menuitem', { name, exact: true })).toHaveCount(visible ? 0 : 1);
    }
    await page.keyboard.press('Escape');
    await expect(page.getByRole('menu')).toHaveCount(0);
  }
});

test('changes that aren’t live can be discarded, and brought back', async ({ page }) => {
  await editor.openSteps({ s1: comment('Mine') }, 's1', { status: 1, version: 2, hasDraft: true });
  editor.versions[1] = 'Live';
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Discard changes' }).click();
  await expect(editor.card('Add Order Comment')).toContainText('Live');
  await expect(page.getByRole('button', { name: 'Apply changes' })).toHaveCount(0);
  await page.locator('.wfe-notice').getByRole('button', { name: 'Undo' }).click();
  await expect(editor.card('Add Order Comment')).toContainText('Mine');
  expect((await editor.saved()).steps.s1.config).toEqual({ comment: 'Mine' });
});

test('a deleted order uses the example ID and never asks for a real order or offers a live run', async ({ page }) => {
  editor.email = { subject: 'An order was removed', html: '<h1>Order ID 123</h1>' };
  const start = {
    event: 'sales.order.deleted', entity: 'deleted_order', label: 'Order Deleted', group: 'Sales',
    exampleOnly: 'This preview uses example order ID 123. No order is deleted.',
  };
  const mail = { code: 'notify.email', label: 'Send Email', group: 'Messages', applicableEntities: [], outputFields: {}, configForm: [
    { name: 'body', label: 'Message', type: 'textarea', content: 'message' },
  ] };
  await editor.openSteps({ s1: { type: 'action', action: 'notify.email', config: { body: 'Order deleted' }, next: null } }, 's1', {
    status: 1, version: 3, triggerRef: start.event, entityType: start.entity,
  }, {
    triggers: [...config.triggers, start], actionsMeta: [mail],
    actions: { 'notify.email': { label: 'Send Email', group: 'Messages' } }, emailActions: { 'notify.email': true },
    endpoints: { ...config.endpoints, emailPreview: '/__emailPreview', emailTest: '/__emailTest' },
  });
  await editor.card('Send Email').click();
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  const preview = page.getByRole('dialog', { name: 'Preview' });
  await expect(preview).toContainText(start.exampleOnly);
  await expect(preview.getByRole('group', { name: 'With the data of' })).toHaveCount(0);
  await expect(page.frameLocator('.wfe-email iframe').getByRole('heading')).toHaveText('Order ID 123');
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Add a step here', exact: true }).last().click();
  await page.getByRole('combobox', { name: 'Add a step' }).fill('Wait');
  await expect(page.getByRole('option', { name: 'Wait for some time' })).toBeVisible();
  await expect(page.getByRole('option', { name: 'Wait until something happens' })).toHaveCount(0);
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'More' }).click();
  await expect(page.getByRole('menuitem', { name: 'Run now' })).toHaveCount(0);
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  const panel = page.getByRole('complementary', { name: 'Test' });
  await expect(panel).toContainText(start.exampleOnly);
  await expect(panel.getByText('Test with')).toHaveCount(0);
  await panel.getByRole('button', { name: 'Run test' }).click();
  await expect(page.locator('.wfe-verdict')).toHaveText('It would run');
  expect(editor.posted.find((post) => post.kind === 'test')?.fields.get('entity_id')).toBe('0');
  expect(kinds()).not.toContain('runNow');
});

const withRecording = {
  grants: { ...config.grants, recordEvents: ['sales.order.created'] },
  endpoints: { ...config.endpoints, savedTests: '/__savedTests', recordEvent: '/__recordEvent' },
};

test('a recorded event is reviewed and edited before the dry run', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await editor.openSteps({ s1: hold() }, 's1', { conditionsSerialized: status('processing') }, withRecording);
  const calls: string[] = [];
  await page.route('**/__recordEvent', async (route) => {
    const fields = new URLSearchParams(route.request().postData()!);
    const op = fields.get('operation')!;
    calls.push(op);
    expect(fields.get('workflow_id')).toBe('7');
    expect(fields.get('trigger_ref')).toBe('sales.order.created');
    expect(fields.has('payload')).toBe(false);
    if (op === 'start') return route.fulfill({ json: { state: 'waiting', id: 'one', seconds: 300 } });
    expect(fields.get('recording_id')).toBe('one');
    return route.fulfill({ json: { state: 'ready', record: { id: 21, label: 'Order 21' }, values: { status: 'pending', grand_total: '502.00', order_currency_code: 'USD' } } });
  });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  const panel = page.getByRole('complementary', { name: 'Test' });
  const button = panel.getByRole('button', { name: 'Record next event' });
  await expect(button).toBeVisible();
  expect(calls).toEqual([]);
  await button.click();
  await expect(panel.getByText('Waiting for an event…')).toBeVisible();
  await expect(panel.getByText('$502.00')).toBeVisible({ timeout: 9000 });
  await expect(panel.getByRole('button', { name: 'Run test', exact: true })).toBeDisabled();
  await panel.getByRole('button', { name: 'Use event' }).click();
  expect(calls).toEqual(['start', 'check']);
  expect(kinds()).not.toContain('test');
  const input = panel.getByRole('textbox', { name: /status/i });
  await expect(input).toHaveValue('pending');
  await input.fill('processing');
  await panel.getByRole('button', { name: 'Run test', exact: true }).click();
  await expect(panel.locator('.wfe-verdict')).toHaveText('It would run');
  const post = editor.posted.find((p) => p.kind === 'test')!;
  expect(post.fields.get('entity_id')).toBe('21');
  expect(JSON.parse(post.fields.get('payload')!)).toEqual({ status: 'processing', grand_total: '502.00', order_currency_code: 'USD' });
  expect(kinds()).not.toContain('toggle');
});

test('closing a recording while it starts still releases its subscription', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', {}, withRecording);
  let release!: () => void;
  const wait = new Promise<void>((resolve) => { release = resolve; });
  const calls: string[] = [];
  await page.route('**/__recordEvent', async (route) => {
    const fields = new URLSearchParams(route.request().postData()!);
    calls.push(fields.get('operation')! + fields.get('recording_id'));
    if (fields.get('operation') === 'start') {
      await wait;
      return route.fulfill({ json: { state: 'waiting', id: 'window', seconds: 300 } });
    }
    return route.fulfill({ json: { state: 'stopped' } });
  });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Record next event' }).click();
  await expect.poll(() => calls).toEqual(['start']);
  await page.getByRole('complementary', { name: 'Test' }).getByRole('button', { name: 'Close' }).click();
  release();
  await expect.poll(() => calls).toEqual(['start', 'cancelwindow']);
  expect(kinds()).not.toContain('test');
});

test('a start outside the allowed events has no recording button', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', {}, {
    ...withRecording, grants: { ...config.grants, recordEvents: ['sales.invoice.created'] },
  });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await expect(page.getByRole('button', { name: 'My tests' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Record next event' })).toHaveCount(0);
});

test('a refused recording keeps the existing test usable', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', {}, withRecording);
  await page.route('**/__recordEvent', (route) => route.fulfill({ status: 403, json: { error: 'Recording isn’t available for this event.' } }));
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Record next event' }).click();
  await expect(page.getByText('Recording isn’t available for this event.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Run test', exact: true })).toBeEnabled();
});

test('reopen and update a saved pair without the assistant, then cancel and confirm deletion', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await editor.openSteps({ s1: hold() }, 's1', { conditionsSerialized: status('processing') }, {
    endpoints: { ...config.endpoints, savedTests: '/__savedTests' },
  });
  const calls: string[] = [];
  const item = { id: 35, name: 'Pending orders', record: { id: 13, label: '#000000013' }, values: {},
    cases: { labels: { status: 'Order Status' }, match: { status: 'processing' }, miss: { status: 'pending' } } };
  let saved: object | undefined;
  await page.route('**/__savedTests', async (route) => {
    const fields = new URLSearchParams(route.request().postData() ?? '');
    const op = fields.get('operation')!;
    calls.push(op);
    if (op === 'save') saved = JSON.parse(fields.get('input')!);
    return route.fulfill({ json: { id: op === 'save' ? 35 : 0, items: op === 'delete' ? [] : [item, { id: 36 }] } });
  });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  const panel = page.getByRole('complementary', { name: 'Test' });
  const list = panel.getByRole('button', { name: 'My tests' });
  await expect(list).toBeVisible();
  expect(calls).toEqual([]);
  await list.click();
  await expect(panel.getByText('Record or event unavailable')).toBeVisible();
  await panel.getByRole('button', { name: /Pending orders.*000000013/ }).click();
  const input = panel.getByRole('textbox', { name: 'Order Status', exact: true });
  await expect(input).toHaveValue('processing');
  expect(kinds()).not.toContain('test');
  await input.fill('complete');
  await panel.getByRole('button', { name: 'Save test', exact: true }).click();
  await panel.getByRole('button', { name: 'Update test' }).click();
  await expect(panel.getByText('Test saved.')).toBeVisible();
  expect(saved).toEqual({ name: item.name, record: 13, values: {}, cases: { ...item.cases, match: { status: 'complete' } } });
  await list.click();
  const remove = panel.getByRole('button', { name: /Delete test.*Pending/ });
  await remove.click();
  await panel.getByRole('button', { name: 'Cancel' }).click();
  await remove.click();
  await panel.getByRole('button', { name: 'Delete', exact: true }).click();
  await expect(panel.getByText('Test deleted.')).toBeVisible();
  expect(calls).toEqual(['list', 'save', 'list', 'delete']);
  expect(kinds()).not.toContain('saveJson');
});

test('save only the reference to a real record and keep the form open after a refusal', async ({ page }) => {
  editor.records[0].payload = { customer_email: 'private@example.test' };
  await editor.openSteps({ s1: hold() }, 's1', {}, { endpoints: { ...config.endpoints, savedTests: '/__savedTests' } });
  let input;
  await page.route('**/__savedTests', async (route) => {
    input = JSON.parse(new URLSearchParams(route.request().postData()!).get('input')!);
    return route.fulfill({ status: 400, json: { error: 'Delete an older test.' } });
  });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Save test', exact: true }).click();
  const save = page.getByRole('button', { name: 'Save for later' });
  await expect(save).toBeDisabled();
  const name = page.getByRole('textbox', { name: 'Test name' });
  await name.fill('Manual check');
  await save.click();
  await expect(page.getByText('Delete an older test.')).toBeVisible();
  await expect(name).toHaveValue('Manual check');
  expect(input).toEqual({ name: 'Manual check', record: 12, values: {}, cases: null });
});

test('the assistant opens Test without starting a test or asking for suggestions', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', { id: 8, conditionsSerialized: status('processing') }, {
    endpoints: { ...config.endpoints, testCases: '/__testCases' }, notices: { testAssistant: 'MAGO' },
  });
  const panel = page.getByRole('complementary', { name: 'Test' });
  await page.evaluate(() => { location.hash = 'test'; });
  await expect(panel.getByRole('button', { name: /Generate test cases/ })).toBeVisible();
  expect(await page.evaluate(() => location.hash)).toBe('');
  await expect(panel.getByRole('button', { name: 'Run test' })).toBeEnabled();
  expect(kinds()).not.toContain('testCases');
  expect(kinds()).not.toContain('test');
  expect(kinds()).not.toContain('runNow');
  await panel.getByRole('button', { name: 'Close' }).click();
  await page.evaluate(() => { location.hash = 'test'; });
  await expect(panel).toBeVisible();
});

test('a test link cannot open the panel without test permission', async ({ page }) => {
  await page.addInitScript(() => { location.hash = 'test'; });
  await editor.openSteps({ s1: hold() }, 's1', { id: 8 }, { grants: { ...config.grants, dryRun: false } });
  await expect(editor.card('Hold Order')).toBeVisible();
  await expect(page.getByRole('complementary', { name: 'Test' })).toHaveCount(0);
  expect(kinds()).not.toContain('entitySearch');
});

test('test both outcomes with the assistant, edit a value and go back to the real order', async ({ page }) => {
  const conditions = status('processing');
  await editor.openSteps({ s1: comment('For processing') }, 's1', { conditionsSerialized: conditions }, {
    endpoints: { ...config.endpoints, testCases: '/__testCases' }, notices: { testAssistant: 'Shop helper' },
  });
  const requests: string[][] = [];
  await page.route('**/__testCases', (route) => {
    const fields = new URLSearchParams(route.request().postData() ?? '');
    requests.push([...fields.keys()].filter((name) => name !== 'form_key'));
    return route.fulfill({ json: { labels: { status: 'Order Status' }, match: { status: 'processing' }, miss: { status: 'pending' } } });
  });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  const panel = page.getByRole('complementary', { name: 'Test' });
  await panel.getByRole('button', { name: 'Generate test cases with Shop helper' }).click();
  const input = panel.getByRole('textbox', { name: 'Order Status', exact: true });
  await expect(input).toHaveValue('processing');
  expect(requests).toEqual([['entity_type', 'conditions_serialized']]);
  expect(kinds()).not.toContain('test');
  const sent = (): string[] => editor.posted.filter((p) => p.kind === 'test').map((p) => p.fields.get('payload') ?? '');
  await panel.getByRole('button', { name: 'Run both tests' }).click();
  await expect.poll(sent).toEqual(['{"status":"processing"}', '{"status":"pending"}']);
  await expect(panel.getByRole('button', { name: /Should match.*As expected/ })).toBeVisible();
  // This fixture always matches. A wrong expectation must stand out.
  await panel.getByRole('button', { name: /Shouldn’t match.*Unexpected/ }).click();
  await expect(input).toHaveValue('pending');
  await input.fill('complete');
  await expect(panel.getByText('Unexpected')).toHaveCount(0);
  await panel.getByRole('button', { name: 'Run test', exact: true }).click();
  await expect.poll(() => sent()[2]).toBe('{"status":"complete"}');
  await panel.getByRole('button', { name: 'Use original values' }).click();
  await expect(input).toHaveCount(0);
  await panel.getByRole('button', { name: 'Run test', exact: true }).click();
  await expect.poll(() => sent()[3]).toBe('');
  expect(kinds()).not.toContain('runNow');
  expect(kinds()).not.toContain('saveJson');
});

test('a refused suggestion for the first branch leaves a manual test available on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 740 });
  await editor.openSteps({ s1: { type: 'branch', conditions_serialized: status('pending'), on_true: 's2', on_false: null }, s2: hold() }, 's1', {}, {
    endpoints: { ...config.endpoints, testCases: '/__testCases' }, notices: { testAssistant: 'MAGO' },
  });
  await page.route('**/__testCases', (route) => route.fulfill({ status: 400, json: { error: 'Check the conditions or test manually.' } }));
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Generate test cases with MAGO' }).click();
  await expect(page.getByText('Check the conditions or test manually.')).toBeVisible();
  await page.getByRole('button', { name: 'Run test', exact: true }).click();
  await expect(page.locator('.wfe-verdict')).toHaveText('It would run');
});

test('a test shows the paths that exclude each other, and its result is gone with another record', async ({ page }) => {
  editor.records.push({ id: 13, label: '#000000013 · John' });
  editor.testResult = {
    messages: [], matched: true, entity: { id: 12, label: '#000000012 · Jane Doe' }, truncated: false,
    conditions: [{ path: '0', label: 'Grand Total', operator: 'is more than', expected: '$500.00', actual: '$708.00', matched: true }],
    steps: [
      { step_key: 's1', type: 'approval', status: 'would_run', would: 'Asks for a decision', notes: ['One path runs after an approval.'], edge_taken: null },
      { step_key: 's2', type: 'action', status: 'would_run', would: 'Puts it on hold', edge_taken: 'next' },
      { step_key: 's3', type: 'action', status: 'skipped', would: 'Would do nothing', edge_taken: 'next' },
    ],
  };
  await editor.openSteps({ s1: { type: 'approval', config: { title: 'Hold?' }, on_approved: 's2', on_rejected: 's3', on_timeout: null }, s2: hold(), s3: comment('No') });
  await page.setViewportSize({ width: 1000, height: 460 });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(page.locator('.wfe-verdict')).toHaveText('It would run');
  const panel = page.locator('.wfe-panel');
  await expect(panel.getByRole('heading', { name: /^Result/ })).toBeInViewport();
  await expect(panel).toContainText('Result#000000012 · Jane DoeIt would run.It fits your conditions:Grand Total is more than $500.00Found: $708.00');
  await expect(panel.locator('.wfe-run__path')).toHaveText([/^If approved.*Hold Order/, /^If rejected.*Add Order Comment/, /^If nobody decides in time.*the workflow ends/]);
  await expect(panel).not.toContainText('One path runs');
  // Every path is possible, also the one to a step that has nothing to do
  await expect(page.locator('.wfe-line.is-taken')).toHaveCount(6);
  await expect(editor.card('Order Created')).toHaveClass(/is-done/);

  await panel.getByRole('button', { name: /000000012/ }).click();
  await expect(panel.getByRole('heading', { name: /^Result/ })).toHaveCount(0);
  await expect(editor.card('Hold Order')).not.toHaveClass(/is-done/);
  await page.getByRole('option', { name: /000000013/ }).click();
  await expect(page.locator('.wfe-verdict')).toHaveText('');
});

test('a test says why nothing would happen', async ({ page }) => {
  editor.testResult = {
    messages: [], matched: false, entity: { id: 12, label: '#000000012 · Jane Doe' }, truncated: false, steps: [],
    conditions: [
      { path: '0', label: 'Grand Total', operator: 'is more than', expected: '$500.00', actual: '$39.00', matched: false },
      { path: '1', label: 'Country', operator: 'is', expected: 'Germany', actual: null, matched: false, checked: false },
    ],
  };
  await editor.openSteps({ s1: hold() });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(page.locator('.wfe-verdict')).toHaveText('Nothing would happen');
  await expect(page.locator('.wfe-checks')).toContainText('Found: $39.00');
  await expect(page.locator('.wfe-checks')).toContainText('Not checked, because another condition had decided already.');
  await expect(editor.card('Order Created')).toHaveClass(/is-skipped/);
});

test('a test has one of three results, and says when a check ends on an empty path', async ({ page }) => {
  const check = { step_key: 's1', type: 'branch', status: 'would_run', would: 'No, it doesn’t fit.', edge_taken: 'on_false' };
  const result = { messages: [], matched: true, entity: { id: 12, label: '#000000012 · Jane Doe' }, truncated: false };
  editor.testResult = { ...result, steps: [check] };
  await editor.openSteps({ s1: { ...check, type: 'branch', conditions_serialized: status('pending'), on_true: 's2', on_false: null }, s2: hold() }, 's1', { status: 0 });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  const run = page.getByRole('button', { name: 'Run test' });
  await run.click();
  // Without the new answer of the server, too
  await expect(page.locator('.wfe-verdict')).toHaveText('Nothing would happen');
  await expect(page.locator('.wfe-panel .wfe-outcome')).toHaveText('Nothing would happen: it ends on a path without steps.');
  await expect(editor.card('Check a condition')).toHaveClass(/is-skipped/);

  editor.testResult = { ...result, result: 'nothing', headline: 'Nothing would happen for this order: Order Total is $39.00.', steps: [check] };
  await run.click();
  await expect(page.locator('.wfe-panel .wfe-outcome')).toHaveText('Nothing would happen for this order: Order Total is $39.00.');

  // A test that failed is mentioned before the workflow is turned on
  editor.testResult = { ...result, result: 'problem', headline: 'It would stop at Hold Order: it was shipped.', steps: [{ ...check, edge_taken: 'on_true' }, { step_key: 's2', type: 'action', status: 'would_fail', would: 'It was shipped.', edge_taken: null, stale: true }] };
  await run.click();
  await expect(page.locator('.wfe-verdict')).toHaveText('It wouldn’t work');
  await expect(page.locator('.wfe-panel')).toContainText('Checked with the data from before the steps above.');
  await page.getByRole('button', { name: 'Turn on' }).click();
  const question = page.getByRole('dialog', { name: 'The last test found a problem' });
  await expect(question).toContainText('It would stop at Hold Order: it was shipped.');
  await question.getByRole('button', { name: 'Turn it on anyway' }).click();
  await expect.poll(() => editor.posted.some((p) => p.kind === 'toggle')).toBe(true);
});

test('there is no test with a condition nobody can check', async ({ page }) => {
  await editor.openSteps({ s1: hold() }, 's1', { conditionsSerialized: status('') });
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('There was no test. A condition has no value yet.');
  await expect(page.getByRole('combobox', { name: 'Value for Order Status' })).toBeFocused();
  expect(editor.posted.filter((p) => p.kind === 'test')).toEqual([]);
});

test('a run shows the path it took, also where nothing follows', async ({ page }) => {
  const checks = [{ title: '', checks: [{ path: '0', label: 'Order Total', operator: 'is more than', expected: '$300.00', actual: '$287.00', matched: false }] }];
  const result = { level: 'nothing', text: 'Didn’t match: Order Total is more than $300.00 (it was $287.00)' };
  editor.runs.push({ status: 'complete', waiting_for: null, result, conditions: [], steps: [{ step_key: 's1', status: 'complete', started_at: null, finished_at: null, edge_taken: 'on_false', error_summary: null, note: 'The conditions are not met.', checks }] });
  const steps = { s1: { type: 'branch', conditions_serialized: status('pending'), on_true: 's2', on_false: null }, s2: hold() };
  await editor.open({ executionId: 53, run: { id: 53, status: 'Done', startedAt: '', record: { label: '', url: '' } }, workflow: { ...config.workflow, id: 7, name: 'Orders', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps } } });
  await expect(page.locator('.wfe-banner')).toContainText(`Run #53 · ${result.text}`);
  await expect(page.getByText('Ends here')).toBeVisible();
  await expect(page.locator('.wfe-label')).toHaveText(['Yes', 'No']);
  await expect(page.locator('.wfe-line.is-taken')).toHaveCount(2);
  await editor.card('Check a condition').click();
  await expect(page.locator('.wfe-panel .wfe-outcome')).toHaveText('No, it doesn’t fit.');
  await expect(page.locator('.wfe-panel')).not.toContainText('The conditions are not met.');
  await expect(page.locator('.wfe-panel')).toContainText('Found: $287.00');
});

test('a test starts with the values of what happened, and they can be changed', async ({ page }) => {
  editor.records.splice(0, 1, { id: 5, label: 'Socks', hint: '2 stars, by Ben', payload: { rating: 2, nickname: 'Ben', review_id: 9 } });
  editor.eventValues.push(
    { path: 'trigger.rating', label: 'Stars', group: 'Order Created', common: true, type: 'text', sample: '4' },
    { path: 'trigger.nickname', label: 'Reviewer', group: 'Order Created', common: true, type: 'text', sample: 'Jane' },
    { path: 'trigger.email', label: 'Email', group: 'Order Created', common: true, type: 'text', sample: 'jane@example.com' },
  );
  await editor.openSteps({ s1: comment('{{ trigger.rating }} stars') });
  // The values of the event come first in the list
  await page.route('**/__variables*', (route) => route.fulfill({ json: { variables: [...editor.eventValues, { path: 'trigger.sku', label: 'SKU', group: 'Product', common: true, type: 'text', sample: 'X' }], recent: [] } }));
  await page.reload();
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  const panel = page.locator('.wfe-panel');
  await expect(panel.getByRole('button', { name: /Socks\s*2 stars, by Ben/ })).toBeVisible();
  await expect(panel.getByRole('textbox', { name: 'Stars' })).toHaveValue('2');
  await expect(panel.getByRole('textbox', { name: 'Reviewer' })).toBeHidden();
  await expect(panel.getByRole('textbox', { name: 'Email' })).toHaveCount(0);
  await panel.getByRole('textbox', { name: 'Stars' }).fill('5');
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(page.locator('.wfe-verdict')).toHaveText('It would run');
  expect(JSON.parse(editor.posted.find((p) => p.kind === 'test')?.fields.get('payload') ?? '')).toEqual({ rating: '5', nickname: 'Ben', review_id: 9 });
});

test('“Run now” takes nobody by surprise, and shows the way of the run', async ({ page }) => {
  const row = { started_at: null, finished_at: null, edge_taken: 'next', error_summary: null };
  const path = { waiting_for: null, conditions: [], steps: [] };
  editor.records.push({ id: 13, label: '#000000013 · John', hint: '2 stars', payload: { rating: 2 } });
  editor.runs.push({ ...path, status: 'pending' }, { ...path, status: 'waiting', waiting_for: 'approval', steps: [{ ...row, step_key: 's1', status: 'complete' }, { ...row, step_key: 's2', status: 'waiting', edge_taken: null }] });
  await editor.openSteps({ s1: comment('Hello', 's2'), s2: hold() }, 's1', { status: 1, version: 3 });
  const runNow = async (): Promise<void> => {
    await page.getByRole('button', { name: 'More' }).click();
    await page.getByRole('menuitem', { name: 'Run now' }).click();
  };
  await runNow();
  const start = page.locator('.wfe-panel').getByRole('button', { name: 'Run now' });
  await expect(page.locator('.wfe-panel')).toContainText('This is for real: emails are sent and changes are made.');
  await expect(page.getByRole('option')).toHaveCount(2);
  await expect(start).toBeDisabled();

  // What was tested is taken over
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: /000000012/ }).click();
  await page.keyboard.type('john');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Run test' })).toBeEnabled();
  await runNow();
  await expect(page.getByRole('button', { name: /000000013/ })).toBeVisible();
  await start.click();
  await expect.poll(() => editor.posted.find((p) => p.kind === 'runNow')?.fields.get('entity_id')).toBe('13');
  // The shop looks up which of the records it is
  const { fields } = editor.posted.find((p) => p.kind === 'runNow') as Posted;
  expect([fields.get('payload'), fields.get('q')]).toEqual(['{"rating":2}', 'john']);
  await expect(page.locator('.wfe-panel')).toContainText('It starts in a moment.');
  await expect(page.locator('.wfe-panel')).toContainText('Waits for a decision.');
  await expect(page.getByRole('link', { name: 'Show what to decide' })).toHaveAttribute('href', /./);
  await expect(editor.card('Add Order Comment')).toHaveClass(/is-done/);
  await expect(editor.card('Hold Order')).toHaveClass(/is-waiting/);

  // The picture stays while somebody looks at a step
  await editor.card('Hold Order').click();
  await expect(page.locator('.wfe-panel')).toContainText('Needs a decision');
  await page.getByRole('button', { name: 'Show the run' }).click();
  await expect(page.locator('.wfe-panel')).toContainText('Run #53');
  await page.getByRole('button', { name: 'Back to editing' }).click();
  await expect(editor.card('Hold Order')).not.toHaveClass(/is-waiting/);
  await expect(page.locator('.wfe-banner')).toHaveCount(0);
});

test('a run that was started by mistake can be canceled right there', async ({ page }) => {
  const row = { step_key: 's1', started_at: null, finished_at: null, edge_taken: null, error_summary: null };
  editor.runs.push({ status: 'waiting', waiting_for: 'time', conditions: [], steps: [{ ...row, status: 'waiting' }] });
  await editor.openSteps({ s1: hold() }, 's1', { status: 1, version: 3 });
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Run now' }).click();
  await page.getByRole('option', { name: /000000012/ }).click();
  await page.locator('.wfe-panel').getByRole('button', { name: 'Run now' }).click();
  await expect(page.locator('.wfe-panel')).toContainText('Waiting.');
  await expect(page.getByRole('button', { name: 'Run it for another one' })).toHaveCount(0);
  editor.runs.splice(0, 1, { status: 'cancelled', waiting_for: null, result: { level: 'canceled', text: 'Canceled by Jane Doe' }, conditions: [], steps: [{ ...row, status: 'skipped' }] });
  await page.getByRole('button', { name: 'Cancel the run' }).click();
  await expect(page.locator('.wfe-panel .wfe-outcome')).toHaveText('Canceled by Jane Doe');
  await expect(page.getByRole('button', { name: 'Run it for another one' })).toBeVisible();
  expect(editor.posted.find((p) => p.kind === 'cancelRun')?.fields.get('execution_id')).toBe('53');
});

test('who may only look is told what keeps the workflow off, and what isn’t live', async ({ page }) => {
  const rest = { grants: { ...config.grants, manage: false } };
  await editor.openSteps({ s1: comment('Mine') }, 's1', { status: 1, version: 2, hasDraft: true }, rest);
  await expect(page.locator('.wfe-top')).toContainText('With changes that aren’t live yet');

  await editor.openSteps({ s1: comment('Mine') }, 's1', { version: 2 }, rest);
  await page.route('**/__toggle', (route) => route.fulfill({ status: 422, json: { ok: false, messages: [{ severity: 'error', code: 'X', message: 'You don’t have the permission for this step.', step_key: 's1', edge: null }] } }));
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('Add Order Comment: You don’t have the permission for this step.');

  await page.route('**/__entitySearch*', (route) => route.fulfill({ status: 403, json: { error: 'You don’t have permission to see these records.' } }));
  await page.route('**/__variables*', (route) => route.fulfill({ json: { variables: [], recent: [] } }));
  await page.reload();
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await expect(page.getByRole('status').filter({ hasText: 'You don’t have permission to see these records.' })).toBeVisible();
  await expect(page.getByRole('listbox')).toHaveCount(0); // a list without entries is none
});

test('the path of a run that did nothing says why', async ({ page }) => {
  editor.runs.push({ status: 'skipped', waiting_for: null, steps: [], conditions: [{ path: '0', label: 'Grand Total', operator: 'is more than', expected: '$500.00', actual: '$492.00', matched: false }] });
  await editor.openSteps({ s1: hold() }, 's1', {}, { executionId: 53, run: { id: 53, status: 'Skipped', startedAt: 'today', record: { label: 'Order', url: '' } } });
  await expect(editor.card('Order Created')).toHaveClass(/is-skipped/);
  await expect(page.locator('.wfe-panel')).toContainText('It didn’t fit your conditions.Grand Total is more than $500.00Found: $492.00');
});

test('the history says who did what, and shows old and new values side by side', async ({ page }) => {
  Object.assign(editor.versions, { 1: 'Hello', 2: 'Good morning' });
  editor.events.push({ type: 'disabled', at: '2026-12-24T13:30:00Z', author: 'jane' }, { type: 'enabled', at: '2026-12-24T11:00:00Z', author: 'joe' });
  await editor.openSteps({ s1: comment('Good morning') }, 's1', { status: 0, version: 2 }, { shop: { locale: 'en_US', timezone: 'America/Los_Angeles', currency: 'USD' } });
  const open = async (): Promise<void> => {
    await page.getByRole('button', { name: 'More' }).click();
    await page.getByRole('menuitem', { name: 'Version history' }).click();
  };
  await open();
  const entries = page.locator('.wfe-versions > li');
  // It's off, so nothing is live
  await expect(entries).toHaveText([/^Turned off 5:30.AM · jane/, /^Version 2 current4:00.AM · joeSummary 2/, /^Turned on 3:00.AM · joe/, /^Version 1 *3:00.AM/]);
  await entries.nth(1).getByRole('button').click();
  await expect(entries.nth(1)).toContainText('What it changed:ChangedAdd Order CommentComment: Hello Good morning');
  await expect(editor.card('Add Order Comment')).toHaveClass(/is-changed/);
  await editor.card('Add Order Comment').click();
  await expect(page.locator('.wfe-panel .wfe-changes')).toContainText('Comment: Hello Good morning');
  await page.getByRole('button', { name: 'Close' }).click();
  await expect(entries).toHaveCount(4);

  // Off: there is only one way to use it
  await entries.nth(3).getByRole('button').click();
  await page.getByRole('button', { name: 'Use this version again' }).click();
  const question = page.getByRole('dialog', { name: 'Use version 1 again?' });
  await expect(question).toContainText('Comment: Good morning Hello');
  await question.getByRole('button', { name: 'Use it' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('You’re editing version 1.');
  expect((await editor.saved()).steps.s1.config).toEqual({ comment: 'Hello' });
});

test('the open history follows what goes live, and says what isn’t live yet', async ({ page }) => {
  editor.versions[1] = 'Order Total is $1,000.00 today';
  await editor.openSteps({ s1: comment('Order Total is $1,500.00 today') }, 's1', { status: 1, version: 1, hasDraft: true });
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Version history' }).click();
  const news = page.locator('.wfe-panel__section').filter({ hasText: 'Not live yet' });
  // Only the words that changed are marked
  await expect(news.locator('del')).toHaveText('$1,000.00');
  await expect(news.locator('ins')).toHaveText('$1,500.00');
  await expect(page.locator('.wfe-versions > li').first()).toContainText('Version 1 live');
  editor.versions[2] = 'Order Total is $1,500.00 today';
  await page.getByRole('button', { name: 'Apply changes' }).click();
  await expect(page.locator('.wfe-versions > li').first()).toContainText('Version 2 live');
  await expect(news).toHaveCount(0);
});

test('drafts of before come back, and versions say which values changed', async ({ page }) => {
  editor.versions[1] = 'One';
  editor.formerDrafts.push({ id: 5, createdAt: '2026-12-24T12:00:00Z', author: 'jane', summary: 'Hold Order added' });
  await editor.openSteps({ s1: comment('Mine') }, 's1', { version: 3 });
  await page.route('**/__versions*', async (route) => {
    const row = { createdAt: '2026-12-24T10:00:00Z', author: 'joe', summary: 'Start: Conditions' };
    await route.fulfill({ json: { drafts: editor.formerDrafts, versions: [
      { ...row, version: 3, current: true, sameAs: 1 },
      { ...row, version: 2, changes: [{ step: 'Low stock', values: [{ field: 'Quantity', from: '-5', to: '9' }] }] },
      { ...row, version: 1, summary: 'First version' },
    ] } });
  });
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Version history' }).click();
  const entries = page.locator('.wfe-versions > li');
  await expect(entries).toContainText(['Hold Order added', 'Version 1 used again', 'Low stock: Quantity -5 9', 'First version']);
  editor.theirs = { s1: comment('From the draft', 's2'), s2: hold() };
  await entries.first().getByRole('button', { name: 'Use this draft again' }).click();
  await page.getByRole('dialog', { name: 'Use this draft again?' }).getByRole('button', { name: 'Use it' }).click();
  await expect(editor.card('Hold Order')).toBeVisible();
  await expect(page.locator('.wfe-notice')).toContainText('The draft is back.');
  expect(editor.posted.find((p) => p.kind === 'restore')?.fields.get('draft_id')).toBe('5');
  // Undo has what was there before
  await page.locator('.wfe-notice').getByRole('button', { name: 'Undo' }).click();
  await expect.poll(async () => (await editor.saved()).steps.s1.config).toEqual({ comment: 'Mine' });
  // All drafts of one open editor belong together
  expect(new Set(editor.posted.filter((p) => p.kind === 'saveJson').map((p) => p.fields.get('session'))).size).toBe(1);
});

test('a version is shown where it changed something', async ({ page }) => {
  await page.setViewportSize({ width: 1100, height: 560 });
  const steps = (last: string): Record<string, object> => ({ s1: comment('1', 's2'), s2: comment('2', 's3'), s3: comment('3', 's4'), s4: comment('4', 's5'), s5: comment(last) });
  Object.assign(editor.versions, { 1: 'old', 2: 'new' });
  await editor.openSteps(steps('new'), 's1', { status: 1, version: 2 });
  await page.route(/__version\?/, (route) => {
    const number = new URL(route.request().url()).searchParams.get('version');
    return route.fulfill({ json: { name: 'Saved', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', conditions_serialized: null, website_ids: [], definition: JSON.stringify({ schema: 5, entry: 's1', steps: steps(number === '1' ? 'old' : 'new') }) } });
  });
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Version history' }).click();
  await page.locator('.wfe-versions > li').first().getByRole('button').click();
  await expect(page.locator('[data-wf-card="s5"]')).toHaveClass(/is-changed/);
  await expect(page.locator('[data-wf-card="s5"]')).toBeInViewport({ ratio: 1 });
});

test('an older version can go live at once', async ({ page }) => {
  Object.assign(editor.versions, { 1: 'Hello', 2: 'Good morning' });
  await editor.openSteps({ s1: comment('Good morning') }, 's1', { status: 1, version: 2 });
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Version history' }).click();
  await expect(page.locator('.wfe-versions > li').first()).toContainText('live');
  await page.locator('.wfe-versions > li').nth(1).getByRole('button').click();
  await page.getByRole('button', { name: 'Use this version again' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Make it live' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('Your changes are live.');
  expect(kinds()).toEqual(['saveJson', 'apply']);
  await expect(editor.card('Add Order Comment')).toContainText('Hello');
});

test('a file is made here and opened by the shop', async ({ page }) => {
  await editor.openSteps({ s1: { type: 'action', action: 'notify.webhook', config: { url: 'https://erp.example.com/in' }, next: null } });
  await page.getByRole('button', { name: 'More' }).click();
  const saved = page.waitForEvent('download');
  await page.getByRole('menuitem', { name: 'Save as file' }).click();
  const file = await saved;
  expect(file.suggestedFilename()).toBe('saved.json');
  await expect(page.locator('.wfe-notice')).toContainText('Whoever gets it can read these addresses: https://erp.example.com/in');
  const path = await file.path();

  await editor.open();
  editor.fileError = 'This file is not a workflow.';
  await page.locator('input[type=file]').setInputFiles(path);
  await expect(page.getByRole('alert')).toHaveText('This file is not a workflow.');
  editor.fileError = '';
  await page.locator('input[type=file]').setInputFiles(path);
  await expect(page).toHaveTitle('Workflows');
  const text = editor.posted[editor.posted.length - 1].fields.get('workflow') ?? '';
  expect(JSON.parse(text)).toMatchObject({ format: 'mageos-workflow-export/1', name: 'Saved', definition: { entry: 's1' } });
});

test('what comes from another shop is checked before it goes live', async ({ page }) => {
  const steps = { s1: { type: 'action', action: 'notify.webhook', config: { url: 'https://erp.example.com/in' }, next: 's2' }, s2: comment('') };
  const points = ['Step "Send HTTP Request": is https://erp.example.com/in right for this shop?', 'Ask Tom why.'];
  await editor.openSteps(steps, 's1', {}, { todo: points });
  const panel = page.locator('.wfe-panel');
  await expect(panel).toContainText('Check these for your shop');
  await expect(panel).toContainText('Add Order CommentFill in: Comment');
  await expect(panel).toContainText('Send HTTP RequestIs https://erp.example.com/in right for this shop?Done');
  await panel.getByRole('button', { name: /Fill in: Comment/ }).click();
  await page.keyboard.type('Hello');

  // It's still there after a break
  await editor.saved();
  await editor.openSteps({ ...steps, s2: comment('Hello') });
  await page.getByRole('button', { name: '2 things to check' }).click();
  await panel.getByRole('button', { name: /^Done: Ask Tom/ }).click();
  await page.getByRole('button', { name: 'Turn on' }).click();
  const question = page.getByRole('dialog', { name: 'Did you check these?' });
  await expect(question).toContainText('Send HTTP Request: Is https://erp.example.com/in right for this shop?');
  await question.getByRole('button', { name: 'Yes, turn it on' }).click();
  await expect(page.locator('.wfe-state')).toHaveText('On');
  await expect(page.getByText('to check')).toHaveCount(0);
});

const conflict = { status: 409, json: { conflict: { updatedAt: new Date().toISOString(), updatedBy: 'joe' } } };
const lastSaved = (): Record<string, { config: { comment: string } }> => JSON.parse(editor.posted.filter((p) => p.kind === 'saveJson').pop()?.fields.get('definition') ?? '{}').steps;

test('two people: shows what each of them changed and keeps both', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello', 's2'), s2: comment('Bye') });
  editor.theirs = { s1: comment('Good morning', 's2'), s2: comment('Bye') };
  editor.answers.push(conflict);
  await editor.card('Add Order Comment').nth(1).click();
  await rewrite(page, 'See you');
  const panel = page.locator('.wfe-panel');
  await expect(panel).toContainText('joe changed this workflow in the meantime');
  await expect(page.locator('.wfe-changes').first()).toContainText('Hello Good morning');
  await expect(page.locator('.wfe-changes').nth(1)).toContainText('Bye See you');

  await page.getByRole('button', { name: 'Show the other version' }).click();
  await expect(editor.card('Add Order Comment').first()).toContainText('Good morning');
  await expect(editor.card('Add Order Comment').nth(1)).toContainText('Bye');
  await page.getByRole('button', { name: 'Close' }).click();
  await expect(editor.card('Add Order Comment').nth(1)).toContainText('See you');
  expect(editor.posted.filter((p) => p.kind === 'saveJson')).toHaveLength(1);

  await expect(page.getByRole('alert')).toContainText('Until you decide, nothing of yours is saved.');
  await page.getByRole('button', { name: 'Compare and decide' }).click();
  await page.getByRole('button', { name: 'Keep both' }).click();
  await editor.saved();
  expect([lastSaved().s1.config.comment, lastSaved().s2.config.comment]).toEqual(['Good morning', 'See you']);
  expect(editor.posted[editor.posted.length - 1].fields.get('expected_updated_at')).toBe('theirs');
  await expect(page.locator('.wfe-banner')).toHaveCount(0);
});

test('two people, one step: only one version stays, and Undo has the other one', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello') });
  editor.theirs = { s1: comment('Good morning') };
  editor.answers.push(conflict);
  await editor.card('Add Order Comment').click();
  await rewrite(page, 'Hi');
  await expect(page.getByRole('button', { name: 'Keep mine' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Keep both' })).toHaveCount(0);
  await page.getByRole('button', { name: 'Use the other one' }).click();
  await editor.saved();
  await expect(editor.card('Add Order Comment')).toContainText('Good morning');
  expect(editor.posted.filter((p) => p.kind === 'saveJson')).toHaveLength(1);
  await page.locator('.wfe-notice').getByRole('button', { name: 'Undo' }).click();
  await expect(editor.card('Add Order Comment')).toContainText('Hi');
  await expect.poll(() => lastSaved().s1.config.comment).toBe('Hi');
});

test('a refused change names the step and isn’t sent again and again', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello', 's2'), s2: hold() });
  editor.answers.push({ status: 403, json: { error: 'Step "Add Order Comment" uses a stored key.' } });
  await editor.card('Add Order Comment').click();
  await rewrite(page, 'Hi');
  await editor.card('Hold Order').click();
  const banner = page.getByRole('alert');
  await expect(banner).toHaveText(/^Not saved\. Step "?“?Add Order Comment”?"? uses a stored key\./);
  await expect(page.locator('.wfe-saving')).toHaveText('Not saved');
  await banner.getByRole('button', { name: 'Go to the step' }).click();
  await expect(page.getByRole('textbox', { name: 'Comment' })).toHaveText('Hi');
  await page.waitForTimeout(1500);
  expect(editor.posted.filter((p) => p.kind === 'saveJson')).toHaveLength(1);
  await banner.getByRole('button', { name: 'Back to what is saved' }).click();
  await expect(editor.card('Add Order Comment')).toContainText('Hello');
  await expect(page.locator('.wfe-banner')).toHaveCount(0);
  await expect(page.locator('.wfe-saving')).toHaveText('Saved');
});

test('nothing is lost when the session ends', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello') });
  editor.answers.push({ status: 401, json: { error: 'You were signed out.' } });
  await editor.card('Add Order Comment').click();
  await rewrite(page, 'Hi');
  await expect(page.getByRole('alert')).toContainText('You were signed out. This window keeps your changes');
  await page.getByRole('button', { name: 'Sign in again' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('Your changes that weren’t saved are back.');
  await expect(editor.card('Add Order Comment')).toContainText('Hi');
  await editor.saved();
  expect(lastSaved().s1.config.comment).toBe('Hi');
  await page.reload();
  await expect(editor.card('Add Order Comment')).toContainText('Hello');
});

test('a workflow somebody deleted can be saved as a file', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello') });
  editor.answers.push({ status: 404, json: { error: 'This workflow doesn’t exist.' } });
  await editor.card('Add Order Comment').click();
  await rewrite(page, 'Hi');
  const download = page.waitForEvent('download');
  await page.getByRole('alert').getByRole('button', { name: 'Save as file' }).click();
  expect((await download).suggestedFilename()).toBe('saved.json');
});

test('a template names the addresses it brings along, but not the ones somebody just typed', async ({ page }) => {
  await editor.open({
    template: {
      code: 'tell', version: '1', title: 'Tell another system', description: 'Sends new orders',
      questions: [{ name: 'note', label: 'Comment', type: 'text', required: true, default: 'See https://mine.example/help' }],
      workflow: {
        name: 'Tell', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', conditions_serialized: null,
        definition: { schema: 5, entry: 's1', steps: { s1: comment('%param.note%', 's2'), s2: { type: 'action', action: 'notify.webhook', config: { url: 'https://sample.example/orders' }, next: null } } },
      },
    },
  });
  await page.getByRole('button', { name: 'Use this template' }).click();
  await expect(page.locator('.wfe-jumps li')).toHaveCount(1);
  await expect(page.locator('.wfe-jumps')).toContainText('Is https://sample.example/orders right for this shop?');
});

test('the browser asks before a change is lost that isn’t saved yet', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello') });
  const asks = (): Promise<boolean> => page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
  expect(await asks()).toBe(false);
  await editor.card('Add Order Comment').click();
  await rewrite(page, 'Hi');
  await expect.poll(asks).toBe(true);
  await editor.saved();
  await expect.poll(asks).toBe(false);
});

test('what is discarded right after typing doesn’t come back as a draft', async ({ page }) => {
  await editor.openSteps({ s1: comment('Mine') }, 's1', { status: 1, version: 2, hasDraft: true });
  editor.versions[1] = 'Live';
  await page.route(/\/__(discardDraft|version)/, async (route) => {
    await new Promise((done) => setTimeout(done, 800));
    await route.fallback();
  });
  await editor.card('Add Order Comment').click();
  await rewrite(page, 'Later');
  await page.getByRole('button', { name: 'More' }).click();
  await page.getByRole('menuitem', { name: 'Discard changes' }).click();
  await expect(editor.card('Add Order Comment')).toContainText('Live');
  await page.waitForTimeout(1500);
  expect(kinds().filter((kind) => ['saveJson', 'discardDraft'].includes(kind))).toEqual(['saveJson', 'discardDraft']);
});

test('a name counts before its field is left', async ({ page }) => {
  await editor.openSteps({ s1: comment('Hello') });
  const names = (): Array<string | null> => editor.posted.filter((p) => p.kind === 'saveJson').map((p) => p.fields.get('name'));
  const asks = (): Promise<boolean> => page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
  const name = page.getByLabel('Name of the workflow');
  await name.fill('Thank you');
  await page.keyboard.press('ControlOrMeta+s');
  await expect.poll(names).toEqual(['Thank you']);
  await expect(name).toBeFocused();
  await expect.poll(asks).toBe(false);
  await name.fill('Many thanks');
  expect(await asks()).toBe(true);
  await expect.poll(names).toEqual(['Thank you', 'Many thanks']);
  await name.fill('');
  expect(await asks()).toBe(false);
});

test('conditions of a new workflow are saved, also before it has steps', async ({ page }) => {
  await editor.open();
  await editor.startWith('Order Created');
  await page.getByRole('button', { name: 'Add condition' }).click();
  await page.keyboard.type('Grand');
  await page.keyboard.press('Enter');
  await page.keyboard.type('500');
  await expect.poll(() => editor.posted.filter((p) => p.kind === 'saveJson').pop()?.fields.get('conditions_serialized') ?? '').toContain('"500"');
});

test('a template doesn’t mix with a new workflow that couldn’t be saved', async ({ page }) => {
  const template = {
    code: 'tell', version: '1', title: 'Tell', description: 'Leaves a comment',
    questions: [{ name: 'note', label: 'Comment', type: 'text', required: true, default: 'Hey' }],
    workflow: { name: 'Tell', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', conditions_serialized: null, definition: { schema: 5, entry: 's1', steps: { s1: comment('%param.note%') } } },
  };
  editor.failing.set('saveJson', 503);
  await editor.open();
  await editor.startWith('Order Created');
  await editor.add('hold');
  await expect(page.locator('.wfe-saving')).toContainText('Couldn’t save.');
  const posted = editor.posted.length;
  await page.unrouteAll();
  editor.failing.clear();
  await editor.open({ template });
  await expect(page.getByRole('button', { name: 'Use this template' })).toBeVisible();
  await page.waitForTimeout(1500);
  expect(kinds().slice(posted)).not.toContain('saveJson');
  await page.unrouteAll();
  await editor.open();
  await expect(editor.card('Hold Order')).toBeVisible();
  await expect(page.locator('.wfe-notice')).toContainText('Your changes that weren’t saved are back.');
  errors.splice(0); // the refused save
});

test('a custom name after choosing a start is saved without adding a step', async ({ page }) => {
  await editor.open();
  await editor.startWith('Order Created');
  await page.waitForTimeout(1400);
  expect(kinds()).not.toContain('saveJson');
  const name = page.getByLabel('Name of the workflow');
  await name.fill('Handle new orders');
  await name.press('Tab');
  await expect.poll(() => editor.posted.filter((p) => p.kind === 'saveJson').map((p) => p.fields.get('name'))).toEqual(['Handle new orders']);
});

test('opening another workflow leaves a new unsaved workflow alone', async ({ page }) => {
  editor.failing.set('saveJson', 503);
  await editor.open();
  await editor.startWith('Order Created');
  await editor.add('hold');
  await expect(page.locator('.wfe-saving')).toContainText('Couldn’t save.');
  expect(errors.splice(0).every((message) => message.includes('503'))).toBe(true);
  await page.unrouteAll();
  editor.failing.clear();
  await editor.openSteps({ s1: comment('Something else') });
  await expect(editor.card('Add Order Comment')).toBeVisible();
  await page.unrouteAll();
  await editor.open();
  await expect(editor.card('Hold Order')).toBeVisible();
  await expect(page.locator('.wfe-notice')).toContainText('Your changes that weren’t saved are back.');
  await expect(page.locator('.wfe-saving')).toContainText('Saved');
  expect(await page.evaluate(() => sessionStorage.getItem('mageos-workflows-unsaved-0'))).toBeNull();
});
