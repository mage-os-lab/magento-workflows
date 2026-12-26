/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { Graph } from '../types';
import type { Note } from './doc';
import type { Box } from './drag';
import { allPoints, findStep, incomingPoints, pointKey, START, targetAt } from './flow';
import { CARD_W, type Tidy, type XY } from './tidy';
import { freePlace } from './view';

/**
 * A note belongs to the step it was put next to and goes where that goes. All
 * others stay where they are, unless a step needs the place.
 */

/** This close to a card, a note belongs to it. */
const CLOSE = 70;
/** How far a note moves to leave the lines free, in steps of 20 pixels. */
const NEARBY = 20;
/** Where a new note goes, measured from the card. */
export const BESIDE: XY = { x: CARD_W + 28, y: 0 };

export const newNoteId = (): string => `n${Date.now().toString(36)}`;

const boxOf = ({ x, y }: XY, width: number, height: number): Box => ({ left: x, right: x + width, top: y, bottom: y + height });
const gap = (a: Box, b: Box): number => Math.hypot(Math.max(a.left - b.right, b.left - a.right, 0), Math.max(a.top - b.bottom, b.top - a.bottom, 0));

/** A note for this spot: of the closest card, or of none. Dropped on a card, it goes next to it. */
export function noteAt(note: Note, box: Box, cards: Record<string, Box>): Note {
  const [step, distance] = Object.entries(cards)
    .map(([id, card]): [string, number] => [id, gap(box, card)])
    .reduce((a, b) => (b[1] < a[1] ? b : a));
  const { step: _, ...rest } = note;
  if (distance === 0) {
    return { ...rest, step, ...BESIDE };
  }
  const home = distance <= CLOSE ? cards[step] : null;
  return { ...rest, ...(home ? { step } : {}), x: Math.round(box.left - (home?.left ?? 0)), y: Math.round(box.top - (home?.top ?? 0)) };
}

/**
 * Where every note is shown: as close as possible to where it was put, but not
 * on a step or a line.
 *
 * @param held a note that is being written stays where it is
 */
export function placeNotes(notes: Note[], heights: Record<string, number>, cards: Record<string, Box>, lines: Box[], held: { id: string; box: Box } | null): Record<string, Box> {
  const placed: Record<string, Box> = {};
  for (const note of notes) {
    const [width, height] = [note.width, heights[note.id]];
    if (held?.id === note.id) {
      placed[note.id] = boxOf({ x: held.box.left, y: held.box.top }, width, height);
      continue;
    }
    const home = note.step === undefined ? null : (cards[note.step] ?? cards[START]);
    const at = { x: note.x + (home?.left ?? 0), y: note.y + (home?.top ?? 0) };
    const taken = [...Object.values(cards), ...Object.values(placed)];
    // Rather on a line than far away
    const place = freePlace(at, { width, height }, [...taken, ...lines], NEARBY) ?? freePlace(at, { width, height }, taken) ?? at;
    placed[note.id] = boxOf(place, width, height);
  }
  return placed;
}

/** What the lines and their names take up. */
export function lineBoxes(graph: Graph, layout: Tidy, cards: Record<string, Box>): Box[] {
  const PAD = 14;
  return allPoints(graph).flatMap((point) => {
    const target = targetAt(graph, point);
    const [from, key] = [cards[point.source], pointKey(point)];
    const to = target === null ? layout.open[key] && { x: layout.open[key].x, y: layout.open[key].y } : { x: cards[target].left + CARD_W / 2, y: cards[target].top };
    if (!to) {
      return [];
    }
    const [x, top] = [layout.via[key] ?? to.x, from.bottom];
    const start = from.left + CARD_W / 2;
    const across = (y: number, a: number, b: number): Box => ({ left: Math.min(a, b) - PAD, right: Math.max(a, b) + PAD, top: y - 4, bottom: y + 4 });
    return [
      across(top + 20, start, x),
      ...(point.handle === 'next' ? [] : [boxOf({ x: x - 50, y: top + 20 }, 100, 24)]),
      { left: x - PAD, right: x + PAD, top: Math.min(top, to.y), bottom: Math.max(top, to.y) },
      across(to.y - 20, x, to.x),
    ];
  });
}

/** The shortest way between a note and its card, for the line that connects them. */
export function linkOf(note: Box, card: Box): { from: XY; to: XY } {
  const along = (a1: number, a2: number, b1: number, b2: number): [number, number] => {
    const middle = (Math.max(a1, b1) + Math.min(a2, b2)) / 2;
    return a1 > b2 ? [a1, b2] : a2 < b1 ? [a2, b1] : [middle, middle];
  };
  const [x1, x2] = along(note.left, note.right, card.left, card.right);
  const [y1, y2] = along(note.top, note.bottom, card.top, card.bottom);
  return { from: { x: x1 - note.left, y: y1 - note.top }, to: { x: x2 - note.left, y: y2 - note.top } };
}

/** Notes of deleted steps go to what came before them. */
export function keepNotes(notes: Note[], before: Graph, after: Graph): Note[] {
  const lives = (id: string | undefined): boolean => id === undefined || id === START || findStep(after, id) !== undefined;
  if (notes.every((note) => lives(note.step))) {
    return notes;
  }
  return notes.map((note) => {
    if (lives(note.step)) {
      return note;
    }
    let step: string | undefined = note.step;
    for (const seen = new Set<string>(); step !== undefined && !lives(step) && !seen.has(step); ) {
      seen.add(step);
      step = incomingPoints(before, step)[0]?.source;
    }
    return { ...note, step: step !== undefined && lives(step) ? step : START, ...BESIDE };
  });
}
