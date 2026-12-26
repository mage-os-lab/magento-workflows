# Data model

```
workflow ── version (every earlier definition)
    ├────── draft   (changes that aren't live yet)
    └────── execution, a run (with a copy of the definition)
                └── execution step (one row per step, in a loop one per step and item)
```

A **workflow** has a name, a status, websites, a start (`trigger_type` is `event`, `schedule` or `manual`,
`trigger_ref` says which event or schedule), a record type (`entity_type`), conditions and the steps
([definition](04-definition-format.md)).

| Status | In the admin | |
|---|---|---|
| 0 | Off | Doesn't start. Runs that wait go on |
| 1 | On | |
| 2 | Trial run, changes nothing | Starts and records everything, but the steps change and send nothing |
| 3 | Off after errors | Too many runs in a row failed, see [Circuit breaker](07-actions.md#loop-prevention-storms-and-circuit-breaking) |

A **run** is `pending`, `running` or `waiting` while it is open, and `complete`, `failed`, `cancelled` or `skipped`
(the conditions didn't match, or the record is gone) in the end. `waiting_for` says what a waiting run waits for:
`time`, `event`, `approval`, or `retry` after an error. `mode` is `dry_run` for stored tests and `live` for all others,
also for runs of a workflow in status 2.

## Drafts and versions

- The editor saves into a **draft**. The workflow that runs changes only with "Apply changes".
- Every saved change of the live workflow raises `version` and stores what it was before in `mageos_workflow_revision`.
- A run keeps the definition it started with. It goes on in the same way after three days, even when the workflow was
  changed or that version was removed.

The REST API and the import change the live workflow directly.

## Tables

All names start with `mageos_`.

| Table | Content |
|---|---|
| **`workflows`** | |
| `workflow` | Workflows. `aggregation` is set for one run for all records, `fan_out` for one run per related record |
| `workflow_website` | On which websites a workflow runs. No row means all |
| `workflow_tag` | Tags in the list of workflows |
| `workflow_draft`, `workflow_draft_history` | The draft and the ten before it |
| `workflow_revision` | Earlier versions |
| `workflow_event` | Who turned a workflow on or off, imported or restored it |
| `workflow_deleted` | Names of deleted workflows, for the runs they leave |
| `workflow_execution` | Runs. `context` has the values of the start, `definition_snapshot` the definition |
| `workflow_execution_step` | Steps of runs, with input, result, error and number of attempts |
| `workflow_execution_event` | Failed attempts, and who continued or cancelled a run |
| `workflow_email` | To whom a run wrote, with subject and time |
| `workflow_debounce` | Which workflow ran for which record within the last seconds |
| `workflow_once` | Marks of steps that must not happen twice, such as an email |
| `workflow_daily_use` | What all workflows used on a day, for limits such as the one for AI requests |
| `workflow_batch`, `workflow_batch_item` | Records collected for one run for all |
| `workflow_secret` | Stored passwords, keys and connections, encrypted |
| `workflow_template_install` | From which template a workflow was made |
| **`workflows-approvals`** | |
| `workflow_approval` | Questions to the team and their answers |
| **`workflows-scheduler`** | |
| `workflow_schedule_state` | Last and next run of every schedule |
| `workflow_schedule_match` | Records a schedule already ran for. Every record gets one run |
| **`workflows-sales`** | |
| `workflow_abandoned_flag`, `workflow_unpaid_invoice_flag` | Carts and invoices that already started workflows |
| `workflow_coupon_recipient` | Who already got a coupon code from a workflow |
| **`workflows-customer`** | |
| `workflow_birthday_flag` | Birthdays that already started workflows |
| `workflow_segment` | Saved customer segment names and rules per website, with the original base currency |
| `workflow_segment_watch` | Active segment, event, mode and last successful check of each watching workflow |
| `workflow_segment_member` | Account IDs per watch and changes awaiting dispatch. Deleting the account or watch clears its rows |
| `workflow_erasure` | Email addresses of deleted customers until the runs have forgotten them |
| **`workflows-inventory`** | |
| `workflow_stock_state` | Stock at the last look, to notice changes |
| **`module-tags`** | |
| `tag`, `tag_order`, `tag_customer`, `tag_product` | Tags and who has them |
| `order_field` | Custom fields of orders |

`workflows-sales` also adds an index on `sales_order.customer_email`.

When a workflow is deleted, its open runs are cancelled and all its runs stay until the
[retention time](15-operations.md#retention--pii-pruning) is over. That is why `workflow_execution.workflow_id` has no
foreign key. A pause of the whole shop is in Magento's table `flag`.
