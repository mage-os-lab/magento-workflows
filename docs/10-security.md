# 10 — Security Model

This engine executes stored merchant intent later, with system privileges, and can call out to the network. That makes security posture a design input, not a hardening pass. GA blockers are marked as such.

## Saved test cases

Each administrator can keep up to 12 tests per workflow. The admin module adds
`mageos_workflow_test_case` during `setup:upgrade`. It encrypts names, record references
and explicit inputs using the shop key. Avoid putting personal information or credentials
in names and test values. Workflow exports, live executions and chat omit saved tests.

The editor checks permissions for editing, previewing, the record type and the event when
listing or changing a test. It resolves current record labels in one batch. If a record is
gone or the workflow has a different start, only a removable entry remains. Deleting a
workflow or an admin account also deletes its tests.

## Deferred privilege escalation (the core threat model)

**Workflows are stored intent executed later with system privileges** — the same class of problem as cron-injected code. Mitigations beyond authoring ACL:

- **Attribute allowlists per action:** the set-customer-attribute action refuses system attributes — `password_hash`, `is_active`, ACL-relevant fields — via a deny-by-default list of attribute codes shipped in config.
- The dispatcher checks a record’s website against the workflow scope. For [calls to the shop API](07-actions.md#calling-the-mage-os-api)
  the owner and selected integration must both have access at execution time. For other workflows, review the
  health report and any [former owners](15-operations.md) when removing an admin account.
- **Authoring ACL** per action group ([Scope & ACL](09-scope-acl-observability.md#acl)): you can't author a step you couldn't perform yourself.

## SSRF hardening (the webhook action)

The webhook action ships **hardened, not hardenable**:

- **HTTPS only by default** (HTTP behind a config flag with warning).
- **DNS pinning:** resolve DNS *then* connect to the resolved IP (defeats rebinding).
- **Private-range denial:** reject private/link-local/loopback ranges (RFC1918, 169.254.0.0/16, ::1, cloud metadata endpoints) unless the host is on an explicit admin-configured allowlist. This keeps a workflow from reaching internal services through an untrusted URL.
- **Redirect re-validation + per-hop pinning:** deny redirects across the private-range boundary (Guzzle `on_redirect` re-validation), and pin each redirect hop's connection to the IP that passed validation — the rebinding window stays closed on every hop, not just the first request.
- **Response caps:** 256KB body, JSON depth ≤ 10; parse failures capture `{parse_error: true}` rather than raw bytes.
- **Explicit trust boundary:** captured responses are attacker-influenceable data. They are usable in branch conditions and variable interpolation but **never as action identifiers** (no `{{ steps.x.response.action_code }}` resolving which action runs), **never in attribute codes**, and always type-coerced at the condition comparator. Documented in the SDK: action configs interpolate *values*, never *structure*.
- Configure a list of required response keys to reject an unexpected answer.

## Secrets

- Dedicated ACL resource for secret CRUD.
- Values encrypted via `EncryptorInterface`.
- **Write-only in the UI** — never re-displayed.
- Redacted in execution logs and ES documents by key prefix.
- Definitions reference secrets **by name only** — exports never contain values.

### Signed requests

Set up a key in **Connections**. If an endpoint expects a lowercase hexadecimal HMAC of the order number, a header can use `X-Signature: {{ trigger.increment_id | hmac_sha256: secrets.delivery }}`. Use the exact text the receiver expects. For existing integrations that require it, `hmac_sha1` follows the same syntax. A list needs the `json` filter first.

Signing accepts a stored key reference only in fields that allow secrets. The sending step still needs a fixed server. An unavailable key prevents delivery. The preview shows `***signature***`. In live runs the step masks echoed signatures in results and logs. A step can make at most 32 distinct signatures.

## Import is untrusted input

- Validate against the published JSON Schema.
- Reject unknown action codes.
- **Re-authorize against the importing admin's ACL** — an imported definition containing actions the importer can't author fails loudly.
- The same check applies to programmatic creation via data patches (documented: patches run as system; agencies own that risk).

## Subscription ownership

The hidden async-events subscriptions created for event triggers are owned via their **recipient URL**: `workflow:<id>` (and `workflow:<id>:wait:<event>` for wait resumes) is both the dispatch routing key and the ownership marker — there is no separate owner field. `SubscriptionOwnershipPlugin` **refuses mutation of owned subscriptions** (checking both the incoming and the persisted recipient), preventing an out-of-band edit via the async-events admin UI or REST API from redirecting a workflow's event stream. Pinned by `SubscriptionOwnershipPluginTest`.

An editor recording uses a separate, reusable `workflow:record:<event>` subscription. Only an explicit request starts the five-minute window. Each administrator can have one window. Starting again replaces it. The next matching delivery from the queue can fill each open window once, without starting the workflow. Scoped windows require a known store on one of the selected websites.

The test holds an encrypted record reference and allowlisted numeric and status fields. The ordinary delivery log receives only the event name and preview status. Collecting, cancelling or replacing a recording discards its input. The window expires even if cron is delayed. The cleanup job removes abandoned rows and switches off idle subscriptions every minute. Disabled subscription rows remain for the delivery log and are reused.

## PII containment

Execution `context` holds entity snapshots (names, emails, addresses). Three controls — **GA blockers, not fast-follows** (retrofitting redaction into an existing ES index is miserable):

1. **TTL pruning cron** — default 90 days, configurable down to hours.
2. **Field-level redaction config** applied before ES indexing — index metadata + IDs by default, full payload opt-in. **Status: not implemented** ([#16](https://github.com/mage-os-lab/magento-workflows/issues/16)) — and neither is the thing it guards: execution records are not indexed into ES at all yet (that work sits in phase 2 of the [delivery plan](13-delivery-plan.md)). Nothing is leaking to an index today; the requirement is that the redaction layer lands *with* the indexing, not after it.
3. **GDPR erasure hook** into `CustomerRepository::delete` / `deleteById` (`CustomerErasureScrubPlugin` in `mage-os/workflows-customer`, backed by `ExecutionPiiScrubber`): after a successful deletion, executions rooted on the deleted customer (workflow `entity_type=customer`, matching `entity_id`) have their context trigger snapshot and step outputs replaced wholesale with a `{"gdpr_redacted": true}` marker, and executions of *any* entity type whose context carries the customer's email (order/quote snapshots' `customer_email`, address `email` fields) get targeted redaction — every email occurrence plus the person-field siblings of each match (name parts, dob, taxvat, telephone, street, ...). Execution rows themselves survive as the audit trail (status, timestamps, workflow id, step keys); step-row result JSON and error text are scrubbed the same way. Known limits: snapshots carrying the customer's PII *without* their email anywhere in the same context cannot be attributed safely, and aggregation batch items are not scrubbed — both fall to TTL pruning (#1). Pinned by `ExecutionPiiScrubberTest` / `CustomerErasureScrubPluginTest`.

## Manual mass-run

In the admin, starting a run requires `MageOS_Workflows::manual_run`. Preview access is separate.
Select **Run a workflow** on the order, customer or product grid. Check the selection and confirm.
The limit is 50 records per request. A larger selection is refused in full. An eligible record must
be in the scope of the workflow. A run records who started it. For a CLI run, restrict shell access
to trusted operators.

## AI services

Review what is sent before connecting a provider. Drafting uses the description and available capabilities.
A prompt on an AI step may include values from the record. Testing that step can call the provider too.
Use synthetic records and review the [assistant guide](21-ai-assisted-authoring.md#try-mago-in-the-admin).
