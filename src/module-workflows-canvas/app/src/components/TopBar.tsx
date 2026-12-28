/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useState, type ReactNode } from 'react';
import { plural, t } from '../i18n';
import type { LiveState } from '../flow/useLive';
import type { Saving } from '../flow/useSaving';
import { keyLabel } from '../keys';
import { Icon } from './icons';
import { CommandMenu, type Command } from './Menu';
import { useUncommitted } from './useUncommitted';

interface Props {
  name: string;
  back?: { url: string; label: string };
  readOnly: boolean;
  /** null = never saved */
  state: LiveState | null;
  waiting: boolean;
  /** Runs of a workflow that is off by now. */
  openRuns?: { count: number; ask: () => void };
  saving: Saving | null;
  reviewing?: boolean;
  history?: { canUndo: boolean; canRedo: boolean; undo: () => void; redo: () => void };
  /** What has to be done before it can go live, and what is only worth a look. */
  issues: { missing: number; open: number };
  commands: Command[][];
  onRename: (name: string) => void;
  onIssues: () => void;
  onTest?: () => void;
  testing: boolean;
  /** Change the workflow by describing it. */
  onAssist?: () => void;
  assisting: boolean;
  /** Buttons that come and go */
  first?: ReactNode;
  children?: ReactNode;
}

export function TopBar(props: Props): JSX.Element {
  const { name, back, readOnly, state, waiting, openRuns, saving, history, issues, commands } = props;
  const [menu, setMenu] = useState<HTMLElement | null>(null);
  // On a phone there's no room for the arrows
  const tiny = menu !== null && !menu.parentElement?.querySelector<HTMLElement>('.wfe-top__undo')?.offsetWidth;
  const undoing: Command[] = history
    ? [
        { label: t('Undo'), icon: 'undo', disabled: !history.canUndo, run: history.undo },
        { label: t('Redo'), icon: 'redo', disabled: !history.canRedo, run: history.redo },
      ]
    : [];
  const count = issues.missing || issues.open;
  const toFinish = issues.missing > 0 ? plural(count, t('1 thing to finish'), t('%1 things to finish')) : plural(count, t('1 thing to check'), t('%1 things to check'));
  return (
    <header className="wfe-top">
      {back && (
        <a className="wfe-iconbutton" href={back.url} title={back.label} aria-label={back.label}>
          <Icon name="arrowLeft" />
        </a>
      )}
      <div className="wfe-heading">
        <NameField name={name} readOnly={readOnly} onRename={props.onRename} />
        <div className="wfe-heading__meta">
          {state !== null && <span className={`wfe-state is-${state}`}>{{ on: t('On'), off: t('Off'), trial: t('Trial run'), stopped: t('Off after errors') }[state]}</span>}
          {openRuns && openRuns.count > 0 && (
            <button type="button" className="wfe-link wfe-top__runs" onClick={openRuns.ask}>
              {plural(openRuns.count, t('1 run still going'), t('%1 runs still going'))}
            </button>
          )}
          {props.reviewing ? (
            <span className="wfe-state is-preview" role="status">{t('Preview only')}</span>
          ) : saving ? (
            <SaveState saving={saving} waiting={waiting} />
          ) : state !== null && waiting && <span className="wfe-saving"><DraftState readOnly /></span>}
        </div>
      </div>
      <span className="wfe-top__space" />
      {props.first}
      {count > 0 && (
        <button type="button" className={`wfe-button wfe-top__issues${issues.missing > 0 ? ' is-warning' : ''}`} data-count={count} title={toFinish} aria-label={toFinish} onClick={props.onIssues}>
          <Icon name="warning" size={16} />
          <span className="wfe-top__long">{toFinish}</span>
        </button>
      )}
      {history && (
        <>
          <button type="button" className="wfe-iconbutton wfe-top__undo" title={`${t('Undo')} (${keyLabel('Ctrl+Z')})`} aria-label={t('Undo')} disabled={!history.canUndo} onClick={history.undo}>
            <Icon name="undo" />
          </button>
          <button type="button" className="wfe-iconbutton wfe-top__undo" title={`${t('Redo')} (${keyLabel('Ctrl+Shift+Z')})`} aria-label={t('Redo')} disabled={!history.canRedo} onClick={history.redo}>
            <Icon name="redo" />
          </button>
        </>
      )}
      {props.onAssist && (
        <button type="button" className="wfe-button" title={t('Change with AI')} aria-label={t('Change with AI')} aria-pressed={props.assisting} onClick={props.onAssist}>
          <Icon name="wand" size={16} />
          <span className="wfe-top__long">{t('Change with AI')}</span>
        </button>
      )}
      {props.onTest && (
        <button type="button" className="wfe-button" title={t('Test')} aria-label={t('Test')} aria-pressed={props.testing} onClick={props.onTest}>
          <Icon name="play" size={16} />
          <span className="wfe-top__long">{t('Test')}</span>
        </button>
      )}
      {commands.some((group) => group.length > 0) && (
        <button type="button" className="wfe-iconbutton" title={t('More')} aria-label={t('More')} aria-haspopup="menu" aria-expanded={menu !== null} onClick={(e) => setMenu(menu === null ? e.currentTarget : null)}>
          <Icon name="dots" />
        </button>
      )}
      {menu && <CommandMenu anchor={menu} label={t('More')} commands={[tiny ? undoing : [], ...commands]} onClose={() => setMenu(null)} />}
      {props.children}
    </header>
  );
}

function NameField({ name, readOnly, onRename }: { name: string; readOnly: boolean; onRename: (name: string) => void }): JSX.Element {
  const [text, setText] = useState(name);
  useEffect(() => setText(name), [name]);
  const isNew = !readOnly && text.trim() !== '' && text.trim() !== name;
  useUncommitted(isNew, () => onRename(text.trim()));
  if (readOnly) {
    return <h1 className="wfe-name" title={name}>{name}</h1>;
  }
  return (
    <span className="wfe-name">
      {/* Sizes the field to its text */}
      <span aria-hidden="true">{text || t('Name')}</span>
      <input
        type="text"
        aria-label={t('Name of the workflow')}
        placeholder={t('Name')}
        value={text}
        size={1}
        maxLength={255}
        onChange={(e) => setText(e.target.value)}
        onBlur={() => (isNew ? onRename(text.trim()) : setText(name))}
        onKeyDown={(e) => {
          if (e.key === 'Enter') {
            e.currentTarget.blur();
          } else if (e.key === 'Escape') {
            setText(name);
          }
        }}
      />
    </span>
  );
}

function DraftState({ readOnly = false }: { readOnly?: boolean }): JSX.Element {
  const detail = readOnly ? t('With changes that aren’t live yet') : t('Saved. Your changes aren’t live yet.');
  return (
    <>
      <span className="wfe-saving__full">{detail}</span>
      <span className="wfe-saving__short" title={detail}>{t('Draft')}</span>
    </>
  );
}

function SaveState({ saving, waiting }: { saving: Saving; waiting: boolean }): JSX.Element | null {
  const { phase, saved } = saving;
  if (phase === 'failed') {
    return (
      <span className="wfe-saving is-error" role="alert">
        {t('Couldn’t save. Trying again…')}{' '}
        <button type="button" className="wfe-link" onClick={() => void saving.flush()}>
          {t('Save now')}
        </button>
      </span>
    );
  }
  if (phase === 'refused' || phase === 'conflict' || phase === 'signedOut') {
    return <span className="wfe-saving is-error">{t('Not saved')}</span>;
  }
  if (saved === null && phase === 'saved') {
    return null;
  }
  return (
    <span className="wfe-saving" role="status">
      {phase === 'saved' ? (waiting ? <DraftState /> : t('Saved')) : t('Saving…')}
    </span>
  );
}
