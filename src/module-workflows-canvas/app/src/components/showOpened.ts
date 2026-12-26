/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { SyntheticEvent } from 'react';
import { prefersStill } from '../flow/motion';

/** What opens at the lower edge isn't seen there. */
export function showOpened(e: SyntheticEvent<HTMLDetailsElement>): void {
  if (e.currentTarget.open) {
    e.currentTarget.scrollIntoView({ block: 'nearest', behavior: prefersStill() ? 'auto' : 'smooth' });
  }
}
