/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { ConfigField } from '../types';
import type { Doc } from './doc';

type Settings = Record<string, unknown>;

/** Adding the parent alone can leave a shop with no sizes or colors to sell. */
export function websiteTargetProblem(meta: Doc['meta'], settings: Settings): string | null {
  if (settings.target === 'variant' && !variantStart(meta)) {
    return t('Choose Product Variant Added or Product Variant Removed to use the changed variant.');
  }
  if (settings.target === 'with_variants' && (settings.mode ?? 'add') !== 'add') {
    return t('You can only include all variants when adding to websites.');
  }
  return null;
}

function variantStart(meta: Doc['meta']): boolean {
  return meta.triggerType === 'event' && ['catalog.product.variant_added', 'catalog.product.variant_removed'].includes(meta.triggerRef);
}

export function websiteFields(form: ConfigField[], meta: Doc['meta'], settings: Settings): ConfigField[] {
  const startsWithVariant = variantStart(meta);
  const target = settings.target ?? 'product';
  const adding = (settings.mode ?? 'add') === 'add';
  const help = (): string => {
    if (target === 'variant') {
      return t('The parent and other variants stay as they are. In Test, search for the variant SKU.');
    }
    if (target === 'with_variants') {
      return t('Lists every linked size and color, including variants shared with other products.');
    }
    if (startsWithVariant) {
      return t('Leave the SKU empty for the parent product. To change only the size or color, choose the changed variant.');
    }
    return t('For a configurable product, make sure its variants are also listed on these websites.');
  };
  return form.flatMap((field) => {
    if (field.name !== 'target') return [field];
    const options = field.options?.filter(({ value }) => value === target || value === 'product' || (value === 'variant' && startsWithVariant) || (value === 'with_variants' && adding));
    // Keep an invalid selection visible until the merchant corrects it.
    if (options?.length === 1) return [];
    return [{ ...field, options, help: websiteTargetProblem(meta, settings) ?? help() }];
  });
}
