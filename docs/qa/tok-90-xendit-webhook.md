# TOK-90 Xendit Webhook QA

Local verification used backend branch `bug/jd-tok-90`, based on `682f78c`.

TOK-90 makes Xendit, not the application's own simulation endpoint, the source
of payment and withdrawal status. Before this change a VA invoice became `done`
only inside the simulation request, and a withdrawal was only settled by
polling. A real payment, or a simulation whose answer was lost, left the
invoice `pending`, and since TOK-89 it was then expired with its stock returned
although the money had arrived. Each flow now has a webhook as the main path
and a scheduled command as the safety net, both behind one exactly-once gate.

## Scenarios

- **TOK-90-BE-01 — Find a lookup that tells a paid VA from an unpaid one.**
  Passed. A temporary probe script created two closed single-use Rp10.000 BCA
  VAs in the local Test Mode business (key from config, VA numbers and names
  never printed) and simulated payment of one. `GET /transactions` with
  `reference_id` set to the paid VA's external ID returned one `PAYMENT` row
  with status `SUCCESSFUL` within 10 seconds; the unpaid VA returned no rows.
  The `account_identifier` filter was ignored.
- **TOK-90-BE-02 — Reject webhooks without the right token.** Passed.
  `XenditWebhookTest` showed that a missing or wrong `x-callback-token` gets
  401, an empty configured token rejects every webhook, and a forged FVA paid
  webhook leaves the invoice `pending` without recording an event.
- **TOK-90-BE-03 — Process each `webhook-id` once.** Passed. The first
  delivery runs the handler and stores its outcome; a repeated `webhook-id`
  returns `duplicate` without running it; a failed handler rolls its claim back
  so the retry processes it again.
- **TOK-90-BE-04 — Leave webhooks outside the API rate limit.** Passed. With
  the HTTP kernel resolved, the webhook route's middleware contained the token
  check and not `ThrottleRequests:api`, while `/api/saldo-withdraw` still
  contained it. The first version of this check passed for the wrong reason
  (unresolved middleware groups) and was corrected.
- **TOK-90-BE-05 — Apply a confirmed VA payment once.** Passed.
  `VirtualAccountPaymentServiceTest`: `pending` became `done` with `paid_at`
  and `provider_payment_id`; a second confirmation returned `already_paid` and
  kept `paid_at`; an unknown reference and a different amount changed nothing
  and logged a warning and a critical entry.
- **TOK-90-BE-06 — Refund a payment that arrives after expiry, once.** Passed.
  An `expired` invoice stayed `expired`; the buyer's `saldo_refund` rose by the
  amount once, with one `payment_refund` history row; the second confirmation
  returned `already_refunded`. `SaldoLatePaymentRefundTest` covered a buyer
  without a balance row, an existing balance, and the unique index refusing a
  second refund.
- **TOK-90-BE-07 — Settle withdrawals from the Disbursement webhook.** Passed.
  `COMPLETED` completed the withdrawal and kept the balance deducted. `FAILED`
  sent twice with different webhook IDs returned the balance once. An unknown
  external ID was answered with `not_found`.
- **TOK-90-BE-08 — Classify Transactions API answers.** Passed.
  `XenditServiceTest`: `SUCCESSFUL` and the documented `SUCCESS` gave `paid`;
  no rows, `REVERSED`, or another reference gave `unpaid`; `PENDING`, 401, 429,
  a body without `data`, and a timeout gave `unknown`. The query sends exactly
  `reference_id`, `types=PAYMENT`, and `channel_categories=VIRTUAL_ACCOUNT`.
- **TOK-90-BE-09 — Catch a missed webhook with `transaction:check-payment`.**
  Passed. A paid answer completed the invoice; an unpaid answer kept it
  `pending` and scheduled the next check 60 minutes later; a timeout kept it
  `pending`. Fresh, paid, and overdue invoices were not asked about. The limit,
  an invalid limit, the skip before migration, and the every-minute schedule
  were checked.
- **TOK-90-BE-10 — Ask Xendit before expiring an invoice.** Passed.
  `TransactionExpiryCommandTest`: a paid answer completed the invoice and left
  its stock deducted; a timeout kept it `pending` with stock unchanged; the
  request carried the invoice's reference. Existing TOK-89 expiry tests now run
  against a fake Xendit that answers "unpaid".
- **TOK-90-BE-11 — Wait for the first path on PostgreSQL.** Passed.
  `PostgresPaymentConfirmationLockingTest` held the invoice row from a second
  connection: `applyPaid()` waited on `select ... for update` until
  `lock_timeout` and left the invoice `pending`. A second connection holding an
  uncommitted claim of the same `webhook-id` made the redelivery wait on the
  insert without running the handler.
- **TOK-90-BE-12 — Simulation leaves confirmation to Xendit.** Passed.
  `PaymentControllerTest`: a successful simulation returns
  `Pembayaran Sedang Diproses` and leaves the invoice `pending`; a provider
  failure still returns 400.
- **TOK-90-BE-13 — Wait 30 minutes before the withdrawal safety net.** Passed.
  `WithdrawalCheckCommandTest` checked that the shipped config is `[30, 60]`,
  that the first check is 30 minutes after the withdrawal, and the next one an
  hour later. The other withdrawal tests pin the old fast schedule because they
  test settlement, not timing.
- **TOK-90-BE-14 — Prove the gates are what the tests check.** Passed.
  Temporarily applying a payment to a `done` invoice failed
  `test_repeated_confirmation_is_ignored`. Removing the refund marker check
  made the second refund fail on the unique `(transaction_invoice_id, type)`
  index, the second guard. Ignoring the `webhook-id` claim failed both duplicate
  tests, while the invoice gate still answered `already_paid`. Every change was
  reverted and the full suite passed again.
- **TOK-90-BE-15 — Check the full suites.** Passed. SQLite in memory: 480
  passed, 7 skipped (baseline 437 passed, 7 skipped). PostgreSQL 16 temporary
  cluster: 487 passed with the default Asia/Jakarta session and with
  `PGTZ=UTC`. The opt-in PostgreSQL tests
  `PostgresPaymentConfirmationLockingTest`,
  `PostgresTransactionExpiryLockingTest`, `PostgresWithdrawalClaimTest`,
  `PostgresSaldoLockingTest`, `PostgresSaldoFirstCreditLockingTest`, and
  `PostgresTransactionApprovalLockingTest` passed. `composer analyse` and
  `vendor/bin/pint --test` passed.

## Manual Local Scenarios

Run on 5 and 6 December 2026 against the local app (`api.ecommerce.dev`), the
local PostgreSQL database, the local Test Mode business, and an ngrok tunnel.
The scheduler (`schedule:work`) and a queue worker were running. Results were
read from the database and the Laravel log.

- **TOK-90-BE-16 — Register the webhook URLs.** Passed. FVA paid and
  Disbursement sent are only listed in the dashboard's legacy webhook view.
  Xendit refused a random ngrok domain as a private or local address, so the
  account's static ngrok domain was used. "Test and save" for both events got
  200 with outcome `not_found` and stored the events without payload data. A
  request through the tunnel with a wrong token got 401.
- **TOK-90-BE-17 — Settle a real VA payment from the webhook.** Passed. A
  Rp25.000 BCA VA paid from the payment page was answered with
  `Pembayaran Diproses`. The FVA paid webhook got 200; the invoice became
  `done` with `paid_at` at the webhook time, a `provider_payment_id`, outcome
  `paid`, and `payment_check_attempts` still 0. The webhook `payment_id` equals
  the `product_id` returned by the Transactions API for the same reference.
- **TOK-90-BE-18 — Settle a real withdrawal from the webhook.** Passed. A
  Rp5.000 withdrawal became `completed` from the Disbursement webhook, with
  `check_attempts` still 0 and the safety-net check due 30 minutes after the
  request. Test Mode itself took about 4.5 minutes to send the webhook.
- **TOK-90-BE-19 — Catch a payment while the tunnel is down.** Passed. With
  ngrok stopped, a VA was paid and its `next_payment_check_at` was moved to
  now, with the user's approval. `transaction:check-payment` made the invoice
  `done` with `payment_check_attempts` 1 and no webhook event. Xendit retried
  the webhook about 15 minutes later; it was answered `already_paid` and
  `paid_at` did not change. An older unpaid invoice was checked once, stayed
  `pending`, and was rescheduled 60 minutes later.
- **TOK-90-BE-20 — Ignore a replayed `webhook-id`.** Passed. Sending the same
  `webhook-id` again with the right token returned 200 with outcome
  `duplicate`, and the stored event row did not change.
- **TOK-90-BE-21 — Refund a late payment for an expired invoice once.** Passed.
  Two FVA paid webhooks with the right token, different `webhook-id`s, and the
  price of a Rp30.000 expired invoice were sent with `curl`. The first returned
  `late_refunded`: the invoice stayed `expired` with `paid_at` empty and
  `stock_restored_at` unchanged, `late_payment_refunded_at` was set, the
  buyer's missing balance row was created, and `saldo_refund` rose from 0 to
  30.000 with one `payment_refund` history row. The second returned
  `already_refunded` and changed nothing. Its first attempt got 502 because the
  local PHP-FPM 8.3 worker exited on `SIGSEGV`, which also happened to
  `/api/auth/me` that day; Laravel logged nothing and no event was stored, so
  it was sent again.

## Local Coverage

The automated checks ran with PHP 8.3.31 in the backend checkout. PostgreSQL
used a temporary cluster in a scratch directory, reachable only on loopback,
with the disposable database `ecommerce_testing`. The tests used Mockery,
Guzzle `MockHandler`, or a fake handler.

Requests to Xendit went only to the local Test Mode business: the probe in
TOK-90-BE-01 and the manual scenarios. TOK-90-BE-20 and TOK-90-BE-21 replayed
webhooks locally with `curl`, because Xendit does not accept a payment for a
closed VA.

Not covered locally:

- A real overlap between two live processes. The tests interleave them with a
  held lock, not two processes.
- Staging and production webhook delivery, which need the token in each
  `backend.env` and the URLs in each business dashboard.
