# Packages

The [README](../README.md#packages) lists all packages and what they do. This page says what belongs where.

## Three kinds

- **Engine:** `mage-os/workflows` has no pages in the admin and brings no trigger and no action. It runs definitions,
  so it also works in a shop without the admin pages.
- **Shared parts:** `workflows-admin-ui`, `workflows-actions-core`, `workflows-triggers-core` and `workflows-scheduler`
  know nothing about orders or products either.
- **One package per area:** sales, customer, catalog and so on. Each brings its record types, triggers, conditions,
  steps, relations, option lists and search words together, so an area can be left out or switched off as a whole.

A shop without `workflows-sales` has no order steps, and nothing else breaks. A workflow that uses something missing
shows an error when it is saved, and a run that reaches such a step fails and says why.

## Optional packages

`workflows-canvas` and `workflows-templates` can be missing: workflows are then edited as JSON, and the gallery is
empty. Without `workflows-approvals`, the step "Ask for Approval" can't be used (`APPROVAL_MODULE_MISSING`).

`mage-os/module-tags` needs none of the other packages. It adds tags and custom order fields to the admin and the
REST API. `workflows-tags` lets workflows read and change tags. For the admin GraphQL interface add
`mage-os/module-tags-graph-ql`. Its queries and mutations require an authorized admin account.

The [checkout installer](../README.md#install-the-suite-from-this-checkout) adds `workflows-ai` and
`workflows-mago` on supported shops. Neither is required by the metapackage. MAGO uses the native assistant
and the shop’s AI configuration. An administrator still needs to set up a provider and enable the assistant.

`mage-os/workflows-code` adds the [Run Code](24-javascript.md) action. Install it separately
and configure a JavaScript worker on the web and queue hosts. The standard suite works without Node.js.

## Rules for new code

1. The package that needs a Magento module owns everything about its records.
2. A relation belongs to the package of the record it starts from: `order.customer` is in sales.
3. A value about a customer that comes from orders belongs to sales, which owns the orders.
4. An option list belongs to the package whose step uses it.
5. A package may require every module of the Magento base edition. It requires another workflow package only when it
   uses its classes. `dev/tools/dependency-honesty-check.php` fails when `composer.json` doesn't say so.
6. A module that shops remove, such as multi source inventory, is checked while running or gets its own package.

## Dependencies

- `mage-os/mageos-async-events` delivers events through the queue.
- `mage-os/mageos-common-async-events` publishes the standard events of Magento, such as a new order.
- `dragonmantank/cron-expression` calculates schedules written as a cron line.
- `mage-os/mageos-async-events-admin-ui` is a suggestion. It shows the raw events, which helps when looking for an
  event that never arrived.
