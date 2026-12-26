/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, useState, type FocusEvent } from 'react';
import { t } from '../i18n';
import { currencySign, shownNumber, storedNumber, type NumberKind } from '../numbers';
import { isLeaving } from '../flow/attention';
import type { Variable } from '../flow/variables';
import { labelled } from './FormState';
import { Icon } from './icons';
import { TokenInput, VariableMenu } from './TokenInput';

/** A tap into a small number is there to replace it. */
export function selectAll(e: FocusEvent<HTMLInputElement>): void {
  const input = e.currentTarget;
  if (input.matches(':active')) {
    // The browser puts the cursor where the click was, so the click has to be over
    input.addEventListener('click', () => input.select(), { once: true });
  } else {
    input.select();
  }
}

/** Values that can stand for a number. Results of steps don't say what they are. */
const NOT_NUMBERS = ['date', 'time', 'yesno', 'choice', 'country', 'list'];

/**
 * A number or an amount, written like people write it. Once the field is left it
 * shows what was understood, so nobody finds out later that "1.000" was a one.
 */
export function NumberInput({
  id,
  value,
  kind,
  variables,
  placeholder,
  readOnly = false,
  onChange,
}: {
  id: string;
  value: string;
  kind: NumberKind;
  variables: Variable[];
  placeholder?: string;
  readOnly?: boolean;
  onChange: (value: string) => void;
}): JSX.Element {
  const [text, setText] = useState(() => shownNumber(value, kind));
  const [menu, setMenu] = useState<HTMLElement | null>(null);
  const written = useRef(value);
  const box = useRef<HTMLDivElement>(null);
  const isValue = value.includes('{{');
  const wasValue = useRef(isValue);
  useEffect(() => {
    if (value !== written.current) {
      written.current = value;
      setText(shownNumber(value, kind));
    }
    if (wasValue.current !== isValue) {
      wasValue.current = isValue;
      // The field that had the cursor is gone
      if (document.activeElement === document.body || document.activeElement === null) {
        box.current?.querySelector<HTMLElement>('input, [contenteditable=true]')?.focus();
      }
    }
  }, [value, kind, isValue, readOnly]);
  if (isValue) {
    return (
      <div className="wfe-number" ref={box}>
        <TokenInput value={value} variables={variables} labelledBy={id} readOnly={readOnly} onChange={onChange} />
      </div>
    );
  }
  const write = (next: string): void => {
    written.current = next;
    onChange(next);
  };
  const sign = kind === 'money' ? currencySign() : null;
  return (
    <div className={`wfe-tokens is-number${readOnly ? ' is-disabled' : ''}${sign?.isBehind ? ' is-behind' : ''}`} ref={box}>
      {sign && <span className="wfe-tokens__sign">{sign.sign}</span>}
      <input
        type="text"
        inputMode="decimal"
        autoComplete="off"
        {...labelled(id)}
        value={text}
        placeholder={placeholder}
        disabled={readOnly}
        onFocus={selectAll}
        onChange={(e) => {
          if (e.target.value.endsWith('{{')) {
            setMenu(e.target);
            return;
          }
          setText(e.target.value);
          write(e.target.value.trim() === '' ? '' : (storedNumber(e.target.value) ?? e.target.value));
        }}
        onBlur={(e) => isLeaving(e) && setText(shownNumber(written.current, kind))}
      />
      {!readOnly && variables.length > 0 && (
        <button
          type="button"
          className="wfe-tokens__add"
          title={t('Insert a value')}
          aria-label={t('Insert a value')}
          onMouseDown={(e) => e.preventDefault()}
          onClick={(e) => {
            box.current?.querySelector('input')?.focus(); // Escape leads back here
            setMenu(e.currentTarget);
          }}
        >
          <Icon name="plus" size={16} />
        </button>
      )}
      {menu && (
        <VariableMenu
          anchor={menu}
          variables={variables.filter((v) => v.type === 'text' && !NOT_NUMBERS.includes(v.kind ?? ''))}
          onPick={(path) => {
            setMenu(null);
            onChange(`{{ ${path} }}`);
          }}
          onClose={() => setMenu(null)}
        />
      )}
    </div>
  );
}
