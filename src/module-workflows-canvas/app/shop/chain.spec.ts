/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { EditorPage } from '../e2e/page';

/**
 * From an order to its comment in a real shop: queue, cron and consumers do
 * their work, nothing is started by hand.
 */

const address = {
  firstname: 'Jane',
  lastname: 'Doe',
  street: ['1 Test Street'],
  city: 'Los Angeles',
  postcode: '90001',
  region: 'California',
  region_id: 12,
  region_code: 'CA',
  country_id: 'US',
  telephone: '5551234',
  email: 'jane@example.com',
};

/** Orders a product as a guest, like a headless storefront does. */
async function order(request: APIRequestContext, sku: string): Promise<number> {
  const api = 'rest/default/V1/guest-carts';
  const post = async (path: string, data?: object): Promise<unknown> => {
    const response = await request.post(api + path, { data });
    expect(response.ok(), 'Guest checkout step ' + (path.split('/').pop() || 'create cart') + ' returned HTTP ' + response.status()).toBe(true);
    return response.json();
  };
  const cart = String(await post(''));
  await post(`/${cart}/items`, { cartItem: { quote_id: cart, sku, qty: 1 } });
  await post(`/${cart}/shipping-information`, {
    addressInformation: { shipping_address: address, billing_address: address, shipping_method_code: 'flatrate', shipping_carrier_code: 'flatrate' },
  });
  return Number(await post(`/${cart}/payment-information`, { email: address.email, paymentMethod: { method: 'checkmo' }, billing_address: address }));
}

const comments = async (page: Page, id: number): Promise<string> => {
  await page.goto(`backend/sales/order/view/order_id/${id}/`);
  return (await page.locator('#order_history_block').innerText()).trim();
};

/** The cron runs every minute and starts the consumers. */
const waitForComment = (page: Page, id: number, text: string): Promise<void> =>
  expect.poll(() => comments(page, id), { timeout: 200_000, intervals: [3000] }).toContain(text);

const browserErrors = new WeakMap<Page, string[]>();

test.beforeEach(async ({ page }) => {
  const errors: string[] = [];
  browserErrors.set(page, errors);
  page.on('pageerror', (error) => errors.push(error.name));
  page.on('console', (message) => {
    if (message.type() === 'error') errors.push('Console error on ' + new URL(page.url()).pathname.split('/').slice(0, 4).join('/'));
  });
  page.on('response', (response) => {
    if (response.status() >= 400) errors.push('HTTP ' + response.status() + ' for ' + response.request().resourceType());
  });
  page.on('requestfailed', (request) => {
    const reason = request.failure()?.errorText;
    if (reason !== 'net::ERR_ABORTED') errors.push(request.resourceType() + ' failed with ' + reason);
  });
  const password = process.env.SHOP_ADMIN_PASSWORD;
  if (!password) throw new Error('Set SHOP_ADMIN_PASSWORD to the temporary password used by install.sh');
  await page.goto('backend');
  await page.getByLabel('Username').fill('admin');
  await page.getByLabel('Password').fill(password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.waitForURL(/dashboard/);
});

test.afterEach(async ({ page }) => {
  expect(browserErrors.get(page)).toEqual([]);
});

test('an order starts a workflow, one that doesn’t match its condition does nothing', async ({ page, request }) => {
  const small = await order(request, 'candle');
  const large = await order(request, 'table');
  await waitForComment(page, large, 'A large order');
  expect(await comments(page, small)).not.toContain('A large order');

  // Follow the order back to the exact run, then check its conditions and result on a phone.
  await page.goto('backend/mageos_workflows/execution/index/');
  const record = `a[href*="/sales/order/view/order_id/${large}/"]`;
  const match = { has: page.locator(record), hasText: 'Mark large orders' };
  const row = page.locator('.wf-runs-grid .data-row').filter(match).first();
  await expect(row).toBeVisible();
  await page.setViewportSize({ width: 320, height: 740 });
  const card = page.locator('.wf-run-card').filter(match).first();
  await expect(card.locator('.mageos-run-status')).toHaveText('Done');
  await expect(card.locator('[data-column="note"]')).toContainText('Add Order Comment');
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  const selector = card.getByRole('checkbox', { name: /Select run/ });
  await card.locator('.data-grid-checkbox-cell-inner').click();
  await expect(selector).toBeChecked();
  await page.locator('.wf-run-switch').getByRole('button', { name: 'Table' }).click();
  await expect(row.locator('[data-action="select-row"]')).toBeChecked();
  await page.locator('.wf-run-switch').getByRole('button', { name: 'Cards' }).click();
  await expect(selector).toBeChecked();
  await card.locator('.data-grid-checkbox-cell-inner').click();
  await expect(selector).not.toBeChecked();
  await card.scrollIntoViewIfNeeded();
  await page.screenshot({ path: test.info().outputPath('history-320.png') });
  await card.getByRole('link', { name: 'View', exact: true }).click();
  const run = page.locator('#mageos-run');
  await expect(page.locator('body')).toHaveClass(/wf-menu-ready/);
  await expect(run.locator('.mageos-run-summary').locator(record)).toBeVisible();
  await expect(run.locator('.wf-run-step')).toContainText('A large order');
  for (const width of [390, 320]) {
    await page.setViewportSize({ width, height: 844 });
    const menuButton = page.getByRole('button', { name: 'Main menu', exact: true });
    await menuButton.click();
    await expect(page.locator('.menu-wrapper').first()).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menuButton).toBeFocused();
    await expect(page.locator('.menu-wrapper').first()).toBeHidden();
    await expect(run.locator('.wf-run-checks')).toContainText('Order Total');
    await expect(run.locator('.wf-run-checks tbody td:last-child')).toContainText('Yes');
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    await expect.poll(() => run.locator('.wf-run-checks').evaluate((box) => box.scrollWidth - box.clientWidth)).toBe(0);
    await page.screenshot({ path: test.info().outputPath(`run-${width}.png`), fullPage: true });
  }
});

test('a workflow built with the mouse is saved, turned on and runs', async ({ page, request }) => {
  await page.goto('backend/mageos_workflows/workflow/index');
  // Wait for the grid bindings, including the total and the sticky header.
  await expect(page.locator('.admin__control-support-text').filter({ hasText: /\d+ records? found/ }).first())
    .toContainText(/\d+ records? found/);
  await page.getByRole('link', { name: 'Create workflow' }).click();
  const editor = new EditorPage(page);
  await editor.startWith('Order Created');
  await editor.card('Order Created').click();
  await page.getByRole('button', { name: 'Add condition' }).click();
  await page.keyboard.type('Order Total');
  await page.keyboard.press('Enter');
  await page.locator('.wfe-cond:not(.is-root) select').selectOption('>=');
  const amount = page.getByRole('textbox', { name: 'Value for Order Total', exact: true });
  await amount.fill('100');
  await amount.blur();

  await page.keyboard.press('Escape');
  await editor.add('comment');
  await page.getByRole('textbox', { name: 'Comment' }).click();
  await page.keyboard.type('Built with the mouse');
  await expect(page.getByRole('status').filter({ hasText: /^Saved/ })).toBeVisible();
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-state')).toHaveText('On');
  await page.screenshot({ path: test.info().outputPath('editor.png') });

  const small = await order(request, 'candle');
  const large = await order(request, 'table');
  await waitForComment(page, large, 'Built with the mouse');
  await page.screenshot({ path: test.info().outputPath('order.png'), fullPage: true });
  expect(await comments(page, small)).not.toContain('Built with the mouse');
});

test('checking Slack setup preserves a saved draft and the last line of its message', async ({ page }) => {
  await page.goto('backend/mageos_workflows/workflow/index');
  await expect(page.locator('.admin__control-support-text').filter({ hasText: /\d+ records? found/ }).first()).toBeVisible();
  await page.getByRole('link', { name: 'Create workflow' }).click();
  const editor = new EditorPage(page);
  await editor.startWith('Order Created');
  const response = page.waitForResponse((r) => r.url().includes('/data/actionSetup/'));
  await editor.add('Send Slack Message');
  const result = await response;
  expect(result.status()).toBe(200);
  expect(result.request().method()).toBe('POST');
  expect(result.headers()['cache-control']).toContain('no-store');
  const panel = page.locator('.wfe-panel');
  const message = panel.getByRole('textbox', { name: 'Message' });
  const text = 'Please prepare this order for pickup.';
  await message.press('Control+a');
  await page.keyboard.type(text);
  await expect(page.getByRole('status').filter({ hasText: /^Saved/ })).toBeVisible();

  // The template scenarios can leave a synthetic workspace in a disposable shop.
  const setup = panel.locator('.wfe-service-setup');
  if ((await result.json()).missing === null) {
    await expect(setup).toHaveCount(0);
  } else {
    await expect(setup.getByRole('link')).toHaveAttribute('href', /\/mageos_workflows\/connection\/index\//);
    const recheck = page.waitForResponse((r) => r.url().includes('/data/actionSetup/'));
    await setup.getByRole('button', { name: 'Check again' }).click();
    expect((await recheck).status()).toBe(200);
    await expect(message).toHaveText(text);
  }
  await page.reload();
  const card = editor.card('Send Slack Message');
  await expect(card).toContainText(text);
  await card.click();
  await expect(message).toHaveText(text);
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(card).toBeInViewport({ ratio: 0.99 });
  await expect.poll(() => card.evaluate((el) =>
    el.getBoundingClientRect().bottom - el.querySelector('.wfe-card__text')!.getBoundingClientRect().bottom,
  )).toBeGreaterThan(0);
  await expect(page.locator('.wfe-state')).toHaveText('Off');
  await page.screenshot({ path: test.info().outputPath('step-setup-390.png') });
});

test('a merchant can filter templates on a phone and preview one without saving', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('backend/mageos_workflows/template/index');
  const gallery = page.locator('.wf-library.is-ready');
  await expect(gallery).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
  const search = gallery.getByRole('searchbox', { name: 'Search templates' });
  await gallery.getByRole('combobox', { name: 'Topics' }).selectOption({ label: 'Stop risky orders' });
  await search.fill('no matching template xyz');
  await gallery.getByRole('button', { name: 'Show all templates' }).click();
  await expect(search).toBeFocused();
  await expect(search).toHaveValue('');
  await gallery.getByRole('combobox', { name: 'How the workflow starts' }).selectOption('event');
  await search.fill('hold large orders');
  await gallery.getByRole('link', { name: 'Hold large orders', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Use this template' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Main menu', exact: true })).toBeVisible();
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
  await expect.poll(() => page.locator('.wfe-page').evaluate((el) => el.getBoundingClientRect().left)).toBe(0);
  await expect.poll(() => page.locator('.wfe-card').first().evaluate((el) => {
    const box = el.getBoundingClientRect();
    return Math.abs(box.left + box.width / 2 - innerWidth / 2);
  })).toBeLessThan(2);
  const amount = page.getByLabel('Hold orders above', { exact: false });
  await amount.fill('750');
  await page.getByRole('button', { name: 'View steps', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Use this template' })).toHaveCount(0);
  await page.getByRole('button', { name: 'Show setup', exact: true }).click();
  await expect(amount).toHaveValue('750.00');
  await page.getByRole('link', { name: 'Back to templates' }).click();
  await expect(gallery).toBeVisible();
});

test('the setup link opens the connection page independently of the card', async ({ page }) => {
  await page.goto('backend/mageos_workflows/template/index');
  const gallery = page.locator('.wf-library.is-ready');
  await expect(gallery).toBeVisible();
  const link = gallery.getByRole('link', { name: 'Set it up', exact: true }).first();
  // Older shops without AI may already have every supported connection.
  if (!await link.count()) {
    await expect(gallery.locator('li[data-ready="no"].is-available')).toHaveCount(0);
    return;
  }
  const route = new URL((await link.getAttribute('href'))!).pathname.split('/key/')[0];
  const ready = gallery.getByRole('checkbox', { name: 'Hide templates that need setup' });
  await ready.check();
  await expect(link).toBeHidden();
  await ready.uncheck();
  await link.click();
  await page.waitForURL((url) => url.pathname.startsWith(route));
  await expect(page.locator('.page-title').first()).toBeVisible();
});

test('a merchant can find, replace and remove a saved connection on a phone', async ({ page }) => {
  const name = 'Shipping_' + Date.now();
  await page.setViewportSize({ width: 320, height: 740 });
  await page.goto('backend/mageos_workflows/connection/index');
  const root = page.locator('.wf-connections.is-ready');
  const add = root.getByRole('button', { name: 'Add a password or key' });
  const dialog = page.locator('.wf-connections__modal._show');
  const value = dialog.locator('[name="value"]');
  const row = root.locator('tr[data-name="' + name + '"]');
  const note = root.locator('[data-role="message"]');
  await add.focus();
  await page.keyboard.press('Enter');
  await expect(value).toBeFocused();
  await value.fill('cancelled sample');
  await page.keyboard.press('Escape');
  await expect(page.locator('.wf-connections__modal')).toHaveCount(0);
  await expect(add).toBeFocused();

  await add.click();
  await expect(value).toHaveValue('');
  await value.fill('first fixture value');
  await dialog.locator('[name="name"]').fill(name);
  await page.keyboard.press('Enter');
  await expect(row).toBeVisible({ timeout: 30_000 });
  await expect(note).toContainText(name);
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  const search = root.getByRole('searchbox');
  await search.fill(name.toLowerCase());
  await root.getByLabel('Filter by workflow usage').selectOption('used');
  await expect(row).toBeHidden();
  await root.getByRole('button', { name: 'Clear filters' }).click();
  await expect(search).toBeFocused();
  await search.fill(name);
  await expect(row).toBeVisible();
  await expect(page.locator('body')).not.toContainText('first fixture value');
  await page.screenshot({ path: test.info().outputPath('connections-320.png'), fullPage: true });

  // Reopen the same type with a different task. Exercise the footer action as well as Enter.
  await add.click();
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  await expect(page.locator('.wf-connections__modal')).toHaveCount(0);
  await row.getByRole('button', { name: 'Replace ' + name }).click();
  await expect(dialog.locator('.modal-title')).toContainText(name);
  await expect(dialog.locator('[name="name"]')).toBeHidden();
  await expect(value).toHaveValue('');
  await value.fill('second fixture value');
  await dialog.getByRole('button', { name: 'Replace', exact: true }).click();
  await expect(note).toContainText('uses the new access', { timeout: 30_000 });
  await row.getByRole('button', { name: 'Remove ' + name }).click();
  await expect(page.locator('.modal-popup._show .action-dismiss')).toBeFocused();
  await page.locator('.modal-popup._show .action-accept').click();
  await expect(note).toContainText('was removed', { timeout: 30_000 });
  await expect(row).toHaveCount(0);
});
