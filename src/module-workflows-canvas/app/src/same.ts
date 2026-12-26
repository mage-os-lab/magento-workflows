/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useMemo, useRef } from 'react';

/** Whether two plain values say the same. */
function isSame(a: unknown, b: unknown): boolean {
  if (Object.is(a, b)) {
    return true;
  }
  if (typeof a !== 'object' || typeof b !== 'object' || a === null || b === null || Array.isArray(a) !== Array.isArray(b)) {
    return false;
  }
  const [mine, other] = [a as Record<string, unknown>, b as Record<string, unknown>];
  const keys = Object.keys(mine);
  return keys.length === Object.keys(other).length && keys.every((key) => key in other && isSame(mine[key], other[key]));
}

/** Keeps the old object as long as nothing in it changed, so nothing is drawn again. */
export function useSame<T>(value: T): T {
  const kept = useRef(value);
  kept.current = isSame(kept.current, value) ? kept.current : value;
  return kept.current;
}

/** The same for a list, entry by entry, and for the data of each entry. */
export function useSameItems<T extends { id: string; data?: unknown }>(list: T[]): T[] {
  const kept = useRef<Map<string, T>>(new Map());
  return useMemo(() => {
    const now = list.map((item) => {
      const old = kept.current.get(item.id);
      return old === undefined ? item : isSame(old, item) ? old : isSame(old.data, item.data) ? { ...item, data: old.data } : item;
    });
    kept.current = new Map(now.map((item) => [item.id, item]));
    return now;
  }, [list]);
}
