/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { StepNode } from '../types';

/** Which values of the workflow a step uses, wherever it says so. */

const PATH = /^(?:trigger|steps|item|loop|secrets|workflow)\.[\w.-]+$/;

/** {{ order.total }}: something typed by hand that no workflow knows. */
export const isStranger = (path: string): boolean => path !== 'item' && !PATH.test(path);

/** {{ trigger.name | default: trigger.email }}, {% if … %} and {% for product in trigger.items %} */
export function pathsIn(text: string): string[] {
  const found: string[] = [];
  /** Names that a {% for %} gives to its entries. They mean nothing outside the text. */
  const own: string[] = [];
  const read = (expression: string): void => {
    for (const [name] of expression.matchAll(/"[^"]*"|'[^']*'|[a-zA-Z_][\w-]*(?:\.[\w-]+)*/g)) {
      if (!isStranger(name) && !own.includes(name.split('.')[0])) {
        found.push(name);
      }
    }
  };
  const readStranger = (value: string): void => {
    const path = /^\s*([a-zA-Z_]\w*(?:\.[\w-]+)*)\s*(?:\||$)/.exec(value)?.[1];
    if (path !== undefined && isStranger(path) && ![...own, 'forloop'].includes(path.split('.')[0])) {
      found.push(path);
    }
  };
  for (const [, value, tag, markup] of text.matchAll(/\{\{-?([^{}]*)\}\}|\{%-?\s*(\w+)((?:"[^"]*"|'[^']*'|[^%])*)%\}/g)) {
    const loop = tag === 'for' ? /^\s*(\w+)\s+in\s/.exec(markup) : null;
    readStranger(value ?? '');
    read(value ?? (loop ? markup.slice(loop[0].length) : markup));
    if (loop) {
      own.push(loop[1]);
    } else if (tag === 'endfor') {
      own.pop();
    }
  }
  return found;
}

/** Editing creates a new step. Unchanged steps can reuse the parsed paths. */
const referencesByStep = new WeakMap<Partial<StepNode>, readonly string[]>();

export function references(step: Partial<StepNode>): readonly string[] {
  const known = referencesByStep.get(step);
  if (known) {
    return known;
  }
  const paths = search(step);
  referencesByStep.set(step, paths);
  return paths;
}

function search(step: Partial<StepNode>): string[] {
  const found: string[] = step.list ? [step.list] : [];
  const walk = (value: unknown): void => {
    if (typeof value === 'string') {
      const inside = /^\s*[[{]/.test(value) ? parsed(value) : null;
      if (inside !== null) {
        walk(inside);
      } else {
        // Dotted settings can be a path alone. The word "item" in ordinary text is not a placeholder.
        found.push(...(PATH.test(value) ? [value] : pathsIn(value)));
      }
    } else if (value !== null && typeof value === 'object') {
      Object.values(value).forEach(walk);
    }
  };
  walk(step.action === 'flow.run_code' ? step.config?.inputs : [step.config, step.conditions_serialized, step.cases]);
  return [...new Set(found)];
}

/** The setting that uses a value: the name of a field, "conditions", "case0" or "list". */
export function fieldWith(step: Partial<StepNode>, path: string): string | undefined {
  if (step.action === 'flow.run_code') return 'inputs';
  const places: Array<[string, Partial<StepNode>]> = [
    ['list', { list: step.list }],
    ['conditions', { conditions_serialized: step.conditions_serialized }],
    ...(step.cases ?? []).map((c, i): [string, Partial<StepNode>] => [`case${i}`, { cases: [c] }]),
    ...Object.entries(step.config ?? {}).map(([name, value]): [string, Partial<StepNode>] => [name, { config: { [name]: value } }]),
  ];
  return places.find(([, content]) => references(content).includes(path))?.[0];
}

/** What is left of a value that was typed by hand or cut in half: "{{" or "{{ name". Null when all is well. */
export function brokenValue(text: string): string | null {
  const rest = text.replace(/\{\{-?\s*(?:"[^"{}]*"|'[^'{}]*'|\w+(?:\.[\w-]+|\[\d+\])*)\s*(?:\|(?:"[^"]*"|'[^']*'|[^{}"'])*)?-?\}\}|\{%[\s\S]*?%\}/g, ' ');
  return /\{\{[^{}\n]{0,30}(?:\}\})?/.exec(rest)?.[0].trim() ?? null;
}

function parsed(text: string): unknown {
  try {
    return JSON.parse(text) as unknown;
  } catch {
    return null;
  }
}
