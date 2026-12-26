/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { createContext, useContext, useState } from 'react';
import { send } from '../flow/http';
import { t } from '../i18n';
import { plainLetters } from '../plainLetters';
import type { MountConfig } from '../types';
import { Choice } from './Fields';
import { Icon } from './icons';

/** Tells the editor about a password or key that was just stored, so every other field offers it, too. */
export const SecretStored = createContext<(name: string) => void>(() => undefined);

/** Choose a stored password or key by name, or store a new one. The value never comes back. */
export function SecretField({ id, value, byName, required = false, config, readOnly, onChange }: { id: string; value: string; byName: boolean; required?: boolean; config: MountConfig; readOnly: boolean; onChange: (v: string) => void }): JSX.Element {
  const [adding, setAdding] = useState(false);
  const onStored = useContext(SecretStored);
  const name = byName ? value : (/^\{\{\s*secrets\.([\w.-]+)\s*\}\}$/.exec(value)?.[1] ?? value);
  const pick = (v: string): void => onChange(v === '' || byName ? v : `{{ secrets.${v} }}`);
  if (adding) {
    return (
      <NewSecret
        config={config}
        onCancel={() => setAdding(false)}
        onSaved={(added) => {
          onStored(added);
          setAdding(false);
          pick(added);
        }}
      />
    );
  }
  return (
    <>
      {config.secrets.length > 0 || name !== '' ? (
        <Choice id={id} options={config.secrets.map((n) => ({ value: n, label: n }))} value={name} required={required} readOnly={readOnly} onChange={pick} />
      ) : (
        (readOnly || !config.endpoints.secretSave) && <span className="wfe-hint">{readOnly ? t('None') : t('Only people with the permission "Manage Connections, Passwords and Keys" can choose a password or key.')}</span>
      )}
      {!readOnly && config.endpoints.secretSave && (
        <button type="button" className="wfe-link" onClick={() => setAdding(true)}>
          <Icon name="plus" size={14} />
          {t('Add a password or key')}
        </button>
      )}
    </>
  );
}

function NewSecret({ config, onSaved, onCancel }: { config: MountConfig; onSaved: (name: string) => void; onCancel: () => void }): JSX.Element {
  const [name, setName] = useState('');
  const [value, setValue] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // People write "ERP token", the engine needs ERP_token
  const stored = plainLetters(name.trim()).replace(/[^\w.-]+/g, '_').replace(/^[_.]+|[_.]+$/g, '');
  const save = async (): Promise<void> => {
    setBusy(true);
    setError(null);
    try {
      const { body: answer } = await send<{ name?: string }>(config, config.endpoints.secretSave, { name: stored, value });
      if (answer.name) {
        onSaved(answer.name);
        return;
      }
      setError(answer.error ?? t('This couldn’t be saved. Please try again.'));
    } catch {
      setError(t('This couldn’t be saved. Please try again.'));
    }
    setBusy(false);
  };
  return (
    <div className="wfe-newsecret">
      <label>
        {t('Name')}
        {/* eslint-disable-next-line jsx-a11y/no-autofocus */}
        <input type="text" autoFocus maxLength={128} placeholder={t('For example “ERP token”')} value={name} onChange={(e) => setName(e.target.value)} />
      </label>
      <label>
        {t('Password or key')}
        <input type="password" autoComplete="new-password" value={value} onChange={(e) => setValue(e.target.value)} />
      </label>
      <span className={error ? 'wfe-hint is-error' : 'wfe-hint'} role={error ? 'alert' : undefined}>
        {error ?? t('It’s stored encrypted and never shown again.')}
      </span>
      <div className="wfe-newsecret__buttons">
        <button type="button" className="wfe-button is-primary" disabled={busy || stored === '' || value.trim() === ''} onClick={() => void save()}>
          {t('Save')}
        </button>
        <button type="button" className="wfe-button" onClick={onCancel}>
          {t('Cancel')}
        </button>
      </div>
    </div>
  );
}
