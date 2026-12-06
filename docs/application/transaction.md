# Transaction

This document explains the current transaction feature from the backend side.

The goal is to document the shared transaction API used by buyer and seller pages, including filters, status mapping, pagination, seller approval, and the data returned to the frontend.

## Purpose

The transaction API lets authenticated buyers and sellers read transaction rows that belong to their account and lets sellers approve paid transactions.

Current supported actions:

- Load transaction rows for buyer or seller.
- Filter rows by transaction status.
- Search rows by invoice, transaction number, user name, seller company name, payment name, or product name.
- Filter rows by transaction date range.
- Sort rows by newest or oldest transaction date.
- Paginate transaction rows.
- Return status counts for transaction tabs.
- Return product rows for each transaction row.
- Return buyer and seller display names.
- Return seller company name when available.
- Let sellers mark waiting transactions as completed and receive income saldo.

## Main Files

- `routes/api.php`
  Defines transaction API routes inside the Clerk-authenticated group.

- `app/Http/Controllers/TransactionController.php`
  Handles request authentication, query parameter collection, transaction response shape, and seller approval.

- `app/Services/TransactionService.php`
  Builds the transaction query, applies user type filters, applies search/date/status filters, paginates results, maps date formatting, loads transaction products, approves seller transactions, and transfers seller saldo.

- `app/Models/TransactionInvoice.php`
  Stores invoice-level payment status, payment method, virtual account, buyer address, expiry date, and total invoice price.

- `app/Models/TransactionUser.php`
  Stores seller-specific transaction groups under an invoice.

- `app/Models/TransactionProduct.php`
  Stores purchased products inside each seller transaction group.

- `app/Models/SaldoUser.php`
  Stores seller saldo after seller approval.

- `app/Models/SaldoHistory.php`
  Stores seller saldo history records after seller approval.

## Routes

All transaction routes are inside the Clerk-authenticated API group.

```text
GET  /api/transaction
POST /api/transaction/approved
```

## Load Transactions

`GET /api/transaction`

Required query parameter:

- `user_type`: must be `buyer` or `seller`.

Optional query parameters:

- `status_filter`: `all`, `paid`, `pending_payment`, `waiting_seller`, `done`, or `expired`.
- `search`: text search keyword.
- `sort`: `newest` or `oldest`.
- `page`: page number.
- `per_page`: page size. The backend clamps this between `1` and `20`.
- `date_from`: optional `YYYY-MM-DD` start date.
- `date_to`: optional `YYYY-MM-DD` end date.

### Filter Type Validation

Authentication and the local user existence check run before filter validation.
The read endpoint validates these request types before calling the transaction service:

- `user_type`, `status_filter`, `search`, `sort`, `date_from`, and `date_to`:
  nullable strings. Arrays, objects, booleans, and numbers are rejected.
- `page` and `per_page`: nullable numeric values. Numbers and numeric strings,
  including decimals, are accepted and retain the service's integer casts and
  pagination bounds. Arrays, objects, booleans, and nonnumeric text are rejected.

Invalid types return HTTP `422` with a field-keyed error map:

```json
{
  "status": "error",
  "message": {
    "search": ["The search field must be a string."]
  }
}
```

Missing or null optional fields retain their existing defaults. The global
request middleware trims strings and converts empty strings to null.
Validation checks types without adding enum or date-format restrictions:

- Missing, empty, null, or unknown string `user_type` still returns the service's
  HTTP `400` business error. A compound or non-string `user_type` returns `422`.
- Unknown string `status_filter` leaves status filtering unapplied.
- Only `oldest` selects ascending order; other string sort values use newest first.
- String dates that do not match the existing `YYYY-MM-DD` check are ignored.

This validation applies only to `GET /api/transaction`. Seller approval retains
its existing request handling.

Request example:

```text
GET /api/transaction?user_type=buyer&status_filter=paid&search=bca&sort=newest&page=1&per_page=5&date_from=2026-06-01&date_to=2026-06-30
```

High-level behavior:

1. Reads the authenticated user id.
2. Validates that the authenticated user exists.
3. Validates filter types, then validates the `user_type` value in `TransactionService::getTransaction()`.
4. Builds a base query from `transaction_users`.
5. Joins `transaction_invoices`.
6. Joins buyer and seller users.
7. Left joins seller companies.
8. Applies buyer or seller ownership filter.
9. Applies search and date filters.
10. Builds status counts from the filtered base query. For buyer `pending_payment`, the count uses distinct invoices because one payment can cover several seller rows.
11. Applies selected status filter.
12. Sorts by `transaction_users.created_at`.
13. Paginates the rows.
14. Formats transaction and expiry dates in `Asia/Jakarta`.
15. Loads products for each transaction row.
16. Returns transactions, counts, and pagination metadata.

## Response Shape

Successful response:

```json
{
  "status": "success",
  "transactions": [],
  "counts": {
    "all": 0,
    "paid": 0,
    "pending_payment": 0,
    "waiting_seller": 0,
    "done": 0,
    "expired": 0
  },
  "pagination": {
    "current_page": 1,
    "last_page": 1,
    "per_page": 5,
    "total": 0,
    "from": 0,
    "to": 0
  }
}
```

Each transaction row includes:

- `id`: `transaction_users.id`.
- `invoice_status`: `transaction_invoices.status`.
- `invoice_id`: `transaction_invoices.id`.
- `transaction_status`: `transaction_users.status`.
- `transaction_number`: seller transaction number.
- `buyer_name`: buyer user name.
- `seller_name`: seller company name when available, otherwise seller user name.
- `payment_name`: invoice payment display name.
- `payment_account`: buyer-only virtual account number.
- `transaction_date`: formatted transaction date.
- `kurir_type`: shipping courier.
- `kurir_estimate`: shipping estimate.
- `kurir_price`: shipping price for the seller transaction row.
- `product_price`: product subtotal for the seller transaction row.
- `noted`: buyer note for the seller transaction row.
- `alamat_buyer`: buyer address snapshot.
- `total_price`: total harga yang ditampilkan untuk row tersebut. Pada row reguler per toko nilainya adalah subtotal produk ditambah ongkir toko; pada invoice pending buyer yang dikelompokkan nilainya adalah total invoice.
- `expired_at`: formatted payment expiry date.
- `products`: purchased product rows.

### Buyer Pending Invoice Shape

For `user_type=buyer&status_filter=pending_payment`, an invoice covering more than one seller is returned as one row per invoice rather than one row per seller transaction. The invoice row keeps the payment fields above and adds:

- `packages`: every seller transaction covered by the invoice, including its seller display name, products, courier, shipping price, estimate, note, and product subtotal.

Search and date filtering decide whether an invoice is included. Once one package matches, the API returns every package belonging to that invoice so the buyer can inspect the complete bill. A pending invoice that covers only one seller keeps the regular transaction row shape. This grouped shape is limited to buyer pending payments; buyer paid/waiting/completed responses and all seller responses remain one row per seller transaction, with each buyer row showing that seller package's product subtotal plus shipping price.

`payment_account` is only selected for buyer responses.

## Status Mapping

The API supports these status filters:

```text
all
  -> no status condition

paid
  -> transaction_invoices.status = done

pending_payment
  -> transaction_invoices.status = pending

waiting_seller
  -> transaction_invoices.status = done
  -> transaction_users.status = approved_seller

done
  -> transaction_invoices.status = done
  -> transaction_users.status = done

expired
  -> transaction_invoices.status = expired
```

Frontend buyer `Semua` currently sends `paid`, so pending payments are not mixed into the default paid transaction history.

`expired` is history, not a payment queue, so it returns one row per seller
transaction with normal pagination, and `counts.expired` counts those rows. Only
`pending_payment` groups a buyer's rows by invoice. An expired invoice keeps
`transaction_users.status = approved_seller`, so the invoice status is the only
thing that separates it from a paid order waiting for the seller.

## Invoice Expiry

Checkout reduces product stock before payment and gives the invoice an
`expired_at` deadline, the next full hour about 24 hours later. Before TOK-89
nothing acted on that deadline: an unpaid invoice stayed `pending` and its stock
was never returned.

`php artisan transaction:expire {--limit=}` runs every minute through the
scheduler (`withoutOverlapping(10)`), implemented by
`app/Services/TransactionExpiryService.php`:

1. Skips with a warning while `transaction_invoices.stock_restored_at` does not
   exist. Deploy does not run migrations; without this guard the scheduler could
   return stock for old invoices before the migration marks them.
2. Selects up to `transaction.expire_batch_size` (20) `pending` invoices whose
   `expired_at` is older than `transaction.expire_grace_minutes` (5), oldest
   first. The cutoff uses the PHP clock in Asia/Jakarta, like `expired_at`.
3. Since TOK-90, asks the Xendit Transactions API about each VA invoice before
   expiring it, without holding a lock during the request:
   - paid: the invoice becomes `done` through
     `VirtualAccountPaymentService::applyPaid()`, and its stock is not returned;
   - unknown (timeout, 5xx, 4xx, pending payment, or another unusable answer):
     the invoice waits for the next run;
   - unpaid: the invoice continues to the next step.
4. For each unpaid invoice, in its own database transaction:
   - locks the invoice row and re-checks that it is still `pending` and due;
   - adds the summed `transaction_products.total` back to each product's stock
     with an atomic increment, including soft-deleted products;
   - records a buyer catalog sync in the outbox with source
     `transaction.expired_stock_restored`;
   - sets `status = expired` and `stock_restored_at`.

A failure is logged as `error` and the invoice is retried on the next run;
other invoices in the batch continue. The re-check after the lock means a second
run, or a payment that finished first, never returns the stock twice.

The command prints `selected`, `expired`, `skipped` (changed after selection),
`paid` (found paid at Xendit), and `unconfirmed` (no usable Xendit answer).

The grace period covers the payment simulation, which checks `expired_at` before
calling Xendit and then waits up to 25 seconds for an answer. The check before
expiry uses the Transactions API, because the virtual account endpoints show a
paid and an expired virtual account the same way; see
[Xendit](integrations/xendit.md#checks-before-expiry).

Invoices that were already past their deadline when migration
`2026_11_29_000001_add_stock_restored_at_to_transaction_invoices_table` ran were
marked `expired` without returning stock and keep a null `stock_restored_at`.
Sellers set stock as an absolute number, so returning it could exceed the
physical goods of a seller who had already corrected it.

## Search

Search applies to:

- `transaction_invoices.id`
- `transaction_users.transaction_number`
- `buyer_users.name`
- `seller_users.name`
- `seller_companies.name`
- `transaction_invoices.payment_name`
- related `products.name`

The product search uses `whereExists` on `transaction_products` joined to `products`.

## Date Filter

Date filtering applies to `transaction_users.created_at`.

Accepted date format:

```text
YYYY-MM-DD
```

Invalid date strings are ignored.

Rules:

- valid `date_from` applies `whereDate(transaction_users.created_at, >= date_from)`;
- valid `date_to` applies `whereDate(transaction_users.created_at, <= date_to)`;
- empty values mean all dates.

## Pagination

`TransactionService::getTransaction()` uses Laravel pagination.

Rules:

- default `per_page` is `5`;
- minimum `per_page` is `1`;
- maximum `per_page` is `20`;
- default page is `1`;
- page values below `1` are normalized to `1`.

Numeric pagination inputs are cast to integers before these bounds apply;
for example, `page=1.9` becomes `1`, and `per_page=30.5` is capped at `20`.
Nonnumeric pagination input returns `422` at the read endpoint.

The buyer frontend sends a larger page size for `pending_payment`, but does not render pagination for that action queue.

## Seller Approval

`POST /api/transaction/approved`

Required body data:

- `transaction_user_id`: transaction row being approved, as a string.
- `user_type`: must be exactly the string `seller`.

High-level behavior:

1. Reads the authenticated seller and checks that the local user still exists.
2. Rejects unauthenticated or deleted users with `401`.
3. Rejects every `user_type` other than the string `seller` with `400`,
   including the JSON boolean `true`.
4. Rejects a nonempty `transaction_user_id` that is not a string, such as an
   array, number, or boolean, with `422` and
   `{"status":"error","message":"Transaction User ID Must Be A String"}`.
5. Rejects a missing, null, blank, or falsy `transaction_user_id` (`false`, `0`,
   `"0"`, `[]`) with `400`.
6. Calls `TransactionService::approveSellerTransaction()`, which runs steps 7-10
   in one database transaction.
7. Locks the `transaction_users` row owned by the seller with
   `status = approved_seller` (`FOR UPDATE`). Missing rows, rows owned by another
   seller, and rows that are no longer `approved_seller` receive `404`.
8. Rejects the row with `400` when its invoice is not `done` or it has no
   invoice:

   ```json
   {"status":"error","message":"Transaksi Belum Dibayar Pembeli"}
   ```

9. Updates the transaction row status to `done`.
10. Credits the product price to the seller's income through
    `TransactionService::transferSaldo()`.
11. Returns refreshed transactions, counts, and pagination.

All rejections happen before the transaction row or balance changes. The
identifier is not checked for UUID format. A non-UUID string still reaches the
query, where PostgreSQL rejects it with SQLSTATE `22P02` and the endpoint
returns HTTP `500`.

Payment check: checkout creates `transaction_users` rows with the default
status `approved_seller` while the invoice is still `pending`. The endpoint
therefore checks the invoice itself. Hiding the approve button in the frontend
does not stop a direct API call. The invoice is read without a lock because its
writers only move it out of `pending`: `VirtualAccountPaymentService::applyPaid()`
(called by the FVA paid webhook, `transaction:check-payment`, and the check
before expiry) to `done`, and `transaction:expire` to `expired`. Neither moves a
`done` invoice, and an `expired` invoice never becomes `done` (a late payment is
returned to the buyer's balance instead), so an expired invoice can never be
approved.

Concurrency: the transaction row stays locked until the status and the credit
commit. A second approval of the same row waits, then re-reads the row as
`done` and receives `404` without a credit. When the credit fails, the status
update rolls back with it, the row stays `approved_seller`, and the seller can
approve again; the request ends as HTTP `500`. The credit locks the seller's
`saldo_users` row after the transaction row, so it cannot overwrite a
concurrent withdrawal deduction. A seller's first credit creates that row
before locking it, so two concurrent approvals of different rows for a new
seller both succeed. See
[Balance](settings/balance.md#post-apisaldo-withdraw). SQLite ignores the lock
clauses; the opt-in
`tests/Integration/PostgresTransactionApprovalLockingTest.php` verifies the
wait on PostgreSQL.

Seller income uses `transaction_users.product_price`, not invoice total price, because the buyer invoice total can include shipping and other invoice-level amounts.

## Display Name Rule

The backend returns both buyer and seller display names:

- `buyer_name` uses `users.name` from the buyer account.
- `seller_name` uses `companies.name` when available.
- `seller_name` falls back to the seller `users.name` when no company name exists.

This lets buyer pages show a seller/company identity, while seller pages show the buyer identity.

## Xendit Relationship

Transaction rows are created by the checkout flow after a Xendit virtual account is created.

The transaction read API does not receive Xendit events itself. Since TOK-90 the invoice becomes `done` through the FVA paid webhook, with `transaction:check-payment` and the check before `transaction:expire` as the safety net. The payment simulation endpoint no longer changes the invoice. See [Xendit](integrations/xendit.md#webhooks).

## Known Decisions

- Buyer and seller transaction reads share one endpoint, controlled by `user_type`.
- Filters, search, sort, date range, and pagination are backend-side.
- The default buyer history should show paid transaction rows only.
- Pending payment is treated as a buyer action queue, not ordinary history.
- Seller approval is a direct status transition from `approved_seller` to `done`, allowed only after the invoice is `done`.
- Seller saldo transfer happens during seller approval, in the same database transaction as the status change.
