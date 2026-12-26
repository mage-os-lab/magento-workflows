/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, useState, type RefObject } from 'react';
import { isTouch, markPoint, onDrag, Places, type Place, type WhyNot } from '../flow/drag';
import type { Point } from '../flow/flow';

/** Something new that could go to several places. The merchant says which one. */
export interface Choice {
  /** "Where should “Send Email” go?" */
  title: string;
  whyNot: WhyNot;
  /** The most likely place. */
  first: Point;
  run: (point: Point) => void;
}

/** How far from a "+" a click still means it. */
const NEAR = 28;
const NEAR_FINGER = 48;

const isSame = (a: Point, b: Point): boolean => a.source === b.source && a.handle === b.handle;
const PRESSES = ['pointerdown', 'mousedown', 'touchstart'] as const;

const middle = ({ element }: Place): { x: number; y: number } => {
  const { left, right, top, bottom } = element.getBoundingClientRect();
  return { x: (left + right) / 2, y: (top + bottom) / 2 };
};

/** The closest place in the direction of an arrow key. Straight ahead counts more than close by. */
function next(places: Place[], from: Place, key: string): Place {
  const start = middle(from);
  const [isAcross, sign] = [key === 'ArrowLeft' || key === 'ArrowRight', key === 'ArrowRight' || key === 'ArrowDown' ? 1 : -1];
  const distance = (place: Place): number => {
    const { x, y } = middle(place);
    const [along, beside] = isAcross ? [sign * (x - start.x), y - start.y] : [sign * (y - start.y), x - start.x];
    return along > 4 ? along + Math.abs(beside) * 2 : Infinity;
  };
  const best = places.reduce((a, b) => (distance(b) < distance(a) ? b : a), from);
  return distance(best) === Infinity ? from : best;
}

/**
 * Lights up the places until one is chosen: with a click, or with the arrow
 * keys and Enter. Escape, or a click on a card, ends it.
 *
 * @param reveal brings a place into sight
 * @return the place that would be taken now, and why the last click did nothing
 */
export function usePlaceChoice(canvas: RefObject<HTMLElement>, choice: Choice | null, reveal: (point: Point) => void, end: () => void): { point: Point | null; why: string } {
  const [current, setCurrent] = useState<{ point: Point | null; why: string }>({ point: null, why: '' });
  const latest = useRef({ reveal, end });
  latest.current = { reveal, end };
  useEffect(() => {
    if (choice === null) {
      return undefined;
    }
    const places = new Places(choice.whyNot);
    const free = places.all.filter(({ why }) => why === null);
    let now = free.find(({ point }) => isSame(point, choice.first)) ?? free[0];
    if (now === undefined) {
      latest.current.end();
      return undefined;
    }
    const show = (place: Place): void => {
      now = place;
      markPoint(place.element);
      setCurrent({ point: place.point, why: '' });
    };
    show(now);
    latest.current.reveal(now.point);
    const under = ({ clientX, clientY }: { clientX: number; clientY: number }): Place | null => places.at(clientX, clientY, undefined, isTouch() ? NEAR_FINGER : NEAR);
    const isOnCard = (e: Event): boolean => (e.target as Element).closest('[data-wf-card]') !== null;
    const onKey = (e: KeyboardEvent): void => {
      if ((e.target as Element).closest?.('.wfe-popover, dialog, .wfe-choice') && e.key !== 'Escape') {
        return;
      }
      if (e.key.startsWith('Arrow')) {
        show(next(free, now, e.key));
        latest.current.reveal(now.point);
      } else if (e.key === 'Enter') {
        if (!e.repeat) {
          choice.run(now.point);
        }
      } else if (e.key === 'Escape') {
        latest.current.end();
      } else {
        return;
      }
      e.stopPropagation();
      e.preventDefault();
    };
    const onHover = (e: PointerEvent): void => {
      const place = e.pointerType === 'mouse' ? under(e) : null;
      if (place !== null && place.why === null && place !== now) {
        show(place);
      }
    };
    // Nothing else reacts to it, unless a card is meant
    const onPress = (e: Event): void => {
      const point = 'touches' in e ? (e as TouchEvent).touches[0] : (e as MouseEvent);
      if (under(point) !== null) {
        e.stopPropagation();
      } else if (isOnCard(e)) {
        latest.current.end();
      }
    };
    const onClick = (e: MouseEvent): void => {
      if ((e.target as Element).closest('.wfe-tools, .wfe-choice, .wfe-find')) {
        return;
      }
      e.stopPropagation();
      const place = under(e);
      if (place?.why === null) {
        choice.run(place.point);
      } else if (place?.why) {
        setCurrent((c) => ({ ...c, why: place.why as string }));
      }
    };
    const element = canvas.current as HTMLElement;
    window.addEventListener('keydown', onKey, true);
    element.addEventListener('pointermove', onHover);
    // Pressing a "+" would start to draw a line from there
    PRESSES.forEach((type) => element.addEventListener(type, onPress, true));
    element.addEventListener('click', onClick, true);
    onDrag(() => latest.current.end());
    return () => {
      window.removeEventListener('keydown', onKey, true);
      element.removeEventListener('pointermove', onHover);
      PRESSES.forEach((type) => element.removeEventListener(type, onPress, true));
      element.removeEventListener('click', onClick, true);
      onDrag(null);
      places.clear();
      setCurrent({ point: null, why: '' });
    };
  }, [canvas, choice]);
  return current;
}
