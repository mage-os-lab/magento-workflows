/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useState } from 'react';
import {
  blankPayloadField,
  DECIDERS,
  deciderOf,
  notifyEmailError,
  payloadFieldError,
  payloadTypeOptions,
  readNotifyEmails,
  readPayloadFields,
  serializeNotifyEmails,
  serializePayloadFields,
} from '../approvalFields';
import { optionName, rememberOption } from '../flow/optionNames';
import type { Variable } from '../flow/variables';
import { t } from '../i18n';
import { removeAt, replaceAt } from '../listEdit';
import { plainLetters } from '../plainLetters';
import type { ApprovalPayloadField, ConfigFieldOption, MountConfig } from '../types';
import { DurationField, Field, SettingField, Toggle } from './Fields';
import { useField, useNewEntry } from './FormState';
import { Icon } from './icons';
import { SearchMenu } from './Menu';
import { PickButton, type OpenList } from './PickButton';
import { useOptionNames, useOptions } from './useOptions';

interface Props {
  settings: Record<string, unknown>;
  config: MountConfig;
  variables: Variable[];
  readOnly: boolean;
  /** Empty values are removed. */
  onChange: (values: Record<string, unknown>) => void;
}

/** What to ask, who decides, and until when. */
export function ApprovalFields({ settings, config, variables, readOnly, onChange }: Props): JSX.Element {
  const rows = readPayloadFields(settings.payload_fields);
  const emails = readNotifyEmails(settings.notify_emails);
  const people = useNewEntry<HTMLDivElement>();
  const details = useNewEntry<HTMLDivElement>();
  const wrong = { people: useField('notify_emails').problem !== undefined, details: useField('payload_fields').problem !== undefined };
  const set = (name: string, value: unknown): void => onChange({ [name]: value });
  const setRows = (next: ApprovalPayloadField[]): void => set('payload_fields', serializePayloadFields(next));
  const setEmails = (next: string[]): void => set('notify_emails', serializeNotifyEmails(next));
  const text = (name: string, label: string, required: boolean, long: boolean, help?: string): JSX.Element => (
    <SettingField
      field={{ name, label, required, type: long ? 'textarea' : 'text', help }}
      value={settings[name] ?? ''}
      config={config}
      variables={variables}
      readOnly={readOnly}
      onChange={(v) => set(name, v)}
    />
  );
  return (
    <>
      {text('title', t('Question'), true, false, t('For example “Refund this order?”'))}
      {text('instructions', t('Background for the person who decides'), false, true)}
      <DeciderField settings={settings} config={config} isTold={emails.length > 0} readOnly={readOnly} onChange={onChange} />
      <Field label={t('Tell these people by email')} name="notify_emails" group>
        {() => (
          <div className="wfe-entries" ref={people.list}>
            {readOnly && emails.length === 0 && t('None')}
            {emails.map((email, i) => (
              <div key={i} className="wfe-row" data-entry="">
                <input type="email" aria-label={`${t('Email')} ${i + 1}`} placeholder={t('name@example.com')} value={email} disabled={readOnly} aria-invalid={wrong.people && notifyEmailError(email) !== null} onChange={(e) => setEmails(replaceAt(emails, i, e.target.value))} />
                <button type="button" data-once className="wfe-iconbutton" aria-label={`${t('Remove')} ${email || `${t('Email')} ${i + 1}`}`} disabled={readOnly} onClick={() => setEmails(removeAt(emails, i))}>
                  <Icon name="close" size={14} />
                </button>
              </div>
            ))}
            {!readOnly && (
              <button
                type="button"
                data-once
                className="wfe-addrow"
                onClick={() => {
                  setEmails([...emails, '']);
                  people.added();
                }}
              >
                <Icon name="plus" size={14} />
                {t('Add email address')}
              </button>
            )}
          </div>
        )}
      </Field>
      <DurationField name="timeout" label={t('Wait for a decision for at most')} days={config.limits?.waitDays} help={t('Then it continues on “Time is up”.')} value={String(settings.timeout ?? '')} readOnly={readOnly} onChange={(v) => set('timeout', v)} />
      <Toggle label={t('Ask again if nobody has decided')} checked={Boolean(settings.remind_every)} readOnly={readOnly} onChange={(isOn) => set('remind_every', isOn ? 'P1D' : undefined)} />
      {Boolean(settings.remind_every) && (
        <DurationField name="remind_every" label={t('Ask again every')} days={config.limits?.waitDays} value={String(settings.remind_every)} readOnly={readOnly} onChange={(v) => set('remind_every', v)} />
      )}
      <Toggle label={t('A rejection needs a note')} checked={settings.reject_needs_note === true} readOnly={readOnly} onChange={(isOn) => set('reject_needs_note', isOn || undefined)} />
      <Field label={t('Ask for more details')} name="payload_fields" group help={rows.length > 0 ? t('Later steps can use the answers.') : undefined}>
        {() => (
          <div className="wfe-entries" ref={details.list}>
            {readOnly && rows.length === 0 && t('None')}
            {rows.map((row, i) => (
              <div key={i} className="wfe-row" data-entry="">
                <input type="text" aria-label={`${t('Detail')} ${i + 1}`} placeholder={t('For example “Amount”')} value={row.label} disabled={readOnly} aria-invalid={wrong.details && payloadFieldError(rows, i) !== null} onChange={(e) => setRows(replaceAt(rows, i, { ...row, label: e.target.value, key: keyFrom(e.target.value) || row.key }))} />
                <select aria-label={t('Kind')} value={row.type} disabled={readOnly} onChange={(e) => setRows(replaceAt(rows, i, { ...row, type: e.target.value as ApprovalPayloadField['type'] }))}>
                  {payloadTypeOptions(row.type).map((o) => (
                    <option key={o.value} value={o.value}>
                      {o.label}
                    </option>
                  ))}
                </select>
                <button type="button" data-once className="wfe-iconbutton" aria-label={`${t('Remove')} ${row.label || `${t('Detail')} ${i + 1}`}`} disabled={readOnly} onClick={() => setRows(removeAt(rows, i))}>
                  <Icon name="close" size={14} />
                </button>
              </div>
            ))}
            {!readOnly && (
              <button
                type="button"
                data-once
                className="wfe-addrow"
                onClick={() => {
                  setRows([...rows, blankPayloadField(rows)]);
                  details.added();
                }}
              >
                <Icon name="plus" size={14} />
                {t('Add detail')}
              </button>
            )}
          </div>
        )}
      </Field>
      <Toggle label={t('Can be decided together with others')} help={t('In the list of approvals, several can be approved or rejected at once.')} checked={settings.allow_bulk !== false} readOnly={readOnly} onChange={(isOn) => set('allow_bulk', isOn ? undefined : false)} />
    </>
  );
}

const EVERYBODY = 'everybody';

/** Everybody who is allowed to, a role, or one person. */
function DeciderField({ settings, config, isTold, readOnly, onChange }: Pick<Props, 'settings' | 'config' | 'readOnly' | 'onChange'> & { isTold: boolean }): JSX.Element {
  const { name, source, value } = deciderOf(settings) ?? { name: null, source: '', value: '' };
  useOptionNames(config, source, value === '' ? [] : [value]);
  const help = name === 'assignee_user' ? t('Gets an email with the question.') : !isTold && !readOnly ? t('They find the question in the admin. To tell them by email, add addresses below.') : undefined;
  return (
    <Field label={t('Who decides')} name={name ?? DECIDERS[0].name} required group help={help}>
      {(id) => (
        <PickButton labelledBy={id} text={value === '' ? t('Everybody who may decide') : (optionName(source, value) ?? value)} readOnly={readOnly}>
          {(list) => (
            <DeciderMenu
              {...list}
              config={config}
              chosen={name === null ? EVERYBODY : `${name} ${value}`}
              onPick={(picked) => onChange({ assignee_role: undefined, assignee_user: undefined, ...picked })}
            />
          )}
        </PickButton>
      )}
    </Field>
  );
}

function DeciderMenu({ config, chosen, onPick, onClose, ...list }: OpenList & { config: MountConfig; chosen: string; onPick: (settings: Record<string, string>) => void }): JSX.Element {
  const [query, setQuery] = useState(list.typed);
  const roles = useOptions(config, DECIDERS[0].source, query);
  const people = useOptions(config, DECIDERS[1].source, query);
  const isSearching = roles.found === null || people.found === null;
  const items = (which: 0 | 1, found: ConfigFieldOption[] | null): Array<{ key: string; label: string }> => (found ?? []).map((o) => ({ key: `${DECIDERS[which].name} ${o.value}`, label: o.label }));
  return (
    <SearchMenu
      {...list}
      label={t('Who decides')}
      placeholder={t('Search')}
      groups={
        isSearching
          ? []
          : [
              { label: '', items: query === '' ? [{ key: EVERYBODY, label: t('Everybody who may decide'), hint: t('Everyone with the permission “Approve and Reject”') }] : [] },
              { label: t('Everyone with the role'), items: items(0, roles.found) },
              { label: t('One person'), items: items(1, people.found) },
            ].filter((group) => group.items.length > 0)
      }
      chosen={chosen}
      onQuery={setQuery}
      empty={roles.failed || people.failed ? t('The list couldn’t be loaded.') : isSearching ? t('Searching…') : undefined}
      onPick={(key) => {
        onClose();
        const which = DECIDERS.findIndex(({ name }) => key.startsWith(`${name} `));
        if (which < 0) {
          onPick({});
          return;
        }
        const { name, source } = DECIDERS[which];
        const value = key.slice(name.length + 1);
        const option = [roles, people][which].found?.find((o) => String(o.value) === value);
        if (option) {
          rememberOption(source, option);
        }
        onPick({ [name]: value });
      }}
      onClose={onClose}
    />
  );
}

const keyFrom = (label: string): string => plainLetters(label).toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 64);
