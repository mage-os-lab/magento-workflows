/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { messageOf } from '../src/flow/api';
import { ask, bodyOf, persist, send } from '../src/flow/http';
import { makeConfig } from './support';

function shop(answer: Response | Error): ReturnType<typeof vi.fn> {
  const fetch = vi.fn(async () => {
    if (answer instanceof Error) {
      throw answer;
    }
    return answer;
  });
  vi.stubGlobal('fetch', fetch);
  return fetch;
}
const json = (body: object, status = 200): Response => new Response(JSON.stringify(body), { status });

afterEach(() => vi.unstubAllGlobals());

describe('what the editor asks the shop', () => {
  it('sends the form key and lists, and says that it’s a script', async () => {
    const fetch = shop(json({ ok: true }));
    await send(makeConfig(), '/save', { name: 'Müller & Co', website_ids: ['1', '2'] });

    const [url, init] = fetch.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/save');
    expect(init).toMatchObject({ method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    expect([...(init.body as URLSearchParams)]).toEqual([['form_key', 'FKEY'], ['name', 'Müller & Co'], ['website_ids[]', '1'], ['website_ids[]', '2']]);
  });

  it('keeps what an address already asks for', async () => {
    const asked = async (url: string): Promise<unknown> => {
      const fetch = shop(json({}));
      await ask(url, { q: 'a&b' });
      return fetch.mock.calls[0][0];
    };
    expect(await asked('/suggest?list=tags')).toBe('/suggest?list=tags&q=a%26b');
    expect(await asked('/options')).toBe('/options?q=a%26b');
  });

  it.each([
    ['what the shop says', json({ error: 'The list is locked.' }, 422), 'The list is locked.'],
    ['a general text for an error without one', json({}, 500), 'That didn’t work. Please try again.'],
    ['a general text for a page instead of an answer', new Response('<html>Sign in</html>'), 'That didn’t work. Please try again.'],
    ['a general text without a connection', new TypeError('Failed to fetch'), 'That didn’t work. Please try again.'],
  ])('shows %s', async (_, answer, text) => {
    shop(answer);
    const error: unknown = await bodyOf(ask('/x', {})).then(() => null, (e: unknown) => e);
    expect(messageOf(error)).toBe(text);
  });

  it('has a text for something the page has no address for', async () => {
    const error: unknown = await ask(undefined, {}).then(() => null, (e: unknown) => e);
    expect(messageOf(error)).toBe('That didn’t work. Please try again.');
  });
});

describe('what the editor asks on its own', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());
  const busyFor = (times: number): ReturnType<typeof vi.fn> => {
    const load = vi.fn(async () => {
      if (load.mock.calls.length <= times) {
        throw new Error();
      }
      return 'names';
    });
    return load;
  };

  it('is asked again when the shop is busy', async () => {
    const load = busyFor(2);
    const answer = persist(load, () => true);
    await vi.advanceTimersByTimeAsync(12_000);
    expect(await answer).toBe('names');
    expect(load).toHaveBeenCalledTimes(3);
  });

  it('is not asked for ever', async () => {
    const load = busyFor(99);
    const answer = persist(load, () => true).then(() => 'names', () => 'gave up');
    await vi.runAllTimersAsync();
    expect(await answer).toBe('gave up');
    expect(load).toHaveBeenCalledTimes(4);
  });

  it('is not asked again when nobody needs it any more', async () => {
    const load = busyFor(1);
    const answer = persist(load, () => false).then(() => 'names', () => 'gave up');
    await vi.runAllTimersAsync();
    expect(await answer).toBe('gave up');
    expect(load).toHaveBeenCalledTimes(1);
  });
});
