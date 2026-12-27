/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { previewableReport } from '../flow/reports';
import { useContext, useEffect, useId, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { parseMultiValue, serializeMultiValue } from '../multiValue';
import { composeDuration, durationUnits, humanizeDuration, longest, splitDuration, timeSpan, type DurationUnit } from '../duration';
import { notOffered } from '../conditionTree';
import { numberLabel, t } from '../i18n';
import { shownNumber } from '../numbers';
import { countsOnly, isTurnedOn } from '../steps';
import type { ConfigField, ConfigFieldOption, MountConfig } from '../types';
import { suggestUrl } from '../flow/api';
import { isLeaving } from '../flow/attention';
import { parseColumns } from '../flow/columns';
import { send } from '../flow/http';
import { SalesPreview } from './SalesPreview';
import { SegmentField } from './SegmentField';
import { isSegmentStart, type SegmentSuggestion } from '../flow/segmentRules';
import { numberOf, takesEmail, unfinished } from '../flow/issues';
import { variableLabel, type Variable } from '../flow/variables';
import { ColumnsField } from './ColumnsField';
import { ConditionsField } from './ConditionsField';
import { Form, labelled, useField } from './FormState';
import { NumberInput, selectAll } from './NumberInput';
import { FEW, OptionPicker, PickButton } from './PickButton';
import { showOpened } from './showOpened';
import { SearchField } from './SearchField';
import { SecretField } from './SecretField';
import { TagsInput } from './TagsInput';
import { TokenInput, VariableMenu } from './TokenInput';

/** The inputs of the side panel. */

export function Field({
  label,
  name,
  required = false,
  help,
  shortcut,
  error,
  group = false,
  children,
}: {
  label: string;
  /** What issues call this field, see Issue.field */
  name?: string;
  required?: boolean;
  help?: ReactNode;
  shortcut?: ReactNode;
  error?: string | null;
  /** Several inputs belong to the label. */
  group?: boolean;
  /** Gets the id for labelled() */
  children: (id: string) => ReactNode;
}): JSX.Element {
  const id = useId();
  const { problem, watch } = useField(name);
  // Next to the label nothing below has to make room for it
  const short = error || problem?.atField;
  return (
    <div className={`wfe-field${short || problem ? ' is-invalid' : ''}${problem?.blocking === false && !error ? ' is-hint' : ''}`} data-field={name} {...watch} {...(group ? { role: 'group', ...labelled(id) } : {})}>
      <span className="wfe-field__label">
        <span id={id}>{label}</span>
        {shortcut}
        {short ? (
          <small id={`${id}-note`} className="is-error" role="alert">
            {short}
          </small>
        ) : (
          !required && <small id={problem ? undefined : `${id}-note`}>{t('optional')}</small>
        )}
      </span>
      {children(id)}
      {help && (
        <span id={`${id}-help`} className="wfe-hint">
          {help}
        </span>
      )}
      {!short && problem && <Problem id={`${id}-note`} text={problem.text} />}
    </div>
  );
}

/** Below a field, for what needs a whole sentence. */
export function Problem({ id, text }: { id?: string; text: string }): JSX.Element {
  return (
    <span id={id} className="wfe-hint is-error" role="alert">
      {text}
    </span>
  );
}

export function Toggle({ label, name, help, checked, readOnly, onChange }: { label: string; name?: string; help?: string; checked: boolean; readOnly: boolean; onChange: (v: boolean) => void }): JSX.Element {
  const { problem, watch } = useField(name);
  if (readOnly) {
    // A switch that doesn't react looks broken
    return (
      <Field label={label} name={name} required group>
        {() => <p>{checked ? t('Yes') : t('No')}</p>}
      </Field>
    );
  }
  return (
    <label className={`wfe-toggle${problem ? ' is-invalid' : ''}`} data-field={name} {...watch}>
      <input type="checkbox" role="switch" checked={checked} onChange={(e) => onChange(e.target.checked)} />
      <span>
        {label}
        {problem && (
          <small className="is-error" role="alert">
            {problem.atField ?? problem.text}
          </small>
        )}
        {help && <span className="wfe-hint">{help}</span>}
      </span>
    </label>
  );
}

/** What few people need, open as soon as something in it is filled in or wrong. */
export function MoreSettings({ names, isUsed, children }: { names: string[]; isUsed: boolean; children: ReactNode }): JSX.Element {
  const { problemOf } = useContext(Form);
  const isWrong = names.some((name) => problemOf(name) !== undefined);
  const [wasWrong, setWasWrong] = useState(false);
  const [isOpen, setOpen] = useState(isUsed);
  if (isWrong !== wasWrong) {
    setWasWrong(isWrong);
    setOpen(isOpen || isWrong);
  }
  return (
    <details
      className="wfe-details is-fields"
      open={isOpen}
      onToggle={(e) => {
        setOpen(e.currentTarget.open);
        showOpened(e);
      }}
    >
      <summary>{t('More settings')}</summary>
      {children}
    </details>
  );
}

export interface FieldProps {
  field: ConfigField;
  value: unknown;
  config: MountConfig;
  variables: Variable[];
  /** The other settings, for fields that depend on them. */
  settings?: Record<string, unknown>;
  error?: string | null;
  /** Code of the action or trigger the setting belongs to. */
  place?: string;
  segmentSuggestion?: SegmentSuggestion;
  readOnly: boolean;
  onChange: (value: unknown) => void;
}

const isEmailAddress = ({ path }: Variable): boolean => /(^|[._])email$/.test(path);

/** Ask locally, only on the merchant's click. Typing or leaving the step cancels the lookup. */
function MyEmail({ config, onChange }: { config: MountConfig; onChange: (email: string) => void }): JSX.Element {
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const request = useRef<AbortController | null>(null);
  const latest = useRef(onChange);
  useLayoutEffect(() => {
    latest.current = onChange;
  }, [onChange]);
  useLayoutEffect(() => () => request.current?.abort(), []);

  const fill = async (button: HTMLButtonElement): Promise<void> => {
    if (busy) return;
    setBusy(true);
    setFailed(false);
    const controller = new AbortController();
    request.current = controller;
    try {
      const { ok, body } = await send<{ email?: string }>(config, config.endpoints.myEmail, {}, controller.signal);
      if (controller.signal.aborted) return;
      if (!ok || !body.email) {
        setFailed(true);
        return;
      }
      if (document.activeElement === button) button.closest('.wfe-field')?.querySelector<HTMLElement>('[role="textbox"]')?.focus();
      latest.current(body.email);
    } catch {
      if (!controller.signal.aborted) setFailed(true);
    } finally {
      if (!controller.signal.aborted) setBusy(false);
    }
  };
  return (
    <span className="wfe-my-email">
      <button type="button" className="wfe-link" aria-disabled={busy} onClick={(event) => void fill(event.currentTarget)}>
        {busy ? t('Getting your email…') : t('Use my email')}
      </button>
      {failed && <small className="is-error" role="alert">{t('Couldn’t get your email. Try again or enter it here.')}</small>}
    </span>
  );
}

/** One setting of an action, drawn by its declared type. */
export function SettingField({ field, value, config, variables: all, settings = {}, error, place = '', segmentSuggestion, readOnly, onChange }: FieldProps): JSX.Element {
  // A password has no business in an email
  const known = field.secrets ? all : all.filter((v) => !v.secret);
  const variables = takesEmail(field) ? [...known.filter(isEmailAddress), ...known.filter((v) => !isEmailAddress(v))] : known;
  const list = variables.find((v) => v.path === settings[String(field.list)]);
  const help = field.help ?? field.notice;
  // An example shows what to write, never the code behind a value
  const placeholder = field.placeholder?.replace(/\{[{%].*?[%}]\}/g, '…');
  const text = String(value ?? '');
  if (field.type === 'boolean') {
    return <Toggle name={field.name} label={field.label} help={help} checked={isTurnedOn(value)} readOnly={readOnly} onChange={onChange} />;
  }
  if (field.type === 'conditions') {
    return (
      <Field label={field.label} required={field.required} help={help} group>
        {() => (
          <>
            <ConditionsField
              name={field.name}
              value={text === '' ? null : text}
              entityType={field.entity ?? 'sales_order'}
              config={config}
              variables={variables}
              readOnly={readOnly}
              onChange={(v) => onChange(v ?? '')}
            />
            {!readOnly && field.entity?.startsWith('data.') && !previewableReport(place) && (
              <MatchCount key={countsOnly(place, settings) ? 'count' : 'records'} source={field.entity} conditions={unfinished(text, field.entity) ? null : text}
                limit={countsOnly(place, settings) ? '' : String(settings.limit ?? '')} config={config} />
            )}
            {!readOnly && previewableReport(place) &&
              <SalesPreview config={config} settings={settings} action={place} />}
          </>
        )}
      </Field>
    );
  }
  if (field.type === 'duration') {
    return <DurationField name={field.name} label={field.label} help={help} value={text} readOnly={readOnly} onChange={onChange} />;
  }
  const pairs = field.columns ? parseColumns(text) : null;
  if (field.columns && pairs !== null) {
    return (
      <Field label={field.label} name={field.name} required={field.required} group>
        {() => (
          <ColumnsField
            values={pairs}
            source={field.columns?.source ?? ''}
            of={String(settings[field.columns?.of ?? ''] ?? '')}
            config={config}
            variables={variables}
            readOnly={readOnly}
            onChange={onChange}
          />
        )}
      </Field>
    );
  }
  const options = (field.options ?? []).map((o) => ({ value: String(o.value), label: String(o.label) }));
  // Clearing such a list would only bring the default back
  const isRequired = field.required || (options.length > 0 && String(field.default ?? '') !== '');
  const shortcut = !readOnly && place === 'notify.email' && field.name === 'to' && text === '' && config.endpoints.myEmail
    ? <MyEmail config={config} onChange={onChange} /> : null;
  return (
    <Field label={field.label} name={field.name} required={isRequired} help={help} shortcut={shortcut} error={error} group={field.type === 'multiselect'}>
      {(id) => {
        if ((place === 'data.customer_segment' || isSegmentStart(place)) && field.name === 'segment') {
          return <SegmentField id={id} value={text} config={config} readOnly={readOnly} onChange={onChange} suggestion={segmentSuggestion} />;
        }
        if (field.analytics) {
          return <AnalyticsInput id={id} field={field} value={text} readOnly={readOnly} onChange={onChange} />;
        }
        if (field.options_search) {
          return <SearchField id={id} field={field} multi={field.type === 'multiselect'} value={text} config={config} readOnly={readOnly} onChange={onChange} />;
        }
        if (field.type === 'multiselect') {
          return <CheckList options={options} value={value} readOnly={readOnly} onChange={onChange} />;
        }
        if (field.type === 'secret') {
          return <SecretField id={id} value={text} byName={field.stores === 'name'} required={field.required} config={config} readOnly={readOnly} onChange={onChange} />;
        }
        if (field.type === 'select' || options.length > 0) {
          const choice = <Choice id={id} options={options} value={text} required={isRequired} readOnly={readOnly} onChange={onChange} />;
          if (place === 'data.product_visits' && field.name === 'audience' && !readOnly) {
            return <>{choice}<SalesPreview config={config} settings={settings} action={place} /></>;
          }
          return choice;
        }
        if (field.type === 'variable') {
          return <VariableField id={id} value={text} variables={variables} accepts={field.accepts} readOnly={readOnly} onChange={onChange} />;
        }
        if (field.type === 'list_field') {
          return <ListField id={id} value={text} isChosen={String(settings[String(field.list)] ?? '') !== ''} list={list} placeholder={placeholder} readOnly={readOnly} onChange={onChange} />;
        }
        const number = numberOf(field);
        if (number !== null) {
          return <NumberInput id={id} value={text} kind={number} variables={field.type === 'number' ? [] : variables} placeholder={placeholder && shownNumber(placeholder, number)} readOnly={readOnly} onChange={onChange} />;
        }
        if (field.type === 'tags') {
          return <TagsInput labelledBy={id} value={value} variables={variables.filter((v) => v.type === 'text')} suggestUrl={suggestUrl(config, place, field.name)} readOnly={readOnly} onChange={onChange} />;
        }
        return (
          <TokenInput
            value={text}
            variables={variables.filter((v) => field.type === 'textarea' || v.type === 'text')}
            multiline={field.type === 'textarea'}
            forPeople={field.content === 'message' || (field.type === 'textarea' && [undefined, 'html'].includes(field.content))}
            labelledBy={id}
            placeholder={placeholder}
            readOnly={readOnly}
            onChange={onChange}
          />
        );
      }}
    </Field>
  );
}

/** How many records a search finds right now. Until that is known its line is there already, so that nothing below moves. */
function MatchCount({ source, conditions, limit, config }: { source: string; conditions: string | null; /** How many the step takes */ limit: string; config: MountConfig }): JSX.Element | null {
  const waiting = `${t('Matches right now:')} …`;
  const url = config.endpoints.matchCount;
  const [{ text, warning }, setAnswer] = useState<{ text: string | null; warning?: string | null }>({ text: url ? waiting : null });
  const websites = config.workflow?.websiteIds;
  const { formKey } = config;
  useEffect(() => {
    if (!url || conditions === null) {
      return undefined;
    }
    let current = true;
    const timer = setTimeout(() => {
      send<{ count?: number | null; more?: boolean; message?: string | null; warning?: string | null }>({ formKey }, url, { entity: source, conditions, limit, website_ids: (websites ?? []).map(String) }).then(
        ({ body: { count, more, message, error, warning } }) => {
          if (current) {
            setAnswer({ text: typeof count === 'number' ? `${t('Matches right now:')} ${numberLabel(count)}${more ? '+' : ''}` : (message ?? error ?? null), warning });
          }
        },
        () => current && setAnswer({ text: null }),
      );
    }, 500);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [url, source, conditions, limit, websites, formKey]);
  return text === null ? null : (
    <p className="wfe-matches" role="status">
      {text}
      {warning && <span className="is-warning">{warning}</span>}
    </p>
  );
}

export function Choice({ id, options, value, required = false, readOnly, onChange }: { id: string; options: ConfigFieldOption[]; value: string; required?: boolean; readOnly: boolean; onChange: (v: string) => void }): JSX.Element {
  const known = value === '' || options.some((o) => o.value === value);
  if (options.length > FEW) {
    return <OptionPicker label={t('Choose')} labelledBy={id} options={options} value={value} required={required} readOnly={readOnly} onChange={onChange} />;
  }
  return (
    <select {...labelled(id)} value={value} disabled={readOnly} onChange={(e) => onChange(e.target.value)}>
      {(!required || value === '') && !options.some((o) => o.value === '') && (
        <option value="">{required ? t('Please choose') : t('None')}</option>
      )}
      {!known && <option value={value}>{value.includes('{{') ? value : notOffered(value)}</option>}
      {options.map((o) => (
        <option key={o.value} value={o.value}>
          {o.label}
        </option>
      ))}
    </select>
  );
}

function CheckList({ options, value, readOnly, onChange }: { options: ConfigFieldOption[]; value: unknown; readOnly: boolean; onChange: (v: string) => void }): JSX.Element {
  const chosen = parseMultiValue(value);
  return (
    <div className="wfe-checklist">
      {options.map((o) => (
        <label key={o.value}>
          <input
            type="checkbox"
            checked={chosen.includes(o.value)}
            disabled={readOnly}
            onChange={(e) => onChange(serializeMultiValue(e.target.checked ? [...chosen, o.value] : chosen.filter((c) => c !== o.value)))}
          />
          {o.label}
        </label>
      ))}
    </div>
  );
}

export function VariableField({ id, value, variables, accepts, readOnly, onChange }: { id: string; value: string; variables: Variable[]; accepts?: 'list' | 'text'; readOnly: boolean; onChange: (v: string) => void }): JSX.Element {
  const known = variables.find((v) => v.path === value);
  return (
    <PickButton labelledBy={id} text={value === '' ? t('Please choose') : (known?.label ?? variableLabel(value))} readOnly={readOnly}>
      {({ onClose, ...list }) => (
        <VariableMenu
          {...list}
          variables={variables}
          accepts={accepts}
          onPick={(path) => {
            onClose();
            onChange(path);
          }}
          onClose={onClose}
        />
      )}
    </PickButton>
  );
}

/** One field of the entries of a list, for example the row total of the order items. */
function ListField({ id, value, isChosen, list, placeholder, readOnly, onChange }: { id: string; value: string; isChosen: boolean; list?: Variable; placeholder?: string; readOnly: boolean; onChange: (v: string) => void }): JSX.Element {
  const columns = list?.columns ?? [];
  if (!isChosen && value === '') {
    return <p className="wfe-hint">{t('First choose the list above.')}</p>;
  }
  if (columns.length === 0) {
    return <input type="text" {...labelled(id)} value={value} placeholder={placeholder} disabled={readOnly} onChange={(e) => onChange(e.target.value)} />;
  }
  const options = columns.map((c) => ({ value: c, label: list?.column_labels?.[c] ?? variableLabel(c) }));
  return <Choice id={id} options={options.sort((a, b) => a.label.localeCompare(b.label))} value={value} readOnly={readOnly} onChange={onChange} />;
}

/** "2 days". Durations the two inputs can't show stay as they are until changed. */
export function DurationField({
  label,
  name,
  help,
  value,
  days,
  workingDays = false,
  readOnly,
  onChange,
}: {
  label: string;
  name?: string;
  help?: string;
  value: string;
  /** How long it may be. */
  days?: number;
  workingDays?: boolean;
  readOnly: boolean;
  onChange: (v: string) => void;
}): JSX.Element {
  const parts = splitDuration(value);
  const [amount, setAmount] = useState(parts ? String(parts.amount) : '');
  const [unit, setUnit] = useState<DurationUnit>(parts?.unit ?? 'days');
  // A month from an older workflow has no unit here
  const older = parts === null && value !== '' ? t('Set to %1.').replace('%1', humanizeDuration(value)) : undefined;
  const most = days === undefined ? Infinity : longest(unit, days, workingDays);
  const isTooMuch = Number(amount) > most;
  /** In days, nobody knows how much 8760 hours are. */
  const limit = days === undefined ? '' : String(longest('days', days, workingDays));
  useEffect(() => {
    if (parts && composeDuration(amount, unit) !== value && !(isTooMuch && value === composeDuration(limit, 'days'))) {
      setAmount(String(parts.amount));
      setUnit(parts.unit);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [value]);
  const change = (a: string, u: DurationUnit): void => {
    setAmount(a);
    setUnit(u);
    const next = days !== undefined && Number(a) > longest(u, days, workingDays) ? composeDuration(limit, 'days') : composeDuration(a, u);
    if (next !== null) {
      onChange(next);
    }
  };
  /** Nobody has to correct the number: it goes to the limit, or back to the last one that was possible. */
  const correct = (): void => {
    if (isTooMuch) {
      change(limit, 'days');
    } else if (parts && composeDuration(amount, unit) === null) {
      change(String(parts.amount), parts.unit);
    }
  };
  return (
    <Field label={label} name={name} required group help={older ?? help} error={isTooMuch ? t('At most %1').replace('%1', timeSpan(Number(limit), 'days')) : null}>
      {(id) => (
        <div className="wfe-duration" onBlur={(e) => isLeaving(e) && correct()}>
          <input type="number" min={1} max={Number.isFinite(most) ? most : undefined} step={1} aria-labelledby={id} value={amount} disabled={readOnly} onFocus={selectAll} onChange={(e) => change(e.target.value, unit)} />
          <select aria-label={t('Unit')} value={unit} disabled={readOnly} onChange={(e) => change(amount, e.target.value as DurationUnit)}>
            {durationUnits(amount).map((u) => (
              <option key={u.value} value={u.value}>
                {u.label}
              </option>
            ))}
          </select>
        </div>
      )}
    </Field>
  );
}

/** Only names offered by this shop, with an editable example for an empty query. */
function AnalyticsInput({ id, field, value, readOnly, onChange }: {
  id: string;
  field: ConfigField;
  value: string;
  readOnly: boolean;
  onChange: (text: string) => void;
}): JSX.Element | null {
  const spec = field.analytics;
  if (!spec) return null;
  const example = (field.placeholder ?? '').replace(/ (SHOW|GROUP BY|DURING|LIMIT) /g, '\n$1 ');
  const info = [
    ['FROM', spec.datasets],
    ['SHOW', spec.measures],
    ['WHERE', spec.filters],
    ['GROUP BY', spec.groups],
  ] as const;
  return (
    <div className="wfe-query">
      <div className="wfe-script">
        <textarea {...labelled(id)} value={value} onChange={(event) => onChange(event.target.value)} placeholder={example}
          autoComplete="off" autoCapitalize="off" spellCheck={false} readOnly={readOnly} rows={5} />
      </div>
      {!readOnly && !value.trim() && example && (
        <button type="button" className="wfe-link" onClick={() => onChange(example)}>{t('Use this example')}</button>
      )}
      <details>
        <summary>{t('Available fields and examples')}</summary>
        <dl>{info.map(([name, choices]) => choices.length ? (
          <div key={name}><dt>{name}</dt><dd>{choices.join(', ')}</dd></div>
        ) : null)}</dl>
        {spec.dated && <p>{t('Choose dates with DURING last_month or SINCE -7d UNTIL yesterday.')}</p>}
        <p>{t('Name a column with SHOW %1 AS result. Use result in later steps.').replace('%1', spec.measures[0])}</p>
        <p>{t('Filter groups with HAVING result > 0. Use ORDER BY result DESC to see the highest first.')}</p>
        <p>{t('LIMIT 10 OFFSET 10 shows rows 11 to 20. Each page can return up to 100 rows.')}</p>
      </details>
    </div>
  );
}
