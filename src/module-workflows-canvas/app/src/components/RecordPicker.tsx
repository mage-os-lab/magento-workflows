/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useState } from 'react';
import { t } from '../i18n';
import { messageOf, type Api } from '../flow/api';
import type { Doc } from '../flow/doc';
import type { RecentRecord } from '../flow/variables';
import { Field } from './Fields';
import { Icon } from './icons';

/** Choose one order, customer or product that the workflow can start with. */
export function RecordPicker({ label, doc, api, recent, record, takesNewest = false, onRecord }: {
  label: string;
  doc: Doc;
  api: Api;
  /** For people who may not search. */
  recent: RecentRecord[];
  record: RecentRecord | null;
  /** Start with the newest one that fits. Only where nothing happens for real. */
  takesNewest?: boolean;
  onRecord: (record: RecentRecord | null) => void;
}): JSX.Element {
  const id = useId();
  const [query, setQuery] = useState('');
  const [found, setFound] = useState<{ query: string | null; items: RecentRecord[]; error?: string }>({ query: null, items: [] });
  const [current, setCurrent] = useState(0);
  const [choosing, setChoosing] = useState(false);
  /** Enter was pressed before the answer was there. */
  const [isHurried, setHurried] = useState(false);
  useEffect(() => {
    if (takesNewest && record === null && !choosing && query === '' && found.query === '' && found.items[0]) {
      onRecord(found.items[0]);
    }
  }, [takesNewest, found, query, record, choosing, onRecord]);
  useEffect(() => {
    if (record !== null) {
      return undefined;
    }
    let isLatest = true;
    const show = (items: RecentRecord[], error?: string): void => {
      if (isLatest) {
        setFound({ query, items: items.slice(0, 8), error });
        setCurrent(0);
      }
    };
    const timer = setTimeout(() => {
      (takesNewest && query === '' ? api.newest(doc) : api.search(doc.meta, query)).then(
        (items) => show(items),
        (e) => show(recent.filter((r) => r.label.toLowerCase().includes(query.toLowerCase())), messageOf(e)),
      );
    }, query === '' ? 0 : 250);
    return () => {
      isLatest = false;
      clearTimeout(timer);
    };
  }, [api, record, query, doc, recent, takesNewest]);
  const pick = (r: RecentRecord): void => {
    onRecord({ ...r, query: found.query ?? '' });
    setChoosing(false);
    setHurried(false);
    setQuery('');
  };
  useEffect(() => {
    if (isHurried && found.query === query) {
      setHurried(false);
      if (found.items[0]) {
        pick(found.items[0]);
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isHurried, found, query]);
  return (
    <Field label={label} required group>
      {() =>
        record === null ? (
          <div className="wfe-searchfield is-open">
            <input
              type="text"
              // eslint-disable-next-line jsx-a11y/no-autofocus
              autoFocus={choosing}
              role="combobox"
              aria-expanded="true"
              aria-controls={`${id}-records`}
              aria-activedescendant={found.items[current] ? `${id}-${current}` : undefined}
              aria-label={t('Search records')}
              placeholder={t('Number, name, email or SKU')}
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              onKeyDown={(e) => {
                const count = found.items.length;
                if (e.key === 'Enter') {
                  e.preventDefault();
                  if (found.query !== query) {
                    setHurried(true);
                  } else if (found.items[current]) {
                    pick(found.items[current]);
                  }
                } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && count > 0) {
                  e.preventDefault();
                  setCurrent((c) => (c + (e.key === 'ArrowDown' ? 1 : count - 1)) % count);
                } else if (e.key === 'Escape' && choosing && takesNewest) {
                  e.stopPropagation();
                  e.preventDefault(); // or a dialog around it closes
                  setChoosing(false);
                }
              }}
            />
            <div className="wfe-options is-static" id={`${id}-records`} {...(found.items.length > 0 ? { role: 'listbox', 'aria-label': t('Records') } : { role: 'status' })}>
              {found.items.map((r, i) => (
                <div key={`${r.id} ${r.hint ?? ''}`} id={`${id}-${i}`} role="option" aria-selected={i === current} className={i === current ? 'is-current' : ''} onPointerMove={() => setCurrent(i)} onClick={() => pick(r)}>
                  {r.label}
                  {r.hint && <small>{r.hint}</small>}
                </div>
              ))}
              {found.items.length === 0 && <p>{found.query === null ? t('Loading…') : (found.error ?? t('Nothing found.'))}</p>}
            </div>
          </div>
        ) : (
          <button
            type="button"
            className="wfe-pick"
            onClick={() => {
              // Nothing is tested with the old one while somebody looks for another
              setChoosing(true);
              onRecord(null);
            }}
          >
            <span>
              {record.label}
              {record.hint && <small>{record.hint}</small>}
            </span>
            <Icon name="chevronDown" size={14} />
          </button>
        )
      }
    </Field>
  );
}
