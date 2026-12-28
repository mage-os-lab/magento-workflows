# 05 — Trigger Layer

Three trigger types share one dispatch path: **event** (async-events notifier), **schedule** (cron + query), and **manual** (grid mass-action / CLI). All spawn identical executions through the same dispatcher.

## Incoming messages

The optional [Incoming Webhook module](23-incoming-webhooks.md) registers `webhook.received`. The sender
signs the destination, store and data. A message reaches one workflow directly. The run still uses the
standard queue, pause, scope and duplicate checks. Select a connection by name in `trigger_config.connection`.

## Event triggers — ride the async-events notifier seam

`mageos-async-events` delivers events to destinations via **notifiers** resolved from subscription `metadata` (upstream ships `http`; the pool is a DI array keyed by the metadata value). We add one under the key `workflow`:

```php
// Verified against mage-os/mageos-async-events @ b249976
// (Service/AsyncEvent/NotifierInterface.php). The subscription is the real
// AsyncEventInterface (not AsyncEventDisplayInterface) and the event is a
// CloudEventImmutable; the return narrows ResultInterface to NotifierResult.
class WorkflowNotifier implements NotifierInterface   // metadata: "workflow"
{
    public function notify(AsyncEventInterface $asyncEvent, CloudEventImmutable $event): NotifierResult
    {
        // Workflow id rides in the recipient marker "workflow:<id>" (there is no
        // arbitrary subscription-data bag on AsyncEventInterface); the trigger
        // snapshot is the CloudEvent payload $event->getData().
        return $this->dispatcher->dispatch(
            $this->extractWorkflowId($asyncEvent), $event->getData()
        );
    }
}
```

Turning on an event workflow creates a hidden Async Events subscription. Its `event_name` is the trigger reference, `metadata` is `workflow` and `recipient_url` is `workflow:<id>`. Changing the trigger creates a separate subscription because the event on a subscription is fixed. Turning off the workflow deactivates its subscription.

- Async Events delivers the trigger and tracks delivery attempts. Check its event log if no workflow run appears. Once dispatch succeeds, use the [run history](09-scope-acl-observability.md#observability) to investigate individual steps.
- The **payload arrives pre-hydrated** by the event's declared service class (`OrderRepositoryInterface::get` etc.) — the same snapshot an HTTP subscriber would get. This becomes the trigger snapshot placed into execution `context.trigger`.
- **Trigger coverage = `async_events.xml` definitions.** `mageos-common-async-events` covers the basic events. The domain packs publish the rest themselves, because they know things a reloaded record doesn't, such as the old status. The complete list with labels and fields is in the `workflow_triggers.xml` files. See [which records to test](22-merchant-automation.md) when choosing a start. Cart abandoned¹ and stock changes² come from detectors.

¹ Cart abandonment isn't an event — it's a query ("quote updated > N hours ago, no order"). Every 10 minutes `AbandonedCartDetector` publishes `quote.abandoned` for the carts that got that old since its last run, so it doesn't matter how many carts there are, and a workflow that is switched on leaves old carts alone. The number of hours is a setting of each workflow; `mageos_workflows/scheduler/abandoned_hours` counts for those without one. The event goes out once per cart and number of hours that enabled workflows ask for, with the number as `hours`, and `WorkflowNotifier` starts only the workflows it is meant for. Other subscribers get all of them. `sales.invoice.unpaid` works the same way, with `days`.

² Same answer for stock: orders, imports and integrations write it without saving a product. Every minute `StockChangeDetector` compares the stock index, minus the reservations of multi source inventory, with `mageos_workflow_stock_state` and publishes `inventory.quantity_changed`, `inventory.stock_threshold_crossed` (once for each number that workflows ask for; `mageos_workflows/scheduler/stock_threshold` counts for those without one), `inventory.out_of_stock` and `inventory.back_in_stock`. So the quantity is what can still be sold, an order changes it before it ships, and every stock of multi source inventory is checked. Changes within a minute count as one. Without an enabled workflow on one of the four it does nothing.

Products also change without being saved. The mass actions of the product list (status, attributes, websites), `POST /V1/products/base-prices` and `/V1/products/special-price` publish `catalog.product.updated`, `price_changed` and `status_changed` once per product that really changed (`ProductChanges`). `POST /async/bulk/V1/products` saves each product, so nothing special is needed. Imports: [Operations](15-operations.md).

**Prices are what customers pay.** `catalog.product.price_changed` covers the price and a special price that is set, changed or removed, with what customers paid before and pay now as `from_price` and `to_price`, and the price without the special one next to them (`CustomerPrice`). `catalog.product.sale_started` goes out when a product gets a special price that is valid now, and when one begins on its date: `SaleDetector` runs every hour and looks once per website after midnight there, only for special prices whose first day has come. It starts a workflow once per product and special price. Variants aren't products to customers, so the event is about the product they belong to, once a day at most, and it names a price only if all variants cost the same. Price rules of the catalog and prices for groups count for neither.

There is no separate owner field: the `workflow:<id>` recipient URL **is** the ownership marker. `SubscriptionOwnershipPlugin` refuses mutation of any subscription whose incoming *or* persisted recipient carries the `workflow:` prefix, covering the async-events admin UI and REST API ([Security §Subscription ownership](10-security.md#subscription-ownership); pinned by `WorkflowNotifierTest` and `SubscriptionOwnershipPluginTest`).

Wait steps (definition schema 2) add a second class of hidden subscription: one per waited-on event, recipient `workflow:<id>:wait:<event>`, reconciled at workflow save time. These deliver to `Dispatcher::resumeWaiting()` — waking parked executions for the matching entity — rather than spawning a fresh dispatch, and they exist independently of the workflow's own trigger type: a schedule- or manual-triggered workflow with wait steps still needs its wait events delivered ([Execution Model §Wait steps](08-execution-model.md#wait-steps-schema-2)).

### Publishing an event

`EventPublisher` (triggers-core) sends the packs' own events. It does nothing if no enabled workflow uses the event, so observers call `publishSafely()` with a callback that collects the data only when it's needed.

- **After the commit.** Events published during a save, upstream ones too, go out once the database transaction is committed. A failed checkout or save starts nothing, and the workflow always finds the saved record.
- **The data arrives as published.** Upstream reloads the record in the queue; `QueuedEventPlugin` delivers what `EventPublisher` got instead.
- **Once per change.** Every event has an `event_id`. A record saved twice in one request counts once. Upstream events ("Order Updated", "Customer Logged In") only carry the record as it is when the queue delivers them, so two of them with the same data within a minute count as one.
- **Deleted records** can't be loaded any more. `RecordDeletedObserver` sends their fields along with `is_deleted`, and conditions use those. "Customer Deleted" sends the ID, group and website only.
- **No record.** A trigger with `entity="none"` ("Workflow Failed", "Customer Deleted") starts a workflow without a record. Conditions can use the trigger data.

### Order deletion

Use **Order Deleted** to tell another system to remove an order reference. For a refund or a
cancellation, choose the corresponding sales event instead. Canceling an order keeps the order
in the shop.

1. Choose **Order Deleted** and add **Write to Run Log**.
2. Enter `Order ID {{ trigger.entity_id }} was deleted`. This is the internal order ID. The
   storefront order number, customer, items and totals are unavailable after deletion.
3. Choose **Test**. The preview uses example ID `123` without reading or deleting any order.
   There is no live record to select for **Run now**.

The Sales package listens for Magento's order deletion lifecycle, including a deletion through
the order repository. It checks the stored order ID and store view inside the transaction and
queues the event after commit. A rollback, deleting a missing record and direct SQL changes do
not trigger a run. Workflows adds no way to delete orders.

The event is `sales.order.deleted`. The `deleted_order` record type requires permission to view
orders and keeps steps that need a live order out of the workflow. The store ID routes delivery
to the right website. An event ID distinguishes a new delivery from a retry.

### Customer segment changes

Choose **Customer Joined Segment** to start a workflow once when a buyer qualifies. For example, to
notify the team after a second purchase, choose **New segment**, select **Repeat buyers**, pick the
website and save the segment. Then add **Send Internal Email** and choose a staff recipient. If you want
to notify the team after **every** subsequent purchase, start with **Order Created** and
[check membership](07-actions.md#check-a-customer-segment) instead.

You can also [ask MAGO to suggest the conditions](21-ai-assisted-authoring.md#ask-for-a-customer-segment).

Choose **Customer Left Segment** to do the reverse. For example, when a customer buys again after
90 days, remove a tag used for follow-up calls. Joining a segment does not grant consent for marketing.

- The first check after switching on records the existing members silently. Later checks run about
  every five minutes with Magento cron. A customer who leaves and returns between checks counts as
  unchanged. A change of date alone can qualify someone, even without an account or order update.
- Each change starts one run for the customer on the store view of the account, so emails use its
  language. If that store view is on another website or switched off, the default store view of the
  segment's website is used. A large change queues up to 200 runs per workflow per minute. A later check cancels pending notifications that no
  longer apply. Account deletion clears membership without starting a leave run.
- Switching off discards membership and any changes awaiting dispatch. Switching between live and
  shadow mode, changing the event or selecting another segment starts with a fresh first check.
  Editing the name or actions keeps the existing membership.
- Choose a website included in the workflow. The same [rules and permissions](07-actions.md#check-a-customer-segment)
  apply as for the membership step. Use a separate workflow for each segment. These events cannot
  resume a wait, fan out over related records or use a batch trigger.

Developers can use `customer.segment_joined` or `customer.segment_left` with the `customer` entity.
Set `trigger_config.segment` to a saved segment code from this shop. The customer module shares one
membership query across workflows due for the same segment. It stores identifiers and delivery state
per workflow, without copying customer profiles. No segment query runs on checkout.

### Tags

`module-tags` dispatches the Magento event `mageos_tags_changed` once a change is committed, with the record type and the tags added and removed per record. `workflows-tags` turns it into `sales.order.tag_added`, `customer.tag_added`, `catalog.product.tag_added` and their `tag_removed` counterparts: one event per record and tag, no matter if the tag came from the admin page, a mass action, REST or another workflow. Adding a tag the record already has starts nothing. `{{ trigger.tag }}` is the tag of the event, `{{ trigger.tags }}` lists all of them. Renaming, merging or deleting a tag on the page Tags isn't a change of the records and starts nothing.

### No circles

A workflow can cause the event that starts it again. The queue message carries the chain of workflows that led to an event, and a workflow runs at most `mageos_workflows/guards/loop_guard_depth` times (default 1) per chain. For the same record it runs once in a chain, whatever that setting is: five workflows that add a comment whenever an order gets one make five runs. Only a run whose conditions match counts (`Engine/ChainGuard`). The tag triggers run once for each tag of the record, also when one step adds several: their events carry the tag as `event_part`. Suppressed runs are logged as `loop_suppressed`. Stock changes are found by a cron job that doesn't know the chain, so the action Set Stock leaves it in `mageos_workflow_stock_state` (`StockChangeOrigin`). "Workflow Failed" goes further: a failed run of a workflow with this trigger never publishes the event.

### Trigger metadata

Trigger metadata for the UI (labels, entity type, payload hints) is declared in `workflow_triggers.xml`:

```xml
<trigger event="sales.order.created" entity="sales_order"
         label="Order Created" group="Sales"
         resolver="MageOS\Workflows\Model\Resolver\OrderResolver"/>
```

A trigger that depends on a setting says so with a `<setting>`. While it is on, the editor shows the note with a link to it:

```xml
<setting path="mageos_workflows/general/suppress_bulk_imports"
         note="Products from an import don't start it." translate="note"/>
```

With `field`, each workflow can have its own whole number, and the editor asks for it in the start. It is stored as `trigger_config.<field>` in the definition, and the setting of the shop is the default. The publisher asks `EventPublisher::getWantedNumbers()` which numbers are needed and sends the event once for each, with the number in its data under the same name:

```xml
<setting path="mageos_workflows/scheduler/abandoned_hours" fallback="4"
         field="hours" max="720" label="Hours since the last change of the cart"
         summary="Cart left for {hours} hours" summary_one="Cart left for 1 hour"
         translate="label summary summary_one"/>
```

The `resolver` is the repository-backed hydration entry point used by the condition engine's Phase-2 pass ([Conditions §Two-phase evaluation](06-conditions.md#two-phase-evaluation-the-eav-at-scale-answer)).

### Adding a record type

Simple records need no code beyond their conditions; `workflows-cms` is a complete example:

1. An `<entity>` with labels and samples in `workflow_triggers.xml`.
2. A virtual type of `CollectionRecordSource`, registered as hydrator and as recent-record provider.
3. A `Combine` and a `Field` class that extend `Model/Rule/Condition/Record/AbstractCombine` and `AbstractField`, and the label in `EntityTypeMetadataProvider`.
4. The triggers. `RecordCreatedObserver` and `RecordDeletedObserver` publish "created" and "deleted" for any model.

### `trigger_ref` is validated at save

`trigger_ref` used to be free text: a typo'd cron expression or an event nobody dispatches saved cleanly and the workflow simply never ran — visible only as a cron-log line, or not at all. Two checks in the [save-time validation pipeline](04-definition-format.md#save-time-validation) now judge it:

- **Missing ref** (event or schedule type, blank `trigger_ref`) — **error**. There is nothing to subscribe to or evaluate.
- **Unregistered event** (event type, ref absent from `workflow_triggers.xml`) — **warning**, never an error. The registry is UI metadata, not the dispatch authority: a third-party module may publish an event it never declared, and the workflow will still run when it does. The admin just cannot show a label or payload hints.
- **Incomplete or invalid schedule** (`SCHEDULE_INVALID`) — **error** in plain words, e.g. "Choose at least one weekday." The check ships in `workflows-scheduler`, which owns the `dragonmantank/cron-expression` dependency, and appends itself to the engine's check pool from its own `di.xml`.
- **Schedule without a run in the future** (`SCHEDULE_OVER`) — **warning** while the workflow is off, **error** when it is switched on.

Because these read the trigger columns rather than the definition, the save-validation gate widened accordingly: validation re-runs when the definition, conditions, fan-out clause, **or** `trigger_type` / `trigger_ref` / `entity_type` differ from the stored row. Status-only saves (mass enable/disable) still skip it, so a workflow whose action module was uninstalled can always be turned off. The same findings come back from `POST /V1/workflows/validate` and the canvas/preview validate controllers, which pass the trigger fields into the same pipeline.

### Trigger-level fan-out

An event trigger can optionally declare a **fan-out** clause (`fan_out` = `{relation, cap}`): one event on the source entity expands, in the notifier, into N ordinary single-entity executions — one per member of a declared relation (e.g. *customer group changed → each of the customer's open orders*). The workflow's entity type is the relation **target**, so its conditions and actions author naturally against each fanned-out entity; the causing event is recorded in each child's `origin` context ([Definition Format §Trigger payload context](04-definition-format.md)). Schedule-type triggers cannot fan out (they already fan out over their match query). See [discovery/fan-out.md](discovery/fan-out.md) and the ops [Fan-out section](15-operations.md#fan-out).

## Scheduled triggers (`workflows-scheduler`)

### When

`trigger_ref` holds a cron expression or a list of rules:

```json
{"rules": [{"every": "week", "days": [1, 5], "at": "09:00"}, {"every": "once", "date": "2026-12-24", "at": "18:00"}],
 "until": "2027-01-31"}
```

| Field | For | Meaning |
|---|---|---|
| `every` | | `once`, `hour`, `day`, `week` or `month` |
| `at` | all but `hour` | `HH:MM` |
| `minute` | `hour` | 0 to 59 |
| `date` | | the date for `once`; for the others an optional start date |
| `days` | `week` | 1 = Monday to 7 = Sunday (0 is Sunday too) |
| `day_of_month` | `month` | 1 to 31; short months run on their last day |
| `interval` | all but `once` | every N hours, days, weeks or months. Hours count from midnight, the rest from the start date |

Several rules are several schedules; rules that meet give one run. `until` is the last day.

Times are on the clock of the store: the default store of the workflow's first website, else the default configuration. A daily, weekly or monthly rule runs once per date even when the clocks change: a time that is skipped in spring runs an hour later, a time that comes twice in autumn runs the first time only. Every hour means every real hour. Cron expressions follow the same rules.

`Model/Schedule.php` does the calculation, `Model/ScheduleDescriber.php` puts it into words, and `GET mageos_workflows/data/schedulePreview?trigger_ref=…` returns both with the next five runs.

The next run is planned in advance (`mageos_workflow_schedule_state.next_run_at`) when a workflow is switched on or gets another schedule. The cron (every minute) starts what is due and claims it with one atomic `UPDATE`. So:

- A late cron still runs what it missed, once, and then goes on as planned.
- Two cron processes never start the same run twice, and `once` runs exactly once.
- Runs that were due while a workflow was switched off are not made up.

### For what

- **Without a record** (`entity_type` = `none`): the workflow runs once. Its steps fetch the data they need. Conditions can use the trigger data. There is no event to wait for, so `wait` steps are rejected (`NO_RECORD_WAIT`). Manual workflows can run without a record too, event workflows only if their trigger has none (`NO_RECORD_EVENT`).
- **For each matching record**: every record that matches the conditions gets one run, ever. Records that had theirs are kept in `mageos_workflow_schedule_match` and left out of the query, so a record that only starts to match later is still found. `ConditionToSearchCriteria` lets the database do the filtering where it judges a condition exactly like the condition classes do; the rest is checked before a run starts.

Both know `{{ trigger.scheduled_at }}` (the planned time) and `{{ trigger.last_run_at }}` (the previous run), on the store's clock.

**Guard rails:** at most 5,000 runs per schedule (`mageos_workflows/scheduler/match_cap`), the rest follows with the next one. When the database can't check the conditions, the newest 50,000 records are looked at and a warning is logged. Workflows from before the match table keep their watermark as a starting point.

### Aggregate (batch) triggers

The inverse of fan-out: an aggregation clause (`aggregation` = `{mode, …}`) collapses **N events into one digest execution** rather than dispatching per entity. Two modes ship: **collected** — a scheduled sweep runs the condition tree as a query and emits a single execution carrying the whole matched collection; and **window** — an event-window accumulator appends matching events to an open batch and flushes it on a cron/interval boundary. The batch execution carries the collection in `context.trigger.items` (rendered with the `count`/`pluck`/`join`/`table`/`json` collection formatters) and shows `entity_id = 0`. See [Execution Model §Aggregated (batch) workflows](08-execution-model.md) and [discovery/batch-aggregation.md](discovery/batch-aggregation.md).

## Manual triggers

- Admin mass-action on order/customer/product grids ("Run workflow…")
- `bin/magento workflow:run <id> --entity-id=…`

Spawns a standard execution with `trigger_type=manual` recorded. This doubles as the developer test harness during development and the merchant's test harness after.

Manual mass-run is guarded: confirmation modal with matched-count preview, at most 50 records at a time, a dedicated ACL resource, and a full audit log entry ([Security §Manual mass-run](10-security.md#manual-mass-run)).
