/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { createContext, memo, useContext, useEffect, useRef, useState } from 'react';
import { BaseEdge, EdgeLabelRenderer, Handle, Position, type EdgeProps, type NodeProps } from '@xyflow/react';
import { t } from '../i18n';
import type { Described } from '../flow/describe';
import type { Issue } from '../flow/issues';
import { pointKey, type Point } from '../flow/flow';
import { CARD_W, GAP_Y, type XY } from '../flow/tidy';
import type { Note } from '../flow/doc';
import { followPointer } from '../flow/drag';
import type { Mark } from '../flow/overlays';
import { textClass, written } from './cardSize';
import { Icon, type IconName } from './icons';
import { useUncommitted } from './useUncommitted';

export interface CanvasActions {
  readOnly: boolean;
  /** Point whose menu is open. */
  active: string | null;
  /** The pointer went down on a card. */
  grab: (id: string, event: React.PointerEvent<HTMLElement>) => void;
  add: (point: Point, element: HTMLElement) => void;
  open: (id: string) => void;
  duplicate: (id: string) => void;
  remove: (id: string) => void;
  changeNote: (id: string, change: Partial<Note> | null) => void;
  /** A note that is being written stays where it is. */
  holdNote: (id: string | null) => void;
}

export const CanvasContext = createContext<CanvasActions | null>(null);

function useActions(): CanvasActions {
  return useContext(CanvasContext) as CanvasActions;
}

const MARKS: Record<Mark, IconName> = { done: 'check', failed: 'close', waiting: 'clock', skipped: 'minus', new: 'plus', changed: 'pencil' };

export interface CardData extends Record<string, unknown> {
  described: Described;
  hasOutput: boolean;
  issues: Issue[];
  selected: boolean;
  /** Position in reading order, for screen readers. */
  position: number;
  note: string;
  mark: Mark | null;
  markText: string;
  dimmed: boolean;
  /** The search found it. */
  isFound: boolean;
  /** The note that is dragged would belong to it. */
  isHome: boolean;
  canDuplicate: boolean;
  isTrigger: boolean;
}

/** A step or the trigger, as high as its text. */
export const Card = memo(function Card({ id, data }: NodeProps & { data: CardData }): JSX.Element {
  const actions = useActions();
  const { described, issues } = data;
  // Only the card under the pointer has buttons, a big workflow has enough to draw
  const [near, setNear] = useState(false);
  const blocking = issues.some((i) => i.blocking);
  return (
    <div className="wfe-cardbox" onPointerEnter={() => setNear(true)} onPointerLeave={() => setNear(false)}>
      {!data.isTrigger && <Handle type="target" position={Position.Top} id="in" className="wfe-target" />}
      <div
        className={classes('wfe-card', `wfe-tone-${described.tone}`, {
          'is-start': data.isTrigger,
          'is-selected': data.selected,
          'has-issue': issues.length > 0,
          'is-dimmed': data.dimmed,
          'is-found': data.isFound,
          'is-home': data.isHome,
          [`is-${data.mark}`]: data.mark !== null,
        })}
        role="button"
        tabIndex={-1}
        aria-pressed={data.selected}
        data-wf-card={id}
        onPointerDown={(e) => actions.grab(id, e)}
        onKeyDown={(e) => {
          if (e.key === ' ') {
            e.preventDefault();
            actions.open(id);
          }
        }}
      >
        {!data.isTrigger && <span className="wfe-sr">{`${t('Step')} ${data.position}:`}</span>}
        <span className="wfe-card__icon">
          <Icon name={described.icon} size={20} />
        </span>
        <span className="wfe-card__body" onPointerEnter={(e) => (e.currentTarget.title = isCut(e.currentTarget) ? `${described.title}\n${described.full ?? described.text}` : '')}>
          <span className="wfe-card__kind">{described.kind}</span>
          <span className="wfe-card__title">{described.title}</span>
          {described.text !== '' && <span className={textClass(described.text)}>{described.text}</span>}
          {described.more && <span className="wfe-card__more">{described.more}</span>}
        </span>
        {data.mark !== null ? (
          <span className="wfe-card__mark" title={data.markText}>
            <Icon name={MARKS[data.mark]} size={14} />
            <span className="wfe-sr">{data.markText}</span>
          </span>
        ) : (
          issues.length > 0 && (
            <span className={`wfe-card__issue${blocking ? '' : ' is-hint'}`} title={issues.map((i) => i.text).join('\n')}>
              <Icon name="warning" size={14} />
              {t('Needs attention')}
              <span className="wfe-sr">{issues.map((i) => i.text).join(' ')}</span>
            </span>
          )
        )}
        {data.note !== '' && (
          <span className="wfe-card__note" title={data.note}>
            <Icon name="note" size={14} />
          </span>
        )}
      </div>
      {!data.isTrigger && !actions.readOnly && (near || data.selected) && (
        <span className="wfe-card__tools nodrag">
          {data.canDuplicate && (
            <button type="button" data-once tabIndex={-1} title={t('Duplicate')} aria-label={`${t('Duplicate')}: ${described.title}`} onClick={stop(() => actions.duplicate(id))}>
              <Icon name="copy" size={15} />
            </button>
          )}
          <button type="button" tabIndex={-1} title={t('Delete')} aria-label={`${t('Delete')}: ${described.title}`} onClick={stop(() => actions.remove(id))}>
            <Icon name="trash" size={15} />
          </button>
        </span>
      )}
      {/* All paths start at the same spot, and the lines know which one they are */}
      {data.hasOutput && <Handle type="source" position={Position.Bottom} id="out" className="wfe-source" isConnectable={false} />}
    </div>
  );
});

/** Whether there is more text than the card shows. */
const isCut = (body: HTMLElement): boolean =>
  body.querySelector('.wfe-card__more') !== null || [...body.children].some((part) => part.clientHeight === 0 || part.scrollHeight > part.clientHeight + 1);

export interface AddData extends Record<string, unknown> {
  point: Point;
  /** The loop this place is in. */
  loop?: string;
  first: boolean;
}

/** The "+" at the end of a path. Click for the menu, drag it to an existing step to connect. */
export const AddHere = memo(function AddHere({ data }: NodeProps & { data: AddData }): JSX.Element {
  const actions = useActions();
  const key = pointKey(data.point);
  return (
    <div className={classes('wfe-add', { 'wfe-add--first': data.first, 'is-active': actions.active === key })} data-wf-point={key} data-wf-in={data.loop}>
      <Handle type="target" position={Position.Top} id="in" className="wfe-target" isConnectable={false} />
      {data.first ? (
        <button type="button" data-once tabIndex={-1} className="nodrag" onClick={(e) => actions.add(data.point, e.currentTarget)}>
          <Icon name="plus" size={18} />
          {t('Add the first step')}
        </button>
      ) : (
        // A click opens the menu, dragging draws a line to an existing step
        <Handle
          type="source"
          position={Position.Bottom}
          id="connect"
          className="wfe-connect nodrag"
          role="button"
          data-once
          tabIndex={-1}
          aria-label={t('Add a step here')}
          title={t('Add a step here, or drag to a step to connect it')}
          onClick={(e) => actions.add(data.point, e.currentTarget)}
          onKeyDown={(e) => {
            if (e.key === 'Enter' || e.key === ' ') {
              e.preventDefault();
              actions.add(data.point, e.currentTarget);
            }
          }}
        >
          <Icon name="plus" size={18} />
        </Handle>
      )}
    </div>
  );
});

export interface LoopData extends Record<string, unknown> {
  label: string;
  loop: string;
}

export function LoopFrame({ data }: NodeProps & { data: LoopData }): JSX.Element {
  return (
    <div className="wfe-loop" data-wf-loop={data.loop}>
      <span>
        <Icon name="repeat" size={13} />
        {data.label}
      </span>
    </div>
  );
}

export interface NoteData extends Record<string, unknown> {
  note: Note;
  height: number;
  /** From the note to its step, measured from the corner of the note. */
  link: { from: XY; to: XY } | null;
}

/** Can be dragged anywhere, and a click writes on it. One that stays empty goes away again. */
export const StickyNote = memo(function StickyNote({ data }: NodeProps & { data: NoteData }): JSX.Element {
  const actions = useActions();
  const { note, height, link } = data;
  const [text, setText] = useState(note.text);
  const [isWriting, setWriting] = useState(false);
  /** Its width while the corner is dragged. */
  const [width, setWidth] = useState<number | null>(null);
  const box = useRef<HTMLDivElement>(null);
  const field = useRef<HTMLTextAreaElement>(null);
  useEffect(() => setText(note.text), [note.text]);
  const latest = useRef(actions);
  latest.current = actions;
  // Saved like everything else, also while the cursor is still in it
  useEffect(() => {
    if (text.trim() === '' || text === note.text) {
      return undefined;
    }
    const timer = setTimeout(() => latest.current.changeNote(note.id, { text }), 1000);
    return () => clearTimeout(timer);
  }, [text, note.id, note.text]);
  useUncommitted(!actions.readOnly && text.trim() !== '' && text !== note.text, () => latest.current.changeNote(note.id, { text }));
  useEffect(() => {
    if (note.text === '') {
      field.current?.focus({ preventScroll: true });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);
  const resize = (event: React.PointerEvent): void => {
    event.preventDefault();
    const element = box.current as HTMLDivElement;
    const zoom = element.getBoundingClientRect().width / element.offsetWidth;
    let next = note.width;
    followPointer(event, {
      move: (x) => {
        next = Math.round(Math.min(480, Math.max(120, note.width + (x - event.clientX) / zoom)));
        setWidth(next);
      },
      end: (done) => {
        setWidth(null);
        if (done && next !== note.width) {
          actions.changeNote(note.id, { text, width: next });
        }
      },
    });
  };
  const writing = (is: boolean): void => {
    setWriting(is);
    actions.holdNote(is ? note.id : null);
  };
  return (
    <div
      ref={box}
      className="wfe-note"
      tabIndex={-1}
      style={{ width: width ?? undefined, '--height': `${height}px`, '--lines': Math.max(1, Math.floor((height - 34) / 26)) } as React.CSSProperties}
      onBlur={(e) => {
        if (actions.readOnly || box.current?.contains(e.relatedTarget) || document.activeElement === field.current) {
          return;
        }
        if (text.trim() === '') {
          actions.changeNote(note.id, null);
        } else if (text !== note.text) {
          actions.changeNote(note.id, { text });
        }
      }}
    >
      {link && (
        <svg aria-hidden="true">
          <path d={`M${link.from.x},${link.from.y} L${link.to.x},${link.to.y}`} />
        </svg>
      )}
      {/* As high as the text, so the field above it is, too */}
      <div className="wfe-note__text" aria-hidden="true">
        {written(text)}
      </div>
      <textarea
        ref={field}
        className={isWriting ? 'nodrag' : undefined}
        aria-label={t('Note')}
        placeholder={t('Write a note…')}
        value={text}
        readOnly={actions.readOnly}
        onChange={(e) => setText(e.target.value)}
        onFocus={() => writing(true)}
        onBlur={() => writing(false)}
      />
      {!actions.readOnly && (
        <>
          <button type="button" className="nodrag" aria-label={t('Delete note')} title={t('Delete note')} onClick={() => actions.changeNote(note.id, null)}>
            <Icon name="close" size={14} />
          </button>
          <span className="wfe-note__size nodrag" title={t('Drag to make the note wider')} onPointerDown={resize} />
        </>
      )}
    </div>
  );
});

export interface LineData extends Record<string, unknown> {
  point: Point;
  /** The loop this place is in. */
  loop?: string;
  label: string;
  /** Horizontal center of the free column this line runs down. */
  via: number | null;
  /** Where the line starts, when not at the card: the path after a loop starts below its frame. */
  start?: XY;
  /** Several lines end at the target. */
  meets: boolean;
  open: boolean;
  taken: boolean;
  dimmed: boolean;
}

/** A line from card to card, drawn at right angles, with its "+" and label. */
export function Line({ id, sourceX, sourceY, targetX, targetY, data }: EdgeProps & { data: LineData }): JSX.Element {
  const actions = useActions();
  const { point, loop, label, via, start, meets, open, taken, dimmed } = data;
  const route = lineRoute(start ?? { x: sourceX, y: sourceY }, { x: targetX, y: targetY }, via, meets);
  const key = pointKey(point);
  return (
    <>
      <BaseEdge
        id={id}
        path={route.path}
        className={classes('wfe-line', { 'is-taken': taken, 'is-dimmed': dimmed })}
        interactionWidth={18}
      />
      <EdgeLabelRenderer>
        {label !== '' && (
          <span className={classes('wfe-label', { 'is-dimmed': dimmed })} style={at(route.label)}>
            {label}
          </span>
        )}
        {!open && !actions.readOnly && (
          <span
            className={classes('wfe-between nodrag nopan', { 'is-active': actions.active === key })}
            style={at(label !== '' ? { x: route.plus.x, y: Math.max(route.plus.y, route.label.y + 24) } : route.plus)}
            data-wf-point={key}
            data-wf-in={loop}
          >
            <button type="button" data-once tabIndex={-1} aria-label={t('Add a step in between')} title={t('Add a step in between')} onClick={(e) => stop(() => actions.add(point, e.currentTarget))(e)}>
              <Icon name="plus" size={14} />
            </button>
          </span>
        )}
      </EdgeLabelRenderer>
    </>
  );
}

const TURN = 20;

function lineRoute(from: XY, to: XY, via: number | null, meets: boolean): { path: string; label: XY; plus: XY } {
  if (to.y < from.y + 2 * TURN) {
    // From a step that isn't connected yet to one above it: a plain curve
    const bend = Math.max(60, Math.abs(to.y - from.y) / 2);
    return {
      path: `M${from.x},${from.y} C${from.x},${from.y + bend} ${to.x},${to.y - bend} ${to.x},${to.y}`,
      label: { x: from.x, y: from.y + 26 },
      plus: { x: (from.x + to.x) / 2, y: (from.y + to.y) / 2 },
    };
  }
  const x = via ?? (meets ? from.x : to.x);
  const corners: XY[] = [
    from,
    { x: from.x, y: from.y + TURN },
    { x, y: from.y + TURN },
    { x, y: to.y - TURN },
    { x: to.x, y: to.y - TURN },
    to,
  ];
  const near = from.y + 32;
  return {
    path: roundedPath(corners),
    label: { x, y: near },
    plus: { x, y: meets ? near + 4 : Math.max(from.y + GAP_Y / 2, (from.y + to.y) / 2) },
  };
}

function roundedPath(points: XY[]): string {
  const corners = points.filter(
    (p, i) => i === 0 || Math.abs(p.x - points[i - 1].x) > 0.5 || Math.abs(p.y - points[i - 1].y) > 0.5,
  );
  let path = `M${corners[0].x},${corners[0].y}`;
  for (let i = 1; i < corners.length - 1; i++) {
    const [a, b, c] = [corners[i - 1], corners[i], corners[i + 1]];
    const r = Math.min(12, distance(a, b) / 2, distance(b, c) / 2);
    const before = towards(b, a, r);
    const after = towards(b, c, r);
    path += ` L${before.x},${before.y} Q${b.x},${b.y} ${after.x},${after.y}`;
  }
  const end = corners[corners.length - 1];
  return `${path} L${end.x},${end.y}`;
}

const distance = (a: XY, b: XY): number => Math.hypot(a.x - b.x, a.y - b.y);

function towards(from: XY, to: XY, length: number): XY {
  const d = distance(from, to) || 1;
  return { x: from.x + ((to.x - from.x) * length) / d, y: from.y + ((to.y - from.y) * length) / d };
}

const at = ({ x, y }: XY): React.CSSProperties => ({
  transform: `translate(-50%, -50%) translate(${x}px, ${y}px)`,
});

export function classes(...names: Array<string | Record<string, boolean>>): string {
  return names
    .flatMap((n) => (typeof n === 'string' ? n : Object.keys(n).filter((k) => n[k])))
    .join(' ');
}

function stop(action: () => void): (event: React.MouseEvent) => void {
  return (event) => {
    event.stopPropagation();
    action();
  };
}

export const SIZES = {
  add: { width: 36, height: 36 },
  addFirst: { width: CARD_W, height: 64 },
  end: { width: 88, height: 26 },
};

/** Where a run came to its end. */
export function End(): JSX.Element {
  return (
    <span className="wfe-end">
      {t('Ends here')}
      <Handle type="target" position={Position.Top} id="in" isConnectable={false} />
    </span>
  );
}
