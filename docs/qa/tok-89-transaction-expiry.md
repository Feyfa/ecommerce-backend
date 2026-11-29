# TOK-89 Transaction Expiry QA

Local verification used backend branch `bug/jd-tok-89`, based on `3fb35d4`.

TOK-89 makes unpaid invoices expire. Checkout reduces stock before payment, and
before this change nothing acted on `expired_at`: an unpaid invoice stayed
`pending` and its stock never came back. `transaction:expire` now marks a
`pending` invoice `expired` five minutes after its deadline and returns its
stock. The TOK-89 migration marks invoices that were already past their
deadline as `expired` without returning stock.

## Scenarios

- **TOK-89-BE-01 — Check whether Xendit can tell a paid VA from an expired one.**
  Passed, with a negative result. A temporary probe script created two closed
  single-use Rp10.000 virtual accounts in the local Test Mode business, with
  the key read from config and the VA number and name masked in the output.
  `GET /callback_virtual_accounts/external_id={id}` and
  `GET /callback_virtual_accounts?external_id=` both returned 404. A lookup by
  Xendit ID returned `INACTIVE` both after a simulated payment and after the
  expiry time passed. A simulated payment after expiry returned 400
  `CALLBACK_VIRTUAL_ACCOUNT_INACTIVE_ERROR` "status is in EXPIRED", and a second
  payment of the paid VA returned the same code with "status is in PAID". The
  planned Xendit check was dropped by decision; see Jira TOK-89.
- **TOK-89-BE-02 — Mark old overdue invoices without returning stock.** Passed.
  `TransactionExpiryMigrationTest` rolled the migration back, created a
  `pending` invoice past its deadline, a `pending` invoice still payable, and a
  `done` invoice past its deadline, then ran the migration. Only the first
  became `expired`, with a null `stock_restored_at`. All three products kept
  their stock.
- **TOK-89-BE-03 — Keep expired invoices expired on rollback.** Passed. After
  `down()` the column was gone and the invoice stayed `expired`.
- **TOK-89-BE-04 — Expire an overdue invoice and return its stock.** Passed. An
  invoice with two sellers, one product bought twice in two rows (2 + 1), and a
  second product (4) became `expired` with `stock_restored_at` set. The stocks
  rose by 3 and 4, and one outbox message per product carried the source
  `transaction.expired_stock_restored`.
- **TOK-89-BE-05 — Return stock to a deleted product.** Passed. A soft-deleted
  product received its quantity back.
- **TOK-89-BE-06 — Leave invoices that are not due.** Passed. A `pending`
  invoice two minutes past its deadline (inside the five-minute grace), a
  `pending` invoice still payable, a `done` invoice, and an `expired` invoice
  were all unchanged, with no stock change and no outbox message.
- **TOK-89-BE-07 — Return stock only once.** Passed. A second run selected
  nothing, and the stock and outbox count stayed the same.
- **TOK-89-BE-08 — Skip an invoice paid between selection and lock.** Passed. A
  query listener marked the invoice `done` right after the selection query. The
  run reported `skipped=1`, and the invoice stayed `done` with its stock
  unchanged.
- **TOK-89-BE-09 — Limit one run.** Passed. With `--limit=2`, the two invoices
  with the oldest deadlines expired and the newest stayed `pending`. `--limit=0`
  was rejected.
- **TOK-89-BE-10 — Wait for the migration.** Passed. With the column rolled
  back, the command printed a warning, returned success, and changed nothing.
- **TOK-89-BE-11 — Schedule the command.** Passed. The registered `Schedule`
  events contain exactly one `transaction:expire`, every minute
  (`* * * * *`) with `withoutOverlapping`.
- **TOK-89-BE-12 — Never pay an invoice expired during a payment.** Passed. The
  fake provider expired the invoice while answering success. The endpoint
  returned 400 `Nomor Virtual Account Ini Sudah Expired`, the invoice stayed
  `expired`, and one `critical` log was written. When the fake provider marked
  the invoice `done` instead, the endpoint returned success without a
  `critical` log. An invoice already `expired` was answered with
  `Nomor Virtual Account Tidak Ditemukan` without calling Xendit.
- **TOK-89-BE-13 — List expired transactions separately.** Passed. For an
  expired two-seller invoice, `status_filter=expired` returned two buyer rows
  and `counts.expired = 2`, while `pending_payment` and `waiting_seller` were
  empty. Each seller saw its own row under `expired` and nothing under
  `waiting_seller`. Empty responses now include `expired: 0`.
- **TOK-89-BE-14 — Verify on PostgreSQL.** Passed. The opt-in
  `PostgresTransactionExpiryLockingTest` held the invoice row locked from a
  second connection: the run waited for the one-second lock timeout, reported
  `skipped=1`, and left the invoice `pending` with its stock unchanged. With a
  UTC session, an invoice six minutes past its deadline expired and one two
  minutes past it did not. `SUM` over `transaction_products.total` is `numeric`
  on PostgreSQL, so PDO returns a string; the service casts it.
- **TOK-89-BE-15 — Prove the safeguards with negative checks.** Passed. Each
  change was made temporarily and reverted:
  - removing the status re-check after the lock failed BE-08;
  - ignoring the grace period failed BE-06;
  - an unconditional `done` update in the payment simulation failed BE-12.
- **TOK-89-BE-16 — Readability pass.** Passed. The `beberes` pass wrapped lines
  over 100 characters, split one aggregate `selectRaw`, added step comments to
  one test, and renamed the payment helper to
  `respondToClosedInvoicePayment` because it also returns success. The suites
  returned the same results before and after.
- **TOK-89-BE-17 — Check the full suites.** Passed. SQLite in memory: 437
  passed, 7 skipped, 5,523 assertions (baseline 422 passed, 7 skipped).
  PostgreSQL 16.13: 444 passed, 5,547 assertions, both with the default
  Asia/Jakarta session and with `PGTZ=UTC`. The opt-in PostgreSQL tests
  `PostgresTransactionExpiryLockingTest`, `PostgresWithdrawalClaimTest`,
  `PostgresSaldoLockingTest`, and `PostgresTransactionApprovalLockingTest`
  passed. `composer analyse` and `vendor/bin/pint --test` passed.

## Local Coverage

The checks ran with PHP 8.3.31 in the backend checkout. PostgreSQL used a
temporary cluster in a scratch directory, reachable only on loopback, with the
disposable database `ecommerce_testing`.

The only requests to Xendit were the probe in TOK-89-BE-01, against the local
Test Mode business. The tests used Mockery or Guzzle `MockHandler`.

Not covered locally:

- A real overlap between `transaction:expire` and a payment simulation. The
  tests interleave them with a query listener and a held lock, not two live
  processes.
- A simulation that Xendit processed but whose answer was lost still leaves the
  invoice `pending`, and it will now be expired and its stock returned. Only the
  FVA paid webhook can fix this; it is out of scope.
- The browser flow is covered by the frontend QA for TOK-89.
