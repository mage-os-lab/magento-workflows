/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, useState } from 'react';
import { fetchOptions } from '../flow/api';
import { persist } from '../flow/http';
import { loadOptionNames } from '../flow/optionNames';
import { SEARCH_DEBOUNCE_MS } from '../multiValue';
import type { ConfigFieldOption, MountConfig } from '../types';

/** Loads the names of what a field has chosen. They are read with optionName(). */
export function useOptionNames(config: MountConfig, source: string, values: string[]): void {
  const [, setLoaded] = useState(0);
  const isThere = useRef(true);
  useEffect(() => {
    isThere.current = true;
    return () => void (isThere.current = false);
  }, []);
  const key = values.join();
  useEffect(() => {
    const used = values.filter((value) => !value.includes('{{')).map((value) => ({ source, value }));
    persist(() => loadOptionNames(config, used), () => isThere.current).then(
      () => isThere.current && setLoaded((n) => n + 1),
      () => undefined,
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, source, config]);
}

export interface Search {
  /** null = still looking */
  found: ConfigFieldOption[] | null;
  failed: boolean;
  again: () => void;
}

/** What a list of the shop has for a text. */
export function useOptions(config: MountConfig, source: string, query: string): Search {
  const [answer, setAnswer] = useState<{ query: string; found: ConfigFieldOption[] | null } | null>(null);
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    let current = true;
    const timer = setTimeout(() => {
      fetchOptions(config, source, query).then(
        (found) => current && setAnswer({ query, found }),
        () => current && setAnswer({ query, found: null }),
      );
    }, query === '' ? 0 : SEARCH_DEBOUNCE_MS);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [config, source, query, attempt]);
  const latest = answer?.query === query ? answer : null;
  return {
    found: latest?.found ?? null,
    failed: latest !== null && latest.found === null,
    again: () => {
      setAnswer(null);
      setAttempt(attempt + 1);
    },
  };
}
