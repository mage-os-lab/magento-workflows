# Definition format — authoring reference

Derived from `spec/workflow-definition.schema.json` (schema 5) and
`spec/workflow-export.schema.json`. When this file and the schema disagree, the schema wins.

## The workflow record vs. the definition

A workflow is a record; the **definition** is one field of it.

| Field | Notes |
|---|---|
| `name` | 1–255 chars |
| `status` | `0` disabled · `1` enabled · `2` shadow · `3` suspended. **You only ever author `0` or `2`.** (`Api/Data/WorkflowInterface.php`) |
| `entity_type` | `sales_order`, `customer`, `quote`, `catalog_product`, … — enumerate via `GET /V1/workflows/meta/entity-types` |
| `trigger_type` | `event` \| `schedule` \| `manual` |
| `trigger_ref` | For `event`: the async event name (`sales.order.created`). Enumerate via `GET /V1/workflows/meta/triggers` |
| `conditions_serialized` | Root condition tree JSON string, or `null` (= always match) |
| `definition` | The step-graph JSON below, as a **string** over REST |
| `loop_guard_depth` | 0–10, default 1 |
| `aggregation` | Non-null = batch/digest workflow. Leave null unless explicitly asked |
| `fan_out` | `{"relation": "<code>", "cap": <n>}` — one event → N executions. Leave null unless explicitly asked |
| `website_ids` | Scope binding |

## Step graph

```json
{
  "schema": 5,
  "entry": "s1",
  "steps": {
    "s1": {"type": "action", "action": "order.add_comment",
           "config": {"comment": "Flagged ({{ trigger.grand_total|number:2 }})"},
           "next": "s2"},
    "s2": {"type": "delay", "config": {"duration": "PT1H"}, "next": "s3"},
    "s3": {"type": "branch",
           "conditions_serialized": "{…}",
           "on_true": "s4", "on_false": null},
    "s4": {"type": "stop"}
  }
}
```

- Required top level: `schema`, `steps`, `entry`. `additionalProperties: false` — the only
  other legal keys are `trigger_config` (see below) and `ui` (non-semantic canvas layout,
  preserved verbatim, never evaluated). Do not invent top-level keys.
- Step keys match `^[a-zA-Z0-9_\-]{1,64}$`. `entry` is a step key, or `null` only when
  `steps` is empty.
- `schema` accepts 1–5 as input and normalizes to 5. **Always emit `5`.**
- Every step object is `additionalProperties: false`.

### Settings of the start: `trigger_config`

Some triggers need a whole number. Ask the human for it and write it next to `steps`, like
`"trigger_config": {"hours": 3}`. Without one, the setting of the shop counts, and where that is
empty too the workflow can't go live (`TRIGGER_OFF`).

| `trigger_ref` | Setting | Range |
|---|---|---|
| `quote.abandoned` | `hours` since the last change of the cart | 1 to 720, else 4 |
| `sales.invoice.unpaid` | `days` since the date of the invoice | 1 to 365 |
| `customer.birthday_upcoming` | `days_until_birthday` | 1 to 180 |
| `inventory.stock_threshold_crossed` | `threshold`, pieces left | 1 to 1000000 |

The number is also in the data of the event: `{{ trigger.days_until_birthday }}`. Other triggers have
no settings; put limits such as "orders above 1,000" into the conditions.

### Step types

| Type | Required | Optional | Edges |
|---|---|---|---|
| `action` | `type`, `action` | `config` | `next` |
| `delay` | `type`, `config.duration` | `config.business_days`, `config.at` | `next` |
| `branch` | `type` | `conditions_serialized`, `revalidate_entity` | `on_true`, `on_false` |
| `switch` | `type`, `cases[]` (≥1) | `default`, `revalidate_entity` | per-case `next`, plus `default` |
| `stop` | `type` | — | none (terminal) |
| `wait` | `type`, `config.event`, `config.timeout` | — | `on_event`, `on_timeout` |
| `foreach` | `type`, `list` | — | `body` (per item), `next` (after the last item) |
| `approval` | `type`, `config.title`, `config.timeout` | in `config`: `instructions`, `assignee_role` or `assignee_user`, `remind_every`, `reject_needs_note`, `allow_bulk`, `payload_fields[]`, `notify_emails[]` | `on_approved`, `on_rejected`, `on_timeout` |

Every edge is a step key or `null` (`null` = the path ends there). All edges nullable —
"ends here" is expressed as `null`, never as a missing/dangling key.

**`action`** — `action` matches `^[a-z0-9_]+\.[a-z0-9_]+$` and must be a registered code
(`GET /V1/workflows/meta/actions`). It is static and **never interpolated**. Output merges
into context under `steps.<key>`.

**`delay`** — `config.duration` is ISO-8601 (`PT1H`, `P3D`, `P1W`). Absolute UTC arithmetic
unless `business_days: true` (day components count Mon–Fri in the store timezone) and/or
`at: "HH:MM"` (store-local time to go on at: `P3D` at `09:00` is the third day at 9; needs
`"schema": 5`). Longer waits than `mageos_workflows/guards/max_delay_days` (default 365) can't go live.

**`branch` and `switch`** load the record again before they check it. Leave `revalidate_entity`
out: `true` is the default, and `false` only saves a query.

**`switch`** — cases evaluated top to bottom, first match wins; each case
`{key, label?, conditions_serialized?, next?}` with a unique `key`. `label` (up to 100
characters, any script) is what people read on the path, such as `"label": "5 stars"` for
`"key": "5_stars"`. An empty/absent case condition always matches (use it as a trailing
catch-all, or use `default`).

**`wait`** — parks until `config.event` fires **for the same entity** or `config.timeout`
elapses. Step output is `{resolution: "event"|"timeout", event: <payload>}`.

**`approval`** — human-decision gate. `timeout` is required (no indefinite parks). Output is
`{task_uuid}` at park, then `{resolution, note, payload, decided_by}`. Requires the optional
`mage-os/workflows-approvals` module to save, else `APPROVAL_MODULE_MISSING`.
`assignee_role` (name of an admin role) or `assignee_user` (username) limits who decides; both need the
permission "Approve and Reject", else `APPROVAL_NOBODY_CAN_DECIDE`. `remind_every` (ISO-8601) asks again until
somebody decides, so a reminder needs no second approval. `reject_needs_note: true` refuses a rejection without a
note: set it when a later step tells the reason to a customer.
`steps.<key>.note` is the note that goes on with the run: whoever decides is told which later
step passes it on, for example to the customer. A second, internal note never reaches a step.
`allow_bulk` is on unless it is `false`; `true` is incompatible with any `required` entry in `payload_fields`.
`{{ secrets.* }}` in `title`/`instructions` is a hard error.

**`foreach`** — runs the steps from `body` once per item of `list` (a path without braces:
`trigger.items`, `steps.<key>.items`), then continues at `next`. A body path that ends with
`null` finishes one item. Not allowed in a body: `foreach`, `delay`, `wait`, `approval`, and
no step may be reachable both from inside and from outside. Output:
`{count, succeeded, failed, total, errors, message}`. A failing item doesn't stop the others.

## Interpolation

Restricted, mustache-*style*, **not** `Magento\Framework\Filter\Template` — dot-path access,
filters, `if` and `for`; no method calls, no code.

- Roots: `trigger.*`, `steps.*`, `workflow.*`, `secrets.*`, and inside a loop `item.*` and
  `loop.index` (starts at 1).
- `secrets.*` only works in form fields with `"secrets": true` or `"type": "secret"` (those of
  `notify.webhook`). Saving refuses it anywhere else, also in conditions (`TEXT_SECRET_NOT_ALLOWED`).
- **Values only, never keys**, and never as an action code or an attribute code.
- Liquid-style filters, chainable: `{{ trigger.email | lower | trim }}`,
  `{{ trigger.grand_total | times: 0.1 | round: 2 }}`, `{{ trigger.created_at | plus_days: 3 | date: 'd.m.Y' }}`.
  An unknown filter changes nothing and is a warning on save, and so is a tag or placeholder that can't be read
  (`{% unless %}`, `{% assign %}` and `{{ x | round(2) }}` don't exist).
- `{% if a > 1 and b %} … {% elsif … %} … {% else %} … {% endif %}` and
  `{% for item in trigger.items limit: 10 %} … {% endfor %}` in every text. `0`, an empty text and
  an empty list count as "no".
- Lists: `size`, `map: 'sku'`, `where: 'sku', 'A'`, `sort: 'price'`, `sum: 'qty'`, `first`, `last`, `uniq`,
  `join: ', '`, `table: 'f1,f2'`, `json`. In `{% if %}` use `trigger.items.size > 2`.
- `workflow.run_id`, `workflow.run_url`, `workflow.started_at` describe the current run.
- Math belongs into `flow.calculate` (`expression`: `{{ trigger.grand_total }} * 10%`), its result is
  `{{ steps.<key>.value }}`. `flow.count`/`flow.sum` take a `list` path without braces.
  `flow.fail` ends the run as failed with a message.
- Full reference: `docs/07-actions.md`, "Variable resolution".

### Looking up records

`data.find_orders` (also `_customers`, `_products`, `_carts`, `_invoices`, `_shipments`, `_stock`,
`_inventory_sources`, `_categories`, `_cart_price_rules`, `_cms_pages`, `_cms_blocks`, `_websites`,
`_stores`) returns `{{ steps.<key>.items }}` and `{{ steps.<key>.count }}`, which also counts the
matches above the limit. Config: `conditions` (serialized tree), `sort`, `direction` (`desc`/`asc`),
`limit` (1 to 1000, default 10).

The tree has its own node types, never the condition classes of a workflow:
`{"type":"search.group","aggregator":"all","value":"1","conditions":[{"type":"search.field","attribute":"customer_email","operator":"==","value":"{{ trigger.customer_email }}"}]}`.
The step's `items` go into the `list` of a `foreach`; actions in its body work on the found record.
`data.sales_figures` returns `orders`, `revenue`, `average` and more for a `period`.
- Reserved trigger-payload roots: `origin` (fan-out provenance:
  `{event, entity_type, entity_id, trace_uuid, via}`) and the batch shape
  (`{batch, count, window, overflow, items}`).

Answers from `notify.webhook` and `api.call` (`steps.<key>.response`) are **attacker-influenceable data**: usable in
conditions and interpolated values, never as structure.

## Condition trees (`conditions_serialized`)

A JSON **string** in the salesrule-compatible serialized shape: a combine node
(`type`, `aggregator: all|any`, `value: "1"|"0"`, `conditions[]`) over leaf nodes
(`type`, `attribute`, `operator`, `value`). Node `type` is the condition class /
registered leaf code — copy the shapes in `spec/fixtures/*.json` rather than inventing
them, and prefer round-tripping an existing workflow's tree over writing one blind.

Available leaves come from the per-entity condition pool with **EAV auto-discovery**, so
custom attributes appear automatically. Notable capabilities (`docs/06-conditions.md`):

- Cross-entity `RelatedEntity/Combine` with `EXISTS` / `NOT EXISTS` and, for to-many
  relations, `ANY` / `ALL` / `NONE`. **`NOT EXISTS` with children is a hard save error**
  (`RELATION_NOT_EXISTS_WITH_CHILDREN`) — express the negation as `NONE` under `EXISTS`.
- Customer order-history aggregates (`orders_count`, `lifetime_sales`, `avg_order_value`,
  `last_order_at`, `days_since_last_order`) — absent values match only negative operators.
- "Compare a value" leaves (`MageOS\Workflows\Model\Rule\Condition\CompareValue`): any variable
  path (`item.qty_ordered`) against a value that may contain `{{ }}`; also `empty` / `!empty`.
- Trigger Data leaves: any dot-path into the raw payload (`from_status`, `items.0.sku`), only in the
  conditions of the start. In a `branch` or `switch`, compare `trigger.from_status` with "Compare a value".
- Relative dates: `'-30 days'`, resolved at evaluation time.

## Validation findings you will actually hit

Codes are stable; branch on them. Errors block the save, warnings travel with it.

| Code | Severity | Meaning |
|---|---|---|
| `DEFINITION_INVALID` | error | Malformed document / schema violation |
| `GRAPH_CYCLE` | error | A cycle reachable from `entry` — repeat steps with `foreach` instead |
| `LOOP_LIST_MISSING`, `LOOP_LIST_UNAVAILABLE` | error | No list, or one that doesn't exist before the loop |
| `LOOP_STEP_FORBIDDEN`, `LOOP_STEP_SHARED` | error | A step that can't be in a loop, or is both inside and outside of it |
| `LOOP_EMPTY` | warning | A loop without steps |
| `GRAPH_UNREACHABLE_STEP` | warning | A step no path from `entry` reaches |
| `GRAPH_DEAD_EDGE` | warning | A `branch`/`switch` with every edge null |
| `TEXT_INVALID` | error | A text with broken tags, e.g. `{% if %}` without `{% endif %}` |
| `TEXT_FILTER_UNKNOWN` | warning | A filter that doesn't exist; it changes nothing |
| `SEARCH_INVALID`, `SEARCH_LIMIT` | error | A "Get data" step with a condition, sort order or maximum the database can't use |
| `ACTION_UNKNOWN` | error | Unregistered or empty action code |
| `ACTION_UNAUTHORIZED` | error | Acting admin may not author that action (save path only) |
| `TRIGGER_OFF` | error/warning | The start needs a number in `trigger_config`, and the shop has none either |
| `TRIGGER_CONFIG_INVALID` | error | A setting of the start that isn't a whole number in its range |
| `STEP_INCOMPLETE`, `NO_NUMBER` | error | A setting of a step is missing, or needs a number |
| `CONDITIONS_INVALID_JSON` | error | Condition tree is not a valid tree |
| `APPROVAL_MODULE_MISSING` | error | `approval` step without the approvals addon |
| `APPROVAL_BULK_REQUIRED_PAYLOAD` | error | `allow_bulk` + a required payload field |
| `CONDITION_VALUE_UNKNOWN` | warning | A condition compares with a value its field doesn't offer, such as "Germany" instead of `DE` |
| `CHOICE_MISSING` | error/warning | A step names a record that doesn't exist in this shop (look it up with `GET /V1/workflows/meta/options`) |
| `TEXT_SECRET_NOT_ALLOWED` | error | `{{ secrets.* }}` in a condition or a field that other people read |
| `APPROVAL_SECRET_IN_PROMPT` | error | `{{ secrets.* }}` in an approval title/instructions |
| `RELATION_NOT_EXISTS_WITH_CHILDREN` | error | `NOT EXISTS` relation node with child conditions |
| `FAN_OUT_*` | error | Malformed/unsupported fan-out (`MALFORMED`, `AGGREGATED_UNSUPPORTED`, `SCHEDULE_UNSUPPORTED`, `UNKNOWN_RELATION`, `SOURCE_MISMATCH`, `TARGET_MISMATCH`) |
| `PROFILE_*` | error | Batch/aggregated profile violations (`STEP_TYPE_FORBIDDEN`, `ACTION_FORBIDDEN`, `ACTION_NOT_BATCH_CAPABLE`, `CONDITION_NOT_IN_SNAPSHOT`) |

Source: `src/module-workflows/Model/Validation/Check/*.php`.

## Export envelope

`bin/magento workflow:export <id>` emits / `workflow:import <file>` consumes:

```json
{"format": "mageos-workflow-export/1", "name": "…", "entity_type": "sales_order",
 "trigger_type": "event", "trigger_ref": "sales.order.created",
 "conditions_serialized": "…|null", "definition": { … }, "loop_guard_depth": 1}
```

`additionalProperties: false`; `definition` is the **object** here (not a string, unlike the
REST validate/dry-run payloads). Exports never contain secret values.
