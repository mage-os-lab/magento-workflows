/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { loadConditionLabels } from '../conditionLabels';
import { useSegments } from './useSegments';
import { isSegmentStart } from './segmentRules';
import { t } from '../i18n';
import { useSame } from '../same';
import type { MountConfig, WorkflowMeta } from '../types';
import type { Api } from './api';
import { describeStep, setScheduleText, usedConditions, withOwnName, type Described } from './describe';
import type { Doc } from './doc';
import { findStep, START } from './flow';
import { persist } from './http';
import { loadOptionNames, usedOptions } from './optionNames';
import { useUnknownValues } from './unknown';
import { useStepVariables } from './useStepVariables';
import { allVariables, EMPTY_CATALOG, fetchCatalog, loopRecordTypes, setVariableLabels, variablesFor, type Catalog, type Variable } from './variables';

export interface Shop {
  /** A new object as soon as names arrive, so the cards pick them up. */
  config: MountConfig;
  catalog: Catalog;
  /** The schedule in words. */
  schedule: string | null;
  describe: (id: string) => Described;
  titleOf: (id: string) => string;
  /** What the open form can use. */
  variables: Variable[];
  /** Values in the workflow that the shop doesn't have. */
  unknown: string[];
  /** What a step can work on: the record, and inside loops their items. */
  recordTypes: (loops: string[]) => string[];
  /** The same for any place of the workflow. */
  everywhere: string[];
  /** For a password or key that was just stored. */
  addSecret: (name: string) => void;
}

/**
 * What the shop says about the data of a workflow: which values there are and
 * how everything is called. It arrives bit by bit, long after the first drawing.
 *
 * @param open the step whose form is open or could be
 */
export function useShop(api: Api, mounted: MountConfig, workflow: WorkflowMeta, doc: Doc, open: string | null): Shop {
  const { graph, meta } = doc;
  const segments = useSegments(mounted,
    isSegmentStart(meta.triggerRef) || graph.nodes.some((node) => node.data.step.action === 'data.customer_segment'),
  );
  const [catalog, setCatalog] = useState<Catalog>(EMPTY_CATALOG);
  const [labels, setLabels] = useState(0);
  const [schedule, setSchedule] = useState<string | null>(null);
  const [secrets, setSecrets] = useState(mounted.secrets);
  const addSecret = useCallback((name: string): void => setSecrets((s) => [...s, name]), []);
  useEffect(() => {
    let current = true;
    void persist(() => fetchCatalog(mounted, meta), () => current).then(
      (c) => current && setCatalog(c),
      () => undefined,
    );
    return () => {
      current = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [mounted, meta.triggerType, meta.triggerRef, meta.entityType]);
  const used = useSame(useMemo(() => usedConditions(doc.conditions, graph.nodes.map((n) => n.data.step), meta.entityType), [doc.conditions, graph, meta.entityType]));
  useEffect(() => {
    let current = true;
    void persist(() => loadConditionLabels(mounted, used), () => current)
      .catch(() => undefined) // some names may have arrived
      .then(() => current && setLabels((n) => n + 1));
    return () => {
      current = false;
    };
  }, [mounted, used]);
  const chosen = useSame(useMemo(() => usedOptions(graph.nodes.map((n) => n.data.step), mounted), [graph, mounted]));
  useEffect(() => {
    let current = true;
    if (chosen.length > 0) {
      void persist(() => loadOptionNames(mounted, chosen), () => current)
        .catch(() => undefined)
        .then(() => current && setLabels((n) => n + 1));
    }
    return () => {
      current = false;
    };
  }, [mounted, chosen]);
  useEffect(() => {
    if (meta.triggerType !== 'schedule') {
      return undefined;
    }
    let current = true;
    const timer = setTimeout(() => {
      persist(() => api.schedule(meta.triggerRef, meta.websiteIds), () => current).then(
        (p) => {
          if (current) {
            setScheduleText(meta.triggerRef, p.description || t('On a schedule'));
            setSchedule(p.valid ? p.description : null);
          }
        },
        () => undefined,
      );
    }, 300);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [api, meta.triggerType, meta.triggerRef, meta.websiteIds]);
  const config = useMemo<MountConfig>(
    () => ({ ...mounted, secrets, segments, workflow: { ...workflow, websiteIds: meta.websiteIds }, scheduleDescription: schedule }),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [mounted, secrets, segments, schedule, labels, catalog, meta.websiteIds],
  );

  const describe = useCallback(
    (id: string): Described => withOwnName(describeStep(findStep(graph, id)?.data.step ?? { type: 'stop' }, config), doc.labels[id]?.title),
    [graph, doc.labels, config],
  );
  const titleOf = useCallback((id: string): string => describe(id).title, [describe]);
  const step = open === START ? null : open;
  const loops = useMemo(() => graph.nodes.filter((n) => n.data.step.type === 'foreach').map((n) => n.id), [graph]);
  const known = useStepVariables(config, meta, graph, step === null ? loops : [...new Set([...loops, step])]);
  const everyValue = useMemo(() => allVariables(catalog, graph, config, titleOf), [catalog, graph, config, titleOf]);
  const items = useRef<Record<string, Variable>>({});
  const variables = useMemo(() => {
    const all = variablesFor(catalog, graph, step, config, titleOf, step === null ? undefined : known[step]);
    // What is known about the item of a loop stays known when another step is opened
    items.current = { ...items.current, ...Object.fromEntries(all.filter((v) => v.path.startsWith('item.')).map((v) => [v.path, v])) };
    setVariableLabels([...everyValue, ...Object.values(items.current), ...all]);
    return all;
  }, [catalog, graph, step, config, titleOf, known, everyValue]);
  const unknown = useUnknownValues(config, doc, catalog);
  const recordTypes = (insideLoops: string[]): string[] => [
    ...new Set([meta.entityType, ...loopRecordTypes(graph, insideLoops, (loop) => [...catalog.variables, ...(known[loop] ?? [])])]),
  ];
  return { config, catalog, schedule, describe, titleOf, variables, unknown, recordTypes, everywhere: useSame(recordTypes(loops)), addSecret };
}
