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
async function order(request: APIRequestContext, sku: 'candle' | 'table'): Promise<number> {
  const api = 'rest/default/V1/guest-carts';
  const post = async (path: string, data?: object): Promise<unknown> => {
    const response = await request.post(api + path, { data });
    if (!response.ok()) {
      // Both a missing cart and an unavailable rate can be a 404. Keep cart IDs and addresses out of CI.
      const step = path.split('/').pop() || 'create cart';
      const error = await response.json().catch(() => null);
      let reason = '';
      if (error?.parameters?.fieldName === 'cartId') reason = ' (cart unavailable)';
      if (typeof error?.message === 'string' && error.message.startsWith('Carrier with such method not found')) {
        reason = ' (shipping method unavailable)';
      }
      throw new Error(`Guest checkout for ${sku} failed at ${step} with HTTP ${response.status()}${reason}`);
    }
    return response.json();
  };
  const cart = String(await post(''));
  await post(`/${cart}/items`, { cartItem: { quote_id: cart, sku, qty: 1 } });
  // Ask for rates for this cart and destination, as the storefront does before it submits the selection.
  const rates = await post(`/${cart}/estimate-shipping-methods`, { address });
  const offered = Array.isArray(rates) && rates.some(rate =>
    rate?.available === true && rate.carrier_code === 'flatrate' && rate.method_code === 'flatrate',
  );
  expect(offered, `The shop did not offer flat rate shipping for ${sku}`).toBe(true);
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
const waitForComment = async (page: Page, id: number, text: string): Promise<void> => {
  await expect.poll(() => comments(page, id), { timeout: 200_000, intervals: [3000] }).toContain(text);
  await expect(page.locator('#order_history_block .note-list-comment').filter({ hasText: text })).toHaveCount(1);
};

const expectPageToFit = async (page: Page) => {
  // m137 reserves space for the scrollbar even when it is hidden. Measure the available page width.
  await expect.poll(() => page.evaluate(() => {
    const root = document.documentElement;
    return root.scrollWidth - Math.min(root.clientWidth, root.offsetWidth);
  })).toBeLessThanOrEqual(0);
};

const checkRunToolbar = async (page: Page) => {
  const search = page.getByPlaceholder('Order number, email or SKU').filter({ visible: true });
  await expect(search).toBeVisible();
  const room = await search.evaluate(async (input: HTMLInputElement) => {
    await document.fonts.ready;
    const style = getComputedStyle(input);
    const context = document.createElement('canvas').getContext('2d')!;
    context.font = getComputedStyle(input, '::placeholder').font || style.font;
    const inset = [style.paddingLeft, style.paddingRight, style.borderLeftWidth, style.borderRightWidth]
      .reduce((total, width) => total + parseFloat(width), 0);
    return input.getBoundingClientRect().width - inset - context.measureText(input.placeholder).width;
  });
  expect(room, 'Show all the ways to search for a run').toBeGreaterThanOrEqual(0);

  // Both themes include icon glyphs in the accessible name.
  await page.getByRole('button', { name: 'Columns' }).click();
  const menu = page.locator('.admin__data-grid-action-columns-menu:visible');
  await expect(menu).toBeVisible();
  // A menu that opens off the left edge does not increase the page's scroll width.
  await expect.poll(() => menu.evaluate(el => {
    const box = el.getBoundingClientRect();
    const root = document.documentElement;
    return box.left >= 0 && box.right <= Math.min(root.clientWidth, root.offsetWidth)
      && el.scrollWidth <= el.clientWidth;
  })).toBe(true);
  await menu.getByRole('button', { name: 'Cancel' }).click();
  await expect(menu).toBeHidden();
};

const browserErrors = new WeakMap<Page, string[]>();

const trackErrors = (page: Page, errors: string[]) => {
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
};

test.beforeEach(async ({ page }) => {
  const errors: string[] = [];
  browserErrors.set(page, errors);
  trackErrors(page, errors);
  page.context().on('page', popup => trackErrors(popup, errors));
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
  await page.setViewportSize({ width: 1024, height: 900 });
  await expectPageToFit(page);
  // Long addresses in other rows must not push the action off the right edge of the default table.
  await expect(row.getByRole('link', { name: 'View', exact: true })).toBeInViewport({ ratio: 1 });
  // At the compact breakpoint the desktop table must not intercept clicks on the menu.
  await page.setViewportSize({ width: 1023, height: 844 });
  await checkRunToolbar(page);
  await page.setViewportSize({ width: 320, height: 740 });
  const card = page.locator('.wf-run-card').filter(match).first();
  await expect(card.locator('.mageos-run-status')).toHaveText('Done');
  await checkRunToolbar(page);
  const globalSearch = page.locator('.page-header .search-global-input');
  await page.locator('.page-header .search-global-label').click();
  await expect(globalSearch).toBeFocused();
  // Both themes expand this field from the right. Check where the animation ends.
  await globalSearch.evaluate(async input => {
    await Promise.all(input.getAnimations().map(animation => animation.finished));
  });
  await expect(globalSearch).toBeInViewport({ ratio: 1 });
  await globalSearch.press('Tab');
  await expect(card.locator('[data-column="note"]')).toContainText('Add Order Comment');
  await expectPageToFit(page);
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
    const clearance = await menuButton.evaluate(button => {
      const style = getComputedStyle(button);
      const title = document.querySelector('.page-header .page-title')!;
      return title.getBoundingClientRect().left - button.getBoundingClientRect().right
        - parseFloat(style.outlineOffset) - parseFloat(style.outlineWidth);
    });
    expect(clearance, 'Menu focus must stay clear of the title').toBeGreaterThan(0);
    await expect(page.locator('.menu-wrapper').first()).toBeHidden();
    await expect(run.locator('.wf-run-checks')).toContainText('Order Total');
    await expect(run.locator('.wf-run-checks tbody td:last-child')).toContainText('Yes');
    await expectPageToFit(page);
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
  const text = 'Built with the mouse';
  await page.keyboard.type(text);

  // The first save gives us an ID. An older copy must not be able to pass this check.
  await expect(page).toHaveURL(/\/workflow_id\/\d+/);
  const id = page.url().match(/\/workflow_id\/(\d+)/)![1];
  const suffix = ` (workflow ${id})`;
  await page.keyboard.type(suffix);
  const comment = text + suffix;
  await expect(page.getByRole('status').filter({ hasText: /^Saved/ })).toBeVisible();
  await page.getByRole('button', { name: 'Turn on' }).click();
  await expect(page.locator('.wfe-state')).toHaveText('On');
  try {
    await page.screenshot({ path: test.info().outputPath('editor.png') });
    const orders = await page.context().newPage();
    const small = await order(request, 'candle');
    const large = await order(request, 'table');
    await waitForComment(orders, large, comment);
    await orders.screenshot({ path: test.info().outputPath('order.png'), fullPage: true });
    expect(await comments(orders, small)).not.toContain(comment);
  } finally {
    await page.getByRole('button', { name: 'Turn off' }).click();
    await expect(page.locator('.wfe-state')).toHaveText('Off');
  }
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

const selectWebsite = async (page: Page) => {
  await page.waitForLoadState('networkidle');
  const scope = page.locator('.store-switcher');
  await scope.locator('button').first().click();
  await scope.locator('.store-switcher-website a').first().click();
  await page.locator('.modal-popup._show .action-primary').first().click();
  await expect(page.locator('#mageos_ai_services_configuration_inherit')).toBeChecked();
  await expect(page.locator('body')).toHaveClass(/wf-menu-ready/);
};

const checkAISettings = async (page: Page) => {
  // Older shops install the suite without AI. They still exercise the workflow settings above.
  const ai = page.locator('#mageos_workflows_ai');
  if (!await ai.count()) return;
  if (!await ai.isVisible()) await page.locator('#mageos_workflows_ai-head').click();
  const link = ai.getByRole('link', { name: /Manage AI providers/ });
  await expect(link).toHaveAttribute('target', '_blank');
  const opened = page.waitForEvent('popup');
  await link.click();
  const settings = await opened;
  await settings.setViewportSize({ width: 390, height: 844 });
  await expect(settings.locator('body')).toHaveClass(/wf-menu-ready/);
  await expect(settings.locator('#save')).toBeInViewport({ ratio: 0.99 });
  await expectPageToFit(settings);
  const services = settings.locator('#mageos_ai_services');
  if (!await services.isVisible()) await settings.locator('#mageos_ai_services-head').click();
  const choice = services.locator('.add-ai-service:not(.ai-service-unavailable)').first();
  if (await choice.count()) {
    await expect(choice).toHaveRole('button');
    await choice.press('Enter');
    const row = services.locator('.ai-service-row-fields').last();
    await expect(row).toBeVisible();
    await expect(row.locator('.ai-service-name-row')).toBeHidden();
    await expect(row.locator('input[type="password"]').first()).toBeInViewport({ ratio: 0.99 });
    await expectPageToFit(settings);
    await settings.screenshot({ path: test.info().outputPath('add-provider-390.png') });

    // The provider stays unavailable while this website inherits its services.
    await settings.reload();
    await selectWebsite(settings);
    const inherit = services.locator('#mageos_ai_services_configuration_inherit');
    await expect(choice).toBeDisabled();

    // Save the inherited scope, with no credentials or provider rows of our own.
    await settings.locator('#save').click();
    await expect(settings.locator('.message-success').first()).toBeVisible();
    await expect(settings.locator('body')).toHaveClass(/wf-menu-ready/);
    await expect(inherit).toBeChecked();
    await expect(choice).toBeDisabled();
    await expect(row).toHaveCount(0);
    await inherit.uncheck();
    await expect(choice).toBeEnabled();
    await choice.press('Space');
    await expect(row).toBeVisible();
    await expectPageToFit(settings);
  }
  await settings.close();
  await expect(link).toBeVisible();
};

const checkAssistantSettings = async (page: Page) => {
  // A shop with MAGO installed but not enabled offers another way to reach this form.
  await page.goto('backend/mageos_workflows/help/index/');
  const assistant = page.locator('.wf-guide a[href*="/section/mago/"]').first();
  if (!await assistant.count()) return;
  await page.goto(await assistant.evaluate((link: HTMLAnchorElement) => link.href));
  await expect(page.locator('body')).toHaveClass(/wf-menu-ready/);
  const provider = page.locator('#mago_api a[href*="/section/mageos_ai/"]').first();
  if (!await provider.count()) return;
  if (!await provider.isVisible()) await page.locator('#mago_api-head').click();
  await provider.click();
  await expect(page.locator('#mageos_ai_services')).toBeAttached();
  await expect(page.locator('body')).toHaveClass(/wf-menu-ready/);
  await expectPageToFit(page);
  await selectWebsite(page);
  await expectPageToFit(page);
};

test('workflow settings keep the scope, save button and provider fields within a phone screen', async ({ page }) => {
  await page.setViewportSize({ width: 320, height: 740 });
  await page.goto('backend/admin/system_config/edit/section/mageos_workflows/');
  await expect(page.locator('body')).toHaveClass(/wf-menu-ready/);
  await expect(page.locator('#save')).toBeInViewport({ ratio: 0.99 });
  await expect(page.locator('.store-switcher')).toBeInViewport({ ratio: 0.99 });
  await expectPageToFit(page);
  await page.locator('#save').click();
  await expect(page.locator('.message-success').first()).toBeVisible();
  await expect(page.locator('body')).toHaveClass(/wf-menu-ready/);
  await expectPageToFit(page);
  // System notices render asynchronously and may be empty when caching is disabled.
  await page.waitForLoadState('networkidle');
  const notice = page.locator('.message-system-short-wrapper .message').first();
  if (await notice.isVisible()) {
    const toggle = page.locator('.message-system-action-dropdown').first();
    await expect.poll(() => notice.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
    await toggle.press('Enter');
    await expect(page.locator('.message-system-list').first()).toBeVisible();
    await toggle.press('Space');
    await expect(notice).toBeVisible();
  }
  await page.screenshot({ path: test.info().outputPath('workflow-settings-320.png') });

  await checkAISettings(page);
  await checkAssistantSettings(page);
});

test('the guide stays readable beside a docked assistant', async ({ page }) => {
  await page.setViewportSize({ width: 1024, height: 840 });
  await page.goto('backend/mageos_workflows/help/index/');
  const guide = page.locator('.wf-guide');
  // Leave the same space as the dock on a 1024px screen, including on shops without a chat service.
  await guide.evaluate(root => { root.style.maxWidth = '464px'; });
  const search = guide.getByRole('searchbox');
  await expect(search).toBeVisible();
  await page.evaluate(() => document.fonts.ready);
  const labels = await guide.locator('.wf-guide__steps strong').evaluateAll(elements => elements.map(el => {
    const box = el.getBoundingClientRect();
    return { left: box.left, right: box.right, width: box.width, content: el.scrollWidth };
  }));
  expect(labels).toHaveLength(3);
  labels.forEach((label, index) => {
    expect(label.content).toBeLessThanOrEqual(Math.ceil(label.width));
    if (index) expect(label.left).toBeGreaterThanOrEqual(labels[index - 1].right);
  });
  expect(await search.evaluate(el => el.getBoundingClientRect().width)).toBeGreaterThan(210);
  await search.fill('workflow');
  await expect(guide.locator('.wf-guide__results')).toContainText('Search results');
  await search.press('Escape');
  await expect(search).toHaveValue('');
  await page.screenshot({ path: test.info().outputPath('guide-beside-assistant.png'), fullPage: true });
});

test('a merchant can filter templates on a phone and preview one without saving', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('backend/mageos_workflows/template/index');
  const gallery = page.locator('.wf-library.is-ready');
  await expect(gallery).toBeVisible();
  await expectPageToFit(page);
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
  await expectPageToFit(page);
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
  await expectPageToFit(page);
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

  // From the filtered list, follow the shortcut to the services below the fold.
  await root.getByRole('link', { name: 'Add connection', exact: true }).press('Enter');
  await expect(root.getByRole('heading', { name: 'Add a connection' })).toBeInViewport();
  await add.scrollIntoViewIfNeeded();
  await expect(add).toBeInViewport();
  await add.click();
  await expect(value).toBeFocused();
  await expect(value).toHaveValue('');
  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
  await expect(page.locator('.wf-connections__modal')).toHaveCount(0);
  await expect(add).toBeFocused();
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
