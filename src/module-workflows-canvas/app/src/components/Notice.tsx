/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, useState } from 'react';
import type { DocHistory } from '../flow/useDocHistory';
import { t } from '../i18n';

/** What just happened, in one sentence at the bottom. */
export interface Notice {
  text: string;
  /** Offers to take back the last change. */
  undo?: boolean;
  error?: boolean;
  /** How many things were missing: it's about the first of them. */
  gaps?: number;
  action?: { label: string; run: () => void };
}

/** @param gaps how many things are missing by now */
export function useNotice({ doc }: DocHistory, gaps: number): [Notice | null, (notice: Notice | null) => void] {
  const [notice, setNotice] = useState<Notice | null>(null);
  useEffect(() => {
    if (notice === null) {
      return undefined;
    }
    const timer = setTimeout(() => setNotice(null), notice.action ? 20000 : 7000);
    return () => clearTimeout(timer);
  }, [notice]);
  // "Undo" is about that one change
  const shownFor = useRef(doc);
  useEffect(() => {
    shownFor.current = doc;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [notice]);
  useEffect(() => {
    if (shownFor.current !== doc) {
      setNotice((n) => (n?.undo ? null : n));
    }
  }, [doc]);
  useEffect(() => setNotice((n) => (n?.gaps !== undefined && gaps < n.gaps ? null : n)), [gaps]);
  return [notice, setNotice];
}

export function NoticeBar({ notice, onUndo, onClose }: { notice: Notice | null; onUndo: () => void; onClose: () => void }): JSX.Element {
  const button = (label: string, run: () => void): JSX.Element => (
    <button
      type="button"
      onClick={() => {
        onClose();
        run();
      }}
    >
      {label}
    </button>
  );
  return (
    <div className="wfe-notice" role="status">
      {notice && (
        <p className={notice.error ? 'is-error' : ''}>
          {notice.text}
          {notice.undo && button(t('Undo'), onUndo)}
          {notice.action && button(notice.action.label, notice.action.run)}
        </p>
      )}
    </div>
  );
}
