/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useMemo, useRef, useState, type FocusEvent } from 'react';
import type { Issue } from './issues';

/**
 * Nobody wants to hear that a field is empty before there was a chance to fill
 * it in. A field counts as missing once it was left empty, the form of a new
 * step was closed, or somebody wants to switch the workflow on.
 */
export interface Attention {
  /** What is worth pointing out by now. */
  of: (issues: Issue[]) => Issue[];
  /** A step was added. Nothing in it can be complete yet. */
  added: (step: string) => void;
  /** The keyboard went into a field, or out of it. */
  enter: (step: string | null, field: string) => void;
  leave: (step: string | null, field: string) => void;
  /** Somebody wants to switch the workflow on. */
  askForAll: () => void;
}

interface State {
  /** The new step, while its form is open for the first time. */
  fresh: string | null;
  /** Fields of the new step that were left already. */
  left: string[];
  /** The field that is being filled in, and what was said about it when somebody came to fix it. */
  editing: string;
  said: string | null;
}

const CALM: State = { fresh: null, left: [], editing: '', said: null };
const keyOf = (step: string | null, field: string): string => `${step ?? ''}/${field}`;

function isWorthSaying({ step, field, text }: Issue, { fresh, left, editing, said }: State): boolean {
  if (field === undefined) {
    return step === null || step !== fresh;
  }
  // The next gap in the same field, such as a condition without a value, waits until the field is left again
  return keyOf(step, field) === editing ? text === said : step === null || step !== fresh || left.includes(field);
}

/** @param open the step whose form is open */
export function useAttention(open: string | null): Attention {
  const [state, setState] = useState(CALM);
  const shown = useRef<Issue[]>([]);
  useEffect(() => {
    if (state.fresh !== null && state.fresh !== open) {
      setState((s) => ({ ...s, fresh: null, left: [] }));
    }
  }, [open, state.fresh]);
  const of = useCallback((issues: Issue[]): Issue[] => (shown.current = issues.filter((i) => isWorthSaying(i, state))), [state]);
  return useMemo(
    () => ({
      of,
      added: (step) => setState({ ...CALM, fresh: step }),
      enter: (step, field) => {
        // What was said already stays, or the field would go quiet when somebody clicks into it to fix it
        const said = shown.current.find((i) => i.step === step && i.field === field)?.text ?? null;
        setState((s) => ({ ...s, editing: keyOf(step, field), said }));
      },
      leave: (_, field) => setState((s) => ({ ...s, editing: '', said: null, left: s.left.includes(field) ? s.left : [...s.left, field] })),
      askForAll: () => setState(CALM),
    }),
    [of],
  );
}

/** The keyboard goes on to another field, not just into a menu of this one or another window. */
export function isLeaving(e: FocusEvent<HTMLElement>): boolean {
  const next = e.relatedTarget;
  return !e.currentTarget.contains(next) && !next?.closest('.wfe-popover') && document.activeElement !== e.target;
}
