/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { makeGraph } from './support';
import type { Note } from '../src/flow/doc';
import { removeStep, START } from '../src/flow/flow';
import { BESIDE, keepNotes, lineBoxes, linkOf, noteAt, placeNotes } from '../src/flow/notes';
import { CARD_W, tidy } from '../src/flow/tidy';
import { overlaps } from '../src/flow/view';

const card = (left: number, top: number): { left: number; right: number; top: number; bottom: number } => ({ left, right: left + CARD_W, top, bottom: top + 80 });
const note = (more: Partial<Note> = {}): Note => ({ id: 'n1', text: 'Ask Jo', x: 0, y: 0, width: 200, ...more });
const twoSteps = makeGraph({
  schema: 5,
  entry: 'a',
  steps: { a: { type: 'action', action: 'x', config: {}, next: 'b' }, b: { type: 'action', action: 'x', config: {}, next: null } },
});

describe('notes', () => {
  const cards = { [START]: card(0, 0), a: card(0, 200), b: card(0, 400) };

  it('belong to the card they are put next to', () => {
    const box = { left: CARD_W + 40, right: CARD_W + 240, top: 210, bottom: 300 };
    expect(noteAt(note(), box, cards)).toMatchObject({ step: 'a', x: CARD_W + 40, y: 10 });
    const far = noteAt(note({ step: 'a' }), { ...box, left: 900, right: 1100 }, cards);
    expect(far).toMatchObject({ x: 900, y: 210 });
    expect('step' in far).toBe(false);
    expect(noteAt(note(), { ...box, left: 100, right: 300 }, cards)).toMatchObject({ step: 'a', ...BESIDE });
  });

  it('go where their step goes, and never lie on a step, a line or another note', () => {
    const all = [note({ step: 'a', x: 20, y: 10 }), note({ id: 'n2', x: 60, y: 420 })];
    const layout = tidy(twoSteps, () => 80);
    const real = Object.fromEntries(Object.entries({ ...layout.nodes, [START]: layout.trigger }).map(([id, { x, y }]) => [id, card(x, y)]));
    const lines = lineBoxes(twoSteps, layout, real);
    const placed = placeNotes(all, { n1: 90, n2: 90 }, real, lines, null);
    for (const other of [...Object.values(real), ...lines]) {
      expect(overlaps(placed.n1, other) || overlaps(placed.n2, other)).toBe(false);
    }
    expect(overlaps(placed.n1, placed.n2)).toBe(false);
    const moved = { ...cards, a: card(600, 700) };
    expect(placeNotes([note({ step: 'a', ...BESIDE })], { n1: 90 }, moved, [], null).n1).toMatchObject({ left: 600 + BESIDE.x, top: 700 });
  });

  it('rather cover a line than go far away, and stay where they are while they are written', () => {
    const wall = { left: -5000, right: 5000, top: -5000, bottom: 5000 };
    const place = placeNotes([note({ step: 'a', ...BESIDE })], { n1: 90 }, cards, [wall], null).n1;
    expect(place).toMatchObject({ left: BESIDE.x, top: 200 });
    const held = { left: 10, right: 210, top: 210, bottom: 250 };
    expect(placeNotes([note()], { n1: 140 }, cards, [], { id: 'n1', box: held }).n1).toEqual({ ...held, bottom: 350 });
  });

  it('go to the step above when theirs is deleted', () => {
    const notes = [note({ step: 'b' }), note({ id: 'n2' })];
    expect(keepNotes(notes, twoSteps, removeStep(twoSteps, 'b')).map((n) => n.step)).toEqual(['a', undefined]);
    expect(keepNotes([note({ step: 'a' })], twoSteps, removeStep(twoSteps, 'a'))[0].step).toBe(START);
    expect(keepNotes(notes, twoSteps, twoSteps)).toBe(notes);
  });

  it('are connected with their step on the shortest way', () => {
    const box = { left: 300, right: 500, top: 20, bottom: 60 };
    expect(linkOf(box, { left: 0, right: 280, top: 0, bottom: 80 })).toEqual({ from: { x: 0, y: 20 }, to: { x: -20, y: 20 } });
    expect(linkOf(box, { left: 300, right: 580, top: 100, bottom: 180 })).toEqual({ from: { x: 100, y: 40 }, to: { x: 100, y: 80 } });
  });
});
