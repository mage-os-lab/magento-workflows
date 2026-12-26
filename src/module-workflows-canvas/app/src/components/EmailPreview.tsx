/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useId, useRef, useState } from 'react';
import { messageOf, type Api, type EmailPreview as Email } from '../flow/api';
import type { Doc } from '../flow/doc';
import type { RecentRecord } from '../flow/variables';
import { t } from '../i18n';
import { Icon } from './icons';
import { RecordPicker } from './RecordPicker';

/** What an email of the workflow is filled with. */
export interface EmailData {
  api: Api;
  /** For people who may not search */
  recent: RecentRecord[];
  /** The one of the last test */
  record: RecentRecord | null;
  /** The next test takes the same */
  onRecord: (record: RecentRecord) => void;
}

/** Like in a mailbox: a link opens elsewhere, which isn't possible here, and a plain text gets the usual font. */
function asMessage(html: string): string {
  const base = '<base target="_blank">';
  return /<head[^>]*>/i.test(html) ? html.replace(/<head[^>]*>/i, `$&${base}`) : `${base}<style>body { font: 14px/1.5 Arial, sans-serif; margin: 16px 24px }</style>${html}`;
}

/** The finished email as it will arrive, and a copy of it for the person who writes it. */
export function EmailPreview({ api, doc, recent, record: first, step, canSend, onRecord, onClose }: EmailData & { doc: Doc; step: string; canSend: boolean; onClose: () => void }): JSX.Element {
  const dialog = useRef<HTMLDialogElement>(null);
  const address = useId();
  const [record, setRecord] = useState(first);
  const [email, setEmail] = useState<Email | null>(null);
  const [isLoading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  /** null = the own address */
  const [to, setTo] = useState<string | null>(null);
  /** Address the test went to, '' while it's sent */
  const [sent, setSent] = useState<string | null>(null);
  const example = api.testExample(doc);
  const hasRecord = !example && doc.meta.entityType !== 'none';
  const isChoosing = hasRecord && record === null;
  const failed = (e: unknown): void => setError(messageOf(e));

  useEffect(() => dialog.current?.showModal(), []);
  useEffect(() => {
    if (isChoosing) {
      return undefined;
    }
    let current = true;
    setLoading(true);
    setError(null);
    setSent(null);
    api
      .emailPreview(doc, step, record)
      .then(
        (answer) => current && setEmail(answer),
        (e: unknown) => {
          if (current) {
            setEmail(null);
            failed(e);
          }
        },
      )
      .finally(() => current && setLoading(false));
    return () => {
      current = false;
    };
    // The email of the moment it was asked for
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [record, isChoosing]);

  const isBusy = email === null || isLoading || isChoosing || sent === '';
  const target = to ?? email?.testTo;
  const send = (): void => {
    setError(null);
    setSent('');
    api.emailTest(doc, step, record, target?.trim() || undefined).then(setSent, (e: unknown) => {
      setSent(null);
      failed(e);
    });
  };
  return (
    <dialog
      ref={dialog}
      className="wfe wfe-dialog wfe-email"
      aria-label={t('Preview')}
      onClose={onClose}
      // The second click of a double click on the button that opened it isn't meant for the background
      onClick={(e) => e.target === e.currentTarget && e.detail < 2 && dialog.current?.close()}
    >
      <header>
        <h2>{t('Preview')}</h2>
        <button type="button" className="wfe-iconbutton" title={t('Close')} aria-label={t('Close')} onClick={() => dialog.current?.close()}>
          <Icon name="close" />
        </button>
      </header>
      <div className="wfe-email__with">
        {hasRecord ? (
          <RecordPicker
            label={t('With the data of')}
            doc={doc}
            api={api}
            recent={recent}
            record={record}
            takesNewest
            onRecord={(next) => {
              setRecord(next);
              if (next !== null) {
                onRecord(next);
              }
            }}
          />
        ) : (
          <p>{example ?? t('With what the search finds right now.')}</p>
        )}
        {canSend && (
          <form
            noValidate
            onSubmit={(e) => {
              e.preventDefault();
              if (!isBusy) {
                send();
              }
            }}
          >
            {target !== undefined && (
              <>
                <label htmlFor={address}>{t('Send a test to')}</label>
                <input
                  id={address}
                  type="email"
                  value={target}
                  onChange={(e) => {
                    setTo(e.target.value);
                    setSent(null);
                    setError(null);
                  }}
                />
              </>
            )}
            {/* A disabled button would lose the keyboard */}
            <button type="submit" className="wfe-button" aria-disabled={isBusy}>
              <Icon name="mail" size={16} />
              {target === undefined ? t('Send me a test') : t('Send')}
            </button>
          </form>
        )}
      </div>
      <p className={`wfe-email__status${sent ? ' is-done' : ''}`} role="status">
        {error !== null ? (
          <span className="wfe-hint is-error">{error}</span>
        ) : sent ? (
          <>
            <Icon name="check" size={16} />
            {t('Sent to %1.').replace('%1', sent)}
          </>
        ) : (
          (sent === '' && t('Sending…')) || (isLoading && !isChoosing && t('Loading…')) || (email?.notes ?? []).join(' ')
        )}
      </p>
      {email && (
        <>
          <dl>
            <dt>{t('To')}</dt>
            <dd>{email.to || '–'}</dd>
            <dt>{t('Subject')}</dt>
            <dd>{email.subject || '–'}</dd>
          </dl>
          {/* Without scripts, forms and links: it's a picture of the email */}
          <iframe title={t('Email')} sandbox="" srcDoc={asMessage(email.html)} />
        </>
      )}
    </dialog>
  );
}
