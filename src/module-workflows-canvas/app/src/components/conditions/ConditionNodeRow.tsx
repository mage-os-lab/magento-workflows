/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useMemo, useRef, useState } from 'react';
import type { AttributeMeta, ConditionNode, MetaOption, MetaOptionGroup, NodeMeta } from '../../conditionTree';
import {
  applyAttributeChange,
  fallbackOperators,
  kindOf,
  nodeDefaultAttributeMeta,
  nodeType,
  notOffered,
  optionsWithCurrent,
  orFallback,
  propString,
  splitTypeSpec,
} from '../../conditionTree';
import { t } from '../../i18n';
import { groupBy } from '../../listEdit';
import { isLeaving } from '../../flow/attention';
import { upperFirst } from '../../flow/describe';
import { isNumeric, missingIn, needsNoValue, type Lack } from '../../flow/issues';
import { kindOfNumber } from '../../conditionLabels';
import { currencySign, notANumber } from '../../numbers';
import { eventValues, variableLabel, type Variable } from '../../flow/variables';
import { Problem } from '../Fields';
import { focusIn, useCalm } from '../FormState';
import { Icon } from '../icons';
import { SearchMenu, type MenuItem } from '../Menu';
import { PickButton, typedOn } from '../PickButton';
import { VariableMenu } from '../TokenInput';
import { takesList, ValueControl } from './ValueControl';

export interface TreeHandlers {
  /** Whose fields these are: '' for the record, or the code of a step that gets data. */
  scope: string;
  /** What the shop says about a condition type; null while loading or unknown. */
  metaFor: (type: string) => NodeMeta | null;
  variables: Variable[];
  /** The condition that was just added. */
  newest: string | null;
  /** How any value of the workflow is compared, see PathRow. */
  metaOfValue: (path: string, meta: NodeMeta | null) => AttributeMeta | undefined;
  /** What else people call a condition or a field of it, and what it can be. */
  findBy: (type: string, attribute: string | null) => Pick<MenuItem, 'words' | 'choices'>;
  /** Where suggestions for the value come from, if there are any. */
  suggestUrl: (type: string, attribute: string) => string | undefined;
  /** Somebody went on without completing a condition. */
  onLeftWrong: () => void;
  onSetProp: (id: string, key: string, value: unknown) => void;
  onReplace: (id: string, node: ConditionNode) => void;
  onRemove: (id: string) => void;
  onAddChild: (parentId: string, spec: string) => void;
}

interface RowProps {
  node: ConditionNode;
  meta: NodeMeta | null;
  handlers: TreeHandlers;
  /** What is missing or wrong in it, once it's worth saying */
  lacks?: Lack | null;
}

/** One condition, or a group of them. */
export function ConditionNodeRow({
  node,
  isRoot,
  handlers,
  hint = '',
}: {
  node: ConditionNode;
  isRoot: boolean;
  handlers: TreeHandlers;
  /** Next to the button that adds the first condition */
  hint?: string;
}): JSX.Element {
  const meta = handlers.metaFor(nodeType(node));
  const kind = 'verbatim' in node ? 'unknown' : kindOf(meta);
  const group = node.children !== null && kind !== 'unknown';
  const listed =
    group && (kind !== 'related' || (propString(node, 'relation') !== '' && value(node, 'value', '1') !== '0'));

  const isNew = node.id === handlers.newest;
  const missing = missingIn(node, isNumeric(handlers.scope));
  const { shows, watch } = useCalm(missing !== null, isNew);
  const lacks = shows ? missing : null;
  const row = useRef<HTMLLIElement>(null);
  const [wasAlone] = useState(!isRoot && !isNew && node.children?.length === 1);
  // The comparison is set already, so the cursor goes to the value. Without anything to check yet its list opens.
  const isOpen = kind === 'trigger_data' && missing === 'subject';
  useEffect(() => {
    if (isNew && isOpen) {
      const pick = row.current?.querySelector<HTMLElement>('.wfe-pick');
      pick?.focus();
      pick?.click();
    } else if (isNew && kind !== 'unknown') {
      focusIn(row.current?.querySelector<HTMLElement>('.wfe-cond__value') ?? row.current);
    }
  }, [isNew, kind, isOpen]);

  const [only, ...others] = node.children ?? [];
  if (wasAlone && only !== undefined && others.length === 0 && kind === 'combine' && !meta?.value_options?.length && value(node, 'value', '1') !== '0') {
    // A box around a single condition says nothing
    return <ConditionNodeRow node={only} isRoot={false} handlers={{ ...handlers, onRemove: (id) => handlers.onRemove(id === only.id ? node.id : id) }} />;
  }
  return (
    <li ref={row} className={`wfe-cond${group ? ' is-group' : ''}${isRoot ? ' is-root' : ''}`}>
      <div
        className={`wfe-cond__row${isRoot ? '' : ' is-removable'}`}
        onFocus={watch.onFocus}
        onBlur={(e) => {
          watch.onBlur(e);
          if (missing !== null && isLeaving(e)) {
            handlers.onLeftWrong();
          }
        }}
      >
        <div className="wfe-cond__controls">
          {kind === 'combine' && <GroupRow node={node} meta={meta} handlers={handlers} isRoot={isRoot} />}
          {kind === 'related' && <RelatedRow node={node} meta={meta} handlers={handlers} lacks={lacks} />}
          {kind === 'leaf' && <LeafRow node={node} meta={meta} handlers={handlers} lacks={lacks} />}
          {kind === 'trigger_data' && <PathRow node={node} meta={meta} handlers={handlers} lacks={lacks} />}
          {kind === 'unknown' && <UnknownRow node={node} />}
          {lacks === 'number' && <Problem text={notANumber(propString(node, 'value'))} />}
        </div>
        {!isRoot && (
          <button
            type="button"
            className="wfe-iconbutton"
            title={t('Remove')}
            aria-label={`${t('Remove')} ${subjectOf(node, meta)}`}
            onClick={() => handlers.onRemove(node.id)}
          >
            <Icon name="close" size={14} />
          </button>
        )}
      </div>
      {listed && (
        <ul>
          {(node.children ?? []).map((child) => (
            <ConditionNodeRow key={child.id} node={child} isRoot={false} handlers={handlers} />
          ))}
          <li className="wfe-cond__add">
            <AddCondition groups={childrenOf(node, meta)} handlers={handlers} onAdd={(spec) => handlers.onAddChild(node.id, spec)} />
            {hint !== '' && (
              <small className="is-error" role="alert">
                {hint}
              </small>
            )}
          </li>
        </ul>
      )}
    </li>
  );
}

/** What is checked, for the name of the button that removes it. */
function subjectOf(node: ConditionNode, meta: NodeMeta | null): string {
  const [attribute, relation] = [propString(node, 'attribute'), propString(node, 'relation')];
  const known = meta?.attributes?.[attribute]?.label ?? meta?.relations?.find((r) => r.value === relation)?.label;
  return known ?? (meta?.kind === 'trigger_data' && attribute !== '' ? variableLabel(attribute) : t('condition'));
}

/** For a related record only what this kind of record has. */
function childrenOf(node: ConditionNode, meta: NodeMeta | null): MetaOptionGroup[] {
  const relation = meta?.relations?.find((r) => r.value === propString(node, 'relation'));
  return relation?.new_children ?? meta?.new_children ?? [];
}

/** The current item of a loop, results of earlier steps and values of the event, next to the fields of the record. */
function valueGroups(groups: MetaOptionGroup[], variables: Variable[]): MetaOptionGroup[] {
  const type = groups.flatMap((g) => g.options).find((o) => o.value.endsWith('\\CompareValue'))?.value;
  if (type === undefined) {
    return [];
  }
  const values = (prefix: string): Variable[] => variables.filter((v) => v.path.startsWith(prefix) && v.common && v.type === 'text');
  return groupBy([...values('item.'), ...eventValues(variables), ...values('steps.')], (v) => v.group).map(([label, list]) => ({
    label,
    options: list.map((v) => ({ value: `${type}|${v.path}`, label: v.label })),
  }));
}

function AddCondition({ groups, handlers, onAdd }: { groups: MetaOptionGroup[]; handlers: TreeHandlers; onAdd: (spec: string) => void }): JSX.Element | null {
  const [list, setList] = useState<{ anchor: HTMLElement; typed: string } | null>(null);
  const { variables, findBy } = handlers;
  const other = groups.flatMap((g) => g.options).find((o) => o.value.endsWith('\\CompareValue'));
  const offered = useMemo(() => {
    const values = valueGroups(groups, variables);
    return [...values.filter((g) => g.options[0].value.includes('|item.')), ...groups.slice(0, -1), ...values.filter((g) => !g.options[0].value.includes('|item.')), ...groups.slice(-1)];
  }, [groups, variables]);
  if (groups.length === 0) {
    return null;
  }
  const pick = (spec: string): void => {
    setList(null);
    onAdd(spec);
  };
  return (
    <>
      <button
        type="button"
        className="wfe-addrow"
        onClick={(e) => setList({ anchor: e.currentTarget, typed: '' })}
        onKeyDown={(e) => {
          const typed = typedOn(e);
          if (typed !== null) {
            e.preventDefault();
            setList({ anchor: e.currentTarget, typed });
          }
        }}
      >
        <Icon name="plus" size={14} />
        {t('Add condition')}
      </button>
      {list && (
        <SearchMenu
          {...list}
          width={340}
          label={t('Add condition')}
          placeholder={t('What should be checked?')}
          groups={offered.map((g) => ({
            label: g.label,
            items: (g.options ?? []).map((o) => {
              const { type, attribute } = splitTypeSpec(o.value);
              return { key: o.value, label: o.label, ...findBy(type, attribute) };
            }),
          }))}
          wayOn={() =>
            other && (
              <button type="button" className="wfe-link" onClick={() => pick(other.value)}>
                {t('Look through all values')}
              </button>
            )
          }
          onPick={pick}
          onClose={() => setList(null)}
        />
      )}
    </>
  );
}

function GroupRow({ node, meta, handlers, isRoot }: RowProps & { isRoot: boolean }): JSX.Element {
  const own = meta?.value_options ?? [];
  const aggregator = value(node, 'aggregator', 'all');
  const result = value(node, 'value', '1');
  if (own.length > 0) {
    // For example "Products in the order: at least one is like this, all of these apply"
    return (
      <>
        <span className="wfe-cond__name">{meta?.label}</span>
        <Select wide label={t('Result')} options={own} value={result} onChange={(v) => handlers.onSetProp(node.id, 'value', v)} />
        <Select
          wide
          label={t('How many conditions must apply')}
          options={[
            { value: 'all', label: t('All of these apply') },
            { value: 'any', label: t('At least one of these applies') },
          ]}
          value={aggregator}

          onChange={(v) => handlers.onSetProp(node.id, 'aggregator', v)}
        />
      </>
    );
  }
  return (
    <Select
      label={t('How many conditions must apply')}
      options={[
        { value: 'all1', label: t('All of these apply') },
        { value: 'any1', label: t('At least one of these applies') },
        { value: 'any0', label: t('Not all of these apply') },
        { value: 'all0', label: t('None of these applies') },
      ]}
      value={`${aggregator}${result === '0' ? '0' : '1'}`}
      quiet={isRoot}

      onChange={(v) =>
        handlers.onReplace(node.id, {
          ...node,
          props: { ...node.props, aggregator: v.slice(0, 3), value: v.slice(3) },
        })
      }
    />
  );
}

/** Existence and match mode in one choice: stored as value 0, or value 1 with a match mode. */
function RelatedRow({ node, meta, handlers, lacks }: RowProps): JSX.Element {
  const relation = propString(node, 'relation');
  const many = meta?.relations?.find((r) => r.value === relation)?.cardinality !== 'one';
  const exists = value(node, 'value', '1') !== '0';
  return (
    <>
      <Select
        wide
        label={t('Related record')}
        options={(meta?.relations ?? []).map((r) => ({ value: r.value, label: upperFirst(r.label) }))}
        value={relation}
        placeholder={t('Choose a related record')}
        isMissing={lacks === 'subject'}

        onChange={(v) => handlers.onSetProp(node.id, 'relation', v)}
      />
      {relation !== '' && (
        <Select
          wide
          label={t('Which of them must match')}
          options={
            many
              ? [
                  { value: 'any', label: t('At least one is like this') },
                  { value: 'all', label: t('All of them are like this') },
                  { value: 'none', label: t('None is like this') },
                  { value: '0', label: t('There are none') },
                ]
              : [
                  { value: 'any', label: t('Exists') },
                  { value: '0', label: t('Doesn’t exist') },
                ]
          }
          value={!exists ? '0' : many ? value(node, 'match_mode', 'any') : 'any'}

          onChange={(v) =>
            handlers.onReplace(node.id, {
              ...node,
              props: { ...node.props, value: v === '0' ? '0' : '1', ...(v === '0' ? {} : { match_mode: v }) },
            })
          }
        />
      )}
    </>
  );
}

function LeafRow({ node, meta, handlers, lacks }: RowProps): JSX.Element {
  const attribute = propString(node, 'attribute');
  const attributes = meta?.attributes ?? {};
  const isGone = attribute !== '' && Object.keys(attributes).length > 0 && !(attribute in attributes);
  const name = attributes[attribute]?.label ?? (isGone ? notOffered(attribute) : attribute);
  return (
    <>
      <PickButton label={t('Field to check:')} text={name || t('Choose a field')} isMissing={lacks === 'subject'}>
        {({ onClose, ...list }) => (
          <SearchMenu
            {...list}
            label={t('Field to check')}
            placeholder={t('What should be checked?')}
            chosen={attribute}
            groups={[{ label: meta?.label ?? '', items: Object.entries(attributes).map(([code, m]) => ({ key: code, label: m.label, ...handlers.findBy(nodeType(node), code) })) }]}
            onPick={(code) => {
              onClose();
              if (code !== attribute) {
                handlers.onReplace(node.id, applyAttributeChange(node, code, attributes[code]));
              }
            }}
            onClose={onClose}
          />
        )}
      </PickButton>
      <Comparison
        node={node}
        name={name}
        meta={attributes[attribute] ?? nodeDefaultAttributeMeta(meta)}
        suggestUrl={handlers.suggestUrl(nodeType(node), attribute)}
        handlers={handlers}
        lacks={lacks}
      />
      <FieldNote text={[attributes[attribute]?.help, currencyNote(handlers.scope + nodeType(node), attribute, attributes[attribute])].filter(Boolean).join(' ')} />
    </>
  );
}

const FieldNote = ({ text }: { text: string }): JSX.Element | null => (text === '' ? null : <small className="wfe-hint">{text}</small>);

/** Every order and every cart has one currency. Which one is only worth a word when the shop has several. */
function currencyNote(place: string, attribute: string, meta: AttributeMeta | undefined): string {
  if (currencySign() !== null || attribute.startsWith('base_') || kindOfNumber(meta) !== 'money') {
    return '';
  }
  return /\\Order\\|find_(orders|invoices)/.test(place) ? t('In the currency of the order.') : /\\Quote\\|find_carts/.test(place) ? t('In the currency of the cart.') : '';
}

/**
 * Any value of the workflow, for example the result of an earlier step. Older
 * workflows check values of the event only, stored without "trigger.".
 */
function PathRow({ node, meta, handlers, lacks }: RowProps): JSX.Element {
  const prefix = meta?.compares_variable ? '' : 'trigger.';
  const stored = propString(node, 'attribute');
  const path = stored === '' ? '' : prefix + stored;
  const usable = handlers.variables.filter((v) => v.path.startsWith(prefix) && (v.type === 'text' || prefix === ''));
  const name = path === '' ? '' : variableLabel(path);
  return (
    <>
      <PickButton label={t('Value to check:')} text={name || t('Choose a value')} isMissing={lacks === 'subject'}>
        {({ onClose, ...list }) => (
          <VariableMenu
            {...list}
            variables={usable}
            onPick={(picked) => {
              onClose();
              if (picked !== path) {
                handlers.onReplace(node.id, applyAttributeChange(node, picked.slice(prefix.length), handlers.metaOfValue(picked, meta)));
              }
            }}
            onClose={onClose}
          />
        )}
      </PickButton>
      <Comparison node={node} name={name} meta={handlers.metaOfValue(path, meta)} handlers={handlers} lacks={lacks} />
    </>
  );
}

/** "is at least 500": how a field or value is compared, and what with. */
function Comparison({ node, name, meta, suggestUrl, handlers, lacks }: { node: ConditionNode; name: string; meta: AttributeMeta | undefined; suggestUrl?: string; handlers: TreeHandlers; lacks: RowProps['lacks'] }): JSX.Element {
  const operator = propString(node, 'operator');
  const offered = orFallback(meta?.operators, fallbackOperators());
  // An older comparison still works, so it gets its words
  const older = offered.some((o) => o.value === operator) ? [] : fallbackOperators().filter((o) => o.value === operator);
  return (
    <>
      <Select
        label={`${t('Comparison for')} ${name}`}
        options={[...offered, ...older]}
        value={operator}

        onChange={(v) => {
          // One value is left when the new comparison takes only one, and none for "is empty"
          const isChoice = (meta?.value_options ?? []).length > 0;
          const left = needsNoValue(v) ? { value: '' } : isChoice && takesList(operator) && !takesList(v) ? { value: String(node.props.value ?? '').split(',')[0] } : {};
          handlers.onReplace(node.id, { ...node, props: { ...node.props, operator: v, ...left } });
        }}
      />
      {!needsNoValue(operator) && (
        <ValueControl
          label={`${t('Value for')} ${name}`}
          value={node.props.value}
          attributeMeta={meta}
          operator={operator}
          suggestUrl={suggestUrl}
          number={kindOfNumber(meta)}
          isMissing={lacks === 'value' || lacks === 'number'}
          variables={handlers.variables}
          onChange={(v) => handlers.onSetProp(node.id, 'value', v)}
        />
      )}
    </>
  );
}

function UnknownRow({ node }: { node: ConditionNode }): JSX.Element {
  const name = nodeType(node).split('\\').pop() ?? '';
  return (
    <p className="wfe-hint">
      {t('This condition isn’t available in your shop.')} {name !== '' && <code>{name}</code>}
    </p>
  );
}

function Select({
  label,
  options,
  value: current,
  placeholder,
  quiet = false,
  wide = false,
  isMissing = false,
  onChange,
}: {
  label: string;
  options: MetaOption[];
  value: string;
  placeholder?: string;
  quiet?: boolean;
  wide?: boolean;
  isMissing?: boolean;
  onChange: (value: string) => void;
}): JSX.Element {
  return (
    <select
      aria-invalid={isMissing}
      className={quiet ? 'is-quiet' : wide ? 'is-wide' : undefined}
      aria-label={label}
      value={current}
      onChange={(e) => onChange(e.target.value)}
    >
      {(placeholder !== undefined || current === '') && <option value="">{placeholder ?? t('Please choose')}</option>}
      {optionsWithCurrent(options, current).map((o) => (
        <option key={o.value} value={o.value}>
          {o.label}
        </option>
      ))}
    </select>
  );
}

function value(node: ConditionNode, key: string, fallback: string): string {
  return propString(node, key) || fallback;
}
