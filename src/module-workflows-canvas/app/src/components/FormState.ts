/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { createContext, useContext, useEffect, useMemo, useRef, useState, type FocusEvent, type RefObject } from 'react';
import { isLeaving, type Attention } from '../flow/attention';
import type { Issue } from '../flow/issues';

/** What a form tells its fields: the problems worth pointing out by now. */
export interface FormState {
  problemOf: (field: string) => Issue | undefined;
  enter: (field: string) => void;
  leave: (field: string) => void;
}

const nothing = (): undefined => undefined;

export const Form = createContext<FormState>({ problemOf: nothing, enter: nothing, leave: nothing });

export function useFormState(step: string | null, issues: Issue[], attention: Attention): FormState {
  return useMemo(
    () => ({
      problemOf: (field) => issues.find((i) => i.field === field),
      enter: (field) => attention.enter(step, field),
      leave: (field) => attention.leave(step, field),
    }),
    [step, issues, attention],
  );
}

interface FocusHandlers {
  onFocus: (e: FocusEvent<HTMLElement>) => void;
  onBlur: (e: FocusEvent<HTMLElement>) => void;
}

/** The problem of one field, and what notices that the field was left. */
export function useField(name: string | undefined): { problem: Issue | undefined; watch: Partial<FocusHandlers>; leave: () => void } {
  const form = useContext(Form);
  return name === undefined
    ? { problem: undefined, watch: {}, leave: () => undefined }
    : {
        leave: () => form.leave(name),
        problem: form.problemOf(name),
        watch: {
          onFocus: (e) => !e.currentTarget.contains(e.relatedTarget) && !e.relatedTarget?.closest('.wfe-popover') && form.enter(name),
          onBlur: (e) => isLeaving(e) && form.leave(name),
        },
      };
}

/** Ties an input to the label of its field, and to the help and the problem that are read out with it. */
export function labelled(id: string): { 'aria-labelledby': string; 'aria-describedby': string } {
  return { 'aria-labelledby': id, 'aria-describedby': `${id}-note ${id}-help` };
}

/**
 * The same for a part of a field that knows its problem itself, such as one of
 * several conditions: quiet while it's filled in, and until it was left.
 */
export function useCalm(isWrong: boolean, isNew = false): { shows: boolean; watch: FocusHandlers } {
  const [isCalm, setCalm] = useState(isNew);
  return {
    shows: isWrong && !isCalm,
    watch: {
      onFocus: () => !isWrong && !isCalm && setCalm(true),
      onBlur: (e) => isLeaving(e) && setCalm(false),
    },
  };
}

/** Puts the cursor into the entry that was just added at the end of a list, marked with data-entry. */
export function useNewEntry<T extends HTMLElement>(): { list: RefObject<T>; added: () => void } {
  const list = useRef<T>(null);
  const isWanted = useRef(false);
  useEffect(() => {
    if (isWanted.current) {
      isWanted.current = false;
      focusIn([...(list.current?.querySelectorAll<HTMLElement>('[data-entry]') ?? [])].pop());
    }
  });
  return { list, added: () => void (isWanted.current = true) };
}

/** Into the field an issue is about, and there to what is wrong in it. */
export function focusField(name: string): boolean {
  const box = document.querySelector<HTMLElement>(`.wfe-panel__body [data-field="${CSS.escape(name)}"]`);
  const wrong = box?.querySelector<HTMLElement>('.wfe-cond__row:has([aria-invalid=true], .is-missing, .is-invalid)');
  focusIn(wrong ? (wrong.querySelector<HTMLElement>('.wfe-cond__value') ?? wrong) : box?.matches('.wfe-conditions') ? box.querySelector<HTMLElement>('.wfe-cond__add') : box);
  if (!box?.contains(document.activeElement)) return false;
  // Focusing the input alone can leave its error hidden behind the footer on a phone.
  const panel = box.closest('.wfe-panel__body');
  if (panel && box.matches('.is-invalid') && box.offsetHeight <= panel.clientHeight) {
    box.scrollIntoView({ block: 'nearest' });
  }
  return true;
}

export function focusIn(place: HTMLElement | null | undefined): void {
  const field = place?.querySelector<HTMLElement>('input, select, textarea, [contenteditable=true], .wfe-pick, .wfe-addrow');
  field?.focus();
  if (field instanceof HTMLInputElement) {
    field.select();
  }
}
