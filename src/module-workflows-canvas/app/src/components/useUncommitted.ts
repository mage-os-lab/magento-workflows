/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef } from 'react';

/**
 * For fields that only become part of the workflow once they are left. Saving with
 * the keyboard and leaving the page count as that, or what was typed would be gone.
 */
export function useUncommitted(isOpen: boolean, commit: () => void): void {
  const latest = useRef(commit);
  latest.current = commit;
  useEffect(() => {
    if (!isOpen) {
      return undefined;
    }
    const save = (e: KeyboardEvent): void => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        latest.current();
      }
    };
    const leave = (e: BeforeUnloadEvent): void => {
      e.preventDefault();
      e.returnValue = true; // for Chrome before 119
      latest.current();
    };
    // Before the shortcut that saves, see useKeyboard()
    window.addEventListener('keydown', save, true);
    window.addEventListener('beforeunload', leave);
    return () => {
      window.removeEventListener('keydown', save, true);
      window.removeEventListener('beforeunload', leave);
    };
  }, [isOpen]);
}
