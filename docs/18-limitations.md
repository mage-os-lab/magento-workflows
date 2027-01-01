# 18 — What the engine can't do

The counterpart to [17 — Use cases](17-use-cases.md): where a workflow is the wrong tool, and what to use instead.
See [how to test a workflow](22-merchant-automation.md) with records that should take different paths.

## Five limits behind most of the others

1. **It works after the event, never during it.** A workflow starts when an order was placed, not while a customer is in the checkout. It can't block, price or show anything in the storefront.
2. **One path at a time.** Steps run one after another. There are no parallel paths that meet again, and a workflow can't call another one. Loops can have two levels. Delays, waits and approvals belong outside both levels ([08 — Loops](08-execution-model.md#loops)).
3. **It knows certain records.** Conditions work on orders, carts, customers, products, categories, newsletter subscribers, cart price rules, coupons, CMS pages and blocks, and on returns, companies, gift cards and blog posts with their packages. Other packages can add more ([05 — Triggers](05-triggers.md), [06 — Conditions](06-conditions.md)).
4. **Texts have a fixed set of filters.** `{% if %}`, `{% for %}`, filters and the calculator cover a lot ([07 — Variable resolution](07-actions.md#variable-resolution)), and [Run Code](24-javascript.md) adds optional local JavaScript transformations. Reaching an external service needs a separate action.
5. **Choose a starting point.** Use a shop event, a schedule or a manual start. The optional [incoming webhook](23-incoming-webhooks.md) can start a workflow from a signed message. It requires a configured connection and carries a limited set of fields. External systems can also answer an [approval](discovery/approval-gate.md).

## Storefront and checkout

- Block an order before payment, or hide shipping and payment methods
- Add a free gift or a coupon to a cart that is still open
- Show banners, content or recommendations to certain visitors
- React to visitors who looked at a product but added nothing, or to searches

Cart price rules and storefront modules do these.

## Orders and other records

- Change the products of an order. Mage-OS itself can't either: editing an order cancels it and creates a new one
- Split a shipment over several inventory sources by rule
- Convert an arbitrary amount between currencies. [Sales reports](07-actions.md#compare-sales) use the saved order rates to express amounts in the shop’s global currency.
- Create a PDF or another file, or attach one to an email
- Returns, companies and gift cards of Adobe Commerce. The packages work with the Mage-OS modules `MageOS_RMA`, `module-b2b` and `module-gift-card`
- Negotiable quotes, purchase orders and credit limits for companies

Creating records that have no step of their own, such as orders or customers, works with "Call the Mage-OS API".

## Looking things up

- [Analytics queries](25-analytics-queries.md) use the shop’s report fields. Each query supports one grouping, up to 367 days and at most 100 returned rows. Arbitrary SQL, joins and custom formulas are unavailable.
- A "Get data" step returns at most 1000 records and filters only by fields the database has ([07 — Get data](07-actions.md#get-data)). Counting and adding up works for these records. "Get Sales Figures" has no such limit.
- Reconstruct past stock levels from current inventory. [Group Inventory](07-actions.md#find-low-stock-by-warehouse-or-sku) reads quantities on hand when the step runs. [Get Sales Figures](07-actions.md#compare-sales) can compare two periods using order history.
- Count all shop sessions from page traffic. [Group Product Visits](07-actions.md#report-on-recorded-product-visits) uses recorded product views and groups them into visits using a 30-minute gap.
- Use the incoming webhook’s signed fields as starting values. Data fetched later with an HTTP request is available only to subsequent steps.

## Timing

- Wait for one event of the same record, or for a time. Waiting for whichever of two events comes first isn't possible.
- Limit how many emails a customer gets from all workflows together. Every workflow only knows its own runs.
- Follow a customer through a journey over many events. Every event starts its own run.

## Other systems

- Built in: email, HTTP requests, Slack, Google Sheets, AI providers and the shop's own API. Everything else goes through an HTTP request, including text messages and push notifications.
- No files, SFTP, SOAP or message queues, and no sync in both directions with conflict handling.
- A step can use the immediate response to an HTTP request. An incoming webhook starts a separate run and cannot resume a waiting step.

## Approvals

- An approval can be addressed to a role or an individual admin user. There is no reassignment step.
- Several levels of approval are several steps, one after another.
- Use the approval’s reminder interval to send reminders while it is open. The deadline and timeout path are separate.
