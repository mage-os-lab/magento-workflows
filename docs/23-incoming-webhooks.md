# Start a workflow from another system

For example, have a fulfillment service tell your team when a parcel is ready for pickup.
This optional module receives messages. To send a message out of the shop, see
[Tell Another System](07-actions.md#http-requests).

## Connect the sender

1. After installing [the suite from this checkout](../README.md#install-the-suite-from-this-checkout),
   add `composer require 'mage-os/workflows-webhook:@dev'` and repeat the upgrade and compilation steps.
   The receiver needs HTTPS. Configure the shop’s secure base URL and trusted proxy settings first.
2. In **Marketing > Automation > Connections**, choose **Incoming Webhook**.
   Open **How to connect Incoming Webhook** and choose **Copy** beside the HTTPS address.
   Paste the address into the sending system and generate a dedicated signing key there.
   Use a new key for each connection and environment.
3. Paste that key into **Signing key** and enter a name such as `ParcelDesk`. The connection check
   verifies the key format locally. To confirm delivery, send a message after the next step.
4. Choose **Incoming Webhook** as the start of a new workflow. Select **ParcelDesk**, add
   **Write to Run Log** and insert **Reference** and **Status**. Run a test with the sample values.
   Check the website selection and turn on this log-only workflow in a test shop.
5. Give the sender the numeric workflow ID from the saved editor address, the connection name exactly
   as saved and the active store view code. Send a test message. In the run history, check the text
   of **Write to Run Log**. Send it again with the same delivery ID and check there is still one run.

Keep signing keys in **Connections**. Exported definitions contain the connection name. Search for a connection by name, service or workflow. Open the workflow count to check where the connection is used.
Choose **Replace** to rotate the key without editing each workflow. The new key takes effect immediately.
Removing a connection stops the steps or triggers that depend on it.

## Message format

Send an HTTPS POST to `/workflows_webhook/event/receive/` relative to the storefront base URL.
Set `Content-Type` to `application/json`. The body is limited to 16 KiB. For example, for workflow 42
on the `default` store view, use the following shape.

```json
{
  "type": "delivery.ready",
  "data": {
    "workflow_id": 42,
    "store": "default",
    "connection": "ParcelDesk",
    "reference": "Parcel 7021",
    "status": "Ready for pickup",
    "message": "The parcel is waiting at the counter."
  }
}
```

Sign the original JSON bytes using the [Standard Webhooks symmetric v1 format](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md).
Use a `whsec_` key containing 24 to 64 random bytes encoded in Base64. The sender supplies these headers.

| Header | Value |
|---|---|
| `Webhook-Id` | Stable ID for this event, 1 to 128 letters, digits, underscores or hyphens |
| `Webhook-Timestamp` | Unix time in seconds for this delivery attempt, within five minutes of the shop clock |
| `Webhook-Signature` | `v1,` followed by the Base64 HMAC-SHA256 of `id.timestamp.body` with the decoded key |

Keep the delivery ID when retrying, even when signing a fresh attempt. Once the workflow starts,
[the engine suppresses repeats](07-actions.md#loop-prevention-storms-and-circuit-breaking) by delivery
ID and connection for that workflow. During rotation the sender can supply space-separated signatures.

## What the workflow receives

- **Event** comes from `type`, a short event name of up to 100 characters. Start with a letter or digit.
  You can also use dots, hyphens and underscores.
- **Reference** is required. **Status** and **Message** are optional. These are single-line strings of
  up to 128, 128 and 1,000 characters, respectively.
- **Delivery ID** comes from the signed header. The store view is resolved from the signed store code.

The other fields are ignored. Send non-sensitive values suitable for run history. The start has no associated
shop record. Use a lookup step and check the result before changing any record. One message starts one run.
This trigger cannot be used to resume a wait, fan out over related records or accumulate a digest.

## Interpret the response

An HTTP 202 acknowledges a valid message. It does not disclose whether the destination exists, is enabled
or accepts the sender and store. A paused shop, duplicate delivery or mismatched connection produces no
new run. Check the run history and queue if you expected a change.

For 400, check the JSON fields. For 401 or 403, check HTTPS, the required headers, timestamp and signing
configuration. Shorten a body that exceeds the limit. On 503, retry later with the same delivery ID.
