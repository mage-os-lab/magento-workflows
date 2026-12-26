/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { Graph } from '../types';
import { incomingPoints, outputsOf, parsePoint, pointKey, START, START_POINT, targetAt, type Point } from './flow';

/**
 * Where the keyboard is. The flow is one stop for the Tab key: arrows go from
 * card to card and to the "+" at the end of a path, Enter goes into the form,
 * Escape comes back.
 */

const card = (id: string): HTMLElement | null => document.querySelector(`[data-wf-card="${CSS.escape(id)}"]`);
const end = (key: string): HTMLElement | null => document.querySelector(`.wfe-add[data-wf-point="${CSS.escape(key)}"] > :is(button, .wfe-connect)`);

export function focusCard(id: string): boolean {
  card(id)?.focus({ preventScroll: true });
  return card(id) !== null;
}

/** The card or "+" that has the keyboard: { id } or { point }. */
export function focused(): { id?: string; point?: string } {
  const element = document.activeElement;
  const id = element?.closest<HTMLElement>('[data-wf-card]')?.dataset.wfCard;
  return id !== undefined ? { id } : { point: element?.closest<HTMLElement>('.wfe-add[data-wf-point]')?.dataset.wfPoint };
}

const FIELDS = 'input:not([type=checkbox], [type=radio]), select:not(.is-quiet), textarea, [contenteditable=true], .wfe-pick, .wfe-addrow, .wfe-conditions[aria-busy=true]';

const isEmpty = (field: HTMLElement): boolean => {
  if (field.matches('.wfe-pick')) {
    return field.textContent?.trim() === t('Please choose');
  }
  if (field.matches('.wfe-conditions')) {
    return true; // ConditionsField goes on to its button once it's there
  }
  if (field.matches('.wfe-addrow')) {
    return field.closest('.wfe-conditions')?.querySelector('.wfe-cond__row.is-removable') === null;
  }
  return 'value' in field ? (field as HTMLInputElement).value === '' : (field.textContent ?? '').trim() === '';
};
const isOptional = (field: HTMLElement): boolean => field.closest('.wfe-field')?.querySelector('.wfe-field__label small') != null;

/** Put the cursor into the first field that needs something, or else into the first one. */
export function focusForm(): boolean {
  const fields = [...document.querySelectorAll<HTMLElement>(`.wfe-panel__body :is(${FIELDS})`)].filter((f) => f.offsetParent !== null && !f.matches(':disabled'));
  const field = fields.find((f) => isEmpty(f) && !isOptional(f)) ?? fields[0];
  if (!field) {
    return false;
  }
  field.focus();
  if (field.matches('input') && !isEmpty(field)) {
    (field as HTMLInputElement).select();
  } else if (field.isContentEditable) {
    window.getSelection()?.selectAllChildren(field);
    window.getSelection()?.collapseToEnd();
  }
  return true;
}

/**
 * Where an arrow key leads: up and down along the lines, left and right to what
 * is beside. A card, or the "+" of a point.
 */
export function neighbour(graph: Graph, key: string, from: { id?: string; point?: string }): { id?: string; point?: string } {
  const at = from.point ? parsePoint(from.point) : null;
  if (key === 'ArrowUp') {
    return { id: at?.source ?? (from.id === undefined || from.id === START ? START : (incomingPoints(graph, from.id)[0]?.source ?? from.id)) };
  }
  if (key === 'ArrowDown') {
    const points: Point[] = from.id === undefined ? [] : from.id === START ? [START_POINT] : outputsOf(graph, from.id);
    const first = points.length > 0 ? points[0] : null;
    if (from.id === undefined && !at) {
      return { id: START };
    }
    const target = first ? targetAt(graph, first) : null;
    return target !== null ? { id: target } : first ? { point: pointKey(first) } : from;
  }
  const places = [...document.querySelectorAll<HTMLElement>('[data-wf-card], .wfe-add[data-wf-point]')].map((element) => ({ element, box: element.getBoundingClientRect() }));
  const start = places.find(({ element }) => (from.id !== undefined ? element.dataset.wfCard === from.id : element.dataset.wfPoint === from.point));
  if (!start) {
    return { id: START };
  }
  const middle = ({ left, right }: DOMRect): number => (left + right) / 2;
  const sign = key === 'ArrowRight' ? 1 : -1;
  let best: HTMLElement | null = null;
  let shortest = Infinity;
  for (const { element, box } of places) {
    const along = sign * (middle(box) - middle(start.box));
    // Side by side counts more than close by
    const distance = along + Math.max(box.top - start.box.bottom, 0, start.box.top - box.bottom) * 4;
    if (along > 10 && distance < shortest) {
      shortest = distance;
      best = element;
    }
  }
  return best === null ? from : best.dataset.wfCard !== undefined ? { id: best.dataset.wfCard } : { point: best.dataset.wfPoint };
}

export function focusPlace({ id, point }: { id?: string; point?: string }): void {
  (id !== undefined ? card(id) : end(point ?? ''))?.focus({ preventScroll: true });
}

/** Only one card or "+" can be reached with Tab: the one that had the keyboard last. */
export function keepOneStop(canvas: HTMLElement, id: string): void {
  const stops = [...canvas.querySelectorAll<HTMLElement>('[data-wf-card], .wfe-add > :is(button, .wfe-connect)')];
  const current = stops.find((s) => s === document.activeElement) ?? stops.find((s) => s.dataset.wfCard === id) ?? stops[0];
  for (const stop of stops) {
    const index = stop === current ? 0 : -1;
    if (stop.tabIndex !== index) {
      stop.tabIndex = index;
    }
  }
}
