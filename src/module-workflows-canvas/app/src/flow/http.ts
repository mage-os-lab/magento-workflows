/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { MountConfig } from '../types';

/** What the shop said. Without a connection, or with a page instead of JSON, there is no answer: the request fails. */
export interface Answer<T> {
  ok: boolean;
  status: number;
  /** Every controller says what went wrong in the same place. */
  body: T & { error?: string };
}

/** Asks for something. Nothing changes in the shop. */
export function ask<T>(url: string | undefined, query: Record<string, string | string[]>): Promise<Answer<T>> {
  return request<T>(url && `${url}${url.includes('?') ? '&' : '?'}${formOf(query).toString()}`, { headers: { Accept: 'application/json' } });
}

/** Sends a form, also for questions that are too long for an address. */
export function send<T>({ formKey }: Pick<MountConfig, 'formKey'>, url: string | undefined, fields: Record<string, string | string[]>, signal?: AbortSignal): Promise<Answer<T>> {
  const body = formOf({ form_key: formKey, ...fields });
  return request<T>(url, { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body, signal });
}

/** Lists the way PHP reads them */
function formOf(fields: Record<string, string | string[]>): URLSearchParams {
  const form = new URLSearchParams();
  for (const [name, value] of Object.entries(fields)) {
    if (Array.isArray(value)) {
      value.forEach((v) => form.append(`${name}[]`, v));
    } else {
      form.set(name, value);
    }
  }
  return form;
}

async function request<T>(url: string | undefined, init: RequestInit): Promise<Answer<T>> {
  if (!url) {
    throw new Error(); // The page only offers what it has an address for
  }
  const response = await fetch(url, { credentials: 'same-origin', ...init });
  return { ok: response.ok, status: response.status, body: await response.json() };
}

/** For answers that are of no use after an error. Its text goes to messageOf(). */
export async function bodyOf<T>(answer: Promise<Answer<T>>): Promise<T> {
  const { ok, body } = await answer;
  if (!ok) {
    throw new Error(body.error ?? '');
  }
  return body;
}

/** How long to wait before asking again, in seconds. */
const PAUSES = [2, 10, 30];

/**
 * For what the editor asks on its own. Nobody sees that it failed, or could try
 * again: a busy shop would leave the page without names and values.
 */
export async function persist<T>(load: () => Promise<T>, isWanted: () => boolean): Promise<T> {
  for (const seconds of PAUSES) {
    try {
      return await load();
    } catch {
      await new Promise((done) => setTimeout(done, seconds * 1000));
    }
    if (!isWanted()) {
      throw new Error();
    }
  }
  return load();
}
