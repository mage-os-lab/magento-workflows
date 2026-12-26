/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useState } from 'react';
import { dateLabel, t } from '../i18n';
import { groupBy } from '../listEdit';
import type { Api, DraftRow, SavedState, VersionRow, WorkflowEvent } from '../flow/api';
import type { ChangeRow } from '../flow/compare';
import { Change, Difference } from './Assistant';
import { Icon, type IconName } from './icons';
import { Panel } from './Panel';

/** One entry per step, with old and new values side by side. */
export function ChangeList({ rows, onShow }: { rows: ChangeRow[]; onShow?: (id: string) => void }): JSX.Element {
  const kinds = { new: t('New'), changed: t('Changed'), removed: t('Removed') };
  return (
    <ul className="wfe-changes">
      {rows.map(({ id, kind, title, details }) => (
        <Change key={id} kind={kinds[kind]} title={title} details={details} onShow={kind === 'removed' || !onShow ? undefined : () => onShow(id)} />
      ))}
    </ul>
  );
}

const EVENTS = (type: string): { icon: IconName; text: string } => {
  switch (type) {
    case 'enabled':
      return { icon: 'bolt', text: t('Turned on') };
    case 'disabled':
      return { icon: 'stop', text: t('Turned off') };
    case 'paused':
      return { icon: 'warning', text: t('Turned off after errors') };
    case 'trial':
      return { icon: 'play', text: t('Trial run started') };
    case 'imported':
      return { icon: 'box', text: t('Made from a file') };
    case 'restored':
      return { icon: 'history', text: t('An older version was opened again') };
    default:
      return { icon: 'note', text: type };
  }
};

type Entry = { at: string; event: WorkflowEvent } | { at: string; draft: DraftRow } | { at: string; version: VersionRow; before: number | null };

/** What happened to the workflow: versions to look at or to use again, and who turned it on or off. */
export function VersionsPanel({ api, workflowId, saved, unapplied, shown, readOnly, rows, onShow, onSelect, onRestore, onDraft, onClose }: {
  api: Api;
  workflowId: number;
  /** The list is read again when this changes */
  saved: SavedState | null;
  /** What changed since the last version */
  unapplied: ChangeRow[];
  shown: number | null;
  readOnly: boolean;
  /** What the version that is shown changed; null for the first one. */
  rows: ChangeRow[] | null;
  /** @param before the version to compare it with */
  onShow: (version: number | null, before: number | null) => void;
  onSelect: (id: string) => void;
  onRestore: () => void;
  /** Go back to a former draft. Undefined where the shop can't. */
  onDraft?: (draft: DraftRow) => void;
  onClose: () => void;
}): JSX.Element {
  const [entries, setEntries] = useState<Entry[] | null>(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    api.versions(workflowId).then(
      ({ versions, events = [], drafts = [] }) => {
        setFailed(false);
        setEntries(
          [
            // Turning on makes a new version live in the same second
            ...events.map((event) => ({ at: event.at, event })),
            ...(onDraft ? drafts : []).map((draft) => ({ at: draft.createdAt, draft })),
            ...versions.map((version, i) => ({ at: version.createdAt ?? '', version, before: versions[i + 1]?.version ?? null })),
          ].sort((a, b) => (a.at === b.at ? 0 : a.at < b.at ? 1 : -1)),
        );
      },
      () => setFailed(true),
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [api, workflowId, saved?.version, saved?.status, saved?.hasDraft]);
  const by = (at: string, author: string | null): string => [dateLabel(at, { timeStyle: 'short' }), author].filter(Boolean).join(' · ');
  return (
    <Panel takesFocus title={t('Version history')} icon="history" onClose={onClose}>
      {failed && <p className="wfe-hint is-error">{t('The versions couldn’t be loaded.')}</p>}
      {entries === null && !failed && <p className="wfe-hint">{t('Loading…')}</p>}
      {entries?.every((e) => !('version' in e)) && <p className="wfe-panel__intro">{t('There are no versions yet. The first one is created when you turn on the workflow.')}</p>}
      {unapplied.length > 0 && shown === null && (
        <section className="wfe-panel__section">
          <h3>{saved?.status === 1 ? t('Not live yet') : t('Changes since the last version')}</h3>
          <ChangeList rows={unapplied} onShow={onSelect} />
        </section>
      )}
      {groupBy(entries ?? [], (e) => dateLabel(e.at, { dateStyle: 'long' })).map(([day, list]) => (
        <section key={day} className="wfe-panel__section">
          <h3>{day}</h3>
          <ul className="wfe-versions">
            {list.map((entry) =>
              'event' in entry ? (
                <li key={`${entry.at}-${entry.event.type}`} className="is-event">
                  <Icon name={EVENTS(entry.event.type).icon} size={14} />
                  <span>
                    <strong>{EVENTS(entry.event.type).text}</strong> {by(entry.at, entry.event.author)}
                  </span>
                </li>
              ) : 'draft' in entry ? (
                <li key={`draft-${entry.draft.id}`}>
                  <strong>{t('Draft')}</strong>
                  <span>{by(entry.at, entry.draft.author)}</span>
                  <span>{entry.draft.summary}</span>
                  {!readOnly && (
                    <button type="button" className="wfe-button" onClick={() => onDraft?.(entry.draft)}>
                      {t('Use this draft again')}
                    </button>
                  )}
                </li>
              ) : (
                <VersionEntry key={entry.version.version} {...entry} isShown={shown === entry.version.version} rows={rows} readOnly={readOnly} time={by(entry.at, entry.version.author)} onShow={onShow} onSelect={onSelect} onRestore={onRestore} />
              ),
            )}
          </ul>
        </section>
      ))}
    </Panel>
  );
}

function VersionEntry({ version: v, before, isShown, rows, readOnly, time, onShow, onSelect, onRestore }: { version: VersionRow; before: number | null; isShown: boolean; rows: ChangeRow[] | null; readOnly: boolean; time: string; onShow: (version: number | null, before: number | null) => void; onSelect: (id: string) => void; onRestore: () => void }): JSX.Element {
  return (
    <li className={isShown ? 'is-shown' : ''}>
      <button type="button" aria-pressed={isShown} onClick={() => onShow(isShown ? null : v.version, before)}>
        <strong>
          {t('Version')} {v.version}{' '}
          {v.live ? <em className="is-live">{t('live')}</em> : v.current && <em>{t('current')}</em>}
        </strong>
        <span>{time}</span>
        {!isShown && <VersionSummary version={v} />}
      </button>
      {isShown && (
        <>
          {rows === null || rows.length === 0 ? (
            <p className="wfe-hint">{v.summary}</p>
          ) : (
            <>
              <p className="wfe-hint">{t('What it changed:')}</p>
              <ChangeList rows={rows} onShow={onSelect} />
            </>
          )}
          {!v.current && !readOnly && (
            <button type="button" className="wfe-button" onClick={onRestore}>
              {t('Use this version again')}
            </button>
          )}
        </>
      )}
    </li>
  );
}

/** Values that changed, before somebody opens the version. */
const MOST = 3;

/** What a version changed, in a few lines. */
function VersionSummary({ version: { sameAs, changes = [], summary } }: { version: VersionRow }): JSX.Element {
  const values = changes.flatMap(({ step, values: list = [] }) => list.map((value) => ({ step, ...value })));
  if (sameAs) {
    return <span>{t('Version %1 used again').replace('%1', String(sameAs))}</span>;
  }
  if (values.length === 0 || values.length > MOST) {
    return <span>{summary}</span>;
  }
  return (
    <>
      {values.map(({ step, field, from, to }) => (
        <span key={`${step} ${field}`} className="wfe-changes">
          <span>
            {step}: {field} <Difference from={from} to={to || t('empty')} />
          </span>
        </span>
      ))}
    </>
  );
}
