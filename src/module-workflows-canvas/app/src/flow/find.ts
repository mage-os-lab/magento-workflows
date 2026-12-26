/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { MountConfig } from '../types';
import { caseName } from '../edges';
import { describeStep, plain, type Described } from './describe';
import type { Doc } from './doc';
import { findStep } from './flow';

/** Everything a step says: its names, what the card shows, remarks, and what was filled in. */
function wordsOf(id: string, doc: Doc, card: Described, config: MountConfig, notes: string[]): string {
  const step = findStep(doc.graph, id)?.data.step;
  const settings = Object.values(step?.config ?? {}).filter((value): value is string => typeof value === 'string' && !value.startsWith('{"'));
  return [
    card.title,
    card.kind,
    card.full ?? card.text,
    step ? describeStep(step, config).title : '',
    doc.labels[id]?.note ?? '',
    ...(step?.cases ?? []).map((c) => caseName(c.key, c.label)),
    ...notes,
    ...settings.map(plain),
  ]
    .join(' ')
    .toLowerCase();
}

/** Read the document once while Find is open. Each keystroke just filters the text in reading order. */
export function stepFinder(order: string[], doc: Doc, cards: Record<string, Described>, config: MountConfig): (query: string) => string[] {
  const notes = new Map<string, string[]>();
  for (const note of doc.notes) {
    if (note.step !== undefined) {
      const texts = notes.get(note.step) ?? [];
      texts.push(note.text);
      notes.set(note.step, texts);
    }
  }
  const index = order.map((id) => ({ id, words: wordsOf(id, doc, cards[id], config, notes.get(id) ?? []) }));
  return (query) => {
    const typed = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
    return typed.length === 0 ? [] : index.filter(({ words }) => typed.every((word) => words.includes(word))).map(({ id }) => id);
  };
}
