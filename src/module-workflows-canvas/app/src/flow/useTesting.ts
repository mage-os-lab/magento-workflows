/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { t } from '../i18n';
import { messageOf, type Api, type SavedTest, type TestCases, type TestResult } from './api';
import type { Doc } from './doc';
import type { RecentRecord } from './variables';

export type Choice = 'match' | 'miss';
type Source = Choice | 'record';
type Answer = TestResult | string;

export interface Testing {
  record: RecentRecord | null;
  restore: (test: Pick<SavedTest, 'record' | 'values' | 'cases'>) => void;
  setRecord: (record: RecentRecord | null) => void;
  /** Values of the event that somebody changed for this test, by name. */
  values: Record<string, string>;
  setValue: (name: string, value: string) => void;
  cases: TestCases | null;
  setCases: (cases: TestCases | null) => void;
  source: Source;
  select: (source: Source) => void;
  setField: (name: string, value: string) => void;
  answers: Partial<Record<Source, Answer>>;
  result: Answer | null;
  isRunning: boolean;
  run: (both?: boolean) => Promise<void>;
}

/** What a test found belongs to one record and one state of the workflow. With another one, it's gone. */
export function useTesting(api: Api, doc: Doc): Testing {
  const [record, setRecord] = useState<RecentRecord | null>(null);
  const [values, setValues] = useState<Record<string, string>>({});
  const [answers, setAnswers] = useState<Testing['answers']>({});
  const [cases, setCases] = useState<TestCases | null>(null);
  const [source, select] = useState<Source>('record');
  const [isRunning, setRunning] = useState(false);
  const { entityType, triggerRef, triggerType, websiteIds } = doc.meta;
  /** Counts what makes an answer outdated. */
  const state = useRef(0);
  useEffect(() => () => { state.current++; }, []);
  useEffect(() => {
    state.current++;
    setAnswers({});
    setRunning(false);
  }, [doc.graph, doc.conditions, doc.startConfig, entityType, triggerRef, triggerType, websiteIds, record, values]);
  useEffect(() => {
    setCases(null);
    select('record');
  }, [doc.graph, doc.conditions, entityType, triggerRef, triggerType]);
  useEffect(() => {
    setRecord(null);
    setValues({});
  }, [entityType, triggerRef, triggerType]);

  const run = async (both = false): Promise<void> => {
    const now = ++state.current;
    const queue: Source[] = both && cases ? ['match', 'miss'] : [source];
    setRunning(true);
    setAnswers((previous) => both ? {} : { ...previous, [source]: undefined });
    // A second test must never start for a record or rule the merchant has since changed.
    for (const key of queue) {
      const fields = key !== 'record' && cases ? cases[key] : {};
      let found: Answer;
      try {
        found = await api.test(doc, record?.id ?? 0, withValues(record?.payload ?? {}, { ...values, ...fields }));
      } catch (e) {
        found = messageOf(e, t('The test couldn’t run. Please try again.'));
      }
      if (now !== state.current) {
        return;
      }
      setAnswers((previous) => ({ ...previous, [key]: found }));
      if (typeof found === 'string') break;
    }
    setRunning(false);
  };
  return {
    record,
    setRecord: useCallback((next: RecentRecord | null) => {
      setRecord(next);
      setValues({});
      setCases(null);
      select('record');
    }, []),
    restore: (test) => {
      state.current++;
      setRunning(false);
      setAnswers({});
      setRecord(test.record);
      setValues(test.values);
      setCases(test.cases);
      select(test.cases ? 'match' : 'record');
    },
    values,
    setValue: useCallback((name: string, value: string) => setValues((v) => ({ ...v, [name]: value })), []),
    cases,
    setCases: (next) => {
      state.current++;
      setRunning(false);
      setCases(next);
      select(next ? 'match' : 'record');
      setAnswers({});
    },
    source,
    select,
    setField: (name, value) => {
      if (source !== 'record' && cases) {
        state.current++;
        setRunning(false);
        setCases({ ...cases, [source]: { ...cases[source], [name]: value } });
        setAnswers((previous) => ({ ...previous, [source]: undefined }));
      }
    },
    answers,
    result: answers[source] ?? null,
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
