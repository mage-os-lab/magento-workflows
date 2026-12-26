/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expect, test } from '@playwright/test';
import { EditorPage } from './page';

const step = {
  type: 'action', action: 'product.assign_websites', config: { website_ids: '2' }, next: null,
};
const action = {
  code: step.action, label: 'Set Product Websites', group: 'Catalog', applicableEntities: [], outputFields: {},
  configForm: [
    { name: 'mode', label: 'What to do', type: 'select', default: 'add', options: [
      { value: 'add', label: 'Add to these websites', step_title: 'Add Product to Websites' },
      { value: 'remove', label: 'Remove from these websites', step_title: 'Remove Product from Websites' },
    ] },
    { name: 'target', label: 'Which product?', type: 'select', default: 'product', options: [
      { value: 'product', label: 'Product only' },
      { value: 'with_variants', label: 'Product and all its variants' },
      { value: 'variant', label: 'Changed variant only' },
    ] },
    { name: 'website_ids', label: 'Websites', type: 'multiselect', required: true, options: [{ value: '2', label: 'Outlet' }] },
    { name: 'sku', label: 'Product SKU', type: 'text', depends: { target: ['product', 'with_variants'] } },
  ],
};

function event(suffix: string): object {
  const trigger = 'catalog.product.' + suffix;
  return {
    actions: { [step.action]: { label: action.label, group: action.group } },
    actionsMeta: [action],
    triggers: [{ event: trigger, entity: 'catalog_product', group: 'Catalog', label: 'Product event', available: true }],
  };
}

test('the changed variant has no SKU fallback and is named on the card', async ({ page }) => {
  const editor = await new EditorPage(page).openSteps(
    { s1: step }, 's1', { triggerRef: 'catalog.product.variant_added', entityType: 'catalog_product' }, event('variant_added'),
  );
  const card = editor.card('Add Product to Websites');
  await card.click();
  const target = page.getByRole('combobox', { name: 'Which product?' });
  await expect(page.locator('[data-field=sku]')).toBeVisible();
  await target.selectOption('variant');
  await expect(page.locator('[data-field=sku]')).toHaveCount(0);
  await expect(card).toContainText('Changed variant only');
  await expect(card).toContainText('Outlet');
  await page.getByRole('combobox', { name: 'What to do' }).selectOption('remove');
  await expect(target.locator('option[value=with_variants]')).toHaveCount(0);
  await expect(editor.card('Remove Product from Websites')).toContainText('Changed variant only');
  expect((await editor.saved()).steps.s1.config).toEqual({ website_ids: '2', target: 'variant', mode: 'remove' });
});

test('a different start cannot silently publish the parent instead', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const editor = await new EditorPage(page).openSteps(
    { s1: { ...step, config: { ...step.config, target: 'variant' } } }, 's1',
    { triggerRef: 'catalog.product.created', entityType: 'catalog_product' }, event('created'),
  );
  await editor.card('Add Product to Websites').click();
  const target = page.getByRole('combobox', { name: 'Which product?' });
  await expect(target).toHaveValue('variant');
  await expect(page.locator('.wfe-panel')).toContainText('Choose Product Variant Added');
  await target.selectOption('with_variants');
  await expect(target.locator('option[value=variant]')).toHaveCount(0);
  await expect(page.locator('[data-field=sku]')).toBeVisible();
  await expect(page.locator('.wfe-panel')).not.toContainText('Choose Product Variant Added');
  expect((await editor.saved()).steps.s1.config).toMatchObject({ website_ids: '2', target: 'with_variants' });
});
