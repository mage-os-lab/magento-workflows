# Workflow template pack

Each `*.json` file in this directory is one gallery template — a
`mageos-workflow-template/1` envelope validated by
[`spec/workflow-template.schema.json`](../../../spec/workflow-template.schema.json).
`MageOS\Workflows\Model\Template\BundledTemplateSource` scans this directory
(registered via `etc/di.xml`: this module's name is added to the
`BundledTemplateSource::packDirectories` array argument, and the source resolves
it to `<module>/templates`). A third-party pack ships the same way — one module,
one di.xml entry.

## Envelope shape

```jsonc
{
  "format": "mageos-workflow-template/1",
  "template": {
    "code": "abandoned-cart-recovery-coupon",    // same as the file name, never changes
    "title": "Win back abandoned carts",         // string OR {"en_US": "...", "de_DE": "..."}
    "description": "When a customer leaves products in the cart, they get a reminder and a day later a coupon.",
    "category": "Sell more",                     // one of the topics of the gallery
    "version": "2.0.0",                          // semver of the template content
    "requires": {
      "schema": 5,                               // definition schema version
      "triggers": ["quote.abandoned"],           // trigger event names (TriggerRegistry)
      "actions": ["notify.email", "marketing.generate_coupon"],  // action codes (ActionPool)
      "modules": ["MageOS_WorkflowsActionsCore", "MageOS_WorkflowsSales"],  // who offers them
      "edition": "any"                           // optional: any | community | enterprise | b2b
    },
    "parameters": [
      {"key": "coupon_rule_id", "label": "Discount", "type": "entity:coupon_rule", "required": false},
      {"key": "min_cart_total", "label": "Smallest cart worth a reminder", "type": "number", "min": 0, "default": "50",
       "required": true},
      {"key": "hours", "label": "Hours until the reminder", "type": "number", "min": 1, "max": 720, "default": "3"}
    ]
  },
  "workflow": {
    // The export envelope's FIELDS, minus the `format` tag — the installer lifts
    // these into a synthetic mageos-workflow-export/1 envelope. NOT itself a
    // valid export envelope.
    "name": "Win back abandoned carts",          // same as the title
    "entity_type": "quote",
    "trigger_type": "event",
    "trigger_ref": "quote.abandoned",
    "conditions_serialized": null,
    "definition": { "schema": 5, "trigger_config": {"hours": "%param.hours%"}, "entry": "...", "steps": { },
                    "ui": { "nodes": { } } },
    "loop_guard_depth": 1
  }
}
```

## What makes a good template

Merchants without technical knowledge choose, read and change templates.

- **One template, one job** that a merchant would name in one sentence. The title says what the
  merchant gets ("Remind customers to pay"), up to 60 characters. The description says what
  happens and when, up to 160 characters, without words like entity, webhook, trigger or ID.
- **At most three questions**, with a default wherever one makes sense. Asking who gets an
  email is worth a question, a detail that can be changed in the editor isn't.
- **Every step has a title** in `definition.ui.nodes.<step>.title` that says what it does here:
  "Send the coupon", not "Send email". A delay needs none, "Wait 1 day" says it all. Give the
  steps positions that don't overlap.
- **Look again after waiting.** Days later, the order may be paid or refunded and the guest may
  have an account. Check it before you write to a customer or change something.
- **Emails read like the shop wrote them**: no internal words, nothing that only fits one shop, and
  `with_layout` for the header and footer. After "Hello Jane," the text starts with a capital letter.
- **Advertising is for subscribers.** An email nobody asked for, such as a birthday coupon, only goes to
  people with the newsletter and ends with `{{ trigger.unsubscribe_url | link: "Unsubscribe" }}`.
- **"Above" means more than**, for orders above 1,000 the comparison is `>`. For `>=`, ask for the smallest one.
- **No code in texts.** The merchant changes them. `{% if %}` and `{% for %}` aren't allowed, and the
  test refuses filters that have no name in the editor. Prices, dates and countries need no filter.
  `Hello {{ trigger.customer_firstname }},` is `Hello,` for a guest. `{{ … | default: "none" }}` says what
  to write instead. Lists use `lines: "[qty] × [name]"` or `table: "name: Product, sku: SKU"`, links
  `button: "Open my cart"`. `{{ trigger.totals | table }}` writes all amounts of an order, and
  `{{ workflow.record_url | button: "Open the order" }}` helps your team, never a customer.
- **Texts are translated** with the phrases of the package when somebody uses the template:
  `Model/Template/TemplateTexts.php` in `mage-os/workflows` knows which texts people read. Collect
  the phrases with `dev/tools/i18n-collect-phrases.php`.
- **Nothing twice.** A scheduled template finds the same records again tomorrow. Its conditions
  must no longer match then, for example because they look at one week only.
- No em dashes, no emojis.

## Authoring rules

- **Parameters** are substituted into the `workflow` body as `%param.<key>%`
  tokens — deliberately **not** the runtime `{{ … }}` syntax. Every token must
  map to a declared parameter or the install fails with a hard error. Their
  `type` comes from a closed set — see [Parameter type
  contract](#parameter-type-contract) below.
- **Keep the `code` and the parameter keys** of a published template and raise its `version`.
  `workflow:template:install` calls in deployments use them.
- **`category`** is one of the topics in `TOPICS` of
  `src/module-workflows-admin-ui/Block/Adminhtml/Template/Index.php`. The gallery shows them in
  that order. A pack may bring its own topic, it is shown at the end.
- **Localization:** `title`/`description`/parameter `label` (and `note`) may be
  a plain string or a `{locale: string}` map. If a map, include the `en_US`
  default — a template with no copy for the install locale or the default is
  flagged incompatible (a `MISSING_LOCALE` compat reason).
- **Secrets never carry values.** A `secret` parameter names a secret; the
  installer creates/picks it after a successful save.

## Parameter type contract

`type` is a **closed set**: one of `string`, `number`, `email`, `url`, `duration`,
`select`, `secret`, or an `entity:<alias>` source matching
`^entity:[a-z0-9_]+$`. Anything else fails schema validation. Each type picks
the install-form widget *and* the server-side value check — and that check runs
on **every** install path (admin form, REST, `workflow:template:install`), not
just in the browser:

| `type` | Widget | Server-side validation |
|---|---|---|
| `string` | Text input | None (free text) |
| `number` | Number input (`min`/`max`/`step` applied) | Numeric, and within `min`/`max` when declared |
| `email` | Email input, filled with the address of the signed-in admin | One valid address, or several separated by commas |
| `url` | URL input | `FILTER_VALIDATE_URL` plus an `http`/`https` scheme |
| `duration` | Composite (days/hours/minutes); the raw ISO input remains only as the no-JS / unrepresentable-value fallback | Parses as a `\DateInterval` (e.g. `PT4H`, `P3D`) |
| `select` | Select over the declared inline `options` | — |
| `secret` | Pick-or-create secret name (value never stored in the template) | — |
| `entity:<alias>` | Bounded select or searchable picker, decided by the registry entry | The value must exist in the mapped option source (skipped when that source's pack is not installed) |

**Values are strings end to end.** A `number` default is still a JSON string
(`"default": "50"`, not `50`) — the substituted token lands in a definition
that is JSON text.

Optional companions:

- `note` — authored help text under the field. It **replaces** the note the
  widget would derive on its own, so only add one when it says something the
  widget cannot (what actually happens to matching records, what an endpoint
  receives). Same localizedText shape as `label`.
- `min` / `max` — numbers, meaningful for `number` parameters; **validated
  server-side**.
- `step` — number > 0, a **client-side hint only** (input granularity); never
  enforced server-side.
- `kind` — `money` for a `number` that is an amount. The form shows the currency next to it.
- `required` — boolean, default `false`. A question without an answer isn't lost:
  the editor lists the setting under what is left to finish, so nobody has to choose a
  discount before they have seen the workflow. (There is no `optional` property; it
  was removed from the schema — `required` was always the only flag read.)

**Option-source precedence** (F6 union), highest first:

1. inline `options: [{value, label}]`
2. `options_search: {source, min_chars}`
3. the `entity:*` type's registry mapping

The first one present wins; the shipped pack uses only #3.

`entity:*` aliases resolve through
`MageOS\Workflows\Model\Option\EntityOptionSourceRegistry` (core, a DI array
map of alias → `{source, bounded?, min_chars?}`). Each pack registers the
aliases for the sources it owns:

| Alias | Option source | Registered by |
|---|---|---|
| `entity:salesrule` | `cart_price_rules` (searchable) | `mage-os/workflows-sales` |
| `entity:coupon_rule` | `coupon_rules` (searchable): active cart price rules that can create coupons | `mage-os/workflows-sales` |
| `entity:order_status` | `order_statuses` (bounded) | `mage-os/workflows-sales` |
| `entity:customer_group` | `customer_groups` (bounded) | `mage-os/workflows-customer` |
| `entity:website` | `websites` (bounded) | `mage-os/workflows-catalog` |
| `entity:category` | `categories` (searchable) | `mage-os/workflows-catalog` |
| `entity:email_template` | `email_templates` (searchable) | `mage-os/workflows` (core) |

A third-party pack adds its own alias the same way. An alias with no registry
entry is still schema-valid: the form degrades to a plain text input and the
existence check is skipped, so a template referencing an uninstalled pack's
source still installs.

"Bounded" means the install form renders the source's full, uncapped list as a
plain select. That is a rendering hint, not a promise the form depends on: a
bounded source that turns out large (over the form's 200-row select ceiling)
renders as the search picker instead, so mark an alias bounded whenever the
list is *usually* small and let the form degrade for the outliers.

## Tests

A template that doesn't do what it says costs a merchant money, so each one is tested three
times:

1. `Test/Unit/Templates/SeedPackFixtureTest.php` checks the file: length and wording of the
   texts, questions, `requires`, conditions, variables, and that it installs. It also fails when
   a template has no scenario.
2. `Test/Integration/Model/TemplateInstallTest.php` installs it in a real database.
3. `dev/tests/shop/templates/*.php` tries it in a real shop. A scenario creates records that
   match and records that don't, and checks what happened:
   [how to write one](../../../dev/tests/shop/README.md#a-new-template-needs-a-scenario).

Afterwards run `php dev/tools/template-catalog.php`, which writes [`CATALOG.md`](../CATALOG.md),
and open the template in the editor: no step says "Needs attention" once the questions are
answered.
