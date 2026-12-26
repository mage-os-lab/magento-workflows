/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useState } from 'react';
import { t } from '../i18n';
import type { RunPath } from '../overlay';
import { messageOf, sorry, type Api, type RunStart } from './api';
import type { RecentRecord } from './variables';

/** How often to look at a run that goes on, and at one that waits. */
const OFTEN = 1500;
const SELDOM = 10000;

export interface ShownRun {
  run: RunStart | null;
  /** null = nothing known yet */
  path: RunPath | null;
  error: string;
  isStarting: boolean;
  start: (workflowId: number, record: RecentRecord | null) => Promise<boolean>;
  cancel: () => Promise<void>;
  leave: () => void;
}

export function isOver(status: string): boolean {
  return !['pending', 'running', 'waiting'].includes(status);
}

/** A run and what it has done so far, up to date until it's over. */
export function useRun(api: Api, initial: number | null): ShownRun {
  const [run, setRun] = useState<RunStart | null>(initial === null ? null : { id: initial, url: '' });
  const [path, setPath] = useState<RunPath | null>(null);
  const [error, setError] = useState('');
  const [isStarting, setStarting] = useState(false);
  /** Counts up to look at it right now */
  const [look, setLook] = useState(0);
  const id = run?.id ?? null;
  useEffect(() => {
    if (id === null) {
      return undefined;
    }
    let timer: ReturnType<typeof setTimeout>;
    let isCurrent = true;
    const ask = async (): Promise<void> => {
      let next: number | null = SELDOM;
      try {
        const found = await api.run(id);
        if (!isCurrent) {
          return;
        }
        setPath(found);
        setError('');
        next = isOver(found.status) ? null : found.status === 'waiting' ? SELDOM : OFTEN;
      } catch (e) {
        if (isCurrent) {
          setError(messageOf(e, t('The run couldn’t be loaded.')));
        }
      }
      if (isCurrent && next !== null) {
        timer = setTimeout(() => void ask(), next);
      }
    };
    void ask();
    return () => {
      isCurrent = false;
      clearTimeout(timer);
    };
  }, [api, id, look]);

  const leave = useCallback((): void => {
    setRun(null);
    setPath(null);
    setError('');
  }, []);
  const start = async (workflowId: number, record: RecentRecord | null): Promise<boolean> => {
    setStarting(true);
    setError('');
    try {
      const answer = await api.startRun(workflowId, record);
      if (answer.run) {
        setPath(null);
        setRun(answer.run);
        return true;
      }
      setError(answer.error || sorry());
    } catch {
      setError(sorry());
    } finally {
      setStarting(false);
    }
    return false;
  };
  const cancel = async (): Promise<void> => {
    try {
      const answer = await api.cancelRun(id ?? 0);
      if (answer.ok) {
        setLook((n) => n + 1);
      } else {
        setError(answer.error || sorry());
      }
    } catch {
      setError(sorry());
    }
  };
  return { run, path, error, isStarting, start, cancel, leave };
}
