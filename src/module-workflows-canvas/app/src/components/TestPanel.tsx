/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, useState } from 'react';
import { t } from '../i18n';
import type { Api, TestResult } from '../flow/api';
import type { Described } from '../flow/describe';
import type { Doc } from '../flow/doc';
import { prefersStill } from '../flow/motion';
import { valueAt, type Testing } from '../flow/useTesting';
import { eventValues, variableLabel, type RecentRecord, type Variable } from '../flow/variables';
import { Field } from './Fields';
import { labelled } from './FormState';
import { Icon, type IconName } from './icons';
import { RecordPicker } from './RecordPicker';
import { CasePicker } from './CasePicker';
import { SavedTests } from './SavedTests';
import { TestOutcome, verdictOf } from './Results';
import { showOpened } from './showOpened';
import { Panel } from './Panel';

/** Try the workflow with a real record. Nothing is changed or sent. */
export function TestPanel({ workflowId, doc, api, recent, variables, describe, testing, onRun, onSelect, onClose }: { workflowId: number; doc: Doc; api: Api; recent: RecentRecord[]; variables: Variable[]; describe: (id: string) => Described; testing: Testing; onRun: (both?: boolean) => void; onSelect: (id: string) => void; onClose: () => void }): JSX.Element {
  const { record, values, result, isRunning } = testing;
  const [recording, setRecording] = useState(false);
  const example = api.testExample(doc);
  const hasRecord = !example && doc.meta.entityType !== 'none';
  // The result is below the form, which can fill a small window
  const outcome = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (result !== null && !isRunning) {
      const pair = outcome.current?.parentElement?.querySelector('.wfe-cases__pair');
      const target = pair?.parentElement ?? outcome.current;
      target?.scrollIntoView({ block: 'start', behavior: prefersStill() ? 'auto' : 'smooth' });
    }
  }, [result, isRunning]);

  // Values only a real event knows, such as the previous status
  const extra: Array<{ name: string; path: string; label: string; sample: string | null }> = eventValues(variables)
    .map((v) => ({ ...v, name: v.path.replace(/^trigger\./, '') }))
    .filter(({ name }) => (!record?.payload || valueAt(record.payload, name) !== undefined) && !testing.cases?.labels[name]);
  // Recorded inputs also include fields of the record, such as the order total.
  // Show every override, including ones from a saved or previously captured event.
  for (const name of Object.keys(values)) {
    if (!extra.some((v) => v.name === name) && !testing.cases?.labels[name]) {
      const path = 'trigger.' + name;
      extra.push({ path, name, label: variableLabel(path), sample: null });
    }
  }
  const content = JSON.stringify([doc.conditions, doc.graph.nodes]);
  const used = extra.filter(({ name }) => new RegExp(`(trigger\\.|\\W)${name.replace(/\./g, '\\.')}\\b`).test(content));
  const rest = extra.filter((v) => !used.includes(v));
  const field = ({ path, name, label, sample }: (typeof extra)[number]): JSX.Element => (
    <Field key={path} label={label} required>
      {(id) => <input type="text" {...labelled(id)} value={values[name] ?? textOf(valueAt(record?.payload, name) ?? sample)} onChange={(e) => testing.setValue(name, e.target.value)} />}
    </Field>
  );
  const summary = result === null ? null : summaryOf(result);

  return (
    <Panel
      takesFocus
      title={t('Test')}
      icon="play"
      tone="loop"
      onClose={onClose}
      footer={
        <>
          <button type="button" className="wfe-button is-primary" disabled={recording || (record === null && hasRecord) || isRunning} onClick={() => onRun()}>
            <Icon name="play" size={16} />
            {isRunning ? t('Testing…') : t('Run test')}
          </button>
          {!recording && <span className={`wfe-verdict${summary ? ` is-${summary.mark}` : ''}`} role="status">
            {summary && (
              <>
                <Icon name={summary.icon} size={16} />
                {summary.text}
              </>
            )}
          </span>}
        </>
      }
    >
      <p className="wfe-panel__intro">
        {example ? <>{example} {t('No messages are sent.')}</> : t('Runs through the workflow with real data and shows what would happen. Nothing in your shop is changed, and nobody gets a message.')}
      </p>
      {hasRecord && <RecordPicker label={t('Test with')} doc={doc} api={api} recent={recent} record={record} takesNewest onRecord={testing.setRecord} />}
      {hasRecord && workflowId > 0 && api.hasTestLibrary() && (
        <SavedTests key={JSON.stringify([workflowId, doc.meta.triggerType, doc.meta.triggerRef, doc.meta.entityType, doc.meta.websiteIds])} api={api} doc={doc} workflowId={workflowId} testing={testing} onReview={setRecording} />
      )}
      {!recording && hasRecord && record && (api.testAssistant() || testing.cases) && (
        <CasePicker key={record.id} api={api} doc={doc} testing={testing} onBoth={() => onRun(true)} />
      )}
      {!recording && used.map(field)}
      {!recording && rest.length > 0 && (
        <details className="wfe-details" onToggle={showOpened}>
          <summary>{used.length > 0 ? t('More values for this test') : t('Values for this test')}</summary>
          <div className="wfe-panel__section">{rest.map(field)}</div>
        </details>
      )}
      <div ref={outcome} className="wfe-anchor">
        {!recording && result !== null && <TestOutcome result={result} doc={doc} describe={describe} onSelect={onSelect} />}
      </div>
    </Panel>
  );
}

function textOf(value: unknown): string {
  return value === null || value === undefined || typeof value === 'object' ? '' : String(value);
}

/** A few words next to the button, wherever the list is scrolled to. */
function summaryOf(result: TestResult | string): { mark: 'done' | 'failed' | 'skipped'; icon: IconName; text: string } {
  if (typeof result === 'string') {
    return { mark: 'failed', icon: 'close', text: t('The test didn’t run') };
  }
  return {
    runs: { mark: 'done' as const, icon: 'check' as const, text: t('It would run') },
    nothing: { mark: 'skipped' as const, icon: 'minus' as const, text: t('Nothing would happen') },
    problem: { mark: 'failed' as const, icon: 'close' as const, text: t('It wouldn’t work') },
  }[verdictOf(result).level];
}
