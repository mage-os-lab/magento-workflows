/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

/**
 * Values for the columns of a table elsewhere, such as a spreadsheet. Stored is
 * a text with one "column = value" per line, or JSON when a name contains "=".
 */
export type ColumnValues = Array<[name: string, value: string]>;

/** null = nobody but its author can read this, show the text itself */
export function parseColumns(text: string): ColumnValues | null {
  if (/^\s*\{(?!\{)/.test(text)) {
    try {
      const values = JSON.parse(text) as Record<string, unknown>;
      return Object.values(values).every((v) => ['string', 'number'].includes(typeof v))
        ? Object.entries(values).map(([name, value]) => [name, String(value)])
        : null;
    } catch {
      return null;
    }
  }
  // Spaces around a value stay as they are, or they would vanish while typing
  const lines = text.split(/\r?\n/).filter((line) => line.trim() !== '');
  const pairs = lines.map((line): [string, string] => {
    const at = line.indexOf('=');
    return at < 0 ? ['', ''] : [line.slice(0, at).trim(), line.slice(at + 1).replace(/^ /, '')];
  });
  return pairs.every(([name]) => name !== '' && !name.includes('{{')) ? pairs : null;
}

export function writeColumns(values: ColumnValues): string {
  const used = values.filter(([name, value]) => name.trim() !== '' && value.trim() !== '');
  return used.some(([name]) => name.includes('=') || name.startsWith('{'))
    ? JSON.stringify(Object.fromEntries(used))
    : used.map(([name, value]) => `${name.trim()} = ${value}`).join('\n');
}

/** The columns of the table in their order, then names it doesn't have (any more). */
export function mergeColumns(columns: readonly string[], values: ColumnValues): Array<{ name: string; value: string; known: boolean }> {
  const same = (a: string, b: string): boolean => a.toLowerCase() === b.toLowerCase();
  return [
    ...columns.map((name) => ({ name, value: values.find(([n]) => same(n, name))?.[1] ?? '', known: true })),
    ...values.filter(([n]) => !columns.some((name) => same(n, name))).map(([name, value]) => ({ name, value, known: false })),
  ];
}
