/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

/**
 * What the controllers of a shop answered, one example of everything in it.
 * "*" stands for any name. The stand-ins in page.ts have to answer with these
 * names, and AnswersTest.php holds the controllers to them. So whoever renames
 * something finds out on both sides.
 */
const answers = JSON.parse(readFileSync(fileURLToPath(new URL('./answers.json', import.meta.url)), 'utf8')) as Record<string, unknown>;

const kindOf = (value: unknown): string => (Array.isArray(value) ? 'list' : typeof value);

function compare(value: unknown, real: unknown, path: string): string[] {
  if (value === null || real === null || value === undefined || real === undefined) {
    return [];
  }
  if (kindOf(value) !== kindOf(real)) {
    return [`${path} is a ${kindOf(real)}, not a ${kindOf(value)}`];
  }
  if (Array.isArray(value)) {
    return value.flatMap((entry) => compare(entry, (real as unknown[])[0], `${path}[]`));
  }
  if (typeof value !== 'object') {
    return [];
  }
  const names = real as Record<string, unknown>;
  return Object.entries(value).flatMap(([name, entry]) => (name in names || '*' in names ? compare(entry, names[name] ?? names['*'], `${path}.${name}`) : [`${path}.${name} is unknown`]));
}

/** Fails when a stand-in answers something that no shop would. */
export function mustBeReal(kind: string, answer: unknown): void {
  const wrong = kind in answers ? compare(answer, answers[kind], kind) : [`${kind} is unknown`];
  if (wrong.length > 0) {
    throw new Error(`Not what a shop answers, see answers.json:\n${[...new Set(wrong)].join('\n')}`);
  }
}
