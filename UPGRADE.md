# Updating Workflows

These notes cover the unreleased changes since the previous 0.1 development version. Try the update on a copy
of the shop first. Keep a database backup and the matching code and Composer lock file together for rollback.

## Before updating

1. Record which workflows are on, which runs are waiting and which approvals are open. Check whether the shop
   has paused workflows. Let active deliveries finish, then stop cron and the queue consumers
   for the deployment. Restart all workers on the same revision. For events without an ID, the
   new repeat check uses the last accepted time. It cannot recognize an older version's time
   buckets. If an event was interrupted, check its run history before replaying it.
2. Update the workflow packages together. For a path repository, check out the intended revision first. If you
   installed the checkout with the [suite installer](README.md#install-the-suite-from-this-checkout), run it again
   to include new local requirements. Use the same MAGO option as before. For a versioned install, include the
   tags packages in a targeted update if installed. Review the Composer changes before deploying. Mirrored path
   packages need to be recopied when only their source files changed.
3. Check the [package list](docs/02-packages.md) if you install individual packages. The suite now includes
   the visual editor, the template gallery, approvals, tags, the web API and additional integrations.
   Keep the packages used by existing workflows and waiting runs installed.

## Apply the update

Run these commands from the shop root. Follow the shop's usual deployment process for static admin files.

```bash
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

The data patches update condition names and comparisons with empty values, identify the record type of older
runs and distinguish waits for time, events and approvals. A shop that was paused stays paused. The switch
is now on the **Workflows** page. The default columns of the workflow and run lists reset. Saved views stay.

## Recover orders left pending on a RabbitMQ shop

Earlier versions could publish a workflow message to the database while its consumer listened on RabbitMQ.
The updated publisher, queues and consumers follow the shop's queue configuration. Stop the old workers
before switching code. Keep the original queue and run records. Reimporting a workflow or placing another
order creates separate work.

1. Before restarting workers, check pending runs for actions that are no longer appropriate. End those runs
   first. Pausing workflows prevents new starts. It does not cancel existing runs.
2. Restart cron and the consumers. The [resume sweeper](docs/15-operations.md#health-checks-reference)
   resends eligible messages after ten minutes and backs off between attempts. For runs created before
   queue timestamps were recorded, the clock starts at the trigger time.
3. Check **Marketing > Automation > Workflows**. After 24 hours automatic resend stops. Inspect the order
   and run history before choosing **Run now** or **End**. Waits and open approvals keep their own deadlines.
4. Compare the original run IDs and order history. A duplicate message for a completed run should have
   no effect. If a worker stopped during an external call, check the receiving service before retrying.

## Check the workflow defaults

The step history table gains a nullable `parent_iteration` for [loops inside loops](docs/08-execution-model.md#loops).
Finish `setup:upgrade` before starting the updated workers. Earlier runs have no outer position.

- New loops created in the editor stop before the first item when the list is too long. Existing loops
  keep processing the first items up to the shop limit. Check **Stop if the list is too long** on each outer loop.
- Timed delays keep the starting version unless you enable [published changes](docs/08-execution-model.md#published-changes-during-a-delay).
  Check the total delay on each affected path and repeat lookups after the wait if later steps use them.
- [HTTP requests](docs/07-actions.md#http-requests) keep the existing retry schedule. Before selecting
  **Up to 24 hours**, check that the receiving system can handle a repeated request.
- [Run Code](docs/24-javascript.md#set-up-the-optional-package) needs a separate package, worker setup and
  permission. An upgrade of the suite alone leaves it unavailable.

## Review calls to the shop API

Find workflows using **Call the Mage-OS API**. Each live call needs the permissions of both the configured
integration and the account that turned the workflow on. Check the route and any field permissions for each.
If the workflow predates ownership records or the account is no longer active, have an authorized account
review and enable it again. A successful preview alone doesn’t exercise the live permissions.
Check waiting runs as well, since they may reach an API step after the deployment.

## Check marketing emails before resuming

New copies of **Win back abandoned carts**, **Welcome new customers** and **Thank customers for their fifth
order** need the newsletter package. They check the subscription before issuing a coupon and again when
sending each email, including a retry.

**Updating the packages leaves existing copies of those templates unchanged.** Review any customized copies.
Add the **Is Newsletter Subscribed** condition before the first step and after waits, before generating a
coupon. Select **Only send to newsletter subscribers** on each marketing email. For a Magento email template,
include a link using `{{var unsubscribe_url}}`. See [Email settings](docs/07-actions.md#marketing-email). You can also install a new copy, apply your changes and
turn the old one off before turning on its replacement.

Check waiting runs separately before restarting the workers. Runs already waiting on their starting version keep its steps.

## Review copies of corrected templates

Existing copies keep their old steps. Install a new copy or change yours if you use one of these.

- Holds, alerts and tags for large orders, and **Win back abandoned carts**, compared the total in the currency
  of the order. They now use the currency of the shop. This matters in shops with several currencies.
- **Win back abandoned carts** could send the coupon to somebody who had just ordered the cart.
- **Hold large orders from new customers** missed two large orders placed within a minute.
- **Find orders stuck in processing** missed orders that were paid at checkout. It now runs every morning.
- **Spot unusually large discounts** reported too much where discounts apply to prices with tax.
- **Thank customers for their fifth order**, **Invite guests to create an account** and **Move loyal customers to a
  VIP group** could write to the same person again, and **Thank customers for large orders with a gift card**
  rewarded partly refunded orders.
- **Remind customers of their wish list** wrote once per product, also to customers without a newsletter
  subscription. Subscribers now get one email with up to 20 in-stock products and a link to the full wish list.
  The reminder is skipped if they have ordered since their last addition.
- **Get a weekly reorder list** included products whose stock isn't managed.

## Verify the shop

Restart cron and the consumers with the updated code. Run `bin/magento workflow:health` and
`bin/magento workflow:stats`. Check [queue requirements](README.md#requirements) if events do not arrive.
Open a saved workflow and check its start and conditions. In your test shop, let one delay expire and answer
an open approval. Check that each run continues once and the expected record changes.

## Roll back safely

Stop checkout and other writes, cron and consumers before restoring a snapshot. Reconcile orders, messages
and external actions since the backup first. Restoring the database cannot undo a sent email or refund.
Restore the matching code, package versions, configuration and database together. Keep later broker messages
separate until you have matched them to the restored run IDs. Rebuild generated code and static assets, flush
the cache and check the schema with `bin/magento setup:db:status`. Verify a test order before resuming traffic.
On a release that still has the queue mismatch, keep automated work stopped until routing is corrected.
