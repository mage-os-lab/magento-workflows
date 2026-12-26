/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { Doc } from './doc';

const WEB = /https?:\/\/[^\s"'<>{}|\\]+/gi;
const EMAIL = /[\p{L}\p{N}_.+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+/gu;

/** Email and web addresses that a step names itself. */
function addressesIn(value: unknown): string[] {
  const text = JSON.stringify(value) ?? '';
  const web = (text.match(WEB) ?? []).map((url) => url.replace(/[.,;:!?)]+$/, ''));
  return [...new Set([...(text.replace(WEB, '').match(EMAIL) ?? []), ...web])];
}

/** All addresses of a workflow, for example to say what a file gives away. */
export function addressesOf(doc: Doc): string[] {
  return [...new Set(doc.graph.nodes.flatMap(({ data }) => addressesIn(data.step.config)))];
}

/** @param known what the merchant wrote: addresses from there aren't asked about */
export function addressPoints(doc: Doc, titleOf: (id: string) => string, known: string): string[] {
  return doc.graph.nodes.flatMap(({ id, data }) =>
    addressesIn(data.step.config)
      .filter((address) => !known.includes(address))
      .map((address) => t('Step “%1”: is %2 right for this shop?').replace('%1', titleOf(id)).replace('%2', address)),
  );
}
