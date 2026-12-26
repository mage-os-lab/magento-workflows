/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { t } from '../i18n';
import { messageOf, type Api, type TestResult } from './api';
import type { Doc } from './doc';
import type { RecentRecord } from './variables';

export interface Testing {
  record: RecentRecord | null;
  setRecord: (record: RecentRecord | null) => void;
  /** Values of the event that somebody changed for this test, by name. */
  values: Record<string, string>;
  setValue: (name: string, value: string) => void;
  result: TestResult | string | null;
  isRunning: boolean;
  run: () => Promise<void>;
}

/** What a test found belongs to one record and one state of the workflow. With another one, it's gone. */
export function useTesting(api: Api, doc: Doc): Testing {
  const [record, setRecord] = useState<RecentRecord | null>(null);
  const [values, setValues] = useState<Record<string, string>>({});
  const [result, setResult] = useState<TestResult | string | null>(null);
  const [isRunning, setRunning] = useState(false);
  const { entityType, triggerRef, triggerType } = doc.meta;
  /** Counts what makes an answer outdated. */
  const state = useRef(0);
  useEffect(() => {
    state.current++;
    setResult(null);
    setRunning(false);
  }, [doc.graph, doc.conditions, entityType, triggerRef, triggerType, record, values]);
  useEffect(() => {
    setRecord(null);
    setValues({});
  }, [entityType, triggerRef, triggerType]);

  const run = async (): Promise<void> => {
    const now = state.current;
    setRunning(true);
    let found: TestResult | string;
    try {
      found = await api.test(doc, record?.id ?? 0, withValues(record?.payload ?? {}, values));
    } catch (e) {
      found = messageOf(e, t('The test couldn’t run. Please try again.'));
    }
    if (now === state.current) {
      setResult(found);
      setRunning(false);
    }
  };
  return {
    record,
    setRecord: useCallback((next: RecentRecord | null) => {
      setRecord(next);
      setValues({});
    }, []),
    values,
    setValue: useCallback((name: string, value: string) => setValues((v) => ({ ...v, [name]: value })), []),
    result,
    isRunning,
    run,
  };
}

/** @param values by name, "member.email" is inside of "member" */
export function withValues(payload: Record<string, unknown>, values: Record<string, string>): Record<string, unknown> {
  const result = { ...payload };
  for (const [name, value] of Object.entries(values)) {
    const [first, ...rest] = name.split('.');
    const inner = result[first];
    result[first] = rest.length === 0 ? value : withValues(inner !== null && typeof inner === 'object' ? (inner as Record<string, unknown>) : {}, { [rest.join('.')]: value });
  }
  return result;
}

export function valueAt(payload: Record<string, unknown> | null | undefined, name: string): unknown {
  return name.split('.').reduce<unknown>((node, part) => (node !== null && typeof node === 'object' ? (node as Record<string, unknown>)[part] : undefined), payload);
}
