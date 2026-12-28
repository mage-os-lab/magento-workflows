# AI-assisted authoring

## Try MAGO in the admin

[Configure MAGO](../README.md#use-mago) in a development shop with synthetic data. Open
**Marketing > Automation > Workflows**. From **How workflows work**, choose **Ask Mago** and try an
example. The question stays editable until you send it.

1. Ask “At 8 am daily, email me orders still awaiting a first shipment after two days. Skip empty lists.”
   Open the request in the visual editor. The workflow stays off.
2. Choose **Build a draft**. Check the schedule and time zone, the age filter and the condition for an
   empty list. **Awaiting first shipment** excludes virtual, canceled, closed and complete orders, and
   any order with a shipment, even a partial one.
3. Pick an explicit recipient or choose **Use my email**. Check the message with test data. Review
   which steps would run for a match and an empty result. Leave the workflow off during this exercise.
4. Ask for a change to an existing workflow. Compare the proposal, then discard it or apply it to the
   draft. Applying a change to a draft is separate from changing the live workflow.
5. Ask “Which workflows are on?” or “Which runs failed in the last seven days?” Follow a result to see
   which version is live, what a pending change would do, or where a run stopped. Test runs are
   separate from live runs. The assistant can explain a run without retrying it.

### Connect a provider

On a new shop, **Set up Mago** on the first workflow page opens the setup questions in the guide.
After you have created workflows, open **How workflows work** to find them. The assistant may have a
different name in your shop. If you cannot change the settings, ask your administrator for help.
Templates and the visual editor work without a provider.

1. Open **AI Configuration** and add a service under **Services**. Select a model, use **Test Connection**
   and save. Keep credentials in the service settings and out of chat and workflow descriptions.
2. If the test reports a missing package, give the package name to the developer who manages the shop.
   The available integrations are listed under `suggest` in the installed `mage-os/module-ai-base` manifest.
   For example, on the Mage-OS 4.2 test shop, OpenRouter required
   `composer require 'symfony/ai-open-router-platform:^0.15'` in the shop root. Use the version compatible
   with the installed AI packages. Deploy the changed lock file, rebuild DI and retry **Test Connection**.
3. In **Mago Assistant**, enable the assistant and select the working service under **API Settings**.
   Check **Stores > Configuration > Mage-OS > Workflows** if the editor uses a separate service.
4. Reopen Workflows. **Build with Mago** requires a working chat service, the Workflows skill, permission
   to manage workflows and a visual editor with a drafting service. A reader can ask about runs without
   being able to create a draft.

### Check what your shop supports

In **How workflows work > Ask Mago**, open **What can I automate in this shop?** Try “Which inventory
triggers are available?” Compare the answer with the start picker in the editor. A shop with inventory
events can offer a stock alert even if it has no matching templates. The list depends on the enabled
extensions and your role. A scheduled start counts once when the scheduler is available.

For a shop with the optional [Run Code](24-javascript.md) package, ask whether your role can use
JavaScript. A permitted author configures the step in the editor. The drafting service keeps the code,
input map and result declaration out of the prompt and leaves those settings alone when suggesting edits.

Ask “Can I send a Slack message with Workflows?” The assistant can check for the step even if you have
never used it. If a connection is missing, open setup or ask your administrator for help. **Settings saved**
means the shop has local settings. The lookup never contacts Slack. Check delivery separately before
relying on a notification.

Ask “Can I report on product visits?” If the shop needs setup and your role can manage Reports,
choose **Open setup** under **Group Product Visits**. Expand **General Options**. When **Enable Reports**
is set to **Yes**, you can check **Enable "Product View" Report**. Opening the page leaves both settings
unchanged. The report uses [recorded product views](25-analytics-queries.md), so it cannot recover
visits from before collection began.

You can narrow a search by service, event or task. Results include up to eight matches at a time.
Try a shorter search if you get no matches. A third-party service may need a separate connector.

### What the assistant can do

The `workflows` skill exposes `find`, `runs`, `explain`, `explain_run`, `capabilities`, `templates`, `draft` and `test_cases`.
It has no action to publish a change, retry a run or enable a workflow. It checks the [current role](09-scope-acl-observability.md#acl)
and MAGO skill settings. If a link expires, request another one from the same account. The request
is cached in encrypted form for up to 30 minutes and is scoped to the admin and the target workflow.

Do not enter customer information or credentials in the chat. The selected provider receives your
conversation. The workflow editor uses a separate request to draft a workflow from the description and
available steps. Inspect provider settings and costs before testing. An [AI step](07-actions.md#ai)
can send values from a record, including during a test. Review each such step before using real data.

### How test cases use the assistant

Try “Help me test my Hold large orders workflow.” Choose the matching workflow if the
assistant finds several. The link opens **Test** in the visual editor. Choose a record and
decide whether to generate examples. The chat can’t run the test for you.

The optional MAGO package can suggest a matching and a non-matching example for a condition.
For example, a total above 500 can be tested with 500.01 and 500. The selected chat service receives
the comparison and numbered positions for possible values. The amount, field names, selected order
and workflow steps stay in the shop. The request uses the Workflows daily allowance for AI tests.

A suggestion requires permission to view, edit and test workflows, use AI, use the assistant and
read the record type. The Workflows skill must be enabled. The shop checks both suggestions
with its condition evaluator. If either outcome is wrong, no suggestions are offered.
Generating cases does not run any steps or create a conversation.

## Ask for a customer segment

Ask “Email me when a customer joins a segment with at least two orders and at least 250 paid after
refunds.” Review the request and build a draft.

1. Open **Customer Joined Segment**. Choose an existing segment, or use **Review suggested conditions**
   when available. Check the website, currency and both limits. With permission to test workflows,
   you can see how many customers qualify. The count stays in the shop.
2. Change any values you need. Name the segment and choose **Save segment** to make it available to
   other workflows. Closing the dialog leaves the suggestion unselected. The suggestion lasts only
   while you have the editor open. You can always create a segment by hand.
3. Pick the recipient under **Send Email**. Check any numbers in the message against the conditions
   you saved, especially if you changed the amounts. Test the workflow and check the result.

The [initial check](05-triggers.md#customer-segment-changes) records current members silently. Later
entries can start a run. A customer who leaves and returns can qualify again. For the reverse event,
try “Write to the run log when someone leaves a segment whose last order was at least 90 days ago.”

MAGO can suggest conditions when you have access to customers and orders. It cannot pick an account
group, website or saved segment for you. The editor keeps the selection when you ask for changes to
the same start. The catalog excludes your segment names and IDs. As with other prompts, anything
you type into the request goes to the configured provider.

## Authoring from an external tool

The same workflow checks are available to developers and authoring tools.

| Existing capability | What it does for generated definitions |
|---|---|
| Published, strict JSON Schemas ([`spec/`](../spec/)) — `additionalProperties: false` throughout | Structural output is checkable, not merely plausible. The rigidity that makes the format unforgiving for humans is exactly what makes machine output verifiable |
| Save-time validation pipeline reachable read-only at `POST /V1/workflows/validate` ([04 §Save-time validation](04-definition-format.md#save-time-validation)) | Server-authoritative semantic check — graph soundness, action codes, condition shape — with stable machine codes an agent can branch on |
| Side-effect-free dry-run, `POST /V1/workflows/dry-run` + `bin/magento workflow:run <id> --entity-id=<n> --dry-run` ([08 §Dry-run](08-execution-model.md#dry-run-synchronous-preview)) | Behavioral check against a *real* entity before anything is installed |
| Install-disabled and shadow-mode semantics ([11 §Shadow mode](11-admin-ui.md#shadow-mode-v1-nearly-free)) | Nothing generated can run without a deliberate human enablement |
| [`PlainLanguageRenderer`](../src/module-workflows/Model/PlainLanguageRenderer.php) | Round-trip check: English intent → generated JSON → rendered English. The merchant reviews a sentence, not a graph |

None of that was built for LLMs. All of it is what LLM-assisted authoring needs. Phases 1–2
of this capability are therefore **documentation and agent instructions over the existing
substrate — zero engine surface**.

## The sanctioned loop

```
describe → discover → generate → schema-validate → dry-run → install DISABLED
        → human reads the plain-language rendering → human enables
```

1. **Discover.** The action, trigger, entity-type, relation, secret-name and option pools are
   DI-registered and installation-specific. An agent reads them from the metadata endpoints
   (`GET /V1/workflows/meta/{actions,triggers,entity-types,relations,secrets,options}`,
   all `MageOS_Workflows::view`, declared in
   [`src/module-workflows/etc/webapi.xml`](../src/module-workflows/etc/webapi.xml)) — never
   from memory, and never from the docs alone. Each action entry carries its `configForm`
   field definitions, which are the authoritative config contract.
2. **Generate.** Definition JSON per [04 — Definition Format](04-definition-format.md) and
   [`spec/workflow-definition.schema.json`](../spec/workflow-definition.schema.json).
3. **Schema-validate.** `POST /V1/workflows/validate` (`::manage`) runs the real save-time
   pipeline without persisting and returns `valid`, `messages[]` (severity, stable code,
   `step_key`, `edge`), and the plain-language rendering. The server is the sole authority —
   clients never re-implement the rules. Note the validate path deliberately **skips**
   per-action ACL re-authorization (it is not an authoring path), so a definition that
   validates can still be rejected on save.
4. **Dry-run.** `POST /V1/workflows/dry-run` (`::dry_run`) against a real entity id — no
   queue, no execution row, no real secrets resolved, secrets redacted in the returned
   interpolated config. `skipped: true` (root conditions did not match) and any
   `would_fail` step are iteration signals, not passes.
5. **Install disabled.** `status = 0`, or `status = 2` (shadow) when the merchant wants a
   week of live-traffic observation first. The CLI paths default to disabled too —
   `workflow:import` and `workflow:template:install` create disabled unless `--activate` is
   passed, which an agent never passes.
6. **Human review.** The plain-language rendering is the review artifact: the merchant reads
   the sentence the engine produces from the generated JSON and confirms it matches what
   they asked for. Warnings travel with the save and must be surfaced verbatim.
7. **Human enables.** Gated by `MageOS_Workflows::enable`
   ([09 §ACL](09-scope-acl-observability.md#acl)). Not an agent action, ever.

## Describe it in the editor

With `mage-os/workflows-ai` and a provider in `MageOS_AiBase`, describe the job in the editor.
Try “Email me at 8 am about orders still unshipped after two days.” For an existing workflow, review
the proposed additions, changes and removals before applying them.

Check that the draft uses **Awaiting first shipment**. With a partial shipment on the order,
the packing team has already started work. Use a separate rule for parcels still to come.

`POST mageos_workflows_ai/workflow/draft` (`::manage`, form key) takes `prompt` and optionally `current` (JSON with the fields of `workflow/saveJson`). It stores and enables nothing:

| Answer | Fields |
|---|---|
| `{"ok": true, ...}` | `workflow` (the fields of `workflow/saveJson`), `summary`, `open_points` (what only the merchant can decide), `messages` (as in `workflow/saveJson`) |
| `{"ok": false, "error": "..."}` | One sentence for the merchant |

**What the provider gets:** the description, the triggers, record types, steps, settings and condition fields this person may use, names of settings such as order states and customer groups, and the workflow to change. **What it never gets:** orders, customers, values of keys and their names, headers, the login in an address, and what follows its "?". Long texts of an existing workflow are shortened.

**What comes back is data, not a workflow.** The AI answers in a small form of its own. [`DraftCompiler`](../src/module-workflows-ai/Model/Draft/DraftCompiler.php) builds the workflow from it:

- Every trigger, step, setting, option and condition field has to be in the catalog. Names of classes never leave the shop and can't come back.
- Every variable has to exist at that step. `{{ secrets.* }}` is left out where a step may use a key, which becomes an open point, and refused everywhere else.
- An email address or a link the merchant didn't mention is refused, also one put together from pieces. That catches inventions as well as a text in an existing workflow that tries to send data somewhere else. For a recipient or the address of a request, a mention in another text of the workflow doesn't count.
- Names of groups, channels or price rules are looked up. Without a clear match the setting stays empty and becomes an open point.
- Keys and confirmations such as "Yes, delete the product" stay with the merchant.
- With another record type, conditions and values of the old start have to be replaced.
- Unchanged steps, hidden settings and conditions without a short form are copied from the current workflow, not from the answer.

Then the usual checks run, including the permission for each action. If something is wrong, the AI gets the list and corrects itself, twice at most and within 150 seconds. After that the merchant is asked to describe it differently. Refused drafts are in the log with their problems, without the description. Each question counts for the limit `mageos_workflows/ai/requests_per_day`, separately from the requests of running workflows.

The web server has to wait that long. With a shorter limit (often 60 seconds) complicated descriptions end in an error.

A package adds its own endpoint to the editor with [`EditorConfigProviderInterface`](../src/module-workflows/Api/EditorConfigProviderInterface.php), registered in `Model\Editor\EditorConfigPool`. That's how the box appears only when it works.

## What agents may and may not do

The posture follows [10 — Security Model](10-security.md) exactly: **a generated workflow is
stored intent that will later execute with system privileges**, so it gets the same treatment
as an imported one — no more, and no less.

**May:**

- Read the metadata endpoints, the schemas under `spec/`, existing workflows, and execution
  history (all `::view`).
- Generate and iterate on definition JSON.
- Call `POST /V1/workflows/validate` (`::manage`) and the dry-run endpoints (`::dry_run`).
- Create a workflow **disabled or in shadow** via `POST /V1/workflows` (`::manage`) or
  `bin/magento workflow:import` without `--activate`.
- Explain and audit an existing workflow via the renderer + dry-run.

**May not:**

- **Enable a workflow, or change its status to enabled.** Enabling is a human decision made
  after reading the rendering. Every save checks it: without `MageOS_Workflows::enable`, a
  change of the status to or from enabled is refused, in the forms, the lists and the REST API.
- **Dispatch a real execution** — `bin/magento workflow:run` without `--dry-run`, or the
  admin mass-run. `MageOS_Workflows::dry_run` deliberately does **not** imply `::manual_run`
  ([09 §ACL](09-scope-acl-observability.md#acl)); previewing is not running, and the split
  exists so a preview-only credential is expressible.
- **Touch secret values.** Definitions reference secrets by name only; values are write-only
  and never leave the server ([10 §Secrets](10-security.md#secrets)). `GET
  /V1/workflows/meta/secrets` and `workflow:secret:list` return **names**. An agent never
  runs `workflow:secret:set` / `:delete`, never embeds a literal credential in a definition,
  and never places `{{ secrets.* }}` in an approval gate's `title`/`instructions` (a hard
  save error, `APPROVAL_SECRET_IN_PROMPT`).
- **Propose a definition it has not dry-run.** An unvalidated draft may be shown as a draft;
  it may not be installed.
- **Change the engine.** A request that needs a new action, trigger, or relation is a PHP
  change ([07 §Contract](07-actions.md#contract)), not an authoring task.

### Generated workflows are not privileged

There is no agent-specific way to save, and deliberately so. A generated definition:

- goes through the **same `WorkflowRepositoryInterface::save` pipeline** as an admin form
  save, a REST save, a CLI import, and a gallery install
  ([04 §Save-time validation](04-definition-format.md#save-time-validation));
- is **re-authorized per action against the acting admin's ACL** on save — the
  per-action-group gates (`::action_sales`, `::action_customer`, …) apply unchanged, so an
  agent operating under a token that cannot author a cancel-order step cannot generate its
  way around that ([10 §Deferred privilege escalation](10-security.md#deferred-privilege-escalation-the-core-threat-model));
- uses the workflow’s website scope. For [shop API steps](07-actions.md#calling-the-mage-os-api),
  the live call also needs the permissions of the account that turned the workflow on and the selected integration.
- carries the same **import re-authorization** semantics: agent-generated JSON handed to
  `workflow:import` is untrusted input like any other
  ([10 §Import is untrusted input](10-security.md#import-is-untrusted-input)).

Two consequences worth stating plainly:

- **The agent's credential is the blast radius.** Give agent-driven authoring a role scoped
  to `::view` + `::manage` + `::dry_run` and the action groups it should be able to author —
  and **not** `::enable`, **not** `::manual_run`, **not** `::secrets`. The ACL is the
  enforcement; the skill rules are the reminder.
- **CLI import bypasses admin ACL re-authorization.** `bin/magento workflow:import` and
  `workflow:template:install` run with system privileges and do not re-authorize against an
  admin ACL (both commands print this warning themselves —
  [`ImportCommand.php`](../src/module-workflows/Console/Command/ImportCommand.php)). For
  agent-generated definitions, prefer the REST/admin path, where the gates actually fire.

## Prompt-ready format reference

The material an agent needs, in the order it needs it — all of it derived from `spec/` and
verifiable against the code:

| Topic | Source of truth |
|---|---|
| Step graph, step types, edges, `ui` block | [`spec/workflow-definition.schema.json`](../spec/workflow-definition.schema.json), [04](04-definition-format.md) |
| Export envelope (`mageos-workflow-export/1`) | [`spec/workflow-export.schema.json`](../spec/workflow-export.schema.json) |
| Template envelope (`mageos-workflow-template/1`) | [`spec/workflow-template.schema.json`](../spec/workflow-template.schema.json) |
| Worked, schema-conformant examples | [`spec/fixtures/`](../spec/fixtures/) — examples include waits, switches, approvals, loops and related records |
| Validation codes | `src/module-workflows/Model/Validation/Check/*.php`; tabulated in [04 §Save-time validation](04-definition-format.md#save-time-validation) |
| Interpolation grammar + formatter whitelist | [07 §Variable resolution](07-actions.md#variable-resolution) |
| Condition-tree shape, relations, EAV coverage | [06 — Condition Engine](06-conditions.md) |
| REST/CLI contract shapes | `src/module-workflows/Api/**` (the `@api` interfaces define the field names), `etc/webapi.xml`, `Console/Command/` |
| Revision history of the published format | [`spec/CHANGELOG.md`](../spec/CHANGELOG.md) |

Three format facts cause most machine-generation failures, so state them early in any prompt:

1. **`additionalProperties: false` everywhere.** An invented config key is a hard failure,
   not a warning. Read the action's `configForm` before writing its `config`.
2. **Use a loop step to repeat work.** A cycle reachable from `entry` is a `GRAPH_CYCLE` error.
   A [`foreach` step](08-execution-model.md#loops) repeats its body for a list. Keep waits, approvals
   and other loops outside the body. Terminate paths with `null` edges or a `stop` step.
3. **Interpolation supplies values, never structure.** `{{ … }}` is legal in config *values*
   only — never in keys, never as an action code, never as an attribute code
   ([10 §SSRF hardening — trust boundary](10-security.md#ssrf-hardening-the-webhook-action)).

## Shipped agent skills

Two skills live in
[`src/module-workflows/.agents/skills/`](../src/module-workflows/.agents/skills/) — inside the
`mage-os/workflows` package, so a store's copy is version-pinned to the engine it actually
runs. These files assert exact endpoint paths, field names, ACL resources and CLI flags; a
stale copy against a newer engine would mislead an agent confidently, which is the whole
argument for pinning them to the module rather than keeping them repo-only.

- **`workflow-authoring`** — the format, pool discovery, the validate → dry-run →
  install-disabled loop, and the hard rules (never enable, never touch secrets, always
  dry-run before proposing, never invent codes, never change the engine). Carries two
  reference files: `reference/definition-format.md` (step types, edges, interpolation,
  condition trees, validation codes) and `reference/api-surface.md` (every route and command
  with its ACL).
- **`workflow-review`** — read-only. Explains an existing workflow via the plain-language
  renderer plus a dry-run, and flags the review-worthy properties: enablement state,
  irreversible actions, outbound webhooks and captured-response usage, stale-snapshot
  branches, long parks, approval-timeout consequences, fan-out blast radius, and referenced
  secret names.

### Getting them into a project

Claude Code discovers skills at the **project** root (`<magento-root>/.claude/skills/`), never
inside `vendor/`. Composer packaging alone therefore never makes them "just work" — one copy
or link step exists in every design. From your Magento root:

```bash
mkdir -p .claude/skills
cp -R vendor/mage-os/workflows/.agents/skills/* .claude/skills/
```

Re-run after `composer update` to stay in sync, or symlink instead so they track the installed
module automatically:

```bash
mkdir -p .claude/skills
ln -sfn ../../vendor/mage-os/workflows/.agents/skills/workflow-authoring .claude/skills/workflow-authoring
ln -sfn ../../vendor/mage-os/workflows/.agents/skills/workflow-review .claude/skills/workflow-review
```

In a checkout of this repo the same links already exist, pointing at `src/` instead of
`vendor/`, so contributors pick the skills up with no setup — and edits land on the canonical
copies that ship.

Everything else under `docs/` and `spec/` is repo-only and always has been: it is reference
material for building the engine, not runtime input. The skills are the part an agent needs
*at the store*, which is why they are the part that got packaged.

The skills are instructions, not enforcement. The ACL is the enforcement.

## Round-trip review, concretely

The renderer makes generated JSON auditable without reading JSON:

> *When Order Created, if 2 conditions, then: Add Order Comment, wait 1 hour, stop.*

Ask the merchant to compare that sentence to what they originally said. It is a weaker check
than reading the graph and a far stronger one than reading nothing — and it is the check
merchants will actually perform. Two caveats worth passing on: the renderer caps at 25 steps,
and it is deliberately defensive — a clause it cannot parse is **omitted**, not errored
([`PlainLanguageRenderer`](../src/module-workflows/Model/PlainLanguageRenderer.php) is called
from grid rendering, where throwing would break the listing). So a suspiciously short
sentence is itself a finding.

## Residual gaps

Honest accounting of where the harness stops short of the posture above. None is a blocker
for skills-and-docs; all are worth knowing before pointing an agent at production.

- **Skills are advisory.** An in-repo `SKILL.md` shapes behavior; it does not constrain it.
  The ACL, the validation pipeline, and install-disabled defaults are the controls that hold
  when the instructions are ignored or absent.
- **Dry-run fidelity is not execution fidelity.** A dry-run walks the graph against one
  entity: it does not exercise queue redelivery, real webhook responses, delay/wait resumes,
  or approval decisions. Shadow mode over live traffic is the stronger check before
  enablement, and the plain-language rendering is a summary — it caps at 25 steps.
- **A `triggerPayload` without `entity_id` has no record behind it.** Conditions about related
  records, attributes or a customer's orders then find nothing, so such a CI dry-run proves less
  than one against a real entity id. With an `entity_id`, the values of the payload win and the
  rest comes from the stored record.
- **CLI paths run as system.** `workflow:import` / `workflow:template:install` do not
  re-authorize actions against an admin ACL, so an agent with shell access has more
  authoring reach than the same agent with a scoped integration token.

## Future work (not in scope here)

Tracked on [issue #11](https://github.com/mage-os-lab/magento-workflows/issues/11); to be spun out
separately if pursued:

- An **MCP server** wrapping the existing REST CRUD / validate / dry-run endpoints, so
  agencies can drive authoring from Claude or IDE tooling without hand-rolling HTTP. It adds
  no engine surface — it is a transport over routes that already exist, and it would inherit
  the same ACL story (the server holds an integration token; the token's role is the blast
  radius).

It is additive and doesn't change the loop above.
