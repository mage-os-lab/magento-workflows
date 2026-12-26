/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { ConfigField } from '../types';
import { isShown, withDefaults } from './issues';

type Settings = Record<string, unknown>;

const VALUE = /\{\{.*?\}\}|\{%.*?%\}/gs;

/**
 * Whoever switches from text to HTML, or back, goes on with what was written.
 * What the other field already has stays, it may be more than a plain text.
 */
export function carryText(form: ConfigField[], before: Settings, after: Settings): Settings {
  const shownIn = (settings: Settings) => (f: ConfigField): boolean => f.type === 'textarea' && f.depends !== undefined && isShown(f.depends, withDefaults(form, settings));
  const from = form.find((f) => shownIn(before)(f) && !shownIn(after)(f));
  const to = form.find((f) => shownIn(after)(f) && !shownIn(before)(f));
  const text = String(from ? (after[from.name] ?? '') : '');
  if (!from || !to || text.trim() === '' || String(after[to.name] ?? '').trim() !== '' || (from.content === 'html') === (to.content === 'html')) {
    return after;
  }
  const { [from.name]: written, ...rest } = after;
  const next = to.content === 'html' ? toHtml(text) : toText(text);
  // Markup that a plain text can't show waits for the way back
  return { ...rest, [to.name]: next, ...(to.content !== 'html' && toHtml(next) !== text ? { [from.name]: written } : {}) };
}

/** Paragraphs and line breaks as somebody typed them. Values stay as they are. */
export function toHtml(text: string): string {
  const escape = (plain: string): string => plain.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const values = text.match(VALUE) ?? [];
  const escaped = text.split(VALUE).map((part, i) => escape(part) + (values[i] ?? '')).join('');
  return escaped
    .trim()
    .split(/\n\s*\n/)
    // A table can't be part of a paragraph
    .map((paragraph) => (/^\{\{[^}]*\|\s*table\b[^}]*\}\}$/.test(paragraph.trim()) ? paragraph.trim() : `<p>${paragraph.split('\n').join('<br>')}</p>`))
    .join('\n');
}

export function toText(html: string): string {
  const decoded: Record<string, string> = { amp: '&', lt: '<', gt: '>', quot: '"', nbsp: ' ', '#39': "'" };
  return html
    .replace(/<(style|script)\b.*?<\/\1>|<!--.*?-->/gis, '')
    .replace(/\s*\n\s*/g, ' ')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<li\b[^>]*>/gi, '- ')
    .replace(/<\/(li|tr)>/gi, '\n')
    .replace(/<\/(p|div|h\d|ul|ol|table)>/gi, '\n\n')
    .replace(/(\}\}) *(?=<p>)/gi, '$1\n\n')
    .replace(/<[^>]*>/g, '')
    .replace(/&(#39|\w+);/g, (entity, name: string) => decoded[name] ?? entity)
    .replace(/ *\n */g, '\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}
