/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useRef, useState } from 'react';
import { fetchSuggestions } from '../flow/api';
import { isUnknown } from '../flow/unknown';
import { variableLabel, type Variable } from '../flow/variables';
import { t } from '../i18n';
import { SEARCH_DEBOUNCE_MS, splitTags } from '../multiValue';
import { labelled } from './FormState';
import { Icon } from './icons';
import { VariableMenu } from './TokenInput';

/**
 * A list of short texts as chips. Stored with commas between them. They can be
 * typed, pasted, picked from what the shop knows, or be values of the workflow.
 */
export function TagsInput({ labelledBy, value, variables, suggestUrl, readOnly = false, onChange }: { labelledBy: string; value: unknown; variables: Variable[]; suggestUrl?: string; readOnly?: boolean; onChange: (v: string) => void }): JSX.Element {
  const id = useId();
  const tags = splitTags(value);
  const box = useRef<HTMLDivElement>(null);
  const field = useRef<HTMLInputElement>(null);
  const [text, setText] = useState('');
  const [found, setFound] = useState<string[]>([]);
  const [open, setOpen] = useState(false);
  const [current, setCurrent] = useState(-1);
  const [menu, setMenu] = useState<HTMLElement | null>(null);
  const isThere = (tag: string): boolean => tags.some((x) => x.toLowerCase() === tag.toLowerCase());
  const offered = open ? found.filter((tag) => !isThere(tag)) : [];

  const add = (added: string): void => {
    const next = [...tags];
    for (const tag of splitTags(added)) {
      if (!next.some((x) => x.toLowerCase() === tag.toLowerCase())) {
        next.push(tag);
      }
    }
    if (next.length > tags.length) {
      onChange(next.join(','));
    }
    setText('');
    setCurrent(-1);
  };

  useEffect(() => {
    if (!open || !suggestUrl) {
      return undefined;
    }
    let isLatest = true;
    const timer = setTimeout(() => {
      void fetchSuggestions(suggestUrl, text.trim()).then((answer) => {
        if (isLatest) {
          setFound(answer);
          setCurrent(-1);
        }
      });
    }, text === '' ? 0 : SEARCH_DEBOUNCE_MS);
    return () => {
      isLatest = false;
      clearTimeout(timer);
    };
  }, [open, text, suggestUrl]);

  return (
    <div
      className="wfe-searchfield"
      ref={box}
      onBlur={(e) => {
        if (!box.current?.contains(e.relatedTarget)) {
          setOpen(false);
          add(text);
        }
      }}
    >
      {tags.length > 0 && (
        <ul className="wfe-picked">
          {tags.map((tag) => {
            const path = /^\{\{\s*([\w.-]+)[^}]*\}\}$/.exec(tag)?.[1];
            const name = path === undefined ? tag : variableLabel(path);
            return (
              <li key={tag} className={path === undefined ? '' : isUnknown(path) ? 'is-value is-missing' : 'is-value'}>
                {name}
                {!readOnly && (
                  <button
                    type="button"
                    aria-label={`${t('Remove')} ${name}`}
                    onClick={() => {
                      onChange(tags.filter((x) => x !== tag).join(','));
                      field.current?.focus();
                    }}
                  >
                    <Icon name="close" size={12} />
                  </button>
                )}
              </li>
            );
          })}
        </ul>
      )}
      {!readOnly && (
        <div className="wfe-tokens">
          <input
            ref={field}
            type="text"
            {...labelled(labelledBy)}
            {...(suggestUrl ? { role: 'combobox', 'aria-expanded': offered.length > 0, 'aria-controls': `${id}-options`, 'aria-activedescendant': offered[current] ? `${id}-${current}` : undefined } : {})}
            autoComplete="off"
            placeholder={t('Type and press Enter')}
            value={text}
            onFocus={() => setOpen(true)}
            onChange={(e) => {
              const typed = e.target.value;
              setOpen(true);
              if (typed.endsWith('{{') && variables.length > 0) {
                setText(typed.slice(0, -2));
                setMenu(e.currentTarget);
              } else if (typed.endsWith(',') && !typed.includes('{{')) {
                add(typed); // also from the keyboards of phones
              } else {
                setText(typed);
              }
            }}
            onPaste={(e) => {
              const pasted = e.clipboardData.getData('text/plain');
              if (/[,\n\t]/.test(pasted.trim())) {
                e.preventDefault();
                add(text + pasted);
              }
            }}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                add(offered[current] ?? text);
              } else if (e.key === 'Backspace' && text === '' && tags.length > 0) {
                onChange(tags.slice(0, -1).join(','));
              } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && offered.length > 0) {
                e.preventDefault();
                setCurrent((c) => (e.key === 'ArrowDown' ? (c + 1) % offered.length : (c <= 0 ? offered.length : c) - 1));
              } else if (e.key === 'ArrowDown') {
                setOpen(true);
              } else if (e.key === 'Escape' && offered.length > 0) {
                e.stopPropagation();
                setOpen(false);
              }
            }}
          />
          {variables.length > 0 && (
            <button
              type="button"
              className="wfe-tokens__add"
              title={t('Insert a value')}
              aria-label={t('Insert a value')}
              onMouseDown={(e) => e.preventDefault()}
              onClick={(e) => {
                field.current?.focus(); // Escape leads back here
                setMenu(e.currentTarget);
              }}
            >
              <Icon name="plus" size={16} />
            </button>
          )}
        </div>
      )}
      {offered.length > 0 && menu === null && (
        <div className="wfe-options" id={`${id}-options`} role="listbox" aria-label={t('Suggestions')}>
          {offered.map((tag, i) => (
            <div
              key={tag}
              id={`${id}-${i}`}
              role="option"
              aria-selected={i === current}
              className={i === current ? 'is-current' : ''}
              onPointerMove={() => setCurrent(i)}
              onMouseDown={(e) => {
                e.preventDefault();
                add(tag);
              }}
            >
              {tag}
            </div>
          ))}
        </div>
      )}
      {menu && (
        <VariableMenu
          anchor={menu}
          variables={variables}
          accepts="text"
          onPick={(path) => {
            setMenu(null);
            add(`{{ ${path} }}`);
            field.current?.focus();
          }}
          onClose={() => setMenu(null)}
        />
      )}
    </div>
  );
}
