/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { ReactNode } from 'react';
import { t } from '../i18n';
import type { MountConfig } from '../types';
import type { Api } from '../flow/api';
import type { Attention } from '../flow/attention';
import { describeTrigger } from '../flow/describe';
import type { Doc } from '../flow/doc';
import type { Issue } from '../flow/issues';
import { areLocked, lockedText } from '../flow/secrets';
import type { Variable } from '../flow/variables';
import { ConditionsField } from './ConditionsField';
import { Form, useFormState } from './FormState';
import { SettingField } from './Fields';
import { Icon } from './icons';
import { ScheduleField } from './ScheduleField';
import { IssueList, Locked, Panel } from './Panel';

interface Props {
  doc: Doc;
  config: MountConfig;
  api: Api;
  variables: Variable[];
  issues: Issue[];
  attention: Attention;
  readOnly: boolean;
  /** What a run or a version says about the start */
  outcome?: ReactNode;
  onRef: (ref: string) => void;
  onConditions: (value: string | null) => void;
  onConfig: (config: Record<string, unknown>, field: string) => void;
  onChangeTrigger: () => void;
  onClose: () => void;
}

/** What starts the workflow, and the conditions for it. */
export function TriggerPanel({ doc, config, api, variables, issues, attention, readOnly: viewing, outcome, onRef, onConditions, onConfig, onChangeTrigger, onClose }: Props): JSX.Element {
  const { meta, conditions, startConfig } = doc;
  const described = describeTrigger({ ...meta, conditions: null, config: startConfig }, config);
  const locked = !viewing && areLocked(config, conditions);
  const readOnly = viewing || locked;
  const trigger = meta.triggerType === 'event' ? config.triggers.find((tr) => tr.event === meta.triggerRef) : undefined;
  const note = trigger?.note;
  const intro = trigger?.description ?? described.text;
  const loud = issues.filter((i) => !i.quiet && i.field === undefined);
  return (
    <Form.Provider value={useFormState(null, issues, attention)}>
      <Panel title={described.title} kind={described.kind} icon={described.icon} tone="start" onClose={onClose}>
        <IssueList issues={loud.filter((i) => !i.below)} />
        {locked && <Locked text={lockedText(null)} />}
        {outcome}
        {intro !== '' && <p className="wfe-panel__intro">{intro}</p>}
        {note && (
          <p className="wfe-panel__intro">
            {note.text}{' '}
            {note.url && (
              <a className="wfe-link" href={note.url} target="_blank" rel="noreferrer">
                {note.label || t('Change')}
              </a>
            )}
          </p>
        )}
        {!readOnly && (
          <button type="button" className="wfe-link" onClick={onChangeTrigger}>
            <Icon name="repeat" size={14} />
            {t('Choose another start')}
          </button>
        )}
        {meta.triggerType === 'schedule' && <ScheduleField value={meta.triggerRef} websites={meta.websiteIds} api={api} readOnly={readOnly} onChange={onRef} />}
        {trigger?.fields?.map((field) => (
          <SettingField
            key={field.name}
            field={field}
            value={startConfig[field.name]}
            config={config}
            place={trigger.event}
            segmentSuggestion={doc.triggerSuggestion?.segment}
            variables={[]}
            readOnly={viewing}
            onChange={(value) => {
              const { [field.name]: _, ...others } = startConfig;
              const text = String(value).trim();
              const next = field.type === 'integer' && /^\d+$/.test(text) ? Number(text) : text;
              onConfig(text === '' ? others : { ...others, [field.name]: next }, field.name);
            }}
          />
        ))}
        {meta.entityType !== '' && meta.entityType !== 'none' && (!trigger?.exampleOnly || conditions !== null) && (
          <section className="wfe-panel__section">
            <h3>{t('Only run if')}</h3>
            {conditions === null && <p className="wfe-hint">{readOnly ? t('It runs every time.') : t('It runs every time. Add a condition if it should run only for some.')}</p>}
            <ConditionsField key={meta.entityType} name="conditions" value={conditions} entityType={meta.entityType} config={config} variables={variables.filter((v) => v.path.startsWith('trigger.'))} readOnly={readOnly} onChange={onConditions} />
          </section>
        )}
        <IssueList issues={loud.filter((i) => i.below)} />
      </Panel>
    </Form.Provider>
  );
}
