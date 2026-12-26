/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { t } from '../i18n';
import { linkText, usualFormat, writeChip } from '../flow/formats';
import { endOfChange, pieceAt, stepAt, VALUE } from '../flow/pieces';
import { pathsIn } from '../flow/references';
import { isUnknown } from '../flow/unknown';
import { variableLabel, type Variable } from '../flow/variables';
import { ChipMenu } from './ChipMenu';
import { labelled } from './FormState';
import { Icon } from './icons';
import { SearchMenu, type MenuGroup } from './Menu';
import { chipNear, copySelection, draw, edgeOfLine, leaveChip, offsetOf, placeCaret, read } from './tokenText';

/**
 * A text field that shows {{ trigger.customer_email }} as a chip reading
 * "Customer email". What is stored stays the plain text the engine resolves.
 *
 * Typing changes the DOM and is read back. Everything else (chips, pasting,
 * line breaks, and whatever happens right next to those) is done on the stored
 * text, then drawn again with the caret put back. That avoids the browsers'
 * different ideas of editable content.
 */
export function TokenInput({
  value,
  variables,
  multiline = false,
  forPeople = false,
  labelledBy,
  placeholder,
  readOnly = false,
  onChange,
}: {
  value: string;
  variables: Variable[];
  multiline?: boolean;
  /** An email or a comment: a new date or price gets a format people read. */
  forPeople?: boolean;
  labelledBy: string;
  placeholder?: string;
  readOnly?: boolean;
  onChange: (value: string) => void;
}): JSX.Element {
  const field = useRef<HTMLDivElement>(null);
  const shown = useRef<string | null>(null);
  const drawnNames = useRef('');
  const caret = useRef<{ start: number; end: number }>({ start: value.length, end: value.length });
  const isGoingBack = useRef(false);
  const isPointing = useRef(false);
  const [menu, setMenu] = useState<HTMLElement | null>(null);
  /** The value whose format is being changed: where it starts in the text */
  const [open, setOpen] = useState<{ start: number; x: number; y: number; height: number; byKey: boolean } | null>(null);
  const names = [...variables.map((v) => variableLabel(v.path)), ...pathsIn(value).filter(isUnknown)].join('|');

  // Draw when the text changed from outside (undo, another step) or names arrived
  useLayoutEffect(() => {
    const element = field.current as HTMLDivElement;
    const focused = document.activeElement === element;
    const isOther = shown.current !== value;
    if (isOther || !focused || drawnNames.current !== names) {
      const place = isOther ? endOfChange(shown.current ?? value, value) : caret.current.start;
      draw(element, value, variables);
      shown.current = value;
      drawnNames.current = names;
      if (focused) {
        placeCaret(element, place);
      }
    }
  }, [value, names]);

  const remember = useCallback((): void => {
    const element = field.current;
    const selection = window.getSelection();
    if (element && selection && selection.rangeCount > 0) {
      leaveChip(element, selection, isGoingBack.current);
      const range = selection.getRangeAt(0);
      if (element.contains(range.startContainer) && element.contains(range.endContainer)) {
        caret.current = {
          start: offsetOf(element, range.startContainer, range.startOffset),
          end: offsetOf(element, range.endContainer, range.endOffset),
        };
      } else if (document.activeElement === element && !element.contains(selection.anchorNode)) {
        // Chrome leaves the field with the arrow down from a last line that starts with a value
        placeCaret(element, isGoingBack.current ? 0 : (shown.current ?? '').length);
      }
    }
  }, []);

  /** Puts a text where the cursor is, instead of what is selected or the given part. */
  const insert = (text: string, { start, end } = caret.current): void => {
    const element = field.current as HTMLDivElement;
    const before = shown.current ?? value;
    const clean = multiline ? text : text.replace(/\s*\n\s*/g, ' ');
    const next = before.slice(0, start) + clean + before.slice(end);
    draw(element, next, variables);
    shown.current = next;
    const position = start + clean.length;
    // Coming back from a menu, the field asks where the cursor was
    caret.current = { start: position, end: position };
    element.focus();
    placeCaret(element, position);
    onChange(next);
    if (text !== '') {
      offerValues(next);
    }
  };
  /** Two braces open the list of values. */
  const offerValues = (text: string): void => {
    if (text.slice(0, caret.current.start).endsWith('{{')) {
      typed.current = 2;
      setMenu(field.current);
    }
  };

  /**
   * What browsers get wrong next to values and line breaks, and with a value
   * selected. In plain text they know best: false = left to them.
   *
   * @param typed '' = delete what is in front of the cursor, or behind it
   */
  const edit = (typed: string, isForward = false): boolean => {
    remember();
    const { start, end } = caret.current;
    const text = shown.current ?? value;
    const isNext = picked.current === start && start === end && /^[\p{L}\p{N}(]$/u.test(typed);
    picked.current = null;
    if (start === end && pieceAt(text, start, false) + pieceAt(text, start, true) === 0) {
      return false;
    }
    const length = typed === '' && start === end ? stepAt(text, start, isForward) : 0;
    setOpen(null);
    insert(isNext ? ` ${typed}` : typed, { start: isForward ? start : start - length, end: isForward ? end + length : end });
    return true;
  };
  /** Keyboards on the screen don't say which key it was. */
  const beforeInput = (e: InputEvent): void => {
    const isDelete = e.inputType.startsWith('delete');
    const typed = isDelete ? '' : e.inputType === 'insertText' ? e.data : null;
    // The editor takes back what was typed
    if (e.inputType.startsWith('history') || (!e.isComposing && typed !== null && edit(typed, e.inputType.endsWith('Forward')))) {
      e.preventDefault();
    }
  };
  const latest = useRef(beforeInput);
  latest.current = beforeInput;
  useEffect(() => {
    // React only knows an older event of this name
    const element = field.current as HTMLDivElement;
    const listen = (e: InputEvent): void => latest.current(e);
    element.addEventListener('beforeinput', listen);
    return () => element.removeEventListener('beforeinput', listen);
  }, []);

  const chipAt = (start: number): string | null => {
    const match = new RegExp(VALUE.source, 'y');
    match.lastIndex = start;
    return match.exec(value)?.[0] ?? null;
  };
  const change = (start: number, raw: string): void => {
    const next = value.slice(0, start) + raw + value.slice(start + (chipAt(start)?.length ?? 0));
    draw(field.current as HTMLDivElement, next, variables);
    shown.current = next;
    // Whoever changed it goes on behind it
    caret.current = { start: start + raw.length, end: start + raw.length };
    onChange(next);
  };
  const openChip = (chip: HTMLElement, byKey = false): void => {
    const box = chip.getBoundingClientRect();
    setMenu(null);
    setOpen({ start: offsetOf(field.current as HTMLDivElement, chip.parentNode as Node, [...(chip.parentNode as Node).childNodes].indexOf(chip)), x: box.left, y: box.bottom, height: box.height, byKey });
  };
  const chip = open === null ? null : chipAt(open.start);

  const typed = useRef(0);
  /** Behind a value that was just picked. A word that follows gets a space. */
  const picked = useRef<number | null>(null);
  const pick = (path: string): void => {
    const variable = variables.find((v) => v.path === path);
    const format = forPeople && variable ? usualFormat(variable, variables, multiline) : '';
    const { start, end } = caret.current;
    const text = shown.current ?? value;
    const [before, after] = [text.slice(0, start - typed.current), text.slice(end)];
    // Nobody wants "Order000000012was"
    const spaces = [/[\p{L}\p{N}.,:;!?)}]$/u.test(before), /^[\p{L}\p{N}{]/u.test(after)].map((isGlued) => (forPeople && isGlued ? ' ' : ''));
    insert(spaces.join(writeChip({ path, format, fallback: '' })), { start: before.length, end });
    if (spaces[1] !== '') {
      goTo(caret.current.start - 1, false);
    }
    picked.current = forPeople ? caret.current.start : null;
    typed.current = 0;
    setMenu(null);
    // A list can be many things in a text: lines, a table or just a number. And a button needs its text
    const chip = forPeople && (variable?.type === 'list' || linkText(format) !== null) ? chipNear(field.current as HTMLDivElement) : null;
    if (chip) {
      openChip(chip);
    }
  };
  /** Somebody types {{ trigger.name }} to the end instead of picking it. */
  const insertCode = (code: string): void => {
    const { start, end } = caret.current;
    insert(`{{ ${code} }}`, { start: start - typed.current, end });
    typed.current = 0;
    setMenu(null);
  };
  /** Moves the cursor, or the end of what is selected. */
  const goTo = (position: number, extend: boolean): void => {
    const selection = window.getSelection() as Selection;
    const { anchorNode, anchorOffset } = selection;
    placeCaret(field.current as HTMLDivElement, position);
    const { focusNode, focusOffset } = selection;
    if (extend && anchorNode && focusNode) {
      selection.setBaseAndExtent(anchorNode, anchorOffset, focusNode, focusOffset);
    }
    remember();
  };
  const place = (): number => {
    const { focusNode, focusOffset } = window.getSelection() as Selection;
    return focusNode ? offsetOf(field.current as HTMLDivElement, focusNode, focusOffset) : caret.current.start;
  };
  /** To the end or start of a line with values in it. Browsers stop there, or run on through the next lines. */
  const goToEdge = (isForward: boolean, extend: boolean): boolean => {
    remember();
    const text = shown.current ?? value;
    const from = place();
    const start = from === 0 ? 0 : text.lastIndexOf('\n', from - 1) + 1;
    const end = text.indexOf('\n', from) < 0 ? text.length : text.indexOf('\n', from);
    if (start === end) {
      return true; // Firefox would leave an empty line
    }
    if (!text.slice(start, end).match(VALUE)) {
      return false;
    }
    goTo(edgeOfLine(field.current as HTMLDivElement, { start, end, from }, isForward), extend);
    return true;
  };
  /** Over a value or a line break in one step. false = nothing special here */
  const goAcross = (isForward: boolean, extend: boolean): boolean => {
    remember();
    const isSelected = caret.current.start !== caret.current.end;
    const length = pieceAt(shown.current ?? value, place(), isForward);
    if (length === 0 || (isSelected && !extend)) {
      return false;
    }
    goTo(place() + (isForward ? length : -length), extend);
    return true;
  };

  useEffect(() => {
    document.addEventListener('selectionchange', remember);
    return () => document.removeEventListener('selectionchange', remember);
  }, [remember]);

  return (
    <div
      className={`wfe-tokens${multiline ? ' is-multiline' : ''}${readOnly ? ' is-disabled' : ''}`}
      onMouseDown={(e) => {
        // Below the text. Chrome finds the field from there on its own, Firefox doesn't
        if (e.target === e.currentTarget && field.current && !readOnly) {
          e.preventDefault();
          isPointing.current = true;
          field.current.focus();
          placeCaret(field.current, value.length);
        }
      }}
    >
      <div
        ref={field}
        className="wfe-tokens__field"
        role="textbox"
        aria-multiline={multiline}
        {...labelled(labelledBy)}
        contentEditable={!readOnly}
        suppressContentEditableWarning
        spellCheck
        data-placeholder={value === '' ? (placeholder ?? '') : undefined}
        onPointerDown={() => (isPointing.current = true)}
        onFocus={(e) => {
          // Browsers go to the start, right after this event. People want to go on where they were.
          const element = e.currentTarget;
          if (!isPointing.current) {
            queueMicrotask(() => document.activeElement === element && placeCaret(element, caret.current.start));
          }
          isPointing.current = false;
        }}
        onInput={() => {
          const element = field.current as HTMLDivElement;
          const next = read(element);
          shown.current = next;
          remember();
          if (element.querySelector('br:not([data-end]), div')) {
            // What browsers leave behind in an empty line
            const { start } = caret.current;
            draw(element, next, variables);
            placeCaret(element, start);
          }
          onChange(next);
          setOpen(null);
          offerValues(next);
        }}
        onClick={(e) => {
          isPointing.current = false;
          const target = (e.target as HTMLElement).closest<HTMLElement>('.wfe-chip');
          if (target && !readOnly) {
            openChip(target);
          }
        }}
        onKeyDown={(e) => {
          if (e.nativeEvent.isComposing) {
            return;
          }
          isGoingBack.current = ['ArrowLeft', 'ArrowUp', 'Home'].includes(e.key);
          remember(); // the browser reports a moved caret a moment later
          const isPlain = !e.ctrlKey && !e.metaKey && !e.altKey;
          const isDelete = e.key === 'Backspace' || e.key === 'Delete';
          if (isPlain && (isDelete || e.key.length === 1)) {
            if (edit(isDelete ? '' : e.key, e.key === 'Delete')) {
              e.preventDefault();
            }
          } else if (isPlain && ['End', 'Home', 'ArrowLeft', 'ArrowRight'].includes(e.key)) {
            const isForward = e.key === 'End' || (e.key !== 'Home' && (e.key === 'ArrowRight') === (getComputedStyle(e.currentTarget).direction !== 'rtl'));
            if ((e.key.startsWith('Arrow') ? goAcross : goToEdge)(isForward, e.shiftKey)) {
              e.preventDefault();
            }
          } else if (e.key === 'F2' || (e.key === 'ArrowDown' && e.altKey)) {
            const near = chipNear(field.current as HTMLDivElement);
            if (near) {
              e.preventDefault();
              openChip(near, true);
            }
          } else if (e.key === 'Enter') {
            e.preventDefault();
            if (multiline) {
              insert('\n');
            }
          }
        }}
        onPaste={(e) => {
          e.preventDefault();
          insert(e.clipboardData.getData('text/plain').replace(/\r\n?/g, '\n'));
        }}
        onCopy={(e) => copySelection(e, value, caret.current)}
        onCut={(e) => {
          copySelection(e, value, caret.current);
          if (caret.current.start !== caret.current.end) {
            insert('');
          }
        }}
        onDrop={(e) => e.preventDefault()}
      />
      {!readOnly && variables.length > 0 && (
        <button
          type="button"
          className="wfe-tokens__add"
          title={t('Insert a value')}
          aria-label={t('Insert a value')}
          onMouseDown={(e) => e.preventDefault()}
          onClick={(e) => {
            typed.current = 0;
            field.current?.focus(); // Escape leads back here
            setMenu(e.currentTarget);
          }}
        >
          <Icon name="plus" size={16} />
          {multiline && t('Insert a value')}
        </button>
      )}
      {open && chip !== null && (
        <ChipMenu
          anchor={open}
          raw={chip}
          variables={variables}
          takesFocus={open.byKey}
          onChange={(raw) => change(open.start, raw)}
          onRemove={() => {
            change(open.start, '');
            setOpen(null);
          }}
          onClose={() => setOpen(null)}
        />
      )}
      {menu && <VariableMenu anchor={menu} variables={variables} onPick={pick} onCode={insertCode} onClose={() => setMenu(null)} />}
    </div>
  );
}

export function VariableMenu({
  anchor,
  variables,
  accepts,
  typed,
  onPick,
  onCode,
  onClose,
}: {
  anchor: HTMLElement;
  variables: Variable[];
  accepts?: 'list' | 'text';
  typed?: string;
  onPick: (path: string) => void;
  /** Gets what was typed up to "}}", without the braces. */
  onCode?: (code: string) => void;
  onClose: () => void;
}): JSX.Element {
  // What texts usually need, then the record, then what steps before found
  const isResult = (v: Variable): boolean => v.path.startsWith('steps.');
  const usable = variables.filter((v) => (accepts ? v.type === accepts && !(accepts === 'list' && v.kind === 'record') : true));
  const groups: MenuGroup[] = [];
  const add = (label: string, variable: Variable): void => {
    let group = groups.find((g) => g.label === label);
    if (!group) {
      group = { label, items: [] };
      groups.push(group);
    }
    group.items.push({ key: variable.path, label: isResult(variable) ? variableLabel(variable.path) : variable.label, hint: variable.remark, sample: variable.sample ?? undefined, words: variable.words, rare: !variable.common || variable.isTwice });
  };
  const common = usable.filter((v) => v.common);
  const often = accepts === 'list' ? [] : common.filter((v) => v.often);
  often.forEach((v) => add(t('Often used'), v));
  [...common.filter((v) => !isResult(v)), ...common.filter(isResult)].filter((v) => !often.includes(v)).forEach((v) => add(v.group, v));
  usable.filter((v) => !v.common).forEach((v) => add(t('More fields'), v));
  return (
    <SearchMenu
      anchor={anchor}
      width={380}
      groups={groups}
      label={t('Insert a value')}
      placeholder={t('Search, for example “email”')}
      typed={typed}
      empty={accepts === 'list' ? t('There is no list here. Add a “Get …” step first.') : undefined}
      wayOn={() => <p>{t('More values come from a “Get …” step before this one.')}</p>}
      onTyped={(text) => {
        const code = onCode && /^[{\s]*([^{}]*?)\s*\}\}$/.exec(text)?.[1];
        if (code) {
          onCode(code);
        }
        return Boolean(code);
      }}
      onPick={onPick}
      onClose={onClose}
    />
  );
}
