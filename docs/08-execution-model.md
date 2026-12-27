# 08 — Execution Model & Queue Topology

```
async-events event.trigger.consumer ──> WorkflowNotifier ──> workflow.dispatch (topic)
                                                                   │
                                          workflow.execute.consumer (N instances, horizontal)
                                                                   │
                     ┌─ evaluate root conditions (two-phase) ── false ─> log, complete(skipped)
                     └─ true: walk step graph
                            action  -> execute inline, persist step result
                            branch  -> evaluate, follow edge
                            switch  -> evaluate cases top-down, follow first match (or default)
                            delay   -> persist state=waiting, resume_at; RELEASE message
                            wait    -> persist state=waiting + waiting_event; park until event or timeout
                            approval-> persist state=waiting + open approval task; park until decision or timeout
                            stop    -> complete
```

## Resumption after delays

| Queue backend | Mechanism |
|---|---|
| RabbitMQ | Per-delay message via DLX+TTL parking queue (the same pattern async-events uses for retry backoff) |
| DB queue | Cron sweeper (1 min) on `INDEX(status, resume_at)` |

Both paths converge on a `workflow.resume` consumer. It continues with the record as it is then ([Conditions §Delay semantics](06-conditions.md#delay-semantics)). RabbitMQ is documented as recommended, and required for sub-minute delay precision — the identical stance async-events takes for retry backoff.

`resume_at` — for delays and wait timeouts alike — is ceiling-clamped to `mageos_workflows/guards/max_delay_days` (default 365) with a logged warning when the clamp fires, so a mistyped duration cannot park an execution silently for a year.

### Published changes during a delay

A timed delay normally keeps the version that started the run. Enable **Use published changes after this wait** on that step to let a waiting run pick up the latest publication. The choice is saved when the run enters the wait. Turning it on later does not change a run already waiting on its original version.

The wake-up time stays fixed. At resume, the worker locks the workflow and verifies its claim on the run. It ignores drafts. If the trigger, filters, websites, batching, earlier steps or the wait's identity no longer match, the run ends with a reason in its history. Removing the option on a paused step also cancels that run. Turning off the workflow or switching its running mode cancels these waits, including those already claimed by the queue.

A compatible publication can add, replace or remove the steps after the wait. The worker commits the new version, snapshot, next step and completed wait together. Run details show both versions. Completed actions are never replayed by the switch.

The same option also retires the results of Get steps, reports, Count and Sum when a run wakes up, even on the same version. The history keeps them. For example, to check tomorrow’s open orders, put **Get Orders** after the wait and use the new list or count. The editor hides expired values, and testing or publishing points out any fields that still use them. A result that could cross a wait on the way to a shared step must be refreshed there. A separate branch that never waits can still use its own results.

### Total timed wait per path

When any timed wait on a path uses published changes, the shop checks the sum of **all timed
waits on that path** at publication. The default is 91 days. For example, 60 days before a
split and 31 days on either branch fit. Adding another hour after the branches meet would
exceed the limit. The editor marks the first step over the limit. You can save the draft,
shorten a wait or use a scheduled workflow to revisit the records later.

Set **Total Timed Wait per Path (days)** in the Workflows configuration to change this limit.
The setting is `mageos_workflows/guards/max_path_delay_days`. The usual per-step limit still
applies. Paths that stay on their starting version keep only the per-step limit. Approval and
event timeouts have their own limits and do not add to the timed waits.

The check sums the durations you enter. As with the individual wait check, it measures each
duration from a reference Monday in a year with 365 days. Five working days count as seven.
The actual wake-up uses the store's calendar and selected time of day. Publishing a change
does not move the time of a wait already in progress.

## Wait steps (schema 2)

A `wait` step parks the execution (`status = waiting`) with the awaited event name written to `mageos_workflow_execution.waiting_event`; a `(status, waiting_event, entity_id)` index makes the event-side lookup an index hit, not a scan. Two paths race to wake it, and each execution is claimed exactly once:

- **Event match** — the hidden wait subscription (`workflow:<id>:wait:<event>`, see [Triggers](05-triggers.md)) delivers the event to `Dispatcher::resumeWaiting()`, which selects parked executions matching `(workflow_id, waiting_event, entity_id)` and claims each with an atomic `waiting → pending` conditional UPDATE — a concurrent timeout sweep or duplicate event delivery loses the race cleanly. The event payload is written into the wait step row's result *before* the resume is published.
- **Timeout** — the resume sweeper claims the execution once the timeout deadline passes (computed like any delay and subject to the same max-delay ceiling); wait timeouts ride the sweeper on both queue backends.

Both converge on the same `workflow.resume` consumer, which routes `on_event` or `on_timeout` depending on whether the step row carries an event result, and injects `{resolution: "event"|"timeout", event: <payload>}` as the wait step's output — available to downstream branches and interpolation as `steps.<key>.*`.

## Switch steps (schema 3)

A `switch` step is a multi-way `branch`: `Executor::runSwitchStep()` hydrates the entity once (governed by the step's single `revalidate_entity` flag), then evaluates each case's `conditions_serialized` tree top to bottom through the same `ConditionEvaluator::evaluateSerialized` the `branch` step uses. **First match wins** — the walker follows that case's `next` edge; if no case matches it follows the nullable `default` edge (a null `default` ends the walk). An empty/absent `conditions_serialized` on a case always matches, so an unconditional trailing case behaves like `default`.

`switch` adds no new persistence state: exactly like `branch`, the step row is written **before** the edge is followed, so crash-safety analysis is unchanged. The step result records `{matched: <key>|null}`, feeding the execution timeline, dry-run traces, and plain-language rendering. Edge topology comes from `Definition::getStepEdges()`, the single source of a step's outgoing edges.

## Approval steps (schema 4)

An `approval` step is a `wait` whose "event" is a human decision instead of a Magento event, and whose timeout **is** the SLA clock ([Approval Gate discovery](discovery/approval-gate.md)). It parks exactly like `wait`: `status = waiting`, `resume_at = now + config.timeout` (same `DelayCalculator`, same max-delay ceiling), with **`current_step` left on the gate itself**. The park path additionally opens one approval task through the core `ApprovalTaskManagerInterface` seam — idempotent on `(execution_id, step_key)`, so a redelivered park after a crash re-attaches to the existing open task rather than creating a second.

Where `wait` has two wake paths, an approval gate has three, all converging on the existing `workflow.resume` consumer:

- **Decision** (admin UI or the optional addon's REST API) — `ApprovalService::decide()` races through the same two atomic claims `resumeWaiting()` uses: a task claim (`UPDATE … WHERE uuid=? AND status='open'` — the decision-vs-decision arbiter, first click wins) and an execution claim (the same conditional `waiting → pending` UPDATE — the decision-vs-timeout arbiter: if the sweeper already claimed the execution, the task claim rolls back to `open` and the caller is told the gate already expired). Result is written to the parked step row **before** the resume is published; a publish failure rolls both claims back.
- **Timeout** — the existing resume sweeper claims the execution once `resume_at` passes; zero new sweep code, the sweep *is* the SLA breach. `ResumeConsumer` marks the task `expired`.
- (No event path — a gate that also wants event resolution is composed as two steps.)

`ResumeConsumer::routeWaitStep()` extends its existing result-driven routing to the gate: `resolution: 'approved' -> on_approved`, `'rejected' -> on_rejected`, no decision result -> `on_timeout` (and the task is marked `expired`). The step output exposes `{task_uuid}` at park time and `{resolution, note, payload, decided_by}` after a decision (`{resolution: "timeout"}` on timeout), `decided_by` being the name of the person — available to downstream branches and interpolation as `steps.<key>.*`, the same convention `wait` uses. The flagship use is a decider-supplied value (e.g. `payload.approved_amount`) flowing into a downstream action's config — the one sanctioned way a human-entered value enters a running execution mid-flight.

**Orphans and reconciliation.** If the execution leaves `waiting` by any path other than a decision or a timeout (execution failure, a future cancel surface), the open task must not stay `open` — `failExecution` orphans it. A reconciliation sweep, piggybacked on the existing `ResumeSweeper` cadence, catches anything that slips through: an `open` task whose execution is already terminal is a bug marker, never a valid steady state (see [15 — Operations](15-operations.md#reconciliation-sweep)).

**Packaging.** The step semantics (parser, executor park handler, `ResumeConsumer` routing, dry-run, plain-language) live in core; the task record, `ApprovalService::decide()`, REST/ACL, and admin surface ship in the optional `mage-os/workflows-approvals` addon behind the `ApprovalTaskManagerInterface` delegation seam (see [02 — Packages](02-packages.md)). With no addon installed, an `approval` step is unauthorable (`APPROVAL_MODULE_MISSING`, [§Static graph validation](#static-graph-validation)); a data-patched one reached at runtime with no bound task manager fails the step terminally, never silently.

## Static graph validation

The runtime `MAX_STEPS_PER_RUN` cap (≈1000) is a backstop, not the primary defense. Every authoring path (admin Save, REST save, CLI import, gallery install) funnels through the save-time validation pipeline behind `WorkflowRepositoryInterface::save`, whose `GraphCheck` runs a DFS over `getStepEdges()` from `entry`:

| Finding | Code | Severity |
|---|---|---|
| Cycle reachable from `entry` | `GRAPH_CYCLE` | **error** (blocks save) — steps are repeated with a `foreach` step, so a cycle is always an authoring error; catching it at save time converts ~1000 iterations of wasted step-row/context churn into an immediate rejection |
| Step unreachable from `entry` | `GRAPH_UNREACHABLE_STEP` | warning |
| `branch`/`switch` with **all** edges null | `GRAPH_DEAD_EDGE` | warning (the shipped form assembler can emit exactly this as a last-row branch, so it must stay re-savable) |
| `approval` step present with no `ApprovalTaskManagerInterface` bound (addon not installed) | `APPROVAL_MODULE_MISSING` | **error** (blocks save) — mirrors an unregistered action code |
| `approval` step with `allow_bulk: true` and a required `payload_fields` entry | `APPROVAL_BULK_REQUIRED_PAYLOAD` | **error** — a bulk decision cannot supply a per-task value |
| `approval` step referencing `{{ secrets.* }}` in `title`/`instructions` | `APPROVAL_SECRET_IN_PROMPT` | **error** — these render in the approvals grid and emails |
| Step that can only fail: "emma" as an email address, `http://` or a local address in "Tell Another System (Webhook)", a product step without a product | `STEP_CANNOT_WORK` | **error** when the workflow is on or goes live — with the sentence the run would fail with, and the name of the field |
| The note about a decision in an email, although nobody has to write one | `EMAIL_NOTE_EMPTY` | warning — an "if" around it or `default` removes it |
| The new coupon code in an email, although the coupon step has `once_per` and creates none for somebody who already got one | `EMAIL_COUPON_EMPTY` | warning — a branch on the code before the email removes it |
| An order is put on hold and released or canceled later, but one path ends before that | `ORDER_STAYS_ON_HOLD` | warning |

Errors block the save; warnings travel with it (admin form messages, REST responses, CLI output). Validation policy lives **outside** the parser: `Executor` re-parses `definition_snapshot` on every resume, so parse-time rules would be retroactive across parked executions — the pipeline never touches the executor's load path. The same pipeline runs read-only over an unsaved draft via `POST /V1/workflows/validate` and the edit form's "Refresh preview" button (see [Definition Format §Save-time validation](04-definition-format.md#save-time-validation)).

## Dry-run (synchronous preview)

Dry-run answers "what *would* this do to entity X, right now, before I enable it" — the immediacy complement to shadow mode's fidelity ([discovery](discovery/dry-run.md)). It is a **separate in-process walker** (`Model/DryRun/DryRunService` + `Walker` + `PathExplorer`); it does **not** run through the crash-safe `Executor`, add a simulation flag to it, or call `Executor::execute()`. Both walkers route over the one shared edge helper `Definition::getStepEdges()`, and a routing-equivalence conformance suite pins that they agree.

The walker reuses every production semantic component (`ConditionEvaluator`, `VariableResolver`, `DelayCalculator`, action `simulate()`) and owns only routing, time compression, and trace assembly. Semantics that differ from production, all deliberate:

- **Delays/waits never park** — they annotate the resolved resume time (same `DelayCalculator`, store timezone, max-delay clamp) and continue. Several waits on a path add up.
- **Waits explore both edges** (no event can arrive in-process): `on_event` and `on_timeout` both render; shared tails where they reconverge are emitted once (rejoin dedupe), and the walk is capped on **distinct** step visits.
- **Failures don't stop the walk** — a failed `simulate()`, or an unevaluable branch/switch condition, is flagged and the walk continues so every problem surfaces in one pass; steps reached only past a production-terminal failure are marked `production_stops_here`. An unevaluable branch/switch explores **all** edges (production would silently follow the false/`default` edge).
- **Secrets are redacted** — the walker's resolver is the `VariableResolverForDryRun` virtualType, so `{{ secrets.* }}` renders `***name***`, never the value (traces render in the browser and may persist).
- **Websites count** — a record of a website the workflow doesn't run for gives `DRY_RUN_OTHER_WEBSITE` and no steps, because a real run would never start (`Engine/WebsiteScope`, shared with the dispatcher).
- **Earlier steps count** — a step that builds on what an earlier one would have changed asks `SimulatedChanges` before it looks into the database, as the steps for tags and orders do: after "Hold Order", "Create Shipment" says that it would fail. Conditions see the fields an action named with `SimulatedChanges::setFields()`. A step that looked at a record an earlier step changes in a way the test can't know is marked `stale`, with a note that a real run can find something else.
- **The start counts** — a trigger source that implements `ChecksStartInterface` says why it wouldn't start with a record: "This cart was already ordered.", "This customer hasn't entered a date of birth.", "This order has no invoice that still has to be paid." The steps are shown all the same.
- **One sentence sums it up** — `TraceSummary` turns the trace into `result` (`runs`, `nothing`, `problem`) and `headline`, with the words `RunSummary` uses for a real run.
- **Values that only a real run knows**, such as the number of a new invoice, show as their name: `[Invoice number]`.
- **Own values** (`payload` of the editor's test) replace the record's: objects are merged, lists are replaced as a whole.

Dry-run is gated by its own ACL resource `MageOS_Workflows::dry_run` (which does **not** imply `::manual_run`), and is reachable via the admin edit-form "Dry run" button, CLI `workflow:run --dry-run` (saved workflows by id), and REST `POST /V1/workflows/dry-run` and `POST /V1/workflows/:workflowId/dry-run`.

**`mode` column.** `mageos_workflow_execution.mode` (`live` | `dry_run`, default `live`) marks persisted dry-run audit rows (admin dry-runs of *saved* workflows, on by default). It is a feature marker, **not** a side-effect predicate — a `mode=live` row under a shadow-status workflow still ran simulated; side effects remain governed by workflow status. Dry-run rows are pruned on a separate, shorter clock (see [15 — Operations](15-operations.md#retention--pii-pruning)).

## Crash safety and delivery semantics

Executions are **resumable and crash-safe**:

- State is in the DB *before* any side effect; consumer death mid-step = redelivery.
- Steps are marked `running` with a claim timestamp so a sweeper can fail-or-retry zombies.
- Actions should be idempotent where cheap; where not, **at-least-once is documented per action**. The dedupe key is always **execution UUID + step key** — fine enough that two comment steps in one workflow coexist, coarse enough that a redelivered single step still dedupes (add-comment pinned by `AddCommentTest`; email send logs the key before SMTP).
- By default a temporary failure is retried after 5, 30 and 120 minutes. An [HTTP step](07-actions.md#http-requests) can opt into a 24-hour window for retryable results. It keeps the original step start time and schedules at most 14 retries without sleeping in the consumer. Magento's queue drops a message whose consumer throws, so the execution is parked as `waiting` and the resume sweeper wakes it (`Model/Queue/RetryLater`). `step.attempts` counts the failures. In a loop, the loop itself is parked and goes on with the item and step it was at. All attempts of a run count as one failure for the circuit breaker, so a short outage doesn't turn workflows off. The first time a workflow waits after an error, the event `workflow_retry_started` puts one message in the admin and sends one email, at most once a week and again after a change. When the run fails for good, that is told as well.
- A run whose queue message got lost is **sent again** between 10 minutes and 24 hours after it was queued. Older ones wait for the merchant, see [Operations](15-operations.md#health-checks-reference). Only one process works on a run at a time, and a second copy of a message does nothing.
- Admins can **cancel** open executions and **retry** failed or cancelled ones (`Model/Execution/RunControl`). Cancelling is an atomic status change: a step that is running finishes, the next one doesn't start, and saving the execution never undoes it. A retry is a new execution of the live version from the first step with the original `context.trigger`, linked by `retry_of`. **Continue** goes on with the same execution at the step where it stopped, also with one that still waits for its next attempt, and moves it to the live version (`execution/retryNow` for one or for all of a workflow). Nothing is retried automatically after the last attempt.
- `waiting_for` says what a `waiting` execution waits for: `time`, `event`, `approval` or `retry` (the next attempt after an error).
- A record that is **deleted while its run waits** ends the run as `skipped`, with the reason at the step that would have come next: the customer who should get an email in three days may be deleted by then. Runs of a "… Deleted" trigger go on, their data was stored when they started, and so do runs for a record type without a hydrator.

## Aggregated (batch) workflows

An [aggregated workflow](discovery/batch-aggregation.md) (its `mageos_workflow.aggregation` column is non-null) collapses N events into **one** execution carrying a collection. The executor learns exactly one thing — tolerate `entity_id = 0` — and every other batch concern lives in save-time validation and the dispatch layer. Two modes: **collected** (the scheduler digests a query at a cadence, `module-workflows-scheduler`) and **window** (the dispatcher accumulates events into a batch that a one-minute flush sweep releases, with write-before-publish idempotency on the batch row).

**Paused shop.** While all workflows are paused ([Pausing all workflows](#pausing-all-workflows)) no batch is released.

**Honest cost.** Accumulation is *cheaper for the whole pipeline* (no execution rows, no per-event queue round-trips, one action run instead of thousands) but it is **not** cheaper per event: today the synchronous dispatch path never evaluates root conditions (that happens later, in the async executor), whereas an aggregated window workflow moves a snapshot-only rule-tree `validate()` into the notifier/dispatch hot path — a membership filter run *per event* during exactly the storms this feature absorbs. Snapshot-only evaluation is cheap and allocation-bound (zero queries, guaranteed by the save-time in-snapshot check), but it is *added* synchronous work. The win is downstream, not on the per-event dispatch cost. With `aggregate_suppressed_events` set, the trade is starker still: a bulk import that today hits a near-free "suppressed, return" path instead pays per-event membership + an insert — bounded and worthwhile for the workflows that want one digest out of a 12k-row import, but a trade, not a freebie.

## Pausing all workflows

`Model/Suppression/PauseSwitch` is one switch for the whole shop, with who used it last and when. `mageos_workflows/workflow/pauseAll` (`::enable`, POST `paused=1|0`) sets it. While it is on, nothing new starts: events and schedules are dropped and aren't made up for later, "Run now" is refused and digests wait. Runs that started before go on; `execution/cancelOpen` with `all=1` ends them.

The state is a flag (`flag` table) and not a setting, so consumers that run for hours notice it within 5 seconds. `mageos_workflows/general/suppress_all` still works in `app/etc/env.php` and with `bin/magento config:set`, and then has to be removed there. An upgrade moves a stored value into the switch.

`PauseSwitch::findPauseAt($time)` finds the pause something fell into, with its start, end and who paused: after the restart, the page of an order from that time can still explain why nothing ran. The last 100 pauses are kept.

## Scaling and sizing

Consumers scale horizontally and off-box exactly like async-events consumers — the same ops story clients already run.

Sizing reality: a single `workflow.execute` consumer comfortably handles **hundreds of executions/min** when Phase-1 evaluation dominates ([Conditions §Two-phase evaluation](06-conditions.md#two-phase-evaluation-the-eav-at-scale-answer)); the ceiling is action side effects (order save ≈ 100–300ms), which parallelize across consumers.

For day-to-day running — required consumers, cron, the `workflow:health` and `workflow:stats` commands, and remediation for each health check — see the [Operations Guide](15-operations.md).

## Loops

A `foreach` step (schema 5) runs the steps from `body` once per item, in the order of the list and one after the other, then the run continues at `next`.

One loop can contain a second level. For example, take one order at a time from a list of orders and use `item.lines` for its line items. The inner step can read `{{ loop.parent.increment_id }}` and `{{ item.sku }}`. Both positions start at 1 in messages. Use `{{ loop.parent_index }}` for the order and `{{ loop.index }}` for the line. After the inner loop, `item` is the order again and the inner loop's counts are available until the order ends.

- **Progress lives in the step rows.** While a loop runs, `current_step` stays on the loop and every step of every item gets its own row in `mageos_workflow_execution_step` with an `iteration` (0-based). After an interruption the executor looks up the last item, uses the stored results of its finished steps and carries on. Nothing that finished runs twice, and a step that was interrupted runs again with the same dedupe key: inside a loop it is `<uuid>:<step>:<iteration>`. An inner step also saves the zero-based `parent_iteration` and uses `<uuid>:<step>:<parent_iteration>:<iteration>`. This keeps the first lines of two orders distinct, even across a handover. Run `setup:upgrade` before starting workers after this update.
- **Long results are kept for a moment only.** The row of an item holds what later steps of the item need. Once the next item is done it's cut to what the page of the run shows (nine entries of a list, short texts); after the first 100 items only counts and other single values stay.
- **One failing item doesn't stop the others.** Its remaining steps are skipped, the failure is counted in the loop's output and listed under `errors` (the first 20). A failure marked retryable is tried once more right away. An action that implements `EndsRunInterface` (Fail this run) ends the whole run, and so does a `stop` step.
- **The circuit breaker counts runs**: one where no item of a loop succeeded counts as failed, although it goes on after the loop.
- **What counts as an item.** Of a configurable product or a bundle in an order or cart only the row the customer bought, not the products behind it: otherwise every step would run twice for it.
- **Limit.** `mageos_workflows/guards/loop_limit` defaults to 1,000. New loops created in the editor have **Stop if the list is too long** on. A longer list fails the run before the first item and skips the steps after the loop. A list exactly at the limit runs in full. Switch this off to process only the first items and then continue. Earlier definitions and API requests without `config.stop_on_overflow` keep that behavior. The loop reports how many entries it used and how many were available.
- **Inner lists share a second allowance** of the same size across one outer loop. A list that would exceed the remaining allowance fails the run before that list starts. Earlier work stays done. An individual line failure counts once toward the outer order's failed count, even if several of its lines failed.
- **Long loops hand over.** After five minutes the run continues in a new queue message, so other runs get their turn and RabbitMQ doesn't take the message back.
- **Which record an action works on.** Inside a loop, an action that needs an order, product, customer, cart or company works on the item's: the item itself when it came from a "Get data" action (`record_type`), or the one it names (`order_id`, `product_id`, `customer_id`, `quote_id`, `company_id`). The closest item that names the record wins, then the outer item, then the workflow's own record. When that record isn't there (the customer of a guest order, a deleted product), the step is skipped for this item and says why (`MissingRecordException`). Outside a loop the run fails instead.
