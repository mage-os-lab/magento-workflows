/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useRef, useState } from 'react';
import { t } from '../i18n';
import { soundsLikeMoney } from '../flow/formats';
import { answerError, canWait, questionsOf } from '../flow/template';
import type { MountConfig, TemplateSetup } from '../types';
import { SettingField } from './Fields';
import { Panel, SetupLink } from './Panel';

/** The questions of a template, next to a preview that already shows the answers. */
export function SetupPanel({ template, answers, config, onAnswer, onUse }: { template: TemplateSetup; answers: Record<string, unknown>; config: MountConfig; onAnswer: (name: string, value: unknown) => void; onUse: () => void }): JSX.Element {
  const questions = useMemo(
    () => questionsOf(template, config).map((q) => (q.type === 'number' && soundsLikeMoney(q.name) ? { kind: 'money', ...q } : q)),
    [template, config],
  );
  // Nobody wants to see complaints before the first try
  const [tries, setTries] = useState(0);
  const list = useRef<HTMLDivElement>(null);
  const errorOf = (name: string): string | null => {
    const question = questions.find((q) => q.name === name);
    return question ? answerError(question, answers[name], config) : null;
  };
  const wrong = questions.filter((q) => errorOf(q.name));
  /** Without a coupon, for example. The step says what it lacks. */
  const mayWait = tries > 0 && wrong.length > 0 && wrong.every((q) => String(answers[q.name] ?? '').trim() === '' && canWait(q, template));
  useEffect(() => {
    if (tries > 0) {
      list.current?.querySelector<HTMLElement>('.wfe-field.is-invalid :is(input, select, button, [contenteditable])')?.focus();
    }
  }, [tries]);
  return (
    <Panel
      title={template.title}
      kind={t('Template')}
      icon="wand"
      tone="loop"
      footer={
        <>
          <button type="button" className="wfe-button is-primary" onClick={() => (wrong.length > 0 ? setTries(tries + 1) : onUse())}>
            {t('Use this template')}
          </button>
          {mayWait && (
            <button type="button" className="wfe-button" onClick={onUse}>
              {t('Fill it in later')}
            </button>
          )}
        </>
      }
    >
      <p className="wfe-panel__intro">{template.description}</p>
      {(template.needs ?? []).map(({ text, url }) => (
        <p key={text} className="wfe-hint">
          {text} {url && <SetupLink url={url} />}
        </p>
      ))}
      <div className="wfe-questions" ref={list}>
        {questions.map((field) => (
          <SettingField key={field.name} field={field} value={answers[field.name] ?? ''} error={tries > 0 ? errorOf(field.name) : null} config={config} variables={[]} settings={answers} readOnly={false} onChange={(value) => onAnswer(field.name, value)} />
        ))}
      </div>
      <p className="wfe-hint">{t('You can change everything later. The workflow stays off until you turn it on.')}</p>
    </Panel>
  );
}
