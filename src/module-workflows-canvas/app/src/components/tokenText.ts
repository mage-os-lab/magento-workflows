/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { ClipboardEvent } from 'react';
import { t } from '../i18n';
import { formatLabel, parseChip } from '../flow/formats';
import { VALUE } from '../flow/pieces';
import { isUnknown, unknownText } from '../flow/unknown';
import { variableLabel, type Variable } from '../flow/variables';

/**
 * Between the stored text and what a text field shows: chips are elements with
 * the stored piece in data-raw, everything else is plain text. Positions count
 * the letters of the stored text.
 */

export function draw(element: HTMLElement, text: string, variables: readonly Variable[]): void {
  element.replaceChildren();
  let at = 0;
  for (const match of text.matchAll(VALUE)) {
    appendText(element, text.slice(at, match.index));
    const chip = document.createElement('span');
    chip.className = 'wfe-chip';
    chip.contentEditable = 'false';
    chip.dataset.raw = match[0];
    const { path, format, fallback } = parseChip(match[0]) ?? { path: match[1], format: match[2], fallback: '' };
    const variable = variables.find((v) => v.path === path);
    chip.title = isUnknown(path) ? unknownText(path, variables) : t('Click to change how it’s shown');
    chip.classList.toggle('is-missing', isUnknown(path));
    const look = formatLabel(format, variable, variables);
    chip.textContent = [
      variableLabel(path),
      look === '' ? '' : ` · ${look}`,
      fallback === '' ? '' : ` · ${t('or')} “${fallback}”`,
    ].join('');
    element.appendChild(chip);
    at = (match.index ?? 0) + match[0].length;
  }
  appendText(element, text.slice(at));
  // Browsers need something after a chip or a final line break to put the caret on
  const last = element.lastChild;
  if (last instanceof HTMLElement || text.endsWith('\n')) {
    const end = document.createElement('br');
    end.dataset.end = '';
    element.appendChild(end);
  }
}

/** With the End key and the arrows, Chrome puts the caret into a chip, where typing does nothing. */
export function leaveChip(root: HTMLElement, selection: Selection, isGoingBack: boolean): void {
  const node = selection.anchorNode;
  const chip = (node instanceof Element ? node : node?.parentElement)?.closest('.wfe-chip');
  if (chip && root.contains(chip) && selection.isCollapsed) {
    const range = document.createRange();
    range[isGoingBack ? 'setStartBefore' : 'setStartAfter'](chip);
    selection.removeAllRanges();
    selection.addRange(range);
  }
}

/** The value next to the caret, for people without a mouse. */
export function chipNear(root: HTMLElement): HTMLElement | null {
  const selection = window.getSelection();
  const node = selection?.focusNode;
  if (!selection || !node || !root.contains(node)) {
    return null;
  }
  const inText = node instanceof Text;
  const before = inText ? (selection.focusOffset === 0 ? node.previousSibling : null) : node.childNodes[selection.focusOffset - 1];
  const after = inText ? (selection.focusOffset === node.length ? node.nextSibling : null) : node.childNodes[selection.focusOffset];
  return [before, after].find((n): n is HTMLElement => n instanceof HTMLElement && n.dataset.raw !== undefined) ?? null;
}

/** Where the line on the screen begins or ends. A paragraph from start to end can have several. */
export function edgeOfLine(root: HTMLElement, { start, end, from }: { start: number; end: number; from: number }, isForward: boolean): number {
  const pieces: Array<{ at: number; next: number; box: DOMRect; isSpace: boolean }> = [];
  let at = 0;
  for (const child of root.childNodes) {
    const letters = child instanceof Text ? child.data.length : 0;
    for (let i = 0; i < letters; i++) {
      if (at + i >= start && at + i < end) {
        const range = document.createRange();
        range.setStart(child, i);
        range.setEnd(child, i + 1);
        pieces.push({ at: at + i, next: at + i + 1, box: range.getBoundingClientRect(), isSpace: (child as Text).data[i] === ' ' });
      }
    }
    const raw = child instanceof HTMLElement ? (child.dataset.raw?.length ?? 0) : 0;
    if (raw > 0 && at >= start && at < end) {
      pieces.push({ at, next: at + raw, box: (child as HTMLElement).getBoundingClientRect(), isSpace: false });
    }
    at += letters + raw;
  }
  const here = pieces.findIndex((p) => p.next > from);
  const line = pieces[here < 0 ? pieces.length - 1 : here].box;
  const same = pieces.filter(({ box }) => Math.min(box.bottom, line.bottom) - Math.max(box.top, line.top) > 4);
  const last = same[same.length - 1];
  // Behind the space where a line wraps, the caret would be on the next one
  return !isForward ? same[0].at : last.isSpace && last.next < end ? last.at : last.next;
}

function appendText(element: HTMLElement, text: string): void {
  if (text !== '') {
    element.appendChild(document.createTextNode(text));
  }
}

export function read(node: Node): string {
  let text = '';
  node.childNodes.forEach((child, index) => {
    if (child instanceof Text) {
      text += child.data.replace(/\u00a0/g, ' ');
    } else if (child instanceof HTMLElement) {
      if (child.dataset.raw !== undefined) {
        text += child.dataset.raw;
      } else if (child.tagName === 'BR') {
        text += 'end' in child.dataset || child.nextSibling === null ? '' : '\n';
      } else {
        text += (index > 0 ? '\n' : '') + read(child);
      }
    }
  });
  return text;
}

/** Position in the stored text for a spot in the field. */
export function offsetOf(root: HTMLElement, node: Node, offset: number): number {
  const range = document.createRange();
  range.setStart(root, 0);
  range.setEnd(node, offset);
  const before = document.createElement('div');
  before.appendChild(range.cloneContents());
  // A line break in front of the caret counts, even as the last node
  const last = before.lastChild;
  const lineBreak = last instanceof HTMLElement && last.tagName === 'BR' && !('end' in last.dataset) ? 1 : 0;
  return read(before).length + lineBreak;
}

/** @param isShown scrolls there, what browsers only do for their own typing */
export function placeCaret(root: HTMLElement, offset: number, isShown = true): void {
  let left = offset;
  const range = document.createRange();
  range.selectNodeContents(root);
  range.collapse(false);
  for (const child of Array.from(root.childNodes)) {
    const length =
      child instanceof Text ? child.data.length : child instanceof HTMLElement ? (child.dataset.raw?.length ?? 0) : 0;
    if (child instanceof Text && left <= length) {
      range.setStart(child, left);
      range.collapse(true);
      break;
    }
    if (left <= 0) {
      range.setStartBefore(child);
      range.collapse(true);
      break;
    }
    left -= length;
    if (left <= 0) {
      range.setStartAfter(child);
      range.collapse(true);
      // Prefer the text behind the chip, so typing continues there
      if (left === 0 && child.nextSibling instanceof Text) {
        range.setStart(child.nextSibling, 0);
        range.collapse(true);
      }
      break;
    }
  }
  if (isShown) {
    const mark = document.createElement('span');
    mark.textContent = '\u200b'; // or it has no height
    range.insertNode(mark);
    // scrollIntoView() stops too early for something without a width
    for (const around of [root, root.closest('.wfe-panel__body')]) {
      const { top, bottom } = around?.getBoundingClientRect() ?? { top: 0, bottom: Infinity };
      const line = mark.getBoundingClientRect();
      around?.scrollBy(0, Math.max(0, line.bottom + 6 - bottom) - Math.max(0, top + 6 - line.top));
    }
    mark.remove();
    root.normalize();
    placeCaret(root, offset, false);
    return;
  }
  const selection = window.getSelection();
  selection?.removeAllRanges();
  selection?.addRange(range);
}

export function copySelection(event: ClipboardEvent, value: string, { start, end }: { start: number; end: number }): void {
  if (start !== end) {
    event.preventDefault();
    event.clipboardData.setData('text/plain', value.slice(start, end));
  }
}
