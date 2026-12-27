/**
 * The canvas is a reader/writer of the workflow definition JSON — the only
 * contract between it and the engine. These types mirror the PHP
 * MageOS\Workflows\Model\Definition\Definition shape (docs/04-definition-format).
 *
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import type { NumberStyle } from './numbers';

export type StepType =
  | 'action'
  | 'delay'
  | 'branch'
  | 'wait'
  | 'switch'
  | 'foreach'
  | 'approval'
  | 'stop';

export interface SwitchCase {
  key: string;
  /** What somebody called the path, where its key can't say it */
  label?: string | null;
  conditions_serialized?: string | null;
  next?: string | null;
  [k: string]: unknown;
}

/** A detail an approval asks for, see Definition::assertApprovalStep(). */
export interface ApprovalPayloadField {
  key: string;
  label: string;
  type: 'string' | 'number' | 'boolean';
  required?: boolean;
  [k: string]: unknown;
}

/**
 * A step node as stored in the definition. Deliberately permissive ([k]:
 * unknown) so the mapping layer round-trips every declared field losslessly —
 * NOT a general unknown-field escape hatch on save (the server strips anything
 * the schema does not declare; see toDefinition).
 */
export interface StepNode {
  type: StepType;
  action?: string;
  config?: Record<string, unknown>;
  conditions_serialized?: string | null;
  revalidate_entity?: boolean;
  cases?: SwitchCase[];
  /** foreach: path of the list, e.g. "trigger.items" */
  list?: string;
  /** foreach: first step that runs for each item */
  body?: string | null;
  next?: string | null;
  on_true?: string | null;
  on_false?: string | null;
  on_event?: string | null;
  on_timeout?: string | null;
  on_approved?: string | null;
  on_rejected?: string | null;
  default?: string | null;
  [k: string]: unknown;
}

/**
 * The optional, non-semantic block for the editor. Preserved verbatim by the
 * engine. `nodes` has the own names and remarks of steps, `canvas` the notes.
 */
export interface UiBlock {
  nodes?: Record<string, UiNode>;
  canvas?: Record<string, unknown>;
  [k: string]: unknown;
}

export interface UiNode {
  title?: string;
  note?: string;
  [k: string]: unknown;
}

export interface Definition {
  schema: number;
  entry: string | null;
  steps: Record<string, StepNode>;
  /** Own values for the settings of the start: {"hours": 3} */
  trigger_config?: Record<string, unknown>;
  ui?: UiBlock;
}

/** Edge name -> target step key (or null). Mirrors Definition::getStepEdges. */
export type EdgeMap = Record<string, string | null>;

export interface GraphNode {
  id: string;
  data: {
    step: StepNode;
    /** true when an action code is no longer registered (degraded install). */
    degraded: boolean;
  };
}

export interface GraphEdge {
  id: string;
  source: string;
  target: string;
  /** Edge name from the edge model, e.g. on_true, case:high, on_timeout. */
  sourceHandle: string;
}

export interface Graph {
  nodes: GraphNode[];
  edges: GraphEdge[];
  schema: number;
  /** true when schema > known: the viewer/editor must not mutate + save. */
  readOnly: boolean;
  entry: string | null;
}

export interface ConfigFieldOption {
  value: string;
  label: string;
  /** What a step is called that has chosen it: "Disable Product" */
  step_title?: string;
}

export interface OptionsSearch {
  source: string;
  /** Minimum chars before a live search fires; 0 = resolve the whole list. */
  min_chars?: number;
}

/**
 * A setting of an action, see ActionMetadataInterface::getConfigForm(). `options`
 * is a short list, `options_search` one that is asked for while typing.
 */
export interface AnalyticsFields {
  datasets: string[];
  measures: string[];
  aliases: Record<string, string>;
  groups: string[];
  filters: string[];
  dated: boolean;
}

export interface ConfigField {
  analytics?: AnalyticsFields;
  name: string;
  label: string;
  type: string;
  required?: boolean;
  notice?: string;
  default?: unknown;
  /** Another default when one of these settings has a value: name -> default */
  default_if_set?: Record<string, unknown>;
  options?: ConfigFieldOption[];
  options_search?: OptionsSearch;
  /** Service account picker. Entries without an ID are advice, never saved options. */
  connection?: string;
  help?: string;
  placeholder?: string;
  /** Show the field only when another one has one of these values. */
  depends?: Record<string, string | string[]>;
  /** type "conditions": record type the conditions are about */
  entity?: string;
  /** type "variable": what may be picked */
  accepts?: 'list' | 'text';
  /** type "number" */
  min?: number;
  max?: number;
  step?: number;
  /** "money" or "number": what a text field takes */
  kind?: string;
  /** "emails": one address or several */
  format?: string;
  /** Few people need it */
  advanced?: boolean;
  /** Can stay empty when the workflow runs for this kind of record, or else this is what to say */
  record?: string;
  without_record?: string;
  /** What a step is called when this is filled in: "Set Stock to %1" */
  step_title?: string;
  /** "message" for a line people read; or more than a text: "json", "html", "expression", "lines", "conditions" */
  content?: string;
  /** One input per column of the table that another setting names */
  columns?: { source: string; of: string };
  /** type "secret": keep the name instead of the placeholder for the value */
  stores?: 'name';
  /** Stored passwords and keys may be used in it */
  secrets?: boolean;
  /** With options_search: create what is missing. The endpoint answers with the new option. */
  create?: { label: string; endpoint: string; fields: ConfigField[] };
  [k: string]: unknown;
}

/** How the shop writes dates and prices. */
export interface ShopFormat {
  locale: string;
  timezone: string;
  currency: string;
  /** Whether all store views use this currency, and no other */
  oneCurrency?: boolean;
}

/** An action with its form, see Mount::actionsMeta(). */
export interface PaletteAction {
  code: string;
  label: string;
  group: string;
  applicableEntities: string[];
  configForm: ConfigField[];
  /** This action can describe its prerequisites when the step is opened. */
  checkSetup?: boolean;
  /** One sentence that says what the action does. */
  description?: string | null;
  /** Values later steps can use: name -> label. */
  outputFields?: Record<string, string>;
  /** Fields of one entry of the "items" result, for "Get data" steps. */
  itemFields?: Record<string, string>;
}

/** What can start a workflow, see Mount::triggers(). */
export interface TriggerMeta {
  event: string;
  entity: string;
  label: string;
  group: string | null;
  description?: string | null;
  /** false = no installed module sends this event */
  available?: boolean;
  /** This event can only be previewed with example data. No live record exists to select. */
  exampleOnly?: string;
  /** What a setting of the shop decides, such as when a cart counts as abandoned. */
  note?: { text: string; url?: string | null; label?: string | null } | null;
  /** What each workflow decides for itself. The placeholder is the setting of the shop. */
  fields?: ConfigField[];
  /** The same on the card: "Cart left for {hours} hours", and for 1 */
  summary?: string;
  summaryOne?: string;
}

/** What the server found in a workflow. */
export interface ValidationMessage {
  /** A warning is maybe on purpose, so it doesn't keep the workflow from going live */
  severity: 'error' | 'warning' | string;
  code: string;
  message: string;
  step_key: string | null;
  edge: string | null;
  /** The setting it is about. */
  field?: string | null;
}

/** Everything about a workflow except what is only in Doc, see Mount and Api.fieldsOf(). */
export interface WorkflowMeta {
  id: number;
  name: string;
  status: number;
  entityType: string;
  triggerType: string;
  triggerRef: string;
  conditionsSerialized: string | null;
  loopGuardDepth: number;
  websiteIds: number[];
  fanOutRelation: string;
  fanOutCap: string;
  definition: Definition | null;
  version?: number;
  /** true = there are changes that aren't live yet */
  hasDraft?: boolean;
  updatedAt?: string | null;
  updatedBy?: string | null;
  /** How events are collected before a run. Only the API can set it. */
  aggregation?: Record<string, unknown> | null;
  /** Runs that aren't over. */
  openRuns?: { going: number; retrying: number; failed?: number; following?: number };
}

/** Kinds of records and websites of the shop. */
export interface WorkflowOptions {
  entityTypes: ConfigFieldOption[];
  websites: ConfigFieldOption[];
}

/** What somebody has to set up before a template can run, and where. */
export interface Need {
  text: string;
  url?: string;
}

/** A template that was picked but not used yet. */
export interface TemplateSetup {
  code: string;
  version: string;
  title: string;
  description: string;
  questions: ConfigField[];
  needs?: Need[];
  /** Stored fields with %param.name% where the answers go. */
  workflow: Record<string, unknown>;
}

/** What Mount.php puts on the page. */
export interface MountConfig {
  workflowId: number | null;
  executionId: number | null;
  knownSchemaVersion: number;
  /** secrets: may use stored passwords and keys */
  grants: { manage: boolean; dryRun: boolean; recordEvents?: string[]; enable?: boolean; run?: boolean; secrets?: boolean };
  endpoints: {
    executionSteps: string;
    /** Entries of a list that match a text */
    options: string;
    /** What one kind of condition can check */
    conditionMeta: string;
    /** Values a step can use, with names and samples */
    variables?: string;
    saveJson?: string;
    apply?: string;
    toggle?: string;
    discardDraft?: string;
    versions?: string;
    /** Takes a former draft or version as the draft */
    restore?: string;
    /** An email step as it will arrive, and sent to whoever is signed in */
    emailPreview?: string;
    emailTest?: string;
    myEmail?: string;
    version?: string;
    test?: string;
    entitySearch?: string;
    schedulePreview?: string;
    matchCount?: string;
    productVisitsPreview?: string;
    inventoryPreview?: string;
    salesPreview?: string;
    actionSetup?: string;
    segments?: string;
    secretSave?: string;
    /** Pages to link to. */
    list?: string;
    templates?: string;
    edit?: string;
    runs?: string;
    /** Page of the run that is shown */
    runDetails?: string;
    /** Starts the live workflow */
    runNow?: string;
    /** Cancels the run that was started here */
    cancelRun?: string;
    cancelOpen?: string;
    /** Tries runs again that wait after an error */
    retryNow?: string;
    /** Pauses all workflows, or starts them again */
    pauseAll?: string;
    /** Deletes the workflow, then opens the list (a normal form post) */
    delete?: string;
    /** Copies the workflow, then opens the copy (a normal form post) */
    duplicate?: string;
    /** Makes a workflow from a file */
    import?: string;
    /** "How workflows work" */
    help?: string;
    /** Makes a workflow from a description. Only set when an AI provider is connected */
    savedTests?: string;
    recordEvent?: string;
    testCases?: string;
    aiDraft?: string;
    /** Where to set up the AI, for whoever may do that */
    aiSetup?: string;
    /** Suggestions for a field of the type "tags": suggest:<action, search or class of a condition>/<field> */
    [suggest: `suggest:${string}`]: string | undefined;
  };
  formKey: string;
  /** What concerns all workflows, by kind: "paused" */
  notices?: Record<string, string>;
  /** Text to review, never an instruction to submit on page load. */
  suggestion?: { prompt?: string; source?: string; error?: string };
  /** How the shop writes dates and prices */
  shop?: ShopFormat;
  /** How the signed-in person writes numbers */
  numbers?: Partial<NumberStyle>;
  /** Who is signed in, as in the authors of changes */
  user?: string;
  workflow: WorkflowMeta | null;
  /** What saving this workflow would answer. */
  messages?: ValidationMessage[];
  template?: TemplateSetup | null;
  /** Ready-made workflows of the shop, only for a new workflow. */
  templates?: Array<{ code: string; title: string; description: string; triggers: string[]; words?: string; needs?: Need[] }>;
  workflowOptions: WorkflowOptions;
  /** English text -> translated text, only where they differ. */
  i18n: Record<string, string>;
  /** The name of every action of the shop, also of those the person may not use. */
  actions: Record<string, { label: string; group: string }>;
  /** The actions the person may use, with their forms. */
  actionsMeta: PaletteAction[];
  /** All others, to show what their steps do. */
  actionsToRead?: PaletteAction[];
  triggers: TriggerMeta[];
  /** Names of the stored passwords and keys, never their values. */
  secrets: string[];
  /**
   * Whether MageOS_WorkflowsApprovals is on. Without it an approval can't be
   * saved, see ApprovalCheck, so it isn't offered. Existing ones are still shown.
   */
  approvalsAvailable: boolean;
  /** What to look at in a workflow that was just opened from a file */
  todo?: string[];
  /** Everyday words by trigger, action and field, for the search. */
  searchWords?: Partial<Record<'triggers' | 'actions' | 'values' | 'conditions', Record<string, string>>>;
  /** How many days a step can wait. */
  limits?: { loopItems?: number; waitDays?: number; pathWaitDays?: number };
  /** Actions that send an email, by code. */
  emailActions?: Record<string, boolean>;
  /** The run shown on the canvas, when the page was opened for one. */
  run?: { id: number; status: string; startedAt: string; record: { label: string; url: string } } | null;
  /** Set by the editor: the current schedule in words. */
  scheduleDescription?: string | null;
  segments?: import('./flow/useSegments').SegmentChoices;
}
