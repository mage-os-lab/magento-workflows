/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useRef } from 'react';
import { describeStep, describeTrigger } from '../flow/describe';
import type { Doc, Note } from '../flow/doc';
import {
  connectedOutputs,
  copySteps,
  cutSteps,
  findStep,
  incomingPoints,
  insertStep,
  keepingLoops,
  loopLevels,
  moving,
  stepChoice,
  NOT_IN_LOOPS,
  parseClip,
  pasteSteps,
  outline,
  placesAfter,
  pointKey,
  readingOrder,
  removedWith,
  removeStep,
  removeSteps,
  shiftSteps,
  START,
  START_POINT,
  stepsWith,
  targetAt,
  type Clip,
  type Obstacle,
  type Point,
} from '../flow/flow';
import type { WhyNot } from '../flow/drag';
import { keepNotes, newNoteId } from '../flow/notes';
import { edgeHandles, edgeLabel } from '../edges';
import { focused } from '../flow/focus';
import type { DocHistory } from '../flow/useDocHistory';
import type { Shop } from '../flow/useShop';
import { EMPTY_CATALOG, enclosingLoops, loopsAt, withLikelyList } from '../flow/variables';
import { plural, t } from '../i18n';
import { actionOf, mayUse } from '../steps';
import type { Graph } from '../types';
import type { Command } from './Menu';
import type { Notice } from './Notice';
import { nameOf, stepFor } from './Steps';
import type { Choice } from './usePlaceChoice';

/** Also other tabs find copied steps here. */
const CLIPBOARD = 'mageos-workflows-steps';

/** So many deleted steps are called by name. */
const NAMES = 6;

const stored = (): Clip | null => parseClip(localStorage.getItem(CLIPBOARD) ?? '');

interface Page {
  doc: Doc;
  shop: Shop;
  selected: string[];
  isFormOpen: boolean;
  /** Nothing can be changed. */
  locked: boolean;
  change: DocHistory['change'];
  select: (ids: string[], open: boolean) => void;
  /** Gives a card the keyboard once the page shows the change. */
  focusNext: (card: string) => void;
  say: (notice: Notice) => void;
  /** A question next to a card. */
  askAt: (id: string, title: string, choices: Command[]) => void;
  /** Something new could go to several places. */
  choose: (choice: Choice) => void;
}

/** A point, behind a step, or null: the merchant says where. */
type Place = Point | { after: string } | null;

export interface Steps {
  setGraph: (next: Graph, field?: string) => void;
  /** Why this step can't go there, or undefined. */
  blockedAt: (key: string, point: Point) => string | undefined;
  /** The same for steps that are moved. */
  whyNotMove: (ids: string[]) => WhyNot;
  /** Returns the new step. */
  add: (key: string, point: Point) => string;
  /** The place for a new step when nobody chose one. */
  findPlace: (key: string, run: (point: Point) => void) => void;
  /** Why copied steps can't go there. */
  whyNotPaste: (clip: Clip) => WhyNot;
  /** @param keep the path that stays, see removeStep() */
  remove: (ids: string[], keep?: string | null) => void;
  move: (ids: string[], direction: 1 | -1) => void;
  duplicate: (ids: string[]) => void;
  /** One entry for the menu, or two for a step with paths. */
  duplicateChoices: (ids: string[]) => Command[];
  /** What was copied or cut last. */
  stored: () => Clip | null;
  copy: (ids: string[]) => Clip | null;
  cut: (ids: string[]) => Clip | null;
  paste: (clip: Clip | null, place: Place) => void;
}

function notInLoops(key: string): string {
  if (key === 'foreach') return t('Only two levels of loops are allowed. Move this loop out one level.');
  if (key === 'action:flow.run_code') return t('Run the function before the loop and use its results inside.');
  return t('Waiting steps aren’t possible inside a loop.');
}

/** Adding, deleting, copying and moving steps, with everything that is said about it. */
export function useSteps({ doc, shop, selected, isFormOpen, locked, change, select, focusNext, say, askAt, choose }: Page): Steps {
  const { graph, meta } = doc;
  const { config, catalog, titleOf, recordTypes, everywhere } = shop;
  const setGraph = useCallback((next: Graph, field?: string): void => change((d) => ({ ...d, graph: next, notes: keepNotes(d.notes, d.graph, next) }), field), [change]);

  // A loop added before the shop answered gets its list as soon as it does
  const newLoop = useRef<string | null>(null);
  useEffect(() => {
    const id = newLoop.current;
    if (id !== null && catalog !== EMPTY_CATALOG) {
      newLoop.current = null;
      if (findStep(graph, id)?.data.step.list === '') {
        setGraph(withLikelyList(graph, id, config, catalog.variables), `${id}.list`);
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [catalog]);

  const inOrder = (ids: string[]): string[] => readingOrder(graph).filter((id) => ids.includes(id));
  /** The card above, which keeps the keyboard when these are gone. */
  const above = (ids: string[]): string => incomingPoints(graph, inOrder(ids)[0] ?? '')[0]?.source ?? START;

  const blockedAt = useCallback(
    (key: string, point: Point): string | undefined => {
      if (key === 'stop' && targetAt(graph, point) !== null) {
        return t('Only possible at the end of a path.');
      }
      const loops = loopsAt(graph, point);
      if ((NOT_IN_LOOPS.includes(key) && loops.length > 0) || (key === 'foreach' && loops.length >= 2)) {
        return notInLoops(key);
      }
      const needed = actionOf(config, key.replace(/^action:/, ''))?.applicableEntities ?? [];
      return needed.length === 0 || needed.some((e) => recordTypes(loops).includes(e))
        ? undefined
        : t('Only possible inside the loop.');
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [graph, config, everywhere],
  );

  /** What to say about a place for steps that are moved, by what is in the way there. */
  const objections = (steps: Set<string>): ((point: Point, why: Obstacle | null) => string | null) => {
    const parts = [...steps].flatMap((id) => findStep(graph, id) ?? []);
    /** Says which one it is when there are several. */
    const about = (id: string, alone: string, among: string): string => (steps.size === 1 ? alone : among.replace('%1', titleOf(id)));
    const pausing = parts.find(({ data }) => NOT_IN_LOOPS.includes(stepChoice(data.step)));
    const texts: Record<Obstacle, string> = {
      here: '',
      itself: t('It can’t come after itself.'),
      end: t('Only possible at the end of a path.'),
      loop: pausing ? about(pausing.id, notInLoops(stepChoice(pausing.data.step)), t('“%1” isn’t possible inside a loop.')) : parts.some(({ data }) => data.step.type === 'foreach') ? notInLoops('foreach') : t('Not possible inside a loop.'),
    };
    // Steps for the item of a loop stay inside it
    const bound = parts.flatMap(({ id, data }) => {
      const needed = actionOf(config, data.step.action)?.applicableEntities ?? [];
      const loops = enclosingLoops(graph, id);
      return loops.some((loop) => steps.has(loop)) || !needed.some((e) => recordTypes(loops).includes(e)) ? [] : [{ id, needed }];
    });
    const lost = new Map<string, string | null>();
    return (point, why) => {
      if (why !== null) {
        return texts[why];
      }
      const loops = loopsAt(graph, point);
      const key = loops.join();
      if (!lost.has(key)) {
        const types = recordTypes(loops);
        const first = bound.find(({ needed }) => !needed.some((e) => types.includes(e)));
        lost.set(key, first ? about(first.id, t('Only possible inside the loop.'), t('“%1” is only possible inside the loop.')) : null);
      }
      return lost.get(key) as string | null;
    };
  };
  const whyNotMove = (ids: string[]): WhyNot => {
    const { steps, to } = moving(graph, ids);
    const objection = objections(steps);
    return (point) => {
      const result = to(point);
      return objection(point, typeof result === 'string' ? result : null);
    };
  };

  /**
   * If there's only one likely place it goes there. Otherwise nobody guesses.
   *
   * @param likely the best one first
   */
  const placeOrAsk = (title: string, whyNot: WhyNot, likely: Point[], run: (point: Point) => void): void => {
    const possible = outline(graph).filter((p) => whyNot(p) === null);
    const good = likely.filter((p, i) => whyNot(p) === null && likely.findIndex((o) => pointKey(o) === pointKey(p)) === i);
    if (possible.length === 0) {
      say({ text: outline(graph).map(whyNot).find(Boolean) ?? '', error: true });
    } else if (good.length === 1 || possible.length === 1) {
      run(good[0] ?? possible[0]);
    } else {
      choose({ title, whyNot, first: good[0] ?? possible[0], run });
    }
  };
  /** Into the selected loop as long as it's empty, or behind the selected step. */
  const besideSelected = (): Point[] => {
    const last = selected.length === 1 ? selected[0] : null;
    if (last === null || (last !== START && !findStep(graph, last))) {
      return [];
    }
    const body = { source: last, handle: 'body' };
    return last === START ? [START_POINT] : [...(findStep(graph, last)?.data.step.type === 'foreach' && targetAt(graph, body) === null ? [body] : []), ...placesAfter(graph, last).map(([p]) => p)];
  };

  const findPlace = (key: string, run: (point: Point) => void): void =>
    placeOrAsk(
      t('Where should “%1” go?').replace('%1', nameOf(key, config)),
      (p) => blockedAt(key, p) ?? null,
      [...besideSelected(), ...outline(graph).filter((p) => targetAt(graph, p) === null)],
      run,
    );
  const add = (key: string, point: Point): string => {
    const added = insertStep(graph, stepFor(key, config), point, config);
    if (key === 'foreach') {
      newLoop.current = catalog === EMPTY_CATALOG ? added.id : null;
    }
    setGraph(key === 'foreach' ? withLikelyList(added.graph, added.id, config, catalog.variables) : added.graph);
    return added.id;
  };

  const remove = (ids: string[], keep?: string | null): void => {
    const only = ids.length === 1 ? ids[0] : null;
    const paths = only === null || keep !== undefined ? [] : connectedOutputs(graph, only);
    if (only !== null && paths.length > 1) {
      select([only], isFormOpen);
      const choice = (handle: string | null, look: Pick<Command, 'label' | 'icon' | 'danger'>): Command => {
        const lost = inOrder(removedWith(graph, only, handle));
        const names = lost.slice(0, NAMES).map(titleOf).join(', ');
        const more = lost.length > NAMES ? ` ${t('+%1 more').replace('%1', String(lost.length - NAMES))}` : '';
        return { ...look, hint: lost.length > 0 ? `${t('Also deletes:')} ${names}${more}` : undefined, deletes: [only, ...lost], run: () => remove([only], handle) };
      };
      askAt(only, t('Which path should stay?'), [
        ...paths.map(({ handle }) => choice(handle, { label: `${t('Keep')} “${edgeLabel(handle, findStep(graph, only)?.data.step) || t('what follows')}”`, icon: 'check' })),
        choice(null, { label: t('Delete everything below'), icon: 'trash', danger: true }),
      ]);
      return;
    }
    const next = only === null ? removeSteps(graph, ids) : removeStep(graph, only, keep);
    const gone = graph.nodes.map((n) => n.id).filter((id) => !findStep(next, id));
    if (only === null && gone.length > ids.length) {
      select(gone, false);
      askAt(gone[0], t('The paths of these steps go, too.'), [{ label: t('Delete %1 steps').replace('%1', String(gone.length)), icon: 'trash', danger: true, run: () => remove(gone) }]);
      return;
    }
    focusNext(above(ids));
    setGraph(next);
    select([], false);
    say({ text: plural(graph.nodes.length - next.nodes.length, t('Step deleted.'), t('%1 steps deleted.')), undo: true });
  };

  const move = (ids: string[], direction: 1 | -1): void => {
    const objection = objections(moving(graph, ids).steps);
    // Going past a loop without a word looks like a mistake
    let reason = '';
    const moved = shiftSteps(graph, ids, direction, (point, why) => {
      const text = objection(point, why);
      reason = why === null || why === 'loop' ? (text ?? reason) : reason;
      return text !== null;
    });
    if (moved === null) {
      say({ text: `${reason} ${direction === 1 ? t('There’s no place further down.') : t('There’s no place further up.')}`.trim() });
      return;
    }
    if (reason !== '') {
      say({ text: reason });
    }
    focusNext(focused().id ?? ids[0]);
    setGraph(moved);
  };

  const isOf = (clip: Clip, { step }: Note): boolean => step !== undefined && step in clip.steps;
  /** Names, remarks and notes travel with their steps. */
  const named = (clip: Clip): Clip => ({
    ...clip,
    labels: Object.fromEntries(Object.entries(doc.labels).filter(([id]) => id in clip.steps)),
    notes: doc.notes.filter((note) => isOf(clip, note)),
  });
  const store = (clip: Clip): Clip => {
    const complete = named(clip);
    localStorage.setItem(CLIPBOARD, JSON.stringify(complete));
    return complete;
  };
  const copy = (ids: string[]): Clip | null => {
    const clip = copySteps(graph, inOrder(ids), meta.entityType);
    if (clip === null) {
      return null;
    }
    say({ text: plural(Object.keys(clip.steps).length, t('Step copied.'), t('%1 steps copied.')) });
    return store(clip);
  };
  const unavailable = (): void => say({ text: t('You can only view this step. Ask someone with permission to add it.'), error: true });
  const canInsert = (clip: Clip): boolean => Object.values(clip.steps).every((step) => mayUse(config, step));
  const cut = (ids: string[]): Clip | null => {
    const taken = locked ? null : cutSteps(graph, inOrder(ids), meta.entityType);
    if (taken === null) {
      return null;
    }
    if (!canInsert(taken.clip)) {
      unavailable();
      return null;
    }
    focusNext(above(ids));
    change((d) => ({ ...d, graph: taken.graph, notes: d.notes.filter((note) => !isOf(taken.clip, note)) }));
    select([], false);
    say({ text: plural(Object.keys(taken.clip.steps).length, t('Step cut.'), t('%1 steps cut.')), undo: true });
    return store(taken.clip);
  };

  const whyNotPaste = (clip: Clip): WhyNot => {
    const steps = Object.entries(clip.steps);
    const pausing = steps.find(([, step]) => NOT_IN_LOOPS.includes(stepChoice(step)));
    const levels = loopLevels(clip);
    const title = pausing && (clip.labels?.[pausing[0]]?.title || describeStep(pausing[1], config).title);
    const isEnd = (clip.ends ?? edgeHandles(clip.steps[clip.entry])).length === 0;
    return (point) => {
      const depth = loopsAt(graph, point).length;
      if (levels > 0 && depth + levels > 2) return notInLoops('foreach');
      if (pausing && depth > 0) {
        return steps.length === 1 ? notInLoops(stepChoice(pausing[1])) : t('“%1” isn’t possible inside a loop.').replace('%1', title as string);
      }
      return isEnd && targetAt(graph, point) !== null ? t('Only possible at the end of a path.') : null;
    };
  };
  /** Says where the steps are now. @param verb "pasted" or "duplicated" */
  const placed = (count: number, { source, handle }: Point, isCopy: boolean): string => {
    const step = findStep(graph, source)?.data.step;
    const path = step && handle !== 'next' && edgeHandles(step).length > 1 ? edgeLabel(handle, step) : '';
    const [one, more] = path === ''
      ? isCopy
        ? [t('Step duplicated, after “%2”.'), t('%1 steps duplicated, after “%2”.')]
        : [t('Step pasted after “%2”.'), t('%1 steps pasted after “%2”.')]
      : isCopy
        ? [t('Step duplicated, on the path “%3” of “%2”.'), t('%1 steps duplicated, on the path “%3” of “%2”.')]
        : [t('Step pasted on the path “%3” of “%2”.'), t('%1 steps pasted on the path “%3” of “%2”.')];
    return plural(count, one, more).replace('%2', step ? titleOf(source) : describeTrigger({ ...meta, conditions: null }, config).title).replace('%3', path);
  };
  const insert = (clip: Clip, place: Point[], isCopy: boolean): void => {
    const pasted = pasteSteps(graph, clip, place, config);
    if (pasted === null || keepingLoops(graph, pasted.graph) === null) {
      say({ text: `${t('The copied steps don’t fit here.')} ${whyNotPaste(clip)(place[0]) ?? ''}`.trim(), error: true });
      return;
    }
    const names = Object.keys(clip.steps);
    const labels = Object.fromEntries(names.flatMap((id, i) => (clip.labels?.[id] ? [[pasted.ids[i], clip.labels[id]]] : [])));
    const notes = (clip.notes ?? []).map((note, i) => ({ ...note, id: `${newNoteId()}${i}`, step: pasted.ids[names.indexOf(note.step as string)] }));
    change((d) => ({ ...d, graph: pasted.graph, labels: { ...d.labels, ...labels }, notes: [...d.notes, ...notes] }));
    select(pasted.ids, isFormOpen);
    focusNext(pasted.ids[0]);
    say({ text: placed(pasted.ids.length, place[0], isCopy), undo: true });
  };
  const put = (clip: Clip, place: Place, isCopy: boolean): void => {
    if (!canInsert(clip)) {
      unavailable();
      return;
    }
    const places = place === null ? [] : 'after' in place ? placesAfter(graph, place.after) : [[place]];
    const whyNot = whyNotPaste(clip);
    const possible = outline(graph).filter((p) => whyNot(p) === null);
    if (places.length === 1 || possible.length < 2) {
      insert(clip, places[0] ?? [possible[0] ?? START_POINT], isCopy);
      return;
    }
    const count = Object.keys(clip.steps).length;
    const [first] = Object.values(clip.steps);
    const title = count > 1 ? t('Where should the %1 steps go?').replace('%1', String(count)) : t('Where should “%1” go?').replace('%1', Object.values(clip.labels ?? {})[0]?.title || describeStep(first, config).title);
    // With nothing chosen, the end of the workflow may be far away
    choose({ title, whyNot, first: places[0]?.[0] ?? START_POINT, run: (point) => insert(clip, [point], isCopy) });
  };
  const paste: Steps['paste'] = (clip, place) => {
    if (clip !== null && !locked) {
      const last = inOrder(selected).pop();
      put(clip, place ?? (last === undefined ? null : { after: last }), false);
    }
  };

  /** A check or split can be copied with everything on its paths. */
  const hasPaths = (id: string): boolean => findStep(graph, id)?.data.step.type !== 'foreach' && stepsWith(graph, [id]).size > 1;
  const duplicateNow = (ids: string[], alone?: boolean): void => {
    const chosen = inOrder(ids);
    const clip = copySteps(graph, chosen, meta.entityType, alone);
    if (clip) {
      put(named(clip), { after: chosen[chosen.length - 1] }, true);
    }
  };
  const duplicateChoices = (ids: string[]): Command[] => {
    if (ids.some((id) => {
      const step = findStep(graph, id)?.data.step;
      return step && !mayUse(config, step);
    })) return [];
    return ids.length === 1 && hasPaths(ids[0])
      ? [
          { label: t('Duplicate only this step'), icon: 'copy', run: () => duplicateNow(ids, true) },
          { label: t('Duplicate with its paths'), icon: 'copy', run: () => duplicateNow(ids, false) },
        ]
      : [{ label: t('Duplicate'), icon: 'copy', keys: 'Ctrl+D', run: () => duplicateNow(ids) }];
  };
  const duplicate = (ids: string[]): void => {
    const choices = duplicateChoices(ids);
    if (!choices.length) {
      unavailable();
    } else if (choices.length > 1) {
      askAt(ids[0], titleOf(ids[0]), choices);
    } else {
      choices[0].run();
    }
  };

  return { setGraph, blockedAt, whyNotMove, whyNotPaste, findPlace, add, remove, move, duplicate, duplicateChoices, stored, copy, cut, paste };
}
