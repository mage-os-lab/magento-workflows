/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { expiredAt, overlongWaits } from './waitPaths';
import { codeProblems } from './code';
import { isEmail, notifyEmailError, payloadFieldError, readNotifyEmails, readPayloadFields } from '../approvalFields';
import { isShorter, isTooLong, timeSpan } from '../duration';
import { numberLabel, t } from '../i18n';
import { isBlankTree, parseConditionTree, type ConditionNode } from '../conditionTree';
import { numberKind } from '../conditionLabels';
import { isNumber, notANumber, type NumberKind } from '../numbers';
import { actionOf, formOf, isTurnedOn } from '../steps';
import type { ConfigField, Graph, MountConfig, StepNode, ValidationMessage } from '../types';
import type { Doc } from './doc';
import { connectedOutputs, findStep, isConnected, misplacedInLoops, NOT_IN_LOOPS, stepChoice, targetAt } from './flow';
import { caseName } from '../edges';
import { upperFirst } from './describe';
import { VALUE } from './pieces';
import { brokenValue, fieldWith, references } from './references';
import { isSegmentStart, segmentProblem } from './segmentRules';
import { websiteTargetProblem } from './productWebsites';
import { enclosingLoops, orderLines, stepsBefore, variableLabel } from './variables';

/** Something the merchant still has to do before the workflow can run. */
export interface Issue {
  /** null = the start of the workflow */
  step: string | null;
  text: string;
  /** false = worth a look, but doesn't stop the workflow from being turned on */
  blocking: boolean;
  /** The setting it is about: a field of the action, "conditions", "case0" … */
  field?: string;
  /** What to say right at the field, where its name doesn't have to be repeated. Without it the whole text. */
  atField?: string;
  /** Comes and goes while a form is filled in, so it's shown below the fields and doesn't move them. */
  below?: boolean;
  /** Too obvious to point out before someone tries to turn the workflow on. */
  quiet?: boolean;
  /** A point somebody ticks off, because nothing else can tell that it's done. */
  todo?: string;
  /** A condition nobody can check, so a test would only guess. */
  isCheck?: boolean;
  /** The page of the shop where it's done. */
  link?: string;
  /** Not in a step, but in the name or the settings of the workflow. */
  place?: 'name' | 'settings';
}

const PLACES: Record<string, Issue['place']> = { NAME_MISSING: 'name', WEBSITE_MISSING: 'settings' };

/** Instead of a step: about the whole workflow. */
export const NOWHERE = '';

/** @param unknown what to say about values that the start doesn't have, by path */
export function findIssues(doc: Doc, config: MountConfig, recordTypes: (stepId: string) => string[] = () => [doc.meta.entityType], unknown: Record<string, string> = {}): Issue[] {
  const issues: Issue[] = [];
  const unknownIn = (step: string | null, content: Partial<StepNode>): void =>
    references(content).forEach((path) => path in unknown && issues.push({ step, field: fieldWith(content, path), text: unknown[path], blocking: false }));
  const { meta, graph } = doc;
  if (!hasTrigger(doc)) {
    issues.push({ step: null, text: t('Choose what starts this workflow.'), blocking: true });
  } else if (!canStart(meta, config)) {
    issues.push({ step: null, text: t('This start doesn’t work any more. The extension it belongs to is missing.'), blocking: true });
  }
  if (hasTrigger(doc) && graph.nodes.length === 0) {
    issues.push({ step: null, text: t('Add at least one step.'), blocking: true, quiet: true });
  }
  const start = meta.triggerType === 'event' ? config.triggers.find((trigger) => trigger.event === meta.triggerRef) : undefined;
  for (const field of start?.fields ?? []) {
    const value = String(doc.startConfig[field.name] ?? '').trim();
    const { min, max } = field;
    if (isSegmentStart(meta.triggerRef) && field.name === 'segment' && !value && doc.triggerSuggestion?.segment) {
      const text = t('Review the suggested conditions or choose a saved segment.');
      issues.push({ step: null, field: field.name, text, atField: text, blocking: true });
    } else if (value === '' && !field.placeholder) {
      issues.push({ step: null, field: field.name, text: `${t('Fill in:')} ${field.label}`, atField: t('Please fill this in.'), blocking: true });
    } else if (isSegmentStart(meta.triggerRef) && field.name === 'segment') {
      const text = segmentProblem(value, config);
      if (text) issues.push({ step: null, field: field.name, text, atField: text, blocking: true });
    } else if (field.type === 'select' && value !== '' && !field.options?.some((choice) => String(choice.value) === value)) {
      const text = t('Choose an available option.');
      issues.push({ step: null, field: field.name, text: field.label + ': ' + text, atField: text, blocking: true });
    } else if (field.type === 'integer' && value !== '' && (!/^\d+$/.test(value) || (min !== undefined && Number(value) < min) || (max !== undefined && Number(value) > max))) {
      issues.push({ step: null, field: field.name, text: `${field.label}: ${wholeNumber(min, max)}`, atField: wholeNumber(min, max), blocking: true });
    }
  }
  const wrongStart = wrongCondition(doc.conditions, '');
  if (wrongStart) {
    issues.push({ step: null, field: 'conditions', blocking: true, isCheck: true, ...wrongStart });
  }
  unknownIn(null, { conditions_serialized: doc.conditions });
  const overlong = overlongWaits(graph, config.limits?.pathWaitDays);
  const misplaced = misplacedInLoops(graph);
  for (const node of graph.nodes) {
    const add = (text: string, blocking = true): number => issues.push({ step: node.id, text, blocking });
    if (node.data.degraded) {
      add(t('The extension for this step is off or missing. Ask your administrator to restore it before turning on the workflow.'));
      continue;
    }
    if (!isConnected(graph, node.id)) {
      add(t('This step isn’t connected and never runs. Drag it onto a line.'), false);
    }
    const depth = enclosingLoops(graph, node.id).length;
    if (depth >= 2 && node.data.step.type === 'foreach') {
      add(t('Only two levels of loops are allowed. Move this loop out one level.'));
    } else if (misplaced.includes(node.id)) {
      add(
        NOT_IN_LOOPS.includes(stepChoice(node.data.step))
          ? t('This step can’t be inside a loop.')
          : t('This step is used inside and outside a loop. Separate the two paths.'),
      );
    }
    const isInLoop = depth > 0;
    for (const issue of missing(node.data.step, config, recordTypes(node.id), isInLoop ? null : doc.meta.entityType, targetAt(graph, { source: node.id, handle: 'body' }) !== null)) {
      issues.push({ step: node.id, blocking: true, ...issue });
    }
    const { step } = node.data;
    const settings = step.config ?? {};
    if (step.type === 'foreach' && step.list === 'item.lines' && orderLines(graph, enclosingLoops(graph, node.id)[0]) === false) {
      issues.push({ step: node.id, field: 'list', text: t('Choose “Records with line items and total count” in Get Orders before using this list.'), blocking: true });
    }
    if (overlong.has(node.id) && !issues.some((issue) => issue.step === node.id && issue.field === 'duration')) {
      issues.push({
        step: node.id, field: 'duration', blocking: true,
        text: t('Timed waits on this path add up to more than %1 days. Shorten a wait or use a schedule.').replace('%1', String(config.limits?.pathWaitDays)),
      });
    }
    if (step.action === 'flow.run_code') {
      for (const [field, text] of Object.entries(codeProblems(settings))) {
        if (settings[field]) issues.push({ step: node.id, field, text, blocking: true });
      }
    }
    if (isInLoop && step.action === 'notify.webhook' && settings.retry_window === 'day') {
      issues.push({ step: node.id, field: 'retry_window', text: t('A loop can only retry an item once, right away. Choose the standard setting or move this step outside.'), blocking: true });
    }
    if (step.action === 'product.assign_websites') {
      const problem = websiteTargetProblem(meta, settings);
      if (problem) issues.push({ step: node.id, field: 'target', text: problem, blocking: true });
    }
    const form = formOf(config, step.action);
    const conditions: Array<[string, unknown, string]> = [
      ['conditions', step.conditions_serialized, ''],
      ...(step.cases ?? []).map((c, i): [string, unknown, string] => [`case${i}`, c.conditions_serialized, '']),
      ...form.filter((f) => f.type === 'conditions').map((f): [string, unknown, string] => [f.name, settings[f.name], String(step.action)]),
    ];
    for (const [field, tree, scope] of conditions) {
      const wrong = typeof tree === 'string' ? wrongCondition(tree, scope) : null;
      if (wrong) {
        issues.push({ step: node.id, field, blocking: true, isCheck: true, ...wrong });
      }
    }
    for (const [field, value] of Object.entries(settings)) {
      if (step.action === 'flow.run_code' || form.some((f) => f.name === field && f.content === 'literal')) continue;
      const broken = typeof value === 'string' && !conditions.some(([name]) => name === field) ? brokenValue(value) : null;
      if (broken !== null) {
        issues.push({ step: node.id, field, text: t('“%1” isn’t a complete value. Delete it, or pick the value with “+”.').replace('%1', broken), blocking: true });
      }
    }
    for (const path of references(node.data.step)) {
      const source = /^steps\.([^.]+)/.exec(path)?.[1];
      const field = fieldWith(step, path);
      if (source !== undefined && !stepsBefore(graph, node.id).includes(source)) {
        issues.push({ step: node.id, field, text: t('“%1” comes from a step that doesn’t run before this one.').replace('%1', variableLabel(path)), blocking: true });
        break;
      }
      if (source !== undefined && expiredAt(graph, node.id).has(source)) {
        const title = doc.labels[source]?.title || actionOf(config, findStep(graph, source)?.data.step.action)?.label || source;
        issues.push({ step: node.id, field, text: t('Repeat “%1” after the wait and use its new result.').replace('%1', title), blocking: true });
        break;
      }
      if ((path === 'loop.parent' || path === 'loop.parent_index' || path.startsWith('loop.parent.')) && depth < 2) {
        issues.push({ step: node.id, field, text: t('“Outer item” is only available in the second loop.'), blocking: true });
        break;
      }
      if ((path === 'item' || path.startsWith('item.')) && !isInLoop) {
        issues.push({ step: node.id, field, text: t('Uses “Current item”, but isn’t inside a loop.'), blocking: true });
        break;
      }
    }
    unknownIn(node.id, step);
    // Said last, when the check itself is ready
    if (['branch', 'switch'].includes(step.type) && connectedOutputs(graph, node.id).length === 0 && !issues.some((i) => i.step === node.id)) {
      issues.push({ step: node.id, text: t('Nothing happens after this check yet. Add a step below one of its paths.'), blocking: false, below: true });
    }
  }
  return issues;
}

const wholeNumber = (min = 0, max?: number): string =>
  (max === undefined ? t('Enter a whole number, at least %1.') : t('Enter a whole number from %1 to %2.')).replace('%1', numberLabel(min)).replace('%2', numberLabel(max ?? 0));

/** An extension that was removed takes its triggers along, or all schedules. */
function canStart({ triggerType, triggerRef }: Doc['meta'], { triggers, endpoints }: MountConfig): boolean {
  switch (triggerType) {
    case 'event':
      return triggers.some((trigger) => trigger.event === triggerRef && trigger.available !== false);
    case 'schedule':
      return Boolean(endpoints.schedulePreview);
    default:
      return true;
  }
}

export function hasTrigger(doc: Doc): boolean {
  return doc.meta.entityType !== '' && (doc.meta.triggerType === 'manual' || doc.meta.triggerRef !== '');
}

/** The server names steps by their key: Step "s1": … People know them by their title. */
export function withTitles(text: string, titleOf: (key: string) => string | null): string {
  const lead = /^[^"„“”«»:]*["„“”«»]([\w-]+)["“”«»]\s*:\s*(?=\S)/.exec(text);
  const rest = lead && titleOf(lead[1]) !== null ? upperFirst(text.slice(lead[0].length)) : text;
  return rest.replace(/["„“”«»]([\w-]+)["“”«»]/g, (found, key: string) => {
    const title = titleOf(key);
    return title === null ? found : `“${title}”`;
  });
}

/** Empty fields and unfinished conditions. The editor says so itself, right away and in its own words. */
const SAID_ALREADY = ['TRIGGER_CONFIG_INVALID', 'TRIGGER_OFF', 'STEP_INCOMPLETE', 'CONDITION_EMPTY', 'STEPS_MISSING', 'WAIT_TOO_LONG'];

/**
 * Findings of the server the editor hasn't reported itself.
 *
 * @param checked what the server looked at. What changed since then waits for the next answer.
 * @param links where something is set up, by the code of the message
 */
export function addServerFindings(issues: Issue[], messages: ValidationMessage[], doc: Doc, titleOf: (key: string) => string = (key) => key, checked: Doc = doc, links: Record<string, string | undefined> = {}): Issue[] {
  if (!hasTrigger(doc) || doc.graph.nodes.length === 0) {
    return issues; // it would only repeat that the workflow is unfinished
  }
  const known = new Set(doc.graph.nodes.map((n) => n.id));
  const covered = new Set(issues.map((i) => i.step));
  const blocked = new Set(issues.filter((i) => i.blocking).map((i) => i.step));
  const isCurrent = (key: string | null): boolean =>
    key === null
      ? doc.conditions === checked.conditions && doc.meta.triggerRef === checked.meta.triggerRef && doc.startConfig === checked.startConfig
      : findStep(doc.graph, key)?.data.step === findStep(checked.graph, key)?.data.step && pathsOf(doc.graph, key) === pathsOf(checked.graph, key);
  return [
    ...issues,
    ...messages
      .filter((m) => isCurrent(m.step_key) && !(SAID_ALREADY.includes(m.code) && (m.step_key === null || known.has(m.step_key))))
      .map((m) => ({
        step: m.step_key !== null && known.has(m.step_key) ? m.step_key : null,
        text: withTitles(m.message, (key) => (known.has(key) ? titleOf(key) : null)),
        blocking: m.severity === 'error',
        ...(PLACES[m.code] ? { place: PLACES[m.code] } : {}),
        ...(links[m.code] ? { link: links[m.code] } : {}),
        // Without a field it comes and goes below the form. Without the permission nothing can be typed there, and this says why.
        ...(m.field ? { field: m.field } : { below: !(m.code in links) && m.code !== 'ACTION_UNAUTHORIZED' }),
      }))
      .filter((i) => !(i.blocking ? blocked : covered).has(i.step)),
  ];
}

/** Where a step leads to. "Nothing happens after this check" is over as soon as there is a step. */
const pathsOf = (graph: Graph, id: string): string =>
  graph.edges
    .filter((e) => e.source === id)
    .map((e) => `${e.sourceHandle}>${e.target}`)
    .sort()
    .join();

type Missing = Pick<Issue, 'text' | 'field' | 'atField'> & { blocking?: boolean };

/** What can be said about a value without asking the shop, in the words of the shop. */
function wrongValue(field: ConfigField, value: string, settings: Record<string, unknown>): string | null {
  if (field.options || field.options_search) {
    return null;
  }
  if (takesEmail(field)) {
    const wrong = value.replace(VALUE, '\u0000').split(/[,;\s]+/).find((part) => part !== '' && !part.includes('\u0000') && !isEmail(part));
    return wrong === undefined ? null : t('"%1" is not an email address.').replace('%1', wrong);
  }
  if (field.content === 'address' && !value.trim().startsWith('{{')) {
    if (!/^https?:\/\/[^\s/]/i.test(value.trim())) {
      return t('Enter a whole address, such as https://example.com/orders.');
    }
    return /^http:/i.test(value.trim()) && !isTurnedOn(settings.allow_http) ? t('The address must start with https://. For http://, allow it in the step and in the configuration.') : null;
  }
  return numberOf(field) !== null && !isNumber(value) && !value.includes('{{') ? notANumber(value) : null;
}

/** Forms don't say so, but their example or their name does. */
export const takesEmail = ({ type, name, placeholder, format }: ConfigField): boolean => format === 'emails' || (type === 'text' && (/^[^\s@]+@[^\s@]+$/.test(placeholder ?? '') || /(^|_)(email|reply_to)$/.test(name)));

/** Fields where something is chosen instead of typed. */
const CHOSEN = ['select', 'multiselect', 'secret', 'variable'];

/** @param record what the workflow runs for, null in a loop: its items bring records of their own */
function missing(step: StepNode, config: MountConfig, recordTypes: string[], record: string | null, connected: boolean): Missing[] {
  const form = formOf(config, step.action);
  const settings = withDefaults(form, step.config ?? {});
  const empty = (value: unknown): boolean => value === undefined || value === null || String(value).trim() === '';
  const choose = (field: string, text: string): Missing => ({ field, text, atField: t('Please choose.') });
  const days = config.limits?.waitDays;
  const tooLong = (field: string): Missing[] =>
    days !== undefined && isTooLong(String(settings[field] ?? ''), days, Boolean(settings.business_days))
      ? [{ field, text: t('A step can wait for %1 days at most. Choose a shorter time.').replace('%1', String(days)), atField: t('At most %1').replace('%1', timeSpan(days, 'days')) }]
      : [];
  switch (step.type) {
    case 'action': {
      const action = actionOf(config, step.action);
      const result = form
        .filter((f) => f.required && isShown(f.depends, settings))
        // A required switch is a confirmation, such as "Yes, delete the product"
        .filter((f) => (f.type === 'boolean' ? !isTurnedOn(settings[f.name]) : empty(settings[f.name])))
        .map((f): Missing =>
          f.type === 'boolean'
            ? { field: f.name, text: `${t('Turn on:')} ${f.label}`, atField: t('Please turn this on.') }
            : f.options || f.options_search || CHOSEN.includes(f.type)
              ? choose(f.name, `${t('Choose:')} ${f.label}`)
              : {
                  field: f.name,
                  text: step.action === 'notify.email' && f.name === 'to' ? t('Who should get the email?') : `${t('Fill in:')} ${f.label}`,
                  atField: t('Please fill this in.'),
                },
        );
      if (step.action === 'data.customer_segment') {
        const problem = segmentProblem(settings.segment, config);
        if (problem) result.push({ field: 'segment', text: problem });
      }
      for (const f of form.filter((f) => isShown(f.depends, settings) && !empty(settings[f.name]))) {
        const problem = wrongValue(f, String(settings[f.name]), settings);
        if (problem !== null) {
          result.push({ field: f.name, text: problem });
        }
      }
      for (const f of form.filter((f) => f.record && record !== null && f.record !== record && isShown(f.depends, settings) && empty(settings[f.name]))) {
        result.push({ field: f.name, text: f.without_record ?? `${t('Fill in:')} ${f.label}` });
      }
      if (action && action.applicableEntities.length > 0 && !action.applicableEntities.some((e) => recordTypes.includes(e))) {
        result.unshift({ text: t('This step doesn’t work with the chosen start.') });
      }
      return result;
    }
    case 'branch':
      return hasConditions(step.conditions_serialized) ? [] : [{ field: 'conditions', text: t('Add a condition to check.'), atField: t('Please add one.') }];
    case 'delay':
      return tooLong('duration');
    case 'wait':
      return [
        ...(empty(settings.event)
          ? [choose('event', t('Choose what to wait for.'))]
          : config.triggers.some((trigger) => trigger.event === settings.event && trigger.available !== false)
            ? []
            : [{ field: 'event', text: t('What it waits for never comes any more: the extension that sends it is missing. Choose something else.') }]),
        ...tooLong('timeout'),
      ];
    case 'approval': {
      const rows = readPayloadFields(settings.payload_fields);
      const wrongEmail = readNotifyEmails(settings.notify_emails).map(notifyEmailError).find((error) => error !== null);
      const wrongDetail = rows.map((_, i) => payloadFieldError(rows, i)).find((error) => error !== null);
      return [
        ...(config.approvalsAvailable ? [] : [{ text: t('This step isn’t available in your shop any more. Delete it or install its extension.') }]),
        ...(empty(settings.title) ? [{ field: 'title', text: `${t('Fill in:')} ${t('Question')}`, atField: t('Please fill this in.') }] : []),
        ...tooLong('timeout'),
        ...(!empty(settings.remind_every) && !isShorter(settings.remind_every, settings.timeout) && isShorter('PT0M', settings.timeout)
          ? [{ field: 'remind_every', text: t('Nobody is asked again: the time is up before that. Choose a shorter time.'), blocking: false }]
          : []),
        ...(wrongEmail ? [{ field: 'notify_emails', text: `${t('Tell these people by email')}: ${wrongEmail}`, atField: wrongEmail }] : []),
        ...(wrongDetail ? [{ field: 'payload_fields', text: `${t('Ask for more details')}: ${wrongDetail}`, atField: wrongDetail }] : []),
      ];
    }
    case 'foreach':
      return [...(empty(step.list) ? [choose('list', t('Choose the list to go through.'))] : []), ...(!connected ? [{ text: t('Add a step inside the loop.') }] : [])];
    case 'switch':
      return (step.cases ?? []).flatMap((c, i) =>
        hasConditions(c.conditions_serialized) ? [] : [{ field: `case${i}`, text: `${t('Add a condition to this path:')} ${caseName(c.key, c.label)}`, atField: t('Please add one.') }],
      );
    default:
      return [];
  }
}

/** A field for a number. An example like "25.00" says so, too, where a value can stand for it. */
export function numberOf({ type, kind, placeholder }: Pick<ConfigField, 'type' | 'kind' | 'placeholder'>): NumberKind | null {
  if (kind === 'money' || kind === 'number') {
    return kind;
  }
  const example = type === 'text' && /^\d+(\.\d\d)?$/.test(placeholder ?? '') ? placeholder : undefined;
  return example?.includes('.') ? 'money' : ['number', 'integer'].includes(type) || example !== undefined ? 'number' : null;
}

/** What a form shows: the settings, and the defaults where nothing is set. */
export function withDefaults(form: Array<Pick<ConfigField, 'name' | 'default' | 'default_if_set'>>, settings: Record<string, unknown>): Record<string, unknown> {
  return { ...Object.fromEntries(form.map((f) => [f.name, defaultOf(f, settings)])), ...settings };
}

function defaultOf(field: Pick<ConfigField, 'default' | 'default_if_set'>, settings: Record<string, unknown>): unknown {
  const implied = Object.entries(field.default_if_set ?? {}).find(([name]) => String(settings[name] ?? '') !== '');
  return implied ? implied[1] : field.default;
}

export function isShown(depends: ConfigField['depends'], settings: Record<string, unknown>): boolean {
  return Object.entries(depends ?? {}).every(([name, values]) => [values].flat().map(String).includes(String(settings[name] ?? '')));
}

/** What keeps a condition from being checked: "number" = there is a value, but it isn't one */
export type Lack = 'subject' | 'value' | 'number';

/** @param scope whose fields they are, '' for the record or the code of a step that gets data */
export function unfinished(serialized: string | null | undefined, scope = ''): boolean {
  return wrongCondition(serialized, scope) !== null;
}

/** What to say about the first condition that isn't complete. */
function wrongCondition(serialized: string | null | undefined, scope: string): Pick<Issue, 'text' | 'atField'> | null {
  const { root } = parseConditionTree(serialized);
  const find = (node: ConditionNode): ConditionNode | undefined => (missingIn(node, isNumeric(scope)) !== null ? node : (node.children ?? []).map(find).find(Boolean));
  const wrong = root === null ? undefined : find(root);
  return wrong === undefined
    ? null
    : // The condition itself says it, too
      { text: missingIn(wrong, isNumeric(scope)) === 'number' ? notANumber(String(wrong.props.value)) : t('A condition has no value yet.'), atField: '' };
}

/** Whether a condition compares with a number, as far as the shop has said so. */
export const isNumeric =
  (scope: string) =>
  ({ props }: ConditionNode): boolean =>
    !/^!?\(\)$/.test(String(props.operator)) && numberKind(scope, String(props.type ?? ''), String(props.attribute ?? '')) !== null;

/** "is empty" and "is not empty" compare with nothing, and so does "is undefined" of Magento. */
export function needsNoValue(operator: string): boolean {
  return /empty$|^<=>$/.test(operator);
}

/** What one condition lacks: the thing to check, or what to compare it with. */
export function missingIn(node: ConditionNode, needsNumber: (node: ConditionNode) => boolean = () => false): Lack | null {
  const { props, children } = node;
  const { attribute, relation, operator, value } = props;
  if (children !== null) {
    return relation === '' ? 'subject' : null;
  }
  const isEmpty = value === undefined || value === null || (Array.isArray(value) ? value.length === 0 : String(value).trim() === '');
  if (attribute === '' || attribute === undefined || needsNoValue(String(operator))) {
    return attribute === '' ? 'subject' : null;
  }
  return isEmpty ? 'value' : needsNumber(node) && !isNumber(String(value)) && !String(value).includes('{{') ? 'number' : null;
}

function hasConditions(serialized: string | null | undefined): boolean {
  return !isBlankTree(parseConditionTree(serialized).root);
}
