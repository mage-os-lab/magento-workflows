/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { findStep, primaryHandle, setTarget, START, START_POINT, stepsWith, targetAt, type Clip, type Point } from '../flow/flow';
import { plural, t } from '../i18n';
import type { Graph } from '../types';
import type { MenuTarget } from './FlowCanvas';
import type { Command } from './Menu';
import type { Steps } from './useSteps';

interface Page {
  graph: Graph;
  locked: boolean;
  steps: Steps;
  titleOf: (id: string) => string;
  select: (ids: string[], open: boolean) => void;
  edit: (id: string) => void;
  /** Opens the list of steps. */
  addAt: (point: Point) => void;
  help: Command;
}

/** For other workflows, also after a click in the menu. */
function share(clip: Clip | null): void {
  if (clip) {
    void navigator.clipboard?.writeText(JSON.stringify(clip)).catch(() => undefined);
  }
}

/**
 * What a right click offers: on a step, a line, a "+" or the empty canvas.
 *
 * @param ids the steps it's about, more than the target when several are selected
 */
export function contextMenu(target: MenuTarget, ids: string[], page: Page): { title?: string; commands: Command[][] } {
  if ('id' in target && target.id !== START) {
    const all = stepsWith(page.graph, ids).size;
    const title = all > ids.length ? t('%1 steps, %2 with their paths').replace('%1', String(ids.length)).replace('%2', String(all)) : plural(ids.length, t('1 step'), t('%1 steps'));
    return { title: ids.length > 1 ? title : page.titleOf(target.id), commands: forSteps(target.id, ids, page) };
  }
  if ('point' in target) {
    return { commands: forPlace(target.point, page) };
  }
  return { commands: 'id' in target ? forStart(page) : forCanvas(target, page) };
}

function forSteps(id: string, ids: string[], { graph, locked, steps, edit, addAt }: Page): Command[][] {
  const all = ids.length === 1 ? stepsWith(graph, ids).size : 1;
  const hint = all > 1 ? plural(all - 1, t('With the step in it'), t('With the %1 steps in it')) : undefined;
  const copy: Command = { label: t('Copy'), hint, icon: 'copy', keys: 'Ctrl+C', run: () => share(steps.copy(ids)) };
  if (locked) {
    return [[{ label: t('Open'), icon: 'pencil', keys: 'Enter', run: () => edit(id) }, copy]];
  }
  const clip = steps.stored();
  const step = findStep(graph, id)?.data.step;
  const handle = step ? primaryHandle(step) : null;
  const single: Command[] = [{ label: t('Edit'), icon: 'pencil', keys: 'Enter', run: () => edit(id) }];
  if (handle !== null) {
    single.push({ label: t('Add a step after this one'), icon: 'plus', keys: '+', run: () => addAt({ source: id, handle }) });
  }
  return [
    ids.length > 1 ? [] : single,
    [
      { label: t('Cut'), hint, icon: 'cut', keys: 'Ctrl+X', run: () => share(steps.cut(ids)) },
      copy,
      { label: t('Paste after this step'), icon: 'paste', keys: 'Ctrl+V', disabled: clip === null, run: () => steps.paste(clip, { after: id }) },
      ...steps.duplicateChoices(ids),
    ],
    [
      { label: t('Move up'), icon: 'arrowUp', keys: 'Alt+Up', run: () => steps.move(ids, -1) },
      { label: t('Move down'), icon: 'arrowDown', keys: 'Alt+Down', run: () => steps.move(ids, 1) },
    ],
    [{ label: t('Delete'), icon: 'trash', keys: 'Delete', danger: true, run: () => steps.remove(ids) }],
  ];
}

function forStart({ locked, steps, edit, addAt }: Page): Command[][] {
  const clip = locked ? null : steps.stored();
  return [
    [{ label: locked ? t('Open') : t('Edit'), icon: 'pencil', keys: 'Enter', run: () => edit(START) }],
    locked
      ? []
      : [
          { label: t('Add a step after this one'), icon: 'plus', run: () => addAt(START_POINT) },
          { label: t('Paste after this step'), icon: 'paste', disabled: clip === null, run: () => steps.paste(clip, START_POINT) },
        ],
  ];
}

function forPlace(point: Point, { graph, locked, steps, addAt }: Page): Command[][] {
  if (locked) {
    return [];
  }
  const clip = steps.stored();
  const why = clip === null ? null : steps.whyNotPaste(clip)(point);
  const isLine = targetAt(graph, point) !== null && point.source !== START;
  return [
    [
      { label: t('Add a step here'), icon: 'plus', run: () => addAt(point) },
      { label: t('Paste here'), icon: 'paste', disabled: clip === null || why !== null, hint: why ?? undefined, run: () => steps.paste(clip, point) },
    ],
    isLine ? [{ label: t('Remove this connection'), icon: 'close', danger: true, run: () => steps.setGraph(setTarget(graph, point, null)) }] : [],
  ];
}

function forCanvas({ note, fit }: { note: () => void; fit: () => void }, { graph, locked, steps, select, help }: Page): Command[][] {
  const clip = locked ? null : steps.stored();
  return [
    locked
      ? []
      : [
          { label: t('Paste'), icon: 'paste', keys: 'Ctrl+V', disabled: clip === null, run: () => steps.paste(clip, null) },
          { label: t('Select all steps'), icon: 'frame', keys: 'Ctrl+A', disabled: graph.nodes.length === 0, run: () => select(graph.nodes.map((n) => n.id), false) },
          { label: t('Add a note here'), icon: 'note', run: note },
        ],
    [{ label: t('Show everything'), icon: 'fit', run: fit }, help],
  ];
}
