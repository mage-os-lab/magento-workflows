/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { mayUse } from '../steps';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  Background,
  BackgroundVariant,
  Position,
  ReactFlow,
  useReactFlow,
  useStore,
  type Edge,
  type EdgeTypes,
  type Node,
  type NodeChange,
  type NodeTypes,
} from '@xyflow/react';
import { plural, percentLabel, t } from '../i18n';
import { keyLabel } from '../keys';
import { edgeHandles, edgeLabel } from '../edges';
import type { Graph, MountConfig } from '../types';
import type { Doc, Note } from '../flow/doc';
import { describeStep, describeTrigger, withOwnName, type Described } from '../flow/describe';
import type { Issue } from '../flow/issues';
import { useSame, useSameItems } from '../same';
import {
  allPoints,
  connectTo,
  findStep,
  incomingPoints,
  keepingLoops,
  parsePoint,
  pointKey,
  readingOrder,
  START,
  stepsWith,
  targetAt,
  type Point,
} from '../flow/flow';
import { stepFinder } from '../flow/find';
import { keepOneStop } from '../flow/focus';
import { prefersStill } from '../flow/motion';
import { CARD_H, CARD_W, tidy, type XY } from '../flow/tidy';
import type { RunOverlay } from '../flow/overlays';
import { enclosingLoops, loopsAt } from '../flow/variables';
import { followPointer, isTouch, startDrag, swallowClick, type Box, type WhyNot } from '../flow/drag';
import { BESIDE, lineBoxes, linkOf, newNoteId, noteAt, placeNotes } from '../flow/notes';
import { MAX_ZOOM, overlaps } from '../flow/view';
import {
  AddHere,
  CanvasContext,
  Card,
  classes,
  End,
  Line,
  LoopFrame,
  SIZES,
  StickyNote,
  type CanvasActions,
  type CardData,
  type LineData,
  type NoteData,
} from './CanvasParts';
import { FindBar, type Search } from './FindBar';
import { Icon } from './icons';
import { TemplateSteps } from './TemplateSteps';
import { cardHeights, noteHeights, useFonts } from './cardSize';
import { usePlaceChoice, type Choice } from './usePlaceChoice';
import { useView, type TemplateView } from './useView';

/** What a menu was opened for: a card, a line or "+", or the empty canvas. */
export type MenuTarget = { id: string } | { point: Point } | { note: () => void; fit: () => void };

interface Props {
  config: MountConfig;
  doc: Doc;
  issues: Issue[];
  selected: string[];
  active: string | null;
  overlay: RunOverlay | null;
  readOnly: boolean;
  templateView: TemplateView;
  onSelect: (ids: string[], open: boolean) => void;
  onAdd: (point: Point, element: HTMLElement | { x: number; y: number }) => void;
  whyNotMove: (ids: string[]) => WhyNot;
  onMoveInto: (ids: string[], point: Point) => void;
  onConnect: (point: Point, target: string) => void;
  onMenu: (target: MenuTarget, at: { x: number; y: number }) => void;
  onDuplicate: (id: string) => void;
  onRemove: (id: string) => void;
  onNotes: (notes: Note[]) => void;
  /** Brings the list of steps back. */
  onShowList?: () => void;
  /** Something new waits for its place. */
  choice: Choice | null;
  onChoiceEnd: () => void;
  search: Search | null;
  /** null closes the search */
  onSearch: (request: Search | null) => void;
  /** Shows a step that was found. */
  onGoTo: (id: string) => void;
}

const nodeTypes: NodeTypes = { card: Card, add: AddHere, loop: LoopFrame, note: StickyNote, end: End };
const edgeTypes: EdgeTypes = { line: Line };
const NOTE = 'note:';
const ADD = 'add:';
const PATH_LABEL_WIDTH = 100;

export function FlowCanvas(props: Props): JSX.Element {
  const { config, doc, issues, selected, active, overlay, readOnly } = props;
  const { graph } = doc;
  const flow = useReactFlow();
  const canvas = useRef<HTMLDivElement>(null);

  // ---- what the cards say, and where everything goes -----------------------
  const { meta, conditions, startConfig, labels } = doc;
  const order = useMemo(() => readingOrder(graph), [graph]);
  const described = useSame(
    useMemo(() => {
      const cards: Record<string, Described> = { [START]: describeTrigger({ ...meta, conditions, config: startConfig }, config) };
      for (const { id, data } of graph.nodes) {
        cards[id] = withOwnName(describeStep(data.step, config, enclosingLoops(graph, id).length > 0), labels[id]?.title);
      }
      return cards;
    }, [graph, meta, conditions, startConfig, labels, config]),
  );
  const searching = props.search !== null;
  const find = useMemo(() => searching ? stepFinder([START, ...order], doc, described, config) : null, [searching, order, doc, described, config]);
  const [found, setFound] = useState<string[]>([]);
  const fonts = useFonts();
  // eslint-disable-next-line react-hooks/exhaustive-deps
  const heights = useSame(useMemo(() => cardHeights(described), [described, fonts]));
  const layout = useSame(useMemo(() => tidy(graph, (id) => heights[id] ?? CARD_H), [graph, heights]));
  const targets = useMemo(() => ({ ...layout.nodes, [START]: layout.trigger }), [layout]);
  const [positions, forget] = useGlide(targets);
  /** A new note belongs to the workflow once something is written on it. */
  const [newNote, setNewNote] = useState<Note | null>(null);
  const notes = useMemo(() => (newNote === null ? doc.notes : [...doc.notes, newNote]), [doc.notes, newNote]);
  const changeNote = (id: string, change: Partial<Note> | null): void => {
    if (id !== newNote?.id) {
      props.onNotes(change === null ? doc.notes.filter((n) => n.id !== id) : doc.notes.map((n) => (n.id === id ? { ...n, ...change } : n)));
      return;
    }
    const next = change === null ? null : { ...newNote, ...change };
    const isWritten = next !== null && next.text.trim() !== '';
    setNewNote(isWritten ? null : next);
    if (isWritten) {
      props.onNotes([...doc.notes, next]);
    }
  };
  /** Where a note is while it's dragged. */
  const [dragged, setDragged] = useState<{ id: string; at: XY } | null>(null);
  const [held, setHeld] = useState<{ id: string; box: Box } | null>(null);

  // ---- where everything is, in the flow ------------------------------------
  const boxes = useMemo(() => {
    const cards = Object.fromEntries(Object.entries({ ...layout.nodes, [START]: layout.trigger }).map(([id, place]) => [id, around(place, { width: CARD_W, height: heights[id] ?? CARD_H })]));
    // The name of a path is wider than its "+"
    const ends = Object.fromEntries(Object.entries(layout.open).map(([key, { x, y }]) => [key, around({ x: x - PATH_LABEL_WIDTH / 2, y }, { width: PATH_LABEL_WIDTH, height: SIZES.add.height })]));
    return { cards, ends };
  }, [layout, heights]);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  const noteSizes = useSame(useMemo(() => noteHeights(notes), [notes, fonts]));
  const lines = useMemo(() => [...Object.values(boxes.ends), ...lineBoxes(graph, layout, boxes.cards)], [graph, layout, boxes]);
  const noteBoxes = useSame(useMemo(() => placeNotes(notes, noteSizes, boxes.cards, lines, held), [notes, noteSizes, boxes, lines, held]));
  const templateSteps = props.templateView === 'steps';
  const { bounds, content } = useMemo(() => {
    const body = unite([...Object.values(boxes.cards), ...Object.values(layout.loops).map((box) => around(box, box)), ...Object.values(noteBoxes)]);
    const ends = Object.values(boxes.ends);
    // The template preview has no add buttons or run markers on unused paths.
    if (templateSteps || ends.length === 0) return { bounds: body, content: body };
    // Keep room for path names when zooming to fit. On phones, prioritise the cards and + controls.
    const paths = unite(ends);
    const inset = (PATH_LABEL_WIDTH - (readOnly ? SIZES.end.width : SIZES.add.width)) / 2;
    const content = unite([body, { ...paths, left: paths.left + inset, right: paths.right - inset }]);
    return { bounds: unite([body, paths]), content };
  }, [boxes, layout, noteBoxes, readOnly, templateSteps]);

  // ---- cards, lines and everything between ---------------------------------
  /** What belongs to a card glides along with it. */
  const beside = <T extends XY>(id: string, place: T): T => {
    const [card, home] = [positions[id], id === START ? layout.trigger : layout.nodes[id]];
    return card && home ? { ...place, x: place.x + card.x - home.x, y: place.y + card.y - home.y } : place;
  };
  const nodes = useSameItems(useMemo<Node[]>(() => {
    const moving = notes.find((note) => note.id === dragged?.id);
    const loose = moving && dragged ? noteAt(moving, around(dragged.at, { width: moving.width, height: noteSizes[moving.id] }), boxes.cards) : undefined;
    const problems = new Map<string, Issue[]>();
    for (const issue of issues) {
      if (!readOnly && !issue.quiet) {
        const id = issue.step ?? START;
        const group = problems.get(id) ?? [];
        group.push(issue);
        problems.set(id, group);
      }
    }
    const restricted = new Set(graph.nodes.filter(({ data }) => !mayUse(config, data.step)).map(({ id }) => id));
    const selectedIds = new Set(selected);
    const matches = new Set(found);
    const card = (id: string, hasOutput: boolean, position: number): Node => ({
      id,
      type: 'card',
      position: positions[id] ?? { x: 0, y: 0 },
      ...size({ width: CARD_W, height: heights[id] ?? CARD_H }),
      handles: [handle('target', CARD_W, heights[id] ?? CARD_H), handle('source', CARD_W, heights[id] ?? CARD_H)],
      draggable: false,
      selectable: false,
      data: {
        described: described[id],
        hasOutput,
        issues: problems.get(id) ?? [],
        selected: selectedIds.has(id),
        position,
        note: doc.labels[id]?.note ?? '',
        mark: overlay?.marks[id]?.mark ?? null,
        markText: overlay?.marks[id]?.text ?? '',
        isFound: matches.has(id),
        isHome: loose?.step === id,
        dimmed: overlay !== null && id !== START && overlay.marks[id] === undefined,
        canDuplicate: !restricted.has(id),
        isTrigger: id === START,
      } satisfies CardData,
    });
    const list: Node[] = [];
    for (const node of graph.nodes) {
      if (node.data.step.type === 'foreach') {
        const frame = layout.loops[node.id] && beside(node.id, layout.loops[node.id]);
        if (frame) {
          list.push({
            id: `loop:${node.id}`,
            type: 'loop',
            position: { x: frame.x, y: frame.y },
            ...size(frame),
            zIndex: -1,
            draggable: false,
            selectable: false,
            data: { label: enclosingLoops(graph, node.id).length > 0 ? t('For each inner item') : t('For each item'), loop: node.id },
          });
        }
      }
    }
    for (const note of notes) {
      const { left, top } = noteBoxes[note.id];
      const { step } = note === moving && loose ? loose : note;
      const home = step !== undefined && step in boxes.cards ? step : null;
      const height = noteSizes[note.id];
      const at = note.id === dragged?.id ? dragged.at : home === null ? { x: left, y: top } : beside(home, { x: left, y: top });
      list.push({
        id: NOTE + note.id,
        type: 'note',
        position: at,
        width: note.width,
        measured: { width: note.width, height },
        draggable: !readOnly,
        selectable: false,
        data: { note, height, link: home === null ? null : linkOf(around(at, { width: note.width, height }), around(positions[home], { width: CARD_W, height: heights[home] ?? CARD_H })) } satisfies NoteData,
      });
    }
    list.push(card(START, true, 0));
    for (const [index, id] of order.entries()) {
      const step = findStep(graph, id)?.data.step;
      if (step) {
        list.push(card(id, edgeHandles(step).length > 0, index + 1));
      }
    }
    if (readOnly) {
      // Where a run ended, or a path without steps would only be half a picture
      for (const point of allPoints(graph).filter((p) => targetAt(graph, p) === null && overlay?.taken.has(pointKey(p)))) {
        const place = beside(point.source, layout.open[pointKey(point)] ?? { x: 0, y: 0 });
        list.push({ id: ADD + pointKey(point), type: 'end', position: { x: place.x - SIZES.end.width / 2, y: place.y }, ...size(SIZES.end), handles: [handle('target', SIZES.end.width, SIZES.end.height)], draggable: false, selectable: false, data: {} });
      }
    }
    if (!readOnly) {
      for (const point of allPoints(graph)) {
        if (targetAt(graph, point) === null) {
          const first = point.source === START;
          const shape = first && graph.nodes.length === 0 ? SIZES.addFirst : SIZES.add;
          const place = beside(point.source, layout.open[pointKey(point)] ?? { x: 0, y: 0 });
          list.push({
            id: ADD + pointKey(point),
            type: 'add',
            position: { x: place.x - shape.width / 2, y: place.y },
            ...size(shape),
            handles: [handle('target', shape.width, shape.height), handle('connect', shape.width, shape.height)],
            draggable: false,
            selectable: false,
            data: { point, first: first && graph.nodes.length === 0, loop: loopsAt(graph, point)[0] },
          });
        }
      }
    }
    return list;
  }, [graph, doc, notes, noteBoxes, noteSizes, boxes, described, heights, positions, dragged, layout, order, issues, selected, found, overlay, readOnly, config]));

  const isLoop = (id: string): boolean => findStep(graph, id)?.data.step.type === 'foreach';
  const belowLoop = (id: string): XY | undefined => {
    const frame = layout.loops[id] && beside(id, layout.loops[id]);
    const card = positions[id];
    return frame && card ? { x: Math.min(Math.max(card.x + CARD_W / 2, frame.x), frame.x + frame.width), y: frame.y + frame.height } : undefined;
  };
  const edges = useSameItems(useMemo<Edge[]>(
    () =>
      allPoints(graph).flatMap((point) => {
        const target = targetAt(graph, point);
        const key = pointKey(point);
        const taken = overlay?.taken.has(key) ?? false;
        if (target === null && readOnly && !taken) {
          return [];
        }
        return [
          {
            id: key,
            type: 'line',
            source: point.source,
            sourceHandle: 'out',
            target: target ?? ADD + key,
            targetHandle: 'in',
            selectable: false,
            ariaLabel: t('Connection'),
            data: {
              point,
              loop: loopsAt(graph, point)[0],
              // The frame around a loop already says "for each item"
              label: point.handle === 'body' ? '' : point.handle === 'next' && isLoop(point.source) ? t('Afterwards') : edgeLabel(point.handle, findStep(graph, point.source)?.data.step),
              via: layout.via[key] ?? null,
              start: point.handle === 'next' && isLoop(point.source) ? belowLoop(point.source) : undefined,
              meets: target !== null && incomingPoints(graph, target).length > 1,
              open: target === null,
              taken,
              dimmed: overlay !== null && !taken,
            } satisfies LineData,
          },
        ];
      }),
    [graph, positions, layout, overlay, readOnly],
  ));

  // ---- view ---------------------------------------------------------------
  // New steps come into sight with their "+", a selected one only if it's hidden
  const seen = useRef<Set<string> | null>(null);
  const fresh = seen.current === null ? [] : selected.filter((id) => id in boxes.cards && id !== START && !seen.current?.has(id));
  const shown = useSame(fresh.length > 0 || selected.length !== 1 ? fresh : selected.filter((id) => id in boxes.cards));
  /** The step that was in sight already. When it grows or moves, its "+" stays in sight, too. */
  const settled = useRef('');
  const focus = useMemo(() => {
    if (shown.length === 0) {
      return null;
    }
    const ids = shown.join();
    const ends = Object.keys(boxes.ends).filter((key) => (settled.current === ids ? shown : fresh).includes(parsePoint(key).source));
    const box = unite([...shown.map((id) => boxes.cards[id]), ...ends.map((key) => boxes.ends[key])]);
    const { left, top, bottom } = unite(shown.map((id) => boxes.cards[id]));
    return { key: `${ids} ${left} ${top} ${bottom}`, box };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [shown, boxes]);
  useEffect(() => {
    settled.current = shown.join();
  }, [shown]);
  const view = useView(canvas, bounds, content, boxes.cards, boxes.cards[START], focus, props.templateView);
  useEffect(() => {
    seen.current = new Set(order);
  }, [order]);
  // What a test or run did isn't hidden under its panel, and neither are the steps a version changed
  useEffect(() => {
    const marked = Object.keys(overlay?.marks ?? {}).filter((id) => id in boxes.cards);
    if (view.isReady && marked.length > 0) {
      view.reveal(unite([...(overlay?.taken.size ? [START] : []), ...marked].map((id) => boxes.cards[id])));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [overlay, view.isReady]);
  const { point: chosen, why } = usePlaceChoice(canvas, props.choice, (point) => {
    const target = targetAt(graph, point);
    const parts = [boxes.cards[point.source], target === null ? boxes.ends[pointKey(point)] : boxes.cards[target]];
    view.reveal(unite(parts.filter(Boolean)));
  }, props.onChoiceEnd);
  const latest = useRef({ graph, selected, readOnly, boxes, props });
  latest.current = { graph, selected, readOnly, boxes, props };

  // ---- dragging cards and choosing several with a frame -------------------
  const grab = useCallback((id: string, event: React.PointerEvent<HTMLElement>): void => {
    const { graph, selected, readOnly } = latest.current;
    if (readOnly || id === START || event.shiftKey || event.ctrlKey || event.metaKey) {
      return;
    }
    const card = event.currentTarget;
    const ids = selected.includes(id) ? selected.filter((s) => s !== START) : [id];
    const moving = stepsWith(graph, ids);
    startDrag(event, {
      picture: () => pictureOf(card, moving.size),
      whyNot: latest.current.props.whyNotMove(ids),
      lifted: () => [...document.querySelectorAll<HTMLElement>('[data-wf-card]')].filter((el) => moving.has(el.dataset.wfCard as string)),
      onHold: (x, y) => latest.current.props.onMenu({ id }, { x, y }),
      onDrop: (point) => {
        // They land where they were dropped, only the others make room
        forget([...moving]);
        latest.current.props.onMoveInto(ids, point);
      },
    });
  }, [forget]);
  useEffect(() => {
    const element = canvas.current as HTMLDivElement;
    const onControl = (e: Event): boolean => (e.target as Element).closest('button, textarea, [role=button]:not([data-wf-card])') !== null;
    const down = (e: PointerEvent): void => {
      if (e.shiftKey && e.button === 0 && e.pointerType === 'mouse' && !onControl(e)) {
        drawFrame(element, e);
      }
    };
    // The canvas would move the view
    const press = (e: MouseEvent): void => {
      const card = (e.target as Element).closest<HTMLElement>('[data-wf-card]');
      const drags = card !== null && !latest.current.readOnly && card.dataset.wfCard !== START;
      if (e.button === 0 && !onControl(e) && (e.shiftKey || drags)) {
        e.stopPropagation();
      }
      if (e.shiftKey && !onControl(e)) {
        // No text gets selected, so the focus has to be brought along
        e.preventDefault();
        if (card) {
          card.focus({ preventScroll: true });
        } else {
          (document.activeElement as HTMLElement | null)?.blur();
        }
      }
    };
    const drawFrame = (parent: HTMLElement, e: PointerEvent): void => {
      const start = flow.screenToFlowPosition({ x: e.clientX, y: e.clientY });
      const before = latest.current.selected;
      let frame: HTMLElement | null = null;
      let inside = before;
      const choose = (ids: string[]): void => {
        if (ids.join() !== inside.join()) {
          inside = ids;
          latest.current.props.onSelect(ids, false);
        }
      };
      followPointer(e, {
        move: (x, y) => {
          if (frame === null) {
            frame = document.createElement('div');
            frame.className = 'wfe-frame';
            parent.append(frame);
          }
          const end = flow.screenToFlowPosition({ x, y });
          const [left, right] = [Math.min(start.x, end.x), Math.max(start.x, end.x)];
          const [top, bottom] = [Math.min(start.y, end.y), Math.max(start.y, end.y)];
          const view = flow.getViewport();
          frame.style.cssText = `left:${left * view.zoom + view.x}px;top:${top * view.zoom + view.y}px;width:${(right - left) * view.zoom}px;height:${(bottom - top) * view.zoom}px`;
          const { cards } = latest.current.boxes;
          choose(Object.keys(cards).filter((id) => id !== START && overlaps(cards[id], { left, right, top, bottom })));
        },
        end: (done) => {
          frame?.remove();
          if (!done) {
            choose(before);
          }
        },
      });
    };
    element.addEventListener('pointerdown', down, true);
    element.addEventListener('mousedown', press, true);
    return () => {
      element.removeEventListener('pointerdown', down, true);
      element.removeEventListener('mousedown', press, true);
    };
  }, [flow]);
  /** The "+" a line is drawn from, once the pointer has left it. */
  const connecting = useStore(({ connection: line, transform: [x, y, zoom] }) =>
    line.inProgress && Math.hypot((line.to.x - x) / zoom - line.from.x, (line.to.y - y) / zoom - line.from.y) > 24 ? line.fromNode.id.slice(ADD.length) : null,
  );
  useEffect(() => {
    if (connecting === null) {
      return undefined;
    }
    const { graph } = latest.current;
    const cards = [...document.querySelectorAll<HTMLElement>('[data-wf-card]')].filter((card) => canConnect(graph, connecting, card.dataset.wfCard as string));
    cards.forEach((card) => card.classList.add('is-possible'));
    // Escape: let go far away from every card
    const escape = (e: KeyboardEvent): void => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        pressed.current = null;
        for (const type of ['mousemove', 'mouseup']) {
          document.dispatchEvent(new MouseEvent(type, { clientX: -9999, clientY: -9999 }));
        }
      }
    };
    window.addEventListener('keydown', escape, true);
    return () => {
      cards.forEach((card) => card.classList.remove('is-possible'));
      window.removeEventListener('keydown', escape, true);
    };
  }, [connecting]);
  const pressed = useRef<XY | null>(null);
  const pointer = (event: React.MouseEvent | MouseEvent | TouchEvent): { clientX: number; clientY: number } =>
    'changedTouches' in event ? (event as TouchEvent).changedTouches[0] : (event as MouseEvent);

  const actions = useMemo<CanvasActions>(
    () => ({
      readOnly,
      active,
      grab,
      add: props.onAdd,
      open: (id) => props.onSelect([id], true),
      duplicate: props.onDuplicate,
      remove: props.onRemove,
      changeNote,
      holdNote: (id) => setHeld(id === null ? null : { id, box: noteBoxes[id] }),
    }),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [readOnly, active, notes, noteBoxes, props.onAdd, props.onSelect, props.onDuplicate, props.onRemove, props.onNotes],
  );

  /** @param at where its corner goes. Otherwise it's for the selected step, or in the middle of what can be seen. */
  const addNote = (at?: XY): void => {
    const empty: Note = { id: newNoteId(), text: '', x: 0, y: 0, width: 220 };
    const size = { width: empty.width, height: noteHeights([empty])[empty.id] };
    const middle = view.center();
    const step = at === undefined && selected.length === 1 && selected[0] in boxes.cards ? selected[0] : undefined;
    const wanted: Note = step !== undefined ? { ...empty, step, ...BESIDE } : { ...empty, ...(at ?? { x: middle.x - size.width / 2, y: middle.y - size.height / 2 }) };
    const place = placeNotes([...notes, wanted], { ...noteSizes, [empty.id]: size.height }, boxes.cards, lines, null)[empty.id];
    setNewNote(step !== undefined ? wanted : noteAt(wanted, place, boxes.cards));
    view.reveal(place);
  };

  const openMenu = (event: React.MouseEvent): void => {
    const target = event.target as Element;
    if (target.closest('textarea, .wfe-tools, .wfe-find')) {
      return;
    }
    event.preventDefault();
    // Android asks for the menu while the finger still holds the card
    if (document.body.classList.contains('wfe-dragging')) {
      return;
    }
    const box = target.getBoundingClientRect();
    // From the keyboard there may be no place
    const at = event.clientX === 0 && event.clientY === 0 ? { x: box.left + 20, y: box.bottom } : { x: event.clientX, y: event.clientY };
    const id = target.closest<HTMLElement>('[data-wf-card]')?.dataset.wfCard;
    const point = target.closest<HTMLElement>('[data-wf-point]')?.dataset.wfPoint ?? target.closest('.react-flow__edge')?.getAttribute('data-id');
    if (id !== undefined) {
      props.onMenu({ id }, at);
    } else if (point) {
      props.onMenu({ point: parsePoint(point) }, at);
    } else {
      const place = flow.screenToFlowPosition(at);
      props.onMenu({ note: () => addNote(place), fit: view.fit }, at);
    }
  };
  // The Tab key stops at one card, the arrows go to the others
  useEffect(() => keepOneStop(canvas.current as HTMLElement, selected[selected.length - 1] ?? START));
  const onFocus = (event: React.FocusEvent): void => {
    keepOneStop(canvas.current as HTMLElement, '');
    // Not while the mouse is on it, a click has to hit what it was meant for
    if (!event.target.matches(':active')) {
      const box = boxes.cards[event.target.closest<HTMLElement>('[data-wf-card]')?.dataset.wfCard ?? ''] ?? boxes.ends[event.target.closest<HTMLElement>('.wfe-add[data-wf-point]')?.dataset.wfPoint ?? ''];
      if (box) {
        view.reveal(box);
      }
    }
  };

  return (
    <CanvasContext.Provider value={actions}>
      <div className={classes('wfe-canvas', { 'is-locked': readOnly, 'is-connecting': connecting !== null })} ref={canvas} onContextMenu={openMenu} onFocus={onFocus} onDragStart={(e) => e.preventDefault()}>
        {props.search && find && (
          <FindBar search={props.search} find={find} current={selected.length === 1 ? selected[0] : null} onHits={setFound} onGoTo={props.onGoTo}
            onClose={() => { setFound([]); props.onSearch(null); }} />
        )}
        {props.choice && (
          <div className="wfe-choice" role="status">
            <span>
              <strong>{props.choice.title}</strong> {why || (isTouch() ? t('Tap a blue “+”.') : t('Click a blue “+”, or use the arrow keys and Enter.'))}
              {chosen && <span className="wfe-sr">{[described[chosen.source]?.title, edgeLabel(chosen.handle, findStep(graph, chosen.source)?.data.step)].filter(Boolean).join(': ')}</span>}
            </span>
            <button type="button" onClick={props.onChoiceEnd}>
              {t('Cancel')}
            </button>
          </div>
        )}
        <div className="wfe-tools" role="toolbar" aria-label={t('View')}>
          {templateSteps && <TemplateSteps graph={graph} order={order} cards={described} onOpen={(id) => props.onSelect([id], true)} />}
          {props.onShowList && (
            <button type="button" className="wfe-button wfe-tools__list" aria-label={t('Steps')} title={t('Steps')} onClick={props.onShowList}>
              <Icon name="plus" size={16} />
              <span>{t('Steps')}</span>
            </button>
          )}
          <button type="button" aria-label={t('Find')} title={`${t('Find a step')} (${keyLabel('Ctrl+F')})`} onClick={() => props.onSearch({})}>
            <Icon name="search" size={16} />
            <span className="wfe-tools__label">{t('Find')}</span>
          </button>
          {!readOnly && (
            <button type="button" aria-label={t('Note')} title={t('Add a note')} onClick={() => addNote()}>
              <Icon name="note" size={16} />
              <span className="wfe-tools__label">{t('Note')}</span>
            </button>
          )}
          <span className="wfe-top__space" />
          <button type="button" title={t('Show everything')} aria-label={t('Show everything')} onClick={view.fit}>
            <Icon name="fit" />
          </button>
          <ZoomButtons onZoom={view.zoom} />
        </div>
        <ReactFlow
          nodes={nodes}
          edges={edges}
          nodeTypes={nodeTypes}
          edgeTypes={edgeTypes}
          onNodesChange={(changes: NodeChange[]) => {
            for (const change of changes) {
              if (change.type === 'position' && change.position && change.dragging) {
                setDragged({ id: change.id.slice(NOTE.length), at: change.position });
              }
            }
          }}
          onNodeClick={(event, node) => {
            if (node.type === 'card') {
              const more = event.shiftKey || event.ctrlKey || event.metaKey;
              props.onSelect(
                more && node.id !== START
                  ? selected.includes(node.id)
                    ? selected.filter((s) => s !== node.id)
                    : [...selected.filter((s) => s !== START), node.id]
                  : [node.id],
                !more,
              );
            }
          }}
          onEdgeClick={(event, edge) => !readOnly && props.onMenu({ point: parsePoint(edge.id) }, { x: event.clientX, y: event.clientY })}
          onPaneClick={() => props.onSelect([], false)}
          // It isn't written on now
          onNodeDragStart={(event) => (event.target as Element).closest<HTMLElement>('.wfe-note')?.focus({ preventScroll: true })}
          onNodeDragStop={(_, node) => {
            setDragged(null);
            const note = notes.find((n) => NOTE + n.id === node.id);
            if (note) {
              const { step, x, y } = noteAt(note, around(node.position, { width: note.width, height: noteSizes[note.id] }), boxes.cards);
              changeNote(note.id, { step, x, y });
            }
          }}
          onConnectStart={(event) => {
            const { clientX: x, clientY: y } = 'touches' in event ? event.touches[0] : event;
            pressed.current = { x, y };
          }}
          onConnect={({ source, target }) => {
            if (source?.startsWith(ADD) && target) {
              props.onConnect(parsePoint(source.slice(ADD.length)), target);
            }
          }}
          isValidConnection={({ source, target }) => canConnect(graph, (source as string).slice(ADD.length), target as string)}
          onConnectEnd={(event, state) => {
            if (!state.isValid && state.fromNode?.id.startsWith(ADD)) {
              const { clientX: x, clientY: y } = pointer(event);
              // The view may glide under a plain click, so only the pointer counts
              if (pressed.current && Math.hypot(x - pressed.current.x, y - pressed.current.y) > 40 && state.toNode === null) {
                swallowClick('changedTouches' in event);
                props.onAdd(parsePoint(state.fromNode.id.slice(ADD.length)), { x, y });
              }
            }
          }}
          connectionRadius={30}
          autoPanSpeed={8}
          connectOnClick={false}
          nodesDraggable={!readOnly}
          nodesFocusable={false}
          edgesFocusable={false}
          elementsSelectable={false}
          selectNodesOnDrag={false}
          nodeDragThreshold={5}
          deleteKeyCode={null}
          selectionKeyCode={null}
          multiSelectionKeyCode={null}
          panOnScroll
          zoomOnDoubleClick={false}
          minZoom={view.minZoom}
          maxZoom={MAX_ZOOM}
          onMoveEnd={(event) => event && view.settle()}
          proOptions={{ hideAttribution: true }}
        >
          <Background variant={BackgroundVariant.Dots} gap={20} size={1.5} color="#d5d5d5" />
        </ReactFlow>
      </div>
    </CanvasContext.Provider>
  );
}

const canConnect = (graph: Graph, from: string, target: string): boolean => keepingLoops(graph, connectTo(graph, parsePoint(from), target)) !== null;

/** On its own, because it changes with every movement of the wheel. */
function ZoomButtons({ onZoom }: { onZoom: (direction: 1 | -1 | 0) => void }): JSX.Element {
  const percent = useStore((s) => Math.round(s.transform[2] * 100) / 100);
  return (
    <>
      <button type="button" title={t('Zoom out')} aria-label={t('Zoom out')} onClick={() => onZoom(-1)}>
        <Icon name="minus" />
      </button>
      <button type="button" className="is-zoom" title={t('Back to %1').replace('%1', percentLabel(1))} onClick={() => onZoom(0)}>
        {percentLabel(percent)}
      </button>
      <button type="button" title={t('Zoom in')} aria-label={t('Zoom in')} onClick={() => onZoom(1)}>
        <Icon name="plus" />
      </button>
    </>
  );
}

const around = ({ x, y }: XY, { width, height }: { width: number; height: number }): Box => ({ left: x, right: x + width, top: y, bottom: y + height });
const unite = (boxes: Box[]): Box => ({
  left: Math.min(...boxes.map((b) => b.left)),
  right: Math.max(...boxes.map((b) => b.right)),
  top: Math.min(...boxes.map((b) => b.top)),
  bottom: Math.max(...boxes.map((b) => b.bottom)),
});

function size(shape: { width: number; height: number }): Pick<Node, 'width' | 'height' | 'measured'> {
  const { width, height } = shape;
  return { width, height, measured: { width, height } };
}

/** Where lines start and end, so nothing has to be measured on the page. */
const handle = (kind: 'target' | 'source' | 'connect', width: number, height: number): NonNullable<Node['handles']>[number] =>
  kind === 'target'
    ? { id: 'in', type: 'target', position: Position.Top, x: 0, y: 0, width, height }
    : { id: kind === 'source' ? 'out' : 'connect', type: 'source', position: Position.Bottom, x: 0, y: 0, width, height };

/** What is dragged: the name of the step and how many go along. */
function pictureOf(card: HTMLElement, count: number): HTMLElement {
  const picture = document.createElement('div');
  picture.className = card.className.replace(/\S+/g, (name) => (name.startsWith('wfe-tone-') ? name : '')) + ' wfe-menu__item';
  const icon = document.createElement('span');
  icon.className = 'wfe-menu__icon';
  icon.append(...[...card.querySelectorAll('.wfe-card__icon svg')].map((svg) => svg.cloneNode(true)));
  const title = document.createElement('span');
  title.className = 'wfe-menu__label';
  title.textContent = card.querySelector('.wfe-card__title')?.textContent ?? '';
  picture.append(icon, title);
  if (count > 1) {
    const badge = document.createElement('b');
    badge.textContent = plural(count, t('1 step'), t('%1 steps'));
    picture.append(badge);
  }
  return picture;
}

/** Milliseconds between two frames */
const SLOW = 40;

/** Let cards glide to their new place, lines included. Forgotten ones are there at once. */
function useGlide(target: Record<string, XY>): [Record<string, XY>, (ids: string[]) => void] {
  const [shown, setShown] = useState(target);
  const current = useRef(target);
  useEffect(() => {
    const from = current.current;
    const moves = Object.keys(target).some((id) => from[id] && (from[id].x !== target[id].x || from[id].y !== target[id].y));
    if (prefersStill() || !moves) {
      current.current = target;
      setShown(target);
      return undefined;
    }
    const started = performance.now();
    let before = started;
    let handle = 0;
    const step = (now: number): void => {
      // With hundreds of cards a frame takes too long to look like a movement, so they are there at once
      const part = now - before > SLOW ? 1 : Math.min(1, (now - started) / 180);
      before = now;
      const eased = 1 - (1 - part) ** 3;
      const next: Record<string, XY> = {};
      for (const [id, to] of Object.entries(target)) {
        const a = from[id] ?? to;
        next[id] = part === 1 ? to : { x: a.x + (to.x - a.x) * eased, y: a.y + (to.y - a.y) * eased };
      }
      current.current = next;
      setShown(next);
      if (part < 1) {
        handle = requestAnimationFrame(step);
      }
    };
    handle = requestAnimationFrame(step);
    return () => cancelAnimationFrame(handle);
  }, [target]);
  const forget = useCallback((ids: string[]): void => {
    current.current = Object.fromEntries(Object.entries(current.current).filter(([id]) => !ids.includes(id)));
    setShown(current.current);
  }, []);
  // A card that was just added has no old place yet
  return [useMemo(() => ({ ...target, ...pick(shown, target) }), [shown, target]), forget];
}

function pick(from: Record<string, XY>, keys: Record<string, XY>): Record<string, XY> {
  return Object.fromEntries(Object.entries(from).filter(([id]) => id in keys));
}
