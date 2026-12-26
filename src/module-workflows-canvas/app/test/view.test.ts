/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { fitZoom, freePlace, intoRoom, intoSight, limits, opening, openingY, READABLE, wholeFlow, zoomed } from '../src/flow/view';

const free = { left: 260, top: 0, right: 1200, bottom: 600 };
const small = { left: -144, top: 0, right: 144, bottom: 300 };
const tall = { left: -700, top: 0, right: 500, bottom: 20000 };

describe('the view', () => {
  it('shows a small flow in full size and a big one as small as needed', () => {
    expect(fitZoom(small, free)).toBe(1);
    const { zoom, y } = wholeFlow(tall, free);
    expect(tall.bottom * zoom + y).toBeLessThan(600);
  });

  it('leaves the same room on both sides', () => {
    const wide = { left: -700, top: 0, right: 700, bottom: 300 };
    const { zoom, x } = wholeFlow(wide, free);
    expect(wide.left * zoom + x).toBeCloseTo(260 + 32);
    expect(wide.right * zoom + x).toBeCloseTo(1200 - 32);
  });

  it('uses the available width on a phone while leaving space beside both paths', () => {
    const branch = { left: -272, top: 0, right: 144, bottom: 610 };
    const phone = { left: 0, top: 0, right: 390, bottom: 684 };
    const { zoom, x, y } = wholeFlow(branch, phone);
    expect(branch.left * zoom + x).toBeCloseTo(16);
    expect(branch.right * zoom + x).toBeCloseTo(374);
    expect(branch.bottom * zoom + y).toBeLessThan(phone.bottom);
  });

  it('opens with text that can be read and the start on top', () => {
    const start = { left: -144, top: 0, right: 144, bottom: 88 };
    const { zoom, x, y } = opening(tall, free, start, 0);
    expect(zoom).toBe(READABLE);
    expect([x, y]).toEqual([730, 32]);
    // Beside the form that will open
    expect(opening(tall, free, start, 400).x + start.right * zoom).toBe(1200 - 400 - 16);
    // There's no room for that
    expect(opening(tall, { ...free, right: 700 }, start, 400).x).toBe(480);
  });

  it('restores a short flow above the fold without jumping to the start of a long one', () => {
    expect(openingY(small, free, 1, -60)).toBe(opening(small, free, small, 0).y);
    expect(openingY(tall, free, 1, -560)).toBe(-560);
    expect(openingY(small, { ...free, bottom: 350 }, 1, -60)).toBe(-60);
    expect(openingY(small, { ...free, bottom: 350 }, 0.9, -60)).toBeGreaterThan(32);
  });

  it('shares space between the list and the form for a single column', () => {
    const full = { ...free, right: 1352 };
    const position = opening(small, full, small, 400);
    expect(position.x).toBe(((260 + 1352) / 2 + (1352 - 400) / 2) / 2);
    expect(opening(small, { ...free, left: 0, right: 390 }, small, 0).x).toBe(195);
  });

  it('zooms in usual steps around the middle of the free part', () => {
    const view = { x: 700, y: 50, zoom: 0.42 };
    const next = zoomed(view, free, 1);
    expect(next.zoom).toBe(0.5);
    expect((730 - next.x) / next.zoom).toBeCloseTo((730 - view.x) / view.zoom);
    expect(zoomed(view, free, -1).zoom).toBe(0.33);
    expect(zoomed(view, free, 0).zoom).toBe(1);
  });

  it('moves a box only as far as needed', () => {
    const at = (left: number, top: number) => ({ left, top, right: left + 288, bottom: top + 88 });
    expect(intoSight(at(300, 100), free)).toEqual({ x: 0, y: 0 });
    expect(intoSight(at(1000, 100), free)).toEqual({ x: -100, y: 0 });
    expect(intoSight(at(100, 560), free)).toEqual({ x: 172, y: -60 });
    // The upper part of what doesn't fit
    expect(intoSight({ left: 300, right: 588, top: 700, bottom: 1700 }, free)).toEqual({ x: 0, y: -688 });
    // Out from under the buttons
    expect(intoSight(at(280, 500), free, [{ left: 276, top: 540, right: 500, bottom: 584 }])).toEqual({ x: 0, y: -56 });
  });

  it('makes room beside a form or the list, but moves nothing without need', () => {
    expect(intoRoom({ left: 300, right: 800 }, free)).toBe(0);
    // A branch and a single action fit on a phone if they share the remaining 14 px.
    expect(intoRoom({ left: -31, right: 345 }, { ...free, left: 0, right: 390 })).toBe(38);
    expect(intoRoom({ left: 100, right: 600 }, free)).toBe(260 + 16 - 100);
    expect(intoRoom({ left: 900, right: 1400 }, free)).toBe(1200 - 16 - 1400);
    // Too wide: any part of it can be looked at, but not what is beside it
    expect(intoRoom({ left: -500, right: 1500 }, free)).toBe(0);
    expect(intoRoom({ left: 600, right: 2600 }, free)).toBe(260 + 16 - 600);
    expect(intoRoom({ left: -1500, right: 500 }, free)).toBe(1200 - 16 - 500);
  });

  it('always keeps a part of the flow in sight', () => {
    const [[left, top], [right, bottom]] = limits(small, free, { width: 1600, height: 600 }, 0.5);
    // At the limits, the edge of the flow is just inside
    expect(small.left * 0.5 - left * 0.5).toBe(1200 - 96);
    expect(small.right * 0.5 - (right * 0.5 - 1600)).toBe(260 + 96);
    expect(small.top * 0.5 - top * 0.5).toBe(600 - 96);
    expect(small.bottom * 0.5 - (bottom * 0.5 - 600)).toBe(96);
  });
});

describe('a free place', () => {
  it('is the closest one', () => {
    const card = { left: 0, right: 280, top: 0, bottom: 80 };
    expect(freePlace({ x: 400, y: 0 }, { width: 200, height: 120 }, [card])).toEqual({ x: 400, y: 0 });
    const place = freePlace({ x: 40, y: 0 }, { width: 200, height: 120 }, [card]);
    expect(place?.y).toBe(100);
    expect(freePlace({ x: 40, y: 0 }, { width: 200, height: 120 }, [card, { left: -900, right: 900, top: 80, bottom: 900 }])?.y).toBeLessThanOrEqual(-130);
    expect(freePlace({ x: 40, y: 0 }, { width: 200, height: 120 }, [card], 3)).toBeNull();
  });
});
