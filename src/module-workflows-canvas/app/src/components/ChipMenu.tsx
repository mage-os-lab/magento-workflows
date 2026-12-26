/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useRef, useState } from 'react';
import { t } from '../i18n';
import { columnLabel, columnsOf, formatLabel, formatsOf, isSameFormat, kindOfLink, linkFormat, linkText, parseChip, tableOf, writeChip } from '../flow/formats';
import { upperFirst } from '../flow/describe';
import { isUnknown, similarValues, unknownText } from '../flow/unknown';
import { variableLabel, type Variable } from '../flow/variables';
import { Icon } from './icons';
import { Popover, type Anchor } from './Menu';
import { TableColumns } from './TableColumns';

interface Props {
  anchor: Anchor;
  raw: string;
  variables: Variable[];
  /** Opened with the keyboard. */
  takesFocus: boolean;
  onChange: (raw: string) => void;
  onRemove: () => void;
  onClose: () => void;
}

/** How a value is shown in a text, and what to write when it's empty. */
export function ChipMenu({ anchor, raw, variables, takesFocus, onChange, onRemove, onClose }: Props): JSX.Element | null {
  const id = useId();
  const chip = parseChip(raw);
  const [code, setCode] = useState<string | null>(null);
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (takesFocus) {
      box.current?.querySelector<HTMLElement>('input:checked, .wfe-link, input')?.focus();
    }
  }, [takesFocus]);
  if (chip === null) {
    return null;
  }
  const variable = variables.find((v) => v.path === chip.path) ?? { path: chip.path, label: variableLabel(chip.path), group: '', common: false, type: 'text' as const, sample: null };
  const offered = formatsOf(variable, variables);
  const columns = variable.type === 'list' ? columnsOf(chip.format) : null;
  // A table with other columns is still the table, and so is every line
  const isChosen = (filter: string): boolean => isSameFormat(filter, chip.format) || ['table', 'lines'].some((kind) => filter.startsWith(kind) && chip.format.startsWith(kind));
  const known = offered.some((f) => isChosen(f.filter));
  const formats = known ? offered : [...offered, { filter: chip.format, label: upperFirst(formatLabel(chip.format, variable, variables)), example: chip.format }];
  const words = linkText(chip.format);
  return (
    <Popover anchor={anchor} width={340} label={t('How it’s shown')} onClose={onClose}>
      <div className="wfe-format" ref={box}>
        <strong>{variableLabel(chip.path)}</strong>
        {chip.path.startsWith('steps.') && variable.group !== '' && <small>{t('From the step “%1”').replace('%1', variable.group)}</small>}
        {variable.remark && <small>{variable.remark}</small>}
        {isUnknown(chip.path) ? (
          <div className="wfe-format__missing">
            <p>{chip.path.startsWith('secrets.') ? unknownText(chip.path, variables) : t('This value isn’t known with this start and may stay empty.')}</p>
            {similarValues(chip.path, variables).map((v) => (
              <button key={v.path} type="button" className="wfe-link" onClick={() => onChange(writeChip({ ...chip, path: v.path }))}>
                {t('Use “%1”').replace('%1', v.label)}
              </button>
            ))}
          </div>
        ) : (
          <fieldset>
            <legend>{t('Show as')}</legend>
            {formats.map((format) => (
              <label key={format.filter}>
                <input type="radio" name={id} checked={isChosen(format.filter)} onChange={() => onChange(writeChip({ ...chip, format: format.filter }))} />
                <span>{format.label}</span>
                {format.example && <small>{columns && isChosen(format.filter) ? columns.map((c) => c.heading || columnLabel(variable, c.name)).join(', ') : format.example}</small>}
              </label>
            ))}
          </fieldset>
        )}
        {columns && <TableColumns variable={variable} columns={columns} onChange={(next) => onChange(writeChip({ ...chip, format: tableOf(next) }))} />}
        {words !== null && (
          <label className="wfe-format__field">
            {kindOfLink(chip.format) === 'button' ? t('Text on the button') : t('Text of the link')}
            <input type="text" value={words} maxLength={100} onChange={(e) => onChange(writeChip({ ...chip, format: linkFormat(e.target.value, kindOfLink(chip.format)) }))} />
          </label>
        )}
        {variable.type !== 'list' && (
          <label className="wfe-format__field">
            {t('If it’s empty, write')}
            <input type="text" value={chip.fallback} placeholder={t('Nothing')} maxLength={200} onChange={(e) => onChange(writeChip({ ...chip, fallback: e.target.value }))} />
          </label>
        )}
        {code !== null && (
          <label className="wfe-format__field">
            {t('Code')}
            <input
              type="text"
              className="is-code"
              value={code}
              onChange={(e) => {
                setCode(e.target.value);
                if (parseChip(e.target.value) !== null) {
                  onChange(e.target.value.trim());
                }
              }}
            />
          </label>
        )}
        <div className="wfe-foot">
          <button type="button" className="wfe-link" onClick={() => setCode(code === null ? raw : null)}>
            <Icon name="braces" size={14} />
            {code === null ? t('Code (for experts)') : t('Hide the code')}
          </button>
          <button type="button" className="wfe-link is-danger" onClick={onRemove}>
            <Icon name="trash" size={14} />
            {t('Remove')}
          </button>
        </div>
      </div>
    </Popover>
  );
}
