/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { Locator, Page } from '@playwright/test';
import { mustBeReal } from './answers';

/**
 * The admin page without Magento: the real bundle, mounted like mount.phtml
 * does it, and stand-ins for the controllers that answer like the real ones.
 */

export const ORDER = 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\';
const total = {
  label: 'Grand Total',
  kind: 'money',
  help: 'With shipping, tax and discount.',
  input_type: 'numeric',
  value_element: 'text',
  operators: [
    { value: '==', label: 'is' },
    { value: '>=', label: 'is at least' },
  ],
  value_options: [],
};
const status = {
  label: 'Order Status',
  input_type: 'select',
  value_element: 'select',
  operators: [
    { value: '==', label: 'is' },
    { value: '()', label: 'is one of' },
  ],
  value_options: [{ value: 'pending', label: 'Pending' }, { value: 'processing', label: 'Processing' }, { value: 'complete', label: 'Complete' }],
};
const tags = {
  label: 'Tags',
  input_type: 'tags',
  value_element: 'text',
  operators: [
    { value: '()', label: 'contains any of' },
    { value: '!()', label: 'contains none of' },
  ],
  value_options: [],
};
const countries = ['Austria', 'Belgium', 'Denmark', 'France', 'Germany', 'Italy', 'Netherlands', 'Norway', 'Poland', 'Spain', 'Sweden', 'Switzerland'];
const country = { ...status, label: 'Shipping Country', value_options: countries.map((label) => ({ value: label.slice(0, 3).toUpperCase(), label })) };
const ANY = 'MageOS\\Workflows\\Model\\Rule\\Condition\\CompareValue';
const isEmpty = { value: 'empty', label: 'is empty' };
const date = {
  label: 'Order Date', input_type: 'date', value_element: 'date', value_options: [],
  operators: [{ value: '==', label: 'is' }, { value: '>', label: 'is after' }, { value: '<', label: 'is before' }],
};
const conditions: Record<string, unknown> = {
  [ANY]: {
    type: ANY, kind: 'trigger_data', label: 'Any other value', compares_variable: true, input_type: 'string', value_element: 'text',
    operators: [...total.operators, isEmpty], operators_by_kind: { country: [...status.operators, isEmpty] }, operators_without_value: ['empty'],
  },
  '': {
    type: `${ORDER}Combine`,
    kind: 'combine',
    label: 'Conditions',
    new_children: [{ label: 'Order Attribute', options: [{ value: `${ORDER}Attribute|grand_total`, label: 'Grand Total' }, { value: `${ORDER}Attribute|tags`, label: 'Tags' }, { value: `${ORDER}Attribute|status`, label: 'Order Status' }, { value: `${ORDER}Attribute|shipping_country`, label: 'Shipping Country' }, { value: `${ORDER}Attribute|created_at`, label: 'Order Date' }] }, { label: 'More conditions', options: [{ value: `${ORDER}Combine`, label: 'Group of conditions' }, { value: ANY, label: 'Any other value' }] }],
  },
  [`${ORDER}Attribute`]: { type: `${ORDER}Attribute`, kind: 'leaf', label: 'Order Attribute', new_children: [], attributes: { grand_total: total, tags, status, shipping_country: country, created_at: date } },
};

const variables = [
  { path: 'trigger.increment_id', label: 'Order number', group: 'Order', common: true, type: 'text', sample: '000000012' },
  { path: 'trigger.customer_email', label: 'Customer email', group: 'Order', common: true, type: 'text', sample: 'jane@example.com' },
  { path: 'trigger.shipping_country', label: 'Shipping country', group: 'Order', common: true, type: 'text', kind: 'country', sample: 'Germany', raw: 'GER' },
  {
    path: 'trigger.items', label: 'Ordered products', group: 'Order', common: true, type: 'list', sample: '2 × Bag (B-1)',
    columns: ['sku', 'name', 'qty', 'price', 'base_price'], column_labels: { sku: 'SKU', name: 'Name', qty: 'Quantity', price: 'Price', base_price: 'Base price' },
    usual_line: '[qty] × [name] ([sku])', usual_columns: 'name: Name, qty: Quantity',
  },
];

const action = (code: string, label: string, configForm: object[] = []): object => ({
  code, label, group: 'Sales', applicableEntities: ['sales_order'], configForm, outputFields: {},
});

export const config = {
  workflowId: null,
  executionId: null,
  knownSchemaVersion: 5,
  grants: { manage: true, dryRun: true, enable: true, run: true, secrets: true },
  endpoints: Object.fromEntries(
    [`suggest:order.add_tags/tags`, `suggest:${ORDER}Attribute/tags`, 'conditionMeta', 'variables', 'options', 'saveJson', 'apply', 'toggle', 'discardDraft', 'versions', 'version', 'restore', 'test', 'entitySearch', 'schedulePreview', 'list', 'edit', 'aiDraft', 'executionSteps', 'cancelOpen', 'retryNow', 'pauseAll', 'delete', 'runs', 'runNow', 'cancelRun', 'duplicate', 'import'].map((name) => [name, name.startsWith('suggest:') ? '/__suggest' : `/__${name}`]),
  ),
  formKey: 'test-form-key',
  shop: { locale: 'en-US', timezone: 'UTC', currency: 'USD', oneCurrency: true },
  approvalsAvailable: true,
  workflow: {
    id: 0, name: '', status: 0, entityType: '', triggerType: 'event', triggerRef: '', conditionsSerialized: null,
    loopGuardDepth: 1, websiteIds: [], fanOutRelation: '', fanOutCap: '', definition: { schema: 5, entry: null, steps: {} },
  },
  workflowOptions: { entityTypes: [{ value: 'sales_order', label: 'Order' }], websites: [{ value: '1', label: 'Main Website' }] },
  actions: { 'order.add_comment': { label: 'Add Order Comment', group: 'Sales' }, 'order.hold': { label: 'Hold Order', group: 'Sales' }, 'notify.webhook': { label: 'Send HTTP Request', group: 'Sales' }, 'order.add_tags': { label: 'Add Order Tags', group: 'Sales' } },
  actionsMeta: [
    action('order.add_comment', 'Add Order Comment', [{ name: 'comment', label: 'Comment', type: 'textarea', required: true }]),
    action('order.hold', 'Hold Order'),
    action('order.add_tags', 'Add Order Tags', [{ name: 'tags', label: 'Tags', type: 'tags', required: true }]),
    action('notify.webhook', 'Send HTTP Request', [
      { name: 'url', label: 'Address', type: 'text', required: true },
      { name: 'key', label: 'Key', type: 'secret', stores: 'name' },
    ]),
  ],
  triggers: [
    { event: 'sales.order.created', entity: 'sales_order', label: 'Order Created', group: 'Sales', available: true, description: 'A customer places an order.' },
    { event: 'sales.order.paid', entity: 'sales_order', label: 'Order Paid', group: 'Sales', available: true },
  ],
  secrets: [],
};

/** A step with a list of the shop where nothing fits yet. */
export const coupon = action('coupon.create', 'Create Coupon', [
  {
    name: 'rule', label: 'Cart price rule', type: 'select', required: true, options_search: { source: 'coupon_rules' }, help: 'Only rules with codes.',
    create: { label: 'Create a discount', endpoint: '/__createOption', fields: [{ name: 'amount', label: 'Discount', type: 'number', required: true, default: '10' }] },
  },
]);

export const comment = (text: string, next: string | null = null): object => ({ type: 'action', action: 'order.add_comment', config: { comment: text }, next });
/** Conditions as they are stored: [field, comparison, value], or a group of them. */
export const conditionsOf = (...list: unknown[][]): string => {
  const node = (entry: unknown[]): object => (Array.isArray(entry[0]) ? { type: `${ORDER}Combine`, aggregator: 'all', value: '1', conditions: (entry as unknown[][]).map(node) } : { type: `${ORDER}Attribute`, attribute: entry[0], operator: entry[1], value: entry[2] });
  return JSON.stringify(node(list));
};
export const hold = (next: string | null = null): object => ({ type: 'action', action: 'order.hold', config: {}, next });
export const check = (yes: string | null, no: string | null = null): object => ({ type: 'branch', conditions_serialized: null, on_true: yes, on_false: no });

export interface Posted {
  kind: string;
  fields: URLSearchParams;
}

export class EditorPage {
  readonly posted: Posted[] = [];
  /** Answers for the next saves, before the usual one. */
  readonly answers: Array<{ status: number; json: object }> = [];

  /** Requests that the shop doesn't answer, with the status it sends instead. */
  readonly failing = new Map<string, number>();

  /** Of the page before, above the editor */
  message = '';
  /** What else the preview of an email says. */
  email: { subject?: string; html?: string; testTo?: string; notes?: string[] } = {};
  /** What a search for records finds. */
  readonly records: Array<{ id: number; label: string; hint?: string; payload?: object }> = [{ id: 12, label: '#000000012 · Jane Doe' }];

  /** What the trigger adds to the values of the record. */
  readonly eventValues: object[] = [];

  /** The lists of the shop by their source. */
  readonly optionsOf: Record<string, Array<{ value: string; label: string }>> = {
    approval_roles: [{ value: 'Administrators', label: 'Administrators' }],
    approval_people: [{ value: 'david', label: 'David Test (david)' }],
  };

  /** Why a file can't be opened. */
  fileError = '';

  /** Former versions by number: the comment of their only step. */
  readonly versions: Record<number, string> = {};

  /** What somebody else saved while the page was open. */
  theirs: Record<string, object> = { s1: comment('') };

  /** Who turned it on or off. */
  readonly events: object[] = [];

  /** What a run has done when it's looked at, one after the other. The last one stays. */
  readonly runs: object[] = [];

  /** What a test finds, instead of the usual answer. */
  testResult: object | null = null;

  /** What the workflow left behind when it goes live or is turned off. */
  openRuns: { going: number; retrying: number; failed?: number; following?: number } = { going: 0, retrying: 0 };
  /** What the history says about drafts, see DraftRow. */
  formerDrafts: object[] = [];

  /** Answers of the AI, in order. Without one it never answers. */
  readonly drafts: Array<object | Promise<object>> = [];

  readonly page: Page;

  constructor(page: Page) {
    this.page = page;
  }

  /** @param changes parts of the mount config */
  async open(changes: object = {}): Promise<this> {
    const { page } = this;
    let enabled = String((changes as { workflow?: { status: number } }).workflow?.status ?? 0);
    let version = 1;
    await page.route('**/__*', async (route) => {
      const url = new URL(route.request().url());
      const kind = url.pathname.slice(3);
      if (route.request().method() === 'POST') {
        this.posted.push({ kind, fields: new URLSearchParams(route.request().postData() ?? '') });
      }
      const fields = this.posted[this.posted.length - 1]?.fields;
      enabled = kind === 'toggle' ? (fields?.get('enabled') ?? '0') : enabled;
      version += kind === 'apply' ? 1 : 0;
      const state = {
        ok: true,
        messages: [],
        workflow: { id: 7, name: '', status: Number(enabled), version, hasDraft: kind === 'saveJson', updatedAt: String(this.posted.length), updatedBy: 'jane' },
        ...(['apply', 'toggle'].includes(kind) ? { openRuns: this.openRuns } : {}),
      };
      const run = kind === 'executionSteps' && this.runs.length > 1 ? this.runs.shift() : this.runs[0];
      const known: Record<string, object> = {
        cancelOpen: { ok: true, cancelled: this.openRuns.going + this.openRuns.retrying },
        cancelRun: { ok: true },
        retryNow: { ok: true, started: this.openRuns.retrying + Number(this.openRuns.failed ?? 0), message: 'The runs are tried again now.' },
        pauseAll: { ok: true, paused: false, message: 'The workflows start again.' },
        import: this.fileError === '' ? { ok: true, workflow_id: 8, url: '/__list' } : { error: this.fileError },
        version: {
          name: 'Saved', entity_type: 'sales_order', trigger_type: 'event', trigger_ref: 'sales.order.created', conditions_serialized: null, website_ids: [],
          ...(url.searchParams.has('version')
            ? { definition: JSON.stringify({ schema: 5, entry: 's1', steps: { s1: comment(this.versions[Number(url.searchParams.get('version'))] ?? '') } }) }
            : { definition: JSON.stringify({ schema: 5, entry: 's1', steps: this.theirs }), workflow: { ...state.workflow, updatedAt: 'theirs', updatedBy: 'joe' } }),
        },
        versions: {
          versions: Object.keys(this.versions).map(Number).sort((a, b) => b - a).map((number, i) => ({ version: number, createdAt: `2026-12-24T1${number}:00:00Z`, author: 'joe', current: i === 0, live: i === 0 && enabled === '1', summary: `Summary ${number}` })),
          events: this.events,
          drafts: this.formerDrafts,
        },
        runNow: { ok: true, run: { id: 53, url: '/__list' } },
        executionSteps: run ?? { status: 'complete', waiting_for: null, conditions: [], steps: [{ step_key: 's1', status: 'complete', started_at: null, finished_at: null, edge_taken: null, error_summary: null }] },
        conditionMeta: { success: true, root: `${ORDER}Combine`, node: conditions[(url.searchParams.get('node_type') ?? '').replace(`${ORDER}Combine`, '')] },
        variables: { variables: [...variables, ...this.eventValues], entity_id: 12, recent: [{ id: 12, label: '#000000012 · Jane Doe' }] },
        schedulePreview: { valid: true, error: null, description: 'Every day at 09:00', next: ['2027-01-01 09:00'], timezone: 'UTC' },
        entitySearch: { items: this.records.filter((r) => r.label.toLowerCase().includes((url.searchParams.get('q') ?? '').toLowerCase())) },
        options: { options: this.optionsOf[url.searchParams.get('source') ?? ''] ?? [{ value: 'weight', label: 'Weight' }].filter((o) => o.value === url.searchParams.get('q')) },
        matchCount: { count: 1, more: false, message: null, warning: null },
        emailPreview: { to: 'jane@example.com', subject: 'Your order 000000012', html: '<h1>Hello Jane</h1><script>document.title = "no"</script>', ...this.email },
        emailTest: { ok: true, to: fields?.get('to') ?? 'admin@example.com' },
        myEmail: { email: 'admin@example.com' },
        createOption: { value: '7', label: '15% off' },
        suggest: { tags: ['Gift wrap', 'VIP', 'VIP 2027'].filter((tag) => tag.toLowerCase().includes((url.searchParams.get('q') ?? '').toLowerCase())) },
        test: this.testResult ?? { messages: [], matched: true, entity: null, truncated: false, steps: [{ step_key: 's1', type: 'action', status: 'would_run', would: 'Adds the comment “Order 000000012”', edge_taken: 'next' }] },
      };
      if (kind === 'aiDraft') {
        const draft = this.drafts.shift();
        return draft ? route.fulfill({ json: await draft }) : undefined;
      }
      if (['delete', 'duplicate', 'list', 'runs'].includes(kind)) {
        return route.fulfill({ contentType: 'text/html', body: '<title>Workflows</title>' });
      }
      const planned = kind === 'saveJson' ? this.answers.shift() : undefined;
      const failure = this.failing.get(kind) ?? (kind === 'import' && this.fileError !== '' ? 400 : undefined);
      await route.fulfill({ status: failure ?? planned?.status ?? 200, json: failure ? (kind === 'import' ? known.import : {}) : (planned?.json ?? known[kind] ?? state) });
    });
    mustBeReal('config', { ...config, ...changes });
    page.on('response', async (response) => {
      const kind = /\/__(\w+)/.exec(response.url())?.[1];
      if (kind && response.headers()['content-type']?.includes('json')) {
        mustBeReal(response.ok() ? kind : 'refused', await response.json().catch(() => null));
      }
    });
    await page.route('**/admin-page', (route) => {
      const attribute = JSON.stringify({ ...config, ...changes }).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
      return route.fulfill({
        contentType: 'text/html',
        // As strict as Magento gets, and stricter about scripts: only files of the shop
        headers: { 'content-security-policy': "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:" },
        body: `<!doctype html><meta charset="utf-8"><title>Admin</title><link rel="stylesheet" href="/view/adminhtml/web/js/dist/canvas.css">${this.message === '' ? '' : `<div id="messages"><div class="message">${this.message}</div></div><div class="page-content"></div>`}<div data-role="mageos-workflows-canvas" data-config="${attribute}"></div><script src="/view/adminhtml/web/js/dist/canvas.js"></script>`,
      });
    });
    await page.goto('/admin-page');
    return this;
  }

  async startWith(trigger: string): Promise<void> {
    await this.page.getByRole('button', { name: trigger }).click();
  }

  /** Add a step with the menu of the n-th "+". */
  async add(query: string, place = 0): Promise<void> {
    await this.page.getByRole('button', { name: /^Add (a step here|the first step)$/ }).nth(place).click();
    await this.page.getByRole('combobox', { name: 'Add a step' }).fill(query);
    await this.page.keyboard.press('Enter');
  }

  /** Open a saved workflow. See comment(), hold() and check(). */
  async openSteps(steps: Record<string, object>, entry = 's1', changes: object = {}, rest: object = {}): Promise<this> {
    return this.open({
      ...rest,
      workflow: { ...config.workflow, id: 7, name: 'Saved', entityType: 'sales_order', triggerRef: 'sales.order.created', definition: { schema: 5, entry, steps }, ...changes },
    });
  }

  /** "s1>s2" for every connection of the last save, the start as "^". */
  async lines(): Promise<string[]> {
    const { entry, steps } = await this.saved();
    const targets = (step: Record<string, unknown>): Array<[string, unknown]> =>
      ['next', 'body', 'on_true', 'on_false', 'default'].map((name): [string, unknown] => [name, step[name]]).concat((step.cases as Array<{ key: string; next: unknown }> | undefined)?.map((c): [string, unknown] => [c.key, c.next]) ?? []);
    return [`^>${entry}`, ...Object.entries(steps).flatMap(([id, step]) => targets(step).flatMap(([name, target]) => (typeof target === 'string' ? [`${id}${name === 'next' ? '' : `.${name}`}>${target}`] : [])))];
  }

  card(text: string): Locator {
    return this.page.locator('.wfe-card', { hasText: text });
  }

  titles(): Promise<string[]> {
    return this.page.locator('.wfe-card__title').allInnerTexts();
  }

  /** Slow enough for every pointer event to arrive, like a hand does it. */
  async drag(from: Locator, to: Locator): Promise<void> {
    const a = await from.boundingBox();
    const b = await to.boundingBox();
    if (!a || !b) {
      throw new Error('Nothing to drag');
    }
    const { mouse } = this.page;
    await mouse.move(a.x + a.width / 2, a.y + a.height / 2);
    await mouse.down();
    await mouse.move(a.x + a.width / 2 + 12, a.y + a.height / 2 + 12, { steps: 3 });
    await mouse.move(b.x + b.width / 2, b.y + b.height / 2, { steps: 10 });
    await mouse.up();
  }

  /** Drag without letting go. */
  async dragTo(from: Locator, to: { x: number; y: number }): Promise<void> {
    const box = await from.boundingBox();
    if (!box) {
      throw new Error('Nothing to drag');
    }
    const [x, y] = [box.x + box.width / 2, box.y + box.height / 2];
    await this.page.mouse.move(x, y);
    await this.page.mouse.down();
    await this.page.mouse.move(x + 12, y + 12, { steps: 3 });
    await this.page.mouse.move(to.x, to.y, { steps: 10 });
  }

  /** The definition of the last save, once everything is saved. */
  async saved(): Promise<{ entry: string; steps: Record<string, Record<string, unknown>>; ui: Record<string, unknown> }> {
    await this.page.waitForTimeout(1300);
    await this.page.getByRole('status').filter({ hasText: /^Saved/ }).waitFor();
    const last = [...this.posted].reverse().find((p) => p.kind === 'saveJson');
    return JSON.parse(last?.fields.get('definition') ?? '{}');
  }
}
