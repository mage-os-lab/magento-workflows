/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import {
  addChildNode,
  applyAttributeChange,
  attributeTypes,
  buildNode,
  collectNodeTypes,
  emptyTree,
  isBlankTree,
  parseConditionTree,
  removeNode,
  serializeTree,
  setNodeProp,
  splitTypeSpec,
  updateNode,
  type ConditionNode,
  type NodeMeta,
} from '../conditionTree';
import { hasConditions, knownNodeMetas, loadNodeMeta } from '../conditionsClient';
import { t } from '../i18n';
import type { MountConfig } from '../types';
import { suggestUrl } from '../flow/api';
import { listConditions } from '../flow/describe';
import type { Variable } from '../flow/variables';
import { ConditionNodeRow, type TreeHandlers } from './conditions/ConditionNodeRow';
import { metaOfValue } from './conditions/valueMeta';
import { Problem } from './Fields';
import { focusField, useField } from './FormState';

interface Props {
  /** What issues call these conditions, see Issue.field */
  name: string;
  value: string | null;
  entityType: string;
  config: MountConfig;
  variables: Variable[];
  onChange: (value: string | null) => void;
}

/** Whose fields they are, see TreeHandlers. */
const scopeOf = (entityType: string): string => (entityType.startsWith('data.') ? entityType : '');

/** Conditions to fill in, or sentences for whoever only reads them. */
export function ConditionsField({ readOnly, ...props }: Props & { readOnly: boolean }): JSX.Element {
  if (!readOnly) {
    return <ConditionBuilder {...props} />;
  }
  const isDamaged = parseConditionTree(props.value).damaged;
  return <p className="wfe-conditions__text">{isDamaged ? t('The stored conditions are damaged and can’t be shown.') : (listConditions(props.value, scopeOf(props.entityType)) ?? t('None'))}</p>;
}

/**
 * The condition builder, right in the side panel. Which conditions exist and
 * how they are compared comes from the shop's own condition classes.
 */
function ConditionBuilder({ name, value, entityType, config, variables: all, onChange }: Props): JSX.Element {
  const variables = useMemo(() => all.filter((v) => !v.secret), [all]);
  const scope = scopeOf(entityType);
  const [parsed, setParsed] = useState(() => parseConditionTree(value));
  const [root, setRoot] = useState<ConditionNode | null>(parsed.root);
  const latest = useRef(root);
  const written = useRef(value);
  /** By kind of condition, see knownNodeMetas() */
  const [known, setKnown] = useState(() => knownNodeMetas(entityType));
  const [failed, setFailed] = useState(false);
  const [newest, setNewest] = useState<string | null>(null);
  const { problem, watch, leave } = useField(name);
  const box = useRef<HTMLDivElement>(null);
  const isWaitedFor = useRef(false);

  // Undo or another version changed the text underneath
  useEffect(() => {
    if (value !== written.current) {
      const next = parseConditionTree(value);
      written.current = value;
      latest.current = next.root;
      setParsed(next);
      setRoot(next.root);
    }
  }, [value]);

  const load = useCallback(
    async (type: string): Promise<NodeMeta | null> => {
      const meta = await loadNodeMeta(config, entityType, type);
      setKnown((k) => ({ ...k, ...knownNodeMetas(entityType), [type]: meta }));
      return meta;
    },
    [config, entityType],
  );
  const top = known[''];
  // What the record itself can be checked for: what most people add next, and where "Any other value" gets its choices from
  const own = useMemo(() => attributeTypes(top), [top]);
  const used = useMemo(() => ['', ...collectNodeTypes(root)], [root]);
  const isLoading = used.some((type) => !(type in known));
  // One after the other: a group knows which conditions it can have
  const next = failed ? undefined : [...used, ...own].find((type) => !(type in known));
  useEffect(() => {
    if (next !== undefined) {
      load(next).catch(() => setFailed(true));
    }
  }, [next, load]);

  const update = (change: (root: ConditionNode | null) => ConditionNode | null): void => {
    const next = change(latest.current);
    latest.current = next;
    setRoot(next);
    const text = isBlankTree(next) ? null : serializeTree(next);
    written.current = text;
    onChange(text);
  };

  const blank = useMemo(() => (top ? emptyTree(top.type) : null), [top]);
  const shown = isLoading ? null : (root ?? blank);
  // Whoever came here before the conditions did goes on with them
  useLayoutEffect(() => {
    if (shown !== null && isWaitedFor.current) {
      isWaitedFor.current = false;
      if (!focusField(name)) {
        box.current?.querySelector<HTMLElement>('.wfe-addrow')?.focus({ preventScroll: true });
      }
    }
  }, [shown, name]);
  const rootType = top?.type ?? '';
  const left = useRef(leave);
  left.current = leave;
  const handlers = useMemo<TreeHandlers>(
    () => ({
      scope,
      onLeftWrong: () => left.current(),
      metaFor: (type) => known[type] ?? null,
      variables,
      newest,
      metaOfValue: (path, meta) => metaOfValue(path, variables.find((v) => v.path === path), meta, own.flatMap((type) => known[type] ?? [])),
      findBy: (type, attribute) => ({
        words: config.searchWords?.conditions?.[attribute?.split('.').pop() ?? type],
        choices: attribute === null ? undefined : known[type]?.attributes?.[attribute]?.value_options?.map((o) => o.label),
      }),
      suggestUrl: (type, attribute) => suggestUrl(config, scope || type, attribute),
      onSetProp: (id, key, v) => update((r) => (r ? setNodeProp(r, id, key, v) : r)),
      onReplace: (id, node) => update((r) => (r ? updateNode(r, id, () => node) : r)),
      onRemove: (id) => update((r) => removeNode(r, id)),
      onAddChild: (parent, spec) => {
        const { type, attribute } = splitTypeSpec(spec);
        load(type).then(
          (meta) => {
            const built = buildNode(spec, meta);
            const node = attribute && meta?.compares_variable ? applyAttributeChange(built, attribute, handlers.metaOfValue(attribute, meta)) : built;
            setNewest(node.id);
            update((r) => {
              const base = r ?? emptyTree(rootType);
              return addChildNode(base, r === null ? base.id : parent, node);
            });
          },
          () => setFailed(true),
        );
      },
    }),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [known, own, entityType, variables, newest, load, rootType, onChange],
  );

  if (parsed.damaged) {
    return (
      <p className="wfe-hint is-error" role="alert">
        {t('The stored conditions are damaged and can’t be shown.')}{' '}
        <button type="button" className="wfe-link" onClick={() => onChange(null)}>
          {t('Start over')}
        </button>
      </p>
    );
  }
  if (top === null || !hasConditions(config, entityType)) {
    return <p className="wfe-hint">{t('These conditions need an extension that your shop doesn’t have, or that is switched off.')}</p>;
  }
  const failure = failed && (
    <p className="wfe-hint is-error" role="alert">
      {t('The conditions couldn’t be loaded.')}{' '}
      <button
        type="button"
        className="wfe-link"
        onClick={() => {
          isWaitedFor.current = shown === null;
          setFailed(false);
        }}
      >
        {t('Try again')}
      </button>
    </p>
  );
  if (failure && shown === null) {
    return failure;
  }
  return (
    <div
      className="wfe-conditions"
      data-field={name}
      ref={box}
      tabIndex={shown === null ? -1 : undefined}
      aria-busy={shown === null}
      {...watch}
      onFocus={(e) => {
        watch.onFocus?.(e);
        isWaitedFor.current = shown === null;
      }}
      onBlur={(e) => {
        watch.onBlur?.(e);
        isWaitedFor.current = false;
      }}
    >
      {shown === null ? (
        <p className="wfe-hint" role="status">
          {t('Loading…')}
        </p>
      ) : (
        <ul>
          <ConditionNodeRow node={shown} isRoot handlers={handlers} hint={problem?.atField} />
        </ul>
      )}
      {failure}
      {problem && problem.atField === undefined && <Problem text={problem.text} />}
    </div>
  );
}
