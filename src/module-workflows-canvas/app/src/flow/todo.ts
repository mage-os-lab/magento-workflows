/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { formOf } from '../steps';
import type { MountConfig } from '../types';
import type { Doc } from './doc';
import { upperFirst } from './describe';
import { NOWHERE, type Issue } from './issues';

/**
 * Adds what the AI left for the merchant, at the step where it gets done.
 *
 * A point that names a field, such as: Choose "Sales rule": nothing is clearly
 * called "Gold", belongs to the step where this field is empty, and is gone as
 * soon as it's filled in. For others the words decide: "Check the subject"
 * belongs to the only step with a subject. The rest is about the whole workflow.
 */
export function addPoints(issues: Issue[], points: readonly string[], doc: Doc, config: MountConfig, titleOf: (id: string) => string): Issue[] {
  if (points.length === 0) {
    return issues;
  }
  const titled = new Map(doc.graph.nodes.map(({ id }) => [titleOf(id), id]));
  const steps = doc.graph.nodes
    .filter((node) => node.data.step.type === 'action')
    .map(({ id, data: { step } }) => {
      const form = formOf(config, step.action);
      return { id, form, settings: step.config ?? {}, words: [...wordsOf(titleOf(id)), ...form.flatMap((f) => (wordsOf(f.label).length === 1 ? wordsOf(f.label) : []))] };
    });
  const found = [...issues];
  for (const text of points) {
    const name = /["„“«]([^"„“”«»]+)["“”»]/.exec(text)?.[1];
    const named = steps.flatMap((s) => s.form.filter((f) => f.label === name).map((f) => ({ id: s.id, isEmpty: String(s.settings[f.name] ?? '') === '' })));
    if (named.length > 0) {
      const step = named.find((s) => s.isEmpty)?.id;
      if (step !== undefined) {
        // It says more than "Fill in: Sales rule"
        const field = steps.find((s) => s.id === step)?.form.find((f) => f.label === name)?.name;
        const same = found.findIndex((i) => i.step === step && i.field === field && field !== undefined);
        const issue: Issue = { step, text, blocking: found[same]?.blocking ?? false, ...(same < 0 ? {} : { field }) };
        found.splice(same < 0 ? found.length : same, same < 0 ? 0 : 1, issue);
      }
      continue;
    }
    // Step "Email the team": is anna@example.com right for this shop?
    const lead = /^[^"„“«]*["„“«]([^"„“”«»]+)["“”»]\s*:\s*(?=\S)/.exec(text);
    const own = lead ? titled.get(lead[1]) : undefined;
    if (lead && own !== undefined) {
      found.push({ step: own, text: upperFirst(text.slice(lead[0].length)), blocking: false, todo: text });
      continue;
    }
    const said = wordsOf(text);
    const [best, second] = steps.map((s) => ({ id: s.id, hits: new Set(s.words.filter((w) => said.includes(w))).size })).sort((a, b) => b.hits - a.hits);
    found.push({ step: best && best.hits > (second?.hits ?? 0) ? best.id : NOWHERE, text, blocking: false, todo: text });
  }
  return found;
}

function wordsOf(text: string): string[] {
  return text.toLowerCase().split(/[^\p{L}\p{N}]+/u).filter((word) => word.length > 3);
}
