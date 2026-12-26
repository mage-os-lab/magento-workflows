/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { ConfigFieldOption } from './types';

/**
 * Keystroke-to-fetch delay for an options_search field, matching the install
 * form's search widget (250ms) so the two admin surfaces feel the same and a
 * fast typist costs one request instead of one per character.
 */
export const SEARCH_DEBOUNCE_MS = 250;

/** The fetched label for a value, or null when the results do not include it. */
export function labelForValue(
  options: readonly ConfigFieldOption[],
  value: string,
): string | null {
  if (value === '') {
    return null;
  }
  return options.find((o) => o.value === value)?.label ?? null;
}

/**
 * A multiselect's stored value -> the selected values. The runtime reads a
 * COMMA-SEPARATED STRING (AssignWebsites::parseWebsiteIds explodes on "," and
 * trims each piece), so that is the canonical stored shape; an array is
 * tolerated on read only, because a hand-edited definition or an older build
 * may carry one.
 */
export function parseMultiValue(value: unknown): string[] {
  const pieces = Array.isArray(value)
    ? value.map((v) => String(v ?? ''))
    : String(value ?? '').split(',');
  const out: string[] = [];
  for (const piece of pieces) {
    const trimmed = piece.trim();
    if (trimmed !== '' && !out.includes(trimmed)) {
      out.push(trimmed);
    }
  }
  return out;
}

/** Texts with commas or lines between them. A comma inside {{ … }} belongs to the value. */
export function splitTags(value: unknown): string[] {
  const texts = Array.isArray(value) ? value.map(String) : (String(value ?? '').match(/(?:\{\{.*?\}\}|[^,\r\n\t])+/g) ?? []);
  return [...new Set(texts.map((text) => text.trim()).filter((text) => text !== ''))];
}

/**
 * Selected values -> the stored value. Comma-joined with no spaces (the runtime
 * trims anyway, but the canonical form the notice advertises is "1,2"); an
 * empty selection returns '' so writeValue removes the key rather than
 * persisting an empty string.
 */
export function serializeMultiValue(values: readonly string[]): string {
  const seen: string[] = [];
  for (const value of values) {
    const trimmed = String(value ?? '').trim();
    if (trimmed !== '' && !seen.includes(trimmed)) {
      seen.push(trimmed);
    }
  }
  return seen.join(',');
}

/**
 * Chip-add for a multi search select: append one picked value to the stored
 * comma list. serializeMultiValue dedupes, so re-picking an already-selected
 * value is a no-op rather than a duplicate.
 */
export function addToMultiValue(stored: unknown, value: string): string {
  return serializeMultiValue([...parseMultiValue(stored), value]);
}

/** Chip-remove: drop one value from the stored comma list ('' drops the key). */
export function removeFromMultiValue(stored: unknown, value: string): string {
  return serializeMultiValue(parseMultiValue(stored).filter((v) => v !== value));
}
