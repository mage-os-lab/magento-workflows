/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { describe, expect, it } from 'vitest';
import { durationMs } from '../src/overlay';

describe('duration helpers', () => {
  it('derives ms between datetimes', () => {
    expect(durationMs('2026-07-04T10:00:00Z', '2026-07-04T10:00:05Z')).toBe(5000);
    expect(durationMs(null, '2026-07-04T10:00:05Z')).toBeNull();
    expect(durationMs('bad', 'worse')).toBeNull();
  });
});
