/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { ConfigFieldOption, MountConfig } from '../types';
import { shownNumber, storedNumber } from '../numbers';
import type { IconName } from '../components/icons';

export interface SegmentOption extends ConfigFieldOption {
  websiteId: number;
}

export function isSegmentStart(event: string): boolean {
  return event === 'customer.segment_joined' || event === 'customer.segment_left';
}

export function included(option: SegmentOption, config: MountConfig): boolean {
  const websites = config.workflow?.websiteIds;
  return !websites?.length || websites.includes(option.websiteId);
}

export function segmentProblem(code: unknown, config: MountConfig): string | null {
  if (!code || !config.segments?.options) return null;
  const option = config.segments.options.find((item) => item.value === code);
  if (!option) return t('This segment is unavailable. Choose a different segment.');
  return included(option, config) ? null : t('Choose a segment on one of the workflow websites.');
}

export interface Choices {
  groups: ConfigFieldOption[];
  countries: ConfigFieldOption[];
  websites: Array<ConfigFieldOption & { currency: string }>;
  canPreview: boolean;
  maxRules: number;
}

export type Field = 'orders' | 'spent' | 'last_order' | 'registered' | 'group' | 'country' | 'birthday';
export type Operator = 'gte' | 'lte' | 'eq' | 'within' | 'before' | 'never' | 'today';

export interface Rule {
  field: Field;
  operator: Operator;
  value: string;
}

export interface Segment {
  name: string;
  currency?: string;
  websiteId: number;
  match: 'all' | 'any';
  rules: Rule[];
}

/** Suggested conditions are local to the editor until the merchant names and saves a segment. */
export type SegmentSuggestion = Pick<Segment, 'match' | 'rules'>;

export function fields(): Record<Field, string> {
  return {
    orders: t('Orders placed'),
    spent: t('Paid after refunds'),
    last_order: t('Last order'),
    registered: t('Account created'),
    group: t('Customer group'),
    country: t('Default billing country'),
    birthday: t('Birthday'),
  };
}

export function comparisons(field: Field): Partial<Record<Operator, string>> {
  switch (field) {
    case 'orders':
    case 'spent':
      return { gte: t('at least'), lte: t('at most'), eq: t('exactly') };
    case 'last_order':
    case 'registered':
      return { within: t('in the last'), before: t('at least'), ...(field === 'last_order' ? { never: t('never ordered') } : {}) };
    case 'birthday':
      return { today: t('is today') };
    default:
      return { eq: t('is') };
  }
}

export function initialRule(field: Field): Rule {
  switch (field) {
    case 'orders':
      return { field, operator: 'gte', value: '2' };
    case 'spent':
      return { field, operator: 'gte', value: '500' };
    case 'last_order':
      return { field, operator: 'before', value: '90' };
    case 'registered':
      return { field, operator: 'within', value: '30' };
    case 'birthday':
      return { field, operator: 'today', value: '' };
    default:
      return { field, operator: 'eq', value: '' };
  }
}

export function presets(): Array<{ name: string; icon: IconName; field: Field }> {
  return [
    { name: t('Repeat buyers'), icon: 'repeat', field: 'orders' },
    { name: t('High spenders'), icon: 'star', field: 'spent' },
    { name: t('Lapsed buyers'), icon: 'clock', field: 'last_order' },
    { name: t('Birthdays today'), icon: 'gift', field: 'birthday' },
  ];
}

export function problem(rule: Rule, choices?: Choices): string | null {
  if (rule.operator === 'never' || rule.operator === 'today') return null;
  if (rule.field === 'group' || rule.field === 'country') {
    const options = rule.field === 'group' ? choices?.groups : choices?.countries;
    if (rule.value && (!options || options.some(({ value }) => value === rule.value))) return null;
    return rule.field === 'group' ? t('Choose a customer group.') : t('Choose a country.');
  }
  if (rule.field === 'spent') return /^\d{1,12}(\.\d{1,4})?$/.test(storedNumber(rule.value) ?? '') ? null : t('Enter an amount without a currency sign, for example 75.50.');
  if (rule.field === 'orders') return /^\d{1,9}$/.test(rule.value) ? null : t('Enter a whole number of orders, starting at zero.');
  return /^\d{1,5}$/.test(rule.value) && Number(rule.value) > 0 && Number(rule.value) <= 36500 ? null : t('Enter 1 to 36,500 whole days.');
}

/** Stored amounts as people write them, because that is how the form reads them again. */
export function shownRules(rules: Rule[]): Rule[] {
  return rules.map((rule) => (rule.field === 'spent' && rule.value.includes('.') ? { ...rule, value: shownNumber(rule.value, 'money') } : rule));
}

/** "1,500" is what the person means by it, never one and a half. Without a floating point conversion on the way to the shop. */
export function criteriaOf(segment: Segment, includeName: boolean): string {
  const { name, websiteId, match, rules } = segment;
  return JSON.stringify({
    ...(includeName ? { name: name.trim() } : {}),
    websiteId,
    match,
    rules: rules.map((rule) => rule.field === 'spent' ? { ...rule, value: storedNumber(rule.value) ?? rule.value } : rule),
  });
}
