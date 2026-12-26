/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useState } from 'react';
import { dateLabel, t } from '../i18n';
import type { Api } from '../flow/api';
import { Field } from './Fields';
import { labelled, useNewEntry } from './FormState';
import { Icon } from './icons';
import { selectAll } from './NumberInput';

/** One line of a schedule, as the scheduler package stores it. */
export interface Rule {
  every: 'once' | 'hour' | 'day' | 'week' | 'month';
  at?: string;
  date?: string;
  days?: number[];
  day_of_month?: number;
  minute?: number;
  interval?: number;
}

interface Schedule {
  rules: Rule[];
  until: string | null;
}

/** Plain cron expressions the form can show as well. */
function parseSchedule(value: string): Schedule | null {
  if (value.trim().startsWith('{')) {
    try {
      const parsed = JSON.parse(value) as Partial<Schedule>;
      return Array.isArray(parsed.rules) && parsed.rules.length > 0 ? { rules: parsed.rules, until: parsed.until ?? null } : null;
    } catch {
      return null;
    }
  }
  const cron = /^(\d{1,2}) (\d{1,2}|\*) (\d{1,2}|\*) \* ([\d,]+|\*)$/.exec(value.trim());
  if (!cron) {
    return null;
  }
  const [, minute, hour, day, weekdays] = cron;
  if (hour === '*') {
    return day === '*' && weekdays === '*' ? { rules: [{ every: 'hour', minute: Number(minute) }], until: null } : null;
  }
  const at = `${hour.padStart(2, '0')}:${minute.padStart(2, '0')}`;
  if (day !== '*' && weekdays !== '*') {
    return null;
  }
  if (day !== '*') {
    return { rules: [{ every: 'month', at, day_of_month: Number(day) }], until: null };
  }
  return weekdays === '*'
    ? { rules: [{ every: 'day', at }], until: null }
    : { rules: [{ every: 'week', at, days: weekdays.split(',').map((d) => Number(d) % 7) }], until: null };
}

const DAYS = [1, 2, 3, 4, 5, 6, 0];
const WEEKDAYS = [1, 2, 3, 4, 5];

type Often = Rule['every'] | 'weekday';

export function ScheduleField({ value, websites, api, readOnly, onChange }: { value: string; /** Of the workflow: their time zone counts */ websites: number[]; api: Api; readOnly: boolean; onChange: (value: string) => void }): JSX.Element {
  const schedule = useMemo(() => parseSchedule(value), [value]);
  const [advanced, setAdvanced] = useState(schedule === null);
  const [preview, setPreview] = useState<Awaited<ReturnType<Api['schedule']>> | null>(null);
  useEffect(() => {
    let current = true;
    const timer = setTimeout(() => {
      api.schedule(value, websites).then(
        (p) => current && setPreview(p),
        () => current && setPreview(null),
      );
    }, 300);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [api, value, websites]);

  const { list, added } = useNewEntry<HTMLElement>();
  // What runs only once has no last day
  const write = ({ rules, until }: Schedule): void => onChange(JSON.stringify({ rules, until: rules.some((rule) => rule.every !== 'once') ? until : null }));
  const setRule = (index: number, rule: Rule): void => {
    if (schedule) {
      write({ ...schedule, rules: schedule.rules.map((r, i) => (i === index ? rule : r)) });
    }
  };

  return (
    <section className="wfe-panel__section" ref={list}>
      <h3>{t('When?')}</h3>
      {schedule !== null && !advanced ? (
        <>
          {schedule.rules.map((rule, i) => (
            <RuleRow key={i} rule={rule} readOnly={readOnly} onChange={(r) => setRule(i, r)} onRemove={schedule.rules.length > 1 ? () => write({ ...schedule, rules: schedule.rules.filter((_, n) => n !== i) }) : undefined} />
          ))}
          {!readOnly && (
            <button
              type="button"
              data-once
              className="wfe-addrow"
              onClick={() => {
                write({ ...schedule, rules: [...schedule.rules, { every: 'day', at: '09:00' }] });
                added();
              }}
            >
              <Icon name="plus" size={14} />
              {t('Add another time')}
            </button>
          )}
          {schedule.rules.some((rule) => rule.every !== 'once') && (
            <Field label={t('Last day')} help={t('Leave empty to keep it running.')}>
              {(id) => <input type="date" {...labelled(id)} value={schedule.until ?? ''} disabled={readOnly} onChange={(e) => write({ ...schedule, until: e.target.value || null })} />}
            </Field>
          )}
        </>
      ) : (
        <Field label={t('Cron expression')} required help={t('For people who know cron, for example 0 9 * * 1-5.')}>
          {(id) => <input type="text" className="is-code" {...labelled(id)} value={value} disabled={readOnly} spellCheck={false} onChange={(e) => onChange(e.target.value)} />}
        </Field>
      )}
      {(schedule !== null || advanced) && (
        <button type="button" className="wfe-link" disabled={readOnly || (advanced && schedule === null)} onClick={() => setAdvanced(!advanced)}>
          {advanced ? t('Back to the simple form') : t('Use a cron expression (for experts)')}
        </button>
      )}
      {advanced && schedule === null && !readOnly && (
        <button type="button" className="wfe-link" onClick={() => { setAdvanced(false); onChange('0 9 * * *'); }}>
          {t('Start over with the simple form')}
        </button>
      )}
      {preview && (
        <div className="wfe-preview" role="status">
          {preview.valid ? (
            <>
              <strong>{preview.description}</strong>
              <span>{preview.next.length === 1 ? t('Next run:') : t('Next runs:')}</span>
              <ul>
                {preview.next.map((n) => (
                  <li key={n}>{dateLabel(n, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' })}</li>
                ))}
              </ul>
              <small>
                {t('Time zone:')} {preview.timezone}
              </small>
            </>
          ) : (
            <span className="wfe-hint is-error">{preview.error}</span>
          )}
        </div>
      )}
    </section>
  );
}

/** Always within its limits, but it can be empty until another number is typed. */
function NumberInput({ min, max, value, readOnly, onChange }: { min: number; max: number; value: number; readOnly: boolean; onChange: (value: number) => void }): JSX.Element {
  const [isEmpty, setEmpty] = useState(false);
  return (
    <input
      type="number"
      min={min}
      max={max}
      value={isEmpty ? '' : value}
      disabled={readOnly}
      onFocus={selectAll}
      onBlur={() => setEmpty(false)}
      onChange={(e) => {
        setEmpty(e.target.value === '');
        if (e.target.value !== '') {
          onChange(Math.min(max, Math.max(min, Math.round(Number(e.target.value)))));
        }
      }}
    />
  );
}

function RuleRow({ rule, readOnly, onChange, onRemove }: { rule: Rule; readOnly: boolean; onChange: (rule: Rule) => void; onRemove?: () => void }): JSX.Element {
  const names = [t('Sunday'), t('Monday'), t('Tuesday'), t('Wednesday'), t('Thursday'), t('Friday'), t('Saturday')];
  const today = new Date();
  // The days stay there to choose, so that nothing disappears while somebody clicks them
  const isWeekdays = rule.every === 'week' && WEEKDAYS.every((d) => rule.days?.includes(d)) && rule.days?.length === WEEKDAYS.length;
  const change = (choice: Often): void => {
    const every = choice === 'weekday' ? 'week' : choice;
    const at = rule.at ?? '09:00';
    onChange(
      {
        once: { every, at, date: `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}` },
        hour: { every, minute: 0, interval: 1 },
        day: { every, at },
        week: { every, at, days: choice === 'weekday' ? WEEKDAYS : [1] },
        month: { every, at, day_of_month: 1 },
      }[every],
    );
  };
  const often: Record<Often, string> = { day: t('Every day'), weekday: t('Every weekday'), week: t('Every week'), month: t('Every month'), hour: t('Every hour'), once: t('Only once') };
  return (
    <div className="wfe-rule" data-entry="">
      <div className="wfe-row">
        <select aria-label={t('How often')} value={isWeekdays ? 'weekday' : rule.every} disabled={readOnly} onChange={(e) => change(e.target.value as Often)}>
          {Object.entries(often).map(([every, label]) => (
            <option key={every} value={every}>
              {label}
            </option>
          ))}
        </select>
        {rule.every !== 'hour' && <input type="time" aria-label={t('Time')} value={rule.at ?? '09:00'} disabled={readOnly} onChange={(e) => onChange({ ...rule, at: e.target.value })} />}
        {onRemove && !readOnly && (
          <button type="button" data-once className="wfe-iconbutton" aria-label={`${t('Remove')} ${often[rule.every]} ${rule.at ?? ''}`.trim()} onClick={onRemove}>
            <Icon name="close" size={14} />
          </button>
        )}
      </div>
      {rule.every === 'once' && <input type="date" aria-label={t('Date')} value={rule.date ?? ''} disabled={readOnly} onChange={(e) => onChange({ ...rule, date: e.target.value })} />}
      {rule.every === 'week' && (
        <div className="wfe-days" role="group" aria-label={t('Weekdays')}>
          {DAYS.map((d) => {
            const on = (rule.days ?? []).includes(d);
            return (
              <button key={d} type="button" aria-pressed={on} aria-label={names[d]} disabled={readOnly || (on && rule.days?.length === 1)} onClick={() => onChange({ ...rule, days: on ? rule.days?.filter((x) => x !== d) : [...(rule.days ?? []), d].sort() })}>
                {names[d].slice(0, 2)}
              </button>
            );
          })}
        </div>
      )}
      {rule.every === 'month' && (
        <label className="wfe-row">
          {t('On day')}
          <NumberInput min={1} max={31} value={rule.day_of_month ?? 1} readOnly={readOnly} onChange={(day) => onChange({ ...rule, day_of_month: day })} />
        </label>
      )}
      {rule.every === 'hour' && (
        <label className="wfe-row">
          {t('Minute')}
          <NumberInput min={0} max={59} value={rule.minute ?? 0} readOnly={readOnly} onChange={(minute) => onChange({ ...rule, minute })} />
        </label>
      )}
    </div>
  );
}
