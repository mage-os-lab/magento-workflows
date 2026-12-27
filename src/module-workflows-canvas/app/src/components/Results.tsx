/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { ReactNode } from 'react';
import { edgeLabel } from '../edges';
import { plural, t } from '../i18n';
import type { Check, TestResult, TestStep } from '../flow/api';
import type { Described } from '../flow/describe';
import type { Doc } from '../flow/doc';
import { findStep } from '../flow/flow';
import { withTitles } from '../flow/issues';
import { outline, type OutlineRow } from '../flow/outline';
import { testMark, type Mark } from '../flow/overlays';
import { variableLabel } from '../flow/variables';
import { Icon, type IconName } from './icons';
import { showOpened } from './showOpened';

interface Props {
  result: TestResult | string;
  doc: Doc;
  describe: (id: string) => Described;
  onSelect: (id: string) => void;
}

/** What a test comes down to. */
export function verdictOf(result: TestResult): { level: 'runs' | 'nothing' | 'problem'; headline: string } {
  const failed = failures(result);
  // A check that ends on an empty path did nothing, however green the way there is
  const isActive = result.steps.some((s) => !['branch', 'switch', 'stop', 'foreach'].includes(s.type) && testMark(s.status) !== 'skipped');
  const level = result.result ?? (failed > 0 || result.messages.some((m) => m.severity === 'error') ? 'problem' : result.matched && isActive ? 'runs' : 'nothing');
  const otherwise = {
    runs: t('It would run.'),
    nothing: result.matched ? t('Nothing would happen: it ends on a path without steps.') : t('Nothing would happen: it doesn’t fit your conditions.'),
    problem: failed === 0 ? t('Something is missing') : plural(failed, t('1 step would fail'), t('%1 steps would fail')),
  };
  return { level, headline: result.headline || otherwise[level] };
}

/** The result in one sentence, green, grey or red. */
export function Headline({ mark, icon, text }: { mark: Mark; icon?: IconName; text: string }): JSX.Element {
  return (
    <p className={`wfe-outcome is-${mark}`}>
      <Icon name={icon ?? LOOKS[mark]} size={16} />
      {text}
    </p>
  );
}

const LOOKS: Record<Mark, IconName> = { done: 'check', skipped: 'minus', failed: 'close', waiting: 'clock', new: 'plus', changed: 'pencil' };
export const VERDICTS = { runs: 'done', nothing: 'skipped', problem: 'failed' } as const;

/** How many steps can't do what they should. A step in a loop counts once. */
export function failures(result: TestResult): number {
  return new Set(result.steps.filter((s) => testMark(s.status) === 'failed').map((s) => s.step_key)).size;
}

/** What a test found, step by step. */
export function TestOutcome({ result, doc, describe, onSelect }: Props): JSX.Element {
  if (typeof result === 'string') {
    return <p className="wfe-hint is-error">{result}</p>;
  }
  const errors = result.messages.filter((m) => m.severity === 'error');
  if (errors.length > 0) {
    return (
      <ul className="wfe-jumps">
        {errors.map((m, i) => {
          const step = m.step_key !== null && findStep(doc.graph, m.step_key) ? m.step_key : null;
          const text = withTitles(m.message, (key) => (findStep(doc.graph, key) ? describe(key).title : null));
          return (
            <li key={i}>
              {step === null ? (
                <p>{text}</p>
              ) : (
                <button type="button" onClick={() => onSelect(step)}>
                  <strong>{describe(step).title}</strong>
                  <span>{text}</span>
                </button>
              )}
            </li>
          );
        })}
      </ul>
    );
  }
  const checks = result.conditions ?? [];
  const { level, headline } = verdictOf(result);
  return (
    <section className="wfe-panel__section">
      <h3>
        {t('Result')}
        {result.entity && <small>{result.entity.label}</small>}
      </h3>
      <Headline mark={VERDICTS[level]} text={headline} />
      {checks.length > 0 && (
        <div>
          {result.matched && <p>{t('It fits your conditions:')}</p>}
          <Checks checks={checks} />
        </div>
      )}
      {result.matched && <Rows rows={outline(result.steps, doc.graph)} isTop {...{ doc, describe, onSelect }} />}
      {result.truncated && <p className="wfe-hint">{t('The list was cut because it’s very long.')}</p>}
    </section>
  );
}

function Rows({ rows, isTop = false, ...props }: { rows: OutlineRow<TestStep>[]; isTop?: boolean } & Omit<Props, 'result'>): JSX.Element {
  return (
    <ol className={`wfe-run${isTop ? '' : ' is-inner'}`}>
      {rows.map((row, i) => (
        <StepOutcome key={i} row={row} {...props} />
      ))}
    </ol>
  );
}

function StepOutcome({ row, ...props }: { row: OutlineRow<TestStep> } & Omit<Props, 'result'>): JSX.Element {
  const { describe, onSelect } = props;
  const { step } = row;
  const decisions = step.type === 'branch' || step.type === 'switch' ? step.output : undefined;
  const { checks, cases } = (decisions ?? {}) as { checks?: Check[]; cases?: Array<{ key: string; result: boolean | null; checks: Check[] }> };
  const described = describe(step.step_key);
  const mark = testMark(step.status);
  const calculated = findStep(props.doc.graph, step.step_key)?.data.step.action === 'flow.run_code';
  const details = [...Object.entries(step.details?.input ?? {}), ...Object.entries(step.details?.output ?? {})];
  // What the paths are for is said by their headings
  const notes = row.paths.length > 0 && step.type !== 'foreach' ? [] : (step.notes ?? []);
  return (
    <li className={`wfe-tone-${described.tone}`}>
      {row.isAfterwards && <h4>{t('Afterwards')}</h4>}
      <button type="button" onClick={() => onSelect(step.step_key)}>
        <span className="wfe-menu__icon">
          <Icon name={described.icon} size={16} />
        </span>
        <span>
          <strong>{described.title}</strong>
          {step.would && <span className={mark === 'failed' ? 'is-error' : ''}>{step.would}</span>}
          {step.stale && <span className="wfe-hint">{t('Checked with the data from before the steps above. A real run uses the new data.')}</span>}
          {notes.map((note) => (
            <span key={note} className="wfe-hint">
              {note}
            </span>
          ))}
        </span>
      </button>
      {checks && <Checks checks={checks} />}
      {cases?.map((c) => (
        <Checks key={c.key} title={edgeLabel(`case:${c.key}`, findStep(props.doc.graph, step.step_key)?.data.step)} checks={c.checks} />
      ))}
      {details.length > 0 && <Details rows={details} expanded={calculated} />}
      {/* A split says it in its own sentence */}
      {row.way !== undefined && step.type !== 'switch' && (
        <p className="wfe-way">
          <Icon name="arrowDown" size={14} />
          {t('Goes on with “%1”').replace('%1', row.way)}
        </p>
      )}
      {row.paths.map((path) => (
        <section key={path.label} className="wfe-run__path">
          <h4>{path.label}</h4>
          {path.rows.length > 0 ? <Rows rows={path.rows} {...props} /> : <p className="wfe-hint">{path.isEnd ? t('Nothing else happens, the workflow ends.') : t('It goes on with the steps below.')}</p>}
        </section>
      ))}
    </li>
  );
}

/** "Any other value" is checked by its path, such as item.name */
function checkName(label: string): string {
  return /^(trigger|item|loop|steps|workflow)\.[\w.]+$/.test(label) ? variableLabel(label) : label;
}

/** One line per condition: what was expected, and what the record has. */
export function Checks({ checks, title }: { checks: Check[]; title?: string }): JSX.Element | null {
  if (checks.length === 0) {
    return null;
  }
  return (
    <ul className="wfe-checks">
      {title && <li className="wfe-checks__title">{title}</li>}
      {checks.map((c) => {
        const isOpen = c.checked === false;
        const isHarmless = c.group_matched === true;
        return (
          <li key={c.path} className={isOpen || isHarmless ? 'is-open' : c.matched ? 'is-ok' : 'is-no'} style={{ marginLeft: `${(c.path.split('.').length - 1) * 16}px` }}>
            <Icon name={isOpen || isHarmless ? 'minus' : c.matched ? 'check' : 'close'} size={14} title={isOpen ? t('Not checked') : c.matched ? t('Fits') : t('Doesn’t fit')} />
            <span>
              {[checkName(c.label), c.operator, c.expected].filter((x) => x !== '').join(' ')}
              {isOpen ? (
                <small>{t('Not checked, because another condition had decided already.')}</small>
              ) : (
                c.actual !== c.expected &&
                (c.actual !== null || (!c.matched && c.expected !== '')) && (
                  <small>
                    {c.actual === null ? t('It’s empty.') : `${t('Found:')} ${c.actual}`}
                    {isHarmless && ` ${t('Another condition of the group was enough.')}`}
                  </small>
                )
              )}
            </span>
          </li>
        );
      })}
    </ul>
  );
}

function Details({ rows, expanded }: { rows: Array<[string, ReactNode]>; expanded: boolean }): JSX.Element {
  return (
    <details className="wfe-details" open={expanded} onToggle={showOpened}>
      <summary>{expanded ? t('Results') : t('Details')}</summary>
      <dl>
        {rows.map(([name, value]) => (
          <div key={name}>
            <dt>{name}</dt>
            <dd>{value}</dd>
          </div>
        ))}
      </dl>
    </details>
  );
}
