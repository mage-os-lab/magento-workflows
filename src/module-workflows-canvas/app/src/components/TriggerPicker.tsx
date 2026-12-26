/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { t } from '../i18n';
import type { ConfigFieldOption, MountConfig, TriggerMeta } from '../types';
import type { EditableMeta } from '../workflowMeta';
import { iconOf, triggerGroups } from '../flow/describe';
import { sorry, type Api } from '../flow/api';
import { persist } from '../flow/http';
import type { Drafting } from '../flow/useDrafting';
import { DescribeField, NoAssistant } from './Assistant';
import { filterGroups, MenuEntry, type MenuGroup, type MenuItem } from './Menu';
import { Icon } from './icons';

export type TriggerChoice = Pick<EditableMeta, 'triggerType' | 'triggerRef' | 'entityType'>;

export function triggerChoices(triggers: readonly TriggerMeta[], config: MountConfig): MenuGroup[] {
  return triggerGroups(triggers).map((group) => ({
    label: group.label,
    items: group.triggers.map((trigger) => ({
      key: trigger.event,
      label: trigger.label,
      hint: trigger.description ?? undefined,
      words: config.searchWords?.triggers?.[trigger.event],
      icon: iconOf(trigger.event),
      tone: 'start',
      blocked: trigger.available === false ? t('Not available: the extension that sends it is missing.') : undefined,
    })),
  }));
}

/** How many ready-made workflows are shown next to the starts. */
const SOME = 4;

/** The first thing a new workflow asks. */
export function TriggerPicker({ config, api, drafting, onPick, onFile, onCancel }: { config: MountConfig; api: Api; drafting: Drafting; onPick: (choice: TriggerChoice) => void; onFile: (text: string) => Promise<string>; onCancel?: () => void }): JSX.Element {
  const file = useRef<HTMLInputElement>(null);
  const [fileError, setFileError] = useState('');
  const page = useRef<HTMLDivElement>(null);
  const [query, setQuery] = useState('');
  const isNew = onCancel === undefined;
  const [only, setOnly] = useState(isNew ? (config.workflow?.entityType ?? '') : '');
  const onlyLabel = config.workflowOptions.entityTypes.find((o) => o.value === only)?.label;
  const [records, setRecords] = useState<'schedule' | 'manual' | null>(null);
  const [scheduled, setScheduled] = useState<string[]>([]);
  const others = useMemo<MenuItem[]>(
    () => [
      ...(config.endpoints.schedulePreview
        ? [{ key: SCHEDULE, label: t('On a schedule'), hint: t('For example every morning at 9'), icon: 'calendar' as const, words: t('every day, daily, every week, weekly, every hour, every month, monthly, every Monday, Tuesday, Wednesday, Thursday, Friday, Saturday, Sunday, at a certain time, report, regularly, cron') }]
        : []),
      { key: MANUAL, label: t('When you start it yourself'), hint: t('For one or several records'), icon: 'hand', words: t('by hand, manually, button, click') },
    ],
    [config],
  );
  const offered = useMemo(() => triggerChoices(config.triggers.filter((trigger) => only === '' || trigger.entity === only), config), [only, config]);
  const templates = useMemo<MenuItem[]>(
    () =>
      (config.templates ?? []).map(({ code, title, description, triggers, words = '', needs = [] }) => {
        const [starts] = config.triggers.filter((trigger) => triggers.includes(trigger.event));
        return { key: code, label: title, hint: [description, ...needs.map((need) => need.text)].join(' '), icon: iconOf(triggers[0] ?? ''), words: [words, starts?.label, config.searchWords?.triggers?.[triggers[0]]].filter(Boolean).join(', ') };
      }),
    [config],
  );
  const isSearching = query.trim() !== '';
  const groups = filterGroups(isSearching ? [...offered, { label: t('Other ways to start'), items: others }] : offered, query);
  const readyMade = isSearching && isNew ? (filterGroups([{ label: '', items: templates }], query)[0]?.items ?? []) : [];
  // Not one whose extension is missing
  const first = isSearching ? groups.flatMap((g) => g.items).find((item) => item.blocked === undefined) : undefined;
  const pick = (key: string): void => {
    if (key === SCHEDULE) {
      setRecords('schedule');
      persist(() => api.schedule('0 9 * * *', []), () => true).then(
        (answer) => setScheduled(answer.recordTypes ?? []),
        () => undefined,
      );
    } else if (key === MANUAL && only === '') {
      setRecords('manual');
    } else if (key === MANUAL) {
      onPick({ triggerType: 'manual', triggerRef: '', entityType: only });
    } else {
      onPick({ triggerType: 'event', triggerRef: key, entityType: config.triggers.find((tr) => tr.event === key)?.entity ?? '' });
    }
  };
  /** The arrow keys go from card to card, and back up to the search. */
  const onArrow = (e: KeyboardEvent<HTMLElement>): void => {
    if (!e.key.startsWith('Arrow') || !page.current) {
      return;
    }
    const isTyping = e.target instanceof HTMLInputElement;
    const cards = [...page.current.querySelectorAll<HTMLElement>('.wfe-menu__item:not(:disabled)')];
    const here = cards.indexOf(e.target as HTMLElement);
    if ((!isTyping && here < 0) || (isTyping && e.key !== 'ArrowDown')) {
      return;
    }
    e.preventDefault();
    const next = isTyping ? cards[0] : neighbourOf(cards, here, e.key);
    (next ?? (e.key === 'ArrowUp' ? page.current.querySelector<HTMLElement>('.wfe-search input') : null))?.focus();
  };

  if (records !== null) {
    return (
      <div className="wfe-start" ref={page} onKeyDown={onArrow}>
        <button type="button" className="wfe-link" onClick={() => setRecords(null)}>
          <Icon name="arrowLeft" size={16} />
          {t('Back')}
        </button>
        <h1>{records === 'schedule' ? t('What should it go through each time?') : t('What do you want to start it for?')}</h1>
        <p>
          {records === 'schedule'
            ? t('It runs once for every one that fits your conditions.')
            : t('You start it yourself from the list or the detail page.')}
        </p>
        <div className="wfe-start__grid">
          {/* eslint-disable-next-line jsx-a11y/no-autofocus */}
          <button type="button" autoFocus className="wfe-menu__item wfe-tone-start" onClick={() => onPick({ triggerType: records, triggerRef: records === 'schedule' ? '0 9 * * *' : '', entityType: NO_RECORD })}>
            <MenuEntry
              item={
                records === 'schedule'
                  ? { key: NO_RECORD, label: t('Nothing, just run the steps once'), hint: t('For example to send yourself a report'), icon: 'bolt' }
                  : { key: NO_RECORD, label: t('Nothing in particular'), hint: t('The steps don’t need an order or customer'), icon: 'bolt' }
              }
            />
          </button>
          {recordTypes(config, records === 'schedule' ? scheduled : null).map((type) => (
            <button key={type.value} type="button" className="wfe-menu__item wfe-tone-start" onClick={() => onPick({ triggerType: records, triggerRef: records === 'schedule' ? '0 9 * * *' : '', entityType: type.value })}>
              <MenuEntry item={{ key: type.value, label: type.label, icon: iconOf(type.value) }} />
            </button>
          ))}
        </div>
      </div>
    );
  }
  const card = (item: MenuItem, isFirst = false): JSX.Element => (
    <button key={item.key} type="button" className={`wfe-menu__item wfe-tone-start${isFirst ? ' is-current' : ''}`} disabled={item.blocked !== undefined} onClick={() => pick(item.key)}>
      <MenuEntry item={item} />
    </button>
  );
  const readyMadeUrl = (code: string): string => `${(config.endpoints.edit ?? '').replace(/\/?$/, '/')}template/${encodeURIComponent(code)}/`;
  return (
    <div className="wfe-start" ref={page} onKeyDown={onArrow}>
      {config.endpoints.aiDraft && isNew && (
        <DescribeField
          drafting={drafting}
          current={null}
          label={t('Describe it in your own words')}
          placeholder={t('For example: every morning, email me the orders that haven’t shipped in two days')}
          button={t('Build it')}
        />
      )}
      {!config.endpoints.aiDraft && isNew && <NoAssistant hint={config.notices?.ai} setup={config.endpoints.aiSetup} />}
      <h1>{t('When should this workflow start?')}</h1>
      <div className="wfe-search is-large">
        <Icon name="search" size={18} />
        <input
          type="text"
          // eslint-disable-next-line jsx-a11y/no-autofocus
          autoFocus={!drafting.source}
          autoComplete="off"
          aria-label={t('Search')}
          placeholder={t('Search, for example “new order” or “every day”')}
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter' && first) {
              e.preventDefault();
              pick(first.key);
            } else if (e.key === 'Escape' && query !== '') {
              e.stopPropagation();
              setQuery('');
            }
          }}
        />
      </div>
      {!isSearching && (
        <div className="wfe-start__other">
          {others.map((item) => card(item))}
          {config.endpoints.templates && isNew && (
            <a className="wfe-menu__item wfe-tone-loop" href={config.endpoints.templates}>
              <MenuEntry item={{ key: 'template', label: t('Start from a template'), hint: t('Ready-made workflows to adjust'), icon: 'wand' }} />
            </a>
          )}
          {config.endpoints.import && isNew && (
            <button type="button" className="wfe-menu__item wfe-tone-loop" onClick={() => file.current?.click()}>
              <MenuEntry item={{ key: 'file', label: t('Open a file'), hint: t('A workflow saved from this or another shop'), icon: 'box' }} />
            </button>
          )}
          <input
            ref={file}
            type="file"
            accept="application/json,.json"
            hidden
            aria-label={t('Open a file')}
            onChange={(e) => {
              void e.target.files?.[0]
                ?.text()
                .then(onFile)
                .then(setFileError, () => setFileError(sorry()));
              e.target.value = '';
            }}
          />
        </div>
      )}
      {fileError !== '' && (
        <p className="wfe-hint is-error" role="alert">
          {fileError}
        </p>
      )}
      {only !== '' && (
        <p>
          {t('Only starts for this kind of record:')} <strong>{onlyLabel ?? only}</strong>{' '}
          <button type="button" className="wfe-link" onClick={() => setOnly('')}>
            {t('Show all')}
          </button>
        </p>
      )}
      {groups.length === 0 && (
        <p>
          {t('No start is called like that.')}{' '}
          <button
            type="button"
            className="wfe-link"
            onClick={() => {
              setQuery('');
              setOnly('');
              page.current?.querySelector<HTMLElement>('.wfe-search input')?.focus();
            }}
          >
            {t('Show all')}
          </button>
        </p>
      )}
      {groups.map((group) => (
        <section key={group.label} aria-label={group.label}>
          <h2>{group.label}</h2>
          <div className="wfe-start__grid">{group.items.map((item) => card(item, item === first))}</div>
        </section>
      ))}
      {isSearching && isNew && config.endpoints.templates && (
        <section aria-label={t('Ready-made workflows')}>
          <h2>{t('Ready-made workflows')}</h2>
          <div className="wfe-start__grid">
            {readyMade.slice(0, SOME).map((item) => (
              <a key={item.key} className="wfe-menu__item wfe-tone-loop" href={readyMadeUrl(item.key)}>
                <MenuEntry item={item} />
              </a>
            ))}
            <a className="wfe-menu__item wfe-tone-loop" href={config.endpoints.templates}>
              <MenuEntry item={{ key: 'template', label: readyMade.length > SOME ? t('%1 more').replace('%1', String(readyMade.length - SOME)) : t('All ready-made workflows'), hint: t('Ready-made workflows to adjust'), icon: 'wand' }} />
            </a>
          </div>
        </section>
      )}
      {onCancel && (
        <button type="button" className="wfe-button" onClick={onCancel}>
          {t('Cancel')}
        </button>
      )}
    </div>
  );
}

/** The closest card in the direction of an arrow key. */
function neighbourOf(cards: HTMLElement[], here: number, key: string): HTMLElement | undefined {
  if (key === 'ArrowLeft' || key === 'ArrowRight') {
    return cards[here + (key === 'ArrowRight' ? 1 : -1)];
  }
  const from = cards[here].getBoundingClientRect();
  const sign = key === 'ArrowDown' ? 1 : -1;
  const distance = (card: HTMLElement): number => {
    const box = card.getBoundingClientRect();
    const down = sign * (box.top - from.top);
    return down <= from.height / 2 ? Infinity : down * 3 + Math.abs(box.left - from.left);
  };
  const [best] = cards.map((card) => ({ card, away: distance(card) })).sort((a, b) => a.away - b.away);
  return best.away === Infinity ? undefined : best.card;
}

const SCHEDULE = 'on:schedule';
const MANUAL = 'on:manual';
const NO_RECORD = 'none';

/** @param only what schedules can go through, or null for everything that has triggers */
function recordTypes(config: MountConfig, only: string[] | null): ConfigFieldOption[] {
  const known = only ?? config.triggers.map((trigger) => trigger.entity);
  return config.workflowOptions.entityTypes.filter((o) => known.includes(o.value));
}
