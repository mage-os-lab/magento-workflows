/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from './i18n';

const isMac = (): boolean => /Mac|iPhone|iPad/.test(navigator.platform);

/** "Ctrl+Shift+Z" as it is written on the keyboard in front of the person. */
export function keyLabel(keys: string, mac = isMac()): string {
  const names: Record<string, string> = mac
    ? { Ctrl: '⌘', Shift: '⇧', Alt: '⌥', Enter: '↩', Escape: 'esc', Delete: '⌫', Up: '↑', Down: '↓' }
    : { Ctrl: t('Ctrl'), Shift: t('Shift'), Alt: t('Alt'), Enter: t('Enter'), Escape: t('Esc'), Delete: t('Del'), Up: '↑', Down: '↓' };
  // The last one may be "+" itself
  const parts = keys.split(/\+(?=.)/);
  return parts.map((part) => names[part] ?? part).join(mac ? '' : '+');
}
