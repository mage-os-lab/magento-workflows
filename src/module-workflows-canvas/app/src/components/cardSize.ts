/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useState } from 'react';
import type { Described } from '../flow/describe';
import type { Note } from '../flow/doc';
import { CARD_H } from '../flow/tidy';

/**
 * Cards are as high as their text. The layout has to know that before they
 * are drawn, so the browser sets each text once, out of sight.
 */
const known = new Map<string, number>();
const keyOf = (card: Described): string => [card.kind, card.title, card.text, card.more].join('\n');

export function cardHeights(cards: Record<string, Described>): Record<string, number> {
  measure(new Map(Object.values(cards).map((card) => [keyOf(card), card])), CARD_H, ({ kind, title, text, more }) => {
    const card = element('div', 'wfe-card');
    const body = element('span', 'wfe-card__body');
    body.append(element('span', 'wfe-card__kind', kind), element('span', 'wfe-card__title', title));
    if (text !== '') {
      body.append(element('span', textClass(text), text));
    }
    if (more) {
      body.append(element('span', 'wfe-card__more', more));
    }
    card.append(element('span', 'wfe-card__icon'), body);
    return card;
  });
  return Object.fromEntries(Object.entries(cards).map(([id, card]) => [id, known.get(keyOf(card)) as number]));
}

/** The same for notes, which are as high as what is written on them. */
export function noteHeights(notes: Note[]): Record<string, number> {
  const key = ({ width, text }: Note): string => `note ${width} ${text}`;
  measure(new Map(notes.map((note) => [key(note), note])), 88, ({ width, text }) => {
    const note = element('div', 'wfe-note');
    note.style.width = `${width}px`;
    note.append(element('div', 'wfe-note__text', written(text)));
    return note;
  });
  return Object.fromEntries(notes.map((note) => [note.id, known.get(key(note)) as number]));
}

/** A last empty line counts, too. */
export const written = (text: string): string => `${text}\u200b`;

/** A list may take more lines than a text. */
export const textClass = (text: string): string => `wfe-card__text${text.includes('\n') ? ' is-list' : ''}`;

function measure<T>(texts: Map<string, T>, usual: number, draw: (text: T) => HTMLElement): void {
  const missing = [...texts].filter(([key]) => !known.has(key));
  if (missing.length === 0) {
    return;
  }
  const room = element('div', 'wfe wfe-measure');
  const drawn = missing.map(([, text]) => draw(text));
  room.append(...drawn);
  document.body.append(room);
  missing.forEach(([key], i) => known.set(key, drawn[i].offsetHeight || usual));
  room.remove();
}

/** Changes when a font arrived, because every text may need another size then. */
export function useFonts(): number {
  const [loaded, setLoaded] = useState(0);
  useEffect(() => {
    const again = (): void => {
      known.clear();
      setLoaded((n) => n + 1);
    };
    document.fonts?.addEventListener('loadingdone', again);
    return () => document.fonts?.removeEventListener('loadingdone', again);
  }, []);
  return loaded;
}

function element(tag: string, name: string, text = ''): HTMLElement {
  const made = document.createElement(tag);
  made.className = name;
  made.textContent = text;
  return made;
}
