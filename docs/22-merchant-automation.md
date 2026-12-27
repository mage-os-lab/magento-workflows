# Choose a workflow and check it before launch

Start with a decision your team already makes. What record would you act on today?
Find a second record that looks similar but should be left alone. Those two examples
will tell you much more than a successful run on its own.

Open **Marketing → Templates** and search for the template name below. Check the
[installed packages](../README.md#packages), the websites in scope and
[who can change or run the workflow](09-scope-acl-observability.md#acl).
Keep the draft off and use **Test** in the [visual editor](11-admin-ui.md#visual-editor-workflows-canvas).
Read the steps that would run. For a real delivery or a change to an order, use a test shop,
sample records and an inbox you control.

## Which parcels need attention before the carrier arrives?

Use [Get a daily list of orders to ship](../src/module-workflows-templates/CATALOG.md#ship-on-time).
Set the waiting time to two days and send the list to the packing desk. At 8 am on
weekdays, the team gets up to 1,000 orders, oldest first. An empty list skips the email.

Try three fully paid physical orders in **Processing**, all placed on Monday morning.
By Thursday, the untouched order should be on the list. An order with one of two parcels
already shipped and a fully shipped order should both be absent. If the team also handles
split deliveries, give those their own queue. This list checks for the **first** shipment.

For a pick list by SKU, choose **Records with line items and total count** in **Get Orders**.
[Repeat over the orders, then their lines](08-execution-model.md#loops) using `item.lines`
for the inner list. Try two orders with three different lines between them. Check for three
line entries and keep the email outside both loops so the desk gets one message.

## When should support pause an order?

Use [Put orders on hold with a tag](../src/module-workflows-templates/CATALOG.md#stop-risky-orders)
when staff need to check a delivery address. Choose a tag such as `Address check`.
Adding it to an order that can be held should select the hold step. Adding `Gift wrap`
should leave the order alone. Agree who will release it once the address is confirmed.

If the decision depends on the order value, start with
[Ask before large orders are processed](../src/module-workflows-templates/CATALOG.md#stop-risky-orders).
Pick a reviewer and try a threshold of 750. In the same currency, an order for 750
should pass through and one for 750.01 should wait for a decision. **Rejection cancels
the order and emails the customer.** Check both outcomes with test orders.

Keep the order ID when another system needs to remove a reference after a record is
[deleted](05-triggers.md#order-deletion). Cancellation keeps the order in the shop.
Check that canceling a test order leaves the reference in place.

## Should a reminder still go out tomorrow?

Wait one day, then check whether the order is still unpaid. In a test shop, pay one order
during the wait and leave another open. Only the second should reach the reminder.
If orders already waiting should use a revised message, select **Use published changes
after this wait** before they enter the [wait](08-execution-model.md#wait-steps-schema-2).
Repeat any lookups or calculations you need after resuming.

## What should purchasing check on Monday?

Open [Get a weekly reorder list](../src/module-workflows-templates/CATALOG.md#manage-stock).
Choose a threshold of five and a buyer's inbox. Try two enabled simple products,
one with five units and one with six. Only the first belongs in Monday's email.
The lowest quantities come first. The buyer still decides how much to order.

To carry a new size in a second shop, use
[Set Product Websites](07-actions.md#list-products-on-a-website) for the changed variant.
Check the parent is listed there too. Verify that a sibling size keeps its current
websites. A listing alone cannot make an out-of-stock size available.

## Who is still waiting for a reply?

- **Returns desk.** With the returns package, set **Days without an answer** in
  [Remind your team of open returns](../src/module-workflows-templates/CATALOG.md#handle-returns).
  Compare two requests older than the limit. The new request needs attention.
  One already being handled should drop out.
- **Trade accounts.** With the [companies package](12-b2b.md), open
  [Don't keep new companies waiting](../src/module-workflows-templates/CATALOG.md#sell-to-companies).
  Send the weekday list to the person who reviews applications. Check that an overdue
  pending company appears and an approved one stays out. Approval remains a human decision.

## Which customers need a personal follow-up?

Use [Check Customer Segment](07-actions.md#check-a-customer-segment) to branch on a
customer's membership when a workflow runs. Choose the website before testing. Compare a
member and a nonmember, then inspect the path each would take. Send the task to your
team so staff can decide how to follow up.

If staff only want new arrivals, start on a [change in membership](05-triggers.md#customer-segment-changes).
The first check records existing members quietly. In a test shop, let that check finish,
then make one more customer qualify. Only the newcomer should start a run at the next check.

## Did a busy week bring in more money?

Use [Get Sales Figures](07-actions.md#compare-sales) to compare the last seven complete
days with the seven before them. Keep the same website and order filters. Check one
refunded order in the earlier week. If the earlier period had no sales, show the two
amounts instead of treating a missing percentage as zero.

For a breakdown by payment method, [choose the report columns](25-analytics-queries.md#rank-payment-methods)
and check the amounts against a small set of test orders before scheduling a summary.

## How will the team notice a problem?

Send [Get an email when a workflow fails](../src/module-workflows-templates/CATALOG.md#keep-the-shop-tidy)
to the person on duty. In a test shop, check that a failed run links to the right workflow
and that a successful run sends no alert. Before retrying, look at which actions have
already completed. Someone may already have received the message.

For a supplier connection, choose [how to handle a failed request](07-actions.md#http-requests).
A stock lookup can usually be repeated. When creating a purchase order, first establish how
the supplier handles a duplicate request. A timeout alone cannot tell you whether it arrived.

If a supplier starts the workflow, use a [signed incoming message](23-incoming-webhooks.md).
Agree on an event ID and test a repeat delivery before connecting the supplier's live account.

For more ideas, browse the [use cases](17-use-cases.md). Check the
[limits](18-limitations.md) before relying on a workflow for a time-critical decision.

## Background

[Issue #66](https://github.com/mage-os-lab/magento-workflows/issues/66) began with a feature
comparison based on published automation and analytics documentation. The walkthroughs in
[PR #122](https://github.com/mage-os-lab/magento-workflows/pull/122) use the bundled Mage-OS
templates. Follow the links above to see their settings and the packages each shop needs.
