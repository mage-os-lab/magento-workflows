/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, type ReactNode } from 'react';
import type { Issue } from '../flow/issues';
import { t } from '../i18n';
import { Icon, type IconName } from './icons';

interface PanelProps {
  title: string;
  icon?: IconName;
  tone?: string;
  kind?: string;
  /** Opened by a button elsewhere: the keyboard goes on here, and back to the button afterwards. */
  takesFocus?: boolean;
  onClose?: () => void;
  tools?: ReactNode;
  children: ReactNode;
  footer?: ReactNode;
}

export function Panel({ title, icon, tone, kind, takesFocus = false, onClose, tools, children, footer }: PanelProps): JSX.Element {
  const box = useRef<HTMLElement>(null);
  useEffect(() => {
    if (!takesFocus) {
      return undefined;
    }
    const opener = document.activeElement as HTMLElement | null;
    box.current?.focus({ preventScroll: true });
    return () => {
      if (document.activeElement === null || document.activeElement === document.body) {
        opener?.focus({ preventScroll: true });
      }
    };
  }, [takesFocus]);
  return (
    <aside className="wfe-panel" ref={box} tabIndex={takesFocus ? -1 : undefined} aria-label={title}>
      <header className={`wfe-panel__head wfe-tone-${tone ?? 'none'}`}>
        {icon && (
          <span className="wfe-card__icon">
            <Icon name={icon} size={20} />
          </span>
        )}
        <div>
          {kind && <span className="wfe-card__kind">{kind}</span>}
          <h2>{title}</h2>
        </div>
        {tools}
        {onClose && (
          <button type="button" className="wfe-iconbutton" title={t('Close')} aria-label={t('Close')} onClick={onClose}>
            <Icon name="close" />
          </button>
        )}
      </header>
      <div className="wfe-panel__body">{children}</div>
      {footer && <div className="wfe-panel__foot">{footer}</div>}
    </aside>
  );
}

/** For what only the merchant knows to be done. */
export function DoneButton({ issue, onDone }: { issue: Issue; onDone: (todo: string) => void }): JSX.Element | null {
  const { todo } = issue;
  return todo === undefined ? null : (
    <button type="button" className="wfe-link" aria-label={`${t('Done')}: ${todo}`} onClick={() => onDone(todo)}>
      <Icon name="check" size={14} />
      {t('Done')}
    </button>
  );
}

/** To the page where something is set up, next to the workflow and not instead of it. */
export const SetupLink = ({ url }: { url: string }): JSX.Element => (
  <a className="wfe-link" href={url} target="_blank" rel="noreferrer">
    {t('Set it up')}
  </a>
);

export function IssueList({ issues, onDone = () => undefined }: { issues: Issue[]; onDone?: (todo: string) => void }): JSX.Element | null {
  return issues.length === 0 ? null : (
    <ul className="wfe-issues" aria-label={t('Needs attention')}>
      {issues.map((issue) => (
        <li key={issue.text}>
          <Icon name="warning" size={16} />
          <span>
            {issue.text} {issue.link && <SetupLink url={issue.link} />}
          </span>
          <DoneButton issue={issue} onDone={onDone} />
        </li>
      ))}
    </ul>
  );
}

/** Why the fields below can't be changed. */
export function Locked({ text }: { text: string }): JSX.Element {
  return (
    <p className="wfe-locked">
      <Icon name="lock" size={16} />
      {text}
    </p>
  );
}
