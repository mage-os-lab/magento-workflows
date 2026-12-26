/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { SEARCH_DEBOUNCE_MS, addToMultiValue, labelForValue, parseMultiValue, removeFromMultiValue, serializeMultiValue, splitTags } from '../src/multiValue';

describe('shouldSearch', () => {

  it('debounces at the install form’s 250ms', () => {
    expect(SEARCH_DEBOUNCE_MS).toBe(250);
  });
});

/**
 * The search-select bug: the persisted value used to live on the `value=""`
 * placeholder option, so re-picking the item the field already showed CLEARED
 * it, and the field displayed a bare id. It must be a real option, labelled
 * whenever a fetch has resolved it.
 */
describe('optionsWithSelected / labelForValue', () => {
  const fetched = [
    { value: '5', label: 'Summer Sale' },
    { value: '6', label: 'Winter Sale' },
  ];

  it('resolves a label from the fetched options when it is there', () => {
    expect(labelForValue(fetched, '6')).toBe('Winter Sale');
    expect(labelForValue(fetched, '9')).toBeNull();
    expect(labelForValue(fetched, '')).toBeNull();
  });
});

/**
 * The multiselect gap (blocker for AssignWebsites, which declares
 * `type: multiselect`): the runtime explodes a COMMA-SEPARATED string
 * (AssignWebsites::parseWebsiteIds), so that is what the control must store.
 */
describe('multiselect serialization', () => {
  it('serializes the selection to the comma list the runtime parses', () => {
    expect(serializeMultiValue(['1', '2'])).toBe('1,2');
    expect(serializeMultiValue(['1'])).toBe('1');
  });

  it('drops blanks and duplicates while preserving selection order', () => {
    expect(serializeMultiValue(['2', '', '1', '2', ' 3 '])).toBe('2,1,3');
  });

  it('parses the stored string back (tolerating the runtime’s loose spacing)', () => {
    expect(parseMultiValue('1,2')).toEqual(['1', '2']);
    expect(parseMultiValue('1, 2 ,,3')).toEqual(['1', '2', '3']);
    expect(parseMultiValue('')).toEqual([]);
    expect(parseMultiValue(undefined)).toEqual([]);
  });

  it('tolerates an array from a hand-edited definition on read', () => {
    expect(parseMultiValue([1, 2])).toEqual(['1', '2']);
  });

  it('survives a store -> render -> store round-trip', () => {
    const stored = serializeMultiValue(['1', '3']);
    expect(serializeMultiValue(parseMultiValue(stored))).toBe(stored);
  });
});

/**
 * The multi search-select (multiselect + options_search): chips over the same
 * comma-list value — picking a result ADDS, a chip's × REMOVES, and both write
 * through serializeMultiValue so the stored shape stays the runtime's.
 */
describe('multi search-select chip logic', () => {
  it('adds a picked value to the stored comma list', () => {
    expect(addToMultiValue('', '5')).toBe('5');
    expect(addToMultiValue('5', '9')).toBe('5,9');
    expect(addToMultiValue(undefined, '5')).toBe('5');
  });

  it('re-picking an already-selected value is a no-op, not a duplicate', () => {
    expect(addToMultiValue('5,9', '5')).toBe('5,9');
  });

  it('tolerates a legacy array value on add', () => {
    expect(addToMultiValue([5, 9], '2')).toBe('5,9,2');
  });

  it('removes one chip, preserving the rest in order', () => {
    expect(removeFromMultiValue('5,9,2', '9')).toBe('5,2');
    expect(removeFromMultiValue('5,9,2', 'missing')).toBe('5,9,2');
  });

  it('survives an add -> remove round-trip', () => {
    expect(removeFromMultiValue(addToMultiValue('5,9', '2'), '2')).toBe('5,9');
  });
});

describe('splitTags', () => {
  it('takes commas, lines and columns of a table, but no comma of a value', () => {
    expect(splitTags('VIP, Gift wrap ,,VIP\nA\tB')).toEqual(['VIP', 'Gift wrap', 'A', 'B']);
    expect(splitTags("{{ trigger.tag | default: 'a, b' }}, VIP")).toEqual(["{{ trigger.tag | default: 'a, b' }}", 'VIP']);
    expect(splitTags(['VIP', ' A '])).toEqual(['VIP', 'A']);
    expect(splitTags(null)).toEqual([]);
  });
});
