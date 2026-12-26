/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useState } from 'react';
import { splitTypeSpec } from '../conditionTree';
import { loadNodeMeta } from '../conditionsClient';
import { t } from '../i18n';
import type { MountConfig } from '../types';
import { fetchOptions } from './api';
import type { Doc } from './doc';
import { isStranger, references } from './references';
import { variableLabel, type Catalog, type Variable } from './variables';

/**
 * Values a workflow uses although its start doesn't have them, such as the
 * customer's email in a workflow for gift cards, or that nobody knows. They
 * would stay empty. The same for passwords and keys that aren't stored here.
 */

const isKey = (path: string): boolean => path.startsWith('secrets.');

/** A workflow that collects events gets these, and one for related records knows what started it. The start alone doesn't say so. */
const isAdded = (path: string, workflow: MountConfig['workflow']): boolean =>
  (Boolean(workflow?.aggregation) && /^trigger\.(batch|count|overflow|window|items)(\.|$)/.test(path)) || (Boolean(workflow?.fanOutRelation) && /^trigger\.origin(\.|$)/.test(path));

export function unknownValues(paths: readonly string[], variables: readonly Variable[], keys: readonly string[], workflow: MountConfig['workflow'] = null): string[] {
  const known = (path: string): boolean =>
    // The list of values doesn't go deeper
    path.split('.').length > 4 ||
    variables.some((v) => v.path === path || v.path.startsWith(`${path}.`) || (v.type === 'list' && path.startsWith(`${v.path}.`)));
  return [...new Set(paths)].filter(
    (path) => isStranger(path) || (isKey(path) ? !keys.includes(variableLabel(path)) : path.startsWith('trigger.') && !known(path) && !isAdded(path, workflow)),
  );
}

/** Values with a similar name, the best one first. */
export function similarValues(path: string, variables: readonly Variable[]): Variable[] {
  const words = (text: string): string[] => [...new Set(text.toLowerCase().split(/[^a-z0-9]+/))].filter((w) => w.length > 2 && w !== 'trigger');
  const wanted = words(path);
  const score = (v: Variable): number => {
    const own = words(`${v.path} ${v.label}`);
    // The last word of a code says most: customer_email is an email
    const shared = wanted.map((w, i): number => (own.includes(w) ? 1 : own.some((o) => o.includes(w) || w.includes(o)) ? 0.6 : 0) * (i === wanted.length - 1 ? 2 : 1));
    return shared.reduce((sum, s) => sum + s, 0) / (wanted.length + 1) - own.length / 100;
  };
  return variables
    .filter((v) => v.common && v.type === 'text' && v.path.startsWith('trigger.'))
    .map((v) => ({ v, rank: score(v) }))
    .filter(({ rank }) => rank > 0.2)
    .sort((a, b) => b.rank - a.rank)
    .slice(0, 3)
    .map(({ v }) => v);
}

export function unknownText(path: string, variables: readonly Variable[]): string {
  if (isKey(path)) {
    return t('The password or key “%1” isn’t stored in this shop.').replace('%1', variableLabel(path));
  }
  const [best] = similarValues(path, variables);
  return `${t('“%1” isn’t known with this start and may stay empty.').replace('%1', variableLabel(path))} ${best ? t('Try “%1”.').replace('%1', best.label) : t('Pick another value.')}`;
}

// Needed deep inside texts, like the labels of variables
let current: readonly string[] = [];

export function isUnknown(path: string): boolean {
  return current.includes(path);
}

function setUnknownValues(paths: readonly string[]): void {
  current = paths;
}

/** Records with fields of the shop's own, and where they are listed. */
const ATTRIBUTES: Record<string, string> = { catalog_product: 'product_attributes', catalog_category: 'category_attributes', customer: 'customer_attributes' };

/** The others may be a field that the newest record doesn't have. */
const isCertain = (path: string): boolean => isStranger(path) || isKey(path);

/** The newest product may have no weight, but others do. */
async function isField(config: MountConfig, entityType: string, code: string): Promise<boolean> {
  const root = await loadNodeMeta(config, entityType, '');
  if ((root?.new_children ?? []).some((group) => group.options.some((o) => splitTypeSpec(o.value).attribute === code))) {
    return true;
  }
  const source = ATTRIBUTES[entityType];
  return source !== undefined && (await fetchOptions(config, source, code)).some((o) => o.value === code);
}

export function useUnknownValues(config: MountConfig, doc: Doc, catalog: Catalog): string[] {
  const { entityType } = doc.meta;
  const [fields, setFields] = useState<Record<string, boolean>>({});
  const candidates = useMemo(
    () =>
      unknownValues([{ conditions_serialized: doc.conditions }, ...doc.graph.nodes.map((n) => n.data.step)].flatMap(references), catalog.variables, config.secrets, config.workflow).filter(
        (path) => catalog.complete || isCertain(path),
      ),
    [doc.conditions, doc.graph, catalog, config.secrets, config.workflow],
  );
  const next = candidates.filter((path) => !isCertain(path)).map((path) => `${entityType}/${path}`).find((key) => !(key in fields));
  useEffect(() => {
    if (next === undefined) {
      return;
    }
    const found = (isKnown: boolean): void => setFields((f) => ({ ...f, [next]: isKnown }));
    // Without an answer nobody gets a wrong warning
    isField(config, entityType, next.slice(`${entityType}/trigger.`.length)).then(found, () => found(true));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [next]);
  const unknown = useMemo(() => candidates.filter((path) => isCertain(path) || fields[`${entityType}/${path}`] === false), [candidates, fields, entityType]);
  setUnknownValues(unknown);
  return unknown;
}
