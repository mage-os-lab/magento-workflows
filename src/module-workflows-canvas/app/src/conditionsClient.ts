/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { MountConfig } from './types';
import { splitTypeSpec, type NodeMeta } from './conditionTree';
import { ask } from './flow/http';

/**
 * What the shop's condition classes can check. GET data/conditionMeta describes
 * one kind of condition: its fields, comparisons, value lists and what can be
 * added below it. Conditions of other extensions show up without any change
 * here. Cached until the page is left.
 *
 * A workflow can still contain conditions of an extension that was switched
 * off. The shop knows nothing about them, so it isn't asked.
 */

/** By record and kind of condition, "" is the group everything starts with. Null: the shop doesn't have it. */
const answers = new Map<string, Record<string, NodeMeta | null>>();
const pending = new Map<string, Promise<NodeMeta | null>>();

export function resetConditionMetaCache(): void {
  answers.clear();
  pending.clear();
}

/** Everything the shop has said about the conditions of a record so far. */
export function knownNodeMetas(entityType: string): Record<string, NodeMeta | null> {
  return answers.get(entityType) ?? {};
}

/** Whether the shop has this kind of record, or this step that gets data. */
export function hasConditions(config: MountConfig, entityType: string): boolean {
  return entityType.startsWith('data.') ? entityType in config.actions : config.workflowOptions.entityTypes.some((o) => o.value === entityType);
}

/**
 * What a kind of condition can check, or null when the shop doesn't have it.
 * Fails when there is no answer, so nobody takes a lost connection for a
 * condition that is gone.
 */
export async function loadNodeMeta(config: MountConfig, entityType: string, type: string): Promise<NodeMeta | null> {
  if (!hasConditions(config, entityType) || (type !== '' && !(await isOffered(config, entityType, type)))) {
    return null;
  }
  return fetchNodeMeta(config, entityType, type);
}

/** Looks through the menus, from the top down. Usually they are loaded already. */
async function isOffered(config: MountConfig, entityType: string, type: string): Promise<boolean> {
  // Not in the menu any more, but existing workflows use it
  if (type.endsWith('\\TriggerData')) {
    return true;
  }
  const root = await fetchNodeMeta(config, entityType, '');
  if (root?.type === type) {
    return true;
  }
  const offers = (meta: NodeMeta | null): Array<{ type: string; attribute: string | null }> =>
    [...(meta?.new_children ?? []), ...(meta?.relations ?? []).flatMap((r) => r.new_children ?? [])].flatMap((g) => g.options.map((o) => splitTypeSpec(o.value)));
  if (Object.values(knownNodeMetas(entityType)).some((meta) => offers(meta).some((offer) => offer.type === type))) {
    return true;
  }
  const seen = new Set<string>();
  const queue = offers(root);
  for (let offer = queue.shift(); offer !== undefined; offer = queue.shift()) {
    if (offer.type === type) {
      return true;
    }
    // Only groups have a menu of their own
    if (offer.attribute === null && !seen.has(offer.type)) {
      seen.add(offer.type);
      queue.push(...offers(await fetchNodeMeta(config, entityType, offer.type)));
    }
  }
  return false;
}

/** Ten conditions of one kind ask once. An answer is kept until the page is left, also a "no". */
async function fetchNodeMeta(config: MountConfig, entityType: string, type: string): Promise<NodeMeta | null> {
  const known = knownNodeMetas(entityType);
  if (type in known) {
    return known[type];
  }
  const key = `${entityType} ${type}`;
  const request = pending.get(key) ?? requestNodeMeta(config, entityType, type).finally(() => pending.delete(key));
  pending.set(key, request);
  return request;
}

async function requestNodeMeta(config: MountConfig, entityType: string, type: string): Promise<NodeMeta | null> {
  const { status, body } = await ask<{ node?: NodeMeta }>(config.endpoints.conditionMeta, { entity_type: entityType, ...(type === '' ? {} : { node_type: type }) });
  const node = body.node ?? null;
  // 4xx: the shop doesn't know it. Everything else may be over in a moment
  if (node === null && (status < 400 || status >= 500)) {
    throw new Error(body.error);
  }
  answers.set(entityType, { ...knownNodeMetas(entityType), [type]: node, ...(node === null ? {} : { [node.type]: node }) });
  return node;
}
