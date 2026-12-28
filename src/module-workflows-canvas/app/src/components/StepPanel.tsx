/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { t } from '../i18n';
import { isValidTimeOfDay } from '../duration';
import { replaceAt } from '../listEdit';
import { addCase, casesOf, moveCase, removeCase, renameCase } from '../switchCases';
import { actionOf, countsOnly, mayUse } from '../steps';
import type { ConfigField, Graph, GraphNode, MountConfig, StepNode } from '../types';
import type { Doc } from '../flow/doc';
import type { Described } from '../flow/describe';
import { triggerLabel } from '../flow/describe';
import { caseName } from '../edges';
import type { Attention } from '../flow/attention';
import { carryText } from '../flow/carry';
import { websiteFields } from '../flow/productWebsites';
import { isShown, withDefaults, type Issue } from '../flow/issues';
import { isLocked, lockedText } from '../flow/secrets';
import { findStep } from '../flow/flow';
import { expiredAt, expires } from '../flow/waitPaths';
import { enclosingLoops, stepsBefore, variableLabel, type Variable } from '../flow/variables';
import { ActionSetup } from './ActionSetup';
import { CodeFields } from './CodeFields';
import { ApprovalFields } from './ApprovalFields';
import { ConditionsField } from './ConditionsField';
import { EmailPreview, type EmailData } from './EmailPreview';
import { DurationField, Field, MoreSettings, SettingField, Toggle, VariableField } from './Fields';
import { Form, labelled, useFormState, useNewEntry } from './FormState';
import { Icon } from './icons';
import { SearchMenu } from './Menu';
import { IssueList, Locked, Panel } from './Panel';
import { PickButton } from './PickButton';
import { triggerChoices } from './TriggerPicker';
import { useUncommitted } from './useUncommitted';

interface Props {
  doc: Doc;
  node: GraphNode;
  described: Described;
  config: MountConfig;
  variables: Variable[];
  issues: Issue[];
  attention: Attention;
  /** What a preview of an email is filled with. */
  email: EmailData;
  readOnly: boolean;
  /** What this step did in the run that is shown. */
  outcome?: ReactNode;
  titleOf: (id: string) => string;
  onStep: (step: StepNode, field: string) => void;
  onGraph: (graph: Graph) => void;
  onLabel: (label: { title?: string; note?: string }, field: string) => void;
  onRemove: () => void;
  onDuplicate: () => void;
  onDone: (todo: string) => void;
  onClose: () => void;
}

export function StepPanel(props: Props): JSX.Element {
  return (
    <Form.Provider value={useFormState(props.node.id, props.issues, props.attention)}>
      <StepForm {...props} />
    </Form.Provider>
  );
}

function StepForm(props: Props): JSX.Element {
  const { doc, node, described, config, issues, onStep } = props;
  const step = node.data.step;
  const locked = !props.readOnly && isLocked(config, step);
  const forbidden = !props.readOnly && !mayUse(config, step);
  const readOnly = props.readOnly || locked || forbidden;
  const settings = step.config ?? {};
  const loopLimit = String(config.limits?.loopItems ?? 1000);
  const label = doc.labels[node.id] ?? {};
  const [previewing, setPreviewing] = useState(false);
  const [naming, setNaming] = useState(Boolean(label.title || label.note));
  const action = actionOf(config, step.action);
  const shown = withDefaults(action?.configForm ?? [], settings);
  const change = (values: Record<string, unknown>): void => {
    const isEmpty = (value: unknown): boolean => value === '' || value === undefined || value === null;
    const next = Object.fromEntries(Object.entries({ ...settings, ...values }).filter(([name, value]) => !(name in values && isEmpty(value))));
    onStep({ ...step, config: carryText(action?.configForm ?? [], settings, next) }, Object.keys(values)[0]);
  };
  const set = (name: string, value: unknown): void => change({ [name]: value });
  const inLoop = enclosingLoops(doc.graph, node.id).length > 0;
  // An email without an address of its own goes to the customer of the record
  const to = config.emailActions?.[String(step.action)] !== true ? '' : shown.to === undefined && !action?.configForm.some((f) => f.name === 'to') ? '{{ }}' : String(settings.to ?? '');
  // A customer gets one email, the team gets one per order
  const isForTeam = !readOnly && doc.meta.triggerType === 'event' && /@/.test(to) && !to.includes('{{');
  const variables = useMemo(() => (to.includes('{{') ? withReader(props.variables, doc.graph) : props.variables), [to, props.variables, doc.graph]);
  const [told] = variables.filter((v) => v.remark !== undefined && JSON.stringify(settings).includes(v.path));
  const conditions = (name: string, value: string | null, change: (v: string | null) => void): JSX.Element => (
    <ConditionsField key={doc.meta.entityType} name={name} value={value} entityType={doc.meta.entityType} config={config} variables={variables} readOnly={readOnly} onChange={change} />
  );

  const onTop = issues.filter((i) => i.field === undefined && !i.below);
  const form = action?.configForm ?? [];
  const available = step.action === 'product.assign_websites' ? websiteFields(form, doc.meta, shown) : form;
  const fields = node.data.degraded ? [] : available.filter((field) => isShown(field.depends, shown));
  const advanced = fields.filter((field) => field.advanced);
  const setting = (field: ConfigField): JSX.Element => (
    <SettingField
      key={field.name}
      // What is missing is said once, on top
      field={issues.some((i) => i.text === field.help) ? { ...field, help: undefined } : field}
      value={settings[field.name] ?? (field.type === 'boolean' || field.options ? shown[field.name] : '')}
      config={config}
      variables={variables}
      settings={settings}
      place={step.action}
      readOnly={readOnly}
      onChange={(v) => set(field.name, v)}
    />
  );

  return (
    <Panel
      title={label.title || described.title}
      kind={described.kind}
      icon={described.icon}
      tone={described.tone}
      onClose={props.onClose}
      tools={
        config.emailActions?.[String(step.action)] &&
        config.endpoints.emailPreview && (
          <button type="button" className="wfe-button" onClick={() => setPreviewing(true)}>
            <Icon name="eye" size={16} />
            {t('Preview')}
          </button>
        )
      }
      footer={props.readOnly ? undefined : <RemoveFooter {...props} showDuplicate={!forbidden} />}
    >
      {previewing && <EmailPreview {...props.email} doc={doc} step={node.id} canSend={config.endpoints.emailTest !== undefined} onClose={() => setPreviewing(false)} />}
      {props.outcome}
      <IssueList issues={onTop} onDone={props.onDone} />
      {locked && <Locked text={lockedText(label.title || described.title)} />}
      {forbidden && onTop.length === 0 && <Locked text={t('You don’t have the permission for this step, so you can’t change it.')} />}
      {action?.description && !countsOnly(step.action, settings) && <p className="wfe-panel__intro">{action.description}</p>}
      {!readOnly && action?.checkSetup && config.grants.manage && config.endpoints.actionSetup && (
        <ActionSetup key={node.id + ':' + action.code} step={action.code} url={config.endpoints.actionSetup} formKey={config.formKey} />
      )}

      {step.action === 'flow.run_code' && action && !node.data.degraded ? (
        <CodeFields key={node.id} settings={settings} variables={variables} readOnly={readOnly} onChange={change} />
      ) : fields.filter((field) => !field.advanced).map(setting)}
      {advanced.length > 0 && (
        <MoreSettings names={advanced.map((field) => field.name)} isUsed={advanced.some((field) => String(settings[field.name] ?? '') !== String(field.default ?? ''))}>
          {advanced.map(setting)}
        </MoreSettings>
      )}
      {isForTeam && dailyList(config, doc.meta.entityType) !== undefined && (
        <p className="wfe-hint">
          {t('Too many emails?')}{' '}
          <a className="wfe-link" href={dailyList(config, doc.meta.entityType)} target="_blank" rel="noreferrer">
            {t('Get one list a day')}
          </a>
        </p>
      )}
      {told && <p className="wfe-hint">{t('The customer reads “%1”. Whoever writes it is told so.').replace('%1', variableLabel(told.path))}</p>}
      {node.data.degraded && (
        <>
          {!props.readOnly && <p>{t('Keep this step in your draft to preserve its settings. Delete it only if you no longer need it.')}</p>}
          <details className="wfe-step-details">
            <summary>{t('Details for your administrator')}</summary>
            <p>{t('Technical name:')} <code>{step.action}</code></p>
          </details>
        </>
      )}
      {step.type === 'action' && !action && !node.data.degraded && <Locked text={t('You don’t have the permission for this step, so its settings aren’t shown.')} />}
      {step.type === 'action' && action && action.configForm.length === 0 && <p className="wfe-hint">{t('Nothing to set up here.')}</p>}

      {inLoop && (step.type === 'branch' || step.type === 'switch') && <p className="wfe-hint">{t('What belongs to the item of the loop is listed under “Current item”.')}</p>}
      {step.type === 'branch' && conditions('conditions', step.conditions_serialized ?? null, (v) => onStep({ ...step, conditions_serialized: v }, 'conditions'))}

      {step.type === 'switch' && (
        <>
          <p className="wfe-panel__intro">{t('The paths are checked from top to bottom. The first one that fits is taken.')}</p>
          <Paths graph={doc.graph} node={node} readOnly={readOnly} onGraph={props.onGraph}>
            {(index) =>
              conditions(`case${index}`, casesOf(step)[index].conditions_serialized ?? null, (v) =>
                onStep({ ...step, cases: replaceAt(casesOf(step), index, { ...casesOf(step)[index], conditions_serialized: v }) }, `case${index}`),
              )
            }
          </Paths>
        </>
      )}

      {step.type === 'delay' && (
        <>
          <DurationField name="duration" label={t('Wait')} days={config.limits?.waitDays} workingDays={Boolean(settings.business_days)} value={String(settings.duration ?? '')} readOnly={readOnly} onChange={(v) => set('duration', v)} />
          <Toggle label={t('Count working days only')} help={t('Monday to Friday, in your shop’s time zone.')} checked={Boolean(settings.business_days)} readOnly={readOnly} onChange={(v) => set('business_days', v || undefined)} />
          <Field label={t('Then continue at')} help={/^P\d+D$/.test(String(settings.duration)) ? t('On the last day of the wait, in your shop’s time zone.') : t('It waits on until the clock shows this time, in your shop’s time zone.')} error={settings.at && !isValidTimeOfDay(settings.at) ? t('Enter a time like 09:30.') : null}>
            {(id) => <input type="time" {...labelled(id)} value={String(settings.at ?? '')} disabled={readOnly} onChange={(e) => set('at', e.target.value)} />}
          </Field>
          <Toggle
            label={t('Use published changes after this wait')}
            name="follow_changes"
            help={settings.follow_changes
              ? t('The wake-up time stays the same. Turning off the workflow, removing this wait or changing earlier steps cancels the waiting run.')
              : t('This run keeps the steps it started with, even when someone publishes changes.')}
            checked={settings.follow_changes === true}
            readOnly={readOnly}
            onChange={(v) => set('follow_changes', v || undefined)}
          />
          {settings.follow_changes === true && stepsBefore(doc.graph, node.id).some((id) =>
            expires(findStep(doc.graph, id)?.data.step.action) && !expiredAt(doc.graph, node.id).has(id)) && (
            <p className="wfe-hint">{t('Need a list or total again? Add a fresh lookup or calculation after this wait.')}</p>
          )}
          {settings.follow_changes === true && config.limits?.pathWaitDays && (
            <p className="wfe-hint">
              {t('Timed waits on this path can add up to %1 days. Other branches count separately.').replace('%1', String(config.limits.pathWaitDays))}
            </p>
          )}
        </>
      )}

      {step.type === 'wait' && (
        <>
          <Field label={t('Wait until')} name="event" required group help={t('For the same record this workflow runs for.')}>
            {(id) => (
              <PickButton labelledBy={id} text={settings.event ? triggerLabel(config.triggers, String(settings.event)) : t('Please choose')} readOnly={readOnly}>
                {({ onClose, ...list }) => (
                  <SearchMenu
                    {...list}
                    width={360}
                    label={t('Wait until')}
                    placeholder={t('Search, for example “order paid”')}
                    chosen={String(settings.event ?? '')}
                    groups={triggerChoices(config.triggers.filter((tr) => !tr.exampleOnly && (tr.entity === doc.meta.entityType || doc.meta.entityType === '')), config)}
                    onPick={(event) => {
                      onClose();
                      set('event', event);
                    }}
                    onClose={onClose}
                  />
                )}
              </PickButton>
            )}
          </Field>
          <DurationField name="timeout" label={t('For at most')} days={config.limits?.waitDays} help={t('Then it continues on “Time is up”.')} value={String(settings.timeout ?? '')} readOnly={readOnly} onChange={(v) => set('timeout', v)} />
        </>
      )}

      {step.type === 'foreach' && (
        <>
          <Field label={t('Go through')} name="list" required help={t('The steps inside the loop run once for every item.')}>
            {(id) => <VariableField id={id} value={String(step.list ?? '')} variables={variables} accepts="list" readOnly={readOnly} onChange={(v) => onStep({ ...step, list: v }, 'list')} />}
          </Field>
          {!inLoop && (
            <Toggle
              label={t('Stop if the list is too long')}
              name="stop_on_overflow"
              help={settings.stop_on_overflow === true
                ? t('With more than %1 items, the run stops before the first item. The steps after the loop stay skipped.').replace('%1', loopLimit)
                : t('Only the first %1 items are processed. The workflow then continues.').replace('%1', loopLimit)}
              checked={settings.stop_on_overflow === true}
              readOnly={readOnly}
              onChange={(v) => set('stop_on_overflow', v)}
            />
          )}
          <p className="wfe-hint">{inLoop
            ? t('Use “Current item” for each entry in this list and “Outer item” for the entry that contains it. All inner lists share a limit of %1 items.').replace('%1', loopLimit)
            : t('Inside the loop, find values under “Current item”. You can add one more level of loops. Waiting steps must go outside.')}</p>
        </>
      )}

      {step.type === 'approval' && <ApprovalFields settings={settings} config={config} variables={variables} readOnly={readOnly} onChange={change} />}
      {step.type === 'stop' && (
        <p className="wfe-panel__intro">
          {inLoop
            ? t('Ends the whole workflow, also for the items that are still left. To go on with the next item, leave the path open instead.')
            : t('Nothing happens after this step on this path.')}
        </p>
      )}

      <IssueList issues={issues.filter((i) => i.field === undefined && i.below)} />

      {naming ? (
        <>
          <Field label={t('Own name for this step')}>
            {(id) => <input type="text" autoFocus={!label.title && !label.note} {...labelled(id)} maxLength={80} value={label.title ?? ''} placeholder={described.title} disabled={props.readOnly} onChange={(e) => props.onLabel({ ...label, title: e.target.value }, 'title')} />}
          </Field>
          <Field label={t('Remark for your team')}>
            {(id) => <textarea {...labelled(id)} rows={2} value={label.note ?? ''} disabled={props.readOnly} onChange={(e) => props.onLabel({ ...label, note: e.target.value }, 'note')} />}
          </Field>
        </>
      ) : (
        !props.readOnly && (
          <button type="button" className="wfe-link" onClick={() => setNaming(true)}>
            <Icon name="pencil" size={14} />
            {t('Add own name or remark')}
          </button>
        )
      )}
    </Panel>
  );
}

/** Notes about a decision are written by the team, and here a customer gets them. */
function withReader(variables: Variable[], graph: Graph): Variable[] {
  const isNote = (path: string): boolean => {
    const [root, step, name] = path.split('.');
    return root === 'steps' && name === 'note' && findStep(graph, step)?.data.step.type === 'approval';
  };
  return variables.map((v) => (isNote(v.path) ? { ...v, remark: t('The customer reads this note.') } : v));
}

/** A ready-made workflow for that, or all of them for other records than orders. */
function dailyList({ endpoints }: MountConfig, entityType: string): string | undefined {
  return entityType === 'sales_order' && endpoints.edit && endpoints.schedulePreview ? `${endpoints.edit.replace(/\/?$/, '/')}template/new-orders-list/` : endpoints.templates;
}

function RemoveFooter({ onRemove, onDuplicate, showDuplicate }: Props & { showDuplicate: boolean }): JSX.Element {
  return (
    <>
      <button type="button" className="wfe-link is-danger" onClick={onRemove}>
        <Icon name="trash" size={16} />
        {t('Delete step')}
      </button>
      {showDuplicate && (
        <button type="button" className="wfe-link" onClick={onDuplicate}>
          <Icon name="copy" size={16} />
          {t('Duplicate')}
        </button>
      )}
    </>
  );
}

/** The paths of a split: name, conditions and order. */
function Paths({ graph, node, readOnly, onGraph, children }: { graph: Graph; node: GraphNode; readOnly: boolean; onGraph: (graph: Graph) => void; children: (index: number) => ReactNode }): JSX.Element {
  const cases = casesOf(node.data.step);
  const [error, setError] = useState<string | null>(null);
  const { list, added } = useNewEntry<HTMLDivElement>();
  const apply = (result: { graph: Graph; error: string | null }): void => {
    setError(result.error);
    if (result.error === null) {
      onGraph(result.graph);
    }
  };
  return (
    <div className="wfe-paths" ref={list}>
      {cases.map((c, index) => (
        <section key={index} data-entry="" aria-label={`${t('Path')} ${index + 1}`}>
          <header>
            <PathName shown={caseName(c.key, c.label)} index={index} readOnly={readOnly} onChange={(name) => onGraph(renameCase(graph, node.id, index, name))} />
            {!readOnly && cases.length > 1 && (
              <>
                <button type="button" className="wfe-iconbutton is-up" title={t('Move up')} aria-label={t('Move up')} disabled={index === 0} onClick={() => apply(moveCase(graph, node.id, index, -1))}>
                  <Icon name="chevronDown" size={16} />
                </button>
                <button type="button" className="wfe-iconbutton" title={t('Move down')} aria-label={t('Move down')} disabled={index === cases.length - 1} onClick={() => apply(moveCase(graph, node.id, index, 1))}>
                  <Icon name="chevronDown" size={16} />
                </button>
                <button type="button" data-once className="wfe-iconbutton" title={t('Remove path')} aria-label={t('Remove path')} onClick={() => apply(removeCase(graph, node.id, index))}>
                  <Icon name="trash" size={16} />
                </button>
              </>
            )}
          </header>
          {children(index)}
        </section>
      ))}
      <p className="wfe-hint">{t('If none fits, the workflow continues on “Everything else”.')}</p>
      {error && (
        <p className="wfe-hint is-error" role="alert">
          {error}
        </p>
      )}
      {!readOnly && (
        <button
          type="button"
          data-once
          className="wfe-addrow"
          onClick={() => {
            apply(addCase(graph, node.id));
            added();
          }}
        >
          <Icon name="plus" size={14} />
          {t('Add path')}
        </button>
      )}
    </div>
  );
}

function PathName({ shown, index, readOnly, onChange }: { shown: string; index: number; readOnly: boolean; onChange: (name: string) => void }): JSX.Element {
  const [text, setText] = useState(shown);
  useEffect(() => setText(shown), [shown]);
  const written = text.trim().replace(/\s+/g, ' ');
  const isNew = !readOnly && written !== '' && written !== shown;
  useUncommitted(isNew, () => onChange(written));
  return (
    <input
      type="text"
      aria-label={`${t('Name of path')} ${index + 1}`}
      value={text}
      maxLength={100}
      disabled={readOnly}
      onChange={(e) => setText(e.target.value)}
      onBlur={() => (isNew ? onChange(written) : setText(shown))}
      onKeyDown={(e) => e.key === 'Enter' && e.currentTarget.blur()}
    />
  );
}
