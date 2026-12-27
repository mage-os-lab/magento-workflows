# 09 — Scope, ACL & Observability

## Scope (multi-store semantics)

- Workflows bind to **website IDs**; store-view granularity for conditions comes via the standard `store_id IN` condition.
- The dispatcher resolves the entity's store → website and skips non-matching workflows *before* evaluation.
- A workflow without a website runs for the whole shop. So when its only website is deleted, `TurnOffWithoutWebsite` turns it off and leaves a message in the admin.
- **Global entities** (customer on shared accounts, product) evaluate against the event's emitting scope, falling back to workflow scope. Document this explicitly — it's the one genuinely fiddly semantic in multi-store.

## ACL

- All resources are below **Marketing** (`Magento_Backend::marketing`), like the group **Automation** in the menu. A role gets the parents of what is chosen, so people who may only decide about approvals find them, too.
- Resources for **view / manage / enable** workflows. Turning a workflow on or off always takes `::enable`, also when a form or the REST API saves it. Changing a workflow that is on takes only `::manage`.
- A dedicated **`MageOS_Workflows::dry_run`** resource gates the dry-run panel and REST endpoints; it deliberately does **not** imply `::manual_run` (previewing a workflow is not running it — see [Operations §Dry-run](15-operations.md)).
- Testing and searching shows records, so it also takes the permission that shows them in the admin, such as `Magento_Customer::manage` for customers. A package that adds a record type names it in `di.xml` (`resources` of `MageOS\Workflows\Model\Lookup\RecordAccess`). Without it, runs only show the ID of the record and which steps ran: in the list, on the page of a run and over REST (`Model\Execution\RunAccess`). So do the records a "Get data" step looks up and the related ones conditions look at, such as the customer of an order. Starting a run over or trying it again takes the permission for its record, like a start by hand.
- **Per-action-group authoring gates** (`MageOS_Workflows::action_sales`, etc.): a merchant admin who can't cancel orders can't author a cancel-order step. These have a resource of their own: deleting customers (`action_customer_delete`) and products (`action_catalog_delete`), creating attributes (`action_catalog_create_attribute`), URL redirects (`action_redirect`), custom variables (`action_variable`), rows in Google Sheets (`action_sheet`), AI steps (`action_ai`) and calls to the Mage-OS API (`action_api`). "Get data" steps use the permission of the records instead (`Magento_Customer::manage`, `Magento_Sales::actions_view`), also in test runs and for the number of matches.
- Executions run under a **system context** (`AppArea` = crontab-like). The version history names who applied a version, a draft who saved it last, and `mageos_workflow.enabled_by` who turned the workflow on; workflows from before that have no name. Definition saves are also logged.
- The dispatcher checks the website of the record. A change to an admin role does not automatically suspend
  all workflows that account enabled. Inspect `former_owners` in the health check. For
  [calls to the shop API](07-actions.md#calling-the-mage-os-api), the engine also checks the current
  owner and integration at execution time.
- The approvals inbox uses `MageOS_Workflows::approvals_view` and the decision uses
  `MageOS_Workflows::approvals_decide`. Configure the assignee on each [approval](08-execution-model.md#approval-steps-schema-4).
- [Run Code](24-javascript.md#permissions-and-the-assistant) requires `MageOS_WorkflowsCode::run_code` in
  addition to the workflow permissions for the operation. This also applies to testing and saving drafts.
- Workflows in MAGO uses `MagoAssistant_Mago::assistant_read` and the workflow viewing permission.
  Finding templates, checking available steps and preparing drafts require workflow management access.
  The catalog checks record and action permissions. Opening setup requires the corresponding permission
  for connections or AI configuration. The assistant’s skill settings
  can also disable this tool. See [the walkthrough](21-ai-assisted-authoring.md#try-mago-in-the-admin).

## Observability

- **Execution grid** — filterable by workflow / status / entity.
- **Drill-down timeline** per execution showing each step's status, duration, result, and error.
- **Correlated tracing:** executions link to the async-events trace UUID, so the full path *event → delivery → execution* is one correlated view.
- **Fan-out lineage:** fanned-out child executions carry an indexed `origin_uuid`; the execution grid's "Caused by" filter returns every child dispatched from one source event.
- **Dry-run rows:** admin dry-runs persist as `mode = 'dry_run'` execution rows (a marker only — never a side-effect predicate), feeding the same execution grid and trace panel as live runs.
- **No search index of runs.** Runs stay in the database, where the grid filters them and where they are cleaned up and anonymized. Async Events indexes its own event log, which only has the event's name and the IDs of the workflow and the run ([Security §PII containment](10-security.md#pii-containment)).
- **Monitoring events:** emit `workflow_execution_complete` / `workflow_execution_failed` as ordinary Magento events for monitoring integrations.
- **CLI counters:** a `workflow:stats` command for quick prod triage.

Failure UX for merchants (readable error messages, daily digest email) is covered in [Admin UI §Merchant accessibility](11-admin-ui.md#finding-your-way-around).
