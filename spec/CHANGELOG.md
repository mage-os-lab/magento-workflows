# Changes of the formats

`workflow-definition.schema.json` describes the steps of a workflow, `workflow-export.schema.json` a whole workflow in
a file and `workflow-template.schema.json` a template. `fixtures/` has examples that the tests of the engine and the
editor use. [docs/04](../docs/04-definition-format.md) explains the format in words.

## Definition

The engine reads `"schema": 1` to `5`, turns older documents into 5 while reading and always writes 5. Nothing that
was valid became invalid. A higher number is refused, and the editor shows such a workflow without letting you change
it.

**5**

- The step type `foreach` repeats steps for every entry of a list. Inside, `{{ item }}` gives a simple value,
  `{{ item.* }}` a field and `{{ loop.index }}` its position. A second loop can use `item.lines`
  and reach the outer entry through `loop.parent` and `loop.parent_index`. An outer loop with `config.stop_on_overflow` set to `true`
  fails before processing an oversized list. Omitting it keeps the original behavior.
- Timed delays can use `config.follow_changes` to pick up compatible published edits after the wait.
  Leaving it out keeps the starting version. See the [order item example](fixtures/follow-published-order-items.json).
- `trigger_config` next to `steps` holds the workflow's own numbers for its trigger, such as `{"hours": 3}`.
- `delay` with `at`: "P3D at 09:00" is the third day at 9. Up to schema 4, three full days had to be over first. Such
  steps keep their meaning: the engine adds `"full_days": true` when it reads them.
- `approval` got `assignee_user`, `remind_every` and `reject_needs_note`. Many requests can be answered at once unless
  `allow_bulk` is `false`. Up to schema 4 it had to be `true` for that.
- A case of a `switch` can have a `label`, the name people gave it.
- Texts can use `{% if %}`, `{% for %}` and more filters.
- After a `delay`, `wait` or `approval`, `trigger.*` has the values the record has then. Only what the event itself
  added stays.

**4** added the step type `approval`, **3** the step type `switch` and the block `ui` with the positions in the editor,
**2** the step type `wait` and the fields `business_days` and `at` of `delay`. **1** had `action`, `delay`, `branch` and
`stop`.

If you read definitions with your own code: the ways out of a step are `next`, `on_true` and `on_false`, `on_event` and
`on_timeout`, `on_approved` and `on_rejected`, `cases[].next` and `default`, and `body`. Keep the block `ui` as it is
when you write a definition back.

## Export

`mageos-workflow-export/1`. `fan_out` and `aggregation` are optional. An export has the names of stored keys, never
their values.

## Template

`mageos-workflow-template/1`. The fields of the workflow are the same as in an export. The type of a question is one of
a fixed list or `entity:<name>`, which
[the README of the templates](../src/module-workflows-templates/templates/README.md) describes.
