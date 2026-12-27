/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */


import { useEffect, useState } from 'react';
import { t } from '../i18n';
import { messageOf, type Api, type Recording } from '../flow/api';
import type { Doc } from '../flow/doc';
import { moneyExample, soundsLikeMoney } from '../flow/formats';
import { variableLabel } from '../flow/variables';
import { Icon } from './icons';

type Sample = Extract<Recording, { state: 'ready' }>;

/** The reviewed values are formatted. The test receives the original decimals. */
function display(field: string, value: string, currency?: string): string {
  if (['is_in_stock', 'is_active', 'customer_is_guest'].includes(field) && ['0', '1'].includes(value)) {
    return value === '1' ? t('Yes') : t('No');
  }
  return currency && /^[A-Z]{3}$/.test(currency) && soundsLikeMoney(field) ? moneyExample(value, currency) : value;
}

/** Choosing a different test, closing the panel or changing the start ends the wait. */
export function RecordEvent({ api, doc, workflowId, disabled, onUse, onReview }: {
  api: Api; doc: Doc; workflowId: number; disabled: boolean; onUse: (sample: Sample) => void; onReview: (active: boolean) => void;
}): JSX.Element {
  const [request, setRequest] = useState<Doc | null>(null);
  const [sample, setSample] = useState<Sample | null>(null);
  const [error, setError] = useState('');

  // The sticky Run test button still points at the previous record until Use event.
  const active = request !== null || sample !== null;
  useEffect(() => {
    onReview(active);
    return () => onReview(false);
  }, [active, onReview]);

  useEffect(() => {
    if (!request) return undefined;
    let done = false;
    let timer: ReturnType<typeof setTimeout>;
    let id = '';
    let until = 0;
    const stop = (): void => {
      if (id) void api.recordEvent(request, workflowId, 'cancel', id).catch(() => undefined);
      id = '';
    };
    const check = async (): Promise<void> => {
      try {
        const answer = await api.recordEvent(request, workflowId, id ? 'check' : 'start', id);
        if (answer.state === 'waiting' && answer.id) {
          id = answer.id;
          until = Date.now() + Math.min(answer.seconds ?? 300, 300) * 1000;
        }
        // A start may finish after the panel was closed. Still release its subscription.
        if (done) {
          stop();
          return;
        }
        if (answer.state === 'waiting' && id && Date.now() < until) {
          timer = setTimeout(() => void check(), 4000);
          return;
        }
        if (answer.state === 'ready') {
          id = '';
          setSample(answer);
        } else {
          setError(t('The recording ended without a sample. Try again or choose a record.'));
        }
        setRequest(null);
      } catch (e) {
        if (!done) {
          setError(messageOf(e, t('Couldn’t record this event. Please try again.')));
          setRequest(null);
        }
      }
    };
    void check();
    return () => {
      done = true;
      clearTimeout(timer);
      stop();
    };
  }, [api, request, workflowId]);

  if (request) {
    return (
      <div className="wfe-tests__box">
        <div className="wfe-tests__bar">
          <strong role="status"><Icon name="clock" size={16} />{t('Waiting for an event…')}</strong>
          <button type="button" className="wfe-link" onClick={() => setRequest(null)}>{t('Stop recording')}</button>
        </div>
        <p>{t('Keep this panel open for up to five minutes. You can try the event in another tab. Recording won’t turn on this workflow.')}</p>
      </div>
    );
  }
  if (sample) {
    return (
      <div className="wfe-tests__box">
        <strong role="status">{t('Event received')}</strong>
        <span>{sample.record.label}</span>
        {Object.keys(sample.values).length > 0 && (
          <dl className="wfe-tests__sample">
            {Object.entries(sample.values).map(([field, value]) => (
              <div key={field}><dt>{variableLabel('trigger.' + field)}</dt><dd>{display(field, value, sample.values.order_currency_code)}</dd></div>
            ))}
          </dl>
        )}
        <p>{t('Use this record and the values shown here in place of your current test inputs. Other details come from the current record.')}</p>
        <div className="wfe-tests__bar">
          <button type="button" className="wfe-link" onClick={() => setSample(null)}>{t('Dismiss')}</button>
          <button type="button" className="wfe-button" disabled={disabled} onClick={() => { onUse(sample); setSample(null); }}>
            {t('Use event')}
          </button>
        </div>
      </div>
    );
  }
  return (
    <>
      <button type="button" className="wfe-button" disabled={disabled} onClick={() => { setError(''); setRequest(doc); }}>
        <Icon name="clock" size={16} />{t('Record next event')}
      </button>
      {error && <p role="alert">{error}</p>}
    </>
  );
}
