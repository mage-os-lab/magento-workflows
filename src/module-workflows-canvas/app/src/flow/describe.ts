/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { results } from './code';
import { groupedReport, queryShape } from './reports';
import { deciderOf } from '../approvalFields';
import { t } from '../i18n';
import { humanizeDuration, timeSpan } from '../duration';
import { collectNodeTypes, fallbackOperators, parseConditionTree } from '../conditionTree';
import { actionOf, countsOnly, isTurnedOn } from '../steps';
import { conditionComparison, conditionName, conditionValue, numberKind } from '../conditionLabels';
import { numberInWords, shownNumber } from '../numbers';
import { splitTags } from '../multiValue';
import { isSegmentStart } from './segmentRules';
import type { ConfigField, MountConfig, PaletteAction, StepNode, TriggerMeta } from '../types';
import { caseName } from '../edges';
import type { IconName } from '../components/icons';
import { isShown, numberOf, withDefaults } from './issues';
import { dateExample } from './formats';
import { chosenIn, optionName } from './optionNames';
import { variableLabel } from './variables';

/**
 * What a step does, in a sentence a merchant would say. Cards, lists, test
 * results and screen readers all use the same words.
 */

export interface Described {
  icon: IconName;
  /** Colour group: start, check, wait, loop, order, customer, product, message, other. */
  tone: string;
  /** Small text above the title: what kind of step this is. */
  kind: string;
  title: string;
  /** Conditions have a line each. */
  text: string;
  /** What only the title says: "1 hour" of a waiting step. An own name would hide it. */
  facts?: string;
  /** "+1 more", when not all conditions fit into the text. */
  more?: string;
  /** The text with all of them. */
  full?: string;
}

/** For codes of actions, triggers and kinds of records. The first match counts. */
const ICONS: Array<[RegExp, IconName]> = [
  [/^data\.customer_segment$/, 'user'],
  [/^data\./, 'database'],
  [/^flow\.(calculate|count|sum)/, 'calculator'],
  [/^flow\.(fail|stop)/, 'stop'],
  [/^flow\.log|note|comment/, 'note'],
  [/^flow\.|^variable\./, 'braces'],
  [/^workflow\.failed/, 'warning'],
  [/^ai\./, 'sparkles'],
  [/^sheet\./, 'table'],
  [/slack/, 'chat'],
  [/[._]tags?([._]|$)/, 'tag'],
  [/order.*\.cancel(led)?$/, 'bagCrossed'],
  [/\.(delete|cancel|anonymize)$/, 'trash'],
  [/fraud|hold(ed)?$/, 'shield'],
  [/locked/, 'lock'],
  [/^redirect\./, 'redirect'],
  [/newsletter|email|reminder/, 'mail'],
  [/^api\.|webhook/, 'link'],
  [/^notify\./, 'bell'],
  [/gift_card/, 'gift'],
  [/loyalty/, 'coins'],
  [/wishlist/, 'heart'],
  [/company/, 'building'],
  [/return/, 'returned'],
  [/review/, 'star'],
  [/^cms|^blog/, 'page'],
  [/coupon|rule|^marketing/, 'percent'],
  [/shipment|shipped|shipping|tracking|label/, 'truck'],
  [/invoice|creditmemo/, 'receipt'],
  [/paid|payment/, 'card'],
  [/cart|quote/, 'cart'],
  [/order/, 'bag'],
  [/category/, 'folder'],
  [/customer/, 'user'],
  [/product|catalog|inventory|stock/, 'box'],
];

const TONES: Array<[RegExp, string]> = [
  [/^flow\.(fail|stop)|\.(delete|cancel|anonymize)$/, 'stop'],
  [/^(data|flow|variable|ai|sheet)\./, 'data'],
  [/email|reminder|webhook|^(notify|api|marketing|gift_card)\./, 'message'],
  [/^(order|return|quote|cart)\./, 'order'],
  [/^(customer|company|newsletter|loyalty)\./, 'customer'],
  [/^(product|catalog|category|inventory|review|redirect|cms|blog)\./, 'product'],
];

/** The bolt stands for "something happens". */
export function iconOf(code: string): IconName {
  return ICONS.find(([pattern]) => pattern.test(code))?.[1] ?? 'bolt';
}

export function actionLook(code: string): { icon: IconName; tone: string } {
  return { icon: iconOf(code), tone: TONES.find(([pattern]) => pattern.test(code))?.[1] ?? 'other' };
}

/** The group names of the action packs, in words that fit a menu. */
export function groupLabel(group: string): string {
  switch (group) {
    case 'Sales':
      return t('Orders');
    case 'Cart':
      return t('Carts');
    case 'Customer':
      return t('Customers');
    case 'Catalog':
      return t('Products');
    case 'Marketing':
      return t('Marketing');
    case 'Notify':
      return t('Messages');
    case 'Data':
      return t('Get data');
    case 'Flow':
      return t('Tools');
    default:
      return t(group);
  }
}

export function describeStep(step: StepNode, config: MountConfig, inLoop = false): Described {
  const settings = step.config ?? {};
  switch (step.type) {
    case 'action': {
      const code = String(step.action ?? '');
      const action = actionOf(config, code);
      const known = config.actions[code];
      if (code === 'flow.run_code' && action) {
        const labels = results(settings.outputs)?.map(([key]) => variableLabel(key));
        return {
          ...actionLook(code), kind: groupLabel(action.group), title: action.label,
          text: settings.code && labels?.length ? t('Returns %1').replace('%1', labels.join(', ')) : t('Choose inputs and results'),
        };
      }
      const named = action && nameOfAction(action.configForm, settings);
      return {
        ...actionLook(code),
        kind: groupLabel(action?.group ?? known?.group ?? 'Flow'),
        title: named?.title ?? action?.label ?? known?.label ?? t('Unavailable step'),
        ...(code === 'data.customer_segment'
          ? { text: segmentLabel(config, settings.segment) }
          : action ? summarizeSettings(action, settings, named?.field) : { text: '' }),
      };
    }
    case 'delay':
      return {
        icon: 'clock',
        tone: 'wait',
        kind: t('Wait'),
        title: `${t('Wait')} ${humanizeDuration(String(settings.duration ?? ''))}`,
        facts: humanizeDuration(String(settings.duration ?? '')),
        text: [
          settings.follow_changes === true ? t('Uses published changes') : '',
          settings.business_days ? t('Counts working days only') : '',
          settings.at ? `${t('Continues at')} ${String(settings.at)}` : '',
        ]
          .filter(Boolean)
          .join(' · '),
      };
    case 'wait': {
      const event = String(settings.event ?? '');
      return {
        icon: 'hourglass',
        tone: 'wait',
        kind: t('Wait'),
        title: event === '' ? t('Wait until something happens') : `${t('Wait for:')} ${triggerLabel(config.triggers, event)}`,
        facts: event === '' ? '' : `${t('Wait for:')} ${triggerLabel(config.triggers, event)}`,
        text: `${t('For at most')} ${humanizeDuration(String(settings.timeout ?? ''))}`,
      };
    }
    case 'branch':
      return {
        icon: 'split',
        tone: 'check',
        kind: t('Check'),
        title: t('Check a condition'),
        ...(shortConditions(step.conditions_serialized) ?? { text: '' }),
      };
    case 'switch':
      return {
        icon: 'paths',
        tone: 'check',
        kind: t('Check'),
        title: t('Split into several paths'),
        text: (step.cases ?? []).map((c) => caseName(c.key, c.label)).join(', '),
      };
    case 'foreach':
      return {
        icon: 'repeat',
        tone: 'loop',
        kind: t('Repeat'),
        title: t('Repeat for each item'),
        text: step.list ? variableLabel(step.list) : '',
      };
    case 'approval':
      return {
        icon: 'shield',
        tone: 'check',
        kind: t('Check'),
        title: t('Ask for approval'),
        text: [plain(String(settings.title ?? '')), decides(settings)].filter(Boolean).join('\n'),
      };
    case 'stop':
      return { icon: 'stop', tone: 'stop', kind: t('End'), title: t('Stop here'), text: inLoop ? t('Ends the whole workflow') : '' };
    default:
      return { icon: 'bolt', tone: 'other', kind: '', title: t('Unknown step'), text: '' };
  }
}

function decides(settings: Record<string, unknown>): string {
  const decider = deciderOf(settings);
  return decider === null ? '' : `${t('Who decides')}: ${optionName(decider.source, decider.value) ?? decider.value}`;
}

/**
 * "Disable Product" for the action "Enable or Disable Product" that disables, null for its usual
 * name. The server has the same rule for lists and messages, see StepNames::getNameOfAction().
 */
export function nameOfAction(form: ConfigField[], settings: Record<string, unknown>): { title: string; field: string } | null {
  const all = { ...Object.fromEntries(form.map((f) => [f.name, f.default])), ...settings };
  for (const field of form) {
    const value = all[field.name];
    if (value === undefined || value === null || typeof value === 'object' || !isShown(field.depends, all)) {
      continue;
    }
    const text = String(value).trim();
    const option = field.options?.find((o) => String(o.value) === text);
    const title = option?.step_title ?? field.step_title ?? '';
    if (title !== '' && (field.type === 'boolean' ? isTurnedOn(value) : text !== '' && !text.includes('{{'))) {
      return { title: title.replace('%1', option?.label ?? text), field: field.name };
    }
  }
  return null;
}

/** A step somebody gave a name still says what it does. */
export function withOwnName(card: Described, name: string | undefined): Described {
  return name
    ? { ...card, title: name, kind: card.facts === undefined ? card.title : card.kind, text: [card.facts, card.text].filter(Boolean).join(' · ') }
    : card;
}

/** Schedules in words, by how they are stored. The shop says them one at a time, see useShop() and Editor. */
const schedules = new Map<string, string>();

export const setScheduleText = (triggerRef: string, text: string): void => void schedules.set(triggerRef, text);

export const hasScheduleText = (triggerRef: string): boolean => schedules.has(triggerRef);

export interface TriggerFields {
  triggerType: string;
  triggerRef: string;
  entityType: string;
  conditions: string | null;
  /** Doc.startConfig */
  config?: Record<string, unknown>;
}

/** What decides when it starts: "Cart left for 3 hours", or "Products from an import don't start it." */
function hintOf(trigger: TriggerMeta | undefined, own: Record<string, unknown>): string | undefined {
  const [field] = trigger?.fields ?? [];
  const value = field && String(own[field.name] || field.placeholder || '');
  return field && value && trigger?.summary ? ((value === '1' && trigger.summaryOne) || trigger.summary).replace(`{${field.name}}`, value) : trigger?.note?.text;
}

function segmentLabel(config: MountConfig, code: unknown): string {
  if (!code) return '';
  const options = config.segments?.options;
  return options?.find((option) => option.value === code)?.label ?? (options ? t('Choose a different segment') : t('Saved segment'));
}

export function describeTrigger(fields: TriggerFields, config: MountConfig): Described {
  const only = shortConditions(fields.conditions, '', (text) => `${t('Only if')} ${text}`);
  const records = config.workflowOptions.entityTypes.find((o) => o.value === fields.entityType && o.value !== 'none')?.label;
  if (fields.triggerType === 'schedule') {
    return {
      icon: 'calendar',
      tone: 'start',
      kind: t('Starts'),
      title: fields.triggerRef === '' ? t('On a schedule') : (schedules.get(fields.triggerRef) ?? config.scheduleDescription ?? t('On a schedule')),
      ...(only ?? { text: records ? `${t('For each:')} ${records}` : '' }),
    };
  }
  if (fields.triggerType === 'manual') {
    return { icon: 'hand', tone: 'start', kind: t('Starts'), title: t('When you start it yourself'), ...(only ?? { text: records ? `${t('For:')} ${records}` : '' }) };
  }
  const trigger = config.triggers.find((tr) => tr.event === fields.triggerRef);
  const hint = isSegmentStart(fields.triggerRef)
    ? segmentLabel(config, fields.config?.segment) || t('Choose a customer segment')
    : hintOf(trigger, fields.config ?? {});
  return {
    icon: iconOf(fields.triggerRef),
    tone: 'start',
    kind: t('Starts when'),
    title: trigger?.label ?? fields.triggerRef,
    // Whoever takes over the workflow has to see both
    ...(only ? { ...only, more: [only.more, hint].filter(Boolean).join(' · ') || undefined } : { text: hint ?? trigger?.description ?? '' }),
  };
}

export function triggerLabel(triggers: readonly TriggerMeta[], event: string): string {
  return triggers.find((tr) => tr.event === event)?.label ?? event;
}

/** What merchants look for most comes first. */
const GROUP_ORDER = ['Sales', 'Cart', 'Customer', 'Catalog', 'Marketing', 'Notify'];

/** What a new workflow is called until somebody finds a better name. */
export function nameForTrigger({ triggerType, triggerRef }: { triggerType: string; triggerRef: string }, triggers: readonly TriggerMeta[]): string {
  if (triggerType === 'event') {
    return triggerLabel(triggers, triggerRef);
  }
  return triggerType === 'schedule' ? t('Scheduled workflow') : t('Workflow to start yourself');
}

export function groupRank(group: string): number {
  return GROUP_ORDER.includes(group) ? GROUP_ORDER.indexOf(group) : GROUP_ORDER.length;
}

/** The same event can be declared for several kinds of records. It's offered once. */
export function triggerGroups(triggers: readonly TriggerMeta[]): Array<{ label: string; triggers: TriggerMeta[] }> {
  const groups = new Map<string, TriggerMeta[]>();
  const seen = new Set<string>();
  for (const trigger of [...triggers].sort((a, b) => groupRank(a.group ?? '') - groupRank(b.group ?? ''))) {
    if (trigger.event !== '' && !seen.has(trigger.event)) {
      seen.add(trigger.event);
      const label = trigger.group ? groupLabel(trigger.group) : t('Other');
      groups.set(label, [...(groups.get(label) ?? []), trigger]);
    }
  }
  return [...groups].map(([label, list]) => ({ label, triggers: list }));
}

/**
 * The most telling settings of an action: who, what, how much.
 *
 * @param said the one that its title says already
 */
function summarizeSettings(action: PaletteAction, settings: Record<string, unknown>, said?: string): Pick<Described, 'text' | 'more' | 'full'> {
  const parts: string[] = [];
  if (action.code === 'notify.webhook') {
    return { text: httpSummary(settings) };
  }
  if (groupedReport(action.code)) {
    if (settings.report_mode === 'query') {
      const selection = queryShape({ type: 'action', action: action.code, config: settings });
      if (!selection) return { text: t('Analytics query') };
      const labels = action.configForm.find((field) => field.name === 'query')?.analytics;
      const names = selection.measures.map((key) => action.itemFields?.[labels?.aliases[key] ?? key] ?? key);
      const group = action.configForm.find((field) => field.name === 'group_by')?.options?.find((o) => o.value === selection.dimension)?.label;
      return { text: [names.join(', '), group && t('By %1').replace('%1', group)].filter(Boolean).join('\n') };
    }
    const all = withDefaults(action.configForm, settings);
    const option = (name: string): string => {
      const field = action.configForm.find((f) => f.name === name);
      return field ? settingInWords(field, all[name]) : '';
    };
    const dates = all.period === 'custom' ? [all.from, all.to].filter(Boolean).join(' – ') : option('period');
    const order = [option('sort'), all.direction === 'asc' ? '↑' : '↓'].join(' ');
    return { text: [[option('group_by'), order].filter(Boolean).join(' · '), dates].filter(Boolean).join('\n') };
  }
  if (action.code === 'data.sales_figures') {
    const all = withDefaults(action.configForm, settings);
    const period = (name: 'period' | 'comparison'): string => {
      const field = action.configForm.find((f) => f.name === name);
      if (!field || !all[name] || all[name] === 'none') return '';
      if (all[name] === 'custom') {
        const prefix = name === 'period' ? '' : 'comparison_';
        const days = [all[prefix + 'from'], all[prefix + 'to']];
        if (days.every(Boolean)) return days.join(' – ');
      }
      return settingInWords(field, all[name]);
    };
    const other = period('comparison');
    return { text: [period('period'), other && t('vs. %1').replace('%1', other)].filter(Boolean).join('\n') };
  }
  if (action.code.startsWith('data.find_')) {
    const count = countsOnly(action.code, settings);
    const result = count
      ? t('Count all matches')
      : (settings.result === 'with_lines' ? t('Up to %1 with line items') : t('Up to %1 of them'))
          .replace('%1', shownNumber(String(settings.limit ?? 10), 'number'));
    const summary = (text: string): string => `${text}\n${result}`;
    return shortConditions(settings.conditions as string | undefined, action.code, summary) ?? { text: count ? result : summary(t('All of them')) };
  }
  const all = withDefaults(action.configForm, settings);
  if (action.code === 'product.assign_websites') {
    const sites = action.configForm.find((f) => f.name === 'website_ids');
    const target = action.configForm.find((f) => f.name === 'target');
    const label = target && all.target !== 'product' ? optionLabels(target, String(all.target)) : '';
    const sku = all.target !== 'variant' && all.sku ? plain(String(all.sku)) : '';
    const names = sites && all.website_ids ? optionLabels(sites, String(all.website_ids)) : '';
    return { text: [[label, sku].filter(Boolean).join(' · '), names].filter(Boolean).join('\n') };
  }
  // A choice that only decides which fields there are, such as "HTML", tells less than these fields
  const decides = (name: string): boolean => action.configForm.some((f) => name in (f.depends ?? {}));
  for (const field of action.configForm.filter((f) => isShown(f.depends, all) && f.name !== said && !decides(f.name))) {
    const value = settings[field.name];
    const isUsual = String(value) === String(field.default ?? '');
    if (value !== undefined && value !== null && value !== false && !isUsual && field.type !== 'secret') {
      parts.push(...[settingInWords(field, value)].filter(Boolean));
    }
    if (parts.length === 2) {
      break;
    }
  }
  return { text: parts.join(' · ') };
}

/** A bare "continue" can be misleading. Say which responses the choice applies to. */
function httpSummary(settings: Record<string, unknown>): string {
  const method = String(settings.method || 'POST').toUpperCase();
  const url = String(settings.url ?? '').trim();
  let destination = '';
  if (url) {
    try {
      const { protocol, host } = new URL(url);
      if (['https:', 'http:'].includes(protocol) && !/[{}%]/.test(host)) destination = host;
    } catch {
      // The address may still be a template or only partly typed.
    }
  }
  const policy = (group: string, value: unknown): string => {
    const choice = value === 'fail' ? t('Stop') : value === 'continue' ? t('Continue') : value === 'retry' ? t('Retry') : '';
    return choice ? group + ' → ' + choice : '';
  };
  const choices = [policy('4xx', settings.on_client_error), policy('5xx/429', settings.on_server_error)].filter(Boolean);
  const retries = settings.on_client_error === 'retry' || !settings.on_server_error || ['auto', 'retry'].includes(String(settings.on_server_error));
  if (settings.retry_window === 'day' && retries) {
    choices.push(t('Up to 24 hours'));
  }
  return [[method, destination].filter(Boolean).join(' '), choices.join(' · ')].filter(Boolean).join('\n');
}

function settingInWords(field: ConfigField, value: unknown): string {
  if (value === true) {
    return field.label;
  }
  if (field.type === 'tags') {
    return splitTags(value).map(plain).join(', ');
  }
  if (field.type === 'variable') {
    return variableLabel(String(value));
  }
  if (field.options) {
    return optionLabels(field, String(value));
  }
  if (field.options_search) {
    return chosenIn(field, value).map((v) => optionName(field.options_search?.source ?? '', v)).filter(Boolean).join(', ');
  }
  if (field.type === 'conditions') {
    return '';
  }
  const number = numberOf(field);
  const text = plain(number === null ? String(value) : numberInWords(String(value), number));
  // "7", "24-MB01" or "[Customer email]" alone could be anything
  return number !== null || /^[^\s@]*\d[^\s@]*$/.test(text) || (!field.required && /^\[[^\]]*\]$/.test(text)) ? `${field.label}: ${text}` : text;
}

function optionLabels(field: ConfigField, value: string): string {
  return value
    .split(',')
    .map((v) => field.options?.find((o) => String(o.value) === v.trim())?.label ?? v)
    .join(', ');
}

/** Text with its variables replaced by their names, without markup. */
export function plain(text: string): string {
  return text
    .replace(/\{\{\s*([^}|]+?)\s*(?:\|[^}]*)?\}\}/g, (_, path: string) => `[${variableLabel(path)}]`)
    .replace(/\{%.*?%\}/g, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

// ---- conditions in words ---------------------------------------------------

function operatorWords(operator: string, isDate = false): string {
  const dates: Record<string, string> = { '>': t('is after'), '<': t('is before'), '>=': t('is on or after'), '<=': t('is on or before') };
  if (isDate && operator in dates) {
    return dates[operator];
  }
  const words: Record<string, string> = { empty: t('is empty'), '!empty': t('is not empty') };
  return fallbackOperators().find((o) => o.value === operator)?.label ?? words[operator] ?? operator;
}

interface RawCondition {
  type?: unknown;
  attribute?: unknown;
  relation?: unknown;
  operator?: unknown;
  value?: unknown;
  aggregator?: unknown;
  conditions?: unknown;
}

/** "Order total is at least 1,000 and Status is processing", or null for none. */
export function describeConditions(serialized: string | null | undefined, scope = ''): string | null {
  return sentence(parsed(serialized), scope) || null;
}

/** Each condition on a line of its own, or null for none. */
export function listConditions(serialized: string | null | undefined, scope = ''): string | null {
  const conditions = shortConditions(serialized, scope);
  return conditions && (conditions.full ?? conditions.text);
}

/** So many conditions are always on a card, or a few more as long as they fit. */
const CONDITIONS = 3;
const LINES = 5;
/** Characters in a line of a card. */
const LINE = 36;

/** The conditions that fit on a card, one below the other, and how many more there are. */
function shortConditions(serialized: string | null | undefined, scope = '', whole = (text: string): string => text): Pick<Described, 'text' | 'more' | 'full'> | null {
  const root = parsed(serialized);
  const all = root === null ? '' : sentence(root, scope);
  if (root === null || all === '') {
    return null;
  }
  const parts = Array.isArray(root.conditions) ? (root.conditions as RawCondition[]).map((c) => sentence(c, scope)).filter(Boolean) : [];
  if (parts.length < 2) {
    return { text: whole(all) };
  }
  const word = root.aggregator === 'any' ? t('or') : t('and');
  const list = (count: number): string => whole(`${String(root.value ?? '1') === '0' ? `${t('not:')} ` : ''}${parts.slice(0, count).join(`\n${word} `)}`);
  const lines = (count: number): number => list(count).split('\n').reduce((sum, line) => sum + Math.ceil(line.length / LINE), 0);
  let shown = parts.length;
  while (shown > CONDITIONS && lines(shown) > LINES) {
    shown--;
  }
  return shown < parts.length ? { text: list(shown), more: t('+%1 more').replace('%1', String(parts.length - shown)), full: list(parts.length) } : { text: list(shown) };
}

function parsed(serialized: string | null | undefined): RawCondition | null {
  try {
    return typeof serialized === 'string' ? (JSON.parse(serialized) as RawCondition) : null;
  } catch {
    return null;
  }
}

function sentence(node: RawCondition | null, scope: string): string {
  if (node === null || typeof node !== 'object') {
    return '';
  }
  if (typeof node.relation === 'string') {
    return related(node, node.relation, scope);
  }
  if (Array.isArray(node.conditions)) {
    const parts = (node.conditions as RawCondition[]).map((c) => sentence(c, scope)).filter((s) => s !== '');
    const text = parts.join(node.aggregator === 'any' ? ` ${t('or')} ` : ` ${t('and')} `);
    return String(node.value ?? '1') === '0' && text !== '' ? `${t('not:')} ${text}` : text;
  }
  const attribute = String(node.attribute ?? '');
  if (attribute === '') {
    return '';
  }
  const type = String(node.type ?? '');
  const operator = String(node.operator ?? '==');
  const number = numberKind(scope, type, attribute);
  const day = /^\d{4}-\d\d-\d\d$/.test(String(node.value)) ? dateExample(String(node.value), 'medium') : '';
  const value =
    day ||
    (Array.isArray(node.value) ? node.value.map(String) : number !== null && !/\(\)$/.test(operator) ? [String(node.value ?? '')] : String(node.value ?? '').split(','))
      .map((v) => (number === null ? conditionValue(scope, type, attribute, v.trim()) : numberInWords(v.trim(), number)))
      .join(', ');
  const name = conditionName(scope, type, attribute) ?? variableLabel(attribute);
  const distance = /^([<>]=?|[=!]=)$/.test(operator) ? /^([+-])\s*(\d+)\s+(minute|hour|day|week|month|year)s?$/i.exec(value.replace(/^(\d+ \w+) ago$/i, '-$1')) : null;
  if (distance) {
    const [, direction, count, unit] = distance;
    const past = direction === '-';
    // "at most -3 days" means three days or longer ago
    const words = /^[=!]/.test(operator) ? operatorWords(operator) : operator.startsWith('<') === past ? t('is more than') : t('is less than');
    return `${name} ${words} ${(past ? t('%1 ago') : t('%1 from now')).replace('%1', timeSpan(Number(count), unit))}`;
  }
  const today = { today: t('today'), yesterday: t('yesterday'), tomorrow: t('tomorrow') }[value.toLowerCase()];
  return `${name} ${conditionComparison(scope, type, attribute, operator) ?? operatorWords(operator, day !== '' || today !== undefined)}${/empty$/.test(operator) ? '' : ` ${today ?? (plain(value) || '…')}`}`;
}

/** "Other orders with the same email: at least one with Status is complete" */
function related(node: RawCondition, relation: string, scope: string): string {
  if (relation === '') {
    return '';
  }
  const name = upperFirst(conditionName(scope, String(node.type ?? ''), relation) ?? variableLabel(relation));
  if (String(node.value ?? '1') === '0') {
    return `${name}: ${t('none')}`;
  }
  const inner = sentence({ aggregator: node.aggregator, conditions: node.conditions ?? [] }, scope);
  return inner === '' ? `${name}: ${t('at least one')}` : `${name}: ${inner}`;
}

export function upperFirst(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1);
}

/** Every kind of condition a workflow uses, for loading its names. */
export function usedConditions(conditions: string | null, steps: StepNode[], entityType: string): Array<{ scope: string; entity: string; type: string }> {
  const used = new Map<string, { scope: string; entity: string; type: string }>();
  const collect = (serialized: unknown, scope: string, entity: string): void => {
    if (typeof serialized === 'string' && serialized !== '') {
      for (const type of collectNodeTypes(parseConditionTree(serialized).root)) {
        used.set(`${scope}/${type}`, { scope, entity, type });
      }
    }
  };
  collect(conditions, '', entityType);
  for (const step of steps) {
    collect(step.conditions_serialized, '', entityType);
    (step.cases ?? []).forEach((c) => collect(c.conditions_serialized, '', entityType));
    if (step.action?.startsWith('data.')) {
      collect(step.config?.conditions, step.action, step.action);
    }
  }
  return [...used.values()];
}
