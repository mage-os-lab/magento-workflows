/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, useState } from 'react';
import { send } from '../flow/http';
import { t } from '../i18n';
import { Icon } from './icons';

interface Answer {
  missing: { text: string; url: string } | null;
}

function isAdminLink(url: string): boolean {
  if (!url) return false;
  try {
    const target = new URL(url, document.baseURI);
    return target.origin === location.origin && target.protocol === location.protocol;
  } catch {
    return false;
  }
}

/** Check local settings on opening this step, then on return from its setup page. */
export function ActionSetup({ step, url, formKey }: { step: string; url: string; formKey: string }): JSX.Element | null {
  const [answer, setAnswer] = useState<Answer | 'failed'>();
  const [attempt, setAttempt] = useState(0);
  const [busy, setBusy] = useState(false);
  const leftForSetup = useRef(false);

  useEffect(() => {
    const controller = new AbortController();
    const { signal } = controller;
    setBusy(true);
    void send<Answer>({ formKey }, url, { step }, signal)
      .then(({ ok, body }) => {
        if (signal.aborted) return;
        const missing = body?.missing;
        const valid = missing === null || (typeof missing?.text === 'string' && missing.text.trim() && typeof missing.url === 'string');
        setAnswer(ok && valid ? body : 'failed');
      })
      .catch(() => {
        if (!signal.aborted) setAnswer('failed');
      })
      .finally(() => {
        if (!signal.aborted) setBusy(false);
      });
    return () => controller.abort();
  }, [step, url, formKey, attempt]);

  useEffect(() => {
    const onReturn = (): void => {
      if (leftForSetup.current && !document.hidden) {
        leftForSetup.current = false;
        setAttempt((n) => n + 1);
      }
    };
    window.addEventListener('focus', onReturn);
    document.addEventListener('visibilitychange', onReturn);
    return () => {
      window.removeEventListener('focus', onReturn);
      document.removeEventListener('visibilitychange', onReturn);
    };
  }, []);

  if (answer === undefined || (answer !== 'failed' && !answer.missing && attempt === 0)) return null;
  const failed = answer === 'failed';
  const need = failed ? null : answer.missing;
  const found = !failed && need === null;

  return (
    <div className={'wfe-service-setup' + (found ? ' is-found' : '')} aria-busy={busy}>
      <Icon name={found ? 'check' : 'link'} size={18} />
      <div>
        <p role="status">{failed ? t('Couldn’t check the settings for this step.') : need?.text ?? t('Settings found. No live test was run.')}</p>
        <div className="wfe-service-setup__actions">
          {need && isAdminLink(need.url) && (
            <a className="wfe-link" href={need.url} target="_blank" rel="noopener noreferrer" onClick={() => { leftForSetup.current = true; }}>
              {t('Set it up')} <span className="wfe-sr">{t('(opens in a new tab)')}</span><span aria-hidden="true">↗</span>
            </a>
          )}
          <button type="button" className="wfe-link" aria-disabled={busy} onClick={() => {
            if (busy) return;
            leftForSetup.current = false;
            setAttempt((n) => n + 1);
          }}>
            {busy ? t('Checking…') : t('Check again')}
          </button>
        </div>
      </div>
    </div>
  );
}
