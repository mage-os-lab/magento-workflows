/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useLayoutEffect, useRef, useState } from 'react';
import { send } from '../flow/http';
import { unfinished } from '../flow/issues';
import { t } from '../i18n';
import type { MountConfig } from '../types';
import { Icon } from './icons';

interface Period {
  from: string;
  to: string;
  orders: string;
  revenue: string;
  refunded: string;
  afterRefunds: string;
  average: string;
}

interface Figures {
  currency: string;
  selected: Period;
  comparison?: Period;
  change?: { revenue: string; afterRefunds: string; percent: string };
}

/** A date the merchant has since hidden must not keep an old report on screen. */
export function SalesPreview({ config, settings }: { config: MountConfig; settings: Record<string, unknown> }): JSX.Element | null {
  if (!config.endpoints.salesPreview || !config.grants.manage || !config.grants.dryRun) return null;
  const dates: string[] = [];
  if (settings.period === 'custom') dates.push('from', 'to');
  if (settings.comparison === 'custom') dates.push('comparison_from', 'comparison_to');
  const fields = ['period', 'comparison', 'conditions', ...dates];
  const current = Object.fromEntries(fields.map((key) => [key, String(settings[key] ?? '')]));
  if (unfinished(current.conditions, 'data.find_orders') || dates.some((key) => !current[key].trim())) {
    return <span className="wfe-hint">{t('Finish the dates and filters to preview sales.')}</span>;
  }
  if (Object.values(current).some((value) => /\{[{%]/.test(value))) {
    return <span className="wfe-hint">{t('Use Test to preview sales with values from another step or record.')}</span>;
  }
  const report = JSON.stringify({ settings: current, websites: config.workflow?.websiteIds ?? [] });
  return <Preview key={report} config={config} report={report} />;
}

/** Only a click requests figures. Replacing the period, scope or a filter disposes of that request. */
function Preview({ config, report }: { config: MountConfig; report: string }): JSX.Element {
  const request = useRef<AbortController | null>(null);
  const [busy, setBusy] = useState(false);
  const [data, setData] = useState<Figures | null>(null);
  const [error, setError] = useState('');
  const [expanded, setExpanded] = useState(false);
  const panel = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => () => request.current?.abort(), []);
  useLayoutEffect(() => {
    const preview = panel.current;
    if (!data || !preview?.contains(document.activeElement)) return;
    const body = preview.closest('.wfe-panel__body');
    if (body && preview.scrollHeight > body.clientHeight) setExpanded(true);
    else preview.scrollIntoView({ block: 'nearest' });
  }, [data]);
  const load = async (): Promise<void> => {
    if (request.current) return;
    const controller = new AbortController();
    request.current = controller;
    setBusy(true);
    setError('');
    const fallback = t('Couldn’t load the sales figures. Try again.');
    try {
      const { ok, body } = await send<Figures>(config, config.endpoints.salesPreview, { report }, controller.signal);
      if (controller.signal.aborted) return;
      if (ok && body.selected) setData(body);
      else {
        setData(null);
        setError(body.error || fallback);
      }
    } catch {
      if (!controller.signal.aborted) {
        setData(null);
        setError(fallback);
      }
    } finally {
      if (!controller.signal.aborted) {
        setBusy(false);
        request.current = null;
      }
    }
  };
  return (
    <div className="wfe-sales-preview" ref={panel}>
      <div className="wfe-sales-preview__actions">
        <button type="button" className="wfe-link" aria-disabled={busy} onClick={() => void load()}>
          <Icon name="calculator" size={16} />
          {busy ? t('Getting sales figures…') : data ? t('Refresh sales preview') : t('Preview sales')}
        </button>
        {data && !busy && (
          <button type="button" className="wfe-link" aria-haspopup="dialog" onClick={() => setExpanded(true)}>
            <Icon name="fit" size={16} />
            {t('Larger view')}
          </button>
        )}
      </div>
      {error && <span role="alert" className="wfe-hint is-error">{error}</span>}
      <div aria-live="polite" aria-busy={busy}>{data && !expanded && <Totals data={data} />}</div>
      {data && expanded && <SalesDialog data={data} onClose={() => setExpanded(false)} />}
    </div>
  );
}

function SalesDialog({ data, onClose }: { data: Figures; onClose: () => void }): JSX.Element {
  const dialog = useRef<HTMLDialogElement>(null);
  useLayoutEffect(() => dialog.current?.showModal(), []);
  return (
    <dialog ref={dialog} className="wfe wfe-dialog wfe-sales-dialog" aria-label={t('Sales preview')} onClose={onClose}>
      <header>
        <h2>{t('Sales preview')}</h2>
        <button type="button" className="wfe-iconbutton" aria-label={t('Close')} onClick={() => dialog.current?.close()}>
          <Icon name="close" />
        </button>
      </header>
      <Totals data={data} />
    </dialog>
  );
}

function Totals({ data: { currency, selected, comparison, change } }: { data: Figures }): JSX.Element {
  const range = ({ from, to }: Period): string => from === to ? from : from + ' – ' + to;
  const metrics = [
    ['orders', t('Orders')],
    ['revenue', t('Revenue')],
    ['refunded', t('Refunded')],
    ['afterRefunds', t('After refunds')],
    ['average', t('Average order')],
  ] as const;
  return (
    <div className="wfe-sales-figures">
      <table>
        <caption>{t('Sales in %1').replace('%1', currency)}</caption>
        <thead>
          <tr>
            <th scope="col">{t('Period')}</th>
            <th scope="col">{range(selected)}</th>
            {comparison && <th scope="col">{range(comparison)}</th>}
          </tr>
        </thead>
        <tbody>
          {metrics.map(([name, label]) => (
            <tr key={name}>
              <th scope="row">{label}</th>
              <td>{selected[name]}</td>
              {comparison && <td>{comparison[name]}</td>}
            </tr>
          ))}
        </tbody>
      </table>
      {change && <dl>
        <dt>{t('Revenue change')}</dt>
        <dd>{change.revenue}{change.percent && ' (' + change.percent + ')'}</dd>
        <dt>{t('Change after refunds')}</dt>
        <dd>{change.afterRefunds}</dd>
      </dl>}
    </div>
  );
}
