/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useRef, useState } from 'react';
import { canRedo, canUndo, initHistory, push, redo, replacePresent, undo, type History } from '../history';
import type { Doc } from './doc';

/** Typing in one field is one undo step, unless there was a pause. */
const PAUSE = 1500;

export interface DocHistory {
  doc: Doc;
  /** @param field changes with the same name in a row become one undo step */
  change: (update: (doc: Doc) => Doc, field?: string) => void;
  undo: () => void;
  redo: () => void;
  canUndo: boolean;
  canRedo: boolean;
}

export function useDocHistory(initial: () => Doc): DocHistory {
  const [history, setHistory] = useState<History<Doc>>(() => initHistory(initial()));
  const last = useRef<{ field: string; time: number } | null>(null);

  const change = useCallback((update: (doc: Doc) => Doc, field?: string): void => {
    const now = Date.now();
    const same = field !== undefined && last.current?.field === field && now - last.current.time < PAUSE;
    last.current = field === undefined ? null : { field, time: now };
    setHistory((h) => {
      const next = update(h.present);
      if (next === h.present) {
        return h;
      }
      return same && canUndo(h) ? { ...replacePresent(h, next), future: [] } : push(h, next);
    });
  }, []);
  const step = useCallback((move: typeof undo): void => {
    last.current = null;
    setHistory((h) => move(h));
  }, []);

  return {
    doc: history.present,
    change,
    undo: useCallback(() => step(undo), [step]),
    redo: useCallback(() => step(redo), [step]),
    canUndo: canUndo(history),
    canRedo: canRedo(history),
  };
}
