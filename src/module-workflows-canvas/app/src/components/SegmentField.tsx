/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { messageOf } from '../flow/api';
import { bodyOf, send } from '../flow/http';
import { criteriaOf, included, initialRule, presets, problem, shownRules, type Choices, type Segment, type SegmentOption, type SegmentSuggestion } from '../flow/segmentRules';
import { numberLabel, plural, t } from '../i18n';
import type { MountConfig } from '../types';
import { labelled } from './FormState';
import { Icon } from './icons';
import { RuleRow } from './SegmentRule';

interface Props {
  config: MountConfig;
  value: string;
  suggestion?: SegmentSuggestion;
  onChange: (value: string) => void;
}

/** The saved code is the only setting on a workflow, even when it came from a copy. */
export function SegmentField({ id, config, value, suggestion, readOnly, onChange }: Props & { id: string; readOnly: boolean }): JSX.Element {
  const [view, show] = useState<'new' | 'read' | 'review'>();
  const { segments } = config;
  if (!segments) return <span className="wfe-hint">{value ? t('Saved segment') : t('Ask a workflow manager to choose a segment.')}</span>;
  const { options, error } = segments;
  const found = options?.some((option) => option.value === value);
  return (
    <div className="wfe-segments">
      <select {...labelled(id)} value={value} disabled={readOnly || !options?.length} onChange={(event) => onChange(event.target.value)}>
        <option value="">{!options ? t('Loading…') : options.length === 0 ? t('No saved segments yet') : t('Choose a segment')}</option>
        {value && !found && <option disabled value={value}>{options ? t('No longer available') : t('Saved segment')}</option>}
        {options?.map((option) => <option key={option.value} value={option.value} disabled={!included(option, config)}>{option.label}</option>)}
      </select>
      {error && <span role="alert" className="wfe-hint is-error">{error} <button type="button" className="wfe-link" onClick={segments.retry}>{t('Try again')}</button></span>}
      {!readOnly && options && <div>
        {!value && suggestion && (
          <button type="button" className="wfe-link" aria-haspopup="dialog" onClick={() => show('review')}>
            <Icon name="sparkles" size={16} />{t('Review suggested conditions')}
          </button>
        )}
        <button type="button" className="wfe-link" aria-haspopup="dialog" onClick={() => show('new')}><Icon name="plus" size={16} />{t('New segment')}</button>
        {found && <button type="button" className="wfe-link" aria-haspopup="dialog" onClick={() => show('read')}>{t('View conditions')}</button>}
      </div>}
      {/* Keep the dialog's own validation separate from the required choice on the card. */}
      {view && createPortal(
        <SegmentDialog config={config} value={view === 'read' ? value : ''} suggestion={view === 'review' ? suggestion : undefined}
          onChange={onChange} onClose={() => show(undefined)} />,
        document.body,
      )}
    </div>
  );
}

function SegmentDialog({ config, value, suggestion, onClose, onChange }: Props & { onClose: () => void }): JSX.Element {
  const dialog = useRef<HTMLDialogElement>(null);
  const [copying, copy] = useState(false);
  const title = suggestion ? t('Review suggested segment') : copying ? t('Copy customer segment') : value ? t('Saved segment') : t('New customer segment');
  const [data, setData] = useState<{ choices: Choices; segment: Segment }>();
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const url = config.endpoints.segments;
  const website = config.workflow?.websiteIds?.[0];
  const formKey = config.formKey;
  useLayoutEffect(() => dialog.current?.showModal(), []);
  useEffect(() => {
    const controller = new AbortController();
    const load = async (): Promise<void> => {
      const choices = await bodyOf(send<Choices>({ formKey }, url, { task: 'choices' }, controller.signal));
      if (!choices.websites.length) throw new Error(t('Choose a website with a store view.'));
      const site = choices.websites.find((w) => Number(w.value) === website) ?? choices.websites[0];
      const segment: Segment = value
        ? (await bodyOf(send<{ segment: Segment }>({ formKey }, url, { task: 'read', code: value }, controller.signal))).segment
        : { websiteId: Number(site.value), name: '', match: suggestion?.match ?? 'all', rules: suggestion?.rules ?? [initialRule('orders')] };
      if (!controller.signal.aborted) setData({ choices, segment: { ...segment, rules: shownRules(segment.rules) } });
    };
    void load().catch((reason) => { if (!controller.signal.aborted) setError(messageOf(reason)); });
    return () => controller.abort();
  }, [value, formKey, url, website, suggestion]);

  const save = async (segment?: Segment): Promise<string> => {
    setSaving(true);
    try {
      const fields: Record<string, string> = segment ? { task: 'save', criteria: criteriaOf(segment, true) } : { task: 'remove', code: value };
      const answer = await bodyOf(send<{ options: SegmentOption[]; code?: string }>({ formKey }, url, fields));
      config.segments?.update(answer.options);
      onChange(answer.code ?? '');
      dialog.current?.close();
      return '';
    } catch (reason) {
      return messageOf(reason);
    } finally {
      setSaving(false);
    }
  };

  return (
    <dialog ref={dialog} className="wfe wfe-dialog wfe-segment" aria-label={title} onClose={onClose}
      onCancel={(event) => { if (saving) event.preventDefault(); }}>
      <header>
        <span className="wfe-segment__mark"><Icon name="user" size={21} /></span>
        <h2>{title}</h2>
        <button type="button" className="wfe-iconbutton" aria-label={t('Close')} disabled={saving} onClick={() => dialog.current?.close()}><Icon name="close" /></button>
      </header>
      {data
        ? <Builder {...data} config={config} suggested={Boolean(suggestion)} saved={Boolean(value)} copying={copying} copy={() => copy(true)} save={save} saving={saving} close={() => dialog.current?.close()} />
        : <p className="wfe-segment__body" role="status">{error || t('Loading…')}</p>}
    </dialog>
  );
}

interface BuilderProps {
  config: MountConfig;
  choices: Choices;
  segment: Segment;
  suggested: boolean;
  saved: boolean;
  copying: boolean;
  copy: () => void;
  saving: boolean;
  save: (segment?: Segment) => Promise<string>;
  close: () => void;
}

function Builder({ config, choices, segment, suggested, saved, copying, copy, save, saving, close }: BuilderProps): JSX.Element {
  const [form, set] = useState(segment);
  const reading = saved && !copying;
  const [confirm, ask] = useState(false);
  const [error, setError] = useState('');
  const name = useRef<HTMLInputElement>(null);
  const rows = useRef<HTMLDivElement>(null);
  const cancel = useRef<HTMLButtonElement>(null);
  const site = choices.websites.find((item) => Number(item.value) === form.websiteId);
  const currency = (reading ? form.currency : undefined) ?? site?.currency ?? '';
  const websiteIds = config.workflow?.websiteIds ?? [];
  const inScope = !websiteIds.length || websiteIds.includes(form.websiteId);
  const valid = site && !form.rules.some((rule) => problem(rule, choices));
  const windows = form.rules.some((rule) => ['last_order', 'registered'].includes(rule.field) && rule.operator !== 'never');
  const purchases = form.rules.some((rule) => ['orders', 'spent', 'last_order'].includes(rule.field));
  const spent = form.rules.some((rule) => rule.field === 'spent');
  const changedCurrency = spent && site && currency !== site.currency;
  const update = (changes: Partial<Segment>): void => {
    set({ ...form, ...changes });
    setError('');
  };
  useLayoutEffect(() => {
    if (!reading) name.current?.focus();
  }, [reading]);
  useLayoutEffect(() => {
    if (confirm) cancel.current?.focus();
  }, [confirm]);
  const choose = (index: number): void => {
    const preset = presets()[index];
    const automatic = !form.name.trim() || presets().some((p) => p.name === form.name);
    update({ rules: [initialRule(preset.field)], name: automatic ? preset.name : form.name, match: 'all' });
  };
  const submit = (data?: Segment): void => { void save(data).then(setError); };
  return (
    <>
      <div className="wfe-segment__body">
        {suggested ? (
          <p>{t('Check the website and conditions. Name the segment to save it for this and other workflows.')}</p>
        ) : reading ? (
          <p>{t('These conditions stay the same everywhere this segment is used. Save a copy to change them.')}</p>
        ) : (
          <div className="wfe-segment__presets" role="group" aria-label={t('Start with an example')}>
            {presets().map((p, index) => (
              <button type="button" className="wfe-button" key={p.field} onClick={() => choose(index)} disabled={saving}>
                <Icon name={p.icon} size={16} />{p.name}
              </button>
            ))}
          </div>
        )}
        <div className="wfe-segment__details">
          <label>{t('Segment name')}
            <input ref={name} type="text" value={form.name} maxLength={100} disabled={reading || saving} required
              placeholder={t('For example, repeat buyers')} onChange={(e) => update({ name: e.target.value })} />
          </label>
          <label>{t('Website')}
            <select value={form.websiteId} disabled={reading || saving} onChange={(e) => update({ websiteId: Number(e.target.value) })}>
              {choices.websites.map((w) => <option key={w.value} value={w.value}>{w.label} · {w.currency}</option>)}
            </select>
          </label>
        </div>
        {!inScope && <p className="wfe-hint is-error">{t('Choose a website included in this workflow.')}</p>}
        {changedCurrency && <p className="wfe-hint is-error">{t('The website currency has changed. Make a copy and check the amount in the new currency.')}</p>}
        <div className="wfe-segment__rules" ref={rows}>
          <div className="wfe-segment__match">
            <h3>{t('Customers who match')}</h3>
            <select aria-label={t('Match conditions')} value={form.match} disabled={reading || saving}
              onChange={(e) => update({ match: e.target.value === 'any' ? 'any' : 'all' })}>
              <option value="all">{t('All conditions')}</option><option value="any">{t('Any condition')}</option>
            </select>
          </div>
          {form.rules.map((rule, index) => (
            <RuleRow key={index} index={index} rule={rule} choices={choices} currency={currency} locked={reading || saving}
              change={(rule) => update({ rules: form.rules.map((r, i) => i === index ? rule : r) })}
              remove={form.rules.length > 1 ? () => update({ rules: form.rules.filter((_, i) => index !== i) }) : undefined} />
          ))}
          {!reading && form.rules.length < choices.maxRules && (
            <button type="button" className="wfe-link" disabled={saving} onClick={() => {
              update({ rules: [...form.rules, initialRule('spent')] });
              requestAnimationFrame(() => rows.current?.querySelector<HTMLSelectElement>('.wfe-segment__row:last-of-type select')?.focus());
            }}><Icon name="plus" size={16} />{t('Add condition')}</button>
          )}
        </div>
        {(windows || purchases) && <p className="wfe-hint">{[
          purchases && t('Guest and canceled orders are excluded.'),
          spent && t('Payments minus refunds, only on orders placed in %1.').replace('%1', currency),
          windows && t('Days include today in the website time zone.'),
        ].filter(Boolean).join(' ')}</p>}
        <p className="wfe-hint">{t('Membership updates automatically. Customer groups and prices stay the same.')}</p>
      </div>
      <footer>
        {choices.canPreview && !confirm && !changedCurrency && <Count config={config} criteria={valid && inScope ? criteriaOf(form, false) : ''} />}
        {confirm && <strong>{t('Remove this saved segment from the shop?')}</strong>}
        {error && <span role="alert" className="wfe-hint is-error">{error}</span>}
        <div className="wfe-segment__actions">
          {confirm ? <>
            <button type="button" ref={cancel} disabled={saving} className="wfe-button" onClick={() => { ask(false); setError(''); }}>{t('Keep segment')}</button>
            <button type="button" className="wfe-button is-danger" disabled={saving} onClick={() => submit()}>{t('Remove segment')}</button>
          </> : reading ? <>
            <button type="button" className="wfe-link is-danger" onClick={() => ask(true)}>{t('Remove')}</button>
            <button type="button" className="wfe-button" onClick={close}>{t('Close')}</button>
            <button type="button" className="wfe-button is-primary" onClick={() => { update({ name: '' }); copy(); }}>
              <Icon name="copy" size={15} />{t('Make a copy')}
            </button>
          </> : <>
            <button type="button" className="wfe-button" disabled={saving} onClick={close}>{t('Cancel')}</button>
            <button type="button" className="wfe-button is-primary" disabled={saving || !valid || !inScope || !form.name.trim()} onClick={() => submit(form)}>
              {saving ? t('Saving…') : saved ? t('Save copy') : t('Save segment')}
            </button>
          </>}
        </div>
      </footer>
    </>
  );
}

/** Only the last settled set of conditions may update the number. */
function Count({ config, criteria }: { config: MountConfig; criteria: string }): JSX.Element {
  const [result, set] = useState<{ key: string; text: string; failed?: boolean }>();
  const url = config.endpoints.segments;
  const formKey = config.formKey;
  useEffect(() => {
    if (!criteria) return;
    const controller = new AbortController();
    const timer = setTimeout(() => {
      void bodyOf(send<{ count: number; more: boolean }>({ formKey }, url, { task: 'preview', criteria }, controller.signal)).then(
        ({ count, more }) => {
          const text = more ? t('More than %1 customers').replace('%1', numberLabel(count)) : plural(count, t('1 customer'), t('%1 customers'));
          if (!controller.signal.aborted) set({ key: criteria, text });
        },
        (reason) => { if (!controller.signal.aborted) set({ key: criteria, text: messageOf(reason), failed: true }); },
      );
    }, 420);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [criteria, formKey, url]);
  const current = result?.key === criteria ? result : null;
  return (
    <div className={'wfe-segment__count' + (current?.failed ? ' is-error' : '')} role="status">
      <Icon name="user" size={17} />
      {current?.text ?? (criteria ? t('Counting customers…') : t('Complete the conditions to see a count.'))}
    </div>
  );
}
