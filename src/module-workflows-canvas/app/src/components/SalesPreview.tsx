/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { groupedReport } from '../flow/reports';
import { useLayoutEffect, useRef, useState } from 'react';
import { send } from '../flow/http';
import { unfinished } from '../flow/issues';
import { t } from '../i18n';
import { formOf } from '../steps';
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

interface Ranked {
  from: string;
  to: string;
  metric: string;
  currency: string;
  rows: Array<{ label: string; value: string; number: number }>;
  total: number;
}

interface Selected {
  columns: string[];
  rows: Array<{ cells: string[] }>;
  from: string;
  to: string;
  total: number;
  currency: string;
}

type PreviewData = Figures | ((Ranked | Selected) & { groupLabel: string; metricLabel: string; title: string });

/** A date the merchant has since hidden must not keep an old report on screen. */
export function SalesPreview({ config, settings, action }: { config: MountConfig; settings: Record<string, unknown>; action: string }): JSX.Element | null {
  const spec = groupedReport(action);
  const grouped = spec?.kind;
  const stock = grouped === 'inventory';
  const visits = grouped === 'visits';
  const endpoint = config.endpoints[spec?.endpoint ?? 'salesPreview'];
  if (!endpoint || !config.grants.manage || !config.grants.dryRun) return null;
  const query = grouped && settings.report_mode === 'query';
  const dates: string[] = [];
  if (!query && !stock && settings.period === 'custom') dates.push('from', 'to');
  if (!grouped && settings.comparison === 'custom') dates.push('comparison_from', 'comparison_to');
  const fields = query ? ['report_mode', 'query', visits ? 'audience' : 'conditions'] : grouped
    ? [...(stock ? [] : ['period']), 'group_by', 'sort', 'direction', 'limit', visits ? 'audience' : 'conditions', ...dates]
    : ['period', 'comparison', 'conditions', ...dates];
  const form = formOf(config, action);
  const current = Object.fromEntries(fields.map((key) => [
    key, String(settings[key] ?? (grouped ? form.find((f) => f.name === key)?.default : '') ?? ''),
  ]));
  const incomplete = !visits && unfinished(current.conditions, stock ? 'data.find_stock' : 'data.find_orders');
  if (incomplete || (query && !current.query.trim()) || dates.some((key) => !current[key].trim())) {
    return <span className="wfe-hint">{grouped ? t('Finish the required settings to preview the report.') : t('Finish the dates and filters to preview sales.')}</span>;
  }
  if (Object.values(current).some((value) => /\{[{%]/.test(value))) {
    return <span className="wfe-hint">{grouped ? t('Use Test to preview a report with values from another step or record.') : t('Use Test to preview sales with values from another step or record.')}</span>;
  }
  const report = JSON.stringify({ settings: current, websites: config.workflow?.websiteIds ?? [], grouped });
  const label = (name: string, value: string): string =>
    form.find((field) => field.name === name)?.options?.find((option) => option.value === value)?.label ?? value;
  const rank = spec && current.sort === 'key' ? spec.defaultMetric : current.sort;
  const title = visits ? t('Product visits preview') : stock ? t('Inventory preview') : t('Sales preview');
  return <Preview key={report} config={config} endpoint={endpoint} report={report}
    labels={grouped ? { title, groupLabel: label('group_by', current.group_by), metricLabel: label('sort', rank) } : undefined} />;
}

/** Only a click requests figures. Replacing the period, scope or a filter disposes of that request. */
function Preview({ config, endpoint, report, labels }: {
  config: MountConfig;
  endpoint: string;
  report: string;
  labels?: { groupLabel: string; metricLabel: string; title: string };
}): JSX.Element {
  const request = useRef<AbortController | null>(null);
  const [busy, setBusy] = useState(false);
  const [data, setData] = useState<PreviewData | null>(null);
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
    const fallback = labels ? t('Couldn’t load the report. Try again.') : t('Couldn’t load the sales figures. Try again.');
    try {
      const { ok, body } = await send<Figures | Ranked | Selected>(config, endpoint, { report }, controller.signal);
      if (controller.signal.aborted) return;
      if (ok && labels && 'rows' in body && Array.isArray(body.rows)) setData({ ...body, ...labels });
      else if (ok && 'selected' in body && body.selected) setData(body);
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
          {labels
            ? (busy ? t('Getting report…') : data ? t('Refresh report') : t('Preview report'))
            : (busy ? t('Getting sales figures…') : data ? t('Refresh sales preview') : t('Preview sales'))}
        </button>
        {data && !busy && (
          <button type="button" className="wfe-link" aria-haspopup="dialog" onClick={() => setExpanded(true)}>
            <Icon name="fit" size={16} />
            {t('Larger view')}
          </button>
        )}
      </div>
      {error && <span role="alert" className="wfe-hint is-error">{error}</span>}
      <div aria-live="polite" aria-busy={busy}>{data && !expanded && <ReportTable data={data} />}</div>
      {data && expanded && <SalesDialog data={data} onClose={() => setExpanded(false)} />}
    </div>
  );
}

function SalesDialog({ data, onClose }: { data: PreviewData; onClose: () => void }): JSX.Element {
  const title = 'rows' in data ? data.title : t('Sales preview');
  const dialog = useRef<HTMLDialogElement>(null);
  useLayoutEffect(() => dialog.current?.showModal(), []);
  return (
    <dialog ref={dialog} className="wfe wfe-dialog wfe-sales-dialog" aria-label={title} onClose={onClose}>
      <header>
        <h2>{title}</h2>
        <button type="button" className="wfe-iconbutton" aria-label={t('Close')} onClick={() => dialog.current?.close()}>
          <Icon name="close" />
        </button>
      </header>
      <ReportTable data={data} enlarged />
    </dialog>
  );
}

function ReportTable({ data, enlarged = false }: { data: PreviewData; enlarged?: boolean }): JSX.Element {
  if ('selected' in data) return <Totals data={data} />;
  if (data.rows.length === 0) return <p className="wfe-hint">{t('No groups matched the report.')}</p>;
  const range = data.from === data.to ? data.from : data.from + ' – ' + data.to;
  if ('columns' in data) {
    const rows = enlarged ? data.rows : data.rows.slice(0, 5);
    return (
      <div className="wfe-sales-figures">
        <div className="wfe-query-results" role="region" aria-label={t('Report rows')} tabIndex={0}>
          <table>
            <caption>{range || t('Current inventory')}{data.currency ? ' · ' + data.currency : ''}</caption>
            <thead><tr>{data.columns.map((name, i) => <th key={i} scope="col">{name}</th>)}</tr></thead>
            <tbody>{rows.map((row, i) => (
              <tr key={i}>{row.cells.map((value, j) => <td key={j}>{value}</td>)}</tr>
            ))}</tbody>
          </table>
        </div>
        <p className="wfe-hint">{t('Showing %1 of %2 rows').replace('%1', String(rows.length)).replace('%2', String(data.total))}</p>
      </div>
    );
  }
  const visible = enlarged ? data.rows : data.rows.slice(0, 5);
  const largest = Math.max(0, ...data.rows.map((row) => Math.abs(row.number)));
  return (
    <div className="wfe-sales-figures wfe-ranking">
      <table>
        <caption>{range || t('Current inventory')}{data.currency ? ' · ' + data.currency : ''}</caption>
        <thead><tr><th scope="col">{data.groupLabel}</th><th scope="col">{data.metricLabel}</th></tr></thead>
        <tbody>
          {visible.map((row, i) => (
            <tr key={i}>
              <th scope="row">{row.label}</th>
              <td>
                {row.value}
                <span aria-hidden="true" className={row.number < 0 ? 'is-negative' : ''}>
                  <i style={{ width: (largest ? Math.abs(row.number) * 100 / largest : 0) + '%' }} />
                </span>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <p>{t('Showing %1 of %2 groups').replace('%1', String(visible.length)).replace('%2', String(data.total))}</p>
    </div>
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
