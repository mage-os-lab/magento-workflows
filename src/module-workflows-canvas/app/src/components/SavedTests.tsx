/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useState } from 'react';
import { t } from '../i18n';
import { messageOf, type Api, type LibraryItem, type SavedTest } from '../flow/api';
import type { Doc } from '../flow/doc';
import type { Testing } from '../flow/useTesting';
import { Field } from './Fields';
import { labelled } from './FormState';
import { Icon } from './icons';
import { RecordEvent } from './RecordEvent';

/** Loaded only on request, scoped to the current start by both the editor and server. */
export function SavedTests({ api, doc, workflowId, testing, onReview }: { api: Api; doc: Doc; workflowId: number; testing: Testing; onReview: (active: boolean) => void }): JSX.Element {
  const [mode, setMode] = useState<'list' | 'save' | null>(null);
  const [items, setItems] = useState<LibraryItem[]>([]);
  const [selected, setSelected] = useState<SavedTest | null>(null);
  const [name, setName] = useState('');
  const [remove, setRemove] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const disabled = busy || testing.isRunning;
  const { record, values, cases } = testing;

  const request = async (operation: 'list' | 'save' | 'delete', id = 0): Promise<void> => {
    setBusy(true);
    setError('');
    setMessage('');
    setRemove(null);
    try {
      const input = operation === 'save' && record ? { name: name.trim(), record: record.id, values, cases } : undefined;
      const result = await api.savedTests(doc, workflowId, operation, id, input);
      setItems(result.items);
      if (operation === 'save') {
        const item = result.items.find((i) => i.id === result.id);
        setSelected(item && 'name' in item ? item : null);
        setMode(null);
        setMessage(t('Test saved.'));
      }
      if (operation === 'delete') {
        if (selected?.id === id) setSelected(null);
        setMessage(t('Test deleted.'));
      }
    } catch (e) {
      setError(messageOf(e, t('Couldn’t open your tests. Please try again.')));
    } finally {
      setBusy(false);
    }
  };

  const toggle = (next: 'list' | 'save'): void => {
    setMessage('');
    setError('');
    setRemove(null);
    setMode(next === mode ? null : next);
    if (next === 'list' && mode !== 'list') {
      setItems([]);
      void request('list');
    }
    if (next === 'save') setName(selected?.name ?? '');
  };

  const choose = (item: SavedTest): void => {
    testing.restore(item);
    setSelected(item);
    setMode(null);
    setMessage(t('Loaded “%1”. Review the inputs before running.').replace('%1', () => item.name));
  };

  return (
    <div className="wfe-tests">
      <div className="wfe-tests__bar">
        <button type="button" className="wfe-link" aria-expanded={mode === 'list'} disabled={disabled} onClick={() => toggle('list')}>
          <Icon name="folder" size={16} />{t('My tests')}
        </button>
        <button type="button" className="wfe-link" aria-expanded={mode === 'save'} disabled={disabled || !record} onClick={() => toggle('save')}>
          <Icon name="plus" size={16} />{t('Save test')}
        </button>
      </div>
      {mode === null && api.canRecord(doc) && (
        <RecordEvent api={api} onReview={onReview} doc={doc} workflowId={workflowId} disabled={disabled} onUse={({ record, values }) => {
          testing.restore({ record, values, cases: null });
          setSelected(null);
          setError('');
          setMessage(t('Event loaded. Review the inputs before running your test.'));
        }} />
      )}
      {mode === 'list' && (
        <div className="wfe-tests__box">
          {!busy && !error && !items.length && <p>{t('No tests saved yet. Choose a record and save it to use again.')}</p>}
          {items.map((item) => (
            <div className="wfe-tests__row" key={item.id}>
              {remove === item.id ? (
                <>
                  <span>{t('Delete this test?')}</span>
                  <button type="button" className="wfe-link" onClick={() => setRemove(null)}>{t('Cancel')}</button>
                  <button type="button" className="wfe-button is-danger" onClick={() => void request('delete', item.id)}>{t('Delete')}</button>
                </>
              ) : (
                <>
                  {'record' in item ? (
                    <button className="wfe-tests__choose" type="button" onClick={() => choose(item)} disabled={disabled}>
                      <strong>{item.name}</strong><small>{item.record.label}</small>
                    </button>
                  ) : <span>{t('Record or event unavailable')}</span>}
                  <button type="button" className="wfe-iconbutton" onClick={() => setRemove(item.id)} disabled={disabled} aria-label={t('Delete test “%1”').replace('%1', () => 'name' in item ? item.name : String(item.id))}>
                    <Icon name="trash" size={16} />
                  </button>
                </>
              )}
            </div>
          ))}
        </div>
      )}
      {mode === 'save' && record && (
        <div className="wfe-tests__box">
          <Field label={t('Test name')} required>
            {(id) => <input type="text" {...labelled(id)} value={name} maxLength={80} onChange={(e) => setName(e.target.value)} disabled={disabled} />}
          </Field>
          <p>{t('Only you can open this test. It uses the current record and your edits. Leave out personal details and secrets.')}</p>
          <div className="wfe-tests__bar">
            {selected && (
              <button type="button" className="wfe-button" disabled={disabled || !name.trim()} onClick={() => void request('save', selected.id)}>
                {t('Update test')}
              </button>
            )}
            <button type="button" className="wfe-button" disabled={disabled || !name.trim()} onClick={() => void request('save')}>
              {selected ? t('Save as new') : t('Save for later')}
            </button>
          </div>
        </div>
      )}
      {(busy || message) && <p role="status">{busy ? t('Working…') : message}</p>}
      {error && <p role="alert">{error}</p>}
    </div>
  );
}
