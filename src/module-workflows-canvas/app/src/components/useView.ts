/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type RefObject } from 'react';
import { useReactFlow, useStore, useStoreApi } from '@xyflow/react';
import { setView, type Box } from '../flow/drag';
import { prefersStill } from '../flow/motion';
import { fitZoom, freeArea, intoRoom, intoSight, limits, moved, narrow, opening, openingX, openingY, overlaps, wholeFlow, zoomed } from '../flow/view';

/** Below this size, cards show only their name, but bigger. */
const FAR = 0.6;
/** Prefer large titles over tiny descriptions in a template overview. */
const TEMPLATE_FAR = 0.75;
/** Width of the form beside the flow. */
const FORM = 400;
/** How far the view goes past the last step while something is dragged. */
const END = 64;

export type TemplateView = 'setup' | 'steps' | null;

export interface FlowView {
  /** The first frame is set. */
  isReady: boolean;
  /** Show the whole flow. */
  fit: () => void;
  /** 1 and -1 for the next size, 0 for the normal one. */
  zoom: (direction: 1 | -1 | 0) => void;
  minZoom: number;
  /** Bring a part of the flow into sight. */
  reveal: (box: Box) => void;
  /** After the merchant moved the view: something of the flow stays in sight. */
  settle: () => void;
  /** The middle of what can be seen, in the flow. */
  center: () => { x: number; y: number };
}

/**
 * Moves the view, but only when it has to.
 *
 * @param bounds the whole flow
 * @param content the same bounds without the extra room for path names
 * @param cards where every card is
 * @param start the card on top
 * @param focus what should be in sight: the selected card, or a new one with its "+"
 * @param templateView show a readable start during setup and the whole template in the steps view
 */
export function useView(
  canvas: RefObject<HTMLDivElement>,
  bounds: Box,
  content: Box,
  cards: Record<string, Box>,
  start: Box,
  focus: { key: string; box: Box } | null,
  templateView: TemplateView,
): FlowView {
  const flow = useReactFlow();
  const store = useStoreApi();
  const width = useStore((s) => s.width);
  const height = useStore((s) => s.height);
  const [free, setFree] = useState<ReturnType<typeof freeArea> | null>(null);
  // The list and form open outside the canvas. Measuring after every render forces a second layout of large flows.
  useLayoutEffect(() => {
    const element = canvas.current;
    if (!element?.parentElement || width === 0) {
      return undefined;
    }
    const measure = (): void => {
      const next = freeArea(element);
      setFree((area) => area && area.canvasWidth === next.canvasWidth && area.left === next.left && area.top === next.top && area.right === next.right && area.bottom === next.bottom ? area : next);
    };
    measure();
    const changes = new MutationObserver(measure);
    changes.observe(element.parentElement, { childList: true });
    const editor = element.closest('.wfe-editor');
    if (editor) {
      changes.observe(editor, { attributes: true, attributeFilter: ['class'] });
    }
    return () => changes.disconnect();
  }, [canvas, width, height]);
  const latest = useRef({ bounds, cards });
  latest.current = { bounds, cards };

  const frame = free && narrow(free) ? content : bounds;
  const framed = useRef<{ width: number; bottom: number; x: number } | null>(null);
  const manual = useRef(false);

  /** Where the view is on its way to. */
  const going = useRef({ x: 0, y: 0, zoom: 1, until: 0 });
  const place = useCallback(() => (performance.now() < going.current.until ? going.current : flow.getViewport()), [flow]);
  const go = useCallback(
    (right: number, down: number): void => {
      if (right !== 0 || down !== 0) {
        const { x, y, zoom } = place();
        going.current = { x: x + right, y: y + down, zoom, until: performance.now() + 200 };
        void flow.setViewport({ x: x + right, y: y + down, zoom }, { duration: prefersStill() ? 0 : 200 });
      }
    },
    [flow, place],
  );
  /** Bring a part of the flow into sight. */
  const reveal = useCallback(
    (box: Box): void => {
      if (!canvas.current) {
        return;
      }
      const all = canvas.current.getBoundingClientRect();
      const buttons = [...(canvas.current.closest('.wfe-editor') as HTMLElement).querySelectorAll('.wfe-choice, .wfe-find')].map((b) =>
        moved(b.getBoundingClientRect(), -all.left, -all.top),
      );
      const { x, y, zoom } = place();
      const seen = { left: box.left * zoom + x, right: box.right * zoom + x, top: box.top * zoom + y, bottom: box.bottom * zoom + y };
      const by = intoSight(seen, freeArea(canvas.current), buttons);
      go(by.x, by.y);
    },
    [canvas, go, place],
  );
  // React Flow may still report the full window width before the admin menu takes its space.
  // Follow a resize only while the merchant is still looking at the opening position.
  useEffect(() => {
    if (!free) return;
    // At 820px and below the form can sit below the canvas.
    const form = free.canvasWidth > 820 && free.right === free.canvasWidth ? FORM : 0;
    if (!framed.current || (templateView !== null && !manual.current)) {
      const first = templateView === 'steps' ? wholeFlow(frame, free) : opening(frame, free, start, form);
      framed.current = { width: free.canvasWidth, bottom: free.bottom, x: first.x };
      going.current.until = 0;
      void flow.setViewport(first);
    } else if (!manual.current) {
      const { x, y, zoom } = place();
      const recenter = framed.current.width !== free.canvasWidth && Math.abs(framed.current.x - x) < 1;
      if (recenter) {
        framed.current.x = openingX(frame, free, start, form, zoom);
      }
      // On phones, revealing a step above the form can push the start out of sight.
      const top = free.bottom > framed.current.bottom ? openingY(frame, free, zoom, y) : y;
      go(recenter ? framed.current.x - x : 0, top - y);
      framed.current.width = free.canvasWidth;
      framed.current.bottom = free.bottom;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [free, templateView]);
  // List and form take room, and a new path needs some
  useEffect(() => {
    if (framed.current && free !== null) {
      const { x, zoom } = place();
      go(intoRoom({ left: frame.left * zoom + x, right: frame.right * zoom + x }, free), 0);
    }
  }, [free, frame.left, frame.right, go, place]);
  const settle = useCallback(() => {
    if (!canvas.current) {
      return;
    }
    const { x, y, zoom } = place();
    const area = freeArea(canvas.current);
    const seen = { left: (area.left - x) / zoom, right: (area.right - x) / zoom, top: (area.top - y) / zoom, bottom: (area.bottom - y) / zoom };
    const all = Object.values(latest.current.cards);
    if (!all.some((card) => overlaps(card, seen))) {
      const distance = (c: Box): number => Math.hypot(Math.max(seen.left - c.right, 0, c.left - seen.right), Math.max(seen.top - c.bottom, 0, c.top - seen.bottom));
      reveal(all.reduce((a, b) => (distance(b) < distance(a) ? b : a)));
    }
  }, [canvas, place, reveal]);
  // The steps that were in sight may be gone
  useEffect(() => {
    if (framed.current) {
      settle();
    }
  }, [cards, settle]);
  useEffect(() => {
    if (focus !== null && free !== null) {
      reveal(focus.box);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focus?.key, free]);

  // The flow can't be pushed out of sight
  const far = useRef(false);
  useEffect(() => {
    if (free === null) {
      return undefined;
    }
    let known = 0;
    const update = (zoom: number): void => {
      if (zoom !== known) {
        known = zoom;
        store.getState().setTranslateExtent(limits(bounds, free, { width, height }, zoom));
        const compact = zoom < (templateView === 'steps' ? TEMPLATE_FAR : FAR);
        if (compact !== far.current) {
          far.current = compact;
          canvas.current?.toggleAttribute('data-far', far.current);
        }
      }
    };
    update(store.getState().transform[2]);
    return store.subscribe((s) => update(s.transform[2]));
  }, [canvas, store, bounds, free, width, height, templateView]);

  useEffect(() => {
    setView({
      area: () => {
        const { left, top } = (canvas.current as HTMLElement).getBoundingClientRect();
        return moved(freeArea(canvas.current as HTMLElement), left, top);
      },
      scroll: (dx, dy) => {
        const { x, y, zoom } = flow.getViewport();
        const area = freeArea(canvas.current as HTMLElement);
        const { bounds } = latest.current;
        const step = (delta: number, start: number, end: number, from: number, to: number): number =>
          delta > 0 ? Math.min(delta, Math.max(0, end + END - to)) : Math.max(delta, Math.min(0, start - END - from));
        const right = step(dx, bounds.left * zoom + x, bounds.right * zoom + x, area.left, area.right);
        const down = step(dy, bounds.top * zoom + y, bounds.bottom * zoom + y, area.top, area.bottom);
        if (right !== 0 || down !== 0) {
          void flow.setViewport({ x: x - right, y: y - down, zoom });
        }
      },
      zoom: () => flow.getViewport().zoom,
    });
    return () => setView(null);
  }, [canvas, flow]);

  return {
    isReady: free !== null,
    fit: useCallback(() => {
      if (canvas.current) {
        manual.current = true;
        void flow.setViewport(wholeFlow(latest.current.bounds, freeArea(canvas.current)), { duration: prefersStill() ? 0 : 200 });
      }
    }, [canvas, flow]),
    zoom: useCallback(
      (direction) => {
        if (canvas.current) {
          manual.current = true;
          void flow.setViewport(zoomed(flow.getViewport(), freeArea(canvas.current), direction), { duration: prefersStill() ? 0 : 150 });
        }
      },
      [canvas, flow],
    ),
    minZoom: useMemo(() => Math.min(0.25, free === null ? 0.25 : fitZoom(bounds, free)), [bounds, free]),
    reveal,
    settle: useCallback(() => {
      manual.current = true;
      settle();
    }, [settle]),
    center: useCallback(() => {
      const { x, y, zoom } = flow.getViewport();
      const area = freeArea(canvas.current as HTMLElement);
      return { x: ((area.left + area.right) / 2 - x) / zoom, y: ((area.top + area.bottom) / 2 - y) / zoom };
    }, [canvas, flow]),
  };
}
