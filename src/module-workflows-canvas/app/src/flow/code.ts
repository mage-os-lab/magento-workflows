/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { Variable } from './variables';

export type Fields<T> = Array<[string, T]>;
export type Result = string | [Record<string, string>];

export const scalarTypes = (): Record<string, string> => ({
  string: t('Text'),
  integer: t('Whole number'),
  number: t('Number'),
  boolean: t('True or false'),
});

export const resultTypes = (): Record<string, string> => ({
  ...scalarTypes(),
  'string[]': t('List of texts'),
  'integer[]': t('List of whole numbers'),
  'number[]': t('List of numbers'),
  'boolean[]': t('List of true or false values'),
  rows: t('List of rows'),
});

const object = (value: unknown): value is Record<string, unknown> => !!value && typeof value === 'object' && !Array.isArray(value);
const column = (kind: unknown): boolean => typeof kind === 'string' && Object.keys(scalarTypes()).includes(kind);

function result(value: unknown): value is Result {
  if (typeof value === 'string') return column(value.endsWith('[]') ? value.slice(0, -2) : value);
  return Array.isArray(value) && value.length === 1 && object(value[0]) && Object.values(value[0]).every(column);
}

/** Leave malformed or newer formats intact for repair in a plain text field. */
function fields<T>(value: unknown, accept: (v: unknown) => v is T): Fields<T> | null {
  if (typeof value !== 'string') return null;
  try {
    const data: unknown = JSON.parse(value);
    if (object(data) && Object.values(data).every(accept)) return Object.entries(data) as Fields<T>;
  } catch {
    // An unfinished declaration can still be saved as a draft.
  }
  return null;
}

export const inputs = (value: unknown): Fields<string> | null => fields(value, (v): v is string => typeof v === 'string');
export const results = (value: unknown): Fields<Result> | null => fields(value, result);

export function columns(type: Result): string[] | undefined {
  return typeof type === 'string' ? (type.endsWith('[]') ? [] : undefined) : Object.keys(type[0]);
}

const path = /^(?:(?:trigger|steps\.[\w-]+)(?:\.[\w-]+)+|workflow\.(?:id|name|version|entity_type))$/;
export const availableInput = (v: Variable): boolean => !v.secret && path.test(v.path);

export function nextName(entries: Fields<unknown>, base: string): string {
  const names = new Set(entries.map(([name]) => name));
  let n = 1;
  while (names.has(base + n)) n++;
  return base + n;
}

const reserved = ['simulated', 'would', 'note', 'reason', 'console', 'parse_error'];
const identifiers = ['record_type', 'product_id', 'order_id', 'quote_id', 'customer_id', 'company_id'];
const allowed = (name: string): boolean => /^[a-zA-Z][a-zA-Z0-9_]{0,63}$/.test(name) && !['constructor', 'prototype'].includes(name);
const tooLarge = (value: unknown, limit: number): boolean => typeof value === 'string' && new TextEncoder().encode(value).length > limit;

/** No JavaScript runs in the browser. The server verifies the syntax and the exact return value. */
export function codeProblems(settings: Record<string, unknown>): Record<string, string> {
  const errors: Record<string, string> = {};
  const given = inputs(settings.inputs);
  const returned = results(settings.outputs);
  const nameError = t('Start names with a letter. Use up to 64 letters, numbers or underscores.');
  const malformed = t('Enter a JSON object of up to 5,000 bytes.');
  if (given === null || tooLarge(settings.inputs, 5000)) errors.inputs = malformed;
  else if (given.some(([name]) => !allowed(name))) errors.inputs = nameError;
  else if (given.some(([, value]) => !path.test(value))) errors.inputs = t('Choose a workflow value for each input.');
  if (returned === null || tooLarge(settings.outputs, 5000)) errors.outputs = malformed;
  else if (!returned.length) errors.outputs = t('Declare at least one result.');
  else {
    for (const [name, type] of returned) {
      const keys = columns(type);
      if (!allowed(name) || keys?.some((key) => !allowed(key))) errors.outputs = nameError;
      else if (reserved.includes(name)) errors.outputs = t('“%1” is reserved. Choose another name.').replace('%1', name);
      else if (Array.isArray(type) && !keys?.length) errors.outputs = t('Give each row at least one column.');
      else if (keys?.some((key) => identifiers.includes(key))) errors.outputs = t('These columns identify shop records. Use a Get step to choose the records for a loop.');
      if (errors.outputs) break;
    }
  }
  if (tooLarge(settings.code, 50000)) errors.code = t('Keep the function within 50,000 bytes.');
  return errors;
}

export function codeExample(order: boolean): Record<string, string> {
  return order ? {
    inputs: '{"units":"trigger.total_qty_ordered"}',
    outputs: '{"cartons":"integer"}',
    code: [
      'export default function main(input) {',
      '  const qty = Number(input.units);',
      '  if (qty < 1 ||',
      '      !Number.isInteger(qty)) {',
      '    throw new Error();',
      '  }',
      '  return { cartons: Math.ceil(qty / 6) };',
      '}',
    ].join('\n'),
  } : {
    inputs: '{"name":"workflow.name"}',
    outputs: '{"label":"string"}',
    code: 'export default function main(input) {\n  return { label: input.name.toUpperCase() };\n}',
  };
}
