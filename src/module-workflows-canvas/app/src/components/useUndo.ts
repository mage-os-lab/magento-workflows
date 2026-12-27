/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef } from 'react';
import { whatChanged } from '../flow/compare';
import type { Doc } from '../flow/doc';
import { START } from '../flow/flow';
import type { DocHistory } from '../flow/useDocHistory';
import { t } from '../i18n';
import type { Notice } from './Notice';

interface Page {
  titleOf: (doc: Doc, id: string) => string;
  selected: string[];
  isFormOpen: boolean;
  select: (ids: string[], open: boolean) => void;
  focusNext: (card: string) => void;
  say: (notice: Notice) => void;
}

/** Undo and redo that say what they changed and go there. */
export function useUndo(history: DocHistory, { titleOf, selected, isFormOpen, select, focusNext, say }: Page): Pick<DocHistory, 'undo' | 'redo'> {
  const { doc } = history;
  const asked = useRef<{ from: Doc; isBack: boolean } | null>(null);
  useEffect(() => {
    const step = asked.current;
    if (step === null || step.from === doc) {
      return;
    }
    asked.current = null;
    const { kind, ids, at } = whatChanged(step.from, doc, selected);
    const [id] = ids;
    const name = id === START ? t('Start') : titleOf(kind === 'gone' ? step.from : doc, id);
    const about = {
      back: [t('“%1” is back.'), t('%1 steps are back.')],
      gone: [t('“%1” is gone again.'), t('%1 steps are gone again.')],
      changed: step.isBack ? [t('“%1” is as it was before.'), t('%1 steps are as they were before.')] : [t('“%1” is changed again.'), t('%1 steps are changed again.')],
      other: ['', ''],
    }[kind];
    say({ text: `${step.isBack ? t('Undone.') : t('Redone.')} ${about[ids.length > 1 ? 1 : 0].replace('%1', ids.length > 1 ? String(ids.length) : name)}`.trim() });
    if (at !== null) {
      // Another step gets the keyboard, but a field or the button keep it
      const from = document.activeElement;
      const isElsewhere = selected.length !== 1 || selected[0] !== at || !isFormOpen;
      select([at], isFormOpen && kind !== 'gone');
      if (from === document.body || from?.closest('.wfe-canvas') || (from?.closest('.wfe-panel') && isElsewhere)) {
        focusNext(at);
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [doc]);
  const go = (isBack: boolean, possible: boolean, run: () => void): void => {
    asked.current = possible ? { from: doc, isBack } : null;
    run();
  };
  return { undo: () => go(true, history.canUndo, history.undo), redo: () => go(false, history.canRedo, history.redo) };
}
