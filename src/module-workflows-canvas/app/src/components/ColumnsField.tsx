/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useState } from 'react';
import { fetchOptions, sorry } from '../flow/api';
import { mergeColumns, writeColumns, type ColumnValues } from '../flow/columns';
import type { Variable } from '../flow/variables';
import { t } from '../i18n';
import type { MountConfig } from '../types';
import { useNewEntry } from './FormState';
import { Icon } from './icons';
import { TokenInput } from './TokenInput';

/** One input per column of a spreadsheet instead of a text with "column = value" lines. */
export function ColumnsField({
  values,
  source,
  of,
  config,
  variables,
  readOnly,
  onChange,
}: {
  values: ColumnValues;
  source: string;
  /** The chosen table */
  of: string;
  config: MountConfig;
  variables: Variable[];
  readOnly: boolean;
  onChange: (text: string) => void;
}): JSX.Element {
  const id = useId();
  const [columns, setColumns] = useState<string[] | null>(null);
  /** Why they can't be read */
  const [problem, setProblem] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);
  const [name, setName] = useState('');
  // Names without a value yet aren't stored
  const [added, setAdded] = useState<string[]>([]);
  const entries = useNewEntry<HTMLDivElement>();
  useEffect(() => {
    let current = true;
    setColumns(null);
    setProblem(null);
    if (of !== '') {
      fetchOptions(config, source, of)
        .catch(() => [{ value: '', label: sorry() }])
        .then((options) => {
          if (current) {
            setProblem(options.find((o) => o.value === '')?.label ?? null);
            setColumns(options.map((o) => String(o.value)).filter((v) => v !== ''));
          }
        });
    }
    return () => {
      current = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [source, of, attempt]);

  if (of === '') {
    return <p className="wfe-hint">{t('First choose the sheet above. Then its columns appear here.')}</p>;
  }
  if (columns === null) {
    return <p className="wfe-hint" role="status">{t('Reading the columns…')}</p>;
  }
  const names = values.map(([n]) => n);
  const rows = mergeColumns(columns, [...values, ...added.filter((a) => !names.includes(a)).map((a): [string, string] => [a, ''])]);
  const write = (changed: string, value: string | null): void =>
    onChange(writeColumns(rows.filter((r) => value !== null || r.name !== changed).map((r) => [r.name, r.name === changed ? (value ?? '') : r.value])));
  const add = (): void => {
    const next = name.trim();
    if (next !== '' && !rows.some((r) => r.name.toLowerCase() === next.toLowerCase())) {
      setAdded([...added, next]);
      entries.added();
    }
    setName('');
  };
  return (
    <div className="wfe-columns" ref={entries.list}>
      {rows.map((row, i) => (
        <div key={row.name} className="wfe-columns__row" data-entry="">
          <span id={`${id}-${i}`}>
            {row.name}
            {!row.known && columns.length > 0 && <small className="is-warning">{t('Not in the sheet')}</small>}
            {!row.known && !readOnly && (
              <button
                type="button"
                className="wfe-iconbutton"
                aria-label={`${t('Remove')} ${row.name}`}
                onClick={() => {
                  setAdded(added.filter((a) => a !== row.name));
                  write(row.name, null);
                }}
              >
                <Icon name="close" size={12} />
              </button>
            )}
          </span>
          <TokenInput value={row.value} variables={variables.filter((v) => v.type === 'text')} labelledBy={`${id}-${i}`} placeholder={t('Leave empty')} readOnly={readOnly} onChange={(v) => write(row.name, v)} />
        </div>
      ))}
      {problem !== null && !readOnly && (
        <p className="wfe-hint is-error" role="alert">
          {problem}{' '}
          <button type="button" className="wfe-link" onClick={() => setAttempt(attempt + 1)}>
            {t('Try again')}
          </button>
        </p>
      )}
      {columns.length === 0 && problem === null && !readOnly && (
        <>
          <p className="wfe-hint">{t('The sheet is empty. Add the columns you want, their names become the first row.')}</p>
          <div className="wfe-row">
            <input
              type="text"
              aria-label={t('Name of the column')}
              placeholder={t('Name of the column')}
              maxLength={100}
              value={name}
              onChange={(e) => setName(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') {
                  e.preventDefault();
                  add();
                }
              }}
            />
            <button type="button" className="wfe-link" disabled={name.trim() === ''} onClick={add}>
              <Icon name="plus" size={14} />
              {t('Add column')}
            </button>
          </div>
        </>
      )}
    </div>
  );
}
