/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { ConfigFieldOption, MountConfig } from './types';

/**
 * Reads the bootstrap config from the mount element's data-config attribute —
 * the ONLY channel from PHP to JS (CSP: no inline script). Pure and DOM-light
 * so it is unit-testable in jsdom.
 */
export function readMountConfig(el: Element | null): MountConfig | null {
  if (!el) {
    return null;
  }
  const raw = el.getAttribute('data-config');
  if (!raw) {
    return null;
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    return null;
  }
  if (!parsed || typeof parsed !== 'object') {
    return null;
  }

  const c = parsed as Partial<MountConfig>;
  return {
    workflowId: c.workflowId ?? null,
    executionId: c.executionId ?? null,
    knownSchemaVersion: Number(c.knownSchemaVersion ?? 0),
    grants: {
      manage: Boolean(c.grants?.manage),
      dryRun: Boolean(c.grants?.dryRun),
      ...(Array.isArray(c.grants?.recordEvents) ? { recordEvents: c.grants.recordEvents.filter((v) => typeof v === 'string') } : {}),
      enable: Boolean(c.grants?.enable),
      run: Boolean(c.grants?.run),
      secrets: Boolean(c.grants?.secrets),
    },
    endpoints: {
      executionSteps: String(c.endpoints?.executionSteps ?? ''),
      options: String(c.endpoints?.options ?? ''),
      conditionMeta: String(c.endpoints?.conditionMeta ?? ''),
      ...optionalEndpoints(c.endpoints),
    },
    formKey: String(c.formKey ?? ''),
    ...(c.shop ? { shop: c.shop } : {}),
    ...(c.numbers ? { numbers: c.numbers } : {}),
    ...(c.user ? { user: String(c.user) } : {}),
    ...(c.notices ? { notices: c.notices } : {}),
    ...(c.suggestion ? { suggestion: c.suggestion } : {}),
    run: c.run ?? null,
    workflow: c.workflow ?? null,
    ...(Array.isArray(c.messages) ? { messages: c.messages } : {}),
    template: c.template ?? null,
    workflowOptions: {
      entityTypes: optionList(c.workflowOptions?.entityTypes),
      websites: optionList(c.workflowOptions?.websites),
    },
    i18n:
      c.i18n && typeof c.i18n === 'object' && !Array.isArray(c.i18n)
        ? (c.i18n as Record<string, string>)
        : {},
    actions: c.actions ?? {},
    actionsMeta: Array.isArray(c.actionsMeta) ? c.actionsMeta : [],
    ...(Array.isArray(c.actionsToRead) ? { actionsToRead: c.actionsToRead } : {}),
    triggers: Array.isArray(c.triggers) ? c.triggers : [],
    secrets: Array.isArray(c.secrets) ? c.secrets : [],
    approvalsAvailable: Boolean(c.approvalsAvailable),
    ...(Array.isArray(c.todo) ? { todo: c.todo } : {}),
    ...(Array.isArray(c.templates) ? { templates: c.templates } : {}),
    ...(c.limits ? { limits: c.limits } : {}),
    ...(c.emailActions ? { emailActions: c.emailActions } : {}),
    ...(c.searchWords ? { searchWords: c.searchWords } : {}),
  };
}

/** An endpoint that isn't there hides its button. */
function optionalEndpoints(raw: Partial<MountConfig['endpoints']> | undefined): Partial<MountConfig['endpoints']> {
  return Object.fromEntries(Object.entries(raw ?? {}).filter(([, url]) => typeof url === 'string' && url !== ''));
}

function optionList(value: unknown): ConfigFieldOption[] {
  return Array.isArray(value) ? (value as ConfigFieldOption[]) : [];
}

export const MOUNT_SELECTOR = '[data-role="mageos-workflows-canvas"]';
