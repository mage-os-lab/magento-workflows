/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useId, useRef, useState, type KeyboardEvent, type PointerEvent } from 'react';
import { columnLabel, headingOf, type Column } from '../flow/formats';
import type { Variable } from '../flow/variables';
import { t } from '../i18n';
import { Icon } from './icons';
import { SearchMenu } from './Menu';

/** Columns for programs and accounting. Whoever needs one finds it with "Show all". */
const RARE = /^(base_|is_|no_|has_)|(_id|_ids|_applied|invoiced|refunded|canceled|shipped)$|compensation|_tax_/;

/** Which columns a table has, in which order and under which heading. */
export function TableColumns({ variable, columns, onChange }: { variable: Variable; columns: Column[]; onChange: (columns: Column[]) => void }): JSX.Element {
  const hint = useId();
  const list = useRef<HTMLUListElement>(null);
  const [anchor, setAnchor] = useState<HTMLElement | null>(null);
  /** The heading somebody is writing */
  const [writing, setWriting] = useState<{ name: string; text: string } | null>(null);
  const [moving, setMoving] = useState<string | null>(null);
  const pressed = useRef<{ name: string; x: number; y: number } | null>(null);
  const others = (variable.columns ?? []).filter((name) => !columns.some((c) => c.name === name));
  const nameOf = ({ name, heading }: Column): string => heading || columnLabel(variable, name);

  const move = (name: string, to: number): void => {
    const from = columns.findIndex((c) => c.name === name);
    if (to >= 0 && to < columns.length && to !== from) {
      const next = columns.filter((c) => c.name !== name);
      next.splice(to, 0, columns[from]);
      onChange(next);
    }
  };
  /** The column takes the place of another one once it's dragged over its middle. */
  const drag = (e: PointerEvent<HTMLUListElement>): void => {
    const start = pressed.current;
    if (start === null || (moving === null && Math.hypot(e.clientX - start.x, e.clientY - start.y) < 5)) {
      return;
    }
    if (moving === null) {
      // From here on it's no click anymore
      e.currentTarget.setPointerCapture(e.pointerId);
      setMoving(start.name);
    }
    const from = columns.findIndex((c) => c.name === start.name);
    const to = [...e.currentTarget.children].findIndex((item, i) => {
      const { left, right, top, bottom } = item.getBoundingClientRect();
      const middle = (left + right) / 2;
      return e.clientY >= top && e.clientY <= bottom && (i < from ? e.clientX >= left && e.clientX < middle : e.clientX > middle && e.clientX <= right);
    });
    if (to >= 0) {
      move(start.name, to);
    }
  };
  const drop = (): void => {
    pressed.current = null;
    setMoving(null);
  };
  const byKey = (e: KeyboardEvent, column: Column): void => {
    const step = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1 }[e.key];
    if (e.altKey && step !== undefined) {
      e.preventDefault();
      const button = e.currentTarget as HTMLElement;
      move(column.name, columns.indexOf(column) + step);
      // An element that is put elsewhere loses the keyboard
      requestAnimationFrame(() => button.focus());
    }
  };
  const rename = (): void => {
    if (writing !== null) {
      onChange(columns.map((c) => (c.name === writing.name ? { ...c, heading: headingOf(writing.text) } : c)));
      setWriting(null);
      requestAnimationFrame(() => {
        // Not when somebody went on to another field
        if (document.activeElement === document.body) {
          list.current?.querySelector<HTMLElement>(`[data-column="${writing.name}"]`)?.focus();
        }
      });
    }
  };

  return (
    <div className="wfe-format__field" role="group" aria-label={t('Columns')}>
      {t('Columns')}
      <ul ref={list} className="wfe-picked is-sortable" onPointerMove={drag} onPointerUp={drop} onPointerCancel={drop}>
        {columns.map((column) =>
          writing?.name === column.name ? (
            <li key={column.name}>
              <input
                type="text"
                // eslint-disable-next-line jsx-a11y/no-autofocus
                autoFocus
                aria-label={t('Heading of the column')}
                value={writing.text}
                placeholder={columnLabel(variable, column.name)}
                maxLength={60}
                size={Math.max(8, writing.text.length)}
                onFocus={(e) => e.currentTarget.select()}
                onChange={(e) => setWriting({ name: column.name, text: e.target.value })}
                onBlur={rename}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') {
                    e.preventDefault();
                    rename();
                  } else if (e.key === 'Escape') {
                    e.stopPropagation();
                    setWriting(null);
                  }
                }}
              />
            </li>
          ) : (
            <li key={column.name} className={moving === column.name ? 'is-moving' : undefined} onPointerDown={(e) => (pressed.current = e.button === 0 ? { name: column.name, x: e.clientX, y: e.clientY } : null)}>
              <button type="button" className="wfe-picked__name" data-column={column.name} aria-describedby={hint} onClick={() => setWriting({ name: column.name, text: nameOf(column) })} onKeyDown={(e) => byKey(e, column)}>
                {nameOf(column)}
              </button>
              {columns.length > 1 && (
                <button type="button" aria-label={`${t('Remove')} ${nameOf(column)}`} onClick={() => onChange(columns.filter((c) => c !== column))}>
                  <Icon name="close" size={12} />
                </button>
              )}
            </li>
          ),
        )}
      </ul>
      <small id={hint} className="wfe-hint">
        {t('Click a column to change its heading. Drag it to another place, or press Alt and an arrow key.')}
      </small>
      {others.length > 0 && (
        <button type="button" className="wfe-addrow" onClick={(e) => setAnchor(e.currentTarget)}>
          <Icon name="plus" size={14} />
          {t('Add column')}
        </button>
      )}
      {anchor && (
        <SearchMenu
          anchor={anchor}
          groups={[{ label: t('Columns'), items: others.map((name) => ({ key: name, label: columnLabel(variable, name), rare: RARE.test(name) })) }]}
          label={t('Add column')}
          placeholder={t('Search, for example “price”')}
          onPick={(name) => {
            setAnchor(null);
            onChange([...columns, { name, heading: headingOf(columnLabel(variable, name)) }]);
          }}
          onClose={() => setAnchor(null)}
        />
      )}
    </div>
  );
}
