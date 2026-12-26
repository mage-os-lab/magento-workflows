/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { optionsWithCurrent } from './conditionTree';
import { t } from './i18n';
import type { ApprovalPayloadField, ConfigFieldOption } from './types';

/**
 * What the approval form edits as rows: the details it asks for and the people
 * it tells. The server takes nothing else in such a row, and no empty lists, so
 * without rows the setting goes away. See approvalStep in
 * spec/workflow-definition.schema.json.
 */

/** Row key grammar, byte-identical to the server's. */
const PAYLOAD_KEY_PATTERN = /^[a-zA-Z0-9_]{1,64}$/;

/**
 * The scalar types a payload field may declare. A function (not a module
 * constant) so the labels resolve through t() after the phrase map is
 * installed at mount; the values are the schema's machine codes.
 */
export function payloadTypes(): ConfigFieldOption[] {
  return [
    { value: 'string', label: t('Text') },
    { value: 'number', label: t('Number') },
    { value: 'boolean', label: t('Yes / No') },
  ];
}

/**
 * A conservative address shape: one @, no spaces, a dotted domain. Deliberately
 * looser than a full RFC grammar (the server only requires a non-empty string)
 * so a legitimate-but-unusual address is never blocked — this is an inline
 * warning, not a gate.
 */
const EMAIL_PATTERN = /^[^\s@,]+@[^\s@,]+\.[^\s@,]+$/;

export const isEmail = (text: string): boolean => EMAIL_PATTERN.test(text);

/** The stored payload_fields, normalized into editable rows. */
export function readPayloadFields(value: unknown): ApprovalPayloadField[] {
  if (!Array.isArray(value)) {
    return [];
  }
  return value.map((entry) => {
    const row = (entry && typeof entry === 'object' ? entry : {}) as Record<string, unknown>;
    const field: ApprovalPayloadField = {
      key: typeof row.key === 'string' ? row.key : '',
      label: typeof row.label === 'string' ? row.label : '',
      type: normalizeType(row.type),
    };
    if (row.required === true) {
      field.required = true;
    }
    return field;
  });
}

/**
 * Rows -> the config value. undefined (i.e. "remove the key") for an empty list
 * because the schema requires minItems 1 when the key is present. `required` is
 * emitted only when true: absent already means "not required" (schema default),
 * so this keeps the definition minimal.
 */
export function serializePayloadFields(
  rows: readonly ApprovalPayloadField[],
): ApprovalPayloadField[] | undefined {
  if (rows.length === 0) {
    return undefined;
  }
  return rows.map((row) => {
    const out: ApprovalPayloadField = {
      key: String(row.key ?? ''),
      label: String(row.label ?? ''),
      type: normalizeType(row.type),
    };
    if (row.required === true) {
      out.required = true;
    }
    return out;
  });
}

/** A new blank row, keyed so it does not collide with an existing one. */
export function blankPayloadField(rows: readonly ApprovalPayloadField[]): ApprovalPayloadField {
  const used = new Set(rows.map((r) => String(r.key ?? '')));
  let n = rows.length + 1;
  while (used.has(`field_${n}`)) {
    n += 1;
  }
  return { key: `field_${n}`, label: '', type: 'string' };
}

/** What is wrong with a row, or null. Its key comes from the name. */
export function payloadFieldError(rows: readonly ApprovalPayloadField[], index: number): string | null {
  const row = rows[index];
  if (!row) {
    return null;
  }
  if (String(row.label ?? '') === '' || !PAYLOAD_KEY_PATTERN.test(String(row.key ?? ''))) {
    return t('Enter a name.');
  }
  return rows.some((other, i) => i !== index && other.key === row.key) ? t('Two details have the same name.') : null;
}

/**
 * The type select's options, always including the stored value so a type this
 * build does not offer cannot be silently rewritten by rendering a select.
 */
export function payloadTypeOptions(current: unknown): ConfigFieldOption[] {
  return optionsWithCurrent(payloadTypes(), String(current ?? ''));
}

/** The stored notify_emails, normalized into editable rows. */
export function readNotifyEmails(value: unknown): string[] {
  if (!Array.isArray(value)) {
    return [];
  }
  return value.map((entry) => (typeof entry === 'string' ? entry : String(entry ?? '')));
}

/** Rows -> the config value; undefined for an empty list (see above). */
export function serializeNotifyEmails(rows: readonly string[]): string[] | undefined {
  if (rows.length === 0) {
    return undefined;
  }
  return rows.map((row) => String(row ?? ''));
}

/** What is wrong with an address, or null. */
export function notifyEmailError(email: unknown): string | null {
  const value = String(email ?? '').trim();
  if (value === '') {
    return t('Enter an email address.');
  }
  if (!isEmail(value)) {
    return t('This isn’t an email address.');
  }
  return null;
}

function normalizeType(value: unknown): ApprovalPayloadField['type'] {
  // Anything unrecognized is carried through verbatim (never rewritten behind
  // the operator's back); the select offers it back via payloadTypeOptions.
  return (typeof value === 'string' && value !== ''
    ? value
    : 'string') as ApprovalPayloadField['type'];
}

/** The lists of the shop somebody who decides comes from, and the settings they belong to. Only one of them is possible. */
export const DECIDERS = [
  { name: 'assignee_role', source: 'approval_roles' },
  { name: 'assignee_user', source: 'approval_people' },
] as const;

/** Who decides, or null for everybody who may. */
export function deciderOf(settings: Record<string, unknown>): { name: (typeof DECIDERS)[number]['name']; source: string; value: string } | null {
  const [found] = DECIDERS.map((d) => ({ ...d, value: String(settings[d.name] ?? '') })).filter(({ value }) => value !== '');
  return found ?? null;
}
