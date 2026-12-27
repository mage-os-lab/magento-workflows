/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useState } from 'react';
import { dateLabel, t } from '../i18n';
import { answerOf, type Mark, type RunOverlay } from '../flow/overlays';
import type { ExecutionStepRow, RunPath, RunResult } from '../overlay';
import type { Api } from '../flow/api';
import type { Described } from '../flow/describe';
import type { Doc } from '../flow/doc';
import { START } from '../flow/flow';
import { isOver, type ShownRun } from '../flow/useRun';
import type { RecentRecord } from '../flow/variables';
import { Icon, type IconName } from './icons';
import { RecordPicker } from './RecordPicker';
import { Checks, Headline } from './Results';
import { Panel } from './Panel';

const LOOK: Record<string, { mark: string; icon: IconName }> = {
  complete: { mark: 'done', icon: 'check' },
  failed: { mark: 'failed', icon: 'close' },
  waiting: { mark: 'waiting', icon: 'clock' },
};

/** Nothing to do is no success. */
export const RESULTS: Record<RunResult['level'], Mark> = { done: 'done', nothing: 'skipped', problem: 'failed', waiting: 'waiting', canceled: 'skipped' };

const WHEN: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeStyle: 'short' };

/** The state of a run in one sentence. */
function RunState({ path }: { path: RunPath | null }): JSX.Element {
  if (path?.result?.text && isOver(path.status)) {
    return <Headline mark={RESULTS[path.result.level]} text={path.result.text} />;
  }
  const { mark, icon } = LOOK[path?.status ?? ''] ?? { mark: 'skipped', icon: path === null || ['pending', 'running'].includes(path.status) ? 'clock' : 'minus' };
  return (
    <p className={`wfe-outcome is-${mark}`} role="status">
      <Icon name={icon} size={16} />
      {stateText(path)}
    </p>
  );
}

function stateText(path: RunPath | null): string {
  const until = path?.steps.find((s) => s.status === 'waiting' && s.resume_at)?.resume_at;
  const time = until ? dateLabel(until, WHEN) : '';
  switch (path?.status) {
    case 'complete':
      return t('Done.');
    case 'failed':
      return t('Failed. The run stopped at the red step.');
    case 'skipped':
      return t('Nothing happened: it didn’t fit your conditions.');
    case 'cancelled':
      return t('Canceled.');
    case 'running':
      return t('It’s running.');
    case 'waiting':
      switch (path.waiting_for) {
        case 'published_time':
          return time
            ? t('Waits until %1, then checks for published changes.').replace('%1', time)
            : t('Checks for published changes after the wait.');
        case 'approval':
          return time ? t('Waits for a decision until %1.').replace('%1', time) : t('Waits for a decision.');
        case 'retry':
          return time ? t('Waits after an error. Next try: %1.').replace('%1', time) : t('Waits after an error for the next try.');
        case 'event':
          return time ? t('Waits for something to happen until %1.').replace('%1', time) : t('Waits for something to happen.');
        default:
          return time ? t('Waits until %1.').replace('%1', time) : t('Waiting.');
      }
    default:
      return t('It starts in a moment. This can take a minute.');
  }
}

/** What is known about one step of a run, or about its start. */
export function StepOutcome({ id, path, overlay }: { id: string; path: RunPath; overlay: RunOverlay }): JSX.Element | null {
  const mark = overlay.marks[id];
  if (id === START) {
    return path.conditions.length === 0 ? null : (
      <>
        {mark && <p className={`wfe-outcome is-${mark.mark}`}>{mark.text}</p>}
        <Checks checks={path.conditions} />
      </>
    );
  }
  const rows = path.steps.filter((s) => s.step_key === id);
  const [row] = rows;
  return mark ? (
    <>
      <p className={`wfe-outcome is-${mark.mark}`}>{mark.text}</p>
      {rows.length === 1 && <RowDetails row={row} />}
    </>
  ) : (
    <p className="wfe-outcome is-skipped">{t('The run didn’t get here.')}</p>
  );
}

function RowDetails({ row }: { row: ExecutionStepRow }): JSX.Element {
  const attempts = (row.attempts ?? []).filter((a) => a.error !== row.error_summary || row.status === 'complete' || (row.attempts ?? []).length > 1);
  return (
    <>
      {row.note && answerOf(row.edge_taken) === null && <p>{row.note}</p>}
      {(row.checks ?? []).map((group, i) => (
        <Checks key={i} title={group.title} checks={group.checks} />
      ))}
      {attempts.length > 0 && (
        <ul className="wfe-attempts">
          {attempts.map((a) => (
            <li key={a.at}>
              <small>{dateLabel(a.at, WHEN)}</small>
              <span className="is-error">{a.error}</span>
              {a.continued_by && <small>{t('Continued by %1').replace('%1', a.continued_by)}</small>}
            </li>
          ))}
        </ul>
      )}
    </>
  );
}

interface Props {
  doc: Doc;
  api: Api;
  recent: RecentRecord[];
  /** Takes over what was tested. Nothing is chosen for anybody: it's for real. */
  tested: RecentRecord | null;
  waiting: boolean;
  shown: ShownRun;
  overlay: RunOverlay | null;
  /** Steps in reading order. */
  order: string[];
  describe: (id: string) => Described;
  onRun: (record: RecentRecord | null) => void;
  onSelect: (id: string) => void;
  onClose: () => void;
}

/** Start the live workflow by hand, and watch what it does. */
export function RunPanel({ doc, api, recent, tested, waiting, shown, overlay, order, describe, onRun, onSelect, onClose }: Props): JSX.Element {
  const [record, setRecord] = useState<RecentRecord | null>(tested);
  const { run, path } = shown;
  const hasRecord = doc.meta.entityType !== 'none';
  if (run !== null) {
    const reached = order.filter((id) => overlay?.marks[id] !== undefined);
    return (
      <Panel
        key={run.id}
        takesFocus
        title={`${t('Run')} #${run.id}`}
        kind={[record?.label, record?.hint].filter(Boolean).join(', ')}
        icon="bolt"
        tone="start"
        onClose={onClose}
        footer={
          <>
            {run.url !== '' && (
              <a className="wfe-button" href={run.url}>
                {path?.waiting_for === 'approval' ? t('Show what to decide') : t('Show every detail')}
              </a>
            )}
            {path !== null && isOver(path.status) ? (
              <button type="button" className="wfe-link" onClick={shown.leave}>
                {hasRecord ? t('Run it for another one') : t('Run it again')}
              </button>
            ) : (
              <button type="button" className="wfe-link is-danger" data-once onClick={() => void shown.cancel()}>
                {t('Cancel the run')}
              </button>
            )}
          </>
        }
      >
        <RunState path={path} />
        {shown.error !== '' && <p className="wfe-hint is-error">{shown.error}</p>}
        {path !== null && path.status === 'skipped' && <Checks checks={path.conditions} />}
        {reached.length > 0 && (
          <ol className="wfe-run">
            {reached.map((id) => {
              const { title, icon, tone } = describe(id);
              const mark = overlay?.marks[id];
              const row = path?.steps.find((s) => s.step_key === id);
              return (
                <li key={id} className={`wfe-tone-${tone}`}>
                  <button type="button" onClick={() => onSelect(id)}>
                    <span className="wfe-menu__icon">
                      <Icon name={icon} size={16} />
                    </span>
                    <span>
                      <strong>{title}</strong>
                      <span className={mark?.mark === 'failed' ? 'is-error' : ''}>{mark?.text}</span>
                      {row?.note && answerOf(row.edge_taken) === null && <span className="wfe-hint">{row.note}</span>}
                    </span>
                  </button>
                </li>
              );
            })}
          </ol>
        )}
      </Panel>
    );
  }
  return (
    <Panel
      key="start"
      takesFocus
      title={t('Run now')}
      icon="bolt"
      tone="start"
      onClose={onClose}
      footer={
        <button type="button" className="wfe-button is-primary" disabled={(record === null && hasRecord) || shown.isStarting} onClick={() => onRun(record)}>
          {shown.isStarting ? t('Starting…') : t('Run now')}
        </button>
      }
    >
      <p className="wfe-outcome is-waiting">
        <Icon name="warning" size={16} />
        {t('This is for real: emails are sent and changes are made.')}
      </p>
      {hasRecord && <RecordPicker label={t('Run it for')} doc={doc} api={api} recent={recent} record={record} onRecord={setRecord} />}
      <p className="wfe-hint">
        {t('It does nothing if this doesn’t fit your conditions.')} {waiting && t('Your changes that aren’t live yet are not part of it.')}
      </p>
      {shown.error !== '' && (
        <p className="wfe-hint is-error" role="alert">
          {shown.error}
        </p>
      )}
    </Panel>
  );
}
