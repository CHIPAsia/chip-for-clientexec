# Threat model: CHIP for Clientexec
<!-- threat-model-format: 1 -->

## System
A payment-gateway plugin for the Clientexec billing platform. It is installed as
`plugins/gateways/chip/` into a merchant's Clientexec host and consists of one gateway plugin,
one callback handler, one thin public entry file, and a CHIP API client. It lets a Clientexec
customer start a CHIP purchase from an invoice, marks the invoice paid from a signed CHIP
callback or a verified return redirect, and issues refunds from the billing admin.
Each Clientexec install serves one merchant account and brand (assumed). The callback entry is
reachable from the internet without authentication (assumed: no proxy or authenticator in front
of the Clientexec host). Everything under `.vscode/` and `.gitignore` is tooling and does not
ship; `README.md` and `assets/` are documentation and static images.

## Principals
- P1 Unauthenticated remote caller: anyone who can send HTTP requests to the plugin's public
  entry file. Controls: request method, raw POST body, `X-Signature` header, query string
  (`invoice_number`). Trusted for: nothing.
- P2 Clientexec customer: an authenticated billing-area user paying their own invoice.
  Controls: their profile fields (name, email, address, city, zip, state, country, customer ID),
  their choice to check out with CHIP, and the payment method chosen on CHIP's hosted page.
  Trusted for: paying their own invoice; nothing else.
- P3 Clientexec administrator: merchant staff who configure the gateway and trigger refunds.
  Controls: plugin settings (Brand ID, Secret Key, payment method whitelist, Due Strict and
  timing, send-receipt), and refund actions from the billing admin. Trusted for: merchant
  configuration and refunds.
- P4 CHIP payment gateway API: the remote service at the hardcoded HTTPS base. Controls:
  purchase records, available payment methods, account public key, and refund results returned
  over TLS. Trusted for: payment status, amounts, and purchase metadata it returns (assumed).

## Assets
- A1 Merchant CHIP secret key and brand credentials: allows creating purchases, reading
  purchases, and issuing refunds for the merchant account.
- A2 Invoice payment state and paid amount: a false "paid" mark gives away goods or services.
- A3 Customer personal data: name, email, postal address, and customer ID forwarded to CHIP and
  written to billing logs.
- A4 Money movement integrity: refunds match the intended transaction, amount, and merchant.

## Wanted
- W1 A request that did not come from CHIP, or a replayed/tampered body, marks an invoice paid.
  Where: S2, S3. Why: direct loss of goods or services. (assumed)
- W2 The return redirect credits an invoice using client-controlled values without a
  server-side payment check. Where: S3. Why: a payer can self-mark an invoice paid. (assumed)
- W3 A payment for a different invoice or a different amount is credited to an invoice.
  Where: S2, S3. Why: mismatched credit and settlement. (assumed)
- W4 Merchant secret key or account public key is exposed through settings, logs, redirects,
  or an unintended host. Where: S1, S4, S5, S6. Why: full control of the merchant's CHIP
  account. (assumed)
- W5 A refund targets a transaction or amount not chosen by the billing admin, or a failed
  refund is recorded as accepted. Where: S5. Why: money leaves the merchant account. (assumed)
- W6 Customer profile data or invoice text reaches an outbound CHIP request or a log in a form
  that allows header, JSON, or log injection. Where: S1, S5. Why: tampering with gateway calls
  or billing logs. (assumed)

## Not wanted
None stated by the owners for this first draft. Add entries only when an owner names a class
they have closed as not actionable.

## Validation
- V1 A finding names the request, the principal that sends it, the entry file, and the handler
  path down to the operation that changes billing state or calls the gateway.
- V2 A finding that an invoice can be marked paid shows the exact request bytes or query
  string, which check on the path accepts them (or is absent), and the resulting billing call.
- V3 A finding about credential exposure shows where the key is read and the response, log, or
  outbound request in which it appears.
- V4 A finding about outbound requests shows the constructed URL or body and the configured
  destination host.
- V5 The repository has a standalone stub-based test suite (`tests/security-audit-test.php`)
  and CI workflow, but the tests do not run Clientexec core; findings are still validated by
  reading the named handlers and their callees. Claim test output only for the stubbed behavior
  the test actually covers.

## Surfaces
### S1 Checkout initiation
- paths: `PluginChip.php`
- reached by: P2 (acting through Clientexec's billing flow), P3 (settings used on this path)
- input: invoice number, total, currency, description, invoice URLs, and customer profile fields
  supplied by Clientexec from the customer's account; gateway settings chosen by the admin.
- invariants:
  - I1 A purchase is created only when the invoice currency is MYR and both Brand ID and
    Secret Key are non-empty. Enforced: `PluginChip.php` `autopayment`.
  - I2 The purchase price, currency, and reference sent to CHIP come from Clientexec's invoice
    fields, not from any value chosen by the payer. Enforced: `PluginChip.php` `autopayment`.
  - I3 A payment method whitelist is attached only when every entry is in the fixed allowed
    list; otherwise no whitelist is sent. Enforced: `PluginChip.php` `autopayment`.
  - I4 The customer name is filtered to an allowed character set and truncated to 128
    characters before being placed in the purchase payload. Enforced: `PluginChip.php`
    `autopayment`.
  - I5 Customer profile fields enter the outgoing payload only inside the `client` object.
    Enforced: `PluginChip.php` `autopayment`.
- sinks: outbound CHIP `POST /purchases/` carrying the merchant bearer secret; pending payment
  record written to billing; `Location` redirect to the returned checkout URL; account public
  key written to plugin settings.

### S2 Payment callback (server-to-server webhook)
- paths: `PluginChipCallback.php`, `callback.php`
- reached by: P1, P4
- input: raw request body bytes and the `X-Signature` header on `callback.php` without an
  `invoice_number` query parameter.
- invariants:
  - I1 Processing requires a non-empty `X-Signature` header and a non-empty request body.
    Enforced: `PluginChipCallback.php` `processCallback`.
  - I2 An invoice is credited only after `openssl_verify` over the exact raw body with the
    configured CHIP public key returns 1 for RSA-SHA256. Enforced: `PluginChipCallback.php`
    `processCallback`.
  - I3 Only a payload whose `status` is `paid` changes billing state. Enforced:
    `PluginChipCallback.php` `processCallback`.
  - I4 The credited invoice is the signed payload's `reference` coerced to an absolute
    integer, and an already-paid invoice is not credited again. Enforced:
    `PluginChipCallback.php` `processCallback`, `Invoice::isPaid`.
  - I5 The credited amount is taken from the signed payload's `payment.amount`. Enforced:
    `PluginChipCallback.php` `processCallback`.
  - I6 Invoice processing acquires a per-invoice database lock before reading or writing payment
    state, aborts with 503 when `GET_LOCK` does not return 1, and releases with `RELEASE_LOCK`
    in a `finally` block. Enforced: `PluginChipCallback.php` `processCallback`, `lock`, `unlock`.
  - I7 Processing stops unless the base callback check confirms the gateway is enabled or still assigned. Enforced: `PluginChipCallback.php` `processCallback`.
- sinks: `Plugin::PaymentAccepted` marking the invoice paid; billing transaction log;
  invoice row state.

### S3 Payer return redirect
- paths: `PluginChipCallback.php`, `callback.php`
- reached by: P1, P2
- input: `invoice_number` query parameter on the public entry file, set in the customer's
  browser redirect.
- invariants:
  - I1 `invoice_number` is coerced to an absolute integer before any database or billing use.
    Enforced: `PluginChipCallback.php` `handle_redirect`.
  - I2 The invoice is credited only after the plugin re-reads the stored purchase ID from CHIP
    with merchant credentials and observes `status` equal to `paid`, `cleared`, or `settled`;
    the query string cannot supply a purchase ID or amount. Enforced: `PluginChipCallback.php` `handle_redirect`.
  - I3 An already-paid invoice short-circuits to the success URL without a new payment record.
    Enforced: `PluginChipCallback.php` `handle_redirect`, `Invoice::isPaid`.
  - I4 The transaction lookup binds `invoice_number` as a query parameter. Enforced:
    `PluginChipCallback.php` `handle_redirect`.
  - I5 Crediting is attributed to the invoice's own stored transaction row and its own
    invoice ID. Enforced: `PluginChipCallback.php` `handle_redirect`.
  - I6 The per-invoice lock is acquired (aborting with 503 on a failed acquisition) before
    invoice state is read or credited and released in a `finally` block. Enforced:
    `PluginChipCallback.php` `handle_redirect`, `lock`, `unlock`.
  - I7 Processing stops unless the base callback check confirms the gateway is enabled or still assigned. Enforced: `PluginChipCallback.php` `processCallback`.
- sinks: `Plugin::PaymentAccepted`; `Location` headers built from the configured software URL
  and an integer invoice ID; billing log.

### S4 Plugin settings and key provisioning
- paths: `PluginChip.php`
- reached by: P3, P4 (public key response)
- input: admin-entered Brand ID, Secret Key, whitelist, Due Strict and timing, send-receipt;
  the public key string returned by CHIP.
- invariants:
  - I1 The stored public key is the CHIP account public key for the configured brand,
    concatenated with the Brand ID; settings are updated only when the stored value does not
    already contain that Brand ID. Enforced: `PluginChip.php` `maybe_save_public_key`.
  - I2 The stored settings are readable and writable only through Clientexec's admin plugin
    settings screen. Enforced: Clientexec framework (assumed).
  - I3 The whitelist text is normalised (lower-cased, spaces removed) and validated against the
    fixed allowed list before use. Enforced: `PluginChip.php` `autopayment`.
- sinks: persistence of merchant secret key and public key in Clientexec plugin settings.

### S5 Refund
- paths: `PluginChip.php`
- reached by: P3 (billing admin refund action)
- input: transaction ID and refund amount supplied by Clientexec's refund flow; merchant
  credentials from settings.
- invariants:
  - I1 The refund targets only the transaction ID given by Clientexec's billing flow, using
    the merchant's configured credentials. Enforced: `PluginChip.php` `credit`.
  - I2 The requested refund amount is converted to minor units, checked against the gateway
    purchase's remaining refundable amount, and sent as the refund `amount`; refundable purchase
    states are `paid`, `cleared`, `settled` and `refunded`, while a `pending_refund` response is
    recorded as pending rather than rejected. Enforced: `PluginChip.php` `credit`.
  - I3 A refund is recorded as accepted only when the gateway response contains an `id` and
    `status` equal to `success` and the refunded amount is confirmed by the gateway: taken from
    the response's `payment.amount`, or from a top-level `amount` only when that value is
    positive and does not exceed the requested amount, or otherwise confirmed by re-reading the
    purchase and observing a `refundable_amount` decrease that equals the requested amount from
    a baseline that itself carried `refundable_amount`. When neither confirms a positive
    amount (including a non-positive gateway report, an inconsistent re-read delta, or a
    missing re-read), the refund is recorded as pending for reconciliation and no amount is
    credited; a confirmed `payment.amount` differing from the requested amount is logged as a
    warning. Enforced: `PluginChip.php` `credit`.
  - I4 An explicit non-success gateway response other than `pending_refund` records
    `PaymentRejected` and leaves paid state unchanged. A missing or unparseable refund response
    is an unknown outcome (the gateway may have executed the refund) and is recorded as pending
    rather than rejected, so the admin is not invited to retry a refund that may have already
    happened. Enforced: `PluginChip.php` `credit`.
- sinks: outbound CHIP `POST /purchases/{id}/refund/`; billing refund record; gateway response
  and fee amount written to log.

### S6 Outbound CHIP API client
- paths: `class.chip.api.php`
- reached by: P2, P3 (via the plugin and callback flows), P4 (responses)
- input: merchant secret and brand from settings; request parameters and payment IDs from the
  plugin flows and from earlier gateway responses.
- invariants:
  - I1 Every request goes to the hardcoded HTTPS gateway base with TLS peer and host
    verification enabled. Enforced: `class.chip.api.php` `request`.
  - I2 The merchant secret is sent only as the `Authorization: Bearer` header on requests to
    that base. Enforced: `class.chip.api.php` `call`.
  - I3 An undecodable response or a response containing `errors` is returned as null so callers
    treat the call as failed. Enforced: `class.chip.api.php` `call`.
- sinks: outbound HTTP with bearer credential; JSON encoding of caller-supplied purchase
  parameters; payment IDs interpolated into request paths.

## Global invariants
- G1 No invoice is marked paid except from a CHIP purchase whose `status` is `paid`, observed
  either in a signature-verified callback payload or in an authenticated server-side lookup.
  Enforced: `PluginChipCallback.php` `processCallback`, `handle_redirect`.
- G2 The merchant secret key leaves the plugin only in the `Authorization` header to the
  hardcoded gateway host, never in a response, redirect, or log line. Enforced:
  `class.chip.api.php` `call`.
- G3 `callback.php` only routes through Clientexec's front controller as the CHIP gateway
  callback; it contains no logic of its own. Enforced: `callback.php`.
- G4 All gateway calls use TLS certificate verification. Enforced: `class.chip.api.php`
  `request`.
