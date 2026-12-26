/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { dateLabel, t } from '../i18n';
import type { MountConfig } from '../types';
import { changeRows, merge } from '../flow/compare';
import type { Doc } from '../flow/doc';
import type { Conflict } from '../flow/useSaving';
import { Panel } from './Panel';
import { ChangeList } from './Versions';

/** Who changed it, and when. The same person can have it open twice. */
export function conflictText({ updatedAt, updatedBy }: Conflict, user: string | undefined): string {
  const [day, today] = [updatedAt ?? '', new Date().toISOString()].map((date) => dateLabel(date, { dateStyle: 'medium' }));
  const time = dateLabel(updatedAt ?? '', day === today ? { timeStyle: 'short' } : { dateStyle: 'medium', timeStyle: 'short' });
  const text = updatedBy !== null && updatedBy === user ? t('You changed this workflow in another window (%2).') : t('%1 changed this workflow in the meantime (%2).');
  return text.replace('%1', updatedBy ?? t('Somebody else')).replace('%2', time);
}

/** Two versions of one workflow: what is different, and which one stays. */
export function ConflictPanel({ conflict, doc, config, isShown, onShow, onSelect, onDecide, onClose }: {
  conflict: Conflict;
  /** The own version */
  doc: Doc;
  config: MountConfig;
  /** The picture has the other version. */
  isShown: boolean;
  onShow: (isShown: boolean) => void;
  onSelect: (id: string) => void;
  /** @param choice null takes the other version */
  onDecide: (choice: Doc | null, text: string) => void;
  onClose: () => void;
}): JSX.Element {
  const { base, theirs } = conflict;
  const own = changeRows(base, doc, config);
  const both = own.length > 0 ? merge(base, theirs, doc) : null;
  return (
    <Panel
      takesFocus
      title={t('Two versions of this workflow')}
      icon="warning"
      tone="wait"
      onClose={onClose}
      footer={
        <>
          {both && (
            <button type="button" className="wfe-button is-primary" onClick={() => onDecide(both, t('The changes of both are in the workflow now.'))}>
              {t('Keep both')}
            </button>
          )}
          <button type="button" className="wfe-button" onClick={() => onDecide(doc, t('Your version stays. The other changes are gone.'))}>
            {t('Keep mine')}
          </button>
          <button type="button" className={`wfe-button${own.length > 0 ? '' : ' is-primary'}`} onClick={() => onDecide(null, own.length > 0 ? t('This is the other version. Your changes are gone.') : t('This is the other version.'))}>
            {t('Use the other one')}
          </button>
        </>
      }
    >
      <p className="wfe-panel__intro">
        {conflictText(conflict, config.user)}{' '}
        {own.length === 0
          ? t('You have nothing to lose: everything of yours was saved before.')
          : `${both ? t('You worked on different steps, so the changes of both can stay.') : t('Only one version can stay, and the changes in the other one are lost.')} ${t('Until you decide, nothing of yours is saved.')}`}
      </p>
      <section className="wfe-panel__section">
        <h3>{t('Changed in the other version')}</h3>
        <ChangeList rows={changeRows(base, theirs, config)} onShow={isShown ? onSelect : undefined} />
        <button type="button" className="wfe-link" onClick={() => onShow(!isShown)}>
          {isShown ? t('Back to my version') : t('Show the other version')}
        </button>
      </section>
      <section className="wfe-panel__section">
        <h3>{t('Changed by you')}</h3>
        {own.length > 0 ? <ChangeList rows={own} onShow={isShown ? undefined : onSelect} /> : <p className="wfe-hint">{t('Nothing since you saved last.')}</p>}
      </section>
    </Panel>
  );
}
