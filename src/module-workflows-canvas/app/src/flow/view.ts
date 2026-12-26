/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { Box } from './drag';
import { CARD_W } from './tidy';

/**
 * Where the flow is on the screen. List and form lie over the canvas, so the
 * flow stays where it is when they open. Pure, in pixels of the canvas.
 */

export interface Viewport {
  x: number;
  y: number;
  zoom: number;
}

/** Text on the cards can be read without effort down to this size. */
export const READABLE = 0.9;
/** Space around the flow, */
const MARGIN = 32;
/** and the least there is to the left and right of it. */
const SIDE = 16;
/** This much of the flow always stays in sight. */
const KEEP = 96;
const STOPS = [0.1, 0.25, 0.33, 0.5, 0.67, 0.75, 0.9, 1, 1.1, 1.25, 1.5];
export const MAX_ZOOM = 1.5;

const middle = (from: number, to: number): number => (from + to) / 2;

export const narrow = (free: Box): boolean => free.right - free.left <= 480;

/** The zoom at which the whole flow can be seen. */
export function fitZoom(flow: Box, free: Box, side = MARGIN): number {
  const width = free.right - free.left - 2 * side;
  const height = free.bottom - free.top - 2 * MARGIN;
  return Math.min(1, Math.max(0.01, Math.min(width / (flow.right - flow.left), height / (flow.bottom - flow.top))));
}

/** The whole flow, as small as it takes. */
export function wholeFlow(flow: Box, free: Box): Viewport {
  const zoom = fitZoom(flow, free, narrow(free) ? SIDE : MARGIN);
  return {
    zoom,
    x: centered(flow, free, zoom),
    y: openingY(flow, free, zoom),
  };
}

/**
 * A workflow that was just opened: as much as can be read, with the start on
 * top, and where it can stay when the form opens.
 */
export function opening(flow: Box, free: Box, start: Box, form: number): Viewport {
  const zoom = Math.max(fitZoom(flow, free), READABLE);
  return {
    zoom,
    x: openingX(flow, free, start, form, zoom),
    y: openingY(flow, free, zoom),
  };
}

/** Leave space on both sides of a short flow, even when the form replaces the list. */
export function openingX(flow: Box, free: Box, start: Box, form: number, zoom: number): number {
  const fits = (flow.right - flow.left) * zoom < free.right - free.left - 2 * SIDE;
  const x = fits ? centered(flow, free, zoom) : middle(free.left, free.right) - middle(start.left, start.right) * zoom;
  const besideForm = free.right - form;
  if (!form || besideForm - free.left <= 1.5 * (start.right - start.left) * zoom) {
    return x;
  }
  // Halfway between the two views keeps the cards still while the form opens.
  const balanced = free.left > 0 && fits ? middle(x, centered(flow, { ...free, left: 0, right: besideForm }, zoom)) : x;
  // The start stays visible, and everything else too if it can be
  const least = free.left + SIDE - (fits ? flow.left : start.left) * zoom;
  const beside = besideForm - SIDE - (fits ? flow.right : start.right) * zoom;
  return Math.max(least, Math.min(balanced, beside));
}

const centered = (flow: Box, free: Box, zoom: number): number => middle(free.left, free.right) - middle(flow.left, flow.right) * zoom;

/** Show a short flow in full. When a tall flow is already open, keep the current step in sight. */
export function openingY(flow: Box, free: Box, zoom: number, current?: number): number {
  const spare = free.bottom - free.top - 2 * MARGIN - (flow.bottom - flow.top) * zoom;
  if (spare < 0 && current !== undefined) return current;
  return free.top + MARGIN + Math.max(0, spare) / 3 - flow.top * zoom;
}

/** The next usual size, around the middle of what can be seen. */
export function zoomed({ x, y, zoom }: Viewport, free: Box, direction: 1 | -1 | 0): Viewport {
  const next =
    direction === 0 ? 1 : direction === 1 ? (STOPS.find((s) => s > zoom + 0.01) ?? MAX_ZOOM) : ([...STOPS].reverse().find((s) => s < zoom - 0.01) ?? STOPS[0]);
  const [cx, cy] = [middle(free.left, free.right), middle(free.top, free.bottom)];
  return { zoom: next, x: cx - ((cx - x) * next) / zoom, y: cy - ((cy - y) * next) / zoom };
}

/** How far the view can be moved: [[left, top], [right, bottom]] in the flow. */
export function limits(flow: Box, free: Box, size: { width: number; height: number }, zoom: number): [[number, number], [number, number]] {
  return [
    [flow.left - (free.right - KEEP) / zoom, flow.top - (free.bottom - KEEP) / zoom],
    [flow.right + (size.width - free.left - KEEP) / zoom, flow.bottom + (size.height - free.top - KEEP) / zoom],
  ];
}

export const overlaps = (a: Box, b: Box): boolean => a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top;

/**
 * The closest place where nothing else is, or null.
 *
 * @param rings how far it may be away, in steps of 20 pixels
 */
export function freePlace(at: { x: number; y: number }, { width, height }: { width: number; height: number }, all: Box[], rings = 100): { x: number; y: number } | null {
  const STEP = 20;
  const reach = rings * STEP + 10;
  const taken = all.filter((box) => overlaps(box, { left: at.x - reach, right: at.x + width + reach, top: at.y - reach, bottom: at.y + height + reach }));
  for (let ring = 0; ring < rings; ring++) {
    const side = Array.from({ length: 2 * ring + 1 }, (_, i) => i - ring);
    const places = side
      .flatMap((i) => (Math.abs(i) === ring ? side.map((j) => [i, j]) : [[i, -ring], [i, ring]]))
      .map(([i, j]) => ({ x: at.x + i * STEP, y: at.y + j * STEP }))
      .filter(({ x, y }) => !taken.some((box) => overlaps(box, { left: x - 10, right: x + width + 10, top: y - 10, bottom: y + height + 10 })));
    if (places.length > 0) {
      return places.sort((a, b) => Math.hypot(a.x - at.x, a.y - at.y) - Math.hypot(b.x - at.x, b.y - at.y))[0];
    }
  }
  return null;
}

export const moved = (box: Box, x: number, y: number): Box => ({ left: box.left + x, right: box.right + x, top: box.top + y, bottom: box.bottom + y });

/**
 * The shortest way to get a box into sight and out from under the buttons.
 * Nothing when it's there already.
 */
export function intoSight(box: Box, free: Box, buttons: Box[] = [], margin = 12): { x: number; y: number } {
  const shift = (from: number, to: number, start: number, end: number): number => Math.max(start + margin - from, 0) || Math.min(end - margin - to, 0);
  let x = box.right - box.left > free.right - free.left - 2 * margin ? middle(free.left, free.right) - middle(box.left, box.right) : shift(box.left, box.right, free.left, free.right);
  // Of what doesn't fit, the upper part
  let y = shift(box.top, Math.min(box.bottom, box.top + free.bottom - free.top - 2 * margin), free.top, free.bottom);
  for (const button of buttons) {
    const now = moved(box, x, y);
    if (!overlaps(now, button)) {
      continue;
    }
    const ways = [
      [0, button.top - 8 - now.bottom],
      [button.right + 8 - now.left, 0],
      [0, button.bottom + 8 - now.top],
      [button.left - 8 - now.right, 0],
    ];
    const possible = ways.filter(([dx, dy]) => {
      const then = moved(now, dx, dy);
      return then.left >= free.left && then.right <= free.right && then.top >= free.top && then.bottom <= free.bottom;
    });
    const [dx, dy] = possible.sort((a, b) => Math.abs(a[0] + a[1]) - Math.abs(b[0] + b[1]))[0] ?? [0, 0];
    [x, y] = [x + dx, y + dy];
  }
  return { x, y };
}

/**
 * How far a flow has to move sideways so that nothing of it is hidden, or so
 * that one that is too wide leaves no room beside it.
 */
export function intoRoom(flow: Pick<Box, 'left' | 'right'>, free: Box): number {
  const spare = free.right - free.left - (flow.right - flow.left);
  const margin = spare >= 0 ? Math.min(SIDE, spare / 2) : SIDE;
  const [left, right] = [free.left + margin - flow.left, free.right - margin - flow.right];
  return Math.min(Math.max(left, right), Math.max(Math.min(left, right), 0));
}

/** The part of the canvas that list, form and the bar at the bottom leave free. */
export function freeArea(canvas: HTMLElement): Box & { canvasWidth: number } {
  const all = canvas.getBoundingClientRect();
  const free = { canvasWidth: all.width, left: 0, top: 0, right: all.width, bottom: all.height - (canvas.querySelector<HTMLElement>('.wfe-tools')?.offsetHeight ?? 0) };
  canvas.parentElement?.querySelectorAll(':scope > :is(.wfe-library, .wfe-panel)').forEach((element) => {
    const box = element.getBoundingClientRect();
    if (box.width === 0 || getComputedStyle(element).opacity === '0') {
      return;
    }
    // On a phone the list is a temporary overlay. Pushing the cards into the gap would clip them.
    if (element.classList.contains('wfe-library') && all.width - box.width < CARD_W + 2 * SIDE) {
      return;
    }
    if (box.width > all.width * 0.8) {
      // Below the flow, unless it covers everything
      free.bottom = box.top - all.top > 80 ? free.bottom - box.height : free.bottom;
    } else if (box.left - all.left < 8) {
      free.left = box.right - all.left;
    } else {
      free.right = box.left - all.left;
    }
  });
  return free;
}
