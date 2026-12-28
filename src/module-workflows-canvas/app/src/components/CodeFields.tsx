/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useId, useState, type ReactNode } from 'react';
import { availableInput, codeExample, inputs, nextName, results, resultTypes, scalarTypes, type Fields, type Result } from '../flow/code';
import type { Variable } from '../flow/variables';
import { t } from '../i18n';
import { removeAt, replaceAt } from '../listEdit';
import { Field, VariableField } from './Fields';
import { labelled, useNewEntry } from './FormState';
import { Icon } from './icons';

interface Props {
  settings: Record<string, unknown>;
  variables: Variable[];
  readOnly: boolean;
  onChange: (values: Record<string, unknown>) => void;
}

/** The script is always plain text. Test runs only in the shop's isolated worker. */
export function CodeFields({ settings, variables, readOnly, onChange }: Props): JSX.Element {
  const given = inputs(settings.inputs);
  const returned = results(settings.outputs);
  const available = variables.filter(availableInput);
  const order = available.some((v) => v.path === 'trigger.total_qty_ordered');
  const empty = !settings.code && !given?.length && settings.inputs === '{}' && settings.outputs === '{"value":"number"}';
  const repair = (id: string, field: string): JSX.Element => (
    <textarea {...labelled(id)} rows={3} readOnly={readOnly} spellCheck={false} value={String(settings[field] ?? '')} onChange={(e) => onChange({ [field]: e.target.value })} />
  );

  return (
    <>
      {empty && !readOnly && (
        <div className="wfe-code-example">
          <strong>{order ? t('How many cartons do I need?') : t('Try a simple label')}</strong>
          <span>{order ? t('Pack six items per carton. An order for seven items needs two cartons.') : t('Turn the workflow name into an uppercase label for the next step.')}</span>
          <button type="button" className="wfe-link" onClick={() => onChange(codeExample(order))}>
            <Icon name="plus" size={16} />{t('Use this example')}
          </button>
        </div>
      )}
      <Field name="inputs" label={t('Inputs')} group required help={given?.length ? t('Only the values you choose here go to the function.') : undefined}>
        {(id) => !given ? repair(id, 'inputs') : (
          <NamedFields
            entries={given} readOnly={readOnly} kind="input" initial=""
            save={(values) => onChange({ inputs: JSON.stringify(values) })}
            control={(name, path, set, label) => <VariableField id={label} value={path} variables={available} readOnly={readOnly} onChange={set} key={name} />}
          />
        )}
      </Field>
      <Field name="code" label={t('JavaScript')} required help={t('Return one object matching the results below. Use Test to check your function.')}>
        {(id) => (
          <div className="wfe-script">
            {given && given.length > 0 && <div className="wfe-script__inputs">{given.map(([name]) => <code key={name}>input.{name}</code>)}</div>}
            <textarea
              {...labelled(id)} rows={9} spellCheck={false} autoCorrect="off" autoCapitalize="off" autoComplete="off" readOnly={readOnly}
              placeholder={'export default function main(input) {\n  return { value: 1 };\n}'} value={String(settings.code ?? '')} onChange={(e) => onChange({ code: e.target.value })}
            />
          </div>
        )}
      </Field>
      <Field name="outputs" label={t('Results')} group required help={t('Later steps can pick these values. Use a list of rows for a loop with several columns.')}>
        {(id) => !returned ? repair(id, 'outputs') : (
          <NamedFields<Result>
            entries={returned} readOnly={readOnly} kind="result" initial="string"
            save={(values) => onChange({ outputs: JSON.stringify(values) })}
            control={(name, type, set) => (
              <Kind label={t('Type of %1').replace('%1', name)} value={Array.isArray(type) ? 'rows' : type} readOnly={readOnly}
                options={resultTypes()} set={(v) => set(v === 'rows' ? [{ label: 'string' }] : v)} />
            )}
            details={(_, type, set) => Array.isArray(type) && (
              <div className="wfe-script__columns">
                <NamedFields<string>
                  entries={Object.entries(type[0])} readOnly={readOnly} kind="column" initial="string" save={(values) => set([values])}
                  control={(key, scalar, choose) => <Kind label={t('Type of %1').replace('%1', key)} value={scalar} readOnly={readOnly} options={scalarTypes()} set={choose} />}
                />
              </div>
            )}
          />
        )}
      </Field>
    </>
  );
}

function Kind({ label, value, options, readOnly, set }: { label: string; value: string; options: Record<string, string>; readOnly: boolean; set: (type: string) => void }): JSX.Element {
  return (
    <select aria-label={label} value={value} disabled={readOnly} onChange={(e) => set(e.target.value)}>
      {Object.entries(options).map(([v, text]) => <option key={v} value={v}>{text}</option>)}
    </select>
  );
}

interface NamedProps<T> {
  kind: 'input' | 'result' | 'column';
  entries: Fields<T>;
  initial: T;
  readOnly: boolean;
  save: (values: Record<string, T>) => void;
  control: (name: string, value: T, change: (value: T) => void, label: string) => ReactNode;
  details?: (name: string, value: T, change: (value: T) => void) => ReactNode;
}

/** JavaScript moves names that are only digits to the front of an object, and the cursor would be in another row. */
const isMoved = (name: string): boolean => /^\d+$/.test(name) || name === '__proto__';

/** A name that can't be stored yet while typing must never overwrite or move an existing mapping. */
function NamedFields<T>({ kind, entries, initial, readOnly, control, details, save }: NamedProps<T>): JSX.Element {
  const id = useId();
  const { list, added } = useNewEntry<HTMLDivElement>();
  const [held, setHeld] = useState<{ index: number; value: string }>();
  const edit = (values: Fields<T>): void => save(Object.fromEntries(values));
  const add = (): void => {
    edit([...entries, [nextName(entries, kind), initial]]);
    added();
  };
  const labels = { input: t('Input name'), result: t('Result name'), column: t('Column name') };
  const titles = { input: t('Add input'), result: t('Add result'), column: t('Add column') };
  return (
    <div className="wfe-entries" ref={list}>
      {entries.map(([name, value], i) => {
        const change = (v: T): void => edit(replaceAt(entries, i, [name, v]));
        const rename = (v: string): void => {
          if (isMoved(v) || entries.some(([key], j) => key === v && i !== j)) {
            setHeld({ index: i, value: v });
          } else {
            setHeld(undefined);
            edit(replaceAt(entries, i, [v, value]));
          }
        };
        const wrong = held?.index === i;
        const label = id + '-' + i;
        return (
          <div key={i} data-entry>
            <div className="wfe-script__row">
              <input aria-label={labels[kind] + ' ' + (i + 1)} value={wrong ? held.value : name} spellCheck={false} autoCapitalize="off"
                disabled={readOnly} aria-invalid={wrong} onChange={(e) => rename(e.target.value)} onBlur={() => setHeld(undefined)} />
              <span className="wfe-sr" id={label}>{t('Value for %1').replace('%1', name)}</span>
              {control(name, value, change, label)}
              {!readOnly && (
                <button type="button" className="wfe-iconbutton" aria-label={t('Remove %1').replace('%1', name)} onClick={() => edit(removeAt(entries, i))}>
                  <Icon name="trash" size={16} />
                </button>
              )}
            </div>
            {wrong && <span className="is-error" role="alert">{isMoved(held.value) ? t('Start names with a letter. Use up to 64 letters, numbers or underscores.') : t('This name is already in use.')}</span>}
            {details?.(name, value, change)}
          </div>
        );
      })}
      {!readOnly && <button type="button" className="wfe-addrow" onClick={add}><Icon name="plus" size={16} />{titles[kind]}</button>}
      {readOnly && entries.length === 0 && <span className="wfe-hint">{t('None')}</span>}
    </div>
  );
}
