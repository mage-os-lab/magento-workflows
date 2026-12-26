/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { WorkflowMeta } from './types';

/** What can be changed besides the steps and conditions. */
export interface EditableMeta {
  name: string;
  status: number;
  entityType: string;
  triggerType: string;
  triggerRef: string;
  websiteIds: number[];
}

export function initMeta(workflow: WorkflowMeta | null): EditableMeta {
  return {
    name: workflow?.name ?? '',
    status: workflow?.status ?? 0,
    entityType: workflow?.entityType ?? '',
    triggerType: workflow?.triggerType ?? 'event',
    triggerRef: workflow?.triggerRef ?? '',
    websiteIds: [...(workflow?.websiteIds ?? [])],
  };
}

/** Toggle one website id in the scope list (kept sorted for a stable payload). */
export function toggleWebsite(ids: readonly number[], id: number, checked: boolean): number[] {
  const rest = ids.filter((x) => x !== id);
  if (checked) {
    rest.push(id);
    rest.sort((a, b) => a - b);
  }
  return rest;
}
