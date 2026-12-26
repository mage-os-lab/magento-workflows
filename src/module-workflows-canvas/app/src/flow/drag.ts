/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import { parsePoint, type Point } from './flow';
import { prefersStill } from './motion';
import { overlaps } from './view';

/**
 * Dragging steps onto the flow, from the list and within the flow. Every "+" is
 * a place to drop and carries data-wf-point. Pointer events instead of HTML5
 * drag and drop: they work on touch screens, and the nearest "+" can pull the
 * step in. What is dragged is only a small picture under the pointer, so
 * nothing in the flow moves before it is dropped.
 *
 * A step lands where it was let go, or nowhere. Places where it can't go are
 * grey, and the picture under the pointer says why.
 */

export interface Box {
  left: number;
  top: number;
  right: number;
  bottom: number;
}

/** What dragging needs to know about the flow. */
export interface View {
  /** The part of the page where the flow can be seen. */
  area: () => Box;
  /** Move the view by pixels, but not past the end of the flow. */
  scroll: (x: number, y: number) => void;
  zoom: () => number;
}

/** Fingers instead of a mouse. */
export const isTouch = (): boolean => matchMedia('(pointer: coarse)').matches;

let view: View | null = null;

export function setView(next: View | null): void {
  view = next;
}

/** Further away from every "+", a step is let go for nothing. Closer together from far away. */
const REACH = 96;
const reach = (): number => REACH * Math.min(1, Math.max(0.6, view?.zoom() ?? 1));
/** A "+" on the edge of a loop counts from both sides of it. */
const ON_IT = 18;
/** A shorter movement is a click. */
const START_AFTER = 5;
/** Touch: how long a card is held until it can be moved. A quicker finger moves the view. */
const HOLD = 350;
const EDGE = 48;
/** How long the pointer has to be at the edge, so that crossing it moves nothing. */
const EDGE_WAIT = 300;
const EDGE_SPEED = 10;

const inside = (box: Box, x: number, y: number): boolean => x > box.left && x < box.right && y > box.top && y < box.bottom;

/** Why a step can't go to a place. Null = it can, '' = it's there already. */
export type WhyNot = (point: Point) => string | null;

export interface Place {
  element: HTMLElement;
  point: Point;
  /** @see WhyNot */
  why: string | null;
}

/** Every "+" with what it says to a step. Those that refuse it are grey, and so is a loop that takes it nowhere. */
export class Places {
  readonly all: Place[];

  private readonly frames: HTMLElement[];

  constructor(whyNot: WhyNot) {
    this.all = [...document.querySelectorAll<HTMLElement>('[data-wf-point]')].map((element) => {
      const point = parsePoint(element.dataset.wfPoint ?? '|');
      return { element, point, why: whyNot(point) };
    });
    this.frames = [...document.querySelectorAll<HTMLElement>('[data-wf-loop]')];
    document.body.classList.add('wfe-places');
    this.all.forEach(({ element, why }) => why !== null && element.classList.add(why === '' ? 'is-lifted' : 'is-refused'));
    for (const frame of this.frames) {
      const own = this.all.filter(({ element }) => element.dataset.wfIn === frame.dataset.wfLoop);
      const reasons = new Set(own.map(({ why }) => why));
      const [reason] = reasons;
      if (reasons.size === 1 && reason) {
        frame.dataset.refuses = reason;
        own.forEach(({ element }) => element.classList.add('is-gone'));
      }
    }
  }

  /**
   * The closest "+", also when it refuses the step. Inside a loop only one of
   * that loop, and outside only one outside, so nothing lands beyond an edge
   * the pointer hasn't crossed.
   */
  at(x: number, y: number, area?: Box, limit = reach()): Place | null {
    const frame = this.frames.find((element) => inside(element.getBoundingClientRect(), x, y));
    if (frame?.dataset.refuses) {
      return this.all.find(({ element }) => element.dataset.wfIn === frame.dataset.wfLoop) ?? null;
    }
    let best: Place | null = null;
    let distance = limit;
    for (const place of this.all) {
      const box = place.element.getBoundingClientRect();
      const [dx, dy] = [(box.left + box.right) / 2 - x, (box.top + box.bottom) / 2 - y];
      // A step is wide, so sideways it counts less
      const d = Math.hypot(dx * 0.8, dy);
      const isHere = (place.element.dataset.wfIn ?? '') === (frame?.dataset.wfLoop ?? '');
      if (d < distance && (isHere || Math.hypot(dx, dy) < ON_IT) && (!area || overlaps(box, area))) {
        best = place;
        distance = d;
      }
    }
    return best;
  }

  clear(): void {
    markPoint(null);
    document.body.classList.remove('wfe-places');
    this.all.forEach(({ element }) => element.classList.remove('is-lifted', 'is-refused', 'is-gone'));
    this.frames.forEach((frame) => delete frame.dataset.refuses);
  }
}

let marked: HTMLElement | null = null;
let whenDragged: (() => void) | null = null;

/** Ends what else uses the places as soon as something is dragged. */
export function onDrag(run: (() => void) | null): void {
  whenDragged = run;
}

/** Show where the step would land. Plain DOM, so dragging never re-renders. */
export function markPoint(element: HTMLElement | null): void {
  if (marked !== element) {
    marked?.classList.remove('is-near');
    element?.classList.add('is-near');
    marked = element;
  }
}

interface Following {
  /** After every movement, also when only the view moved. */
  move: (x: number, y: number) => void;
  /** Released, or cancelled with Escape. */
  end: (done: boolean, x: number, y: number) => void;
}

/** Follow the pointer until it is released. At the edges the view moves along. */
export function followPointer(start: { clientX: number; clientY: number }, { move, end }: Following, moved = false): void {
  let [x, y] = [start.clientX, start.clientY];
  let atEdge = 0;
  let timer = 0;
  const frame = (time: number): void => {
    timer = requestAnimationFrame(frame);
    const box = view?.area();
    const pull = (at: number, from: number, to: number): number => (at < from + EDGE ? at - from - EDGE : at > to - EDGE ? at - to + EDGE : 0) / EDGE;
    const [dx, dy] = box && inside(box, x, y) ? [pull(x, box.left, box.right), pull(y, box.top, box.bottom)] : [0, 0];
    if (dx === 0 && dy === 0) {
      atEdge = 0;
      return;
    }
    atEdge = atEdge || time;
    if (time - atEdge > EDGE_WAIT) {
      view?.scroll(dx * EDGE_SPEED, dy * EDGE_SPEED);
      move(x, y);
    }
  };
  const onMove = (e: PointerEvent): void => {
    [x, y] = [e.clientX, e.clientY];
    moved = moved || Math.hypot(x - start.clientX, y - start.clientY) >= START_AFTER;
    if (moved) {
      move(x, y);
    }
  };
  const stop = (done: boolean): void => {
    cancelAnimationFrame(timer);
    window.removeEventListener('pointermove', onMove);
    window.removeEventListener('pointerup', onUp);
    window.removeEventListener('pointercancel', onCancel);
    window.removeEventListener('blur', onCancel);
    window.removeEventListener('keydown', onKey, true);
    window.removeEventListener('touchmove', hold, true);
    end(done, x, y);
  };
  const onUp = (e: PointerEvent): void => {
    [x, y] = [e.clientX, e.clientY];
    if (moved) {
      swallowClick(e.pointerType !== 'mouse');
    }
    stop(true);
  };
  const onCancel = (): void => stop(false);
  const onKey = (e: KeyboardEvent): void => {
    e.stopPropagation();
    e.preventDefault();
    if (e.key === 'Escape') {
      window.addEventListener('pointerup', (up) => swallowClick(up.pointerType !== 'mouse'), { once: true });
      stop(false);
    }
  };
  // A finger that drags must not move the view, too
  const hold = (e: Event): void => {
    e.stopPropagation();
    e.preventDefault();
  };
  window.addEventListener('pointermove', onMove);
  window.addEventListener('pointerup', onUp);
  window.addEventListener('pointercancel', onCancel);
  window.addEventListener('blur', onCancel);
  window.addEventListener('keydown', onKey, true);
  window.addEventListener('touchmove', hold, { capture: true, passive: false });
  timer = requestAnimationFrame(frame);
}

/** The click that follows a drag must not select or add anything. On touch screens it comes a moment later. */
export function swallowClick(touch: boolean): void {
  const swallow = (event: Event): void => {
    event.stopPropagation();
    event.preventDefault();
  };
  window.addEventListener('click', swallow, { capture: true, once: true });
  setTimeout(() => window.removeEventListener('click', swallow, { capture: true }), touch ? 60 : 0);
}

export interface DragOptions {
  /** What is shown under the pointer. */
  picture: () => HTMLElement;
  whyNot: WhyNot;
  /** Parts of the page that show where it came from. */
  lifted?: () => HTMLElement[];
  onDrop: (point: Point) => void;
  /** Touch: the card was held and let go without moving it. */
  onHold?: (x: number, y: number) => void;
}

/** Call on pointerdown. A press without movement stays a click. */
export function startDrag(event: React.PointerEvent<HTMLElement>, options: DragOptions): void {
  if (event.button !== 0 || !event.isPrimary) {
    return;
  }
  const source = event.currentTarget;
  const from = { x: event.clientX, y: event.clientY };
  const touch = event.pointerType === 'touch';
  let timer = 0;
  const stopWaiting = (): void => {
    clearTimeout(timer);
    window.removeEventListener('pointermove', wait);
    window.removeEventListener('pointerup', stopWaiting);
    window.removeEventListener('pointercancel', stopWaiting);
    window.removeEventListener('pointerdown', stopWaiting, true);
  };
  const pickUp = (x: number, y: number): void => {
    stopWaiting();
    drag(source, { x, y }, touch ? from : null, options);
  };
  const wait = (e: PointerEvent): void => {
    const [dx, dy] = [Math.abs(e.clientX - from.x), Math.abs(e.clientY - from.y)];
    if (Math.hypot(dx, dy) >= START_AFTER) {
      // A finger that moves at once moves the view, or scrolls the list
      if (touch && (options.onHold || dy >= dx)) {
        stopWaiting();
      } else {
        pickUp(e.clientX, e.clientY);
      }
    }
  };
  window.addEventListener('pointermove', wait);
  window.addEventListener('pointerup', stopWaiting);
  window.addEventListener('pointercancel', stopWaiting);
  // A second finger zooms
  window.addEventListener('pointerdown', stopWaiting, true);
  if (touch) {
    timer = window.setTimeout(() => pickUp(from.x, from.y), HOLD);
  }
}

function drag(source: HTMLElement, start: { x: number; y: number }, held: { x: number; y: number } | null, options: DragOptions): void {
  whenDragged?.();
  const ghost = document.createElement('div');
  ghost.className = held ? 'wfe wfe-ghost is-touch' : 'wfe wfe-ghost';
  ghost.setAttribute('aria-hidden', 'true');
  ghost.append(options.picture());
  const note = document.createElement('small');
  ghost.append(note);
  document.body.append(ghost);
  const lifted = options.lifted?.() ?? [];
  lifted.forEach((element) => element.classList.add('is-lifted'));
  document.body.classList.add('wfe-dragging');
  const places = new Places(options.whyNot);
  const home = source.getBoundingClientRect();
  const { offsetLeft: gapX, offsetTop: gapY } = ghost;
  /** Next to the pointer, but never cut off. */
  const beside = (x: number, y: number): string =>
    `translate(${Math.round(Math.min(x, window.innerWidth - ghost.offsetWidth - gapX - 4))}px, ${Math.round(Math.min(y, window.innerHeight - ghost.offsetHeight - gapY - 4))}px)`;

  const find = (x: number, y: number): Place | null => {
    const area = view?.area();
    return area && !inside(area, x, y) ? null : places.at(x, y, area);
  };
  let moved = false;
  const move = (x: number, y: number): void => {
    moved = moved || held === null || Math.hypot(x - held.x, y - held.y) >= START_AFTER;
    const place = moved ? find(x, y) : null;
    const lands = place?.why === null;
    markPoint(lands ? place.element : null);
    ghost.classList.toggle('is-landing', lands);
    ghost.classList.toggle('is-refused', Boolean(place?.why));
    note.textContent = !moved || lands ? '' : place?.why || t('Let go here to cancel');
    ghost.style.transform = beside(x, y);
  };
  move(start.x, start.y);
  if (held) {
    navigator.vibrate?.(10);
  }
  followPointer({ clientX: start.x, clientY: start.y }, {
    move,
    end: (done, x, y) => {
      const place = done && moved ? find(x, y) : null;
      places.clear();
      note.remove();
      document.body.classList.remove('wfe-dragging');
      const clear = (): void => {
        ghost.remove();
        lifted.forEach((element) => element.classList.remove('is-lifted'));
      };
      if (place?.why === null) {
        clear();
        options.onDrop(place.point);
      } else if (prefersStill()) {
        clear();
      } else {
        // Back to where it came from
        ghost.animate([{ transform: beside(x, y) }, { opacity: 0.6, transform: beside(home.left - gapX, home.top - gapY) }], { duration: 220, easing: 'ease-out' }).onfinish = clear;
      }
      if (done && !moved && held) {
        options.onHold?.(x, y);
      }
    },
  }, true);
}
