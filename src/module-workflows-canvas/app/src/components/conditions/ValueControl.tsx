/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { Fragment, useId, useState } from 'react';
import type { AttributeMeta, MetaOption } from '../../conditionTree';
import {
  booleanValueOptions,
  optionSections,
  optionsWithCurrent,
} from '../../conditionTree';
import { t } from '../../i18n';
import type { Variable } from '../../flow/variables';
import type { NumberKind } from '../../numbers';
import { NumberInput } from '../NumberInput';
import { FEW, OptionPicker } from '../PickButton';
import { TagsInput } from '../TagsInput';
import { TokenInput } from '../TokenInput';
import { DateValue } from './DateValue';

/**
 * The typed value control of a leaf condition row, driven entirely by the
 * server's per-attribute metadata (`value_element` / `input_type` /
 * `value_options`) — the client hardcodes no attribute knowledge.
 *
 *  select      : the served option list (plus the persisted value if the server
 *                did not offer it, so a template's value is never dropped);
 *  multiselect : the same list to tick, serialized as an array exactly as
 *                Combine::asArray() stores multiselect values. A select that is
 *                compared with "is one of" gets it, too, stored with commas;
 *  boolean     : Yes/No (values '1'/'0');
 *  text with options, such as regions: the same lists, but other texts are
 *                possible, and for "contains" it stays a text;
 *  date        : "30 days ago", a day from the calendar or any text, because
 *                date conditions legitimately hold relative expressions
 *                ("-30 days", AbstractWorkflowCondition::RELATIVE_DATE_PATTERN);
 *  tags        : a list of names as chips, with suggestions if the shop has them;
 *  numeric     : a number the way people write it, with the currency for amounts;
 *  otherwise   : text, also for numbers with "is one of", which are a list
 *                with commas.
 *
 * Every control is labelled (aria-label, since the row is a compact grid with
 * no room for visible captions) and rendered as a React-controlled element:
 * server strings only ever land as text nodes / attribute values.
 */
interface Props {
  label: string;
  value: unknown;
  attributeMeta?: AttributeMeta | undefined;
  operator?: string;
  suggestUrl?: string;
  /** For numbers: an amount shows the currency */
  number?: NumberKind;
  /** Nothing was filled in, or something that can't be compared */
  isMissing?: boolean;
  variables: Variable[];
  onChange: (value: unknown) => void;
}

export function ValueControl({ label, value, attributeMeta, operator = '', suggestUrl, number = 'number', isMissing = false, variables, onChange }: Props): JSX.Element {
  const id = useId();
  const element = attributeMeta?.value_element ?? 'text';
  const inputType = attributeMeta?.input_type ?? 'string';
  const served: MetaOption[] = attributeMeta?.value_options ?? [];

  const isMultiple = element === 'multiselect' || inputType === 'multiselect';
  // Regions of some countries have no list
  const isOpen = element === 'text' && inputType === 'string' && served.length > 0 && !operator.endsWith('{}');
  const isChoice = element === 'select' || inputType === 'select' || isOpen;
  if (isMultiple || (takesList(operator) && isChoice)) {
    const selected = toArray(value).map(String);
    // Lists of a select are stored as text with commas, which every comparison reads
    return <CheckList label={label} options={selected.reduce(optionsWithCurrent, served)} selected={selected} isMissing={isMissing} onChange={(next) => onChange(isMultiple ? next : next.join(','))} />;
  }

  if (isChoice || inputType === 'boolean') {
    const current = value === undefined || value === null ? '' : String(value);
    const base = served.length > 0 ? served : inputType === 'boolean' ? booleanValueOptions() : [];
    if (base.length > FEW) {
      return (
        <div className="wfe-cond__value">
          <OptionPicker label={label} options={base} value={current} isOpen={isOpen} isMissing={isMissing} onChange={onChange} />
        </div>
      );
    }
    return (
      <div className={`wfe-cond__value${isMissing ? ' is-invalid' : ''}`}>
        <select aria-label={label} value={current} onChange={(e) => onChange(e.target.value)}>
          <option value="">{t('Please choose')}</option>
          {renderSections(optionsWithCurrent(base, current))}
        </select>
      </div>
    );
  }

  const texts = variables.filter((v) => v.type === 'text');
  if (inputType === 'tags') {
    return (
      <div className={`wfe-cond__value is-wide${isMissing ? ' is-invalid' : ''}`}>
        <span id={id} hidden>
          {label}
        </span>
        <TagsInput labelledBy={id} value={value} variables={texts} suggestUrl={suggestUrl} onChange={onChange} />
      </div>
    );
  }

  const text = value === undefined || value === null ? '' : String(value);
  if (inputType === 'numeric' && !takesList(operator)) {
    return (
      <div className={`wfe-cond__value${isMissing ? ' is-invalid' : ''}`}>
        <span id={id} hidden>
          {label}
        </span>
        <NumberInput id={id} value={text} kind={number} variables={texts} placeholder={isMissing && text === '' ? t('Please fill this in.') : undefined} onChange={onChange} />
      </div>
    );
  }
  if (element === 'date' || inputType === 'date') {
    return <DateValue label={label} value={text} variables={texts} isMissing={isMissing} onChange={onChange} />;
  }
  return (
    <div className={`wfe-cond__value${isMissing ? ' is-invalid' : ''}`}>
      <span id={id} hidden>
        {label}
      </span>
      <TokenInput value={text} variables={texts} labelledBy={id} placeholder={isMissing ? t('Please fill this in.') : t('Value')} onChange={onChange} />
    </div>
  );
}

/** "is one of" and "is not one of" */
export function takesList(operator: string): boolean {
  return operator === '()' || operator === '!()';
}

/** All countries fit in, all regions of the world don't. */
const MANY = 300;

function CheckList({ label, options, selected, isMissing, onChange }: { label: string; options: MetaOption[]; selected: string[]; isMissing: boolean; onChange: (selected: string[]) => void }): JSX.Element {
  const [query, setQuery] = useState('');
  // What was chosen before comes first, and stays there while ticking
  const [first] = useState(selected);
  const found = options
    .filter((o) => o.label.toLowerCase().includes(query.trim().toLowerCase()))
    .sort((a, b) => Number(first.includes(b.value)) - Number(first.includes(a.value)));
  const shown = found.slice(0, MANY);
  return (
    <div className={`wfe-cond__value is-wide${isMissing ? ' is-invalid' : ''}`} role="group" aria-label={label}>
      {options.length > FEW && <input type="text" aria-label={t('Search')} placeholder={t('Search')} value={query} onChange={(e) => setQuery(e.target.value)} />}
      <div className="wfe-checklist">
        {shown.map((o) => (
          <label key={o.value}>
            <input type="checkbox" checked={selected.includes(o.value)} onChange={(e) => onChange(e.target.checked ? [...selected, o.value] : selected.filter((v) => v !== o.value))} />
            {o.label}
            {o.group && <small>{o.group}</small>}
          </label>
        ))}
        {shown.length === 0 && <p className="wfe-hint">{t('Nothing found.')}</p>}
        {found.length > MANY && <p className="wfe-hint">{t('Type to find more.')}</p>}
      </div>
    </div>
  );
}

function toArray(value: unknown): unknown[] {
  if (Array.isArray(value)) {
    return value;
  }
  if (value === undefined || value === null || value === '') {
    return [];
  }
  // A comma list is how the same field arrives from a hand-written tree.
  return String(value).split(',').map((part) => part.trim());
}

/** Grouped rows render under <optgroup> headings; ungrouped rows render bare. */
function renderSections(options: MetaOption[]): JSX.Element[] {
  return optionSections(options).map((section, i) => {
    const rows = section.options.map((o) => (
      <option key={o.value} value={o.value}>
        {o.label}
      </option>
    ));
    return section.group !== null ? (
      <optgroup key={`${section.group}-${i}`} label={section.group}>
        {rows}
      </optgroup>
    ) : (
      <Fragment key={`bare-${i}`}>{rows}</Fragment>
    );
  });
}
