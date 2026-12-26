/**
 * Lists with rows that can be added, removed and moved. The input is never
 * changed. An index outside of the list changes nothing: a late click on a row
 * that is gone must not hit another one.
 */

export function inRange(list: readonly unknown[], index: number): boolean {
  return Number.isInteger(index) && index >= 0 && index < list.length;
}

export function removeAt<T>(list: readonly T[], index: number): T[] {
  if (!inRange(list, index)) {
    return list as T[];
  }
  return [...list.slice(0, index), ...list.slice(index + 1)];
}

export function replaceAt<T>(list: readonly T[], index: number, value: T): T[] {
  if (!inRange(list, index)) {
    return list as T[];
  }
  return list.map((item, i) => (i === index ? value : item));
}

/** @param delta -1 is up */
export function moveItem<T>(list: readonly T[], index: number, delta: number): T[] {
  const target = index + delta;
  if (!inRange(list, index) || !inRange(list, target) || delta === 0) {
    return list as T[];
  }
  const next = [...list];
  const [moved] = next.splice(index, 1);
  next.splice(target, 0, moved);
  return next;
}

/** In the order of the first item of each group. */
export function groupBy<T>(items: T[], key: (item: T) => string): Array<[string, T[]]> {
  const groups = new Map<string, T[]>();
  for (const item of items) {
    const name = key(item);
    const group = groups.get(name);
    if (group) {
      group.push(item);
    } else {
      groups.set(name, [item]);
    }
  }
  return [...groups];
}
