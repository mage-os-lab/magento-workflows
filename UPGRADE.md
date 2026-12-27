# Updating Workflows

These notes cover the unreleased changes since the previous 0.1 development version. Try the update on a copy
of the shop first. Keep a database backup and the matching code and Composer lock file together for rollback.

## Before updating

1. Record which workflows are on, which runs are waiting and which approvals are open. Check whether the shop
   has paused workflows. Stop cron and the queue consumers for the deployment.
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

## Verify the shop

Restart cron and the consumers with the updated code. Run `bin/magento workflow:health` and
`bin/magento workflow:stats`. Check [queue requirements](README.md#requirements) if events do not arrive.
Open a saved workflow and check its start and conditions. In your test shop, let one delay expire and answer
an open approval. Check that each run continues once and the expected record changes.
