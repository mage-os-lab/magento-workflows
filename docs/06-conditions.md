# 06 — Condition Engine

## Generalizing `Magento\Rule\Model`

`salesrule`/`catalogrule` hardcode their condition classes. We introduce an entity-keyed pool:

```php
class WorkflowRule extends \Magento\Rule\Model\AbstractModel
{
    public function getConditionsInstance()
    {
        return $this->conditionPool->getCombine($this->getEntityType());
        // sales_order  => Condition\Order\Combine
        // customer     => Condition\Customer\Combine
        // quote        => Condition\Quote\Combine (hydrates via CartRepositoryInterface)
        // catalog_product => reuse patterns from CatalogRule Product condition
    }
}
```

Per-entity condition classes follow the `AbstractCondition` contract:

- `loadAttributeOptions()` introspects EAV metadata (attribute repository) + selected flat columns
- `validate(AbstractModel $model)` evaluates

**Custom EAV attributes appear automatically** — the differentiator vs. every payload-JSON engine, and it costs nothing because CatalogRule's Product condition already demonstrates the pattern.

### Cross-entity traversal

Via child combines: an Order combine exposes a "Customer" subtree (hydrates via `order.customer_id → CustomerRepository`) and an "Items" subtree with ANY/ALL semantics over `OrderItemInterface` (the pattern exists in `SalesRule\Model\Rule\Condition\Product\Found`).

### Related-entity conditions (the relation registry)

Beyond the hardcoded `customer_id` FK, cross-entity traversal is generalized through a
**relation registry** (`RelationInterface` + `RelationPool`, DI-registered exactly like actions —
[entity cross-referencing](discovery/entity-cross-referencing.md)). One generic child condition,
`Condition/RelatedEntity/Combine`, is offered under every root combine whose entity type has a
registered relation (Order, Quote, Customer in the seed set — **not** Product, which sources
none):

- **Value = EXISTS / NOT EXISTS** (borrowed from the order-items `FOUND`/`NOT FOUND` pattern). The
  flagship guest check is literally: Order → *a customer account matching the order email* →
  **NOT EXISTS**.
- **Child conditions** run against the resolved target entity, reusing the target's own leaf
  classes (Customer `Attribute` with EAV auto-discovery and order-history aggregates included), so
  "…EXISTS **and** its `orders_count` ≥ 3" works day one. Resolution is `resolveIds()` →
  `getEntity(target, id)` → `propagateHydrationKeys()` — the existing primitive, fed by the
  registry.
- **Cardinality `many`** adds `ANY` / `ALL` / `NONE` over the resolved id list (`customer.open_orders`,
  `order.orders_by_email`).
- **NOT EXISTS forbids children** — a **hard save error**. The two operators stop being complements
  once children exist ("exists but children fail" makes *both* false), so "NOT EXISTS a customer
  with `orders_count` ≥ 3" would silently never match whenever any unqualified customer exists.
  Express the negation as `NONE` under `EXISTS` instead.

**Seed relations:** `order.customer` (the FK, re-expressed), `order.customer_by_email`,
`quote.customer_by_email` (both website-scoped per `customer/account_share/scope`),
`order.orders_by_email` (self + canceled excluded, newest-first), `customer.open_orders` (state in
{new, processing, holded}). The pool is enumerable at `GET /V1/workflows/meta/relations`.

**Cap & honesty (`mageos_workflows/guards/relation_cap`, default 100):** a to-many relation is
capped at resolution. `ANY`/`NONE` evaluate the first N and log — a match in the first N is a real
match. `ALL` over a *truncated* set is unknowable and **fails toward false with a warning**
(correctness over convenience). Resolver errors and unresolvable website scope also fail toward
false and never abort the execution.

**Phase discipline:** a `RelatedEntity` node needs the DB by definition, so any tree containing one
classifies `needs_hydration` — the `AttributeClassifier` gained node-type awareness precisely
because a childless `NOT EXISTS` references zero attributes and would otherwise read as zero-query.
Relation subtrees are never expressible as a `SearchCriteria`; scheduled workflows whose conditions
hinge on a relation fall back to load-and-filter (evaluated per candidate). `revalidate_entity: true`
after a delay re-resolves the relation — the guest may have registered *during* the wait.

### Entity roots and attribute coverage

- **Four roots**: `sales_order`, `customer`, `quote`, `catalog_product`. Quote is a first-class root (`Condition\Quote\Attribute` + `Combine`, `QuoteHydrator` via `CartRepositoryInterface`) — "cart total > $100" on `quote.abandoned` needs no workaround.
- **Order attributes** include addresses (`billing_` / `shipping_` country, region, postcode, city), `order_currency_code`, `discount_amount`, `total_paid`, `total_due`, `is_paid` (nothing is due any more), `total_refunded`, and `customer_is_guest` alongside the totals/status basics.
- **Customer order-history aggregates**: `orders_count`, `lifetime_sales`, `avg_order_value`, `last_order_at`, `days_since_last_order`. These are never in the trigger snapshot — `CustomerAggregateProvider` computes them from `sales_order` on demand during the Phase-2 hydration pass (the save-time classifier marks them `needs_hydration` automatically), so they cost zero queries unless referenced. When an aggregate value is absent, only the negative operators (`!=`, `!{}`, `!()`) can match — fail-toward-false; a customer with zero orders has `orders_count = 0` but *no* `last_order_at` / `days_since_last_order` (there is no "days since" of nothing).
- **Guests**: the conditions of the *Customer* group also work for an order or a cart without an account. Known are the email address, the name, the group (`NOT LOGGED IN`) and, by the email address, the orders and the newsletter on the website of the order (`GuestAggregateProviderInterface`). Whatever only an account has never matches, not even with *is not*. The report says both: "2, found by the email address of the guest", "a guest without an account".
- **Trigger Data** (only in existing workflows; new conditions use *Any other value*): a generic leaf matching any dot-path into the raw trigger payload — `from_status` / `to_status` on `sales.order.status_changed`, `from_group_id` / `to_group_id` on `customer.group_changed`, nested paths like `payment.method` or `items.0.sku`. Snapshot-only *by design* (transition metadata exists only in the payload; re-hydrating the entity could never produce it); a missing path resolves to null, matched only by the negative operators.
- **Any other value** (`CompareValue`): any variable of the run (`item.qty_ordered`, `trigger.grand_total`, `steps.find.count`) against a value or another variable (`{{ trigger.subtotal }}`). It works for every record type and is the way to look at the current item inside a [loop](08-execution-model.md#loops). Two numbers compare as numbers, two dates as dates (`2026-12-24` means the whole day, `-30 days` works too), everything else as text without regard to case. Codes that only look like numbers stay codes: SKU `0123` is not `123`. Lists know `contains` (for records: in any of their fields) and `is empty`. A tree of only such conditions never loads the entity again.
- **Tags** (`workflows-tags`, on orders, customers and products): `()` contains any of, `{}` contains all of, `!()` contains none of, with a comma-separated list. Upper and lower case don't matter. "Get data" and schedules look the tags up in the database. An aggregate gets this comparison by using the input type `tags`; its value is a text like "VIP, Gift wrap" (`Model/Rule/NameList.php`). A schedule finds its records through a `RecordIdFilterInterface` (`ConditionToSearchCriteria`, argument `idFilters`), which returns the matching IDs as a subquery.
- **No value, no match**: a condition that compares with nothing never matches, whatever the comparison is, and "none of these applies" doesn't turn that around. This also counts for a variable that turns out to be empty. A workflow with such a condition can't go live (`ConditionValuesCheck`); the same goes for a text where a number or date belongs. To find records without a value, use *is empty* and *is not empty* (`empty`, `!empty`), which every field has except yes/no. Before, people wrote "coupon code is (nothing)": the patch `NameEmptyConditions` turns that into *is empty*. A group nobody has put anything into is ignored.
- **Another value instead of a fixed one**: the value of any condition may be a variable, such as *Amount Paid is at least* `{{ trigger.grand_total }}`. Stored keys can't be used here.
- **Choices**: a field with a fixed set of values offers them by name: status, payment and shipping methods, countries, currencies, groups, stores, yes and no. Regions are a text with suggestions (`SuggestsValuesInterface`), because Magento doesn't know those of every country. An aggregate names its choices with `options` in its metadata. In tests and runs, prices, dates and choices appear as in the admin.
- **Words**: `Model/Rule/Operators.php` has the names of all comparisons and which ones make sense for which kind of field. A stored condition may use one that is no longer offered; it keeps working.
- **Dates** are compared by day in the time zone of the shop, everywhere: an order placed at 23:30 UTC on December 20 is from December 21 in Berlin. A stored day without a time, like a birthday or the start of a special price, stays that day.
- **Relative date values**: date-type conditions accept expressions like `'-30 days'`, resolved against *now* at evaluation time — never frozen at save. The two canonical readings: `created_at <= '-30 days'` = created at least 30 days ago; `created_at >= '-30 days'` = created within the last 30 days. In the editor this is a number and "days ago", or a day from the calendar, and the comparisons of dates have their own words: *is after*, *is before*.

## Two-phase evaluation (the EAV-at-scale answer)

The identified primary risk is hydration cost per event. Mitigation is structural, not tuning:

**Phase 1 — snapshot pass (cheap, no DB):** evaluate against the trigger payload wrapped in a `DataObject`. At workflow save time, statically analyze the condition tree: every attribute it references is classified `in_snapshot` or `needs_hydration` (the trigger's declared service class defines the snapshot shape). If all attributes are in-snapshot — the common case: totals, status, group id, SKUs — evaluation completes with **zero queries**.

**Phase 2 — hydration pass (lazy, scoped):** only if the tree references out-of-snapshot attributes, hydrate exactly the entities needed via the trigger's `resolver` (repository-backed, per-execution identity map). Short-circuit combinator evaluation ordering: in-snapshot conditions first, hydration-requiring conditions last, so an early `false` under ALL never touches the DB.

**Workflow index:** active workflows keyed by event name are held in a config-style cache (invalidated on save), so the dispatcher's "any workflows for this event?" check is an array lookup, not a query.

> A store firing 50k events/day with three workflows on `sales.order.created` does three snapshot evaluations per order and typically zero hydrations.

## Delay semantics

After a delay, the world has moved. When a run goes on after a `delay`, a `wait` or an `approval`, or is tried again after an error, `FreshData` loads the record again. Everything after that sees it as it is now: conditions, texts and actions alike.

- What only the event knows stays: `trigger.from_price`, `trigger.comment`, `trigger.shipment`. The run notes these fields when it starts (`workflow.event_fields`). A value the record no longer has, such as a special price that ended, is empty.
- By default a list keeps its membership. The shop reloads the records that a Get step found and those of a digest, leaving out deleted records.
- When a timed delay [uses published changes](08-execution-model.md#published-changes-during-a-delay), earlier lookups, reports and list totals expire. Repeat the lookup or calculation after the wait to use current figures.
- If the record of the run was deleted, the run ends there.

`revalidate_entity` on `branch` and `switch` (default `true`) also loads the record for that one check. It matters if an earlier step of the same stretch has changed it.

## Condition editing UI

The canvas edits condition trees in a panel whose primary editor is a
**metadata-driven tree builder** (docs/11-admin-ui.md §v2). The server is the single authority:
`ConditionMetaProvider` (core) projects each condition class's existing rule-model contract —
`getNewChildSelectOptions()`, `loadAttributeOptions()`, `getInputType()`,
`getValueSelectOptions()`, operator sets, `RelationPool` relations, aggregate attributes — into
a per-node-type JSON feed at `mageos_workflows/data/conditionMeta` (`::view`). A condition class
registered through `ConditionCombinePool`/`ConditionLeafPool` therefore appears in the builder
with no client change; a node type the provider cannot describe renders read-only and its JSON
round-trips verbatim. Saving the workflow checks the trees. The canvas reaches all three homes of a tree: branch steps, individual switch cases
(`cases[].conditions_serialized`), and the workflow root; the step's shared `revalidate_entity`
flag is edited in the same panel. Raw JSON editing remains behind the "Edit as JSON" toggle.
