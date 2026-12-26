# 17 — Use Cases: How Merchants & Agencies Use the Workflow Engine

What shops automate with Mage-OS Workflows, one line per idea.

**Many of these are ready to use.** They are in the gallery under *Marketing →
Templates*: pick one, answer up to three questions, look at the workflow in the editor and
switch it on. The [catalog](../src/module-workflows-templates/CATALOG.md) lists all of them
with what starts them and what they ask for. Below, each section names its templates first.

The other lines are ideas to build yourself. Every one is a trigger (something happens in the
shop, a time of day, or a click in a list), conditions, and steps such as emails, changes to
orders, customers and products, waiting times, branches, loops, reports and webhooks. What
doesn't work yet is in [18 — Limits](18-limitations.md).

## Orders & fulfillment

Ready as a template:

- [Get a daily list of orders to ship](../src/module-workflows-templates/CATALOG.md#ship-on-time) (`paid-orders-not-shipped`)
- [Remind your team of orders on hold](../src/module-workflows-templates/CATALOG.md#ship-on-time) (`orders-on-hold-reminder`)
- [Find orders stuck in processing](../src/module-workflows-templates/CATALOG.md#ship-on-time) (`order-stuck-in-processing-escalation`)
- [Email the tracking number](../src/module-workflows-templates/CATALOG.md#ship-on-time) (`email-tracking-number`)
- [Cancel orders that were never paid](../src/module-workflows-templates/CATALOG.md#get-paid) (`unpaid-order-cleanup-sweep`)
- [Get a message when a VIP customer orders](../src/module-workflows-templates/CATALOG.md#look-after-customers) (`vip-order-notification`)
- [Check in after a refund](../src/module-workflows-templates/CATALOG.md#look-after-customers) (`refund-follow-up`)

Ideas to build yourself:

- Auto-hold every order over $2,000 for a manual finance review before it can ship.
- Add an internal order comment tagging the assigned CS rep when a VIP customer orders.
- Auto-invoice (offline capture) orders paid by bank transfer once payment is confirmed.
- Create the shipment automatically for digital or pre-packed SKUs and notify the customer.
- Move orders to a custom "Ready to Pick" status the moment an invoice is created.
- Hold orders shipping to a flagged country until a compliance officer releases them.
- Auto-unhold orders once a captured fraud-score webhook returns a low-risk result.
- Add a gift-wrap prep comment when the order contains any SKU in the "Gift" category.
- Fan out from one customer event to every one of that customer's open orders and act on each (capped fan-out).
- Kick off fulfillment the instant payment clears: on `sales.order.paid`, create the shipment for pre-packed SKUs and notify the customer (fires on every payment method, not just status changes).
- Add carrier tracking to the latest shipment and email the customer the moment an online capture settles (`sales.invoice.paid` + `order.add_tracking`).
- Park a goodwill-credit request for a sales-manager decision; issue the approved amount on approval, send a policy email on rejection, escalate on silence (`approval` gate).
- Email the customer whenever a storefront-visible order comment is posted: on `sales.order.comment_added` (fires only for rows with real comment text, not status-only history), send them the latest visible comment (`order.send_email` in `comment` mode) — the comment is recorded once by `order.add_comment` and the email composes on top rather than re-adding it.
- Time-in-status SLA with goodwill: on a daily schedule, for orders sitting in "Processing" longer than 48 hours (`hours_in_current_status >= 48`), issue a 10%-of-paid goodwill credit (`order.create_creditmemo`, `mode = percent`, `percent = 10`) and add an internal comment — no item lines, a clean adjustment refund.
- Refund a flat concession capped at what remains: `order.create_creditmemo` with `mode = fixed`, `amount = 25` refunds $25, or the refundable remainder if less than $25 is still open.

## Fraud, risk & payments

Ready as a template:

- [Check large orders with your fraud service](../src/module-workflows-templates/CATALOG.md#stop-risky-orders) (`high-value-order-fraud-hold`)
- [Hold large orders from new customers](../src/module-workflows-templates/CATALOG.md#stop-risky-orders) (`hold-large-first-orders`)
- [Check orders that ship to another country](../src/module-workflows-templates/CATALOG.md#stop-risky-orders) (`check-different-countries`)
- [Spot many orders in a short time](../src/module-workflows-templates/CATALOG.md#stop-risky-orders) (`many-orders-in-a-short-time`)
- [Get an email about suspected fraud](../src/module-workflows-templates/CATALOG.md#stop-risky-orders) (`suspected-fraud-alert`)
- [Spot unusually large discounts](../src/module-workflows-templates/CATALOG.md#stop-risky-orders) (`large-discount-alert`)
- [Tell customers that their payment has arrived](../src/module-workflows-templates/CATALOG.md#get-paid) (`confirm-bank-transfer`)
- [Remind customers to pay](../src/module-workflows-templates/CATALOG.md#get-paid) (`remind-unpaid-orders`)
- [Follow up on overdue invoices](../src/module-workflows-templates/CATALOG.md#get-paid) (`overdue-invoice-follow-up`)
- [Remind customers before an invoice is due](../src/module-workflows-templates/CATALOG.md#get-paid) (`b2b-net-terms-payment-reminder`)

Ideas to build yourself:

- Wait 1 hour after order creation; if still unpaid, post a fraud-review notification.
- Auto-cancel orders from customer groups previously associated with chargebacks.
- Route orders with mismatched postcode/region into a manual-verification status.
- Hold first-time customers whose first order is above the store's average order value.
- Capture a payment-risk vendor's response and branch the workflow on its returned verdict.
- Alert finance when a single customer's lifetime refunds cross a defined threshold.
- Flag orders using a payment method newly seen for an otherwise long-standing customer.
- Hold a high-risk order and park it for a fraud-team decision: on approve unhold and invoice, on reject cancel and notify, on 4-hour silence escalate to a second reviewer (`approval` gate).
- Fraud-review an account whose address just changed while it has money in flight: on `customer.address_changed`, fan out over the customer's `open_orders` relation and hold any not-yet-shipped order for manual review (guard on the `change_type` payload key so only `updated`/`created` addresses trigger, not deletes).

## Customer lifecycle & segmentation

Ready as a template:

- [Welcome new customers](../src/module-workflows-templates/CATALOG.md#look-after-customers) (`new-customer-welcome-series`)
- [Move loyal customers to a VIP group](../src/module-workflows-templates/CATALOG.md#look-after-customers) (`vip-auto-group-assignment`)
- [Thank customers for their fifth order](../src/module-workflows-templates/CATALOG.md#look-after-customers) (`loyal-customer-thank-you`)
- [Send a birthday coupon](../src/module-workflows-templates/CATALOG.md#sell-more) (`birthday-coupon`)
- [Win back customers who stopped ordering](../src/module-workflows-templates/CATALOG.md#sell-more) (`win-back-inactive-customers`)
- [Invite guests to create an account](../src/module-workflows-templates/CATALOG.md#look-after-customers) (`guest-order-registration-invite`)
- [Get an email about new business customers](../src/module-workflows-templates/CATALOG.md#look-after-customers) (`new-business-customer-alert`)

Ideas to build yourself:

- Move customers to a "Wholesale" group after their order count passes 10.
- Tag customers who haven't ordered in 180 days as "At Risk" for a win-back campaign.
- Condition a birthday campaign on `days_until_birthday` / `birthday_month` to stagger offers by month.
- Downgrade a loyalty tier when average order value drops below a set floor over time.
- Add a "High-AOV" attribute flag to customers whose average order value exceeds $250.
- Assign a dedicated account manager attribute when a B2B buyer's order history qualifies.
- Auto-subscribe customers to the newsletter after their second completed order.
- Build a "New Parent" segment when a customer buys from the Baby category twice.
- Re-segment a customer who relocates: on `customer.address_changed`, compare the hydrated `default_shipping_country` against the store's home country and move cross-border movers into an "International" group (or assign a tax/shipping-profile attribute) — the default-address leaves (`default_billing_country` / `default_shipping_region` / postcode / city) are absent-when-unset, so the branch simply doesn't fire for customers with no default address.
- Spot a guest placing their third order under the same email and route them into an account-creation offer (cross-referenced order history).

## Cart abandonment & recovery

Ready as a template:

- [Win back abandoned carts](../src/module-workflows-templates/CATALOG.md#sell-more) (`abandoned-cart-recovery-coupon`)

Ideas to build yourself:

- Abandoned-cart series: remind at 1 hour, offer 5% at 24 hours, offer 10% at 72 hours.
- Notify sales when a known wholesale buyer abandons a cart above $1,000.
- Send a "back in stock — finish your order" nudge when an abandoned cart's SKU restocks.
- Target the nudge by contents: on cart abandoned, only email when the cart contains any SKU in the "Premium" category (`Cart Items` ANY/ALL subtree).
- Escalate high-value abandoned carts to a human callback task instead of an email.
- Suppress recovery emails for customers who abandoned more than 3 carts this week.
- Wait for a `sales.order.updated` event per cart and thank the customer if they convert.

## Catalog & inventory

Ready as a template:

- [Get an email when stock runs low](../src/module-workflows-templates/CATALOG.md#manage-stock) (`low-stock-email`)
- [Get a weekly reorder list](../src/module-workflows-templates/CATALOG.md#manage-stock) (`weekly-reorder-list`)
- [Reorder from your supplier automatically](../src/module-workflows-templates/CATALOG.md#manage-stock) (`stock-threshold-supplier-webhook`)
- [Remove sold-out products from a category](../src/module-workflows-templates/CATALOG.md#manage-stock) (`sold-out-products-category`)
- [Don't sell products without an image or price](../src/module-workflows-templates/CATALOG.md#keep-products-in-order) (`unfinished-products-offline`)
- [Find unfinished products](../src/module-workflows-templates/CATALOG.md#keep-products-in-order) (`incomplete-products-list`)
- [Take empty categories out of the menu](../src/module-workflows-templates/CATALOG.md#keep-the-shop-tidy) (`empty-categories-menu`)
- [Redirect visitors of deleted products](../src/module-workflows-templates/CATALOG.md#keep-the-shop-tidy) (`redirect-deleted-products`)

Ideas to build yourself:

- Auto-disable any product whose stock reaches zero on the default source.
- Re-enable products automatically when replenishment pushes stock above the threshold.
- Move out-of-stock products out of their sale category and into a "Coming Soon" category.
- Set stock status on a specific MSI source when a warehouse feed marks it depleted.
- Tag products that have been out of stock for over 30 days for discontinuation review.
- Add newly-created products missing a description to a "Needs Content" category.
- Flag products with a cost above price (negative margin) for a pricing-team review.
- Auto-assign seasonal products to the "Holiday" category as a scheduled campaign kicks off.
- Notify (or webhook a wishlist fan-out) when a product comes back in stock — the `inventory.back_in_stock` trigger fires once when customers can buy it again.
- Email every shopper who wishlisted a product the moment it comes back in stock: `inventory.back_in_stock` (entity = catalog_product) fans out over the `product.wishlisted_customers` relation, giving each wishlisting customer their own execution (the relation cap bounds a viral-product blast; the same shape drives a price-drop alert off a catalog price-change trigger).
- Schedule a nightly scan for products whose MSI `salable_qty` has fallen at or below a reorder point and open a replenishment task (`catalog_product` condition on the `salable_qty` stock leaf; degrades to `qty`/`is_in_stock` where MSI is absent).

**Sanctioned price recipes** (no bespoke action needed — the base actions already cover them):

- Set a base price, scoped to the workflow's store view — `product.set_attribute` writes `price` at the execution's store scope, so a store/website-scoped roll-out touches only that scope: `{"type":"action","action":"product.set_attribute","config":{"attribute_code":"price","value":"19.99"}}` (`price` is not on the set_attribute denylist; only `sku` and `status` are).
- Clear an expired special price — `product.set_special_price` with `clear` removes the special price and its from/to dates together in one scoped write: `{"type":"action","action":"product.set_special_price","config":{"clear":true}}` (special-price *windows* themselves are a scheduled workflow + relative-date condition, not a trigger).

## Pricing & promotions

Ready as a template:

- [Catch price mistakes early](../src/module-workflows-templates/CATALOG.md#keep-products-in-order) (`price-change-check`)
- [Remove expired special prices](../src/module-workflows-templates/CATALOG.md#keep-products-in-order) (`remove-expired-sale-prices`)
- [Know which sales are about to end](../src/module-workflows-templates/CATALOG.md#keep-products-in-order) (`sales-ending-soon`)

Ideas to build yourself:

- Apply a special price with automatic from/to dates when a flash sale window opens.
- Set a clearance price automatically when a product's stock exceeds an overstock threshold.
- Generate and email a unique coupon to customers who cross a lifetime-spend milestone.
- Drop a win-back discount coupon into a re-engagement email for lapsed customers.
- Match a competitor feed via webhook and adjust special price within guardrails.
- Roll out a store-scoped price change only for a specific website, leaving others untouched.
- Auto-apply a loyalty-tier price attribute when a customer is promoted to a VIP group.
- Schedule a "release at 09:00 store time" price drop the morning of a product launch.
- End a promotion and restore regular pricing after exactly 7 business days.
- Detect a price drop steeper than 30% and revert it unless a merchandiser confirms within 24 hours (`approval` gate with a required timeout).
- Act on orders that redeemed a specific promotion: condition on the order's `applied_rule_ids` (multiselect, "is one of" the selected cart-price rules) to, say, tag every order that used the "Summer Sale" rule for a post-campaign audit, or suppress a stacking follow-up offer when a VIP rule already applied.

## Marketing, reviews & post-purchase

Ready as a template:

- [Ask for a review after delivery](../src/module-workflows-templates/CATALOG.md#handle-reviews) (`post-purchase-review-request`)
- [Thank customers for good reviews](../src/module-workflows-templates/CATALOG.md#handle-reviews) (`product-review-triage`)
- [Publish good reviews automatically](../src/module-workflows-templates/CATALOG.md#handle-reviews) (`publish-good-reviews`)
- [Answer bad reviews quickly](../src/module-workflows-templates/CATALOG.md#handle-reviews) (`bad-review-email`)
- [Welcome new newsletter subscribers](../src/module-workflows-templates/CATALOG.md#sell-more) (`newsletter-welcome-coupon`)
- [Remind customers of their wish list](../src/module-workflows-templates/CATALOG.md#sell-more) (`wishlist-reminder`)
- [Tell customers when a wish list product goes on sale](../src/module-workflows-templates/CATALOG.md#sell-more) (`wishlist-sale`)

Ideas to build yourself:

- Trigger a replenishment reminder timed to a consumable product's typical reorder cycle.
- Cross-sell: email accessory recommendations 3 days after a device ships.
- Send a "how's it going?" check-in email 14 days after first-time customers' first order.
- Enroll high-AOV buyers into a VIP early-access list via a segment action (Commerce).
- Ask for a referral after a customer's third successful, non-refunded order.
- Post-delivery: request an NPS score via webhook to a survey platform.
- Congratulate customers on a purchase anniversary with a loyalty bonus each year.
- Win back an opt-out: when a subscriber's status changes to Unsubscribed, post to an ESP win-back webhook — guests and account holders alike (`newsletter.subscription_changed`).
- Auto-approve trustworthy reviews: on `catalog.product.review_submitted`, when the Trigger Data `rating` is 5 stars and the reviewer's customer subtree shows `orders_count >= 2` (a repeat buyer), run `review.set_status` = Approved — the review is taken from the trigger context, no manual moderation. Closes the auto-moderation loop with `review.status_changed` (REV-T1/REV-A1); the action is idempotent and the engine's chain-depth guard bounds any set-status → status-changed re-trigger.
- Nudge a shopper who wishlisted a product but hasn't bought it: the `wishlist.item_added` trigger (entity = catalog_product, `customer_id` in the payload) starts a flow that waits a day, then emails a reminder — gated on the customer still not having purchased, expressible today as a customer-root condition over the sales pack's order-history aggregates (via fan-out to the wishlisting customer) or, for the volume-based variant, the `wishlist_items_count` aggregate ("has 3+ saved items but no recent order"). Rapid re-adds collapse to one run through the engine's per-entity debounce window.

## Notifications & internal alerts

Ready as a template:

- [Get an email when a page changes](../src/module-workflows-templates/CATALOG.md#keep-the-shop-tidy) (`page-change-alert`)
- [Get an email when a workflow fails](../src/module-workflows-templates/CATALOG.md#keep-the-shop-tidy) (`workflow-error-alert`)

Ideas to build yourself:

- Post an admin-inbox notification when any order over $5,000 is placed.
- Webhook a Slack/Teams channel on every new order from a strategic account.
- Email the warehouse a summary the moment an order flips to "Ready to Ship."
- Notify a store manager when daily orders from one customer exceed a set count.
- Ping on-call ops via webhook when the circuit breaker suspends a critical workflow.
- Notify the account owner in the admin inbox when a wholesale customer is created.
- Email a nightly digest of every product that went out of stock that day (aggregate trigger).
- Send a compliance officer an alert when an order ships to a restricted region.
- Notify finance when a customer's outstanding refunds exceed their lifetime sales ratio.

## Compliance, data & governance

Ready as a template:

- [Remove personal data on request](../src/module-workflows-templates/CATALOG.md#keep-the-shop-tidy) (`gdpr-anonymize-on-request`)
- [Delete accounts that were never used](../src/module-workflows-templates/CATALOG.md#keep-the-shop-tidy) (`delete-unused-accounts`)

Ideas to build yourself:

- Anonymize a customer's PII on request, with an explicit confirm step, for GDPR erasure.
- Unsubscribe and scrub customers who submit a data-deletion request via a support webhook.
- Wait for a legal-hold-cleared event before allowing an anonymization workflow to proceed.
- Auto-unsubscribe customers from the newsletter when they downgrade to a "Do Not Contact" group.
- Log an immutable order-time snapshot (revalidate off) for audit of what the order looked like.
- Flag orders to embargoed countries and stop the workflow with an audit comment.
- Redact stored card-adjacent notes by scrambling a custom attribute after N days.
- Route data-subject-access requests to an external DSAR system via signed webhook.
- Enforce retention by pruning execution history on a schedule (operations cron).
- Require a secret-backed signature on every outbound webhook so receivers can verify origin.

## Integrations & external systems (webhook → iPaaS)

- POST new orders to an ERP and capture the returned ERP order ID onto the Magento order.
- Sync new customers to a CRM and store the returned CRM contact ID as an attribute.
- Push shipment events to a 3PL and branch on the label-generation response.
- Call a tax-validation service on B2B orders and hold if the VAT ID fails.
- Send order data to a loyalty platform and apply returned points as a customer attribute.
- Trigger an email-service-provider journey via webhook on segment membership changes.
- Bridge to an iPaaS (Make/Zapier/n8n) with a signed webhook instead of a native connector.
- Verify addresses via a validation API and hold orders that fail before fulfillment.
- Notify a marketplace connector when inventory crosses a threshold to pause listings.
- Capture a fraud vendor's JSON response and validate it against a per-step JSON Schema.

## Scheduled & time-based automations

Ready as a template:

- [Get your daily sales by email](../src/module-workflows-templates/CATALOG.md#see-your-numbers) (`daily-sales-report`)
- [Get a weekly sales report by email](../src/module-workflows-templates/CATALOG.md#see-your-numbers) (`weekly-sales-report`)

Ideas to build yourself:

- Nightly sweep: cancel quotes/orders abandoned longer than the store's SLA window.
- Hourly: detect stock thresholds and publish alerts with hysteresis (fires once, not repeatedly).
- Weekly: flag products with zero sales in 90 days for a merchandising review.
- Every morning: release scheduled price changes at 09:00 in each store's local time.
- Month-end: email finance a roll-up of held and cancelled high-value orders.
- Quarterly: re-segment the customer base against updated lifetime-value tiers.
- Business-days-aware delays so a "wait 2 days" reminder skips the weekend.
- Time a follow-up to land exactly N business days after invoice, at a fixed local hour.

## B2B (Adobe Commerce pack)

- Assign a sales rep automatically when a negotiable quote is created above a threshold.
- Notify the company admin when a purchase order is submitted for approval.
- Auto-approve POs under a per-company spending threshold; route larger ones to a human.
- Alert finance when a company's available credit drops below a safety margin.
- Adjust a company's credit limit via action when their payment history qualifies.
- Welcome-onboard a newly created company with a templated multi-step sequence.
- Escalate a negotiable quote that is about to expire without a response.
- Notify the account team when a requisition list is updated for a strategic account.
- Branch workflows on buyer role so approvers and purchasers get different treatment.
- Reject POs that exceed a company's credit balance and notify the buyer with the reason.

## Agencies, workflow-as-code & platform

- Author workflows once and export them as versioned JSON to deploy across client stores.
- Ship a curated automation pack to a client via a data patch on `composer install`.
- Git-version workflow definitions and deploy them through CI without SSH access.
- Manage workflow CRUD entirely through the REST API from a deployment pipeline.
- Roll out a new automation in shadow mode first, reviewing simulated actions before going live.
- Dry-run a definition against a real order — from the CLI, the REST API, or the admin trace panel — and read step-by-step what it would do before enabling it.
- Design complex multi-way branching visually on the optional drag-and-drop canvas, then export the very same JSON definition.
- Install a ready-made template, answer its questions, try it with a real order without changing anything, then switch it on.
- Surface which workflows already run on the Orders/Customers/Products grids, right where merchants work, via the entity-grid visibility addon.
- Re-authorize imported definitions against the importing admin's ACL to enforce least privilege.
- Reuse one definition across websites, letting each store's timezone and scope resolve locally.
- Package a custom action as one class plus a `di.xml` entry — the connector SDK, no new plumbing.
- Test a workflow safely with a manual grid mass-action and a matched-count preview before enabling.
- Lint client workflow definitions against the published JSON Schema in CI as a quality gate.

## Reliability & safety patterns (built in)

- Debounce duplicate events so a rapid double-save can't fire the same workflow twice.
- Cap mass-runs and scheduled matches so a bulk import can't detonate the engine.
- Auto-suspend a workflow whose webhook keeps failing, before it burns the retry queue for days.
- Guard against loops when an action's mutation would re-trigger the same workflow.
- Clamp a fat-fingered `P1Y` delay to the max-delay ceiling instead of parking work for a year.
- Replay a failed workflow dispatch straight from the async-events admin grid.
</content>
</invoke>
