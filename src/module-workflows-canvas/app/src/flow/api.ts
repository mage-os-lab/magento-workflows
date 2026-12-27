/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { t } from '../i18n';
import type { ConfigFieldOption, Definition, MountConfig, ValidationMessage, WorkflowMeta } from '../types';
import type { RunPath } from '../overlay';
import { definitionOf, type Doc } from './doc';
import { docOf } from './files';
import { ask, bodyOf, send } from './http';
import type { RecentRecord } from './variables';

/** The editor's calls to the admin. Every one is a JSON controller. */

/** When there is nothing better to say. */
export const sorry = (): string => t('That didn’t work. Please try again.');

/** What the server said, or a text of our own: what the browser says about a lost connection helps nobody. */
export function messageOf(error: unknown, otherwise: string = sorry()): string {
  return (error instanceof Error && !(error instanceof TypeError || error instanceof SyntaxError) && error.message) || otherwise;
}

/** Entries of a list of the shop or of a connected service that match a text. */
export async function fetchOptions(config: MountConfig, source: string, query: string): Promise<ConfigFieldOption[]> {
  return (await bodyOf(ask<{ options?: ConfigFieldOption[] }>(config.endpoints.options, { source, q: query }))).options ?? [];
}

/** Creates what a search field doesn't have yet, see ConfigField.create. */
export async function createOption(config: MountConfig, endpoint: string, settings: Record<string, unknown>): Promise<ConfigFieldOption> {
  const fields = Object.fromEntries(Object.entries(settings).map(([name, value]) => [name, String(value ?? '')]));
  return bodyOf(send<ConfigFieldOption>(config, endpoint, fields));
}

/**
 * Where suggestions for a list of texts come from. Packages add these addresses
 * with an EditorConfigProviderInterface.
 *
 * @param place code of an action or a search, or the class of a condition
 */
export function suggestUrl(config: MountConfig, place: string, field: string): string | undefined {
  return config.endpoints[`suggest:${place}/${field}`];
}

/** Nice to have: without an answer people still type what they want. */
export async function fetchSuggestions(url: string, query: string): Promise<string[]> {
  try {
    const { tags } = (await ask<{ tags?: unknown }>(url, { q: query })).body;
    return Array.isArray(tags) ? tags.map(String) : [];
  } catch {
    return [];
  }
}

export interface EmailPreview {
  to: string;
  subject: string;
  html: string;
  /** What is only an example, such as a code that doesn't exist yet. */
  notes?: string[];
  /** Where a test goes unless somebody changes it. Shops with an older engine don't say. */
  testTo?: string;
}

export interface SavedState {
  id: number;
  name: string;
  status: number;
  version: number;
  hasDraft: boolean;
  updatedAt: string | null;
  updatedBy: string | null;
}

/** Null for a workflow that was never saved. */
export function savedState(workflow: WorkflowMeta): SavedState | null {
  return workflow.id === 0
    ? null
    : {
        id: workflow.id,
        name: workflow.name,
        status: workflow.status,
        version: workflow.version ?? 0,
        hasDraft: workflow.hasDraft ?? false,
        updatedAt: workflow.updatedAt ?? null,
        updatedBy: workflow.updatedBy ?? null,
      };
}

export interface SaveAnswer {
  ok: boolean;
  /** HTTP: 401 is "signed out". */
  status?: number;
  workflow?: SavedState;
  messages: ValidationMessage[];
  conflict?: { updatedAt: string | null; updatedBy: string | null };
  error?: string;
  openRuns?: OpenRuns;
  /** How many runs were stopped. */
  cancelled?: number;
  /** What happened, in words. */
  message?: string;
}

/** Runs that already started. "retrying" wait for their next attempt after an error, "going" are all others. */
export interface OpenRuns {
  going: number;
  retrying: number;
  /** Part of going. These waits check published changes on resume. */
  following?: number;
  /** Gave up in the last days */
  failed?: number;
}

export interface VersionRow {
  version: number;
  createdAt: string | null;
  author: string | null;
  /** The one that runs, or would run while the workflow is off. */
  current: boolean;
  live: boolean;
  /** What it changed: "Send HTTP Request: Address" */
  summary: string;
  /** The same with old and new values, as far as the shop knows them */
  changes?: Array<{ step: string; values?: Array<{ field: string; from: string; to: string }> }>;
  /** The version it repeats, because somebody went back */
  sameAs?: number | null;
}

/** What somebody left before another one, or the same person later, went on. */
export interface DraftRow {
  id: number;
  createdAt: string;
  author: string | null;
  summary: string;
}

export interface WorkflowEvent {
  type: string;
  at: string;
  author: string | null;
}

/** A stored version, in the field names the save controller uses. */
export interface VersionFields {
  name: string;
  entity_type: string;
  trigger_type: string;
  trigger_ref: string;
  conditions_serialized: string | null;
  definition: Definition | string;
  /** Not in files: every shop has its own. */
  website_ids?: number[];
}

/** What one condition expected and found. */
export interface Check {
  /** "1.0" is the first condition inside the second one. */
  path: string;
  label: string;
  operator: string;
  expected: string;
  actual: string | null;
  matched: boolean;
  /** False in runs for conditions that no longer mattered, because an earlier one decided. */
  checked?: boolean;
  /** It doesn't fit, but in its group another one was enough. */
  group_matched?: boolean;
}

export interface TestStep {
  step_key: string;
  type: string;
  status: string;
  would: string | null;
  notes?: string[];
  edge_taken: string | null;
  input?: Record<string, unknown>;
  output?: Record<string, unknown>;
  /** Settings and results in words, by name. */
  details?: { input: Record<string, string>; output: Record<string, string> };
  iteration?: number | null;
  parent_iteration?: number | null;
  /** Its check looked at the data from before a step that changes the record. */
  stale?: boolean;
}

export interface TestCases {
  labels: Record<string, string>;
  match: Record<string, string>;
  miss: Record<string, string>;
}

export interface SavedTest {
  id: number;
  name: string;
  record: RecentRecord;
  values: Record<string, string>;
  cases: TestCases | null;
}

export type Recording = { state: 'waiting'; id?: string; seconds?: number } | { state: 'stopped' }
  | { state: 'ready'; record: RecentRecord; values: Record<string, string> };

export type LibraryItem = SavedTest | { id: number };

export interface TestResult {
  /** An older server only sends the steps, see verdictOf(). */
  result?: 'runs' | 'nothing' | 'problem';
  /** "It would put the order on hold and send 1 email." */
  headline?: string;
  messages: ValidationMessage[];
  matched: boolean;
  /** The conditions of the start. */
  conditions?: Check[];
  entity: RecentRecord | null;
  steps: TestStep[];
  truncated: boolean;
}

export interface RunStart {
  id: number;
  /** The page with every detail. */
  url: string;
}

/** A workflow made from a description. Nothing of it is stored yet. */
export interface DraftAnswer {
  workflow: VersionFields;
  triggerSuggestion?: Doc['triggerSuggestion'];
  /** Background on the initial suggestion. Local field checks handle the actual choices. */
  setupNotes?: string[];
  summary: string;
  /** What the merchant still has to choose. */
  openPoints: string[];
}

function expected(saved: SavedState | null): Record<string, string> {
  return saved === null ? {} : { ...(saved.updatedAt ? { expected_updated_at: saved.updatedAt } : {}), expected_version: String(saved.version) };
}

/** The record of a test, with what an event says about it. */
function recordFields(id: number, payload?: Record<string, unknown> | null): Record<string, string> {
  return { entity_id: String(id), ...(Object.keys(payload ?? {}).length > 0 ? { payload: JSON.stringify(payload) } : {}) };
}

export class Api {
  constructor(private readonly config: MountConfig) {}

  /** Tells the drafts of one open editor from those of the next one. */
  private readonly session = `${Date.now().toString(36)}${Math.random().toString(36).slice(2)}`;

  /** Where a new workflow comes from, for the first save. */
  template: { code: string; version: string; parameters: Record<string, unknown> } | null = null;

  save(doc: Doc, saved: SavedState | null): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.saveJson, {
      ...this.fieldsOf(doc, saved?.id ?? 0),
      ...expected(saved),
      session: this.session,
      ...(this.template && !saved?.id ? { template: JSON.stringify(this.template) } : {}),
    });
  }

  /** @param saved what the person has seen: somebody else's changes don't go live by accident */
  apply(id: number, saved: SavedState | null): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.apply, { workflow_id: String(id), ...expected(saved) });
  }

  toggle(id: number, enabled: boolean, saved: SavedState | null = null): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.toggle, { workflow_id: String(id), enabled: enabled ? '1' : '0', ...expected(saved) });
  }

  pauseAll(paused: boolean): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.pauseAll, { paused: paused ? '1' : '0' });
  }

  /** Runs that wait after an error go on right now, with the live version. Those that failed lately only on request. */
  retryNow(id: number, withFailed: boolean): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.retryNow, { workflow_id: String(id), ...(withFailed ? { failed: '1' } : {}) });
  }

  /** Makes a workflow from the text of a file. */
  async importFile(text: string): Promise<{ url?: string; error?: string }> {
    return (await send<{ url?: string }>(this.config, this.config.endpoints.import, { workflow: text })).body;
  }

  /** Leaves the page for the copy. */
  duplicate(id: number): void {
    this.leave(this.config.endpoints.duplicate, { workflow_id: String(id) });
  }

  /** Leaves the page for the list of workflows. */
  remove(id: number): void {
    this.leave(this.config.endpoints.delete, { workflow_id: String(id) });
  }

  /**
   * Stops every run of the workflow that hasn't ended yet.
   *
   * @param before only those with an older version
   */
  cancelOpen(id: number, before?: number): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.cancelOpen, { workflow_id: String(id), ...(before === undefined ? {} : { before_version: String(before) }) });
  }

  /** @param record null for a workflow that needs none */
  async startRun(id: number, record: RecentRecord | null): Promise<{ run?: RunStart; error?: string }> {
    const chosen = record === null ? {} : { entity_id: String(record.id), ...(record.payload ? { payload: JSON.stringify(record.payload), q: record.query ?? '' } : {}) };
    return (await send<{ run?: RunStart }>(this.config, this.config.endpoints.runNow, { workflow_id: String(id), ...chosen })).body;
  }

  cancelRun(id: number): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.cancelRun, { execution_id: String(id) });
  }

  run(id: number): Promise<RunPath> {
    return bodyOf(ask(this.config.endpoints.executionSteps, { execution_id: String(id) }));
  }

  discardDraft(id: number, saved: SavedState | null): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.discardDraft, { workflow_id: String(id), ...expected(saved) });
  }

  /** Makes a former draft the draft again. What is there now stays in the list. */
  restoreDraft(id: number, draft: number): Promise<SaveAnswer> {
    return this.post(this.config.endpoints.restore, { workflow_id: String(id), draft_id: String(draft), force: '1' });
  }

  versions(id: number): Promise<{ versions: VersionRow[]; events?: WorkflowEvent[]; drafts?: DraftRow[] }> {
    return bodyOf(ask(this.config.endpoints.versions, { workflow_id: String(id) }));
  }

  /** What is stored right now, with changes that aren't live. */
  async current(id: number): Promise<{ doc: Doc; state: SavedState }> {
    const { workflow, ...fields } = await bodyOf(ask<VersionFields & { workflow: SavedState }>(this.config.endpoints.version, { workflow_id: String(id) }));
    return { doc: docOf(fields, this.config), state: workflow };
  }

  version(id: number, version: number): Promise<VersionFields> {
    return bodyOf(ask(this.config.endpoints.version, { workflow_id: String(id), version: String(version) }));
  }

  /** What the example is, if this event cannot be tested with a live record. */
  testExample({ meta }: Doc): string | undefined {
    return meta.triggerType === 'event'
      ? this.config.triggers.find((trigger) => trigger.event === meta.triggerRef)?.exampleOnly
      : undefined;
  }

  canRecord({ meta }: Doc): boolean {
    return Boolean(this.config.endpoints.recordEvent && meta.triggerType === 'event' && this.config.grants.recordEvents?.includes(meta.triggerRef));
  }

  recordEvent({ meta }: Doc, workflowId: number, operation: 'start' | 'check' | 'cancel', id = ''): Promise<Recording> {
    return bodyOf(send<Recording>(this.config, this.config.endpoints.recordEvent, {
      workflow_id: String(workflowId), operation, recording_id: id,
      entity_type: meta.entityType, trigger_ref: meta.triggerRef,
      websites: [...meta.websiteIds].sort((a, b) => a - b).join(','),
    }));
  }

  hasTestLibrary(): boolean {
    return Boolean(this.config.endpoints.savedTests);
  }

  savedTests(doc: Doc, workflowId: number, operation: 'list' | 'save' | 'delete', id = 0, input?: { name: string; record: number; values: Record<string, string>; cases: TestCases | null }): Promise<{ id: number; items: LibraryItem[] }> {
    return bodyOf(send<{ id: number; items: LibraryItem[] }>(this.config, this.config.endpoints.savedTests, {
      workflow_id: String(workflowId), operation, test_id: String(id),
      entity_type: doc.meta.entityType, trigger_type: doc.meta.triggerType, trigger_ref: doc.meta.triggerRef,
      ...(input ? { input: JSON.stringify(input) } : {}),
    }));
  }

  testAssistant(): string | undefined {
    return this.config.endpoints.testCases ? this.config.notices?.testAssistant : undefined;
  }

  /** Send just one condition to the shop, without the selected record, other steps or their settings. */
  testCases(entity: string, conditions: string, signal: AbortSignal): Promise<TestCases> {
    return bodyOf(send<TestCases>(this.config, this.config.endpoints.testCases, {
      entity_type: entity, conditions_serialized: conditions,
    }, signal));
  }

  /** Records the trigger can start with, the newest ones without a query. */
  async search({ entityType, triggerRef, triggerType }: Doc['meta'], query: string): Promise<RecentRecord[]> {
    return (await bodyOf(ask<{ items: RecentRecord[] }>(this.config.endpoints.entitySearch, { entity_type: entityType, trigger_ref: triggerType === 'event' ? triggerRef : '', q: query }))).items;
  }

  /** The newest records for a test, the first one the workflow runs for in front. */
  async newest(doc: Doc): Promise<RecentRecord[]> {
    return (await bodyOf(send<{ items: RecentRecord[] }>(this.config, this.config.endpoints.entitySearch, this.fieldsOf(doc, 0)))).items;
  }

  async test(doc: Doc, entityId: number, payload: Record<string, unknown>): Promise<TestResult> {
    return bodyOf(send<TestResult>(this.config, this.config.endpoints.test, { ...this.fieldsOf(doc, 0), ...recordFields(entityId, payload) }));
  }

  /** What an email step sends, filled with a record like in a test. */
  async emailPreview(doc: Doc, step: string, record: RecentRecord | null): Promise<EmailPreview> {
    return this.email<EmailPreview>(this.config.endpoints.emailPreview, doc, step, record);
  }

  /** @param to undefined = the person who is signed in
   *  @return the address it went to */
  async emailTest(doc: Doc, step: string, record: RecentRecord | null, to?: string): Promise<string> {
    return (await this.email<{ to: string }>(this.config.endpoints.emailTest, doc, step, record, to === undefined ? {} : { to })).to;
  }

  private async email<T>(url: string | undefined, doc: Doc, step: string, record: RecentRecord | null, more: Record<string, string> = {}): Promise<T> {
    return bodyOf(send<T>(this.config, url, { ...this.fieldsOf(doc, 0), step_key: step, ...recordFields(record?.id ?? 0, record?.payload), ...more }));
  }

  /** @param current the workflow to change, or null for a new one */
  async draft(prompt: string, current: Doc | null, signal?: AbortSignal): Promise<DraftAnswer> {
    const { ok, body } = await send<{
      ok?: boolean; workflow?: VersionFields; summary?: string; open_points?: string[]; setup_notes?: string[];
      trigger_suggestion?: Doc['triggerSuggestion'];
    }>(
      this.config,
      this.config.endpoints.aiDraft,
      { prompt, ...(current ? { current: JSON.stringify(this.fieldsOf(current, 0)) } : {}) },
      signal,
    );
    if (!ok || body.ok === false || !body.workflow) {
      throw new Error(body.error ?? '');
    }
    return {
      workflow: body.workflow, summary: body.summary ?? '', openPoints: body.open_points ?? [],
      setupNotes: body.setup_notes, triggerSuggestion: body.trigger_suggestion,
    };
  }

  /** @param websites whose time zone counts */
  schedule(triggerRef: string, websites: number[]): Promise<{ valid: boolean; error: string | null; description: string; next: string[]; timezone: string; recordTypes?: string[] }> {
    return bodyOf(ask(this.config.endpoints.schedulePreview, { trigger_ref: triggerRef, website_ids: websites.map(String) }));
  }

  private fieldsOf(doc: Doc, id: number): Record<string, string | string[]> {
    const workflow = this.config.workflow;
    return {
      ...(id > 0 ? { workflow_id: String(id) } : {}),
      name: doc.meta.name,
      entity_type: doc.meta.entityType,
      trigger_type: doc.meta.triggerType,
      trigger_ref: doc.meta.triggerRef,
      website_ids: doc.meta.websiteIds.map(String),
      conditions_serialized: doc.conditions ?? '',
      definition: JSON.stringify(definitionOf(doc)),
      loop_guard_depth: String(workflow?.loopGuardDepth ?? 1),
      fan_out_relation: workflow?.fanOutRelation ?? '',
      fan_out_cap: workflow?.fanOutCap ?? '',
    };
  }

  /** For controllers that answer with a page. */
  private leave(url: string | undefined, fields: Record<string, string>): void {
    const form = document.createElement('form');
    form.method = 'post';
    form.action = url ?? '';
    for (const [name, value] of Object.entries({ form_key: this.config.formKey, ...fields })) {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      input.value = value;
      form.append(input);
    }
    document.body.append(form);
    form.submit();
  }

  private async post(url: string | undefined, fields: Record<string, string | string[]>): Promise<SaveAnswer> {
    const { ok, status, body } = await send<Partial<SaveAnswer>>(this.config, url, fields);
    return { ...body, status, ok: ok && body.ok !== false, messages: body.messages ?? [] };
  }
}
