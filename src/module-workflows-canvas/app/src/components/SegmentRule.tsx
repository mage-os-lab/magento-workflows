/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { comparisons, fields, initialRule, problem, type Choices, type Field, type Operator, type Rule } from '../flow/segmentRules';
import { t } from '../i18n';
import { Icon } from './icons';

interface Props {
  index: number;
  rule: Rule;
  choices: Choices;
  currency: string;
  locked: boolean;
  change: (rule: Rule) => void;
  remove?: () => void;
}

export function RuleRow({ index, rule, choices, currency, locked, change, remove }: Props): JSX.Element {
  const { field, operator, value } = rule;
  const number = String(index + 1);
  const items = field === 'country' ? choices.countries : field === 'group' ? choices.groups : null;
  const unit = field === 'spent' ? currency : field === 'orders' ? t('orders') : operator === 'before' ? t('days ago') : t('days');
  const error = problem(rule, choices);
  const label = t('Value for condition %1').replace('%1', number);
  const noValue = operator === 'never' || operator === 'today';
  const compare = (next: Operator): void => {
    const nextValue = next === 'never' ? '' : noValue ? initialRule(field).value : value;
    change({ ...rule, operator: next, value: nextValue });
  };
  return (
    <div role="group" className={'wfe-segment__row' + (noValue ? ' is-pair' : '')} aria-label={t('Condition %1').replace('%1', number)}>
      <select aria-label={t('Field for condition %1').replace('%1', number)} value={field} disabled={locked}
        onChange={(e) => change(initialRule(e.target.value as Field))}>
        {Object.entries(fields()).map(([code, name]) => <option key={code} value={code}>{name}</option>)}
      </select>
      <select aria-label={t('Comparison for condition %1').replace('%1', number)} value={operator}
        disabled={locked || Boolean(items) || field === 'birthday'} onChange={(e) => compare(e.target.value as Operator)}>
        {Object.entries(comparisons(field)).map(([code, name]) => <option key={code} value={code}>{name}</option>)}
      </select>
      {items ? (
        <select aria-label={label} value={value} disabled={locked} aria-invalid={Boolean(error && value)} onChange={(e) => change({ ...rule, value: e.target.value })}>
          <option value="">{t('Choose…')}</option>
          {value && error && <option value={value} disabled>{t('No longer available')}</option>}
          {items.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
        </select>
      ) : !noValue && (
        <div className="wfe-segment__amount">
          <input type="text" aria-label={label} value={value} maxLength={17} aria-invalid={Boolean(error && value)} disabled={locked} inputMode={field === 'spent' ? 'decimal' : 'numeric'}
            onChange={(e) => change({ ...rule, value: e.target.value })} />
          <span>{unit}</span>
        </div>
      )}
      {!locked && remove && <button type="button" className="wfe-iconbutton" aria-label={t('Remove condition %1').replace('%1', number)} onClick={remove}>
        <Icon name="trash" size={16} />
      </button>}
      {error && value && <span role="alert" className="wfe-hint is-error">{error}</span>}
    </div>
  );
}
