# Xendit Integration

This document records the current Xendit integration notes for the ecommerce backend.

The goal is to document the payment and disbursement touchpoints in one general Xendit document, including the webhooks added in TOK-90.

## Current Scope

The backend currently uses Xendit-related code for:

- creating virtual account payments during checkout;
- creating disbursement requests from saldo withdrawal flow;
- receiving the "FVA paid" and "Disbursement" webhooks (TOK-90);
- asking Xendit about payments and disbursements whose webhook was missed;
- storing transaction invoice data locally;
- storing seller saldo changes locally.

Each status that Xendit decides has two paths: a webhook as the main path and a
scheduled command as the safety net. Both paths go through the same gate, so
the business effect happens once whichever path arrives first:

| Flow | Main path | Safety net | Shared gate |
| --- | --- | --- | --- |
| VA payment | `POST /api/webhook/virtual-accounts/paid` | `transaction:check-payment`, and the check before `transaction:expire` | `VirtualAccountPaymentService::applyPaid()` |
| Withdrawal | `POST /api/webhook/disbursement/sent` | `withdrawal:check` | `WithdrawalService::applyDisbursementState()` |

Relevant source areas:

- `app/Services/XenditService.php`
- `app/Services/VirtualAccountPaymentService.php`
- `app/Services/XenditWebhookRecorder.php`
- `app/Services/TransactionPaymentCheckService.php`
- `app/Http/Middleware/VerifyXenditWebhookToken.php`
- `app/Http/Controllers/Webhook/XenditVirtualAccountController.php`
- `app/Http/Controllers/Webhook/XenditDisbursementController.php`
- `app/Http/Controllers/CheckoutController.php`
- `app/Http/Controllers/SaldoController.php`
- `app/Models/TransactionInvoice.php`
- `app/Models/XenditWebhookEvent.php`
- `app/Models/SaldoUser.php`
- `app/Models/SaldoHistory.php`
- `routes/api.php`

## Virtual Account Payments

Checkout creates a Xendit virtual account through `XenditService`.

Expected local flow:

1. Buyer checks out selected cart rows.
2. Backend validates checkout state and selected payment method.
3. Backend creates a Xendit virtual account.
4. Backend stores invoice data in `transaction_invoices`.
5. Backend stores seller transaction rows in `transaction_users`.
6. Backend stores purchased product rows in `transaction_products`.
7. Buyer sees payment information on the transaction page.

Important local fields:

- `transaction_invoices.id`
- `transaction_invoices.status`
- `transaction_invoices.payment_name`
- `transaction_invoices.payment_account`
- `transaction_invoices.price`
- `transaction_invoices.expired_at`
- `transaction_users.status`

## Adapter Result Contract

The Xendit adapter returns a result with keys determined by its status:

- Success returns `status` and the decoded provider payload in `data`.
  VA creation retains the legacy status `suceess`. Pool and fixed VA simulations
  use `success`. Disbursement has its own contract, described below.
- Failure returns `status: error` and a string `message`. For HTTP client errors,
  a string from the provider, including an empty string, is returned as received.
  A missing or non-string message, an empty body, or a non-JSON body yields
  `Unknown error`.
- For the virtual account operations (creation and both payment simulations),
  a failure without a usable answer returns
  `Layanan Pembayaran Sedang Bermasalah, Silakan Coba Lagi`. This covers a
  timeout, a refused or failed connection, a 5xx response, and any other Guzzle
  transfer error after 4xx handling. The adapter writes a `warning` log with the
  operation, exception class, HTTP status, and cURL error code and text. It does
  not log the exception message, because Guzzle copies part of a 5xx body into it
  and transport messages carry the Xendit URL.
Checkout requires a payload containing `account_number` and `external_id` as
non-blank strings before saving the invoice. Missing or invalid fields are
handled as a payment error within the checkout transaction. See
[Buyer Checkout](../buyer/checkout.md#payment-behavior).

### Disbursement Results

`XenditService::disbursement()` sends the withdrawal's `external_id` as the
`X-IDEMPOTENCY-KEY` header and returns one of three results:

| `status` | Other keys | Meaning |
| --- | --- | --- |
| `success` | `disbursement` with `id`, `status`, `failure_code` | Xendit accepted the request. The status is usually `PENDING`. |
| `error` | `message`, `error_code` | A clear 4xx rejection, including `429 RATE_LIMIT_EXCEEDED`. The caller may return the balance. |
| `unknown` | none | The outcome is unknown, and the money may already be sent. |

`unknown` covers a timeout, a failed connection, a 5xx response, any other
Guzzle transfer error, and `400 DUPLICATE_TRANSACTION_ERROR`. Xendit returns
the duplicate error when an idempotency key was used before; it does not replay
the first answer. A reused key therefore means the first request was accepted,
so it must not return the balance.

`unknown` also covers `408 Request Timeout` and `409 Conflict`, whatever their
error code. In HTTP, 408 means the server stopped waiting for the request and
409 means it clashed with existing data, so neither proves a rejection. Xendit
has not been seen sending either for a disbursement. `withdrawal:check` then
reads the real status, and a not-found answer still returns the balance after
the grace period.

`XenditService::findDisbursementByExternalId()` calls
`GET /disbursements?external_id=` and returns:

- `found` with a list of the same `id`, `status`, and `failure_code` fields;
- `not_found` only for HTTP 404 with `DIRECT_DISBURSEMENT_NOT_FOUND_ERROR`;
- `unknown` for any other answer, including a timeout, a 5xx, another 4xx such
  as 401 or 429, an empty list, or a body that is not a list.

Both methods log `unknown` results as `warning` with the same fields as the
virtual account operations. The summaries leave out the account number and
holder name.

These shapes were checked against Xendit Test Mode during TOK-88. The probe
created one Rp10.000 disbursement in the local business. Its POST returned
HTTP 200 with `status: PENDING`. Sending it again with the same key returned
`400 DUPLICATE_TRANSACTION_ERROR`. A lookup returned a JSON array, and an
unknown external ID returned `404 DIRECT_DISBURSEMENT_NOT_FOUND_ERROR`. The
lookup still showed `PENDING` a few minutes after creation and showed
`COMPLETED` in a later lookup. Test Mode therefore completes disbursements on
its own, but not instantly.

### Request Timeouts

Every Xendit request sends a connect timeout and a total request timeout:

| Variable | Default | Meaning |
| --- | --- | --- |
| `XENDIT_CONNECT_TIMEOUT_SECONDS` | 5 | Time allowed to open the connection |
| `XENDIT_REQUEST_TIMEOUT_SECONDS` | 20 | Time allowed for the whole request |

The defaults live in `XenditService` and apply when the variables are unset.
Container registration rejects zero, negative, and non-numeric values with a
`RuntimeException`. Guzzle reads `0` as "wait forever", and a blank or mistyped
value would otherwise cast to `0`.

Without these limits Guzzle waits forever for an answer. Checkout calls the
provider inside its database transaction while it holds row locks on the cart,
products, and addresses, so a hanging request would also block other checkouts
of the same products. Neither nginx layer overrides its 60-second read timeout,
so 20 seconds leaves room for the checkout queries before the buyer would see a
504. The values are starting points, not measured Xendit latency.

Disbursement uses the same limits. The withdrawal balance is held before the
request, and a lost answer is `unknown` rather than a rejection, so a timeout
cannot cause a double payment. Before TOK-88 a lost answer was treated as a
rejection without a deduction, so the user could withdraw again while the money
was already sent.

## Fixed Virtual Account Simulation

`POST /api/payment/simulate/charge-virtual-account` is the existing authenticated
simulation operation. It uses `XenditService::simulateVirtualAccountFixed()`.

Authentication/local user existence is checked first. `payment_slug` and
`payment_account` must be nullable strings; other types return HTTP 422 with
field errors under `message` before the provider is called. Missing/null/empty
values retain the existing HTTP 400 messages. The invoice must belong to the
buyer, use VA payment, remain pending and not be expired.

The stored invoice price is explicitly cast to `int` with a null fallback of
zero before the provider call. This preserves the existing weak integer-parameter
conversion, including truncation of fractional legacy values; it adds no new
rounding or amount-validation rule. Checkout already converts its VA and saved
invoice amounts to integers. Historical fractional invoice data is not audited
by this change.

Provider business failure retains HTTP 400 and the invoice status. Since
TOK-90 a successful simulation returns `Pembayaran Sedang Diproses` and leaves
the invoice `pending`. Xendit's own answer only acknowledges the request ("is
currently being processed"), so it is not proof that the payment was recorded.
The invoice becomes `done` through the FVA paid webhook, or through the safety
net when the webhook is missed, exactly like a real bank payment. The flow used
every day in QA is therefore the production flow, and a broken webhook shows up
at once. An invoice the scheduler has already expired is no longer `pending`,
so the lookup returns `Nomor Virtual Account Tidak Ditemukan` before Xendit is
called. Automated verification uses provider mocks; no live simulation or
payment is performed.

A simulation without a usable answer also returns HTTP 400 with the adapter's
safe message and leaves the invoice `pending`. If Xendit processed it anyway,
the webhook or the safety net confirms the payment later.

## Virtual Account Expiry

Checkout sends the invoice's `expired_at` as the VA `expiration_date`. A TOK-89
probe in Test Mode (29 Nov 2026, local business, two closed single-use
Rp10.000 VAs) showed that the VA endpoints cannot tell a paid VA from an
expired one:

| Probe | Result |
| --- | --- |
| `GET /callback_virtual_accounts/external_id={id}` | 404 `CALLBACK_VIRTUAL_ACCOUNT_NOT_FOUND_ERROR` |
| `GET /callback_virtual_accounts?external_id=` | 404 |
| `GET /callback_virtual_accounts/{xendit_id}` | 200, but the Xendit ID is not stored |
| Lookup after the VA was paid | `status: INACTIVE` |
| Lookup after the VA expired | `status: INACTIVE` |
| Simulated payment after expiry | 400 `CALLBACK_VIRTUAL_ACCOUNT_INACTIVE_ERROR`, "status is in EXPIRED" |
| Simulated payment of a paid VA | 400, same code, "status is in PAID" |

Storing the Xendit VA ID would not change that. Xendit itself rejects payments
after `expiration_date`.

### Transactions API Lookup

A TOK-90 probe (5 Dec 2026, local business, two closed single-use Rp10.000 BCA
VAs, one paid through the simulation) found a lookup that works:

| Probe | Result |
| --- | --- |
| `GET /transactions?reference_id=<external_id>` for the paid VA | 1 row: `type PAYMENT`, `status SUCCESSFUL`, `channel_category VIRTUAL_ACCOUNT`, `channel_code BCA`, matching `amount`, `reference_id` equal to the external ID |
| Same lookup for the unpaid VA | 0 rows |
| Time until the paid row appeared | under 10 seconds |
| `account_identifier` filter | ignored; the latest 10 transactions of any kind were returned |
| Rows without a type filter | also `PROCESSING_FEE_*` deduction rows |

The docs list `SUCCESS` as the status value, but Test Mode returned
`SUCCESSFUL`. `XenditService::findVirtualAccountPayment()` therefore sends
`reference_id`, `types=PAYMENT`, and `channel_categories=VIRTUAL_ACCOUNT`,
accepts both spellings, and returns:

- `paid` with the amount and the Xendit `product_id`;
- `unpaid` for no rows, or only `FAILED`, `VOIDED`, or `REVERSED` rows;
- `unknown` for a `PENDING` row, a timeout, a 5xx, any 4xx (for example 401 or
  429), or an unexpected body.

Only `unpaid` may let a caller expire an invoice and return its stock.

### Checks Before Expiry

Since TOK-90, `transaction:expire` asks the Transactions API about every due
invoice before expiring it. A paid answer completes the invoice through
`applyPaid()` instead, so its stock is not returned. An `unknown` answer leaves
the invoice for the next run. This closes the case where a buyer pays shortly
before the deadline, the first webhook fails, and Xendit's first retry (15
minutes later) arrives after the 5-minute grace period. `expire_batch_size` is
20 because each invoice now costs one Xendit request. See
[Transaction](../transaction.md#invoice-expiry).

## Disbursement

Saldo withdrawal flow calls Xendit disbursement code through `XenditService`.

Local flow since TOK-88:

1. Seller requests saldo withdrawal.
2. Backend validates seller saldo and bank data.
3. Backend holds the balance and stores a `processing` row in
   `saldo_withdrawals` with a new `external_id`.
4. Backend sends the disbursement without a database lock.
5. Backend applies the answer. A rejection returns the balance, and a lost
   answer keeps the balance held.
6. The Disbursement webhook applies `COMPLETED` or `FAILED` (TOK-90).
7. `withdrawal:check` reads the status of withdrawals that are still
   `processing` 30 minutes after creation, then every 60 minutes, until Xendit
   reports `COMPLETED` or `FAILED`. Normally the webhook has settled them
   before the first check.

Important local areas:

- `SaldoController`
- `WithdrawalService`
- `SaldoUser`
- `SaldoHistory`
- `SaldoWithdrawal`
- `XenditService::disbursement()`
- `XenditService::findDisbursementByExternalId()`

See [Balance](../settings/balance.md#post-apisaldo-withdraw) for the full
withdrawal contract.

## Webhooks

TOK-90 added two webhook receivers. Both live in `routes/api.php` outside the
user authentication groups:

```text
POST /api/webhook/virtual-accounts/paid   → XenditVirtualAccountController@paid
POST /api/webhook/disbursement/sent       → XenditDisbursementController@sent
```

### Delivery Rules From Xendit

Verified on 5 Dec 2026 in the archived API reference (Webhook, Virtual Account
Callback, and Disbursement Callback sections) and the current "Handling
webhooks" and "Webhook behavior" pages:

- Every webhook carries `x-callback-token` (the Verification Token from Webhook
  Settings in the dashboard) and a unique `webhook-id`.
- Xendit expects a 2xx answer within 30 seconds.
- A failed delivery is retried up to six times, at 15 minutes, then 1, 3, 6,
  12, and 24 hours after the first attempt. After that, events can only be
  resent manually from the dashboard Webhook tab (single events, or up to 500
  per batch).
- Events can arrive more than once and in any order.
- A callback for expired VAs is not enabled by default.

### Security

- `VerifyXenditWebhookToken` (alias `xendit.webhook`) compares
  `x-callback-token` with `config('xendit.webhook_token')`
  (`XENDIT_WEBHOOK_TOKEN`) using `hash_equals`. An empty config value rejects
  every webhook with 401 (fail closed), so an environment without the token
  never accepts forged callbacks. The safety-net commands still confirm
  payments and withdrawals in that state.
- Each business (local, staging, production) has its own token and URLs.
- The routes do not use the `api` throttle (60 per minute per IP). All webhooks
  come from Xendit's addresses, and after an outage the queued retries would
  otherwise be answered with 429.
- Raw payloads are not stored or logged, because they carry the sender's name
  and account number.

### Exactly-Once Processing

`XenditWebhookRecorder::process()` claims the `webhook-id` in
`xendit_webhook_events` with an insert that ignores the unique conflict, then
runs the handler in the same database transaction:

- A repeated `webhook-id` returns `duplicate` without running the handler.
- If the handler fails, the claim rolls back with it, the controller answers
  500, and Xendit's retry processes the event from the start.
- On PostgreSQL a second delivery of an uncommitted `webhook-id` waits for the
  first one, then sees it as a duplicate.
- A missing `webhook-id` header is logged as a warning and replaced with a
  generated ID; the domain gates below still stop duplicates.

Business results (paid, duplicate, unknown reference, amount mismatch,
refunded) are answered with 200, because a retry would not change them. A
payload without the required fields is answered with 422 and stays visible as
failed in the dashboard.

### FVA Paid

The controller validates `external_id`, `amount`, and `payment_id`, then calls
`VirtualAccountPaymentService::applyPaid()`. The gate locks the invoice found
by `payment_reference` (the VA external ID) and checks its current status:

| Invoice status | Result |
| --- | --- |
| `pending` | `done`, with `paid_at` and `provider_payment_id`; stock stays deducted |
| `done` | `already_paid`, nothing changes |
| `expired`, not yet refunded | stays `expired`; the amount goes to the buyer's `saldo_refund` once, with a `payment_refund` history row and a `warning` log |
| `expired`, already refunded | `already_refunded`, nothing changes |
| no invoice with this reference | `not_found`, `warning` log |
| amount differs from the invoice price | `amount_mismatch`, `critical` log, nothing changes |

An expired invoice is never revived, because its stock was already returned
and may have been sold again. The late refund is only possible when Xendit
proves the money arrived. An expired invoice without a payment is never
credited.

### Disbursement

The controller validates `external_id` and `status`, finds the withdrawal by
`external_id`, and calls `WithdrawalService::applyDisbursementState()`, the
same function `withdrawal:check` uses. It locks the withdrawal and ignores one
that is no longer `processing`, so a `FAILED` webhook returns the balance once
even when it is resent. An unknown `external_id` is answered with
`not_found`.

### Payment Check Cron

`transaction:check-payment` runs every minute (`withoutOverlapping(10)`) and
asks the Transactions API about at most 20 pending VA invoices per run
(`config/transaction.php`):

- The first check is 30 minutes after checkout, then every 60 minutes.
- Invoices without a schedule (older invoices, or invoices created before the
  migration ran) become due 30 minutes after creation, so checkout does not
  write the schedule columns.
- Invoices past `expired_at` are left to `transaction:expire`.
- The next check time is written when the invoice is claimed, before the HTTP
  request, so a crashed run does not retry every minute.
- The command is skipped with a warning until the migration has run.

Each run and the check before expiry use at most 20 requests each, so together
they stay under Xendit's 60 requests per minute per endpoint.

### Rollout Per Environment

1. Add `XENDIT_WEBHOOK_TOKEN` (the business Verification Token) to the
   environment's `backend.env` and deploy.
2. Run the migrations.
3. Fill the "FVA paid" and "Disbursement" webhook URLs in the dashboard of the
   matching business.

Until steps 1 and 3 are done, webhooks fail with 401 or are not sent, and the
safety-net commands confirm the statuses on their own schedule.

