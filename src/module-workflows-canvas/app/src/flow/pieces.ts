/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

/** {{ trigger.customer_email | default: "Hello" }} in a text: the path and the filters. */
export const VALUE = /\{\{\s*([a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_-]+)*)\s*((?:\|[^}]*)?)\}\}/g;

/**
 * How long the value or line break next to a place in the text is, 0 = plain
 * text. Browsers disagree with themselves about cursors next to those.
 */
export function pieceAt(text: string, at: number, isForward: boolean): number {
  if (text[isForward ? at : at - 1] === '\n') {
    return 1;
  }
  const value = [...text.matchAll(VALUE)].find(({ index = 0, 0: raw }) => (isForward ? index : index + raw.length) === at);
  return value?.[0].length ?? 0;
}

/** The same, with the character next to that place when it's plain text. */
export function stepAt(text: string, at: number, isForward: boolean): number {
  const letters = [...(isForward ? text.slice(at) : text.slice(0, at))];
  return pieceAt(text, at, isForward) || (letters[isForward ? 0 : letters.length - 1]?.length ?? 0);
}

/** Where the text goes on as before, for the cursor after "Undo". */
export function endOfChange(before: string, after: string): number {
  const shorter = Math.min(before.length, after.length);
  let start = 0;
  while (start < shorter && before[start] === after[start]) {
    start += 1;
  }
  let end = 0;
  while (end < shorter - start && before[before.length - 1 - end] === after[after.length - 1 - end]) {
    end += 1;
  }
  return after.length - end;
}
