/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import { formOf } from '../steps';
import type { MountConfig, StepNode } from '../types';

/** {{ secrets.erp }} or {% if secrets.erp %}, like Parser::usesSecrets() of the engine. */
const STORED_KEY = /\{[{%](?:(?![}%]\}).)*(?<![\w.])secrets\s*[.[]/s;

/** Only people with a permission of its own may change a step that uses a stored key. The server checks it again. */
export function isLocked(config: MountConfig, step: StepNode): boolean {
  if (config.grants.secrets) {
    return false;
  }
  const settings = step.config ?? {};
  const form = formOf(config, step.action);
  return (
    areLocked(config, JSON.stringify([settings, step.conditions_serialized, step.cases])) ||
    form.some((f) => f.type === 'secret' && String(settings[f.name] ?? '') !== '')
  );
}

export function areLocked(config: MountConfig, conditions: string | null): boolean {
  return !config.grants.secrets && STORED_KEY.test(conditions ?? '');
}

/**
 * The server answers with the same sentences.
 *
 * @param title null for the start of the workflow
 */
export function lockedText(title: string | null): string {
  if (title === null) {
    return t('The start of this workflow uses a stored key. Only people with the permission "Manage Connections, Passwords and Keys" can change it.');
  }
  return t('Step "%1" uses a stored key. Only people with the permission "Manage Connections, Passwords and Keys" can change it.').replace('%1', title);
}
