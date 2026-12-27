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
function wordsOf(id: string, doc: Doc, card: Described, config: MountConfig): string {
  const step = findStep(doc.graph, id)?.data.step;
  const settings = Object.values(step?.config ?? {}).filter((value): value is string => typeof value === 'string' && !value.startsWith('{"'));
  return [
    card.title,
    card.kind,
    card.full ?? card.text,
    step ? describeStep(step, config).title : '',
    doc.labels[id]?.note ?? '',
    ...(step?.cases ?? []).map((c) => caseName(c.key, c.label)),
    ...doc.notes.filter((note) => note.step === id).map((note) => note.text),
    ...settings.map(plain),
  ]
    .join(' ')
    .toLowerCase();
}

/** Steps that contain every word, from top to bottom. */
export function findSteps(query: string, order: string[], doc: Doc, cards: Record<string, Described>, config: MountConfig): string[] {
  const typed = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
  return typed.length === 0
    ? []
    : order.filter((id) => {
        const words = wordsOf(id, doc, cards[id], config);
        return typed.every((word) => words.includes(word));
      });
}
