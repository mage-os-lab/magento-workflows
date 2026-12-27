/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 *
 * @vitest-environment jsdom
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { beforeEach, describe, expect, it } from 'vitest';

/** The search of the template gallery, a small script of module-workflows-admin-ui. */
const script = readFileSync(resolve(__dirname, '../../../module-workflows-admin-ui/view/adminhtml/web/js/template-gallery.js'), 'utf8');

const start = (typed: string): HTMLElement => {
  document.body.innerHTML = `
    <div><div class="wf-gallery__find"><input data-role="search">
      <select data-role="topic"><option value="">All</option><option>Sell more</option><option>Ship on time</option></select>
      <select data-role="start"><option value="">Any start</option><option value="schedule">Scheduled</option></select>
      <input type="checkbox" data-role="ready"></div>
      <button data-topic="" aria-pressed="true">All <span>3</span></button><button data-topic="Sell more" aria-pressed="false">Sell more <span>2</span></button><button data-topic="Ship on time" aria-pressed="false">Ship on time <span>1</span></button>
      <section data-topic="Sell more"><h2>Sell more</h2><ul><li data-start="schedule" data-ready="yes">Coupon for a birthday</li><li data-start="event" data-words="basket">Remind about a cart</li></ul></section>
      <section data-topic="Ship on time"><h2>Ship on time</h2><ul><li data-start="schedule" data-ready="yes">Late orders</li></ul></section>
      <span data-role="count" data-one="1 template" data-many="%1 templates"></span>
      <button data-role="clear" hidden>Clear</button>
      <p data-role="none" hidden><button data-role="reset">Show all</button></p></div>`;
  const element = document.body.firstElementChild as HTMLElement;
  (element.querySelector('input') as HTMLInputElement).value = typed;
  let init: (config: object, element: HTMLElement) => void = () => undefined;
  new Function('define', script)((_: string[], factory: () => typeof init) => {
    init = factory();
  });
  init({}, element);
  return element;
};
const shown = (element: HTMLElement): string[] =>
  [...element.querySelectorAll('section')].filter((s) => !s.hidden).flatMap((s) => [...s.querySelectorAll('li')].filter((li) => !li.hidden).map((li) => li.textContent ?? ''));

describe('search in the template gallery', () => {
  beforeEach(() => {
    document.body.innerHTML = '';
  });

  it('applies what was typed before the script was there', () => {
    expect(shown(start('coupon'))).toEqual(['Coupon for a birthday']);
    expect(shown(start(''))).toHaveLength(3);
  });

  it('combines words and topic, and says when nothing fits', () => {
    const element = start('');
    const input = element.querySelector('input') as HTMLInputElement;
    const none = element.querySelector('[data-role=none]') as HTMLElement;
    (element.querySelectorAll('button')[1] as HTMLElement).click();
    expect(shown(element)).toEqual(['Coupon for a birthday', 'Remind about a cart']);
    input.value = 'late';
    input.dispatchEvent(new Event('input'));
    expect(shown(element)).toEqual([]);
    expect(none.hidden).toBe(false);
  });

  it('knows other names, and finds words only by their start', () => {
    expect(shown(start('basket'))).toEqual(['Remind about a cart']);
    expect(shown(start('ate'))).toEqual([]);
  });

  it('counts what fits the words in each topic', () => {
    const counts = (typed: string): string[] => [...start(typed).querySelectorAll('button[data-topic]')].map((b) => b.textContent ?? '');
    expect(counts('')).toEqual(['All 3', 'Sell more 2', 'Ship on time 1']);
    expect(counts('cart')).toEqual(['All 1', 'Sell more 1', 'Ship on time 0']);
  });

  it('syncs the mobile topic selector, counts, start type and connection filter', () => {
    const element = start('');
    const topic = element.querySelector<HTMLSelectElement>('[data-role=topic]')!;
    const kind = element.querySelector<HTMLSelectElement>('[data-role=start]')!;
    const ready = element.querySelector<HTMLInputElement>('[data-role=ready]')!;
    const count = element.querySelector('[data-role=count]')!;
    expect(count.textContent).toBe('3 templates');
    ready.click();
    expect(shown(element)).toEqual(['Coupon for a birthday', 'Late orders']);
    ready.click();
    kind.value = 'schedule';
    kind.dispatchEvent(new Event('change'));
    expect(shown(element)).toEqual(['Coupon for a birthday', 'Late orders']);
    topic.value = 'Ship on time';
    topic.dispatchEvent(new Event('change'));
    expect(count.textContent).toBe('1 template');
    expect(shown(element)).toEqual(['Late orders']);
    expect(element.querySelector('button[aria-pressed=true]')?.textContent).toBe('Ship on time 1');
    element.querySelector<HTMLButtonElement>('button[data-topic="Sell more"]')!.click();
    expect(topic.value).toBe('Sell more');
    expect(shown(element)).toEqual(['Coupon for a birthday']);
    element.querySelector<HTMLButtonElement>('[data-role=clear]')!.click();
    expect(shown(element)).toHaveLength(3);
    expect(document.activeElement).toBe(element.querySelector('[data-role=search]'));
  });

  it('clears only search on Escape and restores all filters from an empty result', () => {
    const element = start('nonsense');
    const input = element.querySelector<HTMLInputElement>('[data-role=search]')!;
    element.querySelector<HTMLButtonElement>('button[data-topic="Sell more"]')!.click();
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(shown(element)).toHaveLength(2);
    input.value = 'late';
    input.dispatchEvent(new Event('input'));
    expect(shown(element)).toHaveLength(0);
    expect(element.querySelector('[data-role=count]')!.textContent).toBe('0 templates');
    element.querySelector<HTMLButtonElement>('[data-role=reset]')!.click();
    expect(shown(element)).toHaveLength(3);
    expect(document.activeElement).toBe(input);
  });

  it('normalizes accents and punctuation without matching inside words', () => {
    expect(shown(start('CÓUPON—birthday'))).toEqual(['Coupon for a birthday']);
    expect(shown(start('irth'))).toEqual([]);
  });
});
