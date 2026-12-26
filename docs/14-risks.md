# 14 — Risks & Open Questions

> **Historical plan.** For current behavior and installation, see the [documentation index](../README.md#documentation).

| Risk | Mitigation |
|---|---|
| EAV hydration at scale | Two-phase evaluation ([Conditions](06-conditions.md#two-phase-evaluation-the-eav-at-scale-answer)); static attribute classification at save time; workflow index cache; batch caps on scheduler |
| DB-queue installs (no RabbitMQ) lack delayed delivery | Cron sweeper path ([Execution Model](08-execution-model.md#resumption-after-delays)); document RabbitMQ as recommended, required for sub-minute delay precision — identical stance to async-events' retry backoff |
| Event loops from action side effects | Chain-depth guard + debounce ([Actions §Guards](07-actions.md#loop-prevention-storms-and-circuit-breaking)) |
| `Magento\Rule` widget UX debt | Accept for v1; canvas replaces the *layout*, rule widget remains the condition editor even in v2 (it's the only EAV-aware editor that exists) |
| Adobe pushes App Builder as the answer | Different market: on-prem/OS merchants and agencies who won't take a SaaS dependency; engine also runs on Adobe Commerce PaaS untouched |
| Order-status action vs. custom order-state extensions | Validate transitions via core guards; document that exotic state machines need custom actions |
| SSRF via webhook action | Hardened by default ([Security](10-security.md#ssrf-hardening-the-webhook-action)): private-range denial, DNS-pin, redirect re-validation, response caps |
| Deferred privilege escalation (workflows run as system) | Authoring ACL + attribute denylists + execution-time scope re-check + import re-authorization ([Security](10-security.md#deferred-privilege-escalation-the-core-threat-model)) |
| Event storm from imports/mass-actions | Suppression API (packaged as `workflows-import-suppression`) + config-flagged bulk paths; aggregate triggers now implemented (pending live-install verification) ([Actions §Guards](07-actions.md#loop-prevention-storms-and-circuit-breaking), [Execution Model §Aggregated (batch) workflows](08-execution-model.md)) |
| Runaway/misconfigured workflow | Circuit breaker auto-suspend + digest notification ([Actions §Guards](07-actions.md#loop-prevention-storms-and-circuit-breaking)) |
| Duplicate side effects on at-least-once redelivery | Step claim timestamps + per-step dedupe key (execution UUID + step key) checked by non-idempotent actions (email send logs the key before SMTP) |
| Entity deleted during a delay | Resume path treats missing-entity as `skipped` with explicit log status, never as error retry |
| Timezone ambiguity (delays, schedules) | Plain delay durations stay absolute (UTC arithmetic); the schema-2 delay options `business_days` / `at` compute in the *store's* timezone, because they are merchant-local concepts; schedules evaluate in *store* timezone with the store recorded on the execution — document loudly, it's the #1 support-ticket generator in every scheduler ever shipped |
| PII sprawl into ES / retained contexts | Redaction-by-default indexing, TTL pruning, GDPR erasure hook ([Security §PII](10-security.md#pii-containment)) — **GA blockers, not fast-follows** |
| **Open:** multi-source inventory semantics for stock actions | `product.set_stock` now takes an optional `source_code` (MSI `SourceItemsSave` when MSI is present; terminal step failure when it isn't); the default-source path is unchanged. Full MSI-aware config (per-stock salability, multi-source strategies) remains open |
| **Open (async-events seam):** `EventPublisher` uses the *delivery* dispatcher, not the queue publisher | Verified against `mage-os/mageos-async-events` @ `b249976`: our gap-fill publishers call `Service/AsyncEvent/EventDispatcher::dispatch(string, mixed, int)` directly, which delivers **synchronously** in the caller's thread and bypasses the queue + `async_events.xml` service resolution. That is what lets publisher-supplied context keys (`from_status`/`to_status`, tracking fields) ride along verbatim as the CloudEvent payload. The canonical async publisher is `Api/AsyncEventPublisherInterface::publish(string, array, int)` (the seam `mageos-common-async-events`' `PublishingService` uses), but switching to it would resolve the payload down to the id-hydrated entity and **drop** those extra keys — a behavior change, so it is left as a maintainer decision, not silently fixed. See the `EventPublisher` docblock |
| **Open (async-events seam):** upstream `save()` freezes `event_name` on existing subscriptions | Verified against `mage-os/mageos-async-events` @ `b249976`: `Model/AsyncEventRepository::save()` reloads an existing row and applies **only** `status` + `metadata`, silently dropping a changed `event_name`/`recipient_url`. `SubscriptionManager` reactivation and metadata sync are unaffected (recipient is derived from the immutable workflow id), but re-pointing a *bound* workflow's `trigger_ref` will not migrate its subscription's `event_name` on a real install — it needs a subscription recreate. Flagged to the upstream maintainer |

## Resolved since the July 2026 review

- **Unbounded delays** — delay durations and wait timeouts are clamped to `mageos_workflows/guards/max_delay_days` (default 365) with a logged warning; a `P1Y` typo can no longer park an execution silently for a year ([Definition Format §Schema versions](04-definition-format.md#schema-versions)).
- **`inventory.stock_threshold_crossed` had no publisher** — the trigger was declared but nothing fired it; `StockThresholdDetector` (scheduler cron, hysteresis flag table) now publishes it ([Triggers](05-triggers.md)).

See [16 — Capability Roadmap](16-capability-roadmap.md) for the full execution record.
