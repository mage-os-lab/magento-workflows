/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test, type Locator } from '@playwright/test';
import { check, comment, config, EditorPage, hold } from './page';

/** The workflow as a picture: mouse, keyboard and layout. */

test.describe.configure({ mode: 'parallel' });
test.use({ permissions: ['clipboard-read', 'clipboard-write'] });

let editor: EditorPage;
const errors: string[] = [];

test.beforeEach(({ page }) => {
  errors.length = 0;
  page.on('pageerror', (e) => errors.push(String(e)));
  page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
  editor = new EditorPage(page);
});

test.afterEach(() => expect(errors).toEqual([]));

const chain = { s1: comment('one', 's2'), s2: hold('s3'), s3: comment('three', 's4'), s4: comment('four') };

test('a summary near the wrap point fits its card at the same line breaks used to measure it', async () => {
  const text = 'Please prepare this order for pickup.';
  await editor.openSteps({ s1: comment(text) });
  const result = await editor.card(text).evaluate((card) => {
    const summary = card.querySelector('.wfe-card__text')!;
    const room = document.createElement('div');
    room.className = 'wfe wfe-measure';
    const copy = summary.cloneNode(true) as HTMLElement;
    copy.style.width = getComputedStyle(summary).width;
    room.append(copy);
    document.body.append(room);
    const rendering = getComputedStyle(copy).textRendering;
    const height = copy.offsetHeight;
    room.remove();
    return {
      visible: getComputedStyle(summary).textRendering,
      measured: rendering,
      height,
      actual: summary.clientHeight,
      fits: summary.getBoundingClientRect().bottom < card.getBoundingClientRect().bottom,
    };
  });
  expect(result.measured).toBe(result.visible);
  expect(result.height).toBe(result.actual);
  expect(result.fits).toBe(true);
});

test('clipboard commands follow the keyboard even if a browser targets an old selection', async () => {
  await editor.openSteps(chain);
  const card = editor.card('Hold Order');
  await card.click();
  const result = await card.evaluate((element) => {
    const text = document.createElement('textarea');
    document.body.append(text);
    const copy = (target: Element) => {
      const data = new DataTransfer();
      target.dispatchEvent(new ClipboardEvent('copy', { clipboardData: data, bubbles: true, cancelable: true }));
      return data.getData('text/plain');
    };
    const fromCard = copy(text);
    text.focus();
    const fromText = copy(element);
    text.remove();
    return { fromCard, fromText };
  });
  expect(result.fromCard).toContain('order.hold');
  expect(result.fromText).toBe('');
});

test('the browser leaves dragging a card to the canvas', async () => {
  await editor.openSteps(chain);
  const nativeDrag = await editor.card('Hold Order').evaluate((element) =>
    element.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true })),
  );
  expect(nativeDrag).toBe(false);
});

test('cut takes out exactly what paste brings back', async ({ page }) => {
  await editor.openSteps(chain);
  const notice = page.locator('.wfe-notice');
  await editor.card('Hold Order').click();
  await page.keyboard.press('Control+x');
  await expect(notice).toContainText('Step cut.');
  expect(await editor.lines()).toEqual(['^>s1', 's1>s3', 's3>s4']);
  await editor.card('four').click();
  await page.keyboard.press('Control+v');
  await expect(notice).toContainText('Step pasted after “Add Order Comment”.');
  expect(await editor.titles()).toEqual(['Order Created', 'Add Order Comment', 'Add Order Comment', 'Add Order Comment', 'Hold Order']);
});

test('several steps are pasted behind the last one', async ({ page }) => {
  await editor.openSteps({ s1: check('s2', 's3'), s2: comment('yes'), s3: comment('other', 's4'), s4: hold('s5'), s5: comment('end') });
  await editor.card('other').click();
  await editor.card('Hold Order').click({ modifiers: ['Shift'] });
  await page.keyboard.press('Control+c');
  await expect(page.locator('.wfe-notice')).toContainText('2 steps copied.');
  await page.keyboard.press('Control+v');
  await expect(page.locator('.wfe-notice')).toContainText('2 steps pasted after “Hold Order”.');
  expect(await editor.lines()).toEqual(['^>s1', 's1.on_true>s2', 's1.on_false>s3', 's3>s4', 's4>s6', 's6>s7', 's7>s5']);
});

test('a message to undo disappears with the next change', async ({ page }) => {
  await editor.openSteps(chain);
  const undo = page.locator('.wfe-notice').getByRole('button', { name: 'Undo' });
  await editor.card('Hold Order').click();
  await page.keyboard.press('Delete');
  await expect(undo).toBeVisible();
  await page.keyboard.press('Control+z');
  await expect(undo).toHaveCount(0);
  await expect(editor.card('Hold Order')).toBeVisible();
});

test('a pasted step has the keyboard, and the one above it once that is undone', async ({ page }) => {
  await editor.openSteps(chain);
  await editor.card('Hold Order').click();
  await page.keyboard.press('Control+c');
  await editor.card('three').click();
  await page.locator('.wfe-panel').getByRole('button', { name: 'Close' }).click();
  await page.keyboard.press('Control+v');
  await expect(page.locator('.wfe-card.is-selected')).toHaveText(/Hold Order/);
  await expect(page.locator('.wfe-card.is-selected')).toBeFocused();
  await page.keyboard.press('Control+z');
  await expect(editor.card('Hold Order')).toHaveCount(1);
  await expect(editor.card('three')).toBeFocused();
});

test('a double click adds, copies and deletes one step', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 1100 });
  await editor.openSteps(chain);
  const cards = page.locator('.wfe-card');
  const undo = async (count: number): Promise<void> => {
    await page.waitForTimeout(300);
    await expect(cards).toHaveCount(count);
    await page.keyboard.press('Escape');
    await page.keyboard.press('Control+z');
    await expect(cards).toHaveCount(5);
  };
  await page.locator('.wfe-library').getByRole('button', { name: 'Hold Order' }).dblclick();
  await undo(6);
  await page.getByRole('button', { name: 'Add a step in between' }).first().dblclick();
  await page.keyboard.type('hold');
  await page.getByRole('option', { name: 'Hold Order' }).dblclick();
  await expect(page.locator('.wfe-panel')).toBeVisible();
  await undo(6);
  await editor.card('Hold Order').hover();
  await page.getByRole('button', { name: 'Duplicate: Hold Order' }).dblclick();
  await undo(6);
  await editor.card('one').hover();
  await page.getByRole('button', { name: 'Delete: Add Order Comment' }).dblclick();
  await undo(4);
});

test('deleting several steps asks before whole paths go with them', async ({ page }) => {
  await editor.openSteps({ s1: comment('one', 's2'), s2: check('s3', 's4'), s3: comment('yes'), s4: hold() });
  await editor.card('one').click();
  await editor.card('Check a condition').click({ modifiers: ['Shift'] });
  await page.keyboard.press('Delete');
  const choice = page.getByRole('menuitem', { name: 'Delete 4 steps' });
  await expect(choice).toBeFocused();
  await expect(page.locator('.wfe-card.is-selected')).toHaveCount(4);
  await page.keyboard.press('Escape');
  await expect(page.locator('.wfe-card')).toHaveCount(5);
  await page.keyboard.press('Delete');
  await expect(page.locator('.wfe-notice')).toContainText('4 steps deleted.');
});

test('a click in the list asks where, unless there is only one end', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 1000 });
  await editor.openSteps({ s1: check('s2', 's3'), s2: loop('s4'), s3: hold(), s4: comment('inside') });
  const list = page.locator('.wfe-library');
  const choice = page.locator('.wfe-choice');
  await list.getByRole('button', { name: 'Wait for some time' }).click();
  await expect(choice).toContainText('Where should “Wait for some time” go?');
  await expect(page.locator('.wfe-card')).toHaveCount(5);
  // The loop says no, wherever it's clicked
  const frame = (await page.locator('.wfe-loop').boundingBox())!;
  await page.mouse.click(frame.x + 20, frame.y + frame.height - 10);
  await expect(choice).toContainText('Waiting steps aren’t possible inside a loop.');
  await page.locator('[data-wf-point="s3|next"]').click();
  await expect(choice).toHaveCount(0);
  await expect(page.locator('body')).not.toHaveClass(/wfe-places/);
  expect((await editor.lines()).filter((line) => line.startsWith('s3'))).toEqual(['s3>s5']);

  // Arrows and Enter, or Escape
  await list.getByRole('button', { name: 'Hold Order' }).click();
  await page.keyboard.press('Escape');
  await expect(choice).toHaveCount(0);
  await expect(page.locator('.wfe-card')).toHaveCount(6);
  await list.getByRole('button', { name: 'Hold Order' }).click();
  await expect(page.locator('.is-near')).toHaveAttribute('data-wf-point', 's5|next');
  await page.keyboard.press('ArrowLeft');
  await expect(page.locator('.is-near')).toHaveAttribute('data-wf-point', 's4|next');
  await page.keyboard.press('ArrowUp');
  await expect(page.locator('.is-near')).toHaveAttribute('data-wf-point', 's2|body');
  await page.keyboard.press('Enter');
  expect((await editor.lines()).filter((line) => line.startsWith('s2'))).toEqual(['s2.body>s6']);
  expect((await editor.lines()).filter((line) => line.startsWith('s6'))).toEqual(['s6>s4']);
});

test('copied steps without a place ask for one, and say where they don’t fit', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 1000 });
  await editor.openSteps({ s1: check('s2', 's3'), s2: loop('s4'), s3: wait(), s4: comment('inside') });
  await editor.card('Wait 1 hour').click();
  await page.keyboard.press('Control+c');
  await page.keyboard.press('Escape');
  await page.keyboard.press('Escape');
  await expect(page.locator('.is-selected')).toHaveCount(0);
  await page.keyboard.press('Control+v');
  await expect(page.locator('.wfe-choice')).toContainText('Where should “Wait 1 hour” go?');
  await page.locator('[data-wf-point="s1|on_true"] button').click();
  await expect(page.locator('.wfe-notice')).toContainText('Step pasted on the path “Yes” of “Check a condition”.');
  expect((await editor.lines())[1]).toBe('s1.on_true>s5');

  const inside = page.locator('[data-wf-point="s4|next"] .wfe-connect');
  await inside.click();
  await expect(page.getByRole('button', { name: 'Paste copied steps' })).toBeDisabled();
  await expect(page.getByRole('button', { name: 'Paste copied steps' })).toContainText('Waiting steps aren’t possible inside a loop.');
  await page.keyboard.press('Escape');
  await inside.click({ button: 'right' });
  await expect(page.getByRole('menuitem', { name: 'Paste here' })).toBeDisabled();
  await page.keyboard.press('Escape');
  await inside.focus();
  await page.keyboard.press('Control+v');
  await expect(page.locator('.wfe-notice')).toHaveText('The copied steps don’t fit here. Waiting steps aren’t possible inside a loop.');
});

test('a click in the list fills an empty loop first', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 900 });
  await editor.openSteps(chain);
  const list = page.locator('.wfe-library');
  await editor.card('four').click();
  await list.getByRole('button', { name: 'Repeat for each item' }).click();
  await list.getByRole('button', { name: 'Hold Order' }).click();
  await page.keyboard.press('Enter');
  expect(await editor.lines()).toEqual(['^>s1', 's1>s2', 's2>s3', 's3>s4', 's4>s5', 's5.body>s6']);
  // A loop can't wait
  await editor.card('For each item').click();
  await list.getByRole('button', { name: 'Wait for some time' }).click();
  expect((await editor.lines()).slice(-2)).toEqual(['s5>s7', 's5.body>s6']);
});

test('own names travel with their steps', async ({ page }) => {
  await editor.openSteps(chain);
  await editor.card('Hold Order').click();
  await page.getByRole('button', { name: 'Add own name or remark' }).click();
  await expect(page.getByRole('textbox', { name: 'Own name for this step' })).toBeFocused();
  await page.keyboard.type('Wait for the boss');
  await editor.card('Wait for the boss').click();
  await page.keyboard.press('Control+x');
  await editor.card('one').click();
  await page.keyboard.press('Control+v');
  await expect(editor.card('Wait for the boss')).toBeVisible();
});

test('a step dropped beside every "+" flies back', async ({ page }) => {
  await editor.openSteps(chain);
  await page.getByRole('button', { name: 'Hide list' }).click();
  const before = await editor.card('Hold Order').boundingBox();
  await editor.dragTo(editor.card('Hold Order'), { x: 1150, y: 600 });
  await expect(page.locator('.wfe-ghost')).toHaveCount(1);
  await page.mouse.up();
  await expect(page.locator('.wfe-ghost')).toHaveCount(0);
  expect(await editor.card('Hold Order').boundingBox()).toEqual(before);
  await expect(page.locator('.wfe-panel')).toHaveCount(0);
  expect(await editor.titles()).toEqual(['Order Created', 'Add Order Comment', 'Hold Order', 'Add Order Comment', 'Add Order Comment']);
  await expect(page.getByRole('button', { name: 'Undo' })).toBeDisabled();
});

test('a step let go over the list or the form isn’t added', async ({ page }) => {
  await page.setViewportSize({ width: 1500, height: 720 });
  await editor.openSteps({ s1: check('s2', 's3'), s2: comment('yes'), s3: hold() });
  const entry = page.locator('.wfe-library').getByRole('button', { name: 'Hold Order' });
  await editor.card('yes').click();
  await page.waitForTimeout(300);
  const hidden = (await page.locator('.wfe-add').last().boundingBox())!;
  const panel = (await page.locator('.wfe-panel').boundingBox())!;
  await editor.dragTo(entry, { x: Math.max(hidden.x, panel.x) + 20, y: hidden.y + 10 });
  await expect(page.locator('.is-near')).toHaveCount(0);
  await page.mouse.up();
  await editor.dragTo(entry, { x: 255, y: 500 });
  await page.mouse.up();
  await expect(page.locator('.wfe-card')).toHaveCount(4);
});

const wait = (next: string | null = null): object => ({ type: 'delay', config: { duration: 'PT1H' }, next });
const loop = (body: string | null, next: string | null = null): object => ({ type: 'foreach', list: 'trigger.items', body, next });

test('the picker adds one inner loop and explains the two-level limit on a third', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 980 });
  await editor.openSteps({ s1: loop(null) });
  await page.locator('[data-wf-card="s1"]').click();
  const repeat = page.locator('.wfe-library').getByRole('button', { name: 'Repeat for each item' });
  await repeat.click();
  await page.keyboard.press('Enter');
  await expect(page.locator('[data-wf-loop="s2"]')).toContainText('For each inner item');
  await expect(page.getByRole('switch', { name: /Stop if the list is too long/ })).toHaveCount(0);
  await expect(page.locator('.wfe-hint').filter({ hasText: 'Outer item' })).toBeVisible();
  expect(await editor.lines()).toEqual(['^>s1', 's1.body>s2']);
  const target = page.locator('[data-wf-point="s2|body"]');
  const box = (await target.boundingBox())!;
  await editor.dragTo(repeat, { x: box.x + box.width / 2, y: box.y + box.height / 2 });
  await expect(page.locator('.wfe-ghost')).toContainText('Only two levels of loops are allowed.');
  await page.mouse.up();
  expect(await editor.lines()).toEqual(['^>s1', 's1.body>s2']);
});

test('a loop that can’t take a step says why, and the step lands nowhere', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 1000 });
  await editor.openSteps({ s1: check('s2', 's4'), s2: loop('s3'), s3: comment('inside'), s4: wait() });
  const frame = page.locator('.wfe-loop');
  const middle = async (locator: Locator): Promise<{ x: number; y: number }> => {
    const box = (await locator.boundingBox())!;
    return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
  };
  const inside = await middle(page.locator('[data-wf-point="s3|next"]'));
  for (const from of [editor.card('Wait 1 hour'), page.locator('.wfe-library').getByRole('button', { name: 'Wait for some time' })]) {
    await editor.dragTo(from, inside);
    await expect(frame).toHaveAttribute('data-refuses', 'Waiting steps aren’t possible inside a loop.');
    await expect(page.locator('.wfe-ghost')).toContainText('Waiting steps aren’t possible inside a loop.');
    await expect(page.locator('.is-near')).toHaveCount(0);
    // At the edge, too: the "+" behind the loop is another place
    const box = (await frame.boundingBox())!;
    await page.mouse.move(inside.x, box.y + box.height - 4, { steps: 3 });
    await expect(page.locator('.is-near')).toHaveCount(0);
    await page.mouse.up();
    await page.waitForTimeout(300);
    await expect(page.locator('.wfe-card')).toHaveCount(5);
    await expect(frame).not.toHaveAttribute('data-refuses');
    await expect(page.locator('.is-refused, .is-gone, .is-lifted, .wfe-ghost, body.wfe-places')).toHaveCount(0);
  }
  await expect(page.getByRole('button', { name: 'Undo' })).toBeDisabled();
  // What fits lands in the loop
  await editor.dragTo(page.locator('.wfe-library').getByRole('button', { name: 'Hold Order' }), inside);
  await expect(frame).not.toHaveAttribute('data-refuses');
  await expect(page.locator('[data-wf-point="s3|next"]')).toHaveClass(/is-near/);
  await page.mouse.up();
  expect(await editor.lines()).toContain('s3>s5');
});

test('the keyboard says why a step went past a loop', async ({ page }) => {
  await editor.openSteps({ s1: wait('s2'), s2: loop('s3'), s3: comment('inside') });
  await editor.card('Wait 1 hour').focus();
  await page.keyboard.press('ArrowUp');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Alt+ArrowDown');
  await expect(page.locator('.wfe-notice')).toHaveText('Waiting steps aren’t possible inside a loop.');
  expect(await editor.lines()).toEqual(['^>s2', 's2>s1', 's2.body>s3']);
});

test('a step from the list lands on a “+” close by, or nowhere', async ({ page }) => {
  await editor.openSteps(chain);
  const entry = page.locator('.wfe-library').getByRole('button', { name: 'Hold Order' });
  const plus = (await page.locator('[data-wf-point="s1|next"]').boundingBox())!;
  const ghost = page.locator('.wfe-ghost');
  await editor.dragTo(entry, { x: plus.x + 230, y: plus.y + 10 });
  await expect(ghost).toContainText('Let go here to cancel');
  await expect(page.locator('.is-near')).toHaveCount(0);
  await page.mouse.up();
  await expect(ghost).toHaveCount(0);
  await expect(page.locator('.wfe-card')).toHaveCount(5);
  await editor.dragTo(entry, { x: plus.x + 90, y: plus.y + 20 });
  // The target can be seen through it
  await expect(ghost).toHaveClass(/is-landing/);
  await expect(ghost).not.toContainText('cancel');
  await page.mouse.up();
  await expect(page.locator('.wfe-card')).toHaveCount(6);
});

test('Escape puts a dragged step back', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await editor.openSteps(chain);
  const target = await page.getByRole('button', { name: 'Add a step here' }).boundingBox();
  await editor.dragTo(editor.card('Hold Order'), { x: target!.x + 10, y: target!.y + 10 });
  await expect(page.locator('.is-near')).toHaveCount(1);
  await page.keyboard.press('Escape');
  await expect(page.locator('.is-near, .wfe-dragging, .wfe-ghost')).toHaveCount(0);
  await page.mouse.up();
  await expect(page.locator('.wfe-panel')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Undo' })).toBeDisabled();
});

test('selected steps move together, and a check takes its paths along', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await editor.openSteps({ s1: comment('first', 's2'), s2: hold('s3'), s3: check('s4', 's5'), s4: comment('yes'), s5: comment('other') });
  await editor.card('first').click();
  await editor.card('Hold Order').click({ modifiers: ['Shift'] });
  const end = await page.getByRole('button', { name: 'Add a step here' }).last().boundingBox();
  await editor.dragTo(editor.card('first'), { x: end!.x + 18, y: end!.y + 18 });
  await expect(page.locator('.wfe-ghost b')).toHaveText('2 steps');
  await page.mouse.up();
  expect(await editor.lines()).toEqual(['^>s3', 's1>s2', 's3.on_true>s4', 's3.on_false>s5', 's5>s1']);

  const start = await page.getByRole('button', { name: 'Add a step in between' }).last().boundingBox();
  await editor.dragTo(editor.card('Check a condition'), { x: start!.x + 10, y: start!.y + 10 });
  await expect(page.locator('.wfe-ghost b')).toHaveText('5 steps');
  await page.keyboard.press('Escape');
  await page.mouse.up();
});

test('a step that was dragged is the selected one', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await editor.openSteps(chain);
  await editor.card('one').click();
  await editor.drag(editor.card('Hold Order'), page.getByRole('button', { name: 'Add a step here' }));
  await expect(page.locator('.wfe-card.is-selected')).toHaveText(/Hold Order/);
  await expect(page.locator('.wfe-panel h2')).toHaveText('Hold Order');
  await page.keyboard.press('Delete');
  expect(await editor.titles()).toEqual(['Order Created', 'Add Order Comment', 'Add Order Comment', 'Add Order Comment']);
});

test('pasted steps come into sight, not under a button or message', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 700 });
  await editor.openSteps(chain);
  await editor.card('one').click();
  await page.keyboard.press('Control+a');
  await page.keyboard.press('Control+c');
  await page.keyboard.press('Control+v');
  await page.waitForTimeout(400);
  const first = page.locator('.wfe-card.is-selected').first();
  // As many of them as there's room for
  expect((await first.boundingBox())!.y).toBeLessThan(120);
  await page.keyboard.press('Control+z');
  await editor.card('four').click();
  await page.keyboard.press('Control+v');
  await page.waitForTimeout(400);
  const [card, notice] = [await first.boundingBox(), await page.locator('.wfe-notice p').boundingBox()];
  expect(card!.y + card!.height).toBeLessThan(notice!.y);
});

test('a "+" dragged to a step connects it, wherever it is dropped on the card', async ({ page }) => {
  await editor.openSteps({ s1: check('s2', 's3'), s2: comment('yes'), s3: hold('s4'), s4: comment('end') });
  const from = page.locator('.wfe-add[data-wf-point="s2|next"] .wfe-connect');
  const target = (await editor.card('Hold Order').boundingBox())!;
  await editor.dragTo(from, { x: target.x + target.width - 5, y: target.y + target.height - 5 });
  await expect(page.locator('.wfe-card.is-possible')).toHaveText([/Hold Order/, /end/]);
  await page.mouse.up();
  await expect(page.locator('.is-possible, .is-connecting')).toHaveCount(0);
  await expect(page.locator('.wfe-card.is-selected')).toHaveText(/Hold Order/);
  await expect(editor.card('Hold Order')).toBeInViewport({ ratio: 0.99 });
  expect(await editor.lines()).toEqual(['^>s1', 's1.on_true>s2', 's1.on_false>s3', 's2>s3', 's3>s4']);
});

test('a "+" dragged to an empty place opens the menu there', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await editor.openSteps(chain);
  const list = (await page.locator('.wfe-library').boundingBox())!;
  const x = (list.x + list.width + (await editor.card('Hold Order').boundingBox())!.x) / 2;
  await editor.dragTo(page.getByRole('button', { name: 'Add a step here' }), { x, y: 420 });
  await page.mouse.up();
  await page.waitForTimeout(200);
  const menu = (await page.getByRole('dialog', { name: 'Add a step' }).boundingBox())!;
  expect(Math.min(Math.abs(menu.x - x), Math.abs(menu.x + menu.width - x))).toBeLessThan(40);
  await page.keyboard.type('hold');
  await page.keyboard.press('Enter');
  expect(await editor.titles()).toHaveLength(6);
});

test('Shift and the mouse take the keyboard along', async ({ page }) => {
  await editor.openSteps(chain);
  await editor.card('one').focus();
  await page.keyboard.press('ArrowDown');
  await editor.card('three').click({ modifiers: ['Shift'] });
  await expect(editor.card('three')).toBeFocused();
  // Looks chosen like the other one
  await expect(editor.card('three')).toHaveCSS('box-shadow', /0px 0px 0px 2px/);
  await page.keyboard.down('Shift');
  await page.mouse.move(400, 300);
  await page.mouse.down();
  await page.mouse.up();
  await page.keyboard.up('Shift');
  await expect(page.locator('.wfe-card:focus')).toHaveCount(0);
});

test('Shift and the mouse draw a frame around steps', async ({ page }) => {
  await editor.openSteps(chain);
  await page.getByRole('button', { name: 'Hide list' }).click();
  const [top, bottom] = [await editor.card('Hold Order').boundingBox(), await editor.card('three').boundingBox()];
  const view = await page.locator('.react-flow__viewport').getAttribute('style');
  await page.keyboard.down('Shift');
  await page.mouse.move(top!.x - 40, top!.y + 10);
  await page.mouse.down();
  await page.mouse.move(bottom!.x + 40, bottom!.y + 20, { steps: 8 });
  await expect(page.locator('.wfe-frame')).toBeVisible();
  await page.mouse.up();
  await page.keyboard.up('Shift');
  await expect(page.locator('.wfe-frame')).toHaveCount(0);
  await expect(page.locator('.wfe-card.is-selected .wfe-card__title')).toHaveText(['Hold Order', 'Add Order Comment']);
  expect(await page.locator('.react-flow__viewport').getAttribute('style')).toBe(view);
  await page.keyboard.press('Delete');
  expect(await editor.lines()).toEqual(['^>s1', 's1>s4']);
});

test('the flow stays still when the form opens and closes', async ({ page }) => {
  await editor.openSteps(chain);
  const view = (): Promise<string | null> => page.locator('.react-flow__viewport').getAttribute('style');
  const before = await view();
  await editor.card('Hold Order').click();
  await expect(page.locator('.wfe-panel')).toBeVisible();
  await page.waitForTimeout(300);
  expect(await view()).toBe(before);
  await page.locator('.wfe-panel').getByRole('button', { name: 'Close' }).click();
  await page.getByRole('button', { name: 'Hide list' }).click();
  await page.waitForTimeout(300);
  expect(await view()).toBe(before);
});

test('a short workflow leaves room for the form and recentres when the screen changes', async ({ page }) => {
  await page.setViewportSize({ width: 1352, height: 840 });
  await editor.openSteps({ s1: hold() });
  const card = editor.card('Hold Order');
  const centre = (): Promise<number> => card.evaluate((element) => {
    const rect = element.getBoundingClientRect();
    return rect.x + rect.width / 2;
  });
  const before = await centre();
  await card.click();
  const panel = page.locator('.wfe-panel');
  await expect(panel).toBeVisible();
  await page.waitForTimeout(300);
  expect(await centre()).toBeCloseTo(before);
  expect((await panel.boundingBox())!.x - before).toBeGreaterThan(240);
  await page.setViewportSize({ width: 390, height: 844 });
  await expect.poll(centre).toBeCloseTo(195, 0);
  await page.setViewportSize({ width: 1024, height: 840 });
  await expect.poll(centre).toBeCloseTo((1024 - 400) / 2, 0);
});

test('closing a step on a phone leaves the workflow visible when returning to a wide screen', async ({ page }) => {
  await page.setViewportSize({ width: 1352, height: 870 });
  await editor.openSteps({ s1: hold() });
  const action = editor.card('Hold Order');
  const panel = page.locator('.wfe-panel');
  const start = editor.card('Order Created');
  const list = page.locator('.wfe-library');
  const centre = async (): Promise<number> => {
    const box = (await action.boundingBox())!;
    return box.x + box.width / 2;
  };
  await expect(list).toBeVisible();
  await action.click();
  await expect(panel).toBeVisible();
  await page.setViewportSize({ width: 390, height: 774 });
  await panel.getByRole('button', { name: 'Close' }).click();
  await expect(list).toBeHidden();
  await action.click();
  await page.setViewportSize({ width: 320, height: 670 });
  await expect.poll(centre).toBeCloseTo(160, 0);
  await page.setViewportSize({ width: 1352, height: 870 });
  await expect.poll(centre).toBeCloseTo((1352 - 400) / 2, 0);
  const top = (await page.locator('.wfe-canvas').boundingBox())!.y;
  await expect.poll(async () => (await start.boundingBox())!.y).toBeGreaterThan(top + 16);
  await panel.getByRole('button', { name: 'Close' }).click();
  await expect(list).toBeVisible();
});

test('opening the step list on a phone preserves the desktop preference', async ({ page }) => {
  await page.setViewportSize({ width: 1352, height: 870 });
  await editor.openSteps({ s1: hold() });
  await page.getByRole('button', { name: 'Hide list' }).click();
  await page.setViewportSize({ width: 390, height: 774 });
  const left = async (): Promise<number> => (await editor.card('Hold Order').boundingBox())!.x;
  await expect.poll(left).toBeCloseTo((390 - 288) / 2, 0);
  await page.locator('.wfe-tools').getByRole('button', { name: 'Steps' }).click();
  await expect(page.locator('.wfe-library')).toBeVisible();
  await page.waitForTimeout(300);
  expect(await left()).toBeCloseTo((390 - 288) / 2, 0);
  await page.setViewportSize({ width: 1352, height: 870 });
  await expect(page.locator('.wfe-library')).toBeHidden();
  await expect(page.locator('.wfe-tools').getByRole('button', { name: 'Steps' })).toBeVisible();
  await expect.poll(left).toBeCloseTo((1352 - 288) / 2, 0);
});

test('resizing respects the merchant’s pan and zoom', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await editor.openSteps({ s1: hold() });
  await page.getByRole('button', { name: 'Zoom in' }).click();
  await expect(page.locator('.wfe-tools .is-zoom')).toHaveText('110%');
  await page.mouse.move(900, 300);
  const card = editor.card('Hold Order');
  const initial = (await card.boundingBox())!.x;
  await page.mouse.wheel(-90, 0);
  await expect.poll(async () => (await card.boundingBox())!.x).toBeGreaterThan(initial + 10);
  await page.waitForTimeout(300);
  const chosen = (await card.boundingBox())!;
  await page.setViewportSize({ width: 1550, height: 900 });
  await page.waitForTimeout(300);
  expect((await card.boundingBox())!.x).toBeCloseTo(chosen.x);
  await expect(page.locator('.wfe-tools .is-zoom')).toHaveText('110%');
});

test('returning to a long workflow keeps the selected step in view', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 774 });
  const steps = Object.fromEntries(Array.from({ length: 20 }, (_, i) => [`s${i + 1}`, comment(`Step ${i + 1}`, i < 19 ? `s${i + 2}` : null)]));
  await editor.openSteps(steps);
  await page.getByRole('button', { name: 'Find', exact: true }).click();
  await page.getByRole('textbox', { name: 'Find in this workflow' }).fill('Step 17');
  const found = editor.card('Step 17');
  await expect(found).toBeInViewport({ ratio: 0.99 });
  await page.keyboard.press('Escape');
  await found.click();
  await expect(page.locator('.wfe-panel')).toBeVisible();
  await page.setViewportSize({ width: 1352, height: 870 });
  await expect.poll(async () => (await found.boundingBox())!.x).toBeGreaterThan(200);
  await expect(found).toBeInViewport({ ratio: 0.99 });
  await expect(editor.card('Order Created')).not.toBeInViewport();
  await expect(page.locator('.wfe-tools .is-zoom')).toHaveText('90%');
});

test('a taller window preserves an intentional vertical pan', async ({ page }) => {
  await page.setViewportSize({ width: 1352, height: 810 });
  await editor.openSteps({ s1: hold() });
  const start = editor.card('Order Created');
  const top = async (): Promise<number> => (await start.boundingBox())!.y;
  const before = await top();
  await page.mouse.move(900, 300);
  await page.mouse.wheel(0, 90);
  await expect.poll(top).toBeLessThan(before - 10);
  await page.waitForTimeout(300);
  const chosen = await top();
  await page.setViewportSize({ width: 1352, height: 1030 });
  await page.waitForTimeout(300);
  expect(await top()).toBeCloseTo(chosen);
});

for (const width of [1024, 1180, 1280, 1440]) {
  test(`at ${width} px, nothing lies behind the list or a form`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 });
    await editor.openSteps({ s1: check('s2', 's3'), s2: comment('yes'), s3: hold() });
    const nothingHidden = async (): Promise<void> => {
      await page.waitForTimeout(350);
      const [cards, over] = await Promise.all(['.wfe-card, .wfe-label', '.wfe-library, .wfe-panel'].map((what) => page.locator(what).evaluateAll((all) => all.filter((e) => (e as HTMLElement).offsetParent !== null).map((e) => e.getBoundingClientRect().toJSON() as DOMRect))));
      for (const card of cards) {
        expect(card.right).toBeLessThanOrEqual(width);
        expect(over.filter((box) => card.left < box.right && card.right > box.left)).toEqual([]);
      }
    };
    await nothingHidden();
    await editor.card('Hold Order').click();
    await nothingHidden();
    await page.locator('.wfe-panel').getByRole('button', { name: 'Close' }).click();
    await nothingHidden();
    // On a tablet the list only comes when it's asked for
    const list = page.locator('.wfe-library');
    await expect(list).toHaveCount(width > 1180 ? 1 : 0);
    if (width <= 1180) {
      await page.locator('.wfe-tools').getByRole('button', { name: 'Steps' }).click();
      await nothingHidden();
      await list.getByRole('button', { name: 'Hold Order' }).click();
      await expect(list).toHaveCount(0);
    }
  });
}

test('the next “+” stays in sight while the text of a step grows', async ({ page }) => {
  await editor.openSteps({ s1: comment('one', 's2'), s2: comment('two', 's3'), s3: comment('three') });
  await editor.card('three').click();
  const plus = page.locator('[data-wf-point="s3|next"]');
  await page.locator('.wfe-panel [contenteditable]').click();
  await page.keyboard.press('Control+End');
  await page.keyboard.type(' and a lot more to say about this order, so that the card gets two more lines of text');
  await page.waitForTimeout(400);
  const [box, bar] = [(await plus.boundingBox())!, (await page.locator('.wfe-tools').boundingBox())!];
  expect(box.y + box.height).toBeLessThan(bar.y);
});

test('a click beside a menu closes only the menu', async ({ page }) => {
  await editor.openSteps(chain);
  await editor.card('one').click();
  const [panel, menus] = [page.locator('.wfe-panel'), page.locator('.wfe-popover')];
  await panel.getByRole('button', { name: 'Insert a value' }).click();
  await expect(menus).toHaveCount(1);
  await page.mouse.click(40, 600);
  await expect(menus).toHaveCount(0);
  await expect(panel).toContainText('Comment');
  await panel.getByRole('button', { name: 'Insert a value' }).click();
  await editor.card('Hold Order').click();
  await expect(menus).toHaveCount(0);
  await expect(panel).toContainText('Comment');
  await editor.card('Hold Order').click();
  await expect(panel.locator('h2')).toHaveText('Hold Order');
  await page.mouse.click(40, 600);
  await expect(panel).toHaveCount(0);
});

test('a menu opens next to what was clicked', async ({ page }) => {
  await page.setViewportSize({ width: 1366, height: 700 });
  await editor.openSteps({ s1: check('s2', 's3'), s2: comment('yes'), s3: hold() });
  const plus = (await page.locator('[data-wf-point="s1|on_true"] button').boundingBox())!;
  await page.locator('[data-wf-point="s1|on_true"] button').click();
  const steps = (await page.getByRole('dialog', { name: 'Add a step' }).boundingBox())!;
  // On the side where it hides less, and the "+" can still be seen
  expect(plus.x - (steps.x + steps.width)).toBeGreaterThan(0);
  expect(plus.x - (steps.x + steps.width)).toBeLessThan(30);
  await page.keyboard.press('Escape');
  await page.mouse.click(700, 640, { button: 'right' });
  const actions = (await page.getByRole('dialog', { name: 'Actions' }).boundingBox())!;
  expect(Math.abs(actions.x - 700)).toBeLessThan(5);
  expect(actions.y).toBeLessThan(640);
  expect(actions.y + actions.height).toBeGreaterThan(640);
});

test('a step under the form comes into sight', async ({ page }) => {
  await page.setViewportSize({ width: 1000, height: 700 });
  await editor.openSteps({ s1: check('s2', 's3'), s2: comment('yes'), s3: hold() });
  await editor.card('Hold Order').click({ position: { x: 10, y: 10 } });
  await page.waitForTimeout(300);
  const [card, panel] = [await editor.card('Hold Order').boundingBox(), await page.locator('.wfe-panel').boundingBox()];
  expect(card!.x + card!.width).toBeLessThan(panel!.x);
});

test('the way a test took isn’t hidden under its result', async ({ page }) => {
  await page.setViewportSize({ width: 1000, height: 700 });
  await editor.openSteps({ s1: comment('one', 's2'), s2: check('s3', 's4'), s3: comment('yes'), s4: hold() });
  await page.getByRole('button', { name: 'Show everything' }).click();
  await page.getByRole('button', { name: 'Test', exact: true }).click();
  await page.getByRole('button', { name: 'Run test' }).click();
  await expect(editor.card('one')).toHaveClass(/is-done/);
  await page.waitForTimeout(300);
  const [card, panel] = [(await editor.card('one').boundingBox())!, (await page.locator('.wfe-panel').boundingBox())!];
  expect(card.x + card.width).toBeLessThan(panel.x);
});

test('everything fits on the screen, whatever the size of the workflow', async ({ page }) => {
  const steps = Object.fromEntries(Array.from({ length: 40 }, (_, i) => [`s${i + 1}`, comment(`Step ${i + 1}`, i < 39 ? `s${i + 2}` : null)]));
  await editor.openSteps(steps);
  await expect(page.getByRole('button', { name: '90%' })).toBeVisible();
  await expect(editor.card('Order Created')).toBeInViewport({ ratio: 0.99 });
  await page.getByRole('button', { name: 'Show everything' }).click();
  await page.waitForTimeout(300);
  await expect(editor.card('Order Created')).toBeInViewport({ ratio: 0.99 });
  await expect(page.getByRole('button', { name: 'Add a step here' })).toBeInViewport({ ratio: 0.99 });
  // The buttons lie below it
  const [tools, last] = [await page.locator('.wfe-tools').boundingBox(), await page.getByRole('button', { name: 'Add a step here' }).boundingBox()];
  expect(last!.y + last!.height).toBeLessThan(tools!.y);
  await page.locator('.wfe-tools .is-zoom').click();
  await expect(page.locator('.wfe-tools .is-zoom')).toHaveText('100%');
});

test('the workflow can’t be pushed out of sight', async ({ page }) => {
  await editor.openSteps(chain);
  await page.mouse.move(900, 300);
  for (const [x, y] of [[-3000, -3000], [3000, 3000], [-3000, 3000], [3000, -3000]]) {
    for (let i = 0; i < 5; i++) {
      await page.mouse.wheel(x, y);
    }
    await page.waitForTimeout(500);
    const seen = await page.locator('.wfe-card').evaluateAll((cards) => cards.filter((c) => {
      const { left, right, top, bottom } = c.getBoundingClientRect();
      return right > 260 && left < innerWidth && bottom > 56 && top < innerHeight;
    }).length);
    expect(seen).toBeGreaterThan(0);
  }
});

test('something stays in sight when everything in it is cut', async ({ page }) => {
  await editor.openSteps(Object.fromEntries(Array.from({ length: 20 }, (_, i) => [`s${i + 1}`, comment(`Step ${i + 1}`, i < 19 ? `s${i + 2}` : null)])));
  await editor.card('Order Created').focus();
  await page.mouse.move(900, 300);
  await page.mouse.wheel(0, 1800);
  await expect(editor.card('Order Created')).not.toBeInViewport();
  await page.keyboard.press('Control+a');
  await page.keyboard.press('Control+x');
  await expect(page.locator('.wfe-card')).toHaveCount(1);
  await expect(editor.card('Order Created')).toBeInViewport({ ratio: 0.99 });
});

test('everything without a mouse: add, fill in, move, delete', async ({ page }) => {
  await editor.openSteps({ s1: check('s2', 's3'), s2: hold(), s3: comment('other') });
  // One stop for the whole flow, then the arrows
  await editor.card('Order Created').focus();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await expect(editor.card('Hold Order')).toBeFocused();
  await page.keyboard.press('+');
  await page.keyboard.type('comment');
  await page.keyboard.press('Enter');
  // The cursor is in the empty field
  await page.keyboard.type('Typed at once');
  await expect(editor.card('Typed at once')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(editor.card('Typed at once')).toBeFocused();
  await expect(page.locator('.wfe-panel')).toBeVisible();

  await page.keyboard.press('Alt+ArrowUp');
  expect((await editor.lines())[1]).toMatch(/^s1.on_true>s(?!2)/);
  await expect(editor.card('Typed at once')).toBeFocused();
  for (let i = 0; i < 3; i++) {
    await page.keyboard.press('Alt+ArrowDown');
  }
  expect(await editor.lines()).toEqual(expect.arrayContaining(['s1.on_true>s2', 's1.on_false>s3', expect.stringMatching(/^s3>/)]));
  await page.keyboard.press('Alt+ArrowDown');
  await expect(page.locator('.wfe-notice')).toHaveText('There’s no place further down.');

  await page.keyboard.press('Escape');
  await expect(page.locator('.wfe-panel')).toHaveCount(0);
  await page.keyboard.press('Enter');
  await expect(page.getByRole('textbox', { name: 'Comment' })).toBeFocused();
  await page.keyboard.press('Escape');
  await page.keyboard.press('Delete');
  await expect(editor.card('Typed at once')).toHaveCount(0);
  await expect(editor.card('other')).toBeFocused();
  await page.keyboard.press('ArrowDown');
  await expect(page.locator('.wfe-connect:focus')).toHaveCount(1);
  await page.keyboard.press('Enter');
  await expect(page.getByRole('combobox', { name: 'Add a step' })).toBeFocused();
});

test('a few Tabs lead through the whole page', async ({ page }) => {
  await editor.openSteps(chain);
  await editor.card('Hold Order').click();
  await editor.card('three').click();
  await page.keyboard.press('Tab');
  await expect(page.locator('.wfe-panel :focus')).toHaveCount(1);
  await page.keyboard.press('Shift+Tab');
  await expect(editor.card('three')).toBeFocused();
});

test('a right click offers what can be done, with the shortcuts', async ({ page }) => {
  await editor.openSteps({ s1: check('s2', 's3'), s2: hold(), s3: comment('other') });
  const menu = page.getByRole('menu', { name: 'Actions' });
  const pick = (name: string): Promise<void> => menu.getByRole('menuitem', { name }).click();

  await editor.card('Hold Order').click({ button: 'right' });
  await expect(menu).toContainText('Hold Order');
  await expect(menu.getByRole('menuitem')).toHaveText(['EditEnter', 'Add a step after this one+', 'CutCtrl+X', 'CopyCtrl+C', 'Paste after this stepCtrl+V', 'DuplicateCtrl+D', 'Move upAlt+↑', 'Move downAlt+↓', 'DeleteDel']);
  await expect(menu.getByRole('menuitem', { name: 'Paste after this step' })).toBeDisabled();
  await pick('Cut');
  expect(await editor.lines()).toEqual(['^>s1', 's1.on_false>s3']);

  // A plain click on a "+" is only about adding
  await page.locator('.wfe-between button').last().click();
  await expect(menu).toHaveCount(0);
  await expect(page.getByRole('combobox', { name: 'Add a step' })).toBeFocused();
  await page.keyboard.press('Escape');

  // On a "+", on the line and on the empty canvas
  await page.getByRole('button', { name: 'Add a step here' }).first().click({ button: 'right' });
  await pick('Paste here');
  expect((await editor.lines())[1]).toMatch(/^s1.on_true>s/);
  await page.waitForTimeout(300);
  const box = await editor.card('Check a condition').boundingBox();
  await page.mouse.click(box!.x + box!.width / 2 - 60, box!.y + box!.height + 18);
  await pick('Remove this connection');
  expect(await editor.lines()).toEqual(['^>s1', 's1.on_false>s3']);
  await page.keyboard.press('Control+z');

  await editor.card('Check a condition').click({ button: 'right' });
  await pick('Duplicate only this step');
  await page.keyboard.press('Enter');
  await expect(editor.card('Check a condition')).toHaveCount(2);
  await expect(editor.card('Hold Order')).toHaveCount(1);

  await page.mouse.click(1200, 600, { button: 'right' });
  await pick('Add a note here');
  await page.keyboard.type('Ask Jo');
  await page.mouse.click(1200, 100, { button: 'right' });
  await pick('Select all steps');
  await expect(page.locator('.wfe-card.is-selected')).toHaveCount(4);
  await page.keyboard.press('?');
  await expect(page.getByRole('dialog', { name: 'Keyboard shortcuts' })).toContainText('Move the step up or down');
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.locator('.wfe-card.is-selected')).toHaveCount(4);
});

test('the list of steps with the keyboard', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 900 });
  await editor.openSteps(chain);
  const search = page.getByRole('textbox', { name: 'Search new steps' });
  await search.fill('hold');
  await page.keyboard.press('Enter');
  await expect(editor.card('Hold Order')).toHaveCount(2);
  await expect(search).toHaveValue('');
  await search.focus();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await expect(page.locator('.wfe-library__list :focus')).toHaveText('Split into several paths');
  await page.keyboard.press('Tab');
  await expect(page.locator('.wfe-tools :focus')).toHaveCount(1);
});

test('Ctrl+F finds steps by name, own name and content', async ({ page }) => {
  const steps = Object.fromEntries(Array.from({ length: 30 }, (_, i) => [`s${i + 1}`, i % 10 === 4 ? hold(`s${i + 2}`) : comment(i === 25 ? 'Call the warehouse' : `Text ${i + 1}`, i < 29 ? `s${i + 2}` : null)]));
  await editor.openSteps(steps, 's1', {}, {});
  await editor.card('Order Created').focus();
  await page.keyboard.press('Control+f');
  const [bar, field] = [page.locator('.wfe-find'), page.getByRole('textbox', { name: 'Find in this workflow' })];
  await expect(field).toBeFocused();
  await page.keyboard.type('hold');
  await expect(bar).toContainText('1 of 3');
  await expect(page.locator('.wfe-card.is-found')).toHaveCount(3);
  await expect(page.locator('.wfe-card.is-selected')).toContainText('Hold Order');
  await page.keyboard.press('Enter');
  await expect(bar).toContainText('2 of 3');
  await expect(page.locator('.wfe-card.is-selected')).toBeInViewport({ ratio: 0.99 });
  await expect(page.locator('.wfe-card.is-selected')).toContainText('Hold Order');
  await page.keyboard.press('Shift+Enter');
  await page.keyboard.press('Shift+Enter');
  await expect(bar).toContainText('3 of 3');
  // Something the card shows, from anywhere on the page
  await field.fill('the ware');
  await expect(bar).toContainText('1 of 1');
  await page.waitForTimeout(300);
  const [card, box] = [(await page.locator('.wfe-card.is-selected').boundingBox())!, (await bar.boundingBox())!];
  expect(card.y > box.y + box.height || card.x + card.width < box.x).toBe(true);
  await field.fill('nowhere');
  await expect(bar).toContainText('Nothing found.');
  await field.fill('the ware');
  await page.keyboard.press('Escape');
  await expect(bar).toHaveCount(0);
  await expect(editor.card('Call the warehouse')).toBeFocused();
  await expect(page.locator('.wfe-card.is-found')).toHaveCount(0);
  // Whoever looks for it in the list of new steps gets there, too
  await page.getByRole('textbox', { name: 'Search new steps' }).fill('warehouse');
  await page.locator('.wfe-library').getByRole('button', { name: 'Find in this workflow' }).click();
  await expect(bar).toContainText('1 of 1');
});

test('find, edit and find again at the end of 200 steps', async ({ page }) => {
  const steps = Object.fromEntries(Array.from({ length: 200 }, (_, i) => [
    `s${i + 1}`, comment(`Dispatch label ${i + 1}`, i < 199 ? `s${i + 2}` : null),
  ]));
  await editor.openSteps(steps);
  await editor.card('Order Created').focus();
  await page.keyboard.press('Control+f');
  const field = page.getByRole('textbox', { name: 'Find in this workflow' });
  const bar = page.locator('.wfe-find');
  await expect(field).toBeFocused();
  await field.pressSequentially('dispatch');
  await expect(bar).toContainText('1 of 200');
  await expect(page.locator('.wfe-card.is-found')).toHaveCount(200);
  await field.press('Shift+Enter');
  await expect(bar).toContainText('200 of 200');
  const last = editor.card('Dispatch label 200');
  await expect(last).toBeInViewport({ ratio: 0.97 });
  await page.locator('.wfe-tools').getByRole('button', { name: 'Find', exact: true }).click();
  await expect(field).toBeFocused();
  await expect(field).toHaveValue('dispatch');
  await page.keyboard.type('label 200');
  await expect(bar).toContainText('1 of 1');
  await expect(page.locator('.wfe-card.is-found')).toHaveCount(1);
  await field.press('Escape');
  await expect(last).toBeFocused();
  await page.keyboard.press('Enter');
  const commentField = page.getByRole('textbox', { name: 'Comment' });
  await commentField.fill('Dispatch approved');
  await commentField.press('Escape');
  await expect(editor.card('Dispatch approved')).toBeFocused();
  await page.keyboard.press('Control+f');
  await field.fill('label 200');
  await expect(bar).toContainText('Nothing found.');
  await field.fill('approved');
  await expect(bar).toContainText('1 of 1');
  await expect(page.locator('.wfe-card.is-found')).toContainText('Dispatch approved');
});

test('notes find a free place, and an empty one goes away', async ({ page }) => {
  await editor.openSteps(chain);
  const notes = page.locator('.wfe-note');
  await page.locator('.wfe-tools').getByRole('button', { name: 'Note' }).click();
  await expect(page.getByRole('textbox', { name: 'Note' })).toBeFocused();
  await page.mouse.click(1240, 700);
  await expect(notes).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Undo' })).toBeDisabled();

  await page.locator('.wfe-tools').getByRole('button', { name: 'Note' }).click();
  await page.keyboard.type('Ask Jo first');
  await page.waitForTimeout(1100);
  const box = (await notes.boundingBox())!;
  for (const card of await page.locator('.wfe-card').all()) {
    const other = (await card.boundingBox())!;
    expect(other.x + other.width < box.x || other.x > box.x + box.width || other.y + other.height < box.y || other.y > box.y + box.height).toBe(true);
  }
  await page.mouse.move(box.x + 30, box.y + 8);
  await page.mouse.down();
  await page.mouse.move(box.x + 90, box.y + 48, { steps: 6 });
  await page.mouse.up();
  const after = (await notes.boundingBox())!;
  expect(after.x - box.x).toBeGreaterThan(40);
  expect(after.y - box.y).toBeGreaterThan(25);
  await expect(page.getByRole('textbox', { name: 'Note' })).toHaveValue('Ask Jo first');
  // One thing at a time
  await page.keyboard.press('Escape');
  await page.keyboard.press('Control+z');
  await expect.poll(async () => Math.round((await notes.boundingBox())!.x)).toBe(Math.round(box.x));
  await page.keyboard.press('Control+z');
  await expect(notes).toHaveCount(0);
});

test('a note is saved while the cursor is still in it', async ({ page }) => {
  await editor.openSteps(chain);
  await page.locator('.wfe-tools').getByRole('button', { name: 'Note' }).click();
  await page.keyboard.type('Ask Jo first');
  await page.waitForTimeout(1100);
  expect((await editor.saved()).ui).toMatchObject({ canvas: { notes: [{ text: 'Ask Jo first' }] } });
  await expect(page.getByRole('textbox', { name: 'Note' })).toBeFocused();
});

test('Ctrl+Z takes a new step back, even with the cursor in its form', async ({ page }) => {
  await editor.openSteps(chain);
  await page.locator('.wfe-between button').first().click();
  await page.keyboard.type('comment');
  await page.keyboard.press('Enter');
  await expect(page.locator('.wfe-panel [contenteditable]')).toBeFocused();
  await expect(page.locator('.wfe-card')).toHaveCount(6);
  await page.keyboard.press('Control+z');
  await expect(page.locator('.wfe-card')).toHaveCount(5);
  await expect(page.locator('.wfe-panel')).toHaveCount(0);
});

test('cards say what matters, as many lines as it takes', async ({ page }) => {
  const rule = (attribute: string, value: string): object => ({ type: 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\Attribute', attribute, operator: '>=', value });
  const conditions_serialized = JSON.stringify({ aggregator: 'all', value: '1', conditions: [rule('grand_total', '300'), rule('total_qty_ordered', '12'), rule('shipping_amount', '10'), rule('weight', '3'), rule('discount_amount', '1'), rule('subtotal', '5')] });
  await editor.openSteps({ s1: { type: 'branch', conditions_serialized, on_true: 's2', on_false: null }, s2: comment('short') });
  const card = editor.card('Check a condition');
  await expect(card).toContainText('Shipping amount');
  await expect(card).toContainText('+1 more');
  await card.locator('.wfe-card__body').hover();
  await expect(card.locator('.wfe-card__body')).toHaveAttribute('title', /Subtotal/);
  const [high, low] = [(await card.boundingBox())!, (await editor.card('short').boundingBox())!];
  expect(high.height).toBeGreaterThan(low.height + 15);
  // Nothing sticks out, and the buttons don't cover the name
  expect(await card.evaluate((el) => el.scrollHeight <= el.clientHeight)).toBe(true);
  const [title, tools] = [(await card.locator('.wfe-card__title').boundingBox())!, (await page.getByRole('button', { name: 'Delete: Check a condition' }).boundingBox())!];
  expect(tools.y + tools.height).toBeLessThanOrEqual(title.y + 2);
});

test('duplicating a check asks what to copy', async ({ page }) => {
  await editor.openSteps({ s1: check('s2', 's3'), s2: hold(), s3: comment('other') });
  const menu = page.getByRole('menu', { name: 'Actions' });
  await editor.card('Check a condition').hover();
  await page.getByRole('button', { name: 'Duplicate: Check a condition' }).click();
  await expect(menu.getByRole('menuitem')).toHaveText(['Duplicate only this step', 'Duplicate with its paths']);
  await menu.getByRole('menuitem', { name: 'Duplicate with its paths' }).click();
  // It has two ends
  await expect(page.locator('.wfe-choice')).toContainText('Where should the 3 steps go?');
  await page.keyboard.press('Enter');
  await expect(editor.card('Hold Order')).toHaveCount(2);
  await expect(page.locator('.wfe-notice')).toContainText('3 steps duplicated, after “Hold Order”.');
  await expect(page.locator('.wfe-card.is-selected').first()).toBeInViewport({ ratio: 1 });
  await page.keyboard.press('Control+z');
  await editor.card('Check a condition').click();
  await page.keyboard.press('Control+d');
  await page.keyboard.press('Enter');
  await expect(page.locator('.wfe-choice')).toBeVisible();
  await page.keyboard.press('Enter');
  await expect(editor.card('Check a condition')).toHaveCount(2);
  await expect(editor.card('Hold Order')).toHaveCount(1);
});

for (const [width, height, place] of [[820, 1100, 'below'], [720, 450, 'beside']] as const) {
  test(`${width} x ${height} shows the workflow and the form ${place} it`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await editor.openSteps({ s1: check('s2', 's3'), s2: hold(), s3: comment('') });
    await expect(page.getByRole('button', { name: /to finish/ }).locator('span')).toBeHidden();
    const top = page.locator('.wfe-top');
    expect(await top.evaluate((el) => [el.clientHeight < 60, el.scrollWidth <= el.clientWidth])).toEqual([true, true]);
    await editor.card('Hold Order').click();
    await expect(page.locator('.wfe-panel')).toBeVisible();
    await page.waitForTimeout(300);
    const [panel, card] = [(await page.locator('.wfe-panel').boundingBox())!, (await editor.card('Hold Order').boundingBox())!];
    if (place === 'below') {
      expect(card.y + card.height).toBeLessThan(panel.y);
    } else {
      expect(card.x + card.width).toBeLessThan(panel.x);
    }
    expect(card.y).toBeGreaterThan(56);
  });
}

test('the editor stays below the header of the admin when the page scrolls', async ({ page }) => {
  await editor.openSteps(chain);
  const place = (): Promise<number> => page.locator('.wfe-page').evaluate((el) => el.getBoundingClientRect().top);
  await page.evaluate(() => {
    document.body.insertAdjacentHTML('afterbegin', '<header class="page-header" style="height:80px"></header><main class="page-content"></main>');
    document.body.style.height = '3000px';
    window.dispatchEvent(new Event('resize'));
  });
  const before = await place();
  expect(before).toBeGreaterThanOrEqual(80);
  await page.evaluate(() => window.scrollTo(0, 50));
  await expect.poll(place).toBe(before - 50);
  await page.evaluate(() => window.scrollTo(0, 1000));
  await expect.poll(place).toBe(0);
});

test('opening and closing an admin side panel leaves room for the workflow actions', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.addInitScript(() => document.addEventListener('DOMContentLoaded', () => {
    const wrapper = document.createElement('main');
    wrapper.className = 'page-wrapper';
    wrapper.style.cssText = 'width: 900px; margin: 0';
    wrapper.innerHTML = '<div class="page-content"></div>';
    document.body.prepend(wrapper);
  }));
  await editor.open({ suggestion: { prompt: 'Hold large orders', source: 'Mago' } });
  const build = page.getByRole('button', { name: 'Build a draft' });
  const right = () => page.locator('.wfe-page').evaluate((el) => el.getBoundingClientRect().right);
  const wrapper = page.locator('.page-wrapper');
  await expect.poll(right).toBe(await wrapper.evaluate((el) => el.getBoundingClientRect().right));
  expect(await build.evaluate((el) => el.getBoundingClientRect().right)).toBeLessThan(await right());
  await wrapper.evaluate((el) => (el.style.width = '1250px'));
  await expect.poll(right).toBe(await wrapper.evaluate((el) => el.getBoundingClientRect().right));
});

test('a run says what it is about, and the arrow leads back to it', async ({ page }) => {
  const steps = { s1: hold() };
  await editor.open({
    executionId: 53,
    run: { id: 53, status: 'Done', startedAt: 'Dec 24, 2026', record: { label: 'Order #000000026, Jane', url: '/order' } },
    endpoints: { ...config.endpoints, runDetails: '/run' },
    workflow: { ...config.workflow, id: 7, name: 'Orders', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry: 's1', steps } },
  });
  await expect(page.locator('.wfe-banner')).toContainText('Run #53 · Order #000000026, Jane · Dec 24, 2026 · Done');
  await expect(page.getByRole('link', { name: 'Order #000000026, Jane' })).toHaveAttribute('href', '/order');
  await expect(page.getByRole('link', { name: 'Back to the run' })).toHaveAttribute('href', '/run');
});

test.describe('with a finger', () => {
  test.use({ hasTouch: true, viewport: { width: 1024, height: 768 } });

  test('a card can be opened, held and dragged, and the list scrolls', async ({ page, context }) => {
    await editor.openSteps(chain);
    const session = await context.newCDPSession(page);
    const touch = (type: 'touchStart' | 'touchMove' | 'touchEnd', x = 0, y = 0): Promise<unknown> => session.send('Input.dispatchTouchEvent', { type, touchPoints: type === 'touchEnd' ? [] : [{ x, y }] });
    const middle = async (locator: Locator): Promise<{ x: number; y: number }> => {
      const box = (await locator.boundingBox())!;
      return { x: box.x + box.width / 2, y: box.y + box.height / 2 };
    };
    const move = async (from: { x: number; y: number }, to: { x: number; y: number }): Promise<void> => {
      for (let i = 1; i <= 8; i++) {
        await touch('touchMove', from.x + ((to.x - from.x) * i) / 8, from.y + ((to.y - from.y) * i) / 8);
        await page.waitForTimeout(16);
      }
      await touch('touchEnd');
    };

    // Moving at once moves the view, not the card
    let card = await middle(editor.card('one'));
    await touch('touchStart', card.x, card.y);
    await move(card, { x: card.x, y: card.y - 60 });
    expect((await middle(editor.card('one'))).y).toBeLessThan(card.y - 30);

    // Holding shows the menu
    card = await middle(editor.card('one'));
    await touch('touchStart', card.x, card.y);
    await page.waitForTimeout(450);
    await touch('touchEnd');
    await expect(page.getByRole('menu', { name: 'Actions' })).toBeVisible();
    await page.keyboard.press('Escape');

    // Holding and moving drags
    await touch('touchStart', card.x, card.y);
    await page.waitForTimeout(450);
    await move(card, await middle(page.locator('.wfe-between').nth(2)));
    expect(await editor.lines()).toEqual(['^>s2', 's1>s3', 's2>s1', 's3>s4']);

    // In the list, up and down scrolls, sideways drags
    await page.locator('.wfe-tools').getByRole('button', { name: 'Steps' }).tap();
    const entry = page.locator('.wfe-library__list').getByRole('button', { name: 'Ask for approval' });
    const at = await middle(entry);
    await touch('touchStart', at.x, at.y);
    await move(at, { x: at.x, y: at.y - 80 });
    await expect(page.locator('.wfe-card')).toHaveCount(5);
    await page.waitForTimeout(300);
    const now = await middle(entry);
    await touch('touchStart', now.x, now.y);
    await move(now, await middle(page.locator('.wfe-between').first()));
    await expect(page.locator('.wfe-card')).toHaveCount(6);
  });

  test('buttons are big enough, and a long swipe leaves the page alone', async ({ page }) => {
    await editor.openSteps(chain);
    await editor.card('one').tap();
    await page.locator('.wfe-tools .is-zoom').tap();
    await page.waitForTimeout(300);
    const [copy, remove] = [(await page.getByRole('button', { name: /^Duplicate: / }).boundingBox())!, (await page.getByRole('button', { name: /^Delete: / }).boundingBox())!];
    expect(Math.min(copy.width, copy.height, remove.width, remove.height)).toBeGreaterThanOrEqual(40);
    expect(remove.x - copy.x - copy.width).toBeGreaterThanOrEqual(8);
    expect((await page.locator('.wfe-between button').first().boundingBox())!.width).toBeGreaterThanOrEqual(30);
    expect(await page.locator('.wfe-panel__body').evaluate((body) => getComputedStyle(body).overscrollBehaviorY)).toBe('contain');
  });
});

test('a note belongs to its step, goes where it goes, and is as high as its text', async ({ page }) => {
  await page.setViewportSize({ width: 1600, height: 900 });
  await editor.openSteps({ s1: comment('one', 's2'), s2: hold() });
  const note = page.locator('.wfe-note');
  const field = page.getByRole('textbox', { name: 'Note' });
  const [first, second] = [editor.card('Add Order Comment'), editor.card('Hold Order')];
  await first.click();
  await page.keyboard.press('Escape');
  await page.locator('.wfe-tools').getByRole('button', { name: 'Note' }).click();
  await page.keyboard.type('Ask Jo first. '.repeat(20));
  await page.mouse.click(1240, 700);
  const [box, card] = [(await note.boundingBox())!, (await first.boundingBox())!];
  expect(box.x).toBeGreaterThan(card.x + card.width);
  expect(Math.abs(box.y - card.y)).toBeLessThan(4);
  expect(box.height).toBeGreaterThan(150);
  expect(await field.evaluate((area) => area.scrollHeight - area.clientHeight)).toBeLessThanOrEqual(0);

  // The wheel moves the view, wherever the pointer is
  await page.mouse.move(box.x + 60, box.y + 60);
  await page.mouse.wheel(0, 80);
  await expect.poll(async () => Math.round((await note.boundingBox())!.y - box.y)).toBe(-40);
  await page.mouse.wheel(0, -80);

  // Its step is moved, and the note with it
  await editor.drag(first, page.getByRole('button', { name: 'Add a step here' }));
  await page.waitForTimeout(400);
  const [after, moved] = [(await note.boundingBox())!, (await first.boundingBox())!];
  expect(moved.y).toBeGreaterThan((await second.boundingBox())!.y);
  expect(Math.abs(after.y - moved.y)).toBeLessThan(4);

  // Dragged to another step by its text
  const other = (await second.boundingBox())!;
  await page.mouse.move(after.x + 50, after.y + 60);
  await page.mouse.down();
  await page.mouse.move(after.x + 60, other.y + 70, { steps: 8 });
  await expect(second).toHaveClass(/is-home/);
  await page.mouse.up();
  await expect(page.locator('.is-home')).toHaveCount(0);
  await second.click();
  await page.keyboard.press('Control+x');
  await expect(note).toHaveCount(0);
  await page.keyboard.press('Control+z');
  await expect(note).toHaveCount(1);
  await second.click();
  await page.keyboard.press('Delete');
  await expect(note).toHaveCount(1);
});

test('the question which path stays is at the card, with the keyboard, and shows what goes', async ({ page }) => {
  await editor.openSteps({
    s1: { type: 'branch', on_true: 's2', on_false: 's4' },
    s2: hold('s3'), s3: comment('yes'), s4: { type: 'delay', config: { duration: 'PT1H' }, next: null },
  });
  const check = editor.card('Check a condition');
  await check.click();
  await page.keyboard.press('Escape');
  await page.keyboard.press('Delete');
  const menu = page.getByRole('menu');
  await expect(menu).toContainText('Which path should stay?');
  await expect(menu.getByRole('menuitem', { name: /Keep “Yes”/ })).toBeFocused();
  await expect(menu.getByRole('menuitem', { name: /Keep “Yes”/ })).toContainText('Also deletes: Wait 1 hour');
  await expect(page.locator('.is-going')).toHaveCount(2);
  const [box, card] = [(await menu.boundingBox())!, (await check.boundingBox())!];
  expect(box.x - (card.x + card.width)).toBeLessThan(20);
  await page.keyboard.press('ArrowDown');
  await expect(menu.getByRole('menuitem', { name: /Keep “No”/ })).toContainText('Also deletes: Hold Order, Add Order Comment');
  await expect(page.locator('.is-going')).toHaveCount(3);
  await page.keyboard.press('Escape');
  await expect(menu).toHaveCount(0);
  await expect(page.locator('.is-going')).toHaveCount(0);
  await expect(check).toBeFocused();
  await page.keyboard.press('Delete');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Enter');
  await expect(check).toHaveCount(0);
  expect(await editor.titles()).toEqual(['Order Created', 'Wait 1 hour']);
});

test('undo says what it changed, and goes on from there', async ({ page }) => {
  await editor.openSteps(chain);
  const [notice, selected] = [page.locator('.wfe-notice'), page.locator('.wfe-card.is-selected')];
  await editor.card('Hold Order').click();
  await page.keyboard.press('Escape');
  await page.keyboard.press('Delete');
  await expect(editor.card('Hold Order')).toHaveCount(0);
  await page.locator('.react-flow__pane').click({ position: { x: 300, y: 20 } });
  await page.keyboard.press('Control+z');
  await expect(notice).toContainText('Undone. “Hold Order” is back.');
  await expect(selected).toContainText('Hold Order');
  await expect(editor.card('Hold Order')).toBeFocused();
  await page.keyboard.press('Control+Shift+z');
  await expect(notice).toContainText('Redone. “Hold Order” is gone again.');
  await expect(selected).toContainText('one');
  await page.keyboard.press('Control+z');
  await expect(selected).toContainText('Hold Order');
  await page.keyboard.press('Alt+ArrowDown');
  await page.keyboard.press('Control+z');
  await expect(notice).toContainText('Undone. “Hold Order” is as it was before.');
  await expect(selected).toContainText('Hold Order');
  expect(await editor.titles()).toEqual(['Order Created', 'Add Order Comment', 'Hold Order', 'Add Order Comment', 'Add Order Comment']);
  // Something without a place
  await page.getByRole('textbox', { name: 'Name of the workflow' }).fill('Other');
  await page.keyboard.press('Enter');
  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  await expect(notice).toHaveText('Undone.');
});

test('menus say how many steps go along', async ({ page }) => {
  await editor.openSteps({ s1: { type: 'branch', on_true: 's2', on_false: null }, s2: hold('s3'), s3: comment('last') });
  const check = editor.card('Check a condition');
  await check.click({ button: 'right' });
  await expect(page.getByRole('menuitem', { name: /^Copy/ })).toContainText('With the 2 steps in it');
  await page.keyboard.press('Escape');
  await check.click();
  await editor.card('last').click({ modifiers: ['Shift'] });
  await check.click({ button: 'right' });
  await expect(page.getByRole('menu')).toContainText('2 steps, 3 with their paths');
  await page.keyboard.press('Escape');
});

test('the "+" key works in an empty workflow', async ({ page }) => {
  await editor.open();
  await editor.startWith('Order Created');
  await page.locator('.wfe-add--first button').focus();
  await page.keyboard.press('+');
  await expect(page.locator('.wfe-popover')).toBeVisible();
});

test('steps and lines can be dragged when the whole page is selected', async ({ page }) => {
  await editor.openSteps({ s1: comment('one', 's2'), s2: hold() });
  await page.locator('.wfe-tools').getByRole('button', { name: 'Zoom in' }).focus();
  await page.keyboard.press('Control+a');
  await expect(page.locator('.wfe-card.is-selected')).toHaveCount(2);
  await page.evaluate(() => document.execCommand('selectAll'));
  await editor.dragTo(page.locator('.wfe-add').first(), { x: 1100, y: 300 });
  await expect(page.locator('.is-connecting')).toHaveCount(1);
  await page.mouse.up();
  await expect(page.locator('.is-connecting')).toHaveCount(0);
  await expect(page.locator('.wfe-popover')).toBeVisible();
  await page.keyboard.press('Escape');
  await editor.card('Hold Order').click();
  await page.evaluate(() => document.execCommand('selectAll'));
  await editor.drag(editor.card('Hold Order'), page.locator('.wfe-between').first());
  await expect.poll(() => editor.titles()).toEqual(['Order Created', 'Hold Order', 'Add Order Comment']);
});

test('a step that nothing leads to can be copied and pasted', async ({ page }) => {
  await editor.openSteps({ s1: comment('one', 's2'), s2: { type: 'stop' } });
  await page.locator('.react-flow__edge').last().click({ button: 'right', force: true });
  await page.getByRole('menuitem', { name: 'Remove this connection' }).click();
  await editor.card('Stop here').click();
  await page.keyboard.press('Escape');
  await page.keyboard.press('Control+c');
  await page.keyboard.press('Control+v');
  await expect(editor.card('Stop here')).toHaveCount(2);
});

test('a loop with another one inside says why it doesn’t fit into a third', async ({ page }) => {
  const loop = (body: string, next: string | null = null): object => ({ type: 'foreach', list: 'trigger.items', body, next, config: {} });
  await editor.openSteps({ s1: loop('s2', 's4'), s2: loop('s3'), s3: comment('Inner'), s4: loop('s5'), s5: comment('Other') });
  const choose = async (id: string): Promise<void> => {
    await page.locator(`[data-wf-card="${id}"]`).focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Escape');
  };
  await choose('s1');
  await page.keyboard.press('ControlOrMeta+c');
  await choose('s5');
  await page.keyboard.press('ControlOrMeta+v');
  await expect(page.locator('.wfe-notice')).toContainText('Only two levels of loops are allowed.');
  await expect(page.locator('.wfe-card')).toHaveCount(6);
  await choose('s1');
  await page.keyboard.press('Alt+ArrowDown');
  await expect(page.locator('.wfe-notice')).toContainText('Only two levels of loops are allowed.');
});
