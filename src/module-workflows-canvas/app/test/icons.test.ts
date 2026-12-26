/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { readdirSync, readFileSync, existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { iconOf } from '../src/flow/describe';

/**
 * Every step, trigger and kind of record of this repository, with its icon. A
 * new one fails here until it's listed. When the bolt comes out, add a rule to
 * ICONS in describe.ts.
 */
const ICONS = {
  'ai.ask': 'sparkles',
  'ai.generate_text': 'sparkles',
  'api.call': 'link',
  'catalog.category.created': 'folder',
  'catalog.category.deleted': 'folder',
  'catalog.product.created': 'box',
  'catalog.product.deleted': 'box',
  'catalog.product.price_changed': 'box',
  'catalog.product.sale_started': 'box',
  'catalog.product.review_submitted': 'star',
  'catalog.product.status_changed': 'box',
  'catalog.product.tag_added': 'tag',
  'catalog.product.tag_removed': 'tag',
  'catalog.product.updated': 'box',
  'catalog.product.variant_added': 'box',
  'catalog.product.variant_removed': 'box',
  catalog_category: 'folder',
  catalog_product: 'box',
  'category.set_attribute': 'folder',
  'cms.block.created': 'page',
  'cms.block.updated': 'page',
  'cms.page.created': 'page',
  'cms.page.updated': 'page',
  cms_block: 'page',
  cms_page: 'page',
  customer: 'user',
  'customer.add_tags': 'tag',
  'customer.address_changed': 'user',
  'customer.anonymize': 'trash',
  'customer.assign_group': 'user',
  'customer.birthday_upcoming': 'user',
  'customer.clear_attribute': 'user',
  'customer.confirmed': 'user',
  'customer.created': 'user',
  'customer.delete': 'trash',
  'customer.deleted': 'user',
  'customer.group_changed': 'user',
  'customer.locked': 'lock',
  'customer.login': 'user',
  'customer.newsletter': 'mail',
  'customer.payment_method.added': 'card',
  'customer.payment_method.changed': 'card',
  'customer.payment_method.removed': 'card',
  'customer.remove_tags': 'tag',
  'customer.set_attribute': 'user',
  'customer.set_note': 'note',
  'customer.tag_added': 'tag',
  'customer.tag_removed': 'tag',
  'customer.updated': 'user',
  'data.find_cart_price_rules': 'database',
  'data.find_carts': 'database',
  'data.find_categories': 'database',
  'data.find_cms_blocks': 'database',
  'data.find_cms_pages': 'database',
  'data.find_customers': 'database',
  'data.find_inventory_sources': 'database',
  'data.find_invoices': 'database',
  'data.find_orders': 'database',
  'data.find_products': 'database',
  'data.find_shipments': 'database',
  'data.find_stock': 'database',
  'data.find_stores': 'database',
  'data.find_websites': 'database',
  'data.sales_figures': 'database',
  'flow.calculate': 'calculator',
  'flow.count': 'calculator',
  'flow.fail': 'stop',
  'flow.log': 'note',
  'flow.set_variable': 'braces',
  'flow.sum': 'calculator',
  'inventory.back_in_stock': 'box',
  'inventory.out_of_stock': 'box',
  'inventory.quantity_changed': 'box',
  'inventory.source.assigned': 'box',
  'inventory.source.unassigned': 'box',
  'inventory.stock_threshold_crossed': 'box',
  'marketing.cart_rule.created': 'percent',
  'marketing.coupon.created': 'percent',
  'marketing.generate_coupon': 'percent',
  'newsletter.subscription_changed': 'mail',
  newsletter_subscriber: 'mail',
  'notify.admin': 'bell',
  'notify.email': 'mail',
  'notify.slack': 'chat',
  'notify.webhook': 'link',
  'order.add_comment': 'note',
  'order.add_tags': 'tag',
  'order.add_tracking': 'truck',
  'order.cancel': 'bagCrossed',
  'order.change_status': 'bag',
  'order.clear_custom_field': 'bag',
  'order.clear_field': 'bag',
  'order.clear_fraud': 'shield',
  'order.create_creditmemo': 'receipt',
  'order.create_invoice': 'receipt',
  'order.create_label': 'truck',
  'order.create_shipment': 'truck',
  'order.flag_fraud': 'shield',
  'order.hold': 'shield',
  'order.remove_tags': 'tag',
  'order.send_email': 'mail',
  'order.send_payment_reminder': 'mail',
  'order.set_custom_field': 'bag',
  'order.set_field': 'bag',
  'order.unhold': 'shield',
  'product.add_tags': 'tag',
  'product.assign_websites': 'box',
  'product.clear_attribute': 'box',
  'product.create_attribute': 'box',
  'product.delete': 'trash',
  'product.remove_tags': 'tag',
  'product.set_attribute': 'box',
  'product.set_categories': 'box',
  'product.set_product_links': 'box',
  'product.set_special_price': 'box',
  'product.set_status': 'box',
  'product.set_stock': 'box',
  quote: 'cart',
  'quote.abandoned': 'cart',
  'redirect.create': 'redirect',
  'redirect.delete': 'trash',
  'review.set_status': 'star',
  'review.status_changed': 'star',
  'sales.creditmemo.created': 'receipt',
  'sales.invoice.created': 'receipt',
  'sales.invoice.paid': 'receipt',
  'sales.invoice.unpaid': 'receipt',
  'sales.order.cancelled': 'bagCrossed',
  'sales.order.comment_added': 'note',
  'sales.order.created': 'bag',
  'sales.order.holded': 'shield',
  'sales.order.paid': 'card',
  'sales.order.ready_for_pickup': 'bag',
  'sales.order.shipped': 'truck',
  'sales.order.status_changed': 'bag',
  'sales.order.suspected_fraud': 'shield',
  'sales.order.tag_added': 'tag',
  'sales.order.tag_removed': 'tag',
  'sales.order.unholded': 'shield',
  'sales.order.updated': 'bag',
  'sales.payment.transaction_created': 'card',
  'sales.shipment.created': 'truck',
  'sales.shipment.tracking_added': 'truck',
  sales_order: 'bag',
  salesrule: 'percent',
  salesrule_coupon: 'percent',
  'sheet.add_row': 'table',
  'variable.clear': 'braces',
  'variable.set': 'braces',
  'wishlist.item_added': 'heart',
  'workflow.failed': 'warning',
};

const packages = resolve(__dirname, '../../..');
const read = (file: string): string[] =>
  readdirSync(packages).map((name) => resolve(packages, name, 'etc', file)).filter((path) => existsSync(path)).map((path) => readFileSync(path, 'utf8'));
const all = (texts: string[], pattern: RegExp): string[] => texts.flatMap((text) => [...text.matchAll(pattern)].map((match) => match[1]));

/** The items of one argument in di.xml. */
const listed = (type: string, argument: string): string[] =>
  read('di.xml').flatMap((xml) =>
    [...xml.matchAll(new RegExp(`<type name="[\\w\\\\]*\\\\${type}">[\\s\\S]*?</type>`, 'g'))]
      .flatMap(([block]) => [...block.matchAll(new RegExp(`<argument name="${argument}" xsi:type="array">([\\s\\S]*?)</argument>`, 'g'))])
      .flatMap(([, items]) => all([items], /<item name="([\w.]+)"/g)),
  );

describe('icons', () => {
  it('has one for every step, trigger and kind of record', () => {
    const codes = [...listed('ActionPool', 'actions'), ...all(read('workflow_triggers.xml'), /<trigger\s[^>]*event="([\w.]+)"/g), ...listed('EntityTypeMetadataProvider', 'entityTypes')].filter((code) => code !== 'none');
    expect(codes.length).toBeGreaterThan(100);
    expect(Object.fromEntries([...new Set(codes)].sort().map((code) => [code, iconOf(code)]))).toEqual(ICONS);
    expect(Object.values(ICONS)).not.toContain('bolt');
  });
});
