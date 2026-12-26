/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type Page } from '@playwright/test';
import { comment, config, EditorPage } from './page';

const post = { type: 'action', action: 'notify.slack', config: { message: 'A new order' }, next: 's2' };
const slack = {
  ...config.actionsMeta[1],
  code: post.action,
  label: 'Send Slack Message',
  checkSetup: true,
  configForm: [
    { name: 'channel', label: 'Channel', type: 'select', required: true, connection: 'slack', options_search: { source: 'slack_channels', min_chars: 0 } },
    { name: 'message', label: 'Message', type: 'textarea', required: true },
  ],
};
const endpoints = { ...config.endpoints, actionSetup: '/__actionSetup' };
const missing = { text: 'Needs a Slack workspace. None is connected yet.', url: '/mageos_workflows/connection/index/' };
const channelHint = { value: '', label: 'Connect Slack first.' };

async function open(page: Page, allowed = true): Promise<EditorPage> {
  const editor = await new EditorPage(page).openSteps({ s1: post, s2: comment('Thanks') }, 's1', {}, {
    endpoints,
    actions: { ...config.actions, [slack.code]: { label: slack.label, group: 'Notify' } },
    actionsMeta: allowed ? [...config.actionsMeta, slack] : config.actionsMeta,
    actionsToRead: allowed ? [] : [slack],
  });
  editor.optionsOf.slack_channels = [channelHint];
  return editor;
}

test('show setup only for the open step and keep the draft when the merchant returns', async ({ page }) => {
  const editor = await open(page);
  const calls: string[] = [];
  let connected = false;
  await page.route('**/__actionSetup', (route) => {
    calls.push(route.request().postData() ?? '');
    return route.fulfill({ json: { missing: connected ? null : missing } });
  });
  await editor.card('Add Order Comment').click();
  await expect(page.locator('.wfe-panel')).toContainText('Add Order Comment');
  expect(calls).toHaveLength(0);
  await editor.card(slack.label).click();
  const setup = page.locator('.wfe-service-setup');
  await expect(setup).toContainText(missing.text);
  const link = setup.getByRole('link', { name: 'Set it up' });
  await expect(link).toHaveAttribute('href', missing.url);
  await expect(link).toHaveAttribute('target', '_blank');
  expect(Object.fromEntries(new URLSearchParams(calls[0]))).toEqual({ form_key: config.formKey, step: post.action });
  const message = page.getByRole('textbox', { name: 'Message' });
  await message.press('Control+a');
  await page.keyboard.type('Ready to pack');
  await expect(setup).toContainText(missing.text);
  expect(calls).toHaveLength(1);
  connected = true;
  await setup.getByRole('button', { name: 'Check again' }).click();
  await expect(setup).toContainText('No live test was run.');
  await expect(setup.getByRole('link')).toHaveCount(0);
  await expect(message).toHaveText('Ready to pack');
  expect((await editor.saved()).steps.s1.config).toEqual({ message: 'Ready to pack' });
  expect(calls).toHaveLength(2);
});

test('connection guidance is never a chosen channel, even with other results on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const editor = await open(page);
  await page.route('**/__actionSetup', (route) => route.fulfill({ json: { missing: { text: 'Ask your administrator to set it up.', url: '' } } }));
  await editor.card(slack.label).click();
  const setup = page.locator('.wfe-service-setup');
  await expect(setup).toContainText('Ask your administrator');
  await expect(setup.getByRole('link')).toHaveCount(0);
  const picker = page.locator('.wfe-panel').getByRole('button', { name: /Channel/ });
  await picker.click();
  await expect(page.getByText(channelHint.label)).toBeVisible();
  await expect(page.getByRole('option')).toHaveCount(0);
  await page.keyboard.press('Enter');
  await expect(page.getByText(channelHint.label)).toBeVisible();
  await page.keyboard.press('Escape');
  editor.optionsOf.slack_channels = [channelHint, { value: 'Demo/C1', label: 'Packing desk' }];
  await picker.click();
  await expect(page.getByRole('option', { name: 'Packing desk' })).toBeVisible();
  await expect(page.getByRole('option')).toHaveCount(1);
  await expect(page.getByText(channelHint.label)).toBeVisible();
  await page.keyboard.press('Enter');
  await expect(picker).toContainText('Packing desk');
  expect((await editor.saved()).steps.s1.config).toMatchObject({ channel: 'Demo/C1' });
});

test('an interrupted check is retriable and a bad setup link is never followed', async ({ page }) => {
  const editor = await open(page);
  let checks = 0;
  await page.route('**/__actionSetup', (route) => {
    ++checks;
    if (checks === 1) return route.fulfill({ status: 503, json: { ok: false, error: 'Service unavailable.' } });
    return route.fulfill({ json: { missing: { text: missing.text, url: 'https://other.example.com/' } } });
  });
  await editor.card(slack.label).click();
  const setup = page.locator('.wfe-service-setup');
  await expect(setup).toContainText('Couldn’t check');
  await setup.getByRole('button', { name: 'Check again' }).click();
  await expect(setup).toContainText(missing.text);
  await expect(setup.getByRole('link')).toHaveCount(0);
  expect(checks).toBe(2);
});

test('returning from the setup tab rechecks once, and unrelated tab changes cost nothing', async ({ page }) => {
  const editor = await open(page);
  let checks = 0;
  await page.route('**/__actionSetup', (route) => route.fulfill({ json: { missing: ++checks === 1 ? missing : null } }));
  await page.context().route('**' + missing.url, (route) => route.fulfill({ body: 'Connections' }));
  await editor.card(slack.label).click();
  const setup = page.locator('.wfe-service-setup');
  await expect(setup).toContainText(missing.text);
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  const popup = page.waitForEvent('popup');
  await setup.getByRole('link', { name: /Set it up.*new tab/ }).click();
  const tab = await popup;
  await expect(tab.locator('body')).toContainText('Connections');
  await tab.close();
  // Headless Chromium can leave the opener focused even with a popup.
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect(setup).toContainText('Settings found.');
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  await editor.card('Add Order Comment').click();
  await expect(page.locator('.wfe-panel')).toContainText('Add Order Comment');
  expect(checks).toBe(2);
});

test('a late setup answer cannot land on a different step', async ({ page }) => {
  const editor = await open(page);
  let release!: () => void;
  const wait = new Promise<void>((done) => { release = done; });
  let asked = false;
  await page.route('**/__actionSetup', async (route) => {
    asked = true;
    await wait;
    await route.fulfill({ json: { missing } });
  });
  await editor.card(slack.label).click();
  await expect.poll(() => asked).toBe(true);
  await editor.card('Add Order Comment').click();
  release();
  await expect(page.locator('.wfe-panel')).toContainText('Add Order Comment');
  await expect(page.locator('.wfe-service-setup')).toHaveCount(0);
});

test('a step that can only be read never checks the connection', async ({ page }) => {
  const editor = await open(page, false);
  let checks = 0;
  await page.route('**/__actionSetup', (route) => {
    ++checks;
    return route.fulfill({ json: { missing } });
  });
  await editor.card(slack.label).click();
  await expect(page.locator('.wfe-panel')).toContainText('permission');
  await expect(page.locator('.wfe-service-setup')).toHaveCount(0);
  expect(checks).toBe(0);
});

test('a missing extension keeps its step settings in the draft and prevents activation', async ({ page }) => {
  const editor = await new EditorPage(page).openSteps({ s1: post, s2: comment('Thanks') }, 's1');
  // The admin theme resets the browser's disclosure marker.
  await page.addStyleTag({ content: 'summary { display: block }' });
  await editor.card('Unavailable step').click();
  const panel = page.locator('.wfe-panel');
  await expect(panel).toContainText('Keep this step in your draft');
  await expect(panel.getByText(post.action)).not.toBeVisible();
  const details = panel.getByText('Details for your administrator');
  await expect(details).toHaveCSS('display', 'list-item');
  await details.press('Enter');
  await expect(panel.getByText(post.action)).toBeVisible();
  await editor.card('Add Order Comment').click();
  await page.getByRole('textbox', { name: 'Comment' }).fill('Now packing');
  expect((await editor.saved()).steps.s1).toMatchObject(post);
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-notice')).toContainText('extension');
  expect(editor.posted.some((p) => p.kind === 'toggle')).toBe(false);
});
