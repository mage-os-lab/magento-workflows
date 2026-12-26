/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { notifyEmailError } from '../approvalFields';
import { t } from '../i18n';
import { isNumber, notANumber } from '../numbers';
import type { ConfigField, Definition, MountConfig, TemplateSetup } from '../types';

/** The questions of a template. */

/**
 * A question for one setting of a step offers what that setting offers. Visitors
 * are a customer group too, for example, but no account can move there.
 */
export function questionsOf(template: TemplateSetup, config: MountConfig): ConfigField[] {
  const steps = Object.values((template.workflow.definition as Definition | undefined)?.steps ?? {});
  return template.questions.map((question) => {
    if (!question.options_search) {
      return question;
    }
    for (const step of steps) {
      const setting = config.actionsMeta
        .find((a) => a.code === step.action)
        ?.configForm.find((f) => (f.options ?? []).length > 0 && step.config?.[f.name] === `%param.${question.name}%`);
      if (setting) {
        return { ...question, options: setting.options, options_search: undefined };
      }
    }
    return question;
  });
}

/**
 * Whether the workflow can be made without an answer: the only thing the answer
 * decides is one setting of a step, and that step will say that it's empty.
 */
export function canWait(question: ConfigField, template: TemplateSetup): boolean {
  const answer = `%param.${question.name}%`;
  const steps = Object.values((template.workflow.definition as Definition | undefined)?.steps ?? {});
  const settings = steps.flatMap((step) => Object.values(step.config ?? {})).filter((value) => value === answer);
  return settings.length > 0 && JSON.stringify(template.workflow).split(answer).length - 1 === settings.length;
}

/** What is wrong with an answer, or null. The server checks the same for other ways to use a template. */
export function answerError(question: ConfigField, answer: unknown, config: MountConfig): string | null {
  const text = String(answer ?? '').trim();
  if (text === '') {
    const canAnswer = question.type !== 'secret' || config.grants.secrets === true;
    return !question.required ? null : canAnswer ? t('Please fill this in.') : t('Please ask somebody with this permission to use the template.');
  }
  if (question.type === 'email') {
    return text.split(',').map(notifyEmailError).find((error) => error !== null) ?? null;
  }
  if (question.type === 'url' && !/^https?:\/\/[^\s/]/i.test(text)) {
    return t('Enter a whole address, such as https://example.com/orders.');
  }
  if (question.type === 'number' && !isNumber(text)) {
    return notANumber(text);
  }
  if (question.type === 'number' && question.min !== undefined && Number(text) < Number(question.min)) {
    return t('Enter a number of %1 or more.').replace('%1', String(question.min));
  }
  if (question.type === 'number' && question.max !== undefined && Number(text) > Number(question.max)) {
    return t('Enter a number of %1 or less.').replace('%1', String(question.max));
  }
  return null;
}
