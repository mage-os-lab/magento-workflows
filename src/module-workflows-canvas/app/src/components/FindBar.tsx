/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useSame } from '../same';
import { t } from '../i18n';
import { Icon } from './icons';

/** What is looked for. A new object brings the keyboard back into the field. */
export interface Search {
  /** Leave out the query to select the current one. */
  text?: string;
}

interface Props {
  search: Search;
  find: (text: string) => string[];
  /** The selected step. */
  current: string | null;
  onHits: (hits: string[]) => void;
  onGoTo: (id: string) => void;
  onClose: () => void;
}

/** Ctrl+F in the workflow, like the one of a browser: Enter goes on to the next step, Shift+Enter back. */
export function FindBar({ search, find, current, onHits, onGoTo, onClose }: Props): JSX.Element {
  const field = useRef<HTMLInputElement>(null);
  const last = useRef<Search | null>(null);
  // Typing belongs to the field. The canvas only needs to know when different cards match.
  const [text, setText] = useState(search.text ?? '');
  const hits = useSame(useMemo(() => find(text), [find, text]));
  useEffect(() => onHits(hits), [hits, onHits]);
  useLayoutEffect(() => {
    if (last.current === search) return;
    if (search.text !== undefined && search.text !== text) {
      setText(search.text);
      return;
    }
    last.current = search;
    field.current?.focus();
    field.current?.select();
  }, [search, text]);
  const at = current === null ? -1 : hits.indexOf(current);
  // While somebody types, the first hit comes into sight
  useEffect(() => {
    if (last.current === search && at < 0 && hits.length > 0) {
      onGoTo(hits[0]);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [search, text]);
  const go = (by: 1 | -1): void => {
    if (hits.length > 0) {
      onGoTo(hits[(at + by + hits.length) % hits.length]);
    }
  };
  const isEmpty = text.trim() === '';
  return (
    <div className="wfe-find" role="search" aria-label={t('Find in this workflow')}>
      <div className="wfe-search">
        <Icon name="search" size={16} />
        <input
          ref={field}
          type="text"
          aria-label={t('Find in this workflow')}
          placeholder={t('Find in this workflow')}
          value={text}
          onChange={(e) => setText(e.target.value)}
          onKeyDown={(e) => {
            const by = e.key === 'Enter' ? (e.shiftKey ? -1 : 1) : e.key === 'ArrowDown' ? 1 : e.key === 'ArrowUp' ? -1 : 0;
            if (by !== 0) {
              e.preventDefault();
              go(by);
            } else if (e.key === 'Escape') {
              e.stopPropagation();
              onClose();
            }
          }}
        />
      </div>
      <span role="status">{isEmpty ? '' : hits.length === 0 ? t('Nothing found.') : t('%1 of %2').replace('%1', String(Math.max(0, at) + 1)).replace('%2', String(hits.length))}</span>
      <button type="button" className="wfe-iconbutton is-up" title={t('Previous')} aria-label={t('Previous')} disabled={hits.length < 2} onClick={() => go(-1)}>
        <Icon name="chevronDown" size={16} />
      </button>
      <button type="button" className="wfe-iconbutton" title={t('Next')} aria-label={t('Next')} disabled={hits.length < 2} onClick={() => go(1)}>
        <Icon name="chevronDown" size={16} />
      </button>
      <button type="button" className="wfe-iconbutton" title={t('Close')} aria-label={t('Close')} onClick={onClose}>
        <Icon name="close" size={16} />
      </button>
    </div>
  );
}
