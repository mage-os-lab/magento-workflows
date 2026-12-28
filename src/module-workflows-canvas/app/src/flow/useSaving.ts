/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { ValidationMessage } from '../types';
import type { Api, SaveAnswer, SavedState } from './api';
import { isSameWorkflow } from './compare';
import { fingerprint, type Doc } from './doc';

const WAIT = 1200;
/** Somebody who never pauses is saved all the same. */
const LONGEST_WAIT = 5000;
const RETRY = 8000;
const MAX_RETRY = 60000;

/** Somebody else saved the workflow in the meantime. */
export interface Conflict {
  updatedAt: string | null;
  updatedBy: string | null;
  /** What both started from. */
  base: Doc;
  theirs: Doc;
  state: SavedState;
}

/** The server doesn't take the workflow as it is now. */
export interface Refusal {
  status: number;
  text: string;
  /** The step it is about, if the server says so. */
  step: string | null;
}

export interface Saving {
  saved: SavedState | null;
  /** The same, but up to date right after an awaited call. */
  latest: () => SavedState | null;
  /** "failed" is tried again, "refused" isn't: the same workflow would only be refused again. */
  phase: 'saved' | 'dirty' | 'saving' | 'failed' | 'refused' | 'signedOut' | 'conflict';
  refusal: Refusal | null;
  conflict: Conflict | null;
  /** The workflow as it was saved last. */
  base: () => Doc;
  messages: ValidationMessage[];
  /** What the messages are about. */
  checked: Doc;
  /** Save now. False when it didn't work. */
  flush: () => Promise<boolean>;
  /**
   * Another call about what this page has seen, such as turning the workflow on. It's sent again
   * if only the state was old, not the content. Null when somebody else changed the workflow or
   * the session ended: the page says so.
   */
  ask: (send: (id: number, seen: SavedState | null) => Promise<SaveAnswer>) => Promise<SaveAnswer | null>;
  /** Take over what such a call answered. */
  accept: (answer: SaveAnswer) => void;
  /** Turned on or off without a look at the content: changes of somebody else are still news to this page. */
  setStatus: (status: number) => void;
  /** This is what is stored now, whatever the page shows. */
  adopt: (doc: Doc, state: SavedState) => void;
  /** The page may be left without a question. */
  giveUp: () => void;
}

export interface Start {
  state: SavedState | null;
  /** What the server had at that time, if it isn't what the page shows. */
  base?: Doc;
  /** What the server said about what is stored. */
  messages?: ValidationMessage[];
}

/**
 * Saves every change as a draft. The live workflow stays as it is until the
 * merchant applies the changes, so there is nothing to lose and no save button.
 */
export function useSaving(api: Api, doc: Doc, start: Start, isAllowed: boolean, renamed = false): Saving {
  const [saved, setSaved] = useState(start.state);
  // Whoever only looks at the starts leaves nothing behind
  const enabled = isAllowed && (saved !== null || renamed || doc.graph.nodes.length > 0 || doc.conditions !== null || Object.keys(doc.startConfig).length > 0);
  const [phase, setPhase] = useState<Saving['phase']>('saved');
  /** In a row */
  const [failures, setFailures] = useState(0);
  const [refusal, setRefusal] = useState<Refusal | null>(null);
  const [conflict, setConflict] = useState<Conflict | null>(null);
  const [{ messages, checked }, setMessages] = useState<{ messages: ValidationMessage[]; checked: Doc }>({ messages: start.messages ?? [], checked: doc });

  const current = useMemo(() => fingerprint(doc), [doc]);
  const latest = useRef({ doc, print: current });
  latest.current = { doc, print: current };
  const state = useRef(saved);
  const base = useRef(start.base ?? doc);
  const stored = useRef(start.state === null ? null : fingerprint(base.current));
  /** Sent, but without an answer. It may have been saved. */
  const lost = useRef<Doc | null>(null);
  const running = useRef<Promise<boolean> | null>(null);
  const waitingSince = useRef<number | null>(null);
  const blocked = useRef(false);

  const accept = useCallback((answer: SaveAnswer, about: Doc = latest.current.doc): void => {
    if (answer.workflow) {
      state.current = answer.workflow;
      setSaved(answer.workflow);
    }
    if (answer.workflow || answer.messages.length > 0) {
      setMessages({ messages: answer.messages, checked: about });
    }
  }, []);

  const setStatus = useCallback((status: number): void => {
    if (state.current !== null) {
      state.current = { ...state.current, status };
      setSaved(state.current);
    }
  }, []);

  const adopt = useCallback((next: Doc, answer: SavedState): void => {
    blocked.current = false;
    base.current = next;
    stored.current = fingerprint(next);
    state.current = answer;
    setSaved(answer);
    setConflict(null);
    setRefusal(null);
    setPhase('saved');
  }, []);

  const meet = useCallback(
    async (answer: SaveAnswer): Promise<boolean> => {
      if (answer.status === 401) {
        blocked.current = true;
        setPhase('signedOut');
        return false;
      }
      if (!answer.conflict) {
        return false;
      }
      const { doc: theirs, state: now } = await api.current(state.current?.id ?? 0);
      const same = [base.current, lost.current, latest.current.doc].find((known) => known !== null && isSameWorkflow(known, theirs));
      if (same) {
        // Only turned on or off, or saved by this page and the answer got lost
        base.current = same;
        stored.current = fingerprint(same);
        state.current = now;
        setSaved(now);
        return true;
      }
      blocked.current = true;
      setConflict({ ...answer.conflict, base: base.current, theirs, state: now });
      setPhase('conflict');
      return false;
    },
    [api],
  );

  const ask = useCallback<Saving['ask']>(
    async (send) => {
      for (const isLast of [false, true]) {
        const answer = await send(state.current?.id ?? 0, state.current);
        if (!answer.conflict && answer.status !== 401) {
          return answer;
        }
        if (!(await meet(answer)) || isLast) {
          break;
        }
      }
      return null;
    },
    [meet],
  );

  const save = useCallback(async (): Promise<boolean> => {
    while (running.current !== null) {
      await running.current;
    }
    const work = async (isAgain: boolean): Promise<boolean> => {
      const { doc: next, print } = latest.current;
      if (print === stored.current || blocked.current) {
        setPhase((p) => (blocked.current ? p : 'saved'));
        return !blocked.current;
      }
      setPhase('saving');
      waitingSince.current = null;
      try {
        const answer = await api.save(next, state.current);
        if (answer.conflict || answer.status === 401) {
          if ((await meet(answer)) && !isAgain) {
            return await work(true);
          }
          if (!blocked.current) {
            throw new Error('Changed again');
          }
          return false;
        }
        if (!answer.ok && (answer.status ?? 400) >= 500) {
          throw new Error(answer.error);
        }
        if (!answer.ok) {
          setRefusal({ status: answer.status ?? 400, text: answer.error ?? answer.messages[0]?.message ?? '', step: answer.messages[0]?.step_key ?? null });
          setPhase('refused');
          return false;
        }
        setFailures(0);
        base.current = next;
        stored.current = print;
        setRefusal(null);
        accept(answer, next);
        setPhase(latest.current.print === print ? 'saved' : 'dirty');
        return true;
      } catch {
        lost.current = next;
        setFailures((n) => n + 1);
        setPhase('failed');
        return false;
      }
    };
    running.current = work(false);
    try {
      return await running.current;
    } finally {
      running.current = null;
    }
  }, [api, accept, meet]);

  // Every change, and what is left after somebody else's version became the stored one
  useEffect(() => {
    if (!enabled || blocked.current || current === stored.current) {
      return undefined;
    }
    setPhase((p) => (p === 'saving' || p === 'failed' ? p : 'dirty'));
    waitingSince.current ??= Date.now();
    const timer = setTimeout(() => void save(), Math.min(WAIT, Math.max(0, waitingSince.current + LONGEST_WAIT - Date.now())));
    return () => clearTimeout(timer);
  }, [current, enabled, save, conflict]);

  useEffect(() => {
    if (phase !== 'failed') {
      return undefined;
    }
    const timer = setTimeout(() => void save(), Math.min(RETRY * 2 ** (failures - 1), MAX_RETRY));
    return () => clearTimeout(timer);
  }, [phase, failures, save]);

  // Undoing back to the saved state leaves nothing to save
  useEffect(() => {
    if (current === stored.current) {
      setRefusal(null);
      setPhase((p) => (['dirty', 'failed', 'refused'].includes(p) ? 'saved' : p));
    }
  }, [current]);

  const pending = enabled && phase !== 'saved';
  const isGivenUp = useRef(false);
  const isPending = useRef(pending);
  isPending.current = pending && !isGivenUp.current;
  useEffect(() => {
    // The browser asks with a text of its own
    const ask = (e: BeforeUnloadEvent): void => {
      if (isPending.current) {
        e.preventDefault();
        e.returnValue = true; // for Chrome before 119
      }
    };
    window.addEventListener('beforeunload', ask);
    return () => window.removeEventListener('beforeunload', ask);
  }, []);

  return {
    saved,
    latest: useCallback(() => state.current, []),
    phase,
    refusal,
    conflict,
    base: useCallback(() => base.current, []),
    messages,
    checked,
    flush: save,
    ask,
    accept,
    setStatus,
    adopt,
    giveUp: useCallback(() => {
      isGivenUp.current = true;
      isPending.current = false;
    }, []),
  };
}
