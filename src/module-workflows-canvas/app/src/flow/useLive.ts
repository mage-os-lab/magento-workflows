/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useRef, useState } from 'react';
import type { Question } from '../components/Ask';
import { plural, t } from '../i18n';
import type { ValidationMessage } from '../types';
import { sorry, type Api, type OpenRuns, type SavedState, type SaveAnswer } from './api';
import type { Saving } from './useSaving';

/** "trial" runs without changing anything, "stopped" failed too often. */
export type LiveState = 'on' | 'off' | 'trial' | 'stopped';

function liveState(status: number): LiveState {
  return (['off', 'on', 'trial', 'stopped'] as const)[status] ?? 'off';
}

/** Runs that started before a version went live. */
export interface LeftRuns extends OpenRuns {
  version: number;
}

const total = (runs: OpenRuns): number => runs.going + runs.retrying;

export interface Live {
  /** null = never saved */
  state: LiveState | null;
  isBusy: boolean;
  /** Runs that started while it was on and aren't over. */
  openRuns: number;
  /** After new changes went live: runs that go on with the old ones, until somebody decided about them. */
  left: LeftRuns | null;
  settle: () => void;
  /** @param isAgain it was live before, only the changes are new */
  goLive: (isAgain: boolean) => Promise<void>;
  turnOff: () => Promise<void>;
  askAboutRuns: () => void;
  /** @param before only runs with an older version. Those that started since then go on. */
  cancelRuns: (before?: number) => Promise<void>;
  retryRuns: () => Promise<void>;
}

interface Page {
  say: (text: string, isError?: boolean, isAboutRuns?: boolean) => void;
  ask: (question: Question) => void;
  /** Something is missing, says the server. */
  onMissing: (messages: ValidationMessage[]) => void;
  /** What makes it run from now on. */
  whenOn: () => string;
}

/** On, off, and what happens to runs that are still going. */
export function useLive(api: Api, saving: Saving, initial: OpenRuns, page: Page): Live {
  const [isBusy, setBusy] = useState(false);
  const [runs, setRuns] = useState(initial);
  const [left, setLeft] = useState<LeftRuns | null>(null);
  const latest = useRef(page);
  latest.current = page;
  const { say } = page;

  const call = async (send: (id: number, seen: SavedState | null) => Promise<SaveAnswer>, isAboutContent = true): Promise<SaveAnswer | null> => {
    setBusy(true);
    try {
      const answer = await saving.ask(send);
      if (answer === null) {
        return null;
      }
      if (answer.openRuns) {
        setRuns(answer.openRuns);
      }
      if (isAboutContent) {
        saving.accept(answer.ok ? answer : { ...answer, workflow: undefined });
      } else if (answer.workflow) {
        saving.setStatus(answer.workflow.status);
      }
      if (answer.ok) {
        return answer;
      }
      if (answer.messages.length > 0) {
        latest.current.onMissing(answer.messages);
      } else {
        say(answer.error || sorry(), true);
      }
    } catch {
      say(sorry(), true);
    } finally {
      setBusy(false);
    }
    return null;
  };

  const goLive = async (isAgain: boolean): Promise<void> => {
    if (!(await saving.flush())) {
      say(t('Nothing went live, because your last changes aren’t saved.'), true);
      return;
    }
    const before = saving.latest();
    const answer = await call((id, seen) => (isAgain ? api.apply(id, seen) : api.toggle(id, true, seen)));
    if (answer === null) {
      return;
    }
    const open = answer.openRuns ?? { going: 0, retrying: 0 };
    const { version } = answer.workflow ?? { version: 0 };
    const isNew = before !== null && before.version > 0 && version !== before.version;
    setLeft(isNew && total(open) + (open.failed ?? 0) > 0 ? { ...open, version } : null);
    const news = isAgain ? t('Your changes are live.') : `${t('The workflow is on.')} ${latest.current.whenOn()}`;
    say(news.trim());
  };

  const cancelRuns = async (before?: number): Promise<void> => {
    setLeft(null);
    const answer = await call((id) => api.cancelOpen(id, before));
    if (answer !== null) {
      setRuns({ going: 0, retrying: 0 });
      const count = answer.cancelled ?? 0;
      say(count === 0 ? t('The runs were over already.') : plural(count, t('1 run is canceled.'), t('%1 runs are canceled.')));
    }
  };
  const retryRuns = async (): Promise<void> => {
    const withFailed = (left?.failed ?? 0) > 0;
    setLeft((l) => (l === null || l.going === 0 ? null : { ...l, retrying: 0, failed: 0 }));
    const answer = await call((id) => api.retryNow(id, withFailed));
    if (answer?.message) {
      say(answer.message, false, true);
    }
  };
  const askAbout = (open: number, title: string): void =>
    page.ask({
      title,
      text: plural(open, t('One run is still waiting or running and will finish. Cancel it?'), t('%1 runs are still waiting or running and will finish. Cancel them?')),
      choices: [{ label: open === 1 ? t('Let it finish') : t('Let them finish') }, { label: open === 1 ? t('Cancel the run') : t('Cancel the runs'), look: 'danger', run: () => void cancelRuns() }],
    });

  /** Doesn't wait for unsaved changes: stopping always works. */
  const turnOff = async (): Promise<void> => {
    setLeft(null);
    const answer = await call((id) => api.toggle(id, false), false);
    if (answer !== null) {
      const open = total(answer.openRuns ?? { going: 0, retrying: 0 });
      if (open > 0) {
        askAbout(open, t('The workflow is off'));
      } else {
        say(t('The workflow is off.'));
      }
    }
  };

  return {
    state: saving.saved === null ? null : liveState(saving.saved.status),
    isBusy,
    openRuns: total(runs),
    left,
    settle: useCallback(() => setLeft(null), []),
    goLive,
    turnOff,
    askAboutRuns: () => askAbout(total(runs), t('The workflow is off')),
    cancelRuns,
    retryRuns,
  };
}
