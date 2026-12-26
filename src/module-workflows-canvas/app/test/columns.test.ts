/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { mergeColumns, parseColumns, writeColumns } from '../src/flow/columns';

describe('columns of a spreadsheet', () => {
  it('reads and writes one line per column', () => {
    const text = 'Order = {{ trigger.increment_id }}\nNote = a = b ';
    expect(parseColumns(text)).toEqual([['Order', '{{ trigger.increment_id }}'], ['Note', 'a = b ']]);
    expect(writeColumns(parseColumns(text)!)).toBe(text);
    expect(parseColumns('')).toEqual([]);
  });

  it('uses JSON when a name contains "="', () => {
    const text = writeColumns([['a=b', '1'], ['Total', '{{ trigger.grand_total }}'], ['Empty', ' ']]);
    expect(JSON.parse(text)).toEqual({ 'a=b': '1', Total: '{{ trigger.grand_total }}' });
    expect(parseColumns(text)).toEqual([['a=b', '1'], ['Total', '{{ trigger.grand_total }}']]);
  });

  it('leaves texts alone it can’t show as columns', () => {
    for (const text of ['no value', '{"a": {"b": 1}}', '{"a": ', '{{ trigger.lines }}', '{{ trigger.name }} = 1']) {
      expect(parseColumns(text)).toBeNull();
    }
  });

  it('shows the columns in the order of the sheet, and names it doesn’t have', () => {
    expect(mergeColumns(['Order', 'Total'], [['gone', 'x'], ['total', '5']])).toEqual([
      { name: 'Order', value: '', known: true },
      { name: 'Total', value: '5', known: true },
      { name: 'gone', value: 'x', known: false },
    ]);
  });
});
