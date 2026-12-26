/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useRef } from 'react';
import { t } from '../i18n';
import type { DraftAnswer } from '../flow/api';
import { difference, type Changes, type Detail } from '../flow/compare';
import type { Doc } from '../flow/doc';
import type { Drafting } from '../flow/useDrafting';
import { Toggle } from './Fields';
import { Icon } from './icons';
import { Jumps, type JumpProps } from './Panels';
import { Panel, SetupLink } from './Panel';

/** What the AI said about its last answer. */
export type Remarks = Pick<DraftAnswer, 'summary' | 'openPoints' | 'setupNotes'>;

/** Say in your own words what should happen. */
/** Where the shop has no AI: what is missing, and who can do something about it. */
export function NoAssistant({ hint, setup }: { hint?: string; setup?: string }): JSX.Element {
  return (
    <section className="wfe-describe">
      <h2>
        <Icon name="wand" />
        {t('Describe it in your own words')}
      </h2>
      <p className="wfe-hint">
        {t('An AI can build the workflow from your description.')} {hint ?? t('Your shop doesn’t have the extension for it yet.')} {setup ? <SetupLink url={setup} /> : t('Ask your administrator to set it up.')}
      </p>
    </section>
  );
}

export function DescribeField({ drafting, current, label, placeholder, button }: { drafting: Drafting; current: Doc | null; label: string; placeholder: string; button: string }): JSX.Element {
  const id = useId();
  const { text, error, isRunning, source } = drafting;
  const field = useRef<HTMLTextAreaElement>(null);
  const wasRunning = useRef(false);
  useEffect(() => {
    if (wasRunning.current && !isRunning) {
      field.current?.focus();
    }
    wasRunning.current = isRunning;
  }, [isRunning]);
  return (
    <form
      className={source ? 'wfe-describe has-suggestion' : 'wfe-describe'}
      onSubmit={(e) => {
        e.preventDefault();
        void drafting.ask(current);
      }}
    >
      <label htmlFor={id}>
        <Icon name="wand" />
        {source ? t('Review your request from %1').replace('%1', () => source) : label}
      </label>
      <textarea
        ref={field}
        id={id}
        value={text}
        placeholder={placeholder}
        maxLength={2000}
        rows={source ? 4 : 2}
        readOnly={isRunning}
        aria-describedby={`${id}-hint`}
        onChange={(e) => drafting.setText(e.target.value)}
        onKeyDown={(e) => {
          if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && text.trim() !== '' && !isRunning) {
            e.preventDefault();
            void drafting.ask(current);
          }
        }}
      />
      {error !== '' && (
        <p className="wfe-hint is-error" role="alert">
          {error}
        </p>
      )}
      <div className="wfe-foot">
        <span className="wfe-hint" id={`${id}-hint`} role="status">
          {isRunning ? t('Working on it. This can take a minute.') : current ? t('Your description and this workflow go to your AI provider. Orders and customers don’t.') : t('Your description goes to your AI provider. Orders and customers don’t.')}
        </span>
        {isRunning ? (
          // It takes the place of the other button, so the second click of a double click lands here
          <button key="cancel" type="button" className="wfe-button" onClick={(e) => e.detail < 2 && drafting.cancel()}>
            {t('Cancel')}
          </button>
        ) : (
          <button key="ask" type="submit" className="wfe-button is-primary" disabled={text.trim() === ''}>
            {source ? (current ? t('Suggest changes') : t('Build a draft')) : button}
          </button>
        )}
      </div>
    </form>
  );
}

interface PanelProps extends JumpProps {
  rename: { enabled: boolean; set: (on: boolean) => void; name: string | null } | null;
  drafting: Drafting;
  doc: Doc;
  remarks: Remarks | null;
  /** What a suggestion would change; null while there is none. */
  changes: Changes | null;
  detailsOf: (id: string) => Detail[];
  oldTitleOf: (id: string) => string;
  onShow: (id: string) => void;
  onUse: () => void;
  onDiscard: () => void;
  onClose: () => void;
}

/** Changes a workflow by describing the change. Nothing happens before "Use this". */
export function AssistantPanel({ drafting, doc, remarks, changes, rename, issues, titleOf, oldTitleOf, detailsOf, onShow, onJump, onDone, onUse, onDiscard, onClose }: PanelProps): JSX.Element {
  const isEmpty = changes !== null && changes.added.length + changes.changed.length + changes.removed.length === 0;
  const todo = <h3>{t('Still to do for you')}</h3>;
  return (
    <Panel
      key={changes ? 'answer' : 'question'}
      takesFocus
      title={changes ? t('Suggested change') : t('Change it in your own words')}
      kind={t('AI')}
      icon="wand"
      tone="loop"
      onClose={onClose}
      footer={
        changes ? (
          <>
            <button type="button" className="wfe-button is-primary" disabled={isEmpty} onClick={onUse}>
              {t('Use this')}
            </button>
            <button type="button" className="wfe-button" onClick={onDiscard}>
              {t('Discard')}
            </button>
          </>
        ) : undefined
      }
    >
      {remarks && remarks.summary !== '' && <p className="wfe-panel__intro">{remarks.summary}</p>}
      {rename && (
        <Toggle
          label={t('Update the amount in matching names')}
          help={rename.name ? t('Workflow name') + ': ' + rename.name : undefined}
          checked={rename.enabled}
          onChange={rename.set}
          readOnly={false}
        />
      )}
      {changes && (
        <ul className="wfe-changes">
          {changes.added.map((id) => (
            <Change key={id} kind={t('New')} title={titleOf(id)} onShow={() => onShow(id)} />
          ))}
          {changes.changed.map((id) => (
            <Change key={id} kind={t('Changed')} title={titleOf(id)} details={detailsOf(id)} onShow={() => onShow(id)} />
          ))}
          {changes.removed.map((id) => (
            <Change key={id} kind={t('Removed')} title={oldTitleOf(id)} />
          ))}
          {isEmpty && <li>{t('Nothing would change.')}</li>}
        </ul>
      )}
      {changes && remarks && remarks.openPoints.length > 0 && (
        <section className="wfe-panel__section">
          {todo}
          <ul className="wfe-issues">
            {remarks.openPoints.map((point) => (
              <li key={point}>
                <Icon name="warning" size={16} />
                {point}
              </li>
            ))}
          </ul>
        </section>
      )}
      {!changes && issues.length > 0 && (
        <section className="wfe-panel__section">
          {todo}
          <Jumps issues={issues} titleOf={titleOf} onJump={onJump} onDone={onDone} />
        </section>
      )}
      {remarks?.setupNotes && remarks.setupNotes.length > 0 && (
        <details className="wfe-setup-notes" key={remarks.summary}>
          <summary>{t('Notes from the original suggestion')}</summary>
          <ul>{remarks.setupNotes.map((note) => <li key={note}>{note}</li>)}</ul>
        </details>
      )}
      {!changes && (
        <DescribeField
          drafting={drafting}
          current={doc}
          label={t('What should be different?')}
          placeholder={t('For example: wait two days before the email')}
          button={t('Suggest')}
        />
      )}
    </Panel>
  );
}

/** The old and the new value. In a sentence only the words that changed are marked. */
export function Difference({ from: before, to: after }: { from: string; to: string }): JSX.Element {
  const { start, from, to, end } = difference(before, after);
  return (
    <>
      {start}
      {from !== '' && <del>{from.trim()}</del>} {to !== '' && <ins>{to.trim()}</ins>}
      {end !== '' && ` ${end}`}
    </>
  );
}

export function Change({ kind, title, details = [], onShow }: { kind: string; title: string; details?: Detail[]; onShow?: () => void }): JSX.Element {
  return (
    <li>
      <small>{kind}</small>
      <div>
        {onShow ? (
          <button type="button" className="wfe-link" onClick={onShow}>
            {title}
          </button>
        ) : kind === t('Removed') ? (
          <del>{title}</del>
        ) : (
          title
        )}
        {details.map((d) => (
          <p key={d.label}>
            {d.label !== '' && `${d.label}: `}
            <Difference from={d.from} to={d.to || t('empty')} />
          </p>
        ))}
      </div>
    </li>
  );
}
