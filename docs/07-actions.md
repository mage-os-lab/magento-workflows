# 07 — Action Framework

## Contract

```php
interface ActionInterface
{
    public function execute(ExecutionContext $ctx, array $config): ActionResult;
    // ActionResult: status, output (merged into context as steps.<key>), retryable flag
}

interface ActionMetadataInterface   // drives UI form generation
{
    public function getCode(): string;          // "order.add_comment"
    public function getLabel(): string;
    public function getGroup(): string;         // Sales / Customer / Catalog / Notify / Flow
    public function getApplicableEntities(): array;
    public function getConfigForm(): array;     // declarative field defs -> dynamicRows fieldset
    public function getAclResource(): ?string;  // gate who may *author* this action
}
```

Two optional interfaces complete what the editor shows: `DescribesActionInterface::getDescription()` says in one sentence what the action does (`AbstractAction` returns an empty text, override it), and `DescribesOutputInterface::getOutputFields()` names the values later steps can use. A third one, `SummarizesResultInterface::summarizeResult()`, says in a few words what a finished step did ("Put on hold", "Email to anna@example.com: Your order"). Lists of runs and the result of a test show it instead of the name of the step. An action that works with a service, such as Slack or an AI provider, says with `NeedsSetupInterface::getMissingSetup()` what isn't set up yet, so templates can tell before somebody picks them.

Settings that can never work keep a workflow from going live. In the form, `'format' => 'emails'` marks a list of email addresses, and `'record' => 'catalog_product'` a field that is only needed when the workflow has no such record (`without_record` is the message then). Everything else is up to `ChecksConfigInterface::findConfigProblems()`, which gets the settings as they are stored and must not contact anyone.

A step is called what it does. When a field of the form, or one of its options, has a `step_title`, lists and the canvas show that instead of the label of the action: "Disable Product", or "Set Stock to 7" for `'step_title' => __('Set Stock to %1')`. The first field with a value counts. A value that is only known when the workflow runs keeps the label.

Registered via `di.xml` type-array into `ActionPool`. A third-party module = one class + one `di.xml` entry + optional `workflow_triggers.xml`. **That *is* the connector SDK** — no new plumbing concept required.

**Accounts of other services.** A package that needs one registers a `ConnectionTypeInterface` in `Model\Connection\ConnectionTypePool`: label, how to get the access, and `check()`, which asks the service. The page **Connections** does the rest. The action marks the setting that names the account with `'connection' => '<type>'`; its value is `<name>` or `<name>/<whatever the step needs>`. With that, the page knows which workflows use the account, and a workflow can't be switched on without it. Read the access with `ConnectionStore::getValue()`. Examples: `workflows-slack`, `workflows-google-sheets`.

**Relation packs (same shape).** Cross-entity *relations* extend the same way: implement
`RelationInterface` (`getCode`/`getLabel`/`getSourceEntityType`/`getTargetEntityType`/`getCardinality`/`resolveIds`)
and add one line to the `RelationPool` type-array in `di.xml`. The relation then appears
automatically in every root combine of its source entity, in the classifier's hydration-forcing
set, and at `GET /V1/workflows/meta/relations` — no core change. Examples: B2B `company → users`,
an RMA module's `order → returns`. Resolve via repositories/`SearchCriteria`; `resolveIds()` is
called only through `RelationContext` (which supplies memoization, website scoping, the resolution
cap, and fail-toward-false), so never call it directly. See
[entity cross-referencing](discovery/entity-cross-referencing.md).

An optional `simulate()` interface is added to the contract in v1 (as an optional interface) so the core library is ready for shadow mode and dry-run ([Admin UI §Shadow mode](11-admin-ui.md#shadow-mode-v1-nearly-free)).

## Core library (v1, `workflows-actions-core`)

| Group | Actions |
|---|---|
| Sales | add order comment · set and clear an order field · change order status² · hold/unhold · flag as suspected fraud and clear it · create invoice (capture online/offline) · create shipment³ · create shipping label · create credit memo (offline, full or partial)³ · add tracking number · cancel order · send order email · send payment reminder |
| Customer | change group · set and clear an attribute · change the internal note · subscribe/unsubscribe newsletter · anonymize⁴ · delete⁴ · add to segment (Commerce) |
| Catalog | set and clear a product attribute · enable/disable product · set categories · set special price · assign websites · set related products · set stock⁵ · delete product⁹ · set or clear a category attribute · create attribute⁹ |
| Shop | set and clear a custom variable · create and delete a URL redirect · call the Mage-OS API ([below](#calling-the-mage-os-api)) |
| Marketing | create coupon code from a cart price rule (it must be active and not over). `once_per`, usually the email address, gives everybody only one code per workflow: the step is skipped for the second one, and `coupon_code` stays empty. Only a hash of the address is stored (`CouponRecipients`) |
| Tags (`workflows-tags`) | add and remove order, customer and product tags · set and clear a custom order field |
| Notify | send email⁶ · send Slack message ([`workflows-slack`](#slack)) · add row to Google Sheet ([`workflows-google-sheets`](#google-sheets)) · **send HTTP request** ([below](#http-requests)) · add admin notification |
| Get data | orders · customers · products · carts · invoices · shipments · stock · inventory sources · categories · cart price rules · CMS pages · CMS blocks · websites · store views · sales figures ([below](#get-data)) |
| AI ([`workflows-ai`](#ai)) | generate text · ask AI |
| Flow | delay · stop · save a value for later steps · calculate⁷ · count · sum · write to run log · fail this run⁸ |

² Status transitions are validated against the state machine — reuse `Magento\Sales\Model\Order` guards; an invalid transition = step failure, not silent corruption.

³ Same guard philosophy: `order.create_shipment` (`ShipOrderInterface`) is gated by `canShip()`, `order.create_creditmemo` (`RefundOrderInterface`) by `canCreditmemo()` — but the two outcomes differ. What is already so (everything shipped, invoiced or refunded, the order already on hold or canceled) returns `skipped` with the reason, and the run goes on. That also makes the actions safe under at-least-once delivery. What can't be done (the order is on hold, canceled or under payment review) is a step failure, and the steps after it don't run: nobody gets an email about a cancellation that didn't happen. `order.cancel` releases an order on hold first. A step whose email couldn't be sent fails, too, although its invoice, credit memo or comment exists. Pinned by `CreateShipmentBehaviorTest`, `CreateCreditmemoTest`, and `CreateInvoiceTest`. With several inventory sources, `source_code` picks the one to ship from; empty lets the shop choose, and orders for in-store pickup leave from the customer's pickup location. The output names the source either way.

Steps that must not happen twice use `MageOS\Workflows\Model\Action\OnceGuard`, a table that also survives a killed consumer and an emptied cache. Comments and refunds are stored in the same transaction as their entry, so a redelivery adds them exactly once. Emails, Slack messages, rows in a Google Sheet, labels and online payments are entered before they start: after a crash nobody knows whether they went out, so they aren't repeated. Several runs that invoice, ship, refund or order a label for the same order take turns (`MageOS\WorkflowsSales\Model\OrderLock`), and each of them looks at the order again when it is its turn.

`order.create_invoice` with `capture: online` asks the payment provider once. Without a clear answer (a timeout) the step fails for good and says that the order may already be paid, because a retry could charge twice. When the money was collected but the invoice couldn't be saved, the error says so. A payment that can't be collected anymore (the authorization is used up or canceled) fails before an invoice exists. Payments without a provider, such as bank transfer, are marked as paid.

`order.create_creditmemo` never sends money back, it only records the refund. `percent` and `fixed` refund an amount in the order's currency without items or shipping, and never more than what is left. `full` refunds the rest, also after an amount was refunded before.

`order.send_email` sends the confirmation, the latest visible comment, or the email of an invoice, shipment or credit memo: the one that started the workflow, otherwise the latest. Emails go out right away, even if the shop collects order emails for cron. A switched-off email is a final failure, an order without the document a skip.

`order.cancel`, `order.hold` and `order.unhold` leave a comment for the team: the `reason` from the step, or the name of the workflow.

`order.create_label` uses Magento's own label generator with the store's general contact as the sender. Weight and size are `package_weight`, `package_length`, `package_width` and `package_height`. A label costs money, so the step is never retried.

`order.flag_fraud` puts the order on hold with Magento's status "Suspected Fraud". Payment review, which Magento uses for its own fraud checks, can only be ended by the payment method. An order on hold can be released on the order page or with `order.clear_fraud`. Customers see the status in their account; give it another name per store view under Stores > Order Status.

`order.send_payment_reminder` skips paid, canceled, closed and stopped orders, and orders whose payment is authorized but not captured. A shop can use its own copy of the email template "Payment Reminder".

`order.set_field` and `order.clear_field` only change texts listed in `MageOS\WorkflowsSales\Model\OrderFields` (`di.xml`). A module that adds a column to `sales_order`, such as a delivery date, can add it to that list. Never add amounts or addresses: totals, taxes, invoices and labels depend on them.

`order.add_tags`, `customer.add_tags`, `product.add_tags` and `*.remove_tags` take `tags`, a comma-separated list that may contain variables. A tag that doesn't exist yet is created. Nothing to change is a skip, so a redelivery is harmless. The customer steps also work in an order workflow, on the customer of the order; an order by a guest is a skip. In a loop they change the record of the current item. Every step returns `tags`, all tags the record has afterwards.

`order.set_custom_field` stores a value under any `name`, shown as "Custom Fields" on the order page, and `order.clear_custom_field` removes it. The name becomes a code, so "Invoice number" is `{{ trigger.fields.invoice_number }}`. An order has up to 50 fields. They have nothing to do with the columns `order.set_field` changes.

`customer.newsletter` skips customers who already have the wanted status or have been asked to confirm. Unsubscribing somebody who hasn't confirmed yet ends the request quietly; Magento itself would ask them to confirm once more.

`review.set_status` works in workflows that start with a review. It also updates the stars and the number of reviews of the product.

`customer.set_note` changes the "Internal Note" (`staff_note`), which the package adds to the customer page in the admin. It's a system attribute, so customers can't read or write it over REST or GraphQL. Workflows can use it as `{{ trigger.staff_note }}` and in conditions.

⁴ `customer.anonymize` removes name, email, addresses, date of birth, gender, tax number, the internal note and open carts. The email becomes an RFC 2606 placeholder that marks the account as done, so a second run skips. Orders and the shop's own customer attributes stay, but Magento writes the placeholder into the orders too, so the customer gets no more emails about them. With the newsletter package installed, all newsletter subscriptions of the customer end first, without an email. `customer.delete` also deletes open carts, otherwise "Cart Abandoned" would still email the customer. It keeps customers with orders unless `keep_with_orders` is off, and has its own permission (`MageOS_Workflows::action_customer_delete`). Both need `confirm: true` and remove the customer's data from stored runs, including the one that is executing, so later steps can't use it. Runs for other records with the same email, such as orders, follow in the next night. In a loop over customers only the data of that customer goes.

⁵ `product.set_stock` changes `qty`, `is_in_stock` or both. `is_in_stock` is empty (the status that fits the quantity), `1` or `0`. `source_code` picks one inventory source; empty means the default source. A quantity of 0 that should still be in stock is refused, because Magento would save the product as out of stock. The step returns `previous_qty`.

⁶ `notify.email` sends a separate email to each of up to 100 addresses. Recipients can't see the others. `content` is `text` (`subject`, `body`), `html` (`subject`, `body_html`) or `template` (`template_id`). `with_layout` adds the header and footer of the shop. The engine formats line breaks, links and tables in `body` and escapes other text. In `body_html`, only the filters `table` and `button` turn variables into HTML.

The separate [Run Code](24-javascript.md) package adds `flow.run_code` for local JavaScript transformations with explicit inputs and typed results. It requires its own permission and runs outside loops.

⁷ See [calculation examples](calculations.md). `flow.calculate` takes `expression` and optional `decimals`, and returns `value`. It has its own small parser, nothing is executed as code: `+ - * / %`, brackets, comparisons, `and`/`or`, texts in quotes, and `round(x, n)`, `floor`, `ceil`, `abs`, `min`, `max`, `mod`, `if(condition, then, else)`, `days_between(a, b)`, `add_days(date, n)`, `today()` (in the time zone of the store view), `now()` (UTC). Percentages work as on a calculator: `100 - 10%` is 90. The math is decimal, so `0.1 + 0.2` is `0.3`. A placeholder needs no quotes, but may have them. A calculation that can't be read is refused when saving (`CALCULATION_INVALID`), unless it contains `{% if %}`. An empty value or a text where a number is needed fails the step and names the value; use `| default: 0` when it may be empty.

⁸ `flow.fail` ends the run as failed with the merchant's message, also from inside a loop. It doesn't count for the circuit breaker, because the workflow did what it should. An action does the same by implementing `EndsRunInterface`.

⁹ `product.delete` needs `confirm: true` and the permission `MageOS_Workflows::action_catalog_delete`. Deleting a configurable product keeps its variants unless `delete_variants` is on. `product.create_attribute` needs `MageOS_Workflows::action_catalog_create_attribute` and skips when an attribute with the same settings exists.

`product.*` actions work on the product of the workflow, inside a loop on the product of the current item, or on the one from the optional `sku`. So an order workflow can change its products, too. An own action that takes a record like this uses `LoopItems::findRecordId()` and marks the setting as `OPTIONAL` ([below](#settings-that-are-more-than-text)). `store_id` says where a value is saved: `event` (the store view of the workflow), `0` (all store views) or the ID of a store view. `MageOS\Workflows\Model\Action\StoreScope` has the field and reads it. Magento repositories save more than the changed value when they run in the queue; `AdminScope::run()` prevents that.

## List products on a website

Choose **Set Product Websites** to add or remove a listing without changing the product’s
status, stock or visibility. Select one or more websites. A website can contain several
store views. This action does not manage external sales channels.

| Merchant goal | What to do | Which product? |
|---|---|---|
| Add a hoodie and every linked color and size to Outlet | Add to these websites | Product and all its variants |
| List one new size on Outlet | Start with Product Variant Added, then Add to these websites | Changed variant only |
| Stop selling one size there | Remove from these websites | Enter its SKU, or use Changed variant only on a variant event |
| Hide the hoodie on Outlet without affecting the main shop | Remove from these websites | Product only |

**Product only** keeps the existing behavior. An empty SKU selects the product the workflow
or loop is running on. For a variant event that product is the parent. **Changed variant only**
uses the child ID from the event, even if its SKU changes. A missing child cannot switch the
step to the parent. In Test, search for a variant by SKU. The picker shows the parent and
the variant together, so you can test the exact size or color without unlinking it.

**Product and all its variants** adds only missing assignments, including any shared variants.
Removing the parent leaves the children on their websites. **Replace all websites with these**
removes the selected product from every website you leave out.

Choose **Test** to see the SKU, website names and how many variants would be added. If a
product still has no options on the storefront, check that the parent and the variants are on
that website, enabled and in stock. Allow scheduled indexing to finish before checking the store.

## Marketing email

For marketing mail, install `mage-os/workflows-newsletter` and select **Only send to newsletter subscribers**
(`subscribers_only`). The step checks each address on the store’s website at send time, even on a retry.
Guests can subscribe too. The step skips recipients without an active subscription or a usable unsubscribe
link. Removing the newsletter package stops steps that require it with an error. Other email steps keep
their previous behavior.

With this setting, text and HTML emails include an individual unsubscribe link. In a Magento email template,
add `<a href="{{var unsubscribe_url}}">Unsubscribe</a>` yourself. The link is inactive in the preview and test email.
Check the [upgrade notes](../UPGRADE.md#check-marketing-emails-before-resuming) for workflows you already use.

These emails also have `List-Unsubscribe` headers, so mail apps can show their own unsubscribe button. On a store
with HTTPS it works with one click (RFC 8058), otherwise it opens the link. The headers need Magento 2.4.8 or later.

## Get data

`data.find_orders`, `data.find_customers`, `data.find_products`, `data.find_carts`, `data.find_invoices`, `data.find_shipments`, `data.find_stock`, `data.find_inventory_sources`, `data.find_categories`, `data.find_cart_price_rules`, `data.find_cms_pages`, `data.find_cms_blocks`, `data.find_websites` and `data.find_stores` look up records in the middle of a workflow.

| Setting | |
|---|---|
| `result` | `records` (default) or `count` |
| `conditions` | a serialized condition tree, empty for all |
| `sort`, `direction` | code of a text, number or date field, and `desc` (default) or `asc`; without `sort` the newest come first |
| `limit` | 1 to 1000, 10 by default |

Choose **Count only** when you need the total, for example to check whether a customer has ordered
since a reminder. This returns only `{"count": n}` and skips loading or storing individual matches.
The count uses all matching records in the workflow's websites, regardless of sorting or a previous
maximum. The editor may show **10,000+** for a large search. The workflow uses the exact total.
For a table, a loop or the first record, keep **Records and total count**.

The result is `{"items": [...], "count": n}`. `count` also counts the matches above `limit`. Each item has `record_type`, `entity_id` and a fixed set of fields. A [loop](08-execution-model.md#loops) can go through the items, and actions inside it work on the item's record: Get Orders → For each → Hold Order. Attributes that the merchant created for products, categories and customers are part of the items, with the value for all store views.

**Order lines.** In Get Orders, choose **Records with line items and total count** (`result=with_lines`). Repeat over the orders (`steps.get.items`), then add a second loop. It selects **Line items** (`item.lines`) automatically. A message such as `{{ loop.parent.increment_id }} · {{ item.qty_ordered }} × {{ item.sku }}` identifies both the order and product. Each line also supplies `order_id`, `item_id`, `product_id`, `name`, `price` and `row_total` in the order currency.

The same batched product lookup reads only the visible rows for the selected orders. A configurable product or bundle appears once. If more than 1,000 lines match across the selected orders, the step stops and asks for a smaller selection. The loop limit also applies. Existing results and count-only searches stay unchanged.

**Conditions** use their own two node types, because they are never evaluated on a loaded record:

```json
{"type": "search.group", "aggregator": "all", "value": "1", "conditions": [
  {"type": "search.field", "attribute": "customer_email", "operator": "==", "value": "{{ trigger.customer_email }}"},
  {"type": "search.field", "attribute": "created_at", "operator": ">=", "value": "-24 hours"}
]}
```

- Everything runs in the database (`Model/Search/ConditionSql.php`): nested groups, `== != > >= < <= {} !{} () !() empty !empty`, the sort order and the maximum. A field or a kind of condition that can't run there is refused when saving (`SEARCH_INVALID`), never filtered afterwards.
- `{{ steps.<key>.first.email }}` is a field of the first record it found, without a loop. A step for one record, such as the customer of an order, needs nothing else.
- Values can contain variables. A variable that turns out empty finds nothing: the orders of "no customer" are not the orders of all guests.
- `2026-12-24`, `today` and `yesterday` are whole days in the shop's time zone, or in the one of its first website if the workflow is limited to websites, like its schedule. `-24 hours` and `-7 days` count from now.
- A workflow that is limited to websites only finds records of these websites.
- `data.find_stock` leaves out products without a stock of their own, such as configurable products and bundles.
- Whoever may not see a kind of record in the admin can't use its step, not even in a test run: the permission is the one of the admin page (`Magento_Customer::manage` for customers), not `MageOS_Workflows::action_*`.
- The editor gets fields and operators from `data/conditionMeta?entity_type=data.find_orders`, and the number of matches from `data/matchCount?entity=data.find_orders&conditions=…`.

### Check a customer segment

Use **Check Customer Segment** (`data.customer_segment`) to answer a question about the current
customer, order or cart. For example, notify the sales team when a repeat buyer places an order.

1. Choose **Order Created** and add **Check Customer Segment** under **Get Data**.
2. Choose **New segment** and start with **Repeat buyers**. Select the website and set **Orders placed**
   to **at least 2**. The order that started the workflow already counts once it is in the shop.
3. To also require a minimum spend, keep **All conditions**, add **Paid after refunds** and enter
   the amount in the website's base currency. **Any condition** includes an account if one condition matches.
4. Check how many customers match, name the segment and choose **Save segment**. This saves the conditions
   for reuse even if you leave the workflow as a draft. It changes no group assignments or prices.
5. In a condition, choose **In this segment** from the step and compare it with **Yes**.
   Add the desired action on the matching branch. Test with a repeat buyer and a guest before turning it on.

The answer is a boolean at `steps.<step>.is_member`. The step uses the current account, including when
processing a list. A guest never matches, even when the email belongs to an account. An order or cart
from a different website never matches. Shared accounts can belong to segments on several websites.
Each website counts only its own orders.

- **Orders placed** and **Last order** exclude canceled and guest orders. A refunded order still counts.
  Use **never ordered** for accounts without orders. They have no last order date.
- **Paid after refunds** adds payments and subtracts refunds on those orders, including any shipping and tax
  paid. Only orders with the selected website's current base currency contribute. If that currency changes,
  make a copy with the new amount before using the segment again.
- **Account created** and **Last order** use calendar days in the website time zone. The last seven days
  include today. At least seven days ago means before that window. **Birthday** includes February 29 on
  February 28 in years without a leap day.
- **Customer group** uses the current assignment. **Default billing country** uses the account's default
  billing address. An account without that address cannot match the country condition.

Use **View conditions** to inspect a segment. **Make a copy** creates an independent segment for a
different workflow. You can remove a segment when no saved workflow, draft or unfinished run uses it.
After moving a workflow to a different shop, select a segment there. A matching name alone cannot
connect a workflow to another shop's segment.

The editor needs permission to manage workflows and see both customers and orders. A preview also
requires permission to test workflows. It returns a count up to 10,000 and indicates when there are more.
It never returns an account list. Membership is checked again when the step runs. Select the saved
segment in the shop when working with an assistant. Its name and conditions stay out of the action catalog.

To act only when someone enters or leaves the segment, use a
[customer segment trigger](05-triggers.md#customer-segment-changes).

### Compare sales

**Get Sales Figures** (`data.sales_figures`) totals orders placed in a period. Choose `today`, `yesterday`,
`last_7_days`, `previous_7_days`, `last_30_days`, `this_month`, `last_month`, `this_year`, or `custom`
with `from` and `to`. The seven and thirty day periods end yesterday. Today can still change.

Use **Only Orders That Match** to narrow the report to a store view or order status. Both periods
respect the workflow's websites and use the same conditions. The first website sets the time zone,
or the shop default for an unrestricted workflow. The first and last days are both included.

Choose **Preview sales** to check the totals for the websites selected in the draft. The editor
requests figures only when you ask. No workflow runs and no email is sent. **Larger view** opens
the full table. Changing the dates or filters clears the result. If your filters use values from
another step, use **Test** with a sample record instead. Previewing requires permission to manage
and test workflows and view orders.

| Compare with | Setting | Dates |
| --- | --- | --- |
| No comparison | `none` (default) | Return only the selected period |
| Previous period of equal length | `previous_period` | As many calendar days, ending the day before the selected period |
| Previous full calendar month | `previous_month` | The entire month before the selected period's first day |
| Same dates last year | `previous_year` | The same calendar dates a year earlier, with February 29 mapped to February 28 |
| Other dates | `custom` | Set `comparison_from` and `comparison_to`. Use YYYY-MM-DD for any custom dates in a comparison |

The result includes `orders`, `revenue`, `average`, `items`, `tax`, `shipping`, `discounts`, `refunded`,
`after_refunds`, `currency`, `from` and `to`. Revenue is the sum of order grand totals including shipping
and tax. Canceled orders never count. If only a part of an order was canceled, that part doesn't count
either, as in Magento's own order report. `after_refunds` subtracts refunds recorded against those orders,
even if the refund was issued later. Repeating an old report can therefore give a different result.
Amounts use the shop's global currency. If an order needs a conversion and its saved rate cannot
convert to that currency, the step fails instead of returning a wrong total.

For a comparison, prefix each value except `currency` with `comparison_` to read the other period.
Use `orders_change`, `revenue_change` or `after_refunds_change` for the selected value minus the
comparison value. `revenue_change_percent` is blank when the comparison revenue is zero.

For example, compare the last seven days with the previous period. With revenue of 125 this week
and 100 the week before, a step named `sales` returns `25.00` in
`{{ steps.sales.revenue_change_percent }}`. Use **Test** to see both totals before sending a report.

### Rank sales, payments and products

To choose a subset of columns, return one total or include quiet days, switch to
[Analytics query](25-analytics-queries.md) in the report. The regular controls remain the default.

For a weekly best-seller email, add **Group Ordered Products** (`data.product_report`).
Choose SKU, quantity ordered, highest first and the last seven complete days. Set the number
of rows to ten. **Preview report** shows the first five rows. **Larger view** shows all the
rows the step will return. Changing the filters or websites clears the preview.

Use **Report rows** in a loop and insert `{{ item.label }}` and `{{ item.quantity }}`. To send
one table, use `{{ steps.report.items | table }}` for a step named `report`. The step ranks
all matching groups and returns up to 100. Ties use the group value in ascending order.
Check `total` for all matching groups, `count` for rows returned and `has_more` for a cutoff.
An empty report returns an empty list. A row is a summary and has no target record to edit.

| Step | Group by | Values |
| --- | --- | --- |
| **Group Sales and Payments** (`data.sales_report`) | Day, month, store view, payment method, shipping country, customer group, customer ID or order status | Revenue, revenue after refunds, amount paid, refunds, payments after refunds, order count, distinct registered customers, quantity and average order value |
| **Group Ordered Products** (`data.product_report`) | SKU, product type, day or store view | Quantity ordered, shipped, refunded or canceled, subtotal before discounts and tax, order count and distinct registered customers |

The same permissions, websites, order conditions, dates and currency rules as **Get Sales
Figures** apply. Custom dates span at most 367 days. Refunds count against the original order
date. An order with several payment methods belongs to one group called **Multiple methods**.
Guest orders form a single group when grouping by customer ID. Product reports include all
top-level lines of matching orders. Child lines would count a configured product twice. **Items ordered**
and **Quantity ordered** include canceled items, unlike `items` in Get Sales Figures.

### Find low stock by warehouse or SKU

Choose **Group Inventory** (`data.inventory_report`), group by SKU, rank by quantity on hand
and start with the lowest. **Preview report** shows current stock. Use **Report rows** in a
table or a loop. The step also groups by product type, stock status and, on shops that use
inventory sources, warehouse. A stock record can be marked out of stock even with a positive
quantity. Use `out_of_stock` for the status and `depleted` for zero or negative quantities.

The report needs permission to view products. It counts quantity-bearing products, including
the variants of a configurable product. Quantities are on hand before reservations. Each source
counts once per SKU. Limiting the workflow to websites restricts both the products and the
sources that supply those websites. If the shop uses sources but cannot check their website
assignments, a scoped report stops. With all websites selected implicitly, stock from unassigned
sources also counts. Use an [inventory query](25-analytics-queries.md#find-skus-running-low)
to choose the columns and rank a list of SKUs.

### Report on recorded product visits

Choose **Group Product Visits** (`data.product_visits`) to see how many visits started, how
many product views were recorded and how many distinct visitors and products were involved.
Group by day, month, store view or visitor type. Filter to guests or signed-in customers, or
include both. Use **Preview report** before adding the rows to an email or loop.
A [daily query](25-analytics-queries.md#compare-product-views-with-visits) can include days
with no recorded views.

A visit starts when a shopper views a product for the first time in a store view or at least
30 minutes after their previous recorded product view there. A view at 23:58 followed by
one at 00:03 counts as one visit on the first day and one view on each day. The report looks
back 30 minutes before the period to handle that boundary. Distinct counts apply within each
group, so adding up daily counts can count the same person twice.

This is an estimate based on Magento Reports. It excludes visits without recorded product
views. Reporting settings, retention, shared accounts and sign-ins can all affect the result.
The step requires the product Views report permission and existing product view reporting.
It never turns tracking on. Only aggregate counts and group labels or values leave the database.
A report with more than 50,000 matching views including the lookback stops before returning
any rows. Narrow the period or select fewer websites.

**Another kind of record:** extend `MageOS\Workflows\Model\Search\RecordSource` (table, fields, permission) and register an action of the type `MageOS\Workflows\Model\Action\FindRecords` with it:

```xml
<virtualType name="Acme\Blog\Action\FindPosts" type="MageOS\Workflows\Model\Action\FindRecords">
    <arguments>
        <argument name="source" xsi:type="object">Acme\Blog\Model\PostSource</argument>
        <argument name="code" xsi:type="string">data.find_blog_posts</argument>
    </arguments>
</virtualType>
```

A value that is only for the next steps, such as the name behind a code, is marked with `Field::onlyResult()`, one that is only for conditions with `Field::onlySearch()`.

## Optional modules

These packages belong to modules that not every shop has. Each needs its module and is installed separately.

**Returns** (`workflows-rma`, `MageOS_RMA`): `data.find_returns` looks up returns with their items. `return.change_status` takes the `status` by its code, so it works for the shop's own statuses, too, and an optional `comment`, which the customer sees with `comment_visible`. It changes the return that started the workflow or, in a loop over `data.find_returns`, the current one. A test uses the newest return of the chosen order. A return that has the status already is skipped. The module sends its own email about a new status. Permission: `MageOS_Workflows::action_return`.

**Companies** (`workflows-b2b`, `MageOS_B2BCompany`): see [B2B](12-b2b.md).

**Gift cards** (`workflows-gift-card`, `MageOS_GiftCard`): the triggers `gift_card.created` and `gift_card.redeemed` run on the card; the second one adds `redemption.amount`, `redemption.order_number` and `redemption.order_id`, and waits until the order is saved. `data.find_gift_cards` looks cards up. `gift_card.issue` takes `amount` (base currency), `recipient_email` and optionally `recipient_name`, `sender_name`, `message` and `valid_days`; the module's cron job sends the email. Two limits are in *Stores > Configuration > Sales > Gift Cards*: the highest amount of one card (`mageos_giftcard/workflows/max_amount`, 100 by default, 0 turns issuing off) and what all workflows together may issue on one day (`mageos_giftcard/workflows/daily_amount`, 1000 by default, empty for no limit). A step that would go over a limit fails and issues nothing. Permission: `MageOS_Workflows::action_gift_card`. Whoever knows a code can spend the card, so workflows only see its last four characters (`code_end`), and orders and carts come without the codes used on them.

**Blog posts** (`workflows-blog`, `MageOS_Blog`): the trigger `blog.post_published` runs when a post goes online, in the admin, over the API or by the module's cron job on the planned date, and only once until the post is taken offline. A post comes with `url`, `image_url`, `author`, `categories` and `tags`. `data.find_blog_posts` looks posts up.

**Loyalty points** (`workflows-loyalty`, `MageOS_Loyalty`): the trigger `loyalty.points_added` runs on the customer and adds `points_added`, `points_before` and `points_after`, so "reached 500 points" is `points_before` below and `points_after` at least 500. Points that come back after a cancellation or refund don't start it. `loyalty.change_points` takes `mode` (`add` or `remove`), `points` and a `comment`, which the customer sees. In a workflow for orders it is the customer of the order; guests are skipped. It never removes more than the customer has, it fails instead. Permission: `MageOS_Workflows::action_loyalty`.

## Template packs (SDK)

The same one-class-one-registration extension shape the `ActionPool` uses applies to the [template gallery](11-admin-ui.md#template-gallery). A template pack is a **data-only** module: `*.json` files in a `templates/` directory, registered by adding the module name to `BundledTemplateSource::packDirectories` via `di.xml`:

```xml
<type name="MageOS\Workflows\Model\Template\BundledTemplateSource">
    <arguments>
        <argument name="packDirectories" xsi:type="array">
            <item name="acme" xsi:type="string">Acme_WorkflowTemplates</item>
        </argument>
    </arguments>
</type>
```

Each file is a `mageos-workflow-template/1` envelope ([`spec/workflow-template.schema.json`](../spec/workflow-template.schema.json)): `template{code, title, description, category, version, requires, parameters}` plus a `workflow{…}` node carrying the export envelope's fields. The pack ships **no PHP** — the catalog is data. The first-party pack is `mage-os/workflows-templates`; third-party packs are peers (see its `templates/README.md` for the authoring rules and the CI fixture-test pattern that keeps a pack honest as the action/trigger pools evolve). A future signed remote feed implements `TemplateSourceInterface` behind a default-off toggle without any gallery/installer change.

## HTTP requests

**Tell Another System (Webhook)** (`notify.webhook`) makes an outbound request. Enter the HTTPS address,
then choose POST (the default), GET, PUT, PATCH, DELETE, HEAD or OPTIONS. The editor offers a request
body for POST, PUT, PATCH and DELETE. Open **More settings** for the timeout and custom headers.
In a JSON body, each substituted value stays a value even if it includes quotation marks.

- For bearer or basic authentication, choose the authentication type and give the **name** of a
  [stored secret](10-security.md#secrets). Leave the Authorization header empty when using that setting.
- Set required response keys to a JSON list of paths such as `["score"]` to check the answer.
  A subsequent condition can use `{{ steps.check.response.score }}` for a step named `check`.
- Choose what happens if a request is rejected (4xx) and what happens if the service is unavailable
  (5xx, rate limit 429 or connection timeout). These choices apply to this step only.

| Choice | What happens next |
| --- | --- |
| Use the default retry rules | Preserve the behavior of older steps. A 4xx response, including 429, stops the run. The engine can retry timeouts and 5xx responses. |
| Retry, then stop if it still fails | A normal step waits 5, 30 and 120 minutes between attempts. In a loop, an item gets one immediate retry. |
| Stop this run immediately | Mark the step failed and skip the remaining path. |
| Continue to the next step | Supply the response and `status_code` to later steps. A connection failure has status 0 and no response data. The run records that it continued after an error. |

**How long to keep trying** applies only to errors that trigger a retry. The standard setting stays
the same for existing workflows. **Up to 24 hours** keeps the three delays, then checks every two hours
with a final attempt due five minutes before the deadline. The clock starts on the first request.
A late worker stops without sending again. Choosing to continue a failed run by hand starts a fresh window.
Inside a loop use the standard setting. An item can retry once immediately and cannot wait.

Before extending retries for a request that creates something, make sure the receiver can recognize
the same request twice. For example, use the same order number on every attempt to register a shipment.

For example, when checking whether a supplier has a SKU, **Continue** on a missing record and **Retry**
on a rate limit. Branch on `{{ steps.check.status_code }}` before using any response fields. A workflow that
creates an order at the supplier should retry only if sending the same request twice is safe.

The choices apply to responses and connection failures. Invalid settings, blocked destinations and required
fields missing from an otherwise successful response still stop the run. A test preview sends no request.

## Calling the Mage-OS API

`api.call` (package `mage-os/workflows-webapi`) runs a REST route of the shop itself: `route` (`POST /V1/orders/:id/comments`), `params` (one `name = value` per line for the path and the query), `body` (JSON) and `store_id`. The answer is in `{{ steps.<key>.response }}`.

- Whoever saves the workflow needs permission for the route. Choose a dedicated integration in
  `integration_id`. An integration with access to everything is refused unless `allow_full_access` is on.
- Each live call checks the integration **and** the current permissions of the admin or integration that enabled
  the workflow. This also applies to checks inside the service. An inactive or missing owner cannot make a call.
  See [updating the shop](../UPGRADE.md#review-calls-to-the-shop-api).
- The call runs inside PHP, like Magento's bulk API, so it needs no token and no network. Plugins that a module only registers for the REST area don't run.
- Routes of a signed-in customer (`self`), integrations, tokens and the workflows themselves can't be called.
- A call that changes something is not repeated when the queue delivers the step again.
- A list needs `searchCriteria[pageSize] = 20` or similar: answers over 256 KB are refused.

## Slack

`notify.slack` (package `mage-os/workflows-slack`) writes to a channel with the bot token of a Slack app. The merchant creates the app with a link that fills in its name and permissions (`chat:write`, `chat:write.public`, `channels:read`, `groups:read`), and pastes the token on the page **Connections**.

- `channel` is `<connection>/<channel ID>`, so a renamed channel keeps working and a shop can have several workspaces.
- `message` is Slack's own markup. `open_button` adds a button to the order or product in the admin.
- When Slack asks for a break of up to 30 seconds, the step waits for it, so a loop over many items works. Longer breaks and outages of Slack are tried again after 5, 30 and 120 minutes.

## Google Sheets

`sheet.add_row` (package `mage-os/workflows-google-sheets`) adds a row below the last one. The merchant connects the key file of a Google service account on the page **Connections** and shares the file with the address of that account.

- `sheet` is `<connection>/<file ID>/<sheet ID>`. The merchant pastes the link of the file and picks a sheet, so names can change later.
- `values` has one line per column: `Total = {{ trigger.grand_total }}`. The names are those in the first row of the sheet, in any order and case. An empty sheet gets the names as its first row. JSON works, too: `{"Total": "{{ trigger.grand_total }}"}`.
- Numbers arrive as numbers. Everything else arrives as text and never as a formula, because a customer could call themselves `=IMPORTXML(...)`. Order numbers with leading zeros stay complete.
- Without a clear answer (a timeout) the step fails for good and asks the merchant to look, because a retry could add the row twice.
- The key is only ever sent to `oauth2.googleapis.com`, whatever address the key file names. The access Google returns stays in memory.

## AI

`ai.generate_text` and `ai.ask` (package `mage-os/workflows-ai`) use the provider that is set up in `MageOS_AiBase`. Without one the steps say so and the workflow can't be switched on (`AI_NOT_SET_UP`).

- `ai.generate_text` takes `prompt` and `length` (`short`, `medium`, `long`) and returns `text`.
- `ai.ask` takes `question` and `answers` (comma-separated, 2 to 20) and returns `answer`, always one of the list in the merchant's own spelling. A reply that isn't on the list is asked for once more, then the step fails.
- Values in the text go to the provider between `<data>` and `</data>`, with the instruction to treat them as information only. A value can't close its own mark. That makes it hard for a customer to steer the AI, not impossible: don't let an AI answer alone decide about money.
- A text can have 20,000 characters. `mageos_workflows/ai/requests_per_day` (500) stops a mistake from getting expensive. Descriptions and tests in the editor have the same limit but count on their own, so trying things out never stops running workflows.
- These steps change nothing in the shop, so a test asks the AI and shows its real answer. In a loop it does that for the first 3 items. People without `MageOS_Workflows::action_ai` can test such a workflow, but nothing is asked.

## Settings that are more than text

An action can implement `ConfigFieldTypesInterface` when a variable must not change the structure of a setting:

| Type | A variable |
|---|---|
| `JSON` | stays one JSON value. Without quotes around it, numbers, lists and `null` keep their type |
| `PROMPT` | is marked as data in a text for an AI, so a customer can't give it orders |
| `LINES` | can't start a new line. The setting can also be JSON |
| `HTML` | is shown as text |
| `MESSAGE` | appears as people know it, `$708.00` instead of `708.0000`. `HTML`, `MARKUP`, `PROMPT` and `EMAIL_TEXT` do the same |
| `EMAIL_TEXT` | is escaped like the text around it: the action gets finished HTML with line breaks, links and tables |
| `MARKUP` | is shown as text where `<...>` means something, as in Slack: a customer called `<!channel>` alerts nobody |
| `CONDITIONS` | is filled in per condition |
| `EXPRESSION` | becomes one number or one quoted text |
| `OPTIONAL` | must have a value. For settings where empty means something, like "the workflow's own product": a typo in `{{ item.sku }}` fails the step instead of changing that product |

## Variable resolution

A **restricted mustache-style resolver** over the context bag: `trigger.*`, `steps.*`, `workflow.*`, `secrets.*`.

- **Not** `Magento\Framework\Filter\Template`: no directive execution, no method calls, no access to anything but the run's data. Magento's own directives (`{{var x}}`) and any other unknown `{% ... %}` stay in the text as they are. Saving warns about tags and placeholders that can't be read, such as `{% unless %}` or `{{ x | round(2) }}` (`TEXT_NOT_READABLE`).
- **Filters** change a value: `{{ path | filter }}`, `{{ path | filter: 'arg' }}`, chainable. Names follow Liquid.
  - Text: `upper`/`upcase`, `lower`/`downcase`, `trim`/`strip`, `capitalize`, `replace: 'a', 'b'`, `remove`, `append`, `prepend`, `truncate: 50`, `split: ','`, `strip_html`, `newline_to_br`, `escape`, `url_encode`, `default: 'x'`
  - Numbers: `number: 2` (thousands separators), `round: 2`, `floor`, `ceil`, `abs`, `plus`, `minus`, `times`, `divided_by`, `modulo`, `at_least`, `at_most`. Exact decimals, no integer division.
  - Prices: `money` writes a price the way the shop does (`$1,234.50`, `1.234,50 €`), in the currency of the order or cart it belongs to. `money: "CHF"` names another one.
  - Dates: `date: 'medium'`, `'long'`, `'date and time'` or `'time'` in the language of the store view, or a format such as `date: 'd.m.Y'` (or `'%d.%m.%Y'`). `plus_days: 3`, `minus_days: 3`, `date_plus: '2 weeks'`, `date_minus: '1 month'`. `"now"` is the current time: `{{ "now" | date: 'Y' }}`. `date` shows the time zone of the store view, in a setting for programs a value without `date` stays in UTC as in the database.
  - Lists: `size`/`count`, `first`, `last`, `map`/`pluck: 'sku'`, `where: 'sku', 'A'`, `sort: 'price'`, `reverse`, `uniq`, `sum: 'qty'`, `join: ', '`, `json`, and the two layouts below. In conditions use `trigger.items.size`, and `trigger.items.first.sku` works everywhere.
  - Use `lstrip`, `rstrip` or `strip_newlines` for pasted text. `replace_first`, `replace_last`, `remove_first` and `remove_last` affect a single occurrence. `truncatewords: 8` keeps the first eight words. `escape_once` preserves existing HTML entities and `url_decode` reads form-encoded text.
  - `slice: -3, 2` takes two characters or rows, counting from the third to last. `compact` drops nulls and keeps zeroes. `concat: steps.more.items` appends another list. `sort_natural: 'sku'` compares text alphabetically without case. Splitting and combining lists is limited to 10,000 entries. The same limit applies to the number of words selected when shortening a message.
  - `{{ trigger.items | reject: 'sku', 'SAMPLE' | map: 'sku' | uniq | join: ', ' }}` lists the distinct SKUs apart from the sample. With the same arguments, `find` picks the first matching item, `find_index` its zero-based position and `has` returns the shop’s yes or no value. Use `default` for a missing result. The comparisons follow the same rules as `where`.
  - For integrations, use `sha256` for a hexadecimal digest. `blake3` requires support in PHP’s hash extension. Validation blocks an unsupported algorithm. `md5` and `sha1` are available for legacy data formats. For signatures see [signed requests](10-security.md#signed-requests). The filters `base64_encode`, `base64_decode`, `base64_url_safe_encode` and `base64_url_safe_decode` operate on text. Decoding stops on invalid Base64 or invalid UTF-8.
  - Layouts of a list: `lines: "[qty] × [name] ([sku])"` writes one line per entry, `table: "name: Product, sku: SKU, qty: Stock"` a table with your headings. In an email the table is HTML with spacing and lines, in every other text its columns stand below each other. Without an argument both show what is usual for such entries. `qty` finds the quantity whatever the table calls it, and a field without a value leaves no empty brackets behind (`Model/Text/ListLayout.php`).
  - A field called `image_url` is a picture in an email: 240 pixels wide on its own, 80 in a `table`. In other texts, in a link and in a tag of your own HTML it stays the address, and a text table leaves the column out. Products, the products of orders and carts and "Get Products" have it: the size the shop shows in its own lists, of the chosen variant if it has a picture.
  - `{{ trigger.totals | table }}` writes the totals of an order below each other: subtotal, discount, shipping, tax, total. The lines always add up, with or without tax like in the order emails of the store view, and those the order doesn't have are left out (`Model/OrderTotals.php` of `workflows-sales`).
  - `button: "Back to your cart"` makes a button of a link in an email, and `Back to your cart: https://…` in other texts. `link: "Unsubscribe"` makes a plain link the same way.
  - Magento stores a configurable product or a bundle of an order as several rows. Filters, `{% for %}`, `.size`, Count, Sum and loops only take what the customer bought. Only `{{ trigger.items | json }}` has every row, for other programs.
  - A filter that doesn't fit the value (`plus` on a name) changes nothing. An unknown filter changes nothing either, and saving warns about it (`TEXT_FILTER_UNKNOWN`).
- **Values as people know them**: in texts that people read, a value without a filter, or with one that only changes how it is written (`default`, `escape`, `upcase`, `downcase`, `capitalize`, `strip`, `truncate`), appears as `$708.00`, `Dec 24, 2026, 10:30 AM`, `Germany`, `Yes` or `Check / Money order`, not as `708.0000`, `DE`, `1` or `checkmo` (`Model/Variable/ReadableValue.php`). What choices are called comes from the fields of the "Get …" steps. Prices use the currency of the record. Such texts are the fields an action marks as `MESSAGE`, `EMAIL_TEXT`, `HTML`, `MARKUP` or `PROMPT` in `getConfigFieldTypes()`, and the question of an approval. Everything for programs keeps the plain value: conditions, `{% if %}`, calculations, JSON, API calls, addresses such as `https://shop.test/{{ trigger.sku }}`, and all other settings.
- **Empty values** leave no gap in such texts: `Hello {{ trigger.customer_firstname }},` is `Hello,` for a guest, `{{ first }} {{ last }}, {{ email }}` has no lonely comma, `({{ carrier }})` disappears. HTML from an editor of the admin, such as a description, appears as plain text.
- **Conditions**: `{% if trigger.grand_total > 100 and trigger.coupon_code %} … {% elsif … %} … {% else %} … {% endif %}`. Operators `== != > < >= <= contains`, linked with `and`/`or` (`and` first). An empty value, an empty list and `0` count as "no", because the database returns `"0"` for a switch that is off.
- **Repeats**: `{% for item in trigger.items limit: 10 %} {{ forloop.index }}. {{ item.name }} {% else %} nothing {% endfor %}`, also `offset:`, `reversed`, `forloop.first/last/length`. A line with nothing but a tag leaves no empty line.
- **Limits**: a text stops after 10,000 repeats or 2 million characters, and tags nest 10 deep. A text that is broken (`{% if %}` without `{% endif %}`) can't be saved (`TEXT_INVALID`); if it goes wrong in a run, the step fails.
- `workflow.*` has `id`, `name`, `version`, `run_id`, `run_url` (link to the run in the admin), `record_url` (link to the order, product or customer in the admin) and `started_at` (UTC). In a shop with secret keys in its admin addresses, `record_url` only exists for orders, products and reviews, because Magento opens no others from a link.
- An action whose setting is not plain text says so with `ConfigFieldTypesInterface`: in a calculation every value is inserted as one number or one quoted text, in a condition tree values are filled in per condition. A customer's name can never change the calculation or the condition.
- Reference [stored secrets](10-security.md#secrets) by name in a field that accepts them. Never put credentials into the definition.
- Interpolation supplies *values*, never *structure*: captured webhook responses are usable in conditions and interpolation but never as action identifiers or attribute codes ([Security](10-security.md#ssrf-hardening-the-webhook-action)).

## Loop prevention, storms, and circuit breaking

Actions mutate entities; mutations fire events; events trigger workflows. Guards:

- **Workflow chain:** every event carries the IDs of the workflows whose actions led to it (`WorkflowChain`, stored with the run as `context.workflow.chain`; `chain_depth` is its length). A workflow that already ran `loop_guard_depth` times (default 1) in the chain isn't started again; that's logged as `loop_suppressed`. A chain of different workflows is fine. The first event of a chain has a name (`context.workflow.root`), and per chain and record each workflow gets one place in `mageos_workflow_debounce`.
- **Repeated events.** For a given workflow and record, the engine remembers each `event_id` for
  seven days. Without an ID it compares the event data. With the default window of 60 seconds,
  an identical delivery at 12:01:00 is ignored if the first one was accepted at 12:00:59.
  At 12:01:59 the same data can start another run. A repeat does not extend the window.
  Workers claim the unique record and save the run in one transaction.
- **Circuit breaker:** N failed runs in a row (default 10) pause the workflow (`status = suspended`). The shop gets an admin notification with a link to its runs, and an email with the last error and a link, and someone has to turn the workflow on again. A step that is tried four times is still one failed run. A misconfigured webhook must not silently burn the retry queue for days.
- **Imports.** The optional `workflows-import-suppression` module wraps the importer. Extensions can
  call `WorkflowSuppression::scope()` around their own bulk updates. If you want one message for a
  group of records, see [event digests](15-operations.md#batch-aggregation-event-window-digests).
