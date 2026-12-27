/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useState } from 'react';
import { toDefinition } from '../mapping';
import { outputSettings } from '../steps';
import type { Graph, MountConfig, StepNode } from '../types';
import { findStep } from './flow';
import { bodyOf, persist, send } from './http';
import { expiredAt } from './waitPaths';
import { enclosingLoops, stepsBefore, type Variable } from './variables';

/**
 * What single steps can use on top of the trigger: results of earlier steps
 * and the current item of a loop. Only the server knows their names and
 * samples. Asked again when something before the step changes, not when the
 * step itself is edited.
 */
export function useStepVariables(
  config: MountConfig,
  fields: { triggerType: string; triggerRef: string; entityType: string },
  graph: Graph,
  steps: string[],
): Record<string, Variable[]> {
  /** By signature. Null: the shop didn't say, so what the page knows on its own has to do. */
  const [known, setKnown] = useState<Record<string, Variable[] | null>>({});
  const wanted = steps.flatMap((id) => {
    const key = findStep(graph, id) === undefined ? null : signature(graph, id, fields);
    return key === null ? [] : [{ id, key }];
  });
  // One after the other: a shop answers only a few requests of a person at once. The selected step comes first
  const next = [...wanted].reverse().find(({ key }) => !(key in known));

  useEffect(() => {
    if (next === undefined || !config.endpoints.variables) {
      return undefined;
    }
    let current = true;
    const found = (variables: Variable[] | null): void => setKnown((k) => ({ ...k, [next.key]: variables }));
    const timer = setTimeout(() => {
      persist(() => load(config, fields, graph, next.id), () => current).then(found, () => current && found(null));
    }, 150);
    return () => {
      current = false;
      clearTimeout(timer);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [next?.key, config.endpoints.variables]);

  const keys = wanted.map(({ key }) => key).join('\n');
  return useMemo(
    () => Object.fromEntries(wanted.flatMap(({ id, key }) => (known[key] ? [[id, known[key]]] : []))),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [keys, known],
  );
}

/** Null when only the trigger's values are there to use. */
function signature(graph: Graph, id: string, fields: object): string | null {
  const expired = expiredAt(graph, id);
  const before = stepsBefore(graph, id).filter((b) => !expired.has(b)).map((b) => {
    const step = (findStep(graph, b) as { data: { step: StepNode } }).data.step;
    return [b, step.type, step.action, step.list, outputSettings(step)];
  });
  return before.length === 0 ? null : JSON.stringify([id, fields, before, enclosingLoops(graph, id)]);
}

async function load(config: MountConfig, fields: { triggerType: string; triggerRef: string; entityType: string }, graph: Graph, id: string): Promise<Variable[]> {
  const { variables } = await bodyOf(
    send<{ variables: Variable[] }>(config, config.endpoints.variables, {
      trigger_type: fields.triggerType,
      trigger_ref: fields.triggerRef,
      entity_type: fields.entityType,
      step_key: id,
      definition: JSON.stringify(skeleton(graph)),
    }),
  );
  return variables.filter((v) => /^(steps|item|loop)\b/.test(v.path));
}

/** Keep only the settings that decide which outputs are available. */
function skeleton(graph: Graph): object {
  const { ui: _, ...definition } = toDefinition(graph);
  const settings: Record<string, object> = {
    delay: { duration: 'PT1H' },
    wait: { event: 'any', timeout: 'PT1H' },
    approval: { title: 'any', timeout: 'PT1H' },
  };
  return {
    ...definition,
    steps: Object.fromEntries(
      Object.entries(definition.steps).map(([key, step]) => [
        key,
        {
          ...step,
          ...(step.config ? { config: {
            ...(settings[step.type] ?? outputSettings(step)),
            ...(step.type === 'delay' && step.config.follow_changes ? { follow_changes: true } : {}),
          } } : {}),
          ...(step.type === 'foreach' ? { list: step.list || 'trigger.items' } : {}),
        },
      ]),
    ),
  };
}
