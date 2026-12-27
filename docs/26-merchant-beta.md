# Try an order alert in a test shop

Try this in a development shop with sample orders and a mail catcher. You'll send your team
one email for a new order over 500. The order keeps its status. Use a single currency for
this exercise. The order total includes shipping, tax and discounts.

## Start with a template

1. Open **Marketing > Automation > Workflows** and choose **Browse templates**.
2. Search for **Email your team about large orders**. Check the steps, keep the amount at
   **500** and enter a test address your team can check. Choose **Use this template**.
3. Leave the workflow **Off**. Choose **Test**, select an order and choose **Run test**.
   Repeat with the totals below. Tests show the proposed email without sending it.

| Order total | What to expect |
|---|---|
| 499.99 | Skip the email |
| 500.00 | Skip the email because the rule says **more than** |
| 500.01 | Show one email to the team with the order number, amount and a link to Admin |

Check the recipient and open the step details to review the message. If the shop says mail
is disabled, ask the person running the test shop to set up local mail delivery first.

## Check a real order

1. Choose **Turn on** for just this workflow. Place a new test order through checkout with
   a final total over 500. A saved order you selected for a test won't trigger a new run.
2. Open **Run history**, find the order and inspect the email step. Check that the test
   inbox has one alert for that number. Open the link as a user allowed to view orders.
3. Place another order for exactly 500. Check for a skipped run and no alert.
4. Choose **Turn off**. Place one more order over 500. There should be no new run or alert
   from this workflow. Keep it off before trying another way to build the same rule.

**No run yet?** Check that the workflow was on when the order was placed, that workflows
aren't paused and that the order belongs to a selected website. Ask your administrator to
check [cron and the queue](15-operations.md#required-infrastructure). A run marked
**Pending** has reached Workflows and is waiting to be processed.

**Failed email?** Open the run and read the failed step. Correct the problem and check
the mail catcher before choosing **Try again now**. If the mail system already accepted
the message, a retry could send a second copy.

## Try the same rule another way

- **From scratch** — Choose **Create workflow**, then **Order Created**. Open the starting
  card and choose **Add condition**. Choose **Order Total**, **is more than** and **500**.
  Use the **+** below it to add **Send Email**. Enter the team address. Use **Insert a value**
  to put **Order number** in the subject and **Order total** in the text. Give the workflow
  a name. Test the same totals before turning it on.
- **With MAGO** — If [MAGO is set up](21-ai-assisted-authoring.md#connect-a-provider), choose
  **Build with Mago**. Ask for the draft below. Check the recipient, amount and comparison in
  the editor. Only turn it on after the tests match the table.

> When an order is created and its total is strictly greater than 500, email
> team@example.com with the order number in the subject and the total in the message.
> Leave the order unchanged and save a draft for review.

## Prepare the test shop

The beta exercise targets **Mage-OS 4.2.0, PHP 8.4 and RabbitMQ**. Use an isolated test
database, queue virtual host and mail catcher. Keep real customer data and credentials
out of test prompts, screenshots and reports.

- [Install the suite](../README.md#install-the-suite-from-this-checkout) from one revision.
  On a first install, pass `--without-mago` to `suite-packages.php` to omit the Workflows
  AI packages. That leaves an existing shop assistant in place. To test an upgrade, follow
  the [backup and rollback instructions](../UPGRADE.md) first.
- Run [Magento cron and the three consumers](15-operations.md#required-infrastructure).
  After cron has run, check `bin/magento setup:db:status` and `bin/magento workflow:health`.
  Check the order through checkout even if the commands pass.
- Give testers the [permissions](09-scope-acl-observability.md#acl) they need. Check that
  a colleague allowed to edit and test but unable to activate workflows can preview the
  email and cannot turn the workflow on. Account for [run history](10-security.md#pii-containment)
  when deciding who can view the results.
- Some [templates](../src/module-workflows-templates/CATALOG.md) require optional packages
  or external services. The alert above works with the standard suite. See the
  [shop tests](../dev/tests/shop/README.md) for what they exercise and which services they
  substitute. The [database queue](15-operations.md#db-queue-no-rabbitmq) is a separate
  compatibility test that uses a development revision of Async Events.

When reporting a problem, include the shop and Workflows versions, queue type, which path
you tried, the expected result and what happened. Use sample data and remove addresses,
access keys and private links. Report suspected security problems privately to the maintainers.
