# Mage-OS Workflow Engine

[![CI](https://github.com/mage-os-lab/magento-workflows/actions/workflows/lint.yml/badge.svg)](https://github.com/mage-os-lab/magento-workflows/actions/workflows/lint.yml)
**Pre-alpha · 0.1.x-dev** · OSL-3.0

Merchants can automate work in Magento Open Source, Mage-OS and Adobe Commerce from the admin.
Choose when to start, which records qualify and what to do next. For example, put orders over 500 on hold for review.

| Start | Condition | Action |
|---|---|---|
| ![An order arrives](src/module-workflows-admin-ui/view/adminhtml/web/images/guide/order.webp) | ![Compare its total with 500](src/module-workflows-admin-ui/view/adminhtml/web/images/guide/condition.webp) | ![Hold the order for review](src/module-workflows-admin-ui/view/adminhtml/web/images/guide/hold.webp) |
| An order is placed | Is the total over 500? | If so, put it on hold |

Open **Marketing > Automation > Workflows** and choose **How workflows work** to try both outcomes.
Then set up the example, [choose a template](src/module-workflows-templates/CATALOG.md) or
[describe a workflow to MAGO](#use-mago). Test it on a sample record before turning it on.

[Try an order alert in a test shop](docs/26-merchant-beta.md). The engine uses Magento’s queue
and cron. External services are optional.

> [!WARNING]
> This is an early development release. APIs, the database schema and the format of workflows may change between
> 0.x releases. Do not use it in production.

## Requirements

- Magento Open Source or Adobe Commerce 2.4.5 or later, or a corresponding Mage-OS release.
- PHP 8.1 to 8.5, subject to your shop and [optional packages](docs/02-packages.md).
- Magento cron and the queue consumers. See [Operations](docs/15-operations.md).
- RabbitMQ or Magento’s MySQL queue. On MySQL, verify event delivery with your version of
  `mage-os/mageos-async-events` before using workflows. See the [MySQL queue change](https://github.com/mage-os/mageos-async-events/pull/57)
  and the [whole-shop test](dev/tests/shop/README.md).

## Installation

### Install the suite from this checkout

Use a development shop with a lock file. Put this revision in `extensions/magento-workflows`.
From the shop root, register the local packages and install the editor, gallery, approvals and commerce packs.

```bash
composer config --json repositories.workflows '{"type":"path","url":"extensions/magento-workflows/src/*","options":{"symlink":true}}'
composer require --no-interaction $(php extensions/magento-workflows/dev/tools/suite-packages.php)
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
bin/magento setup:db:status
bin/magento workflow:health
```

Start [cron and the consumers](docs/15-operations.md#required-infrastructure). On a new shop
the first health check can flag cron until it has run. Check again after a few minutes,
then [place a test order](docs/26-merchant-beta.md#check-a-real-order).

The selector reads the shop’s `composer.lock` and the local package manifests. It prints a Composer
requirement for each local package, including indirect dependencies, so the shop can keep its normal
stability settings. The checkout needs to stay in place while Composer links to it.

### Use MAGO

The command includes MAGO and the AI drafting tools on Magento 2.4.8 or later and the equivalent
Mage-OS framework with PHP 8.2 or later. Older shops get the editor and templates without the assistant.
For a first install without the two Workflows AI packages, pass `--without-mago` to `suite-packages.php`.
This leaves an existing shop assistant in place.

1. On the first visit to **Marketing > Automation > Workflows**, choose **Set up Mago**. The guide links
   to settings you can change. Under **Stores > Configuration > Mage-OS > AI Configuration**, add a service,
   choose a model, use **Test Connection** and save. Some providers need an
   [extra Composer package](docs/21-ai-assisted-authoring.md#connect-a-provider).
2. Under **Stores > Configuration > Mago Assistant > General**, enable the assistant and check the service
   under **API Settings**. With one configured service, both MAGO and Workflows can use the default.
3. Open **Marketing > Automation > Workflows** and choose **Build with Mago**. Try “Hold orders over 500
   for review.” Check the proposed steps, test with a sample order and turn it on only when ready.

A fresh installation leaves the assistant off until configured. Read access to MAGO and Workflows lets
a team member ask about runs. With permission to manage workflows, try “Which inventory triggers
can I use here?” or [check whether a step needs setup](docs/21-ai-assisted-authoring.md#check-what-your-shop-supports)
before asking for a draft. Chat alone can’t activate a workflow. The editor and templates work without
an AI service.

### Install selected packages

After registering the same path repository, you can select individual packages. For example,
to work with orders in the admin using JSON definitions, run the following and then repeat the
upgrade, compilation and health checks above.

```bash
composer require mage-os/workflows:@dev \
                 mage-os/workflows-admin-ui:@dev \
                 mage-os/workflows-actions-core:@dev \
                 mage-os/workflows-triggers-core:@dev \
                 mage-os/workflows-scheduler:@dev \
                 mage-os/workflows-sales:@dev
```

**Updating:** read [UPGRADE.md](UPGRADE.md) first.

## Packages

The `mage-os/workflows-suite` metapackage brings the engine and these modules.

| Package | What it does |
|---|---|
| `mage-os/workflows` | The engine: runs, queue, conditions, texts, stored keys, REST API and command line |
| `mage-os/workflows-admin-ui` | The pages under Marketing > Automation, the permissions and the notifications |
| `mage-os/workflows-canvas` | The visual editor. Without it, workflows are edited as JSON |
| `mage-os/workflows-templates` | [Ready-made workflows](src/module-workflows-templates/CATALOG.md) for the gallery |
| `mage-os/workflows-approvals` | A step that waits until somebody says yes or no |
| `mage-os/workflows-admin-extension` | Workflows and runs on the pages and lists of orders, customers and products |
| `mage-os/workflows-actions-core` | Steps for every kind of workflow: email, HTTP requests, calculations, loops over lists and more |
| `mage-os/workflows-triggers-core` | Delivers events to workflows, and the start "Workflow Failed" |
| `mage-os/workflows-scheduler` | Workflows on a schedule |
| `mage-os/workflows-sales` | Orders, invoices, shipments, credit memos, carts, cart price rules, coupons and [analytics queries](docs/25-analytics-queries.md) |
| `mage-os/workflows-customer` | Customers, addresses, saved payment methods and [customer segments](docs/07-actions.md#check-a-customer-segment) |
| `mage-os/workflows-catalog` | Products and categories |
| `mage-os/workflows-inventory` | Stock |
| `mage-os/workflows-review` | Product reviews |
| `mage-os/workflows-newsletter` | Newsletter subscriptions |
| `mage-os/workflows-wishlist` | Wish lists |
| `mage-os/workflows-cms` | CMS pages and blocks |
| `mage-os/workflows-url-rewrite` | URL redirects |
| `mage-os/workflows-webapi` | Calls to the REST API of the shop |
| `mage-os/workflows-tags` | Tags on orders, customers and products, and custom order fields. Brings `mage-os/module-tags`, which also works on its own |

These packages have additional requirements. The [checkout installer](#install-the-suite-from-this-checkout) adds the two AI packages on supported shops.

| Package | What it does | Needs |
|---|---|---|
| `mage-os/workflows-import-suppression` | Workflows stay silent during CSV imports, or start for imported products | `Magento_ImportExport` |
| `mage-os/workflows-msi` | Starts for inventory sources and orders ready for pickup | Multi source inventory |
| `mage-os/workflows-rma` | Returns | `MageOS_RMA` |
| `mage-os/workflows-b2b` | Companies and their members | `MageOS_B2BCompany`, not on Packagist yet |
| `mage-os/workflows-gift-card` | Gift cards | `MageOS_GiftCard`, not on Packagist yet |
| `mage-os/workflows-loyalty` | Loyalty points | `MageOS_Loyalty`, not on Packagist yet |
| `mage-os/workflows-blog` | Blog posts | `MageOS_Blog` |
| `mage-os/workflows-code` | [Run a JavaScript transformation](docs/24-javascript.md) | Node.js on web and queue hosts, worker configuration and a dedicated permission |
| `mage-os/workflows-webhook` | [Start a workflow from a signed message](docs/23-incoming-webhooks.md) | HTTPS and a sender supporting Standard Webhooks v1 |
| `mage-os/workflows-slack` | Messages to Slack channels | A Slack app |
| `mage-os/workflows-google-sheets` | Rows in Google Sheets | A Google service account |
| `mage-os/workflows-ai` | Draft workflows, generate text and answer questions | `MageOS_AiBase` and a provider |
| `mage-os/workflows-mago` | Check available triggers and actions, find templates, prepare drafts and inspect runs | `MagoAssistant_Mago` and `workflows-ai` |
| `mage-os/module-tags-graph-ql` | Read or change tags, customer notes and order fields through admin GraphQL | `MageOS_Tags` and GraphQL |

## Command line

| Command | |
|---|---|
| `workflow:health` | Checks queue, cron and stuck runs. Exits with an error when something is broken |
| `workflow:stats [--workflow-id=<id>]` | Number of runs by status, in total and in the last 24 hours |
| `workflow:run <id> --entity-id=<id> [--payload=<json>] [--dry-run]` | Starts a workflow for one record, or with `--dry-run` shows what would happen |
| `workflow:export <id> [--file=<path>]` | Writes a workflow as JSON |
| `workflow:import <file> [--activate] [--shadow]` | Creates a workflow from such a file, switched off by default |
| `workflow:template:list` | Lists the templates and whether they work in this shop |
| `workflow:template:install <code> [-p <key>=<value>] [--params-file=<file>] [--activate] [--shadow]` | Creates a workflow from a template |
| `workflow:secret:set <key>`, `workflow:secret:list`, `workflow:secret:delete <key>` | Stored passwords and keys. Values are never shown |

## Known gaps

- CI substitutes the Slack, Google Sheets and AI services. Check credentials and provider behavior in a test shop.
  The [MAGO walkthrough](docs/21-ai-assisted-authoring.md#try-mago-in-the-admin) covers a live provider.
- There is no feed of templates from the internet, only those in the packages.
- Check the [limits](docs/18-limitations.md) before relying on a workflow for a time-critical task.

## Documentation

| For | Read |
|---|---|
| **Merchants** | [Try the beta with a test order](docs/26-merchant-beta.md) · [Use cases](docs/17-use-cases.md) · [Test a workflow for your shop](docs/22-merchant-automation.md) · [Report queries](docs/25-analytics-queries.md) · [Limits](docs/18-limitations.md) |
| **Running it** | [Operations](docs/15-operations.md) · [Upgrade notes](UPGRADE.md) · [Permissions](docs/09-scope-acl-observability.md) · [Security](docs/10-security.md) |
| **Extending it** | [Own starts, steps and values](docs/20-extending.md) · [Triggers](docs/05-triggers.md) · [Conditions](docs/06-conditions.md) · [Actions](docs/07-actions.md) · [Calculations](docs/calculations.md) · [Admin pages and editor](docs/11-admin-ui.md) |
| **How it works** | [Overview](docs/01-overview.md) · [Packages](docs/02-packages.md) · [Data model](docs/03-domain-model.md) · [Definition format](docs/04-definition-format.md) · [Execution](docs/08-execution-model.md) |
| **Assistant and authoring tools** | [MAGO and AI-assisted drafting](docs/21-ai-assisted-authoring.md) · [Run Code](docs/24-javascript.md) |
| **Working on this repository** | [Tests](docs/19-testing-strategy.md) |

## Repository

`src/` has one folder per package, `spec/` the JSON Schemas with examples, `docs/` the documentation and `dev/` the
test runner and tools. CI checks declared module dependencies with
[`dev/tools/dependency-honesty-check.php`](dev/tools/dependency-honesty-check.php).

## License

**OSL-3.0**, see `LICENSE.txt` in every package. `mage-os/workflows-canvas` contains third-party code (React,
@xyflow/react and others) in its built JavaScript file. The licenses are in
[`THIRD-PARTY-NOTICES.txt`](src/module-workflows-canvas/THIRD-PARTY-NOTICES.txt), which CI compares with the lockfile.

## Contributing

Contributions are welcome. Please open an issue before starting significant work, so we can discuss the approach.

## Credits

Built by [Mage-OS](https://mage-os.org) contributors with extensive use of [Claude Code](https://claude.com/claude-code).
