/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef } from 'react';
import { focusCard, focused, focusPlace, neighbour } from '../flow/focus';
import { findStep, parseClip, parsePoint, pointKey, primaryHandle, START, START_POINT, type Clip, type Point } from '../flow/flow';
import type { Graph } from '../types';

export interface KeyActions {
  graph: Graph;
  selected: string[];
  /** Nothing can be changed. */
  locked: boolean;
  /** The form of a step is open. */
  form: boolean;
  select: (ids: string[], open: boolean) => void;
  close: () => void;
  edit: (id: string) => void;
  add: (point: Point) => void;
  move: (ids: string[], direction: 1 | -1) => void;
  remove: (ids: string[]) => void;
  duplicate: (ids: string[]) => void;
  copy: (ids: string[]) => Clip | null;
  cut: (ids: string[]) => Clip | null;
  /** @param point null = behind the selected step */
  paste: (clip: Clip, point: Point | null) => void;
  stored: () => Clip | null;
  undo: () => void;
  redo: () => void;
  save: () => void;
  find: () => void;
  help: () => void;
}

type Place = 'menu' | 'form' | 'text' | 'flow' | 'editor' | 'page';

function placeOf(target: EventTarget | null): Place {
  const element = target instanceof Element ? target : null;
  if (element === null || element === document.body) {
    return 'flow';
  }
  if (element.closest('.wfe-popover, dialog')) {
    return 'menu';
  }
  if (element.closest('.wfe-panel')) {
    return 'form';
  }
  if (element.closest('input, textarea, select, [contenteditable="true"]')) {
    return 'text';
  }
  return element.closest('.wfe-canvas') ? 'flow' : element.closest('.wfe') ? 'editor' : 'page';
}

const isText = (target: EventTarget | null): boolean => target instanceof Element && target.closest('input, textarea, select, [contenteditable="true"]') !== null;

/** Shortcuts of the editor, see Shortcuts.tsx for the list. */
export function useKeyboard(actions: KeyActions): void {
  const latest = useRef(actions);
  latest.current = actions;
  useEffect(() => {
    // The field takes back what was typed in it, the editor everything else
    let typed = false;
    const onFocus = (): void => {
      typed = false;
    };
    const onInput = (e: Event): void => {
      // Texts with values are drawn again and again, their browser history is worth nothing
      typed = !(e.target instanceof HTMLElement && e.target.isContentEditable);
    };
    const steps = (): string[] => latest.current.selected.filter((s) => s !== START);
    const onArrow = (e: KeyboardEvent): void => {
      const { graph, selected, form, select, move, locked } = latest.current;
      e.preventDefault();
      if (e.altKey) {
        if (!locked && steps().length > 0 && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
          move(steps(), e.key === 'ArrowDown' ? 1 : -1);
        }
        return;
      }
      const now = focused();
      const last = selected[selected.length - 1];
      const next = neighbour(graph, e.key, now.id === undefined && now.point === undefined && last !== undefined ? { id: last } : now);
      if (next.id !== undefined) {
        select(e.shiftKey && next.id !== START ? [...steps().filter((s) => s !== next.id), next.id] : [next.id], form && !e.shiftKey);
      }
      focusPlace(next);
    };
    const onFlowKey = (e: KeyboardEvent): void => {
      const { graph, selected, locked, add, edit, select, remove } = latest.current;
      const { id, point } = focused();
      if (e.key.startsWith('Arrow')) {
        onArrow(e);
      } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'a') {
        e.preventDefault();
        select(graph.nodes.map((n) => n.id), false);
      } else if (e.key === 'Enter' && id !== undefined) {
        e.preventDefault();
        edit(id);
      } else if (locked) {
        return;
      } else if (e.key === '+') {
        const from = id ?? selected[selected.length - 1];
        const step = from === undefined || from === START ? undefined : findStep(graph, from)?.data.step;
        const handle = step ? primaryHandle(step) : null;
        const place = point !== undefined ? parsePoint(point) : from === START ? START_POINT : handle === null ? null : { source: from as string, handle };
        if (place !== null) {
          e.preventDefault();
          add(place);
        }
      } else if ((e.key === 'Delete' || e.key === 'Backspace') && steps().length > 0) {
        e.preventDefault();
        remove(steps());
      }
    };
    const onKey = (e: KeyboardEvent): void => {
      const { locked, form, selected, close, undo, redo, duplicate, save, find, help } = latest.current;
      const command = e.ctrlKey || e.metaKey;
      const key = e.key.toLowerCase();
      const place = placeOf(e.target);
      if (command && key === 's') {
        e.preventDefault();
        save();
      } else if (e.defaultPrevented || place === 'menu' || place === 'page') {
        return;
      } else if (command && key === 'f' && !e.shiftKey && !e.altKey) {
        e.preventDefault();
        find();
      } else if (e.key === 'Escape') {
        const last = selected[selected.length - 1] ?? START;
        if (place === 'form' && form) {
          focusCard(last);
        } else {
          close();
          focusCard(focused().id ?? last);
        }
      } else if (isText(e.target) && !(command && (key === 'z' || key === 'y') && !typed)) {
        return;
      } else if (e.key === '?') {
        e.preventDefault();
        help();
      } else if (command && (key === 'z' || key === 'y')) {
        if (!locked) {
          e.preventDefault();
          (key === 'y' || e.shiftKey ? redo : undo)();
        }
      } else if (place !== 'form' && command && key === 'd' && steps().length > 0 && !locked) {
        e.preventDefault();
        duplicate(steps());
      } else if (place === 'flow' || (place === 'editor' && command && key === 'a')) {
        onFlowKey(e);
      }
    };
    // The search of the admin listens for this key, too
    const onQuestion = (e: KeyboardEvent): void => {
      const place = placeOf(e.target);
      if (e.key === '?' && !isText(e.target) && place !== 'page') {
        e.stopImmediatePropagation();
        if (place !== 'menu') {
          onKey(e);
        }
      }
    };
    // Firefox sends these events to where text was selected last, wherever the keyboard is by now
    const inFlow = (): boolean => {
      const at = document.activeElement;
      return ['flow', 'editor'].includes(placeOf(at)) && !isText(at) && (window.getSelection()?.isCollapsed ?? true);
    };
    const onCopy = (e: ClipboardEvent): void => {
      if (!inFlow() || steps().length === 0) {
        return;
      }
      const clip = e.type === 'cut' ? latest.current.cut(steps()) : latest.current.copy(steps());
      if (clip) {
        e.preventDefault();
        e.clipboardData?.setData('text/plain', JSON.stringify(clip));
      }
    };
    const onPaste = (e: ClipboardEvent): void => {
      if (!inFlow()) {
        return;
      }
      const text = e.clipboardData?.getData('text/plain') ?? '';
      const clip = parseClip(text) ?? (text === '' ? latest.current.stored() : null);
      if (clip) {
        e.preventDefault();
        const { point } = focused();
        latest.current.paste(clip, point === undefined ? null : parsePoint(point));
      }
    };
    window.addEventListener('focusin', onFocus);
    window.addEventListener('input', onInput, true);
    window.addEventListener('keydown', onQuestion, true);
    window.addEventListener('keydown', onKey);
    document.addEventListener('copy', onCopy);
    document.addEventListener('cut', onCopy);
    document.addEventListener('paste', onPaste);
    return () => {
      window.removeEventListener('focusin', onFocus);
      window.removeEventListener('input', onInput, true);
      window.removeEventListener('keydown', onQuestion, true);
      window.removeEventListener('keydown', onKey);
      document.removeEventListener('copy', onCopy);
      document.removeEventListener('cut', onCopy);
      document.removeEventListener('paste', onPaste);
    };
  }, []);
}

/** The element of a "+", for the menu that opens there. */
export const pointElement = (point: Point): HTMLElement | null => document.querySelector<HTMLElement>(`[data-wf-point="${CSS.escape(pointKey(point))}"]`);
