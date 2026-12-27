/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useState } from 'react';
import { edgeLabel } from '../edges';
import type { Described } from '../flow/describe';
import { findStep, START } from '../flow/flow';
import { focusCard } from '../flow/focus';
import { t } from '../i18n';
import type { Graph } from '../types';
import { Icon } from './icons';
import { CommandMenu, type Command } from './Menu';

interface Props {
  graph: Graph;
  order: string[];
  cards: Record<string, Described>;
  onOpen: (id: string) => void;
}

/** Make a wide approval or a long template readable without zooming and panning. */
export function TemplateSteps(props: Props): JSX.Element {
  const [anchor, setAnchor] = useState<HTMLButtonElement | null>(null);
  return (
    <>
      <button
        type="button" className="wfe-button wfe-tools__list" aria-haspopup="menu" aria-expanded={anchor !== null}
        aria-label={t('Steps')} title={t('Steps')} onClick={(event) => setAnchor(anchor ? null : event.currentTarget)}
      >
        <Icon name="list" size={16} />
        <span>{t('Steps')}</span>
      </button>
      {anchor && <CommandMenu above anchor={anchor} label={t('Steps')} commands={[entries(props)]} onClose={() => setAnchor(null)} />}
    </>
  );
}

/** Only collect paths while the list is open. A shared step can have several ways in. */
function entries({ graph, order, cards, onOpen }: Props): Command[] {
  const numbers = new Map(order.map((id, index) => [id, index + 1]));
  const paths = new Map<string, string[]>();
  for (const { source, sourceHandle, target } of graph.edges) {
    const number = numbers.get(source);
    if (number === undefined) continue;
    const step = findStep(graph, source)?.data.step;
    const outcome = step?.type === 'foreach' && sourceHandle === 'next' ? t('Afterwards') : edgeLabel(sourceHandle, step);
    const from = t('From step %1').replace('%1', String(number));
    const hints = paths.get(target) ?? [];
    hints.push([outcome, from].filter(Boolean).join(' · '));
    paths.set(target, hints);
  }
  return [START, ...order].map((id, index) => ({
    icon: cards[id].icon,
    label: id === START ? t('Start') + ' · ' + cards[id].title : index + '. ' + cards[id].title,
    hint: paths.get(id)?.join(' / '),
    run: () => {
      onOpen(id);
      focusCard(id);
    },
  }));
}
