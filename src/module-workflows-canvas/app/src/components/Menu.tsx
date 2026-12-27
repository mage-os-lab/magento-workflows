/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { t } from '../i18n';
import { keyLabel } from '../keys';
import { Icon, type IconName } from './icons';

/** Where a menu opens: an element, or a spot on the page. */
export type Anchor = HTMLElement | { x: number; y: number; /** Of what is above the spot and stays in sight, if it isn't the pointer */ height?: number };

export interface MenuItem {
  key: string;
  label: string;
  hint?: string;
  /** Shown at the right, for example the current value. */
  sample?: string;
  icon?: IconName;
  tone?: string;
  /** Why it can't be chosen. */
  blocked?: string;
  /** Deletes something for good, so it's never what comes first. */
  drastic?: boolean;
  /** What else people call it, with commas between. */
  words?: string;
  /** What can be chosen there: "Germany" finds a country. */
  choices?: string[];
  /** Few people look for it, so it waits behind "Show all". */
  rare?: boolean;
}

export interface MenuGroup {
  label: string;
  items: MenuItem[];
}

/** One entry of a menu without a search. */
export interface Command {
  label: string;
  icon: IconName;
  /** Small text below, for example why it can't be chosen. */
  hint?: string;
  /** The shortcut, for example "Ctrl+C". */
  keys?: string;
  danger?: boolean;
  disabled?: boolean;
  /** Steps it deletes. The workflow shows them as long as this entry is chosen. */
  deletes?: string[];
  run: () => void;
}

/** From here on only the name of the group fits, see rankOf(). */
const BY_GROUP = 70;

/** Lower case words with a space around each, so " tag" is the start of one. "Late stage" has none like that. */
const wordsOf = (text: string): string => ` ${text.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim()} `;

/**
 * How well an entry fits what was typed, lower is better, null = not at all.
 * What is called exactly like that comes first, then names with these words, the
 * short ones first ("Send Email" before "Send Order Email"), then names where
 * words begin like that, then what people call it, then all that mention it.
 */
function rankOf(item: MenuItem, group: string, query: string): number | null {
  const name = wordsOf(item.label);
  // Fields keep their name from the database: "Order total" is grand_total
  const code = wordsOf((item.key.split(/[.:|]/).pop() ?? '').replace(/_/g, ' '));
  const others = [...(item.words ?? '').split(','), ...(item.choices ?? [])].map(wordsOf);
  const asked = wordsOf(query);
  const typed = asked.trim().split(' ');
  // "trigger.customer_email", from a template or the docs
  const isCode = /[._]/.test(query) && item.key.toLowerCase().includes(query);
  const begin = (...texts: string[]): boolean => typed.every((word) => texts.some((text) => text.includes(` ${word}`)));
  const rank = [
    name === asked,
    typed.every((word) => name.includes(` ${word} `)) || code === asked,
    begin(name),
    others.includes(asked),
    begin(code) || isCode,
    begin(name, ...others),
    begin(name, code, ...others, wordsOf(item.hint ?? '')),
    begin(name, code, ...others, wordsOf(item.hint ?? ''), wordsOf(group)),
  ].indexOf(true);
  const isAccident = item.drastic && rank > 1 && !name.startsWith(asked.trimEnd());
  return rank < 0 ? null : rank * 10 + (isAccident ? 15 : 0) + (item.rare && rank > 0 ? 100 : 0) + Math.min(9, name.trim().split(' ').length);
}

/** Best hit first, also across the groups. */
export function filterGroups(groups: MenuGroup[], query: string): MenuGroup[] {
  const typed = query.trim().toLowerCase().replace(/\s+/g, ' ');
  if (typed === '') {
    return groups.filter((g) => g.items.length > 0);
  }
  return groups
    .map((g) => {
      const hits = g.items.flatMap((item) => {
        const rank = rankOf(item, g.label, typed);
        // Whoever types its whole name wants it, however rare it is. Nobody who types "wait" wants all of "Decide and wait".
        return rank === null ? [] : [{ item: rank < 10 ? { ...item, rare: false } : rank >= BY_GROUP ? { ...item, rare: true } : item, rank }];
      });
      return { label: g.label, hits: hits.sort((a, b) => a.rank - b.rank) };
    })
    .filter((g) => g.hits.length > 0)
    .sort((a, b) => a.hits[0].rank - b.hits[0].rank)
    .map(({ label, hits }) => ({ label, items: hits.map((h) => h.item) }));
}

/** Without the rare entries, as long as there are others, and how many wait behind "Show all". */
function usualOnly(groups: MenuGroup[]): { groups: MenuGroup[]; hidden: number } {
  const usual = groups.map((g) => ({ ...g, items: g.items.filter((i) => !i.rare) })).filter((g) => g.items.length > 0);
  const count = (list: MenuGroup[]): number => list.reduce((sum, g) => sum + g.items.length, 0);
  return usual.length === 0 ? { groups, hidden: 0 } : { groups: usual, hidden: count(groups) - count(usual) };
}

/** Space a menu keeps to the edge of the window, and the greatest height of a list. */
const EDGE = 8;
const TALL = 440;

/** Beside a menu, the workflow gets no click from the press that closed it. It would close the form, too. */
function onlyOnce(): void {
  const swallow = (e: Event): void => e.stopPropagation();
  window.addEventListener('click', swallow, { capture: true, once: true });
  window.addEventListener('pointerdown', () => window.removeEventListener('click', swallow, { capture: true }), { capture: true, once: true });
}

/** How much of the cards and the form would be behind a menu. */
function hiddenBy(menu: { left: number; right: number; top: number; bottom: number }): number {
  return [...document.querySelectorAll('.wfe-canvas .wfe-card, .wfe-panel')].reduce((sum, element) => {
    const box = element.getBoundingClientRect();
    return sum + Math.max(0, Math.min(box.right, menu.right) - Math.max(box.left, menu.left)) * Math.max(0, Math.min(box.bottom, menu.bottom) - Math.max(box.top, menu.top));
  }, 0);
}

export function Popover({
  anchor,
  width: wantedWidth = 320,
  above = false,
  beside = 0,
  still = 0,
  label,
  onClose,
  children,
}: {
  anchor: Anchor;
  width?: number;
  /** Keep a button in the bottom toolbar visible while its menu is open. */
  above?: boolean;
  /** Open to the right or left, this far from the middle of the anchor, if there's room. */
  beside?: number;
  /** Has room for this height below its top, so that nothing moves while the list in it gets longer and shorter. */
  still?: number;
  label: string;
  onClose: () => void;
  children: ReactNode;
}): JSX.Element {
  const box = useRef<HTMLDivElement>(null);
  const [place, setPlace] = useState<React.CSSProperties>({ opacity: 0, width: wantedWidth });

  useLayoutEffect(() => {
    const editor = document.querySelector('.wfe-page');
    const put = (): void => {
      const right = editor?.getBoundingClientRect().right || window.innerWidth;
      const width = Math.min(wantedWidth, right - 2 * EDGE);
      const from =
        anchor instanceof HTMLElement
          ? anchor.getBoundingClientRect()
          : { left: anchor.x, right: anchor.x, top: anchor.y - (anchor.height ?? 0), bottom: anchor.y };
      if (above) {
        const bottom = window.innerHeight - from.top + 6;
        const left = Math.max(EDGE, Math.min(from.left, right - width - EDGE));
        setPlace({ width, left, bottom, maxHeight: Math.max(0, window.innerHeight - bottom - EDGE) });
        return;
      }
      // A list can be scrolled, but a form with its button below the edge looks unfinished
      const highest = Math.min(still > 0 ? TALL : Infinity, window.innerHeight - 2 * EDGE);
      const natural = Math.min(highest, Math.max(box.current?.scrollHeight ?? 0, still));
      const size = { width, maxHeight: highest };
      const fits = (x: number): boolean => x >= EDGE && x + width <= right - EDGE;
      const lowest = window.innerHeight - natural - EDGE;
      const middle = (from.left + from.right) / 2;
      const top = Math.max(EDGE, Math.min(from.top - 60, lowest));
      // On the side where it hides less
      const [side] = [middle + beside, middle - beside - width]
        .filter((x) => beside > 0 && fits(x))
        .map((x) => ({ x, hides: hiddenBy({ left: x, right: x + width, top, bottom: top + natural }) }))
        .sort((a, b) => a.hides - b.hides);
      if (side !== undefined) {
        setPlace({ ...size, left: side.x, top });
        return;
      }
      if (!(anchor instanceof HTMLElement) && anchor.height === undefined) {
        // At the pointer
        const room = window.innerHeight - Math.min(natural, box.current?.scrollHeight ?? 0) - EDGE;
        setPlace({ ...size, left: Math.max(EDGE, fits(anchor.x + 2) ? anchor.x + 2 : anchor.x - width - 2), top: Math.max(EDGE, Math.min(anchor.y + 2, room)) });
        return;
      }
      // Always downwards. Without room below, next to the field, so that it stays in sight.
      const height = still > 0 ? natural : Math.min(natural, Math.max(280, box.current?.scrollHeight ?? 0));
      const hasRoom = from.bottom + 6 + height <= window.innerHeight - EDGE;
      const left = hasRoom || !fits(from.left - width - 3 * EDGE) ? Math.max(EDGE, Math.min(from.left, right - width - EDGE)) : from.left - width - 3 * EDGE;
      setPlace({ ...size, left, top: hasRoom ? from.bottom + 6 : Math.max(EDGE, Math.min(from.top, window.innerHeight - height - EDGE)) });
    };
    put();
    const observer = new ResizeObserver(put);
    if (editor) {
      observer.observe(editor);
    }
    window.addEventListener('resize', put);
    return () => {
      observer.disconnect();
      window.removeEventListener('resize', put);
    };
  }, [anchor, wantedWidth, above, beside, still]);

  // What grows, for example with the columns of a table, moves up just as far as it has to
  useEffect(() => {
    const element = box.current as HTMLDivElement;
    const growing = new ResizeObserver(() =>
      setPlace((at) => {
        const lowest = Math.max(EDGE, window.innerHeight - element.offsetHeight - EDGE);
        return typeof at.top === 'number' && at.top > lowest ? { ...at, top: lowest } : at;
      }),
    );
    growing.observe(element);
    return () => growing.disconnect();
  }, []);

  const close = useRef(onClose);
  close.current = onClose;
  useEffect(() => {
    const opener = document.activeElement as HTMLElement | null;
    // A menu that was opened from this one takes the clicks and keys until it's closed
    const isBehind = (): boolean => [...document.querySelectorAll('.wfe-popover')].pop() !== box.current;
    const outside = (e: PointerEvent): void => {
      const target = e.target as Node;
      if (!isBehind() && !box.current?.contains(target) && !(anchor instanceof HTMLElement && anchor.contains(target))) {
        close.current();
        if ((target as Element).closest?.('.wfe-canvas') && !(target as Element).closest('button, [data-wf-point]')) {
          onlyOnce();
        }
      }
    };
    const key = (e: KeyboardEvent): void => {
      if (e.key === 'Escape' && !isBehind()) {
        e.stopImmediatePropagation();
        close.current();
      }
    };
    window.addEventListener('pointerdown', outside, true);
    window.addEventListener('keydown', key, true);
    return () => {
      window.removeEventListener('pointerdown', outside, true);
      window.removeEventListener('keydown', key, true);
      if (box.current === null || box.current.contains(document.activeElement) || document.activeElement === document.body) {
        opener?.focus?.();
      }
    };
  }, [anchor]);

  return createPortal(
    <div ref={box} className="wfe wfe-popover" style={place} role="dialog" aria-label={label}>
      {children}
    </div>,
    document.body,
  );
}

/** A menu with a search field. Arrow keys move, Enter picks, Escape closes. */
export function SearchMenu({
  anchor,
  groups,
  label,
  placeholder,
  typed = '',
  empty,
  wayOn,
  chosen,
  width,
  beside,
  header,
  footer,
  onQuery,
  onTyped,
  onPick,
  onClose,
}: {
  anchor: Anchor;
  groups: MenuGroup[];
  label: string;
  placeholder: string;
  /** What was typed before the menu was there. */
  typed?: string;
  /** What to say when there is nothing to choose from. */
  empty?: string;
  /** What else somebody can do who finds nothing. */
  wayOn?: (query: string) => ReactNode;
  /** The entry that was picked before. */
  chosen?: string;
  width?: number;
  beside?: number;
  header?: ReactNode;
  /** Stays below the list. */
  footer?: ReactNode;
  /** The entries are looked up elsewhere, so they aren't searched here. */
  onQuery?: (query: string) => void;
  /** true = it was more than a search, and is taken care of */
  onTyped?: (text: string) => boolean;
  onPick: (key: string) => void;
  onClose: () => void;
}): JSX.Element {
  const [query, setText] = useState(typed);
  const isRemote = onQuery !== undefined;
  /** Enter was pressed before the answer was there. */
  const [isHurried, setHurried] = useState(false);
  const setQuery = (text: string): void => {
    setHurried(false);
    setText(text);
    onQuery?.(text);
  };
  const [everything, setEverything] = useState(false);
  const id = useId();
  const list = useRef<HTMLDivElement>(null);
  const input = useRef<HTMLInputElement>(null);
  const { groups: shown, hidden } = useMemo(() => {
    const found = filterGroups(groups, isRemote ? '' : query);
    return everything ? { groups: found, hidden: 0 } : usualOnly(found);
  }, [groups, query, everything, isRemote]);
  const [height] = useState(isRemote ? TALL : 200);
  const items = shown.flatMap((g) => g.items);
  const [index, setIndex] = useState(() => Math.max(0, typed === '' && chosen ? items.findIndex((i) => i.key === chosen) : 0));
  // The last entry shows the others
  const count = items.length + (hidden > 0 ? 1 : 0);
  const current = Math.min(index, count - 1);
  const showAll = (): void => {
    setEverything(true);
    setIndex(items.length === 0 ? 0 : current);
    input.current?.focus();
  };
  const pick = (position: number): void => {
    const item = items[position];
    if (position === items.length && hidden > 0) {
      showAll();
    } else if (item && item.blocked === undefined) {
      onPick(item.key);
    }
  };

  useEffect(() => {
    if (isHurried && items.length > 0) {
      setHurried(false);
      pick(0);
    }
  });
  useEffect(() => input.current?.focus(), []);
  useEffect(() => {
    list.current?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
  }, [current, query]);

  let position = -1;
  return (
    <Popover anchor={anchor} width={width} beside={beside} still={height} label={label} onClose={onClose}>
      <div className="wfe-search">
        <Icon name="search" size={16} />
        <input
          ref={input}
          type="text"
          role="combobox"
          aria-expanded="true"
          aria-controls={`${id}-list`}
          aria-activedescendant={count > 0 ? `${id}-${current}` : undefined}
          aria-label={label}
          autoComplete="off"
          placeholder={placeholder}
          value={query}
          onChange={(e) => {
            if (!onTyped?.(e.target.value)) {
              setQuery(e.target.value);
              setIndex(0);
            }
          }}
          onKeyDown={(e) => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
              e.preventDefault();
              setIndex((current + (e.key === 'ArrowDown' ? 1 : count - 1)) % Math.max(1, count));
            } else if (e.key === 'Enter') {
              e.preventDefault();
              setHurried(isRemote && items.length === 0);
              pick(current);
            }
          }}
        />
      </div>
      {header}
      <div className="wfe-menu" id={`${id}-list`} role="listbox" aria-label={label} ref={list}>
        {shown.map((group, i) => (
          <div key={`${group.label}/${i}`} role="group" aria-label={group.label}>
            {group.label !== '' && <div className="wfe-menu__group">{group.label}</div>}
            {group.items.map((item) => {
              position += 1;
              const here = position;
              return (
                <div
                  key={item.key}
                  id={`${id}-${here}`}
                  role="option"
                  aria-selected={here === current}
                  aria-disabled={item.blocked !== undefined}
                  className={`wfe-menu__item wfe-tone-${item.tone ?? 'none'}${here === current ? ' is-current' : ''}${item.blocked ? ' is-blocked' : ''}`}
                  onPointerMove={() => here !== current && setIndex(here)}
                  onClick={() => pick(here)}
                >
                  <MenuEntry item={item} />
                  {item.key === chosen && <Icon name="check" size={16} title={t('Chosen')} />}
                </div>
              );
            })}
          </div>
        ))}
        {hidden > 0 && (
          <div
            id={`${id}-${items.length}`}
            role="option"
            aria-selected={current === items.length}
            className={`wfe-menu__item${current === items.length ? ' is-current' : ''}`}
            onPointerMove={() => setIndex(items.length)}
            onClick={showAll}
          >
            {t('Show all')} <small>+{hidden}</small>
          </div>
        )}
        {items.length === 0 && (
          <div className="wfe-menu__empty">
            <p>{empty && (isRemote || query.trim() === '') ? empty : t('Nothing found.')}</p>
            {query.trim() !== '' && (isRemote || groups.some((g) => g.items.length > 0)) && (
              <button
                type="button"
                className="wfe-link"
                onClick={() => {
                  setQuery('');
                  showAll();
                }}
              >
                {t('Show all')}
              </button>
            )}
            {wayOn?.(query.trim())}
          </div>
        )}
      </div>
      {footer}
    </Popover>
  );
}

/** A menu of actions with their shortcuts, in groups. */
export function CommandMenu({ anchor, above, label, title, commands, onClose }: { anchor: Anchor; above?: boolean; label: string; title?: string; commands: Command[][]; onClose: () => void }): JSX.Element {
  const list = useRef<HTMLDivElement>(null);
  const buttons = (): HTMLElement[] => [...(list.current?.querySelectorAll<HTMLElement>('button:not(:disabled)') ?? [])];
  const mark = (ids: string[] = []): void =>
    document.querySelectorAll<HTMLElement>('[data-wf-card]').forEach((card) => card.classList.toggle('is-going', ids.includes(card.dataset.wfCard as string)));
  useEffect(() => {
    buttons()[0]?.focus({ preventScroll: true });
    return mark;
  }, []);
  return (
    <Popover anchor={anchor} above={above} width={300} label={label} onClose={onClose}>
      <div
        className="wfe-menu"
        role="menu"
        aria-label={label}
        ref={list}
        onKeyDown={(e) => {
          if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            const all = buttons();
            all[(all.indexOf(document.activeElement as HTMLElement) + (e.key === 'ArrowDown' ? 1 : all.length - 1)) % all.length]?.focus();
          } else if (e.key === 'Tab') {
            e.preventDefault();
            onClose();
          }
        }}
      >
        {title && <div className="wfe-menu__group">{title}</div>}
        {commands
          .filter((group) => group.length > 0)
          .map((group, i) => (
            <div key={i} role="group" className="wfe-menu__section">
              {group.map((command) => (
                <button
                  key={command.label}
                  type="button"
                  role="menuitem"
                  className={`wfe-menu__item${command.danger ? ' is-danger' : ''}`}
                  disabled={command.disabled}
                  onFocus={() => mark(command.deletes)}
                  onPointerEnter={(e) => command.deletes && e.currentTarget.focus({ preventScroll: true })}
                  onClick={() => {
                    onClose();
                    command.run();
                  }}
                >
                  <Icon name={command.icon} size={16} />
                  <span className="wfe-menu__text">
                    <span className="wfe-menu__label">{command.label}</span>
                    {command.hint && <span className="wfe-menu__hint">{command.hint}</span>}
                  </span>
                  {command.keys && <kbd>{keyLabel(command.keys)}</kbd>}
                </button>
              ))}
            </div>
          ))}
      </div>
    </Popover>
  );
}

export function MenuEntry({ item }: { item: MenuItem }): JSX.Element {
  return (
    <>
      {item.icon && (
        <span className="wfe-menu__icon">
          <Icon name={item.icon} size={16} />
        </span>
      )}
      <span className="wfe-menu__text">
        <span className="wfe-menu__label">{item.label}</span>
        {(item.blocked ?? item.hint) && <span className="wfe-menu__hint">{item.blocked ?? item.hint}</span>}
      </span>
      {item.sample && <span className="wfe-menu__sample">{item.sample}</span>}
    </>
  );
}
