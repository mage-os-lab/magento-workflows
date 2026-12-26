/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type Locator, type Page } from '@playwright/test';
import { comment, EditorPage } from './page';

/** Writing texts with values in them. What counts is what gets stored. */

const id = '{{ trigger.increment_id }}';

async function open(page: Page, text: string, values: object[] = []): Promise<{ field: Locator; stored: (expected: string) => Promise<void> }> {
  const editor = new EditorPage(page);
  editor.eventValues.push(...values);
  await editor.openSteps({ s1: comment(text) });
  await editor.card('Add Order Comment').click();
  const field = page.getByRole('textbox', { name: 'Comment' });
  return { field, stored: (expected) => expect(async () => expect((await editor.saved()).steps.s1.config).toEqual({ comment: expected })).toPass({ timeout: 6000 }) };
}

for (const way of ['mouse', 'Enter', 'typed', 'touch'] as const) {
  test(`whole sentences with several values, each picked with ${way}`, async ({ browser }) => {
    const page = await (await browser.newContext({ hasTouch: way === 'touch', viewport: { width: 1280, height: 720 } })).newPage();
    const email = { code: 'notify.email', label: 'Send Email', group: 'Messages', applicableEntities: [], outputFields: {}, configForm: [
      { name: 'subject', label: 'Subject', type: 'text', required: true, content: 'message' },
      { name: 'body', label: 'Text', type: 'textarea', required: true, content: 'message' },
    ] };
    const editor = await new EditorPage(page).openSteps({ s1: { type: 'action', action: 'notify.email', config: {}, next: null } }, 's1', {}, { actions: { 'notify.email': { label: 'Send Email', group: 'Messages' } }, actionsMeta: [email] });
    await editor.card('Send Email').click();
    const write = async (field: string, ...parts: string[]): Promise<void> => {
      const box = page.locator(`[data-field=${field}]`);
      await page.waitForTimeout(way === 'touch' ? 550 : 0); // or it's the second half of a double tap
      await (way === 'touch' ? box.getByRole('textbox').tap() : box.getByRole('textbox').click());
      for (const part of parts) {
        if (!part.startsWith('#')) {
          // One key after the other, and the page has time to redraw in between
          await page.keyboard.type(part, { delay: 5 });
          continue;
        }
        const name = part.slice(1);
        if (way === 'typed') {
          await page.keyboard.type('{{');
        } else {
          const button = box.getByRole('button', { name: 'Insert a value' });
          await (way === 'touch' ? button.tap() : button.click());
        }
        const entry = page.getByRole('option', { name });
        if (way === 'touch') {
          await entry.tap();
        } else if (way === 'mouse') {
          await entry.click();
        } else {
          await page.keyboard.type(name);
          await page.keyboard.press('Enter');
        }
        await page.waitForTimeout(80);
      }
    };
    const country = '{{ trigger.shipping_country }}';
    await write('subject', 'Rejected: ', '#Order number', ' please call');
    await write('body', 'Order number: ', '#Order number', '\nGoes to', '#Shipping country', '#Order number', 'and more.\n', '#Shipping country', ', thanks (', '#Order number', ')');
    await expect(async () =>
      expect((await editor.saved()).steps.s1.config).toEqual({
        subject: `Rejected: ${id} please call`,
        body: `Order number: ${id}\nGoes to ${country} ${id} and more.\n${country}, thanks (${id})`,
      }),
    ).toPass({ timeout: 6000 });
    await page.context().close();
  });
}

test('everything around a value works like in a normal text', async ({ page, context }) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  const { field, stored } = await open(page, '');
  const pick = async (): Promise<void> => {
    await page.getByRole('button', { name: 'Insert a value' }).click();
    await page.getByRole('option', { name: 'Order number' }).click();
  };
  const press = async (...keys: string[]): Promise<void> => {
    for (const key of keys) {
      await page.keyboard.press(key);
    }
  };
  await field.click();
  await page.keyboard.type('Hi ');
  await pick();
  await press('Home', 'End');
  await page.keyboard.type('!');
  await press('Enter');
  await pick();
  await press('Control+Home', 'Control+End');
  await page.keyboard.type('?');
  await stored(`Hi ${id}!\n${id}?`);
  // Backspace takes the whole value, and so do Shift and an arrow
  await press('Backspace', 'Backspace');
  await page.keyboard.type('Dear ');
  await pick();
  await press('Shift+ArrowLeft', 'Control+c', 'ArrowRight', 'Control+v');
  await page.keyboard.type('.');
  await stored(`Hi ${id}!\nDear ${id}${id}.`);
  await press('Shift+Home', 'Control+x');
  await page.keyboard.type('Bye ');
  await press('Control+v');
  await stored(`Hi ${id}!\nBye Dear ${id}${id}.`);
  // The space that was added goes away when somebody doesn't want it
  await press('Enter');
  await pick();
  await page.keyboard.type('s');
  await press('Backspace', 'Backspace');
  await page.keyboard.type('s');
  await stored(`Hi ${id}!\nBye Dear ${id}${id}.\n${id}s`);
});

test('goes on where it was after the list of values was closed', async ({ page }) => {
  const { field, stored } = await open(page, 'Hello Jane');
  await field.click({ position: { x: 30, y: 16 } });
  await page.keyboard.press('Home');
  await page.keyboard.press('Control+ArrowRight');
  await page.getByRole('button', { name: 'Insert a value' }).click();
  await page.keyboard.press('Escape');
  await expect(field).toBeFocused();
  await page.keyboard.type(',');
  await stored('Hello, Jane');
});

test('a closed list of values leads back to its own field, not to the one before', async ({ page }) => {
  await new EditorPage(page).openSteps(
    { s1: { type: 'action', action: 'notify.email', config: { to: 'jane@example.com', subject: 'Hi' }, next: null } },
    's1',
    {},
    {
      actions: { 'notify.email': { label: 'Send Email', group: 'Messages' } },
      actionsMeta: [{ code: 'notify.email', label: 'Send Email', group: 'Messages', applicableEntities: [], outputFields: {}, configForm: ['to', 'subject'].map((name) => ({ name, label: name, type: 'text', required: true })) }],
    },
  );
  await page.locator('.react-flow__node').filter({ hasText: 'Send Email' }).click();
  await page.locator('[data-field=to]').getByRole('textbox').click();
  const subject = page.locator('[data-field=subject]');
  await subject.getByRole('button', { name: 'Insert a value' }).click();
  await page.keyboard.press('Escape');
  await expect(subject.getByRole('textbox')).toBeFocused();
});

test('a click into the empty part of the box puts the cursor at the end', async ({ page }) => {
  const { field, stored } = await open(page, `Order ${id}`);
  await field.click({ position: { x: 200, y: 80 } });
  await page.keyboard.type(' is in');
  await stored(`Order ${id} is in`);
});

test('takes values that are typed or pasted as code, and says which don’t exist', async ({ page }) => {
  const { field, stored } = await open(page, 'About');
  await field.click();
  await page.keyboard.press('End');
  await page.keyboard.type(` ${id}: `);
  await page.keyboard.type('{{trigger.incre');
  await page.keyboard.press('Enter');
  await page.keyboard.type(' {{ order.increment_id | upcase }}!');
  await stored(`About ${id}: ${id} {{ order.increment_id | upcase }}!`);
  await page.getByText('Comment', { exact: true }).last().click();
  await expect(page.locator('.wfe-panel').getByText('“Increment id” isn’t known with this start and may stay empty. Try “Order number”.')).toBeVisible();
});

test('End stays in its line, also behind a value', async ({ page }) => {
  const { field, stored } = await open(page, `Number: ${id}\nTotal: 5\n\nPlease check\nand release it.`);
  await field.click({ position: { x: 24, y: 16 } });
  await page.keyboard.press('End');
  await page.keyboard.press('Enter');
  await page.keyboard.type('Products:');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('End');
  await page.keyboard.type('!');
  await stored(`Number: ${id}\nProducts:\nTotal: 5!\n\nPlease check\nand release it.`);
});

test('Ctrl+A and Backspace empty the text, not the page', async ({ page }) => {
  const { field, stored } = await open(page, `${id}\n${id}`);
  await field.click({ position: { x: 250, y: 70 } });
  await page.keyboard.press('Control+a');
  await page.keyboard.type('New');
  await stored('New');
});

test('a list can be lines, a table or just a number', async ({ page }) => {
  const { field, stored } = await open(page, 'Products:');
  await field.click();
  await page.keyboard.press('Enter');
  await page.getByRole('button', { name: 'Insert a value' }).click();
  await page.keyboard.type('products');
  await page.keyboard.press('Enter');
  const formats = page.getByRole('dialog', { name: 'How it’s shown' });
  await expect(formats.getByRole('radio', { name: 'One per line' })).toBeChecked();
  await formats.getByText('Table', { exact: true }).click();

  // The columns are picked from a list that opens in front of this one
  await formats.getByRole('button', { name: 'Remove Quantity' }).click();
  await formats.getByRole('button', { name: 'Add column' }).click();
  await page.keyboard.type('price');
  await page.keyboard.press('Enter');
  await expect(formats.getByRole('listitem')).toHaveText(['Name', 'Price']);
  await stored('Products:\n{{ trigger.items | table: "name: Name, price: Price" }}');

  // And back in the text, right behind the value
  await page.keyboard.press('Escape');
  await page.keyboard.press('Enter');
  await page.keyboard.type('Thanks');
  await stored('Products:\n{{ trigger.items | table: "name: Name, price: Price" }}\nThanks');

  await field.getByText('Ordered products').click();
  await formats.getByText('Only how many there are').click();
  await expect(field).toContainText('Ordered products · how many');
  await page.keyboard.press('Escape');
  await expect(formats).toHaveCount(0);
  await stored('Products:\n{{ trigger.items | size }}\nThanks');
});

test('the columns of a table are moved with the mouse and the keyboard, and get other headings', async ({ page }) => {
  const { field, stored } = await open(page, '{{ trigger.items | table: "name: Name, qty: Quantity, price: Price" }}');
  const table = (columns: string): Promise<void> => stored(`{{ trigger.items | table: "${columns}" }}`);
  await field.getByText('Ordered products').click();
  const formats = page.getByRole('dialog', { name: 'How it’s shown' });
  const column = (name: string): Locator => formats.getByRole('button', { name, exact: true });

  const [from, to] = [await column('Price').boundingBox(), await column('Name').boundingBox()] as Array<{ x: number; y: number; height: number }>;
  await page.mouse.move(from.x + 5, from.y + from.height / 2);
  await page.mouse.down();
  await page.mouse.move(to.x + 3, to.y + to.height / 2, { steps: 12 });
  await page.mouse.up();
  await table('price: Price, name: Name, qty: Quantity');

  await column('Quantity').focus();
  await page.keyboard.press('Alt+ArrowLeft');
  await page.keyboard.press('Alt+ArrowLeft');
  await table('qty: Quantity, price: Price, name: Name');
  await expect(column('Quantity')).toBeFocused();

  await page.keyboard.press('Enter');
  await page.keyboard.type('How many, please');
  await page.keyboard.press('Enter');
  await table('qty: How many please, price: Price, name: Name');
  await expect(column('How many please')).toBeFocused();
});

test('what texts usually need comes first, and what steps before found last', async ({ page }) => {
  const own = { group: 'Order', common: true, type: 'text', sample: null };
  const { field } = await open(page, '', [{ ...own, path: 'trigger.weight', label: 'Weight' }, { ...own, path: 'trigger.customer_firstname', label: 'First name', often: true }]);
  await field.click();
  await page.getByRole('button', { name: 'Insert a value' }).click();
  const menu = page.getByRole('dialog', { name: 'Insert a value' });
  await expect(menu.getByRole('option').first()).toHaveText('First name');
  await expect(menu.getByRole('group').first()).toHaveAccessibleName('Often used');
  // The list is as high as what is in it, and the search stays where it is
  const before = await menu.boundingBox();
  await page.keyboard.type('weight');
  await expect(menu.getByRole('option')).toHaveCount(1);
  const after = await menu.boundingBox();
  expect([after?.y, Number(after?.height) < 130]).toEqual([before?.y, true]);
});

test('a link is inserted as a button, and asks for its text', async ({ page }) => {
  const { field, stored } = await open(page, 'Hi', [{ path: 'trigger.cart_url', label: 'Link to the cart', group: 'Order', common: true, type: 'text', kind: 'link', format: 'button: "Open my cart"', sample: 'https://shop.test/cart' }]);
  await field.click();
  await page.keyboard.press('End');
  await page.keyboard.press('Enter');
  await page.getByRole('button', { name: 'Insert a value' }).click();
  await page.keyboard.type('link');
  await page.keyboard.press('Enter');
  await stored('Hi\n{{ trigger.cart_url | button: "Open my cart" }}');
  await page.getByLabel('Text on the button').fill('Back to my cart');
  await stored('Hi\n{{ trigger.cart_url | button: "Back to my cart" }}');
});

test('a value starts as it is and changes to what somebody picks', async ({ page }) => {
  const { field, stored } = await open(page, '{{ trigger.shipping_country }}');
  await field.getByText('Shipping country').click();
  const formats = page.getByRole('dialog', { name: 'How it’s shown' });
  await expect(formats.getByRole('radio', { name: 'As it is' })).toBeChecked();
  await formats.getByText('Small letters').click();
  await expect(formats.getByRole('radio', { name: 'Small letters' })).toBeChecked();
  await stored('{{ trigger.shipping_country | downcase }}');
});

const texts = [
  ['with a value in the last line', `Hey ${id},\n\nyour order: ${id}`],
  ['with nothing but a value in the last line', `These are running out:\n${id}`],
  ['with only a value', id],
];
for (const [name, text] of texts) {
  test(`wherever somebody clicks, the typing arrives, ${name}`, async ({ page }) => {
    const { field } = await open(page, text);
    const box = page.locator('.wfe-panel .wfe-tokens');
    const lost: string[] = [];
    for (const [x, y] of [[300, 16], [300, 60], [180, 60], [120, 90], [350, 100], [10, 90], [340, 6], [250, 118], [355, 125], [2, 60]]) {
      const before = await field.innerText();
      await box.click({ position: { x, y } });
      await page.keyboard.type('x');
      if ((await field.innerText()) === before) {
        lost.push(`${x},${y}`);
      }
      await page.locator('.wfe-panel h2').click();
    }
    expect(lost).toEqual([]);
  });
}

for (const seed of [6, 15, 22]) {
  test(`any keys in any order do what they say, next to values, too (${seed})`, async ({ page }) => {
    const { field } = await open(page, '');
    await field.click();
    // Wide enough for every line, so that End and Home are easy to foresee
    await page.addStyleTag({ content: '.wfe-panel { max-width: none !important; width: 1150px !important } .wfe-chip { font-size: 5px !important; padding: 0 !important }' });
    let state = seed * 7919;
    const random = (n: number): number => (state = (state * 1103515245 + 12345) & 0x7fffffff) % 9973 % n;
    /** Letters, line breaks and # for a value, and where the cursor has to be. */
    let text = '';
    let at = 0;
    const put = (added: string): void => {
      text = text.slice(0, at) + added + text.slice(at);
      at += added.length;
    };
    /** Where the value ends that was picked last: words next to it get a space. */
    let picked = -1;
    const isWord = (letter = ''): boolean => /[a-z#]/.test(letter);
    const keys: Record<string, () => void> = {
      Enter: () => put('\n'),
      Backspace: () => at > 0 && ((text = text.slice(0, at - 1) + text.slice(at)), (at -= 1)),
      Delete: () => (text = text.slice(0, at) + text.slice(at + 1)),
      ArrowLeft: () => (at = Math.max(0, at - 1)),
      ArrowRight: () => (at = Math.min(text.length, at + 1)),
      Home: () => (at = text.slice(0, at).lastIndexOf('\n') + 1),
      End: () => (at = (text.indexOf('\n', at) + text.length + 1) % (text.length + 1)),
    };
    const pressed: string[] = [];
    for (let i = 0; i < 60; i++) {
      const kind = random(12);
      const key = Object.keys(keys)[kind];
      if (kind < 7) {
        await page.keyboard.press(key);
        keys[key]();
        picked = ['Backspace', 'Delete', 'Enter'].includes(key) ? -1 : picked;
      } else if (kind < 10) {
        await page.keyboard.type('ab');
        put(at === picked ? ' ab' : 'ab');
        picked = -1;
      } else {
        await page.keyboard.type('{{number');
        await page.keyboard.press('Enter');
        const after = isWord(text[at]) ? ' ' : '';
        put(`${isWord(text[at - 1]) ? ' ' : ''}#${after}`);
        at -= after.length;
        picked = at;
      }
      pressed.push(key ?? (kind < 10 ? 'ab' : '{{'));
      const shown = (await field.evaluate((e) => [...e.childNodes].map((n) => (n instanceof HTMLElement ? (n.dataset.raw ? '#' : '') : n.textContent)).join('')));
      expect(shown, pressed.slice(-8).join(' ')).toBe(text);
    }
  });
}

test('Ctrl+Z takes back a value like a word, and Ctrl+Y brings it back', async ({ page }) => {
  const { field, stored } = await open(page, `Hi ${id}`);
  await field.click();
  await page.keyboard.press('Control+End');
  await page.keyboard.type(', about {{number');
  await page.keyboard.press('Enter');
  await stored(`Hi ${id}, about ${id}`);
  await page.waitForTimeout(400);
  await page.keyboard.type('!');
  await page.keyboard.press('Control+z');
  await page.keyboard.press('Control+z');
  await stored(`Hi ${id}`);
  await page.keyboard.press('Control+y');
  await page.keyboard.type('?');
  await stored(`Hi ${id}, about ${id}?`);
});

test('the line somebody writes in stays in sight', async ({ page }) => {
  const { field } = await open(page, Array(40).fill('Line').join('\n'));
  await field.click();
  await page.keyboard.press('Control+End');
  await page.keyboard.press('Enter');
  await page.keyboard.type('{{number');
  await page.keyboard.press('Enter');
  const [box, last] = [await field.boundingBox(), await field.getByText('Order number').boundingBox()];
  expect((last?.y ?? 0) + (last?.height ?? 0)).toBeLessThanOrEqual((box?.y ?? 0) + (box?.height ?? 0));
});
