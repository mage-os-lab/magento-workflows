/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { endOfChange, pieceAt, stepAt } from '../src/flow/pieces';

const value = '{{ trigger.name | default: "you" }}';

describe('places in a text with values', () => {
  it('takes a value as one piece from both sides', () => {
    const text = `Hi ${value}!`;
    expect([pieceAt(text, 3, true), pieceAt(text, 3 + value.length, false)]).toEqual([value.length, value.length]);
    expect([pieceAt(text, 3, false), pieceAt(text, 2, true), pieceAt(text, 0, false)]).toEqual([0, 0, 0]);
    expect([pieceAt('a\nb', 1, true), pieceAt('a\nb', 2, false)]).toEqual([1, 1]);
  });

  it('never deletes half a character', () => {
    expect(stepAt('🎁', 2, false)).toBe(2);
    expect(stepAt(`🎁${value}`, 0, true)).toBe(2);
    expect([stepAt('', 0, false), stepAt('a', 1, true)]).toEqual([0, 0]);
  });

  it('finds the place of a change', () => {
    expect(endOfChange('Hello Jane', 'Hello, Jane')).toBe(6);
    expect(endOfChange('Hello, Jane', 'Hello Jane')).toBe(5);
    expect(endOfChange('', 'abc')).toBe(3);
    expect(endOfChange('Hi you', 'Hi you, you')).toBe(11);
  });
});
