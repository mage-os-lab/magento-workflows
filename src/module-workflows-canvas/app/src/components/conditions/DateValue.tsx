/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useRef, useState } from 'react';
import { relativeDateHint } from '../../conditionTree';
import type { Variable } from '../../flow/variables';
import { t } from '../../i18n';
import { selectAll } from '../NumberInput';
import { TokenInput } from '../TokenInput';

/** Stored as "-30 days", which the engine works out on the day it runs. */
const FROM_TODAY = /^([+-])\s*(\d+)\s+(hour|day|week|month)s?$/i;

/** "-day" = days ago, "+week" = weeks from now, "date" = a day from the calendar, "other" = anything else */
type Kind = string;

export function kindOfDate(value: string): Kind {
  const [, direction, , unit] = FROM_TODAY.exec(value) ?? [];
  return unit ? direction + unit.toLowerCase() : /^\d{4}-\d\d-\d\d$/.test(value) ? 'date' : value === '' ? '-day' : 'other';
}

function kinds(count: number, current: Kind): Array<[Kind, string]> {
  const one = count === 1;
  const hours: Array<[Kind, string]> = [
    ['-hour', one ? t('hour ago') : t('hours ago')],
    ['+hour', one ? t('hour from now') : t('hours from now')],
  ];
  return [
    // Most conditions only know the day
    ...hours.filter(([kind]) => kind === current),
    ['-day', one ? t('day ago') : t('days ago')],
    ['-week', one ? t('week ago') : t('weeks ago')],
    ['-month', one ? t('month ago') : t('months ago')],
    ['+day', one ? t('day from now') : t('days from now')],
    ['+week', one ? t('week from now') : t('weeks from now')],
    ['+month', one ? t('month from now') : t('months from now')],
    ['date', t('a date')],
    ['other', t('another value')],
  ];
}

/** What a date is compared with: "30 days ago", a day from the calendar or any value of the workflow. */
export function DateValue({ label, value, variables, isMissing, onChange }: { label: string; value: string; variables: Variable[]; isMissing: boolean; onChange: (value: string) => void }): JSX.Element {
  const id = useId();
  const [kind, setKind] = useState(() => kindOfDate(value));
  const written = useRef(value);
  useEffect(() => {
    if (value !== written.current) {
      written.current = value;
      setKind(kindOfDate(value));
    }
  }, [value]);
  const write = (next: string): void => {
    written.current = next;
    onChange(next);
  };
  const count = FROM_TODAY.exec(value)?.[2] ?? '';
  const fromToday = (amount: string, to: Kind): string => (/^\d+$/.test(amount) ? `${to.charAt(0)}${Number(amount)} ${to.slice(1)}s` : '');
  const change = (to: Kind): void => {
    setKind(to);
    if (to !== 'other') {
      write(to === 'date' ? '' : fromToday(count, to));
    }
  };
  return (
    <div className={`wfe-cond__value is-wide${isMissing ? ' is-invalid' : ''}`}>
      <span id={id} hidden>
        {label}
      </span>
      <div className={`wfe-duration${kind === 'other' ? ' is-stacked' : kind === 'date' ? ' is-date' : ''}`}>
        {kind === 'other' ? (
          <TokenInput value={value} variables={variables} labelledBy={id} onChange={write} />
        ) : (
          <input
            key={kind === 'date' ? 'date' : 'number'}
            type={kind === 'date' ? 'date' : 'number'}
            min={kind === 'date' ? undefined : 0}
            aria-labelledby={id}
            value={kind === 'date' ? value : count}
            onFocus={kind === 'date' ? undefined : selectAll}
            onChange={(e) => write(kind === 'date' ? e.target.value : fromToday(e.target.value, kind))}
          />
        )}
        <select aria-label={`${label}: ${t('Kind of date')}`} value={kind} onChange={(e) => change(e.target.value)}>
          {kinds(Number(count), kind).map(([code, name]) => (
            <option key={code} value={code}>
              {name}
            </option>
          ))}
        </select>
      </div>
      {kind === 'other' && <span className="wfe-hint">{relativeDateHint()}</span>}
    </div>
  );
}
