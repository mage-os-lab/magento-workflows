/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { messageOf, type Api, type DraftAnswer } from './api';
import type { Doc } from './doc';
import type { MountConfig } from '../types';

export interface Drafting {
  source?: string;
  text: string;
  setText: (text: string) => void;
  error: string;
  isRunning: boolean;
  /** @param current the workflow to change, or null for a new one */
  ask: (current: Doc | null) => Promise<void>;
  cancel: () => void;
}

/** One description for the AI. It goes on while somebody looks at the steps. */
export function useDrafting(api: Api, onAnswer: (answer: DraftAnswer, asked: string) => void, onError: () => void, suggestion?: MountConfig['suggestion']): Drafting {
  const [source, setSource] = useState(suggestion?.source);
  const [text, setText] = useState(suggestion?.prompt ?? '');
  const [error, setError] = useState(suggestion?.error ?? '');
  const [request, setRequest] = useState<AbortController | null>(null);
  const latest = useRef({ onAnswer, onError, request });
  latest.current = { onAnswer, onError, request };
  const cancel = useCallback((): void => latest.current.request?.abort(), []);
  useEffect(() => cancel, [cancel]);

  const ask = async (current: Doc | null): Promise<void> => {
    const controller = new AbortController();
    setRequest(controller);
    setError('');
    try {
      const answer = await api.draft(text.trim(), current, controller.signal);
      setSource(undefined);
      setText('');
      latest.current.onAnswer(answer, text);
    } catch (e) {
      if (!controller.signal.aborted) {
        setError(messageOf(e));
        latest.current.onError();
      }
    } finally {
      setRequest(null);
    }
  };
  return { source, text, setText, error, isRunning: request !== null, ask, cancel };
}
