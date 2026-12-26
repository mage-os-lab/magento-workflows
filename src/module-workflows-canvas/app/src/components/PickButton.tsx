/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useId, useState, type KeyboardEvent, type ReactNode } from 'react';
import { notOffered, optionSections, type MetaOption } from '../conditionTree';
import { parseChip } from '../flow/formats';
import { variableLabel } from '../flow/variables';
import { t } from '../i18n';
import { labelled } from './FormState';
import { Icon } from './icons';
import { SearchMenu } from './Menu';

/** What the list of a button needs to open at the right place, with what was typed already. */
export interface OpenList {
  anchor: HTMLElement;
  typed: string;
  onClose: () => void;
}

/** Whoever starts typing on a button with a search list goes on in the search. */
export function typedOn(e: KeyboardEvent): string | null {
  return e.key === 'ArrowDown' ? '' : e.key.length === 1 && e.key !== ' ' && !e.ctrlKey && !e.metaKey && !e.altKey ? e.key : null;
}

/** A field that is chosen from a search list. */
export function PickButton({
  label,
  labelledBy,
  text,
  isEmpty = false,
  isMissing = false,
  readOnly = false,
  children,
}: {
  /** Read out in front of the text, instead of labelledBy */
  label?: string;
  labelledBy?: string;
  text: string;
  /** The text only says what to do. */
  isEmpty?: boolean;
  isMissing?: boolean;
  readOnly?: boolean;
  children: (list: OpenList) => ReactNode;
}): JSX.Element {
  const [open, setOpen] = useState<{ anchor: HTMLElement; typed: string } | null>(null);
  const id = useId();
  return (
    <>
      <button
        type="button"
        className={`wfe-pick${isEmpty ? ' is-empty' : ''}${isMissing ? ' is-missing' : ''}`}
        aria-label={label === undefined ? undefined : `${label} ${text}`}
        {...(labelledBy === undefined ? {} : { ...labelled(labelledBy), 'aria-labelledby': `${labelledBy} ${id}` })}
        aria-haspopup="dialog"
        disabled={readOnly}
        onClick={(e) => setOpen({ anchor: e.currentTarget, typed: '' })}
        onPaste={(e) => setOpen({ anchor: e.currentTarget, typed: e.clipboardData.getData('text/plain').trim() })}
        onKeyDown={(e) => {
          const typed = typedOn(e);
          if (typed !== null) {
            e.preventDefault();
            setOpen({ anchor: e.currentTarget, typed });
          }
        }}
      >
        <span id={id}>{text}</span>
        <Icon name="chevronDown" size={14} />
      </button>
      {open && children({ ...open, onClose: () => setOpen(null) })}
    </>
  );
}

/** As many options as fit into a list without searching. */
export const FEW = 10;

/** For more options than anybody wants to scroll through: countries, shipping methods, … */
export function OptionPicker({
  label,
  labelledBy,
  options,
  value,
  required = true,
  isOpen = false,
  isMissing,
  readOnly = false,
  onChange,
}: {
  label: string;
  labelledBy?: string;
  options: MetaOption[];
  value: string;
  required?: boolean;
  /** Other texts are possible, too. */
  isOpen?: boolean;
  isMissing?: boolean;
  readOnly?: boolean;
  onChange: (value: string) => void;
}): JSX.Element {
  const chip = parseChip(value);
  const known = options.find((o) => o.value === value)?.label ?? (chip ? variableLabel(chip.path) : isOpen ? value : notOffered(value));
  return (
    <PickButton label={labelledBy === undefined ? `${label}:` : undefined} labelledBy={labelledBy} text={value === '' ? (required ? t('Please choose') : t('None')) : known} isMissing={isMissing} readOnly={readOnly}>
      {({ onClose, ...list }) => {
        const pick = (picked: string): void => {
          onClose();
          onChange(picked);
        };
        return (
          <SearchMenu
            {...list}
            label={label}
            placeholder={t('Search')}
            chosen={value}
            groups={[
              ...(required ? [] : [{ label: '', items: [{ key: '', label: t('None') }] }]),
              ...optionSections(options).map((section) => ({ label: section.group?.trim() ?? '', items: section.options.map((o) => ({ key: o.value, label: o.label })) })),
            ]}
            wayOn={(query) =>
              isOpen && (
                <button type="button" className="wfe-link" onClick={() => pick(query)}>
                  {t('Use “%1”').replace('%1', query)}
                </button>
              )
            }
            onPick={pick}
            onClose={onClose}
          />
        );
      }}
    </PickButton>
  );
}
