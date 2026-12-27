/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, useState } from 'react';
import { t } from '../i18n';
import { messageOf, type Api } from '../flow/api';
import type { Doc } from '../flow/doc';
import type { Choice, Testing } from '../flow/useTesting';
import { Field } from './Fields';
import { labelled } from './FormState';
import { Icon } from './icons';
import { verdictOf } from './Results';

/** Test the entry check, or the first decision when there is no entry check. */
export function CasePicker({ api, doc, testing, onBoth }: { api: Api; doc: Doc; testing: Testing; onBoth: () => void }): JSX.Element | null {
  const first = doc.graph.nodes.find((node) => node.id === doc.graph.entry)?.data.step;
  const branch = !doc.conditions && first?.type === 'branch' ? doc.graph.entry : null;
  const conditions = doc.conditions || (branch && first?.conditions_serialized);
  const { cases, source, answers, isRunning } = testing;
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const pending = useRef<AbortController>();
  useEffect(() => {
    setBusy(false);
    setError('');
    return () => pending.current?.abort();
  }, [conditions, doc.graph, doc.meta.entityType, testing.record]);
  if (!conditions && !cases) return null;

  const generate = async (): Promise<void> => {
    if (!conditions || !api.testAssistant()) return;
    const controller = new AbortController();
    pending.current = controller;
    setBusy(true);
    setError('');
    try {
      const pair = await api.testCases(doc.meta.entityType, conditions, controller.signal);
      if (!controller.signal.aborted) testing.setCases(pair);
    } catch (e) {
      if (!controller.signal.aborted) setError(messageOf(e, t('Please try again or test manually.')));
    } finally {
      if (!controller.signal.aborted) setBusy(false);
    }
  };

  if (!cases || source === 'record') {
    return (
      <div className="wfe-cases">
        <button type="button" className="wfe-link" disabled={busy || isRunning} onClick={() => void generate()}>
          <Icon name="sparkles" size={16} />
          {busy ? t('Finding both outcomes…') : t('Generate test cases with %1').replace('%1', () => api.testAssistant() ?? '')}
        </button>
        <p>{t('Try both sides of the condition. The assistant gets anonymous choices. Your record stays in the shop.')}</p>
        {error && <p className="wfe-cases__error" role="alert">{error}</p>}
      </div>
    );
  }

  const option = (key: Choice): JSX.Element => {
    const result = answers[key];
    let verdict: 'check' | 'expected' | 'unexpected' | null = null;
    if (result !== undefined) {
      const step = typeof result === 'string' ? null : result.steps.find((s) => s.step_key === branch);
      const edge = step?.edge_taken;
      if (!conditions || typeof result === 'string' || verdictOf(result).level === 'problem' || result.truncated || (branch && edge !== 'on_true' && edge !== 'on_false')) {
        verdict = 'check';
      } else {
        const matched = branch ? edge === 'on_true' : result.matched;
        verdict = matched === (key === 'match') ? 'expected' : 'unexpected';
      }
    }
    return (
      <button type="button" aria-pressed={key === source} onClick={() => testing.select(key)}>
        <strong>{key === 'match' ? t('Should match') : t('Shouldn’t match')}</strong>
        <span>{Object.values(cases[key]).join(' · ')}</span>
        {verdict && (
          <small className={verdict === 'expected' ? 'is-good' : 'is-check'}>
            {verdict === 'expected' ? t('As expected') : verdict === 'unexpected' ? t('Unexpected') : t('Check result')}
          </small>
        )}
      </button>
    );
  };

  return (
    <section className="wfe-cases" aria-label={t('Test cases')}>
      <h3><Icon name="sparkles" size={16} />{!conditions ? t('Saved examples') : branch ? t('First decision') : t('Start conditions')}</h3>
      {!conditions && <p>{t('The original condition is gone. Check which values still apply before testing.')}</p>}
      <div className="wfe-cases__pair" aria-live="polite">{option('match')}{option('miss')}</div>
      {Object.entries(cases.labels).map(([name, label]) => (
        <Field key={name} label={label} required>
          {(id) => <input type="text" {...labelled(id)} value={cases[source][name]} onChange={(e) => testing.setField(name, e.target.value)} />}
        </Field>
      ))}
      <p>{t('These values apply only to this test. Select a case to inspect its path.')}</p>
      <div className="wfe-cases__controls">
        <button type="button" className="wfe-button" disabled={isRunning} onClick={onBoth}>{t('Run both tests')}</button>
        <button type="button" className="wfe-link" disabled={isRunning} onClick={() => testing.setCases(null)}>{t('Use original values')}</button>
      </div>
    </section>
  );
}
