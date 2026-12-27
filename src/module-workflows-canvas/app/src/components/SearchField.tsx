/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useRef, useState } from 'react';
import { createOption, messageOf } from '../flow/api';
import { parseChip } from '../flow/formats';
import { isShown, withDefaults } from '../flow/issues';
import { optionName, rememberOption } from '../flow/optionNames';
import { variableLabel } from '../flow/variables';
import { t } from '../i18n';
import { addToMultiValue, parseMultiValue, removeFromMultiValue } from '../multiValue';
import type { ConfigField, ConfigFieldOption, MountConfig } from '../types';
import { Problem, SettingField } from './Fields';
import { focusIn } from './FormState';
import { Icon } from './icons';
import { Popover, SearchMenu, type MenuGroup } from './Menu';
import { PickButton, type OpenList } from './PickButton';
import { useOptionNames, useOptions } from './useOptions';

/** Pick from a long list of the shop (customer groups, price rules, …), or create what is missing. */
export function SearchField({ id, field, multi, value, config, readOnly, onChange }: { id: string; field: ConfigField; multi: boolean; value: string; config: MountConfig; readOnly: boolean; onChange: (v: string) => void }): JSX.Element {
  const source = field.options_search?.source ?? '';
  const chosen = useMemo(() => (multi ? parseMultiValue(value) : value === '' ? [] : [value]), [multi, value]);
  const [creating, setCreating] = useState<HTMLElement | null>(null);
  useOptionNames(config, source, chosen);

  const nameOf = (v: string): string => optionName(source, v) ?? variableLabelOf(v);
  const pick = (option: ConfigFieldOption): void => {
    const v = String(option.value);
    rememberOption(source, option);
    onChange(multi ? addToMultiValue(value, v) : v);
  };
  const text = multi ? (field.placeholder ?? (chosen.length > 0 ? t('Add another') : t('Please choose'))) : chosen.length > 0 ? nameOf(chosen[0]) : (field.placeholder ?? (field.required ? t('Please choose') : t('None')));
  return (
    <div className="wfe-searchfield">
      {!(readOnly && multi) && (
        <PickButton labelledBy={id} text={text} isEmpty={multi || chosen.length === 0} readOnly={readOnly}>
          {(list) => (
            <OptionMenu
              {...list}
              field={field}
              config={config}
              hidden={multi ? chosen : []}
              chosen={multi ? undefined : value}
              onPick={pick}
              onClear={!multi && !field.required && value !== '' ? () => onChange('') : undefined}
              onCreate={field.create && (() => setCreating(list.anchor))}
            />
          )}
        </PickButton>
      )}
      {multi && chosen.length > 0 && (
        <ul className="wfe-picked">
          {chosen.map((v) => (
            <li key={v}>
              {nameOf(v)}
              {!readOnly && (
                <button type="button" aria-label={`${t('Remove')} ${nameOf(v)}`} onClick={() => onChange(removeFromMultiValue(value, v))}>
                  <Icon name="close" size={12} />
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
      {creating && field.create && (
        <CreateForm
          anchor={creating}
          create={field.create}
          config={config}
          onDone={(option) => {
            setCreating(null);
            pick(option);
          }}
          onClose={() => setCreating(null)}
        />
      )}
    </div>
  );
}

function variableLabelOf(value: string): string {
  const chip = parseChip(value);
  return chip ? variableLabel(chip.path) : value;
}

/** The entry that creates what the list doesn't have */
const CREATE = 'create';

/** The shop is searched, not only what was loaded so far. */
function OptionMenu({ field, config, hidden, chosen, onPick, onClear, onCreate, onClose, ...list }: OpenList & { field: ConfigField; config: MountConfig; hidden: string[]; chosen?: string; onPick: (option: ConfigFieldOption) => void; onClear?: () => void; onCreate?: () => void }): JSX.Element {
  const source = field.options_search?.source ?? '';
  const [query, setQuery] = useState(list.typed);
  const { found, failed, again } = useOptions(config, source, query);
  // Connection sources can send advice alongside real channels or sheets. A hint has no ID.
  const isHint = (o: ConfigFieldOption): boolean => Boolean(field.connection) && o.value === '';
  const advice = (found ?? []).filter(isHint).map((o) => o.label).join(' ');
  const offered = (found ?? []).filter((o) => !isHint(o) && !hidden.includes(String(o.value)));
  const isShort = query.length < (field.options_search?.min_chars ?? 0);
  // Nothing there: creating it is the only entry, so that Enter takes it
  const isMissing = found !== null && offered.length === 0 && !isShort && !advice && onCreate !== undefined;
  const groups = useMemo<MenuGroup[]>(
    () => [
      { label: '', items: onClear && query === '' ? [{ key: '', label: t('None') }] : [] },
      isMissing
        ? { label: query === '' ? t('There is nothing to choose from yet.') : t('Nothing found.'), items: [{ key: CREATE, label: field.create?.label ?? '', icon: 'plus' }] }
        : { label: '', items: offered.map((o) => ({ key: String(o.value), label: o.label })) },
    ],
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [found, hidden.join(), query, isMissing],
  );
  const create = (): void => {
    onClose();
    onCreate?.();
  };
  return (
    <SearchMenu
      {...list}
      label={field.label}
      placeholder={field.placeholder ?? t('Search')}
      groups={groups}
      header={advice && groups.some((group) => group.items.length > 0) ? <p role="status" className="wfe-menu__advice">{advice}</p> : undefined}
      chosen={chosen}
      onQuery={setQuery}
      wayOn={() =>
        failed && (
          <button type="button" className="wfe-link" onClick={again}>
            {t('Try again')}
          </button>
        )
      }
      empty={failed ? t('The list couldn’t be loaded.') : found === null ? t('Searching…') : isShort ? t('Type a few letters to search.') : advice || (query === '' ? `${t('There is nothing to choose from yet.')} ${field.help ?? ''}` : undefined)}
      footer={
        onCreate && field.create && (offered.length > 0 || (found === null && query !== '')) ? (
          <button type="button" className="wfe-menu__item wfe-menu__extra is-last" onClick={create}>
            <Icon name="plus" size={16} />
            {field.create.label}
          </button>
        ) : undefined
      }
      onPick={(key) => {
        if (isMissing && key === CREATE) {
          create();
          return;
        }
        onClose();
        const option = offered.find((o) => String(o.value) === key);
        if (option) {
          onPick(option);
        } else {
          onClear?.();
        }
      }}
      onClose={onClose}
    />
  );
}

/** The few questions it takes to create something, without leaving the workflow. */
function CreateForm({ anchor, create, config, onDone, onClose }: { anchor: HTMLElement; create: NonNullable<ConfigField['create']>; config: MountConfig; onDone: (option: ConfigFieldOption) => void; onClose: () => void }): JSX.Element {
  const [answers, setAnswers] = useState<Record<string, unknown>>({});
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const form = useRef<HTMLFormElement>(null);
  const settings = withDefaults(create.fields, answers);
  useEffect(() => focusIn(form.current), []);
  const send = (): void => {
    setBusy(true);
    setError(null);
    createOption(config, create.endpoint, settings).then(onDone, (e: Error) => {
      setBusy(false);
      setError(messageOf(e));
    });
  };
  return (
    <Popover anchor={anchor} width={340} label={create.label} onClose={onClose}>
      <form
        ref={form}
        className="wfe-create"
        onSubmit={(e) => {
          e.preventDefault();
          send();
        }}
      >
        <h3>{create.label}</h3>
        {create.fields
          .filter((f) => isShown(f.depends, settings))
          .map((f) => (
            <SettingField key={f.name} field={f} value={settings[f.name] ?? ''} config={config} variables={[]} settings={settings} readOnly={busy} onChange={(v) => setAnswers({ ...answers, [f.name]: v })} />
          ))}
        {error !== null && <Problem text={error} />}
        <div className="wfe-foot">
          <button type="button" className="wfe-link" onClick={onClose}>
            {t('Cancel')}
          </button>
          <button type="submit" className="wfe-button is-primary" disabled={busy}>
            {t('Create')}
          </button>
        </div>
      </form>
    </Popover>
  );
}
