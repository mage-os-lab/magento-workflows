/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { MountConfig, StepNode, StepType } from '../types';
import { blankStep, formOf } from '../steps';
import { actionLook, groupLabel, groupRank } from '../flow/describe';
import { isTouch, startDrag } from '../flow/drag';
import type { Point } from '../flow/flow';
import { filterGroups, MenuEntry, SearchMenu, type Anchor, type MenuGroup, type MenuItem } from './Menu';
import { Icon } from './icons';
import { useMemo, useRef, useState } from 'react';

/** Everything that can be added, in the words used on the cards. */
export function stepChoices(config: MountConfig, recordTypes: string[], blocked: (key: string) => string | undefined = () => undefined): MenuGroup[] {
  const flow: MenuItem[] = [
    { key: 'branch', label: t('Check a condition'), hint: t('Go one way if it’s true, another if not'), words: t('if, only if, decide, filter, yes or no'), icon: 'split', tone: 'check' },
    { key: 'switch', label: t('Split into several paths'), hint: t('The first path that fits is taken'), words: t('switch, cases, several conditions'), icon: 'paths', tone: 'check' },
    { key: 'delay', label: t('Wait for some time'), hint: t('Minutes, hours or days'), words: t('pause, delay, later, after some days'), icon: 'clock', tone: 'wait' },
    { key: 'wait', label: t('Wait until something happens'), hint: t('For example until the order is paid'), words: t('wait for, as soon as, until it is paid'), icon: 'hourglass', tone: 'wait' },
  ];
  if (config.knownSchemaVersion >= 5) {
    flow.push({ key: 'foreach', label: t('Repeat for each item'), hint: t('For example for every product in the order'), words: t('loop, every product, each, one by one'), icon: 'repeat', tone: 'loop' });
  }
  if (config.approvalsAvailable) {
    flow.push({ key: 'approval', label: t('Ask for approval'), hint: t('Someone on your team decides how it goes on'), words: t('approve, reject, ask first, release, permission, question'), icon: 'shield', tone: 'check' });
  }
  flow.push({ key: 'stop', label: t('Stop here'), hint: t('Ends this path'), words: t('end, finish, exit'), icon: 'stop', tone: 'stop' });

  // Only a live record can receive a later event. A timed delay is still useful.
  const starts = config.triggers.filter((trigger) => trigger.entity === recordTypes[0]);
  const onlyExamples = starts.length > 0 && starts.every((trigger) => trigger.exampleOnly);
  const groups: MenuGroup[] = [{ label: t('Decide and wait'), items: onlyExamples ? flow.filter((item) => item.key !== 'wait') : flow }];
  const actions = config.actionsMeta
    .filter((a) => a.applicableEntities.length === 0 || a.applicableEntities.some((e) => recordTypes.includes(e)))
    .sort((a, b) => groupRank(a.group) - groupRank(b.group));
  for (const action of actions) {
    const label = groupLabel(action.group);
    let group = groups.find((g) => g.label === label);
    if (!group) {
      group = { label, items: [] };
      groups.push(group);
    }
    // These ask for a confirmation in their form
    const drastic = action.configForm.some((field) => field.name === 'confirm');
    group.items.push({ key: `action:${action.code}`, label: action.label, hint: action.description ?? undefined, words: config.searchWords?.actions?.[action.code], drastic, ...actionLook(action.code) });
  }
  return groups.map((g) => ({
    ...g,
    items: g.items.map((i) => ({ ...i, blocked: blocked(i.key) })).sort((a, b) => Number(a.drastic ?? false) - Number(b.drastic ?? false)),
  }));
}

/** What the list calls a step. */
export const nameOf = (key: string, config: MountConfig): string =>
  (key.startsWith('action:') ? config.actions[key.slice('action:'.length)]?.label : stepChoices(config, [])[0].items.find((i) => i.key === key)?.label) ?? key;

export function stepFor(key: string, config: MountConfig): StepNode {
  if (!key.startsWith('action:')) {
    return blankStep(key as StepType);
  }
  const code = key.slice('action:'.length);
  const step = blankStep('action', code);
  for (const field of formOf(config, code)) {
    if (field.default !== undefined && field.default !== null && field.default !== '') {
      step.config = { ...step.config, [field.name]: field.default };
    }
  }
  return step;
}

/** The menu behind a "+". */
export function StepMenu({ anchor, config, recordTypes, blocked, paste, onPick, onPaste, onClose }: { anchor: Anchor; config: MountConfig; recordTypes: string[]; blocked: (key: string) => string | undefined; /** Copied steps, and why they can't go here. */ paste?: { why: string | null }; onPick: (key: string) => void; onPaste: () => void; onClose: () => void }): JSX.Element {
  const groups = useMemo(() => stepChoices(config, recordTypes, blocked), [config, recordTypes, blocked]);
  return (
    <SearchMenu
      anchor={anchor}
      width={360}
      beside={24}
      groups={groups}
      label={t('Add a step')}
      placeholder={t('What should happen?')}
      header={
        paste && (
          <button type="button" className="wfe-menu__item wfe-menu__extra" disabled={paste.why !== null} onClick={onPaste}>
            <Icon name="copy" size={16} />
            <span className="wfe-menu__text">
              {t('Paste copied steps')}
              {paste.why !== null && <span className="wfe-menu__hint">{paste.why}</span>}
            </span>
          </button>
        )
      }
      onPick={onPick}
      onClose={onClose}
    />
  );
}

/** The list next to the canvas. Drag an entry onto a "+", or click it to add it at the end. */
export function StepLibrary({ config, recordTypes, blocked, onDrop, onAdd, onFind, onHide }: { config: MountConfig; recordTypes: string[]; blocked: (key: string, point: Point) => string | undefined; onDrop: (key: string, point: Point) => void; onAdd: (key: string) => void; /** Looks for it in the workflow instead. */ onFind: (text: string) => void; onHide: () => void }): JSX.Element {
  const [query, setQuery] = useState('');
  const all = useMemo(() => stepChoices(config, recordTypes), [config, recordTypes]);
  const groups = useMemo(() => filterGroups(all, query), [all, query]);
  // One stop for the Tab key, the arrows go through the list
  const [current, setCurrent] = useState<string | null>(null);
  const keys = groups.flatMap((g) => g.items.map((i) => i.key));
  const stop = current !== null && keys.includes(current) ? current : keys[0];
  const list = useRef<HTMLDivElement>(null);
  const goTo = (index: number): void => {
    list.current?.querySelectorAll('button')[Math.max(0, Math.min(keys.length - 1, index))]?.focus();
  };
  return (
    <aside className="wfe-library" aria-label={t('Steps')}>
      <header>
        <h2>{t('Steps')}</h2>
        <button type="button" className="wfe-iconbutton" title={t('Hide list')} aria-label={t('Hide list')} onClick={onHide}>
          <Icon name="close" size={16} />
        </button>
      </header>
      <div className="wfe-search">
        <Icon name="search" size={16} />
        <input
          type="text"
          aria-label={t('Search new steps')}
          placeholder={t('Search new steps')}
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'ArrowDown') {
              e.preventDefault();
              goTo(0);
            } else if (e.key === 'Enter' && query.trim() !== '' && keys.length > 0) {
              onAdd(keys[0]);
              setQuery('');
            } else if (e.key === 'Escape' && query !== '') {
              e.stopPropagation();
              setQuery('');
            }
          }}
        />
      </div>
      <p className="wfe-hint">{isTouch() ? t('Drag a step onto a “+” or tap it.') : t('Drag a step onto a “+” or click it.')}</p>
      <div
        className="wfe-library__list"
        ref={list}
        onKeyDown={(e) => {
          if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            goTo(keys.indexOf(stop) + (e.key === 'ArrowDown' ? 1 : -1));
          }
        }}
      >
        {groups.map((group) => (
          <section key={group.label} aria-label={group.label}>
            <h3>{group.label}</h3>
            {group.items.map((item) => (
              <button
                key={item.key}
                type="button"
                data-once
                tabIndex={item.key === stop ? 0 : -1}
                onFocus={() => setCurrent(item.key)}
                className={`wfe-menu__item wfe-tone-${item.tone ?? 'other'}`}
                title={item.hint}
                onPointerDown={(e) => {
                  const entry = e.currentTarget;
                  startDrag(e, {
                    picture: () => {
                      const copy = entry.cloneNode(true) as HTMLElement;
                      copy.style.width = `${entry.offsetWidth}px`;
                      return copy;
                    },
                    whyNot: (point) => blocked(item.key, point) ?? null,
                    onDrop: (point) => onDrop(item.key, point),
                  });
                }}
                onClick={() => onAdd(item.key)}
              >
                <MenuEntry item={{ ...item, hint: undefined }} />
                <span className="wfe-library__grip">
                  <Icon name="grip" size={14} />
                </span>
              </button>
            ))}
          </section>
        ))}
        {groups.length === 0 && (
          <div className="wfe-menu__empty">
            <p>{t('Nothing found.')}</p>
            <button type="button" className="wfe-link" onClick={() => setQuery('')}>
              {t('Show all')}
            </button>
            <button type="button" className="wfe-link" onClick={() => onFind(query)}>
              {t('Find in this workflow')}
            </button>
          </div>
        )}
      </div>
    </aside>
  );
}
