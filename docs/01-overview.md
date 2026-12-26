# Overview

A workflow has a **start**, **conditions** and **steps**. The start says when it runs: an event in the shop, a
schedule, or a click. The conditions say for which records. The steps say what happens, and they can branch, wait,
repeat and ask somebody.

One start for one record is a **run**. The page of a run shows every step, what went in and what came out.

## From an event to a step

1. Magento saves an order. An observer publishes the event `sales.order.created` through
   [`mage-os/mageos-async-events`](https://github.com/mage-os/mageos-async-events).
2. Its consumer passes the event to every workflow that starts with it. The dispatcher checks website, pause and
   the guards against endless loops and double starts, and creates the run.
3. The consumer `mageos.workflow.execute` checks the conditions and walks through the steps.
4. When a step has to wait, the run is parked in the database. A cron job wakes it, and the consumer
   `mageos.workflow.resume` goes on.

The steps run outside the checkout request. [Execution](08-execution-model.md) has the details.

## Decisions that shape the code

| Decision | Why |
|---|---|
| Everything runs in the shop | Queue workers run the workflow locally. External actions and AI features can send data to configured services |
| Conditions extend Magento's rules (`Magento\Rule`) | Attributes of products and customers are there without a mapping, own ones too |
| Triggers, steps, values and lists are DI pools | Other modules add theirs in the same way as the packages here, see [Extending](20-extending.md) |
| One JSON format for everything | The editor, the REST API, files and templates use the same [definition](04-definition-format.md) |
| A run keeps a copy of the definition | A change to a workflow never changes a run that is already on its way |
| Workflows act on the shop, other systems are called over HTTP | Slack and Google Sheets are packages of their own. Everything else goes through "Tell Another System (Webhook)" |

What isn't possible is in [Limits](18-limitations.md).

## Where to start

- **Building workflows:** the page "How workflows work" in the admin, then [Use cases](17-use-cases.md).
- **Understanding the code:** [Data model](03-domain-model.md), [Triggers](05-triggers.md),
  [Conditions](06-conditions.md), [Actions](07-actions.md), [Execution](08-execution-model.md).
- **Reviewing security:** [Security](10-security.md) and [Permissions](09-scope-acl-observability.md).
