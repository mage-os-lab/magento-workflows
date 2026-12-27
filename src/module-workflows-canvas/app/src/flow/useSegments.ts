/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useState } from 'react';
import type { MountConfig } from '../types';
import type { SegmentOption } from './segmentRules';
import { messageOf } from './api';
import { bodyOf, send } from './http';

/** Share the choices with the cards, without ever putting names into the workflow. */
export interface SegmentChoices {
  options?: SegmentOption[];
  error?: string;
  update: (options: SegmentOption[]) => void;
  retry: () => void;
}

export function useSegments(config: MountConfig, active: boolean): SegmentChoices | undefined {
  const [options, update] = useState<SegmentOption[]>();
  const [error, setError] = useState<string>();
  const [attempt, setAttempt] = useState(0);
  const url = active ? config.endpoints.segments : undefined;
  useEffect(() => {
    if (!url) return;
    const controller = new AbortController();
    setError(undefined);
    void bodyOf(send<{ options: SegmentOption[] }>(config, url, { task: 'options' }, controller.signal)).then(
      (answer) => { if (!controller.signal.aborted) update(answer.options); },
      (reason) => { if (!controller.signal.aborted) setError(messageOf(reason)); },
    );
    return () => controller.abort();
  }, [config, url, attempt]);
  return useMemo(() => url ? { options, error, update, retry: () => setAttempt((n) => n + 1) } : undefined, [options, error, url]);
}
