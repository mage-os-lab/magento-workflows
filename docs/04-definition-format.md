# 04 — Definition Format

The `definition` JSON is **the contract everything shares**: the single artifact that the form UI, the future canvas, import/export, and the executor all read. It is the API boundary of the whole system — UIs are presentational layers over it.

## Example

```json
{
  "schema": 5,
  "steps": {
    "s1": {"type": "action", "action": "order.add_comment",
           "config": {"comment": "High-value order flagged ({{ trigger.grand_total }})"},
           "next": "s2"},
    "s2": {"type": "delay", "config": {"duration": "PT1H"}, "next": "s3"},
    "s3": {"type": "branch",
           "conditions_serialized": "...",
           "revalidate_entity": true,
           "on_true": "s4", "on_false": null},
    "s4": {"type": "action", "action": "notify.webhook",
           "config": {"url": "https://hooks.example/fraud", "body": "{\"order\": {{ trigger.increment_id }}}",
                      "timeout": 5, "sign_with": "{{ secrets.fraud_hmac }}"},
           "next": null}
  },
  "entry": "s1"
}
```

`trigger_config` next to `steps` is optional and holds the settings of the start, such as `{"hours": 3}`.

## Step types

| Type | Behavior |
|---|---|
| `action` | Executes a registered action (see [Action Framework](07-actions.md)); output merged into context under `steps.<key>` |
| `delay` | Suspends the execution; ISO-8601 duration, absolute UTC arithmetic (see [Risks — timezones](14-risks.md)). Optional settings include `business_days: true` (day components count Mon–Fri in the store's timezone) and `at: "HH:MM"` (store-local time to go on at: on the last day of a duration in whole days, so "P3D at 09:00" is the third day at 9; with hours in the duration, the next time it is this late after them). `full_days: true` lets the days pass first and is set on delays with `at` from schema 1 to 4, where that was the meaning |
| `branch` | Evaluates a condition tree; follows `on_true` / `on_false`; carries `revalidate_entity` (see [Conditions §Delay semantics](06-conditions.md#delay-semantics)) |
| `stop` | Completes the execution |
| `wait` | Parks the execution until `config.event` fires **for the same entity**, or until `config.timeout` (ISO-8601 duration) elapses; follows `on_event` / `on_timeout`. Step output is `{resolution: "event"\|"timeout", event: <payload>}` for downstream conditions and interpolation (see [Execution Model §Wait steps](08-execution-model.md#wait-steps-schema-2)) |
| `switch` | First-match-wins multi-way branch: `cases[]` (each with a unique `key`, an optional `label` people see instead of the key, an optional `conditions_serialized` tree in the same format `branch` uses, and a nullable `next` edge) evaluated top to bottom; the nullable `default` edge fires when no case matches. One shared `revalidate_entity` for the step (one hydration, evaluated N times). Step result records `{matched: <key>\|null}` |
| `approval` | A human-decision gate parked on the wait spine ([Approval Gate discovery](discovery/approval-gate.md)): `config.title` (required, interpolated at park time) and `config.timeout` (required ISO-8601 duration — no indefinite parks) drive the park; optional `config.instructions`, `config.assignee_role` (name of an admin role) or `config.assignee_user` (username of one person; the question belongs to the account that has it when it is asked), `config.remind_every` (ISO-8601 duration, ask again until somebody decides), `config.reject_needs_note` (default `false`), `config.allow_bulk` (default `true`), `config.payload_fields[]` (each `{key, label, type: string\|number\|boolean, required?}`, allowlisting the decision payload into context), and `config.notify_emails[]` (direct-email recipients notified at park time, in addition to the admin-inbox notice). Follows `on_approved` / `on_rejected` / `on_timeout`; step output is `{task_uuid}` at park and `{resolution, note, payload, decided_by}` after a decision (`{resolution: "timeout"}` on timeout). Requires the optional `mage-os/workflows-approvals` addon to author (see [Save-time validation](#save-time-validation)) |
| `foreach` | Runs the steps from `body` once per item of a list, one after the other, then continues at `next`. `list` is a variable path without braces (`trigger.items`, `steps.find.items`); an empty or missing list runs the body zero times. Steps in the body read a simple value as `{{ item }}`, a record field as `{{ item.<field> }}` and the position as `{{ loop.index }}`. An inner loop can read a list on its outer item, e.g. `item.lines`. Use `loop.parent` for a simple outer value, `loop.parent.number` for its number field or `loop.parent_index` for its position. The output is `{count, succeeded, failed, total, errors[], message}` (see [Execution Model §Loops](08-execution-model.md#loops)) |

`{{ ... }}` placeholders are resolved by the restricted variable resolver — dot-path access over `trigger.*`, `steps.*`, `workflow.*`, `secrets.*`, and inside a loop `item.*` and `loop.*`. They run no directives ([Actions §Variable resolution](07-actions.md#variable-resolution)). Values (never keys) can use filters (`{{ trigger.grand_total | number: 2 }}`), `{% if %}` and `{% for %}`; the full list is in [Actions §Variable resolution](07-actions.md#variable-resolution). Aggregated (batch) workflows use the list filters on `trigger.items` (see [Batch aggregation](discovery/batch-aggregation.md#5-rendering-a-collection-actions--variables)). The `list` setting of an action is a path without braces (`trigger.items`).

## Trigger context conventions

The `context.trigger` bag is normally one entity's snapshot. Two reserved shapes carry provenance/collection metadata; their key names are fixed so features do not invent incompatible variants:

- **`origin`** (fan-out and event tracing) — `{event, entity_type, entity_id, trace_uuid, via: fan_out|…}`.
- **Batch trigger shape** (aggregated workflows, [batch aggregation](discovery/batch-aggregation.md)) — an aggregated workflow's single execution receives a collection instead of one entity:

  ```json
  "trigger": {
    "batch": true,
    "count": 143,
    "window": {"from": "2026-07-03T09:00:00-04:00", "to": "2026-07-04T09:00:00-04:00"},
    "overflow": false,
    "items": [ { "entity_id": 42, "sku": "ABC", "…": "…projected, capped snapshot…" }, … ]
  }
  ```

  `count` is always the true match count; `overflow` is `true` when `count` exceeds the item cap (default 500) so `items` is elided — never silently truncated. `items` entries are **projections** (identity fields + attributes named in the root conditions, or an explicit `projection` list), passed through the same `EntityDataConverter` shape as event snapshots so EAV attributes resolve identically. Batch executions carry `entity_id = 0` (there is no single entity); the execution grid renders "batch (N items)" rather than an entity link.

## Schema versions

Schema 5 is current. The engine introduced waits in 2, switches in 3, approvals in 4 and `foreach`
in 5. Earlier documents remain readable. The [format history](../spec/CHANGELOG.md) covers the conversion
of delays that combine whole days with a time of day.

`schema` still accepts `1` to `4` as *input*, but the parser (`Model/Definition/Definition.php`) normalizes legacy numbers to 5 immediately: `getSchemaVersion()` always returns 5 and serialization always emits `"schema": 5`, so stored legacy documents upgrade transparently on their next save — there is no separate migration. New documents should declare `"schema": 5`. Numbers above 5 are rejected as unsupported; the canvas renders documents declaring a newer-than-known schema read-only.

An optional top-level `trigger_config` has own values for the settings of the trigger: `{"hours": 3}` for `quote.abandoned` starts the workflow 3 hours after the last change of a cart. Without a value, the setting of the shop counts. Which ones exist is declared in `workflow_triggers.xml` ([Triggers §Trigger metadata](05-triggers.md#trigger-metadata)); `Check/TriggerConfigCheck` refuses numbers out of range.

An optional top-level `ui` block (canvas layout persistence) is **non-semantic**: preserved verbatim through parse/serialize, never read by the engine, legal at any schema version. It is the only whitelisted non-semantic key — there is no general unknown-key passthrough.

Delay durations and wait timeouts are clamped at runtime to the `mageos_workflows/guards/max_delay_days` ceiling (default 365, with a logged warning when the clamp fires). A workflow with a longer wait can't go live (`Check/WaitLimitCheck` names the limit), so this only concerns workflows that were stored before or a limit that was lowered later.

The [order item example](../spec/fixtures/follow-published-order-items.json) waits one day, then logs each line of the order. The workflow can pick up edits to the message published during that day.

Set `config.follow_changes` to the boolean `true` on a timed delay to [continue with compatible published changes](08-execution-model.md#published-changes-during-a-delay). This also enables the [total timed wait limit](08-execution-model.md#total-timed-wait-per-path) for every path through that delay. On resume the worker drops earlier results from all `data.*`, `flow.sum` and `flow.count` actions. Omitting the option preserves the starting version and existing lookup behavior.

## Save-time validation

Parsing answers "is this well-formed?"; a separate validation pipeline answers "is this runnable?". Every authoring path — admin Save, REST save, CLI import, gallery install — funnels through it behind `WorkflowRepositoryInterface::save`; the executor never touches it (it re-parses stored `definition_snapshot`s directly, so any validation rule would otherwise be retroactive across parked executions — see [Execution Model §Static graph validation](08-execution-model.md#static-graph-validation)). Each finding carries a **stable machine code** (consumers may branch on it), a translated message, and an optional `step_key`/`edge` anchor. The message says what to do and names neither the step nor internal fields. Places that don't show it at its step use `ValidationMessage::toText()`, which adds the name of the step. **Errors block the save; warnings travel with it.**

Graph findings (`GraphCheck`, DFS from `entry` over the edge helper):

| Code | Severity | Meaning |
|---|---|---|
| `GRAPH_CYCLE` | error | A cycle is reachable from `entry`. Steps are repeated with a `foreach` step, never with a cycle; a cycle is always an authoring error |
| `GRAPH_UNREACHABLE_STEP` | warning | A step no path from `entry` can reach |
| `GRAPH_DEAD_EDGE` | warning | A `branch`/`switch` whose every edge is null (the form assembler can emit this as a last-row branch, so it stays re-savable) |

Trigger findings (`TRIGGER_REF_MISSING`, `TRIGGER_REF_UNKNOWN_EVENT`, `SCHEDULE_INVALID`, `SCHEDULE_OVER`) judge the workflow's `trigger_ref` — see [Triggers §`trigger_ref` is validated at save](05-triggers.md#trigger_ref-is-validated-at-save).

**Record type and fields.** Trigger, wait steps and actions only pass a record's number on, so all of them must fit the workflow's `entity_type`: `RECORD_TYPE_TRIGGER_MISMATCH`, `RECORD_TYPE_WAIT_MISMATCH` and `RECORD_TYPE_ACTION_MISMATCH` are errors. Actions inside a loop work on the item and are checked there. `CONDITION_FIELD_UNKNOWN` is a warning: a condition uses a field that the editor doesn't offer for this record type, such as a deleted attribute or a mistyped name. Values from the event are compared with a recent record of the shop, so they aren't checked in a shop without records.

The pipeline also rejects unknown/empty action codes, re-authorizes every referenced action against the acting admin's ACL, and validates the condition-tree shape. **Compatibility bar:** `GraphCheck` never turns a currently-savable definition into an unsavable one — a genuine cycle (which the form assembler cannot produce) is the only new error on previously-valid input.

Approval-gate findings (`ApprovalCheck`, over every `approval`-typed step):

| Code | Severity | Meaning |
|---|---|---|
| `APPROVAL_MODULE_MISSING` | error | The definition uses an `approval` step but the optional `mage-os/workflows-approvals` addon is not installed (no task-manager delegate bound) — mirrors how an unregistered action code is rejected, so a step that would fail terminally at runtime never saves |
| `APPROVAL_NOBODY_CAN_DECIDE` | error | `config.assignee_role` or `config.assignee_user` names somebody who doesn't exist, is switched off or lacks the permission to decide. Only for a workflow that is on, so that one from another shop can be imported |
| `APPROVAL_BULK_REQUIRED_PAYLOAD` | error | `config.allow_bulk: true` combined with any `payload_fields` entry marked `required` — a bulk decision supplies one shared note and an empty payload, so it can never fill a per-task required value |
| `CONDITION_VALUE_UNKNOWN` | warning | A condition compares with a value its field doesn't offer in this shop, such as "Germany" instead of `DE` or a customer group of another shop |
| `CHOICE_MISSING` | error or warning | A step of a workflow that is or shall be on names a record this shop doesn't have, such as a coupon rule from another shop or a deleted category. For codes it's a warning. Asks `OptionSourceInterface::hasValue()` of the field's source |
| `TEXT_SECRET_NOT_ALLOWED` | error | `{{ secrets.* }}` in a condition, or in a field of an action that isn't made for it. Other people read emails, comments and runs ([Security §Secrets](10-security.md#secrets)) |
| `APPROVAL_SECRET_IN_PROMPT` | error | `{{ secrets.* }}` appears in `config.title` or `config.instructions` — these render in the approvals grid and emails, and a decision is not a secret channel |

For an outer loop, set `config.stop_on_overflow` to the boolean `true` to fail the run
before processing a list that exceeds the shop's limit. The editor sets this for new
loops. Omitting it, or choosing `false`, keeps the first items and then follows `next`.
Inner lists always share a separate allowance and stop before a list exceeds it.

Loop findings (`LoopCheck`, over every `foreach`-typed step):

| Code | Severity | Meaning |
|---|---|---|
| `LOOP_LIST_MISSING` | error | No list was chosen |
| `LOOP_LIST_UNAVAILABLE` | error | `list` must use a list from the trigger, a previous step or an outer item, or the step it names doesn't run before the loop |
| `LOOP_STEP_FORBIDDEN` | error | A third level of loops or a delay, wait or approval inside either level |
| `LOOP_STEP_SHARED` | error | A step can be reached both from inside and from outside the loop, so it is unclear whether it runs per item |
| `LOOP_EMPTY` | warning | The loop has no steps |

The *same* pipeline runs read-only, without persisting, over an unsaved draft via **`POST /V1/workflows/validate`** (returns the findings plus a plain-language rendering; per-action ACL re-authorization is skipped — a validate call is not an authoring path). The workflow edit form's **plain-language preview + "Refresh preview"** panel calls this pipeline through a session-authenticated admin controller and renders the summary sentence with any warnings anchored to their step.

## Workflow-as-code

Agencies get first-class definition portability:

- `bin/magento workflow:export <id>` / `workflow:import <file>` emitting this JSON plus metadata
- Importable from a data patch
- Git-versionable, CI-deployable

This matters more to the actual buyers (agencies) than the canvas does.

## Import is untrusted input

Imported definitions are validated hard (full detail in [Security Model](10-security.md#import-is-untrusted-input)):

- Validate against the published JSON Schema
- Reject unknown action codes
- **Re-authorize against the importing admin's ACL** — an imported definition containing actions the importer can't author fails loudly
- The same check applies to programmatic creation via data patches (documented: patches run as system; agencies own that risk)
- Exports never contain secret values — definitions reference secrets by name only

## Trigger payload context conventions

Some shared keys can appear at the **root of the trigger payload** (i.e. in
`context.trigger`, addressable by a Trigger Data leaf as a bare dot-path — e.g.
`origin.event`, not `trigger.origin.event`). Reserving their names centrally
keeps features from inventing incompatible variants.

### `origin` — fan-out provenance

When a workflow declares a trigger-level **fan-out** clause
(see [Fan-out](discovery/fan-out.md)), one triggering event on a source entity
expands into N ordinary single-entity executions — one per member of a declared
relation. Each child's trigger payload carries an `origin` object describing why
the child exists:

```json
{
  "origin": {
    "event": "customer.group_changed",
    "entity_type": "customer",
    "entity_id": 7,
    "trace_uuid": "5f6c…",
    "via": "fan_out"
  }
}
```

| Key | Meaning |
|---|---|
| `event` | The async event name that caused the fan-out |
| `entity_type` / `entity_id` | The **source** entity the event fired on (the relation source, not the child's own entity) |
| `trace_uuid` | The async-events trace UUID of the causing event; omitted when the installed async-events version exposes no trace-UUID accessor. Also stamped onto the child's indexed `origin_uuid` column, powering the execution grid's "Caused by" filter |
| `via` | Always `fan_out` for trigger-level fan-out |

Conditions can gate on `origin.*` (`origin.event == customer.group_changed`) and
interpolation can reference it (`{{ trigger.origin.event }}`). In a `branch` or
`switch`, which load the record again, use "Compare a value" with
`trigger.origin.event`: a Trigger Data condition only finds it in the conditions of the start.

## Published spec

Read the [definition schema](../spec/workflow-definition.schema.json), the [examples](../spec/fixtures/) and the [change log](../spec/CHANGELOG.md) together.
