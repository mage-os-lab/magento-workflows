# 11 — Admin UI

Everything is in the group **Automation** of the Marketing menu: Workflows, Runs, Approvals, Templates, Connections and Settings (Stores > Configuration > Workflows). A role that only has permissions for workflows sees this group and lands on its first page after the login. Pages only offer what the user may do: an entry of an "Actions" menu names its permission as `config/aclResource` (`Ui\Component\MassAction`). A number at **Approvals**, and at the Marketing entry above it, says how many open questions this user can decide (`MenuBadge` of `workflows-approvals`).

## The form, for shops without the visual editor

With `workflows-canvas` installed, `workflow/new` and `workflow/edit` open the visual editor. Without it they open a form: name, status, start, conditions and steps as JSON, runs and earlier versions. The form saves the live version directly.

**Run now** opens a dialog (`run-now-modal.js`) with the latest records of the kind the workflow works with (`RecentEntityProvider`) and posts to the Run controller (`::manual_run`). Lists and pages show names everywhere. A code is only shown when nothing knows a name for it.

## The pages

**Drafts.** Saving changes to a workflow that ran before (`workflow/saveJson`, or the visual editor) stores a draft. The live version keeps running until **Apply** (`workflow/apply`) checks the draft and makes it the next version. Every applied version is kept with date and user; restoring one creates a draft. `workflow/versions` lists them with the old and new value of every change ("3 days" to "1 day") and says when a version is the same as an earlier one. An open editor sends a random `session` with every save: its first change puts the draft from before aside, so does restoring or discarding. The last ten of a workflow are in `drafts` and come back with `workflow/restoreVersion` and their `draft_id`. Saving and applying check whether someone else saved in the meantime (HTTP 409). The classic form, REST and the import write the live version directly and leave an existing draft alone: the form says that there is one, and `apply` warns that it is outdated.

**List.** Above it are the runs of today, failed runs of the last seven days, runs that are being tried again and open decisions, each a link to exactly these runs. One row per workflow with a switch, last run, runs and errors of the last seven days (one grouped query per page), tags, search, filters, duplicate, open and save as a file. A scheduled workflow shows its schedule and the next time (`TriggerDescriberInterface`). Changes that aren't live yet are marked and can be applied from the menu of the row. Switching keeps the row where it is and can be undone. Turning a workflow off asks what to do with its open runs. A shop without workflows sees what they are for and four templates instead of an empty table.

**Pause all.** The button above the list stops every workflow of the shop at once (`workflow/pauseAll`, `::enable`). As long as they are paused, the lists, the runs and the tab on orders say so, with who did it and when. A pause can have a day on which it ends by itself. `PauseSwitch` keeps the last 20: an order that came in during one says so on its page, and for three days the list of workflows says how many orders came in meanwhile, with a link to exactly these (filter "Came in while workflows were paused" in the list of orders, `MissedOrders`).

**Runs.** The list finds runs by order number, email or SKU (`EntityLookupPool::findIds()`) and by the address of an email they sent (also as a filter), says in one line what each run did (`RunSummary`, whose level gives the status its colour: a run without a result is grey, not green), and has buttons for today, seven days, failed, waiting and "needs a decision". Runs whose conditions didn't match are left out, and a link shows them. Filters are in the address, so a link always shows what it says, and the menu opens the list without filters. Tests of the editor are hidden unless you filter for them.

**A run.** The page shows what it was for, what started it, what the conditions found, and what each step used and returned, every attempt with its time included. Secrets are masked. Results read like in texts (`ReadableValue`), and what an action returns without naming it in `getOutputFields()` is behind "More". While a run goes on, the page refreshes itself. "Back" leads to where you came from.

- **Try again now** goes on at the step that failed, with the live version of the workflow. Steps that worked aren't repeated. It is on the run, in the list of runs for the selected rows, and in the list of workflows for all failed runs of one workflow (`execution/retryNow`). `workflow/apply` and `workflow/toggle` count them as `openRuns.failed`: the last seven days, without those that were started over.
- **Start over** begins a new run with the original data.
- **Cancel run** ends a run that waits or is stuck. A step that is being executed finishes, the next one doesn't start.
- All need `::manual_run`.

**Approvals.** The list shows open decisions first, and decided ones with the person, the time and the note. The page has the question, what happens after yes, no and no answer, and the facts of the run. It is on the page of the run, too, for those with `::approvals_view`. There are two notes: one that later steps can use as `steps.<key>.note`, only shown if one does, with a sentence that says who gets it (`Model\NoteReaders`), and an internal one that stays with the run. A decision about an order is also a comment of the order that customers don't see (event `mageos_workflows_approval_decided`). The step can name a person or a role, ask for a note with every rejection and remind people until they decide (`Cron\SendReminders`). An order that waits for a decision says so on its page (`Block\Adminhtml\Approval\OpenDecisions`), "Unhold" asks first, and the question shows the status the order has now. A decision made or no longer needed also marks its message behind the bell as read.

**How workflows work.** `help/index` answers the questions merchants ask first, with the numbers of this shop: how often a step is tried again, when a workflow is paused, how long runs are kept.

**Connections.** `connection/index` lists the stored accounts and keys, what they are and which workflows use them, live or in a draft (`ConnectionUsage` reads the definitions). Removing one that is in use names the workflows and asks again.

**What an AI provider adds.** Help and Connections say so when none is set up yet, with a link for people who may do it (`Model\AiSetup`, which asks the same `EditorConfigPool` as the editor). A template says what it needs, a Slack workspace for example, from `NeedsSetupInterface` of its steps, with a link for people who may open the page.

**Settings.** What a merchant decides comes first. Limits that protect the shop are in the group "Advanced". Settings for shops without the visual editor aren't shown, `bin/magento config:set` knows them.

**Search at the top.** It finds the pages of the menu, also for "automation" or "rule", and workflows by name (`GlobalSearch`), before Magento's settings.

**Records.** The order, customer and product page list their runs with what happened, and can start a workflow by hand after asking. A customer has the runs of their orders, carts and reviews, too, and those that wrote to them (`RecordHistory`). "Workflow emails" on orders and customers lists date, recipient, subject and workflow. "Why didn't another workflow run?" lists the workflows for this kind of record that never ran here, with the reason. The order, customer and product grid have the mass action **Run a workflow** for up to 50 records. It offers workflows that are on, belong to that kind of record and don't start with a document such as an invoice.

**Problems.** The first failed run of a workflow puts one message into the admin's inbox (the bell), without the error itself, because that can name a customer (`Observer/TellAboutProblem`). While runs keep failing there is one a week, and a new version of the workflow starts again.

**Error emails.** With an address in `mageos_workflows/notifications/error_email`, a failed run sends an email, at most one per workflow and week.

## Files

"Save as file" and "Open a file" of the list and the editor use one format, `mageos-workflow-export/1`. REST and the command line read the same.

`POST mageos_workflows/workflow/import` (`::manage`) takes the content of a file as `workflow`, or an upload as `file`, and answers with JSON:

```json
{"ok": true, "workflow_id": 12, "url": "…/edit/workflow_id/12", "messages": ["Step \"Email the team\": is team@example.com right for this shop?"]}
```

The new workflow is off. A name that exists gets a number, "Cancel unpaid orders (2)". `messages` says what belonged to the other shop and has to be checked here: choices this shop doesn't have (they are left out), choices by number such as a customer group, and email and web addresses. The editor lists them until they are done. A file that can't be used gives `{"error": "…"}` with the reason and changes nothing.

## Above other lists

A line above the lists of orders, customers, products, reviews, invoices, shipments and credit memos says how many workflows are on for them, how many of their runs need a decision, and has "Create workflow" (`::manage`). Both numbers are links to exactly these rows. The line sits beside the list, so extensions that replace a list are unaffected.

It needs `MageOS_Workflows::view` and the setting "Show Workflows Above Other Lists", `mageos_workflows/general/expose_on_entity_grids` (Yes/No, default **Yes**). Counts come from a cached `WorkflowCountProvider`, invalidated on workflow save/delete.

Ships in the optional **`MageOS_WorkflowsAdminExtension`** module
(`mage-os/workflows-admin-extension`) — disable it and the native grids revert byte-for-byte. See
[Discovery — Entity-Grid Visibility](discovery/entity-grid-visibility.md) for the full design and
rationale.

## Shadow mode (v1, nearly free)

Enable a workflow in `shadow` status: conditions evaluate on live traffic, actions log their would-be effect via `simulate()`, nothing mutates.

This is the **single highest-leverage confidence feature** for merchants ("run it for a week, look at what it *would have* done") and it costs one enum value plus the simulate path that dry-run already needs. Ship it before dry-run — it's the same machinery with a status flag.

## Dry-run (edit form)

A **"Dry run"** button on the workflow edit form (gated on `MageOS_Workflows::dry_run`) previews what the *currently edited* definition — saved or not — would do to one entity, with no side effects. It stashes the in-progress definition/conditions via `sessionStorage` and opens the dry-run page, which restores them, so a preview never requires a save.

`GET mageos_workflows/data/entitySearch?entity_type&trigger_ref&q` lists what the trigger can start with: open carts for "Cart Abandoned", reviews with their stars, invoices with their number. Each item has a `hint` that tells records apart and a `payload` with the values the event adds; send that along with the test. While a shop has no such record, any order or product is offered with `payload: null` and the test uses example values. A module adds this for its own trigger with a `TriggerRecordsInterface` registered in `TriggerRecordsPool`, `AbstractTriggerRecords` does most of the work.

The page carries an **entity picker** backed by a per-entity-type `RecentEntityProvider` (most-recent, up to 20, no condition filtering in v1; manual id entry always available — providers ship for every hydrated type: orders in admin-ui, and quote/customer/product/subscriber in their domain packs) and, on run, renders the **trace panel**: one row per visited step with a plain-language label ("Would run", "Would fail", "Skipped", "Production would stop before here"), the `would` summary, the edge taken, and a **"Technical details"** expander (interpolated + redacted config, condition detail, delay timing, notes, path ids). Waits show **both** outcomes; a failed step does not stop the preview, so all problems surface at once.

Dry-runs of *saved* workflows are persisted as `mode=dry_run` execution rows by default (audit + reuse of the execution view), pruned aggressively; unsaved-definition runs are transient. See [08 — Execution Model](08-execution-model.md#dry-run-synchronous-preview) for the walker semantics and [15 — Operations](15-operations.md#retention--pii-pruning) for the retention knob.

## Template gallery

A bundled-first gallery ([implementation/06](discovery/implementation/06-template-gallery.md)): a merchant picks a template, answers a few questions, and installs a working workflow — **created disabled or in shadow mode**, never auto-enabled — that they dry-run, inspect in plain language, and enable.

- **Card grid** (`template/index`): one server-rendered card per template with its description, under the heading of its topic ("Sell more", "Get paid", …), with a search field and buttons for the topics, which count what the search finds. Incompatible templates render greyed-out at the end of their topic with the *reason* ("Requires the `marketing.generate_coupon` action, which is not installed") — `CompatibilityChecker` evaluates `requires` (triggers via `TriggerRegistry`, actions via `ActionPool`, `schema ≤ SCHEMA_VERSION`, module presence, edition, and a default-locale check). No `ui_component` grid for ~50 items.
- **Preview in the editor**. Choose **View steps** to see the whole template. A phone in portrait or landscape shows all branches until you pan or zoom. For a wide diagram, open **Steps** on the bottom toolbar. The list shows which step and outcome lead to each action. In **Ask before large orders are processed**, choose the action marked **Rejected** to inspect the cancellation. Arrow keys move through the list, Enter opens the selected step and Escape dismisses the list. **Show setup** brings back your answers. Inspecting steps creates no draft and starts no run.
- **Detail** (`template/view`), for shops without the visual editor: what the workflow does, in one sentence with the *default* answers (the same `PlainLanguageRenderer` the grid uses), what the template asks for, and why it can't be used if something is missing.
- **Install form** (`template/install`): one field per parameter, rendered as a real typed widget from the [F6 option-source union](discovery/implementation/00-foundations.md#f6--rest-metadata--validate-endpoints-plainlanguagerenderer-relocation) plus the entity option-source registry. The parameter `type` is a closed set — `string | number | email | url | duration | select | secret` or `entity:<alias>`: a bounded source (inline `options`, or an alias the registry marks bounded, e.g. `entity:customer_group`) renders a **select** filled from the source's full, uncapped list — a "bounded" list that tops the block's select ceiling (200 rows) degrades to the search picker instead of truncating; a large/search source (`options_search`, or a search-typed alias like `entity:salesrule`) renders a **searchable picker** backed by `mageos_workflows/data/options`; `duration` renders a **days/hours/minutes composite** (the raw ISO-8601 input remains only as the no-JS fallback and for intervals the composite cannot represent, e.g. `P1DT12H`); `number` renders a number input honoring the parameter's `min`/`max`/`step`; `url` renders a URL input; `secret` is unchanged (names a secret, optionally carries a new value). An authored `note` on the parameter replaces the note the widget would derive on its own. Widgets are convenience only — `ParameterEngine` re-validates every submitted value server-side on all three install paths (admin, REST, CLI): numbers against `min`/`max`, durations through `\DateInterval`, URLs against `http`/`https`, and `entity:*` values against the mapped option source (skipped when that source's pack is absent). **"Install as shadow" is default-on.** POST installs and redirects to the workflow edit form with a "dry-run, review, then enable" next-steps notice.
- **Pipeline:** the install path *is* the untrusted-import path — `TemplateInstaller` schema-validates the envelope, compat-checks, substitutes `%param.*%` tokens (leftover = hard error), lifts `template.workflow` into a synthetic `mageos-workflow-export/1` envelope, and hands it to `WorkflowImporter` in `ADMIN_CONTEXT` (so every action re-authorizes against the current admin). Provenance ("installed from X v1.2") records to `mageos_workflow_template_install`; pick-or-create secrets are written **after** a successful save, so a failed install leaves no orphaned secrets.
- **CLI / patches:** `bin/magento workflow:template:list` and `workflow:template:install <code> --param k=v --params-file f.json` (SYSTEM mode, the same untrusted-import warning); `InstallTemplatePatch::forTemplate('code', [...])` for agency data patches.
- **ACL:** reuses `MageOS_Workflows::manage` — no new resource; installing a template creates a workflow, and the importer's per-action gates still apply.

Content ships in the peer `mage-os/workflows-templates` pack (trimmable); the UI ships here (everywhere). The template format is published in [`spec/workflow-template.schema.json`](../spec/workflow-template.schema.json) so third parties author templates and ship packs the same way they ship actions.

## Visual editor (`workflows-canvas`)

The optional package `mage-os/workflows-canvas` is the editor merchants work in. It reads and writes the same [definition](04-definition-format.md) as the classic form, REST and the import. Nothing else depends on it: without the package, "New workflow" and a click in the list open the classic form.

### What people do in it

- **Start.** Choose what starts the workflow from a search, on a schedule in plain rules ("every weekday at 9"), or by hand. A template opens in the editor and nothing is stored before it's used. A file goes through the same import as in the list and opens as a workflow that is off.
- **Build.** Drag a step onto a "+", click it, or press the "+" and type. The card shows what the step does. Steps can be moved, copied, pasted, duplicated and undone, one or several at once, also with the keyboard ("?" lists the keys). A "+" dragged to another step connects the path with it. The layout stays tidy by itself: a step dropped anywhere else goes back to its place.
- **Fill in.** The side panel comes from the form of the action. Values of the record, of earlier steps and of the current item of a loop are inserted with "+" or `{{` and shown as chips. A click on a chip offers how it's shown (price, long date, a list as lines or a table) and what to write when it's empty. Whoever knows the code can type it to the end: `{{ trigger.increment_id }}`. Values that don't exist are marked, with a similar one to pick, and so are keys that aren't stored in this shop.
- **Conditions.** Built from the condition classes of the shop, including those of other extensions. The search also finds a field by what can be chosen there: "germany" finds the countries. Conditions about other records ("other orders with the same email") are part of it.
- **Test.** Runs through the workflow with a record the start fits, and with the values its event would bring. It shows for each step what would happen, which path it takes, and what every condition expected and found. Nothing in the shop is changed. A result is gone as soon as the workflow or the record changes.
- **Record one event.** On a saved workflow choose **Test → Record next event**, then keep the panel open. Allow up to five minutes for the next matching delivery. You can try it in another tab. The shop needs a running Async Events consumer. An event already queued can arrive first. Only one recording per administrator runs at a time. Review the record and captured values, choose **Use event**, then edit, save or test them. Other fields come from the current record. The editor never runs a test automatically. Selecting another test, closing the panel or choosing **Stop recording** ends the wait. The button appears for supported events with a searchable record and no per-workflow numeric trigger setting. [Retention and scope](10-security.md#subscription-ownership).
- **Reuse a test.** On a saved workflow choose **Test**, pick a record, and select **Save test**. Enter a name such as “Just below free shipping” and choose **Save for later**. **My tests** loads your saved record references and edits. The shop looks up the current record each time. You can reopen a pair of examples without asking the assistant again. After editing, choose **Update test** or **Save as new**. Removing a test leaves the record and workflow intact. [Storage and permissions](10-security.md#saved-test-cases).
- **Compare two tests.** Choose an order or another record and select **Generate test cases**. With [MAGO](21-ai-assisted-authoring.md#how-test-cases-use-the-assistant), this checks the start conditions, or the first decision if the start has no conditions. Review or edit either example. **Run both tests** checks the two paths one after the other. Select a case to see its steps. **Unexpected** means the condition gave a different answer. **Check result** also covers an action that would fail, such as holding a closed order. **Use original values** removes the suggestions. The example values never go into the workflow or a live run.
- **Turn on and off.** Always the same button, at the top right. Turning on or applying with something missing leads to the first gap and changes nothing. Runs that are still going are named, with the choice to let them finish or to cancel them. Changes of a workflow that ran before are a draft until **Apply changes**.
- **Run now.** Starts the live version for one record, for real, with the values its event brought (such as the stars of a review). The editor stays open, follows the run step by step and can cancel it.
- **Version history.** Every version that was live, with what it changed (old and new value), and who turned the workflow on or off. An older one is looked at in the picture first. Then it goes live again, or is only opened for editing.
- **Files.** **Save as file** writes the format of the list, with changes that aren't live yet. What came from a file, a template or the AI is listed under "Check these for your shop" until it's ticked off: addresses, and records of another shop. Turning on asks about what is left.
- **Work with others.** When somebody else saved in the meantime, both lists of changes stand next to each other. **Keep both** is there if they are about different steps, otherwise one version stays. Nothing is saved until somebody decided, and Undo brings back what was given up.
- **Look at a run.** The page of a run opens the same view with the taken path.
- **Describe it.** With a provider connected in `mage-os/module-ai-base`, a sentence becomes a workflow, or a change to the open one. The proposal is marked on the canvas, the panel lists what is new, changed (old and new value) and removed, and it has to be accepted. What the AI left open is shown at the step where it gets done, until it's filled in or ticked off.

### Fields of an action

`getConfigForm()` describes the panel. An action of another extension needs no JavaScript.

| `type` | Shown as |
|---|---|
| `text`, `textarea` | Text with chips. `content` says what it is: `message` (a line people read: prices and dates get a readable format), or a type of `ConfigFieldTypesInterface` |
| `select`, `multiselect` | List or checkboxes from `options`, or a search with `options_search: {source, min_chars}`. If the source implements `CreatesOptionInterface` and the person has the permission, the field gets `create: {label, endpoint, fields}`: the endpoint takes the values of these fields and answers `{value, label}`, like "Create a discount" for coupons |
| `boolean`, `number`, `integer`, `duration`, `tags` | Switch, number (`min`, `max`, `step`), time span, tags |
| `variable`, `list_field` | A value of the workflow (`accepts: list`), a field of the list that the setting `list` names |
| `conditions` | The condition builder for the record type `entity` |
| `secret` | A stored key, which can be created on the spot |

Any field can have `required`, `default`, `default_if_set`, `help`, `placeholder`, `step_title` (see [Actions](07-actions.md)) and `depends: {setting: value or values}`. `advanced: true` marks what only developers need, so the form can fold it away. `kind: money` or `number` is for a text that has to be a number or a variable. `columns: {source, of}` shows one input per column of a table elsewhere, such as a Google Sheet. `secrets: true` allows a stored key in the text, for fields that go to another system. Only there the editor offers keys, and saving refuses them elsewhere. A `placeholder` shows an example of what to write, never `{{ … }}`: the editor replaces code in it with "…".

A field of the type `tags`, and a condition with the input type `tags`, can suggest what the shop already has. A package registers an `EditorConfigProviderInterface` with an endpoint `suggest:<place>/<field>`. The place is the code of the action or the search (`data.find_…`), or the class of the condition. The address gets `q` and answers `{"tags": ["VIP"]}`. See `MageOS\WorkflowsTags\Model\EditorConfig`.

### Words people search with

"New order" finds "Order Created", because the editor also gets everyday words. A package adds words for its own triggers and actions, and for fields of values and conditions, to `MageOS\Workflows\Model\Editor\SearchWords` in its `di.xml`:

```xml
<type name="MageOS\Workflows\Model\Editor\SearchWords">
    <arguments>
        <argument name="triggers" xsi:type="array">
            <item name="acme.parcel.lost" xsi:type="string" translate="true">missing, not delivered</item>
        </argument>
    </arguments>
</type>
```

The arguments are `triggers` (by event), `actions` (by code) and `fields` (by field name, such as `total_due`). The words are translated like every other text. The editor finds them in `searchWords` of its config.

The first page of a new workflow also searches the ready-made workflows. It gets those that work in this shop as `templates` (`code`, `title`, `description`, `triggers`), so a template appears below the starts as soon as it is in the gallery.

### Looking at an email

Every step that sends an email can show it first: with the header and footer of the shop and the values of a real record. It can also be sent to the signed-in admin, and to nobody else. An action offers this with [`PreviewsEmailInterface`](../src/module-workflows/Api/PreviewsEmailInterface.php), as Send Email and Send Payment Reminder do.

| Endpoint (POST) | Permission | Answer |
|---|---|---|
| `mageos_workflows/data/emailPreview` | Dry-Run Workflows | `{"to", "subject", "html"}` |
| `mageos_workflows/data/emailTest` | Start, Retry and Cancel Runs | `{"ok": true, "to"}` |

Both take the fields of `data/test` and `step_key`. The steps before it are walked as in a test, whatever their conditions say, and a loop uses its first item. Whoever may not see the records can't see or send the email either.

### How it works

- **Server decides.** The editor posts drafts to `workflow/saveJson` and applies them with `workflow/apply` or `workflow/toggle`. Each runs through the same checks as REST and the import, with the permissions of the person. The answers contain findings with the key of the step, and the editor shows them there. Every save, **Apply changes** and **Turn on** send the state the person has seen (`expected_version`, `expected_updated_at`), so nothing goes live that somebody else changed. A conflict (HTTP 409) is compared with `workflow/version` without a `version`: the stored draft and its state as `workflow`.
- **Saving.** Every change is saved after a second. Failures are tried again after 8, 16 and 32 seconds, then every minute. A refusal (HTTP 4xx) isn't sent again before the workflow changes. What couldn't be saved stays in the `sessionStorage` of the window, so a reload or signing in again (HTTP 401) loses nothing.
- **Busy shop.** Names, values and conditions are asked for after the page is there. Without an answer the editor asks again after 2, 10 and 30 seconds, or offers to try again.
- **Configuration.** The page passes one escaped `data-config` attribute. There is no inline script, and names, texts and errors are only rendered as text.
- **Newer definitions** than the editor knows are shown read-only. Settings the editor doesn't know stay as they are.
- **Layout.** Positions, own names, remarks and notes are in the `ui` part of the definition and never change what runs.
- **Secrets.** The editor gets the names of keys, never their values. Without the permission for them, a step that uses one can only be looked at.
- **Permissions.** Every step has its name for everybody who may open the workflow. Its settings are only there for people who may use that action.
- **Languages.** Every text runs through `t()` and Magento's translation (`Model/I18n/PhraseCatalog.php`). The page gets the ones that differ from the English text in the app. CI fails when a text is missing there.
- **Accessibility.** Everything works with the keyboard. Cards are buttons with a full description, changes are announced, and the order of the steps is the reading order.

### Words

One word per thing, in the editor, the pages around it and the messages of the server.

| Word | Means | Not |
|---|---|---|
| **On**, **Off**, **Off after errors**, **Trial run** | The state of a workflow | active, enabled, disabled, shadow mode |
| **Turn on**, **Turn off** | The buttons for it | activate, publish, pause |
| **live** | What runs when the workflow starts now. An off workflow has a **current** version, not a live one | published, applied |
| **changes**, **Apply changes**, **Discard changes** | What was edited since the live version | draft |
| **start** | What starts it, with its conditions. Developers call it trigger | event |
| **step**, **path** | What it does, and the ways after a check | action, node, branch |
| **conditions** | "Only run if", in a check and in a list | filter, rule |
| **Test** | Nothing is changed or sent | dry run |
| **Run now**, **run** | For real, and what comes of it | execution, job |
| **Done**, **Failed**, **Skipped**, **Waiting**, **Trying again**, **Needs a decision**, **Canceled** | How a run or a step went | complete, error, pending |
| **Cancel the run**, **Let it finish**, **Try again now**, **Start over** | What can be done with a run | stop, abort, retry |
| **Version history**, **Use this version again**, **Make it live**, **Only edit it** | Older versions | restore, revert |
| **Save as file**, **Open a file** | Workflows as files | export, import |
| **Duplicate workflow**, **Delete workflow** | In the editor and in the list | copy, clone, remove |

All workflows together are **paused** and **started again**, with one switch for the whole shop. One workflow is never paused.

### Building the bundle

`app/` is a TypeScript workspace with React 18 and `@xyflow/react`, pinned versions and its own lockfile. Vite builds one file, `view/adminhtml/web/js/dist/canvas.js`, which is committed so that nobody needs Node to install the package. It loads nothing from other hosts. CI rebuilds it and fails when the result differs, runs vitest and Playwright, and makes sure that the bundle contains no `eval`.

```bash
cd src/module-workflows-canvas/app
npm ci --ignore-scripts
npm run test && npm run test:e2e
npm run build && npm run notices && npm run phrases
```

## Finding your way around

- The illustrated guide lets you try an order above and below a threshold. Search by a task, or pick a
  topic and read its examples. **Ask Mago** opens an editable question on a configured shop.
- Use the gallery to narrow the templates by topic, starting event and setup. Open a template to check
  the steps and fill in the settings. On a smaller screen switch between steps and settings. Going back
  to the list keeps the search and filters.
- On a phone, the lists of workflows and runs adapt to cards. The run timeline shows what happened in
  each step. [MAGO](21-ai-assisted-authoring.md#try-mago-in-the-admin) can also explain a run.
- In the editor, search for a step and follow the matches, or use **More** on narrow screens to reach
  additional editor actions. Test the draft, compare it with the live version and decide when to apply it.
- Every package has a phrase list in `i18n/en_US.csv`. Translate the phrases in a language package or
  a module dictionary. Include the editor and transactional emails when checking a translation.

## When a step needs a connection

Open the step. If Slack, Google Sheets or an AI provider needs setup, choose **Set it up**.
The settings open in another tab so you can keep your place in the draft. If only an administrator
can open the settings, ask them to connect the service.

Return to the editor and choose **Check again** if the message is still there. This checks only
the settings saved in your shop. It sends nothing to the service. For Slack or Google Sheets,
use **Test** in **Connections** to verify access. Then choose a channel or paste the spreadsheet
link in your step. Give the connected Google account edit access to that spreadsheet.

**Unavailable step** means the shop can no longer load that step. Keep it in the draft to save its
settings. You can still edit other steps. Show **Details for your administrator** to the person
who manages your extensions. After they restore the extension, reopen the saved draft and check
the settings before turning the workflow on. Delete the step only if you no longer need it.

### Set up AI on a phone

In the Workflows settings, expand **AI** and choose **Manage AI providers**. If your role
cannot manage providers, ask an administrator to connect one. You can also reach the form
from **Set it up** in a step or from **Open assistant settings** in the guide when MAGO needs setup.

1. Check **Scope**. To use the same services as the parent scope, leave **Use Default** or
   **Use Website** checked. Clear it only if this website or store view needs its own services.
2. Under **Services**, choose a provider, enter its API key and choose a model.
3. Choose **Save Config**. Return to Workflows and choose **Check again** in the step.

Workflows fits its settings and these setup links to the screen. The same layout applies when you
open Reports from [Group Product Visits](21-ai-assisted-authoring.md#check-what-your-shop-supports).
Opening AI, MAGO or Reports directly from Stores keeps the shop's usual layout.
