/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { deciderOf } from '../approvalFields';
import { labelForValue, parseMultiValue } from '../multiValue';
import { formOf } from '../steps';
import type { ConfigField, ConfigFieldOption, MountConfig, StepNode } from '../types';
import { fetchOptions } from './api';

/**
 * Names of what was chosen from the long lists of the shop: "15% off" for the
 * discount 7. Cards need them deep inside plain functions, so this is a registry
 * like the names of conditions. Null: the shop doesn't have it any more.
 */
const names = new Map<string, string | null>();

interface Chosen {
  source: string;
  value: string;
}

const keyOf = ({ source, value }: Chosen): string => `${source} ${value}`;

export const optionName = (source: string, value: string): string | null => names.get(keyOf({ source, value })) ?? null;

export function rememberOption(source: string, { value, label }: ConfigFieldOption): void {
  names.set(keyOf({ source, value: String(value) }), label);
}

export function resetOptionNames(): void {
  names.clear();
}

/** What a field of a step has chosen from such a list, one or several. */
export function chosenIn(field: ConfigField, value: unknown): string[] {
  return field.options_search ? parseMultiValue(value).filter((v) => !v.includes('{{')) : [];
}

export function usedOptions(steps: StepNode[], config: MountConfig): Chosen[] {
  const used = steps.flatMap((step): Chosen[] => {
    const decider = step.type === 'approval' && config.approvalsAvailable ? deciderOf(step.config ?? {}) : null;
    return decider !== null
      ? [decider]
      : formOf(config, step.action).flatMap((field) => chosenIn(field, step.config?.[field.name]).map((value) => ({ source: field.options_search?.source ?? '', value })));
  });
  return [...new Map(used.map((chosen) => [keyOf(chosen), chosen])).values()];
}

/** One request at a time, like the names of conditions. */
export async function loadOptionNames(config: MountConfig, used: Chosen[]): Promise<void> {
  for (const chosen of used.filter((c) => !names.has(keyOf(c)))) {
    names.set(keyOf(chosen), labelForValue(await fetchOptions(config, chosen.source, chosen.value), chosen.value));
  }
}
