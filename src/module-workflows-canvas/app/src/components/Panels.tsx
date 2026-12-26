/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { MountConfig } from '../types';
import type { Doc } from '../flow/doc';
import { NOWHERE, type Issue } from '../flow/issues';
import { toggleWebsite } from '../workflowMeta';
import { Field } from './Fields';
import { DoneButton, Panel } from './Panel';

/** Name, stores and the like. */
export function SettingsPanel({ doc, config, readOnly, onWebsites, onClose }: { doc: Doc; config: MountConfig; readOnly: boolean; onWebsites: (ids: number[]) => void; onClose: () => void }): JSX.Element {
  const websites = config.workflowOptions.websites.filter((o) => Number(o.value) > 0);
  return (
    <Panel takesFocus title={t('Workflow settings')} icon="settings" onClose={onClose}>
      <Field label={t('Websites')} required group help={t('Without a choice it runs for all websites.')}>
        {() => (
          <div className="wfe-checklist">
            {websites.map((o) => (
              <label key={o.value}>
                <input type="checkbox" checked={doc.meta.websiteIds.includes(Number(o.value))} disabled={readOnly} onChange={(e) => onWebsites(toggleWebsite(doc.meta.websiteIds, Number(o.value), e.target.checked))} />
                {o.label}
              </label>
            ))}
          </div>
        )}
      </Field>
    </Panel>
  );
}

/** What is still missing, with a jump to each place. Only real gaps keep a workflow from going live. */
export function IssuesPanel({ issues, isLive, fromElsewhere, titleOf, onJump, onDone, onClose }: JumpProps & { isLive: boolean; fromElsewhere: boolean; onClose: () => void }): JSX.Element {
  const missing = issues.filter((i) => i.blocking);
  const points = issues.filter((i) => i.todo !== undefined);
  const open = issues.filter((i) => !i.blocking && i.todo === undefined);
  return (
    <Panel takesFocus title={points.length > 0 ? t('Check these for your shop') : missing.length === 0 ? t('Worth a look') : isLive ? t('Before your changes go live') : t('Before you turn it on')} icon="warning" tone="wait" onClose={onClose}>
      {fromElsewhere && points.length > 0 && <p className="wfe-panel__intro">{t('This workflow comes from a file, so some of it may only fit another shop. It stays off until you turn it on.')}</p>}
      {missing.length > 0 && (
        <section>
          <p className="wfe-panel__intro">{t('This is still missing:')}</p>
          <Jumps issues={missing} titleOf={titleOf} onJump={onJump} onDone={onDone} />
        </section>
      )}
      {points.length > 0 && (
        <section className="wfe-panel__section">
          {missing.length > 0 && <h3>{t('Is this right?')}</h3>}
          <Jumps issues={points} titleOf={titleOf} onJump={onJump} onDone={onDone} />
        </section>
      )}
      {open.length > 0 && (
        <section className="wfe-panel__section">
          {missing.length + points.length > 0 && <h3>{t('Worth a look')}</h3>}
          <p className="wfe-hint">{t('This doesn’t keep the workflow from running.')}</p>
          <Jumps issues={open} titleOf={titleOf} onJump={onJump} onDone={onDone} />
        </section>
      )}
      {issues.length === 0 && <p className="wfe-panel__intro">{isLive ? t('Nothing is missing.') : t('All done. You can turn on the workflow.')}</p>}
    </Panel>
  );
}

export interface JumpProps {
  issues: Issue[];
  titleOf: (id: string | null) => string;
  onJump: (id: string | null, place?: Issue['place'], field?: string) => void;
  onDone: (todo: string) => void;
}

export function Jumps({ issues, titleOf, onJump, onDone }: JumpProps): JSX.Element {
  return (
    <ul className="wfe-jumps">
      {issues.map((issue, i) => (
        <li key={i}>
          {issue.step === NOWHERE ? (
            <p>{issue.text}</p>
          ) : (
            <button type="button" onClick={() => onJump(issue.step, issue.place, issue.field)}>
              <strong>{issue.place === 'name' ? t('Name') : issue.place === 'settings' ? t('Settings') : titleOf(issue.step)}</strong>
              <span>{issue.text}</span>
            </button>
          )}
          <DoneButton issue={issue} onDone={onDone} />
        </li>
      ))}
    </ul>
  );
}
