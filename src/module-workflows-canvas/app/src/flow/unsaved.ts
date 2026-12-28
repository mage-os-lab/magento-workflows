/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef } from 'react';
import type { Doc } from './doc';
import type { Saving } from './useSaving';

/** Work that couldn't be saved, and what it was based on. */
export interface Unsaved {
  doc: Doc;
  base: Doc;
  version: number;
  updatedAt: string | null;
}

const key = (id: number): string => `mageos-workflows-unsaved-${id}`;

export function storedUnsaved(id: number): Unsaved | null {
  try {
    const unsaved = JSON.parse(sessionStorage.getItem(key(id)) ?? 'null') as Unsaved | null;
    // Not from an editor that knew fewer settings
    return unsaved?.doc?.startConfig && unsaved.base?.startConfig ? unsaved : null;
  } catch {
    return null;
  }
}

/** Keeps what the server didn't take until it did, so signing in again or a reload costs nothing. Only this window has it. */
export function useKeptUnsaved(id: number, doc: Doc, saving: Saving, isPreview = false): void {
  const { phase, base, latest } = saving;
  const startedNew = useRef(id === 0 && !isPreview);
  useEffect(() => {
    if (isPreview || (id === 0 && !startedNew.current)) {
      return;
    }
    if (phase === 'saved') {
      // Only a successful first save of this new workflow can clear its recovery copy.
      if (id !== 0) {
        if (startedNew.current) {
          sessionStorage.removeItem(key(0));
          startedNew.current = false;
        }
        sessionStorage.removeItem(key(id));
      }
    } else if (phase !== 'dirty' && phase !== 'saving') {
      const { version = 0, updatedAt = null } = latest() ?? {};
      try {
        sessionStorage.setItem(key(id), JSON.stringify({ doc, base: base(), version, updatedAt } satisfies Unsaved));
      } catch {
        // The browser has no room for it. The question before leaving the page stays.
      }
    }
  }, [id, doc, phase, base, latest, isPreview]);
}
