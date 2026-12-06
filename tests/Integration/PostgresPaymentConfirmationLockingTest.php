<?php

namespace Tests\Integration;

use App\Models\TransactionInvoice;
use App\Models\User;
use App\Models\XenditWebhookEvent;
use App\Services\VirtualAccountPaymentService;
use App\Services\XenditWebhookRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Verifies the TOK-90 exactly-once gates wait for a concurrent path on PostgreSQL.
 *
 * A second connection plays the path that arrived first (webhook, payment check cron, or the
 * check before expiry) and has not committed yet. The application connection gives up after a
 * short lock timeout, so the test can see which query waited. A gate that did not wait would
 * read the old state at once and apply the same payment or webhook a second time.
 */
class PostgresPaymentConfirmationLockingTest extends TestCase
{
    use DatabaseMigrations;

    private const HOLDER_CONNECTION = 'payment_lock_holder';

    // Short enough to fail fast; a gate that does not wait returns long before it expires.
    private const LOCK_TIMEOUT = '1s';

    // PostgreSQL SQLSTATE lock_not_available, raised when lock_timeout expires.
    private const LOCK_NOT_AVAILABLE = '55P03';

    private const INVOICE_PRICE = 25000;

    private const PAYMENT_WINDOW_HOURS = 24;

    private TransactionInvoice $invoice;

    private ?Connection $holder = null;

    /**
     * Creates a committed pending invoice and opens a second connection with a bounded wait.
     *
     * @return void Skips on drivers other than PostgreSQL and refuses non-test databases.
     *
     * @throws RuntimeException When the PostgreSQL database name does not look disposable.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // --- step 1 - Refuse a non-disposable PostgreSQL database - start ---
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL payment lock test requires DB_CONNECTION=pgsql.');
        }

        $database = basename((string) DB::connection()->getDatabaseName());

        if (preg_match('/(?:^|[_\-.])test(?:ing)?(?:$|[_\-.])/i', $database) !== 1) {
            throw new RuntimeException(
                'PostgreSQL payment lock test requires a database name containing test/testing.'
            );
        }
        // --- step 1 - Refuse a non-disposable PostgreSQL database - end ---

        // --- step 2 - Create the pending invoice - start ---
        // DatabaseMigrations commits rows, so the second connection can see and lock them.
        $buyer = User::factory()->create();
        $expiredAt = CarbonImmutable::now()->addHours(self::PAYMENT_WINDOW_HOURS);

        $this->invoice = TransactionInvoice::create([
            'user_id_buyer' => $buyer->id,
            'payment_method' => 'va',
            'payment_slug' => 'bca',
            'payment_name' => 'BCA Virtual Account',
            'payment_account' => '381659999000004',
            'payment_reference' => 'va-bca-'.Str::lower((string) Str::ulid()),
            'price' => self::INVOICE_PRICE,
            'status' => TransactionInvoice::STATUS_PENDING,
            'expired_at' => $expiredAt->format('Y-m-d H:i:s'),
        ]);
        // --- step 2 - Create the pending invoice - end ---

        // --- step 3 - Open the second connection with a bounded wait - start ---
        // Without the timeout, a correct gate would hang the application connection until
        // PHPUnit or the shell stops the run.
        config([
            'database.connections.'.self::HOLDER_CONNECTION => config('database.connections.pgsql'),
        ]);

        $this->holder = DB::connection(self::HOLDER_CONNECTION);
        $this->holder->beginTransaction();

        DB::statement("SET lock_timeout = '".self::LOCK_TIMEOUT."'");
        // --- step 3 - Open the second connection with a bounded wait - end ---
    }

    /**
     * Releases the second connection before DatabaseMigrations rolls the schema back.
     *
     * @return void The held lock never blocks the schema rollback.
     */
    protected function tearDown(): void
    {
        if ($this->holder !== null) {
            $this->holder->rollBack();
            DB::purge(self::HOLDER_CONNECTION);
        }

        parent::tearDown();
    }

    /**
     * A second confirmation waits for the invoice another path is still applying.
     *
     * @return void Fails when the confirmation reads the invoice without waiting.
     */
    public function test_payment_confirmation_waits_for_the_invoice_row_lock(): void
    {
        // --- step 1 - Lock the invoice like a confirmation in progress - start ---
        $this->holder?->table('transaction_invoices')
            ->where('id', $this->invoice->id)
            ->lockForUpdate()
            ->first();
        // --- step 1 - Lock the invoice like a confirmation in progress - end ---

        // --- step 2 - Apply the same payment from the application connection - start ---
        $exception = $this->captureQueryException(
            fn () => app(VirtualAccountPaymentService::class)->applyPaid(
                (string) $this->invoice->payment_reference,
                self::INVOICE_PRICE,
                'payment-1',
                VirtualAccountPaymentService::SOURCE_PAYMENT_CHECK,
            ),
        );
        // --- step 2 - Apply the same payment from the application connection - end ---

        // --- step 3 - Check the wait and the unchanged invoice - start ---
        $this->assertNotNull($exception);
        $this->assertSame(self::LOCK_NOT_AVAILABLE, $exception->getCode());
        $this->assertStringContainsString('from "transaction_invoices"', $exception->getSql());
        $this->assertStringEndsWith('for update', $exception->getSql());
        $this->assertSame(TransactionInvoice::STATUS_PENDING, $this->invoice->fresh()?->status);
        // --- step 3 - Check the wait and the unchanged invoice - end ---
    }

    /**
     * A redelivered webhook waits for the uncommitted claim of the same `webhook-id`.
     *
     * @return void Fails when the second delivery runs its handler without waiting.
     */
    public function test_webhook_claim_waits_for_an_uncommitted_claim_of_the_same_id(): void
    {
        // --- step 1 - Claim the webhook from the second connection - start ---
        $timestamp = now();

        $this->holder?->table('xendit_webhook_events')->insert([
            'id' => (string) Str::orderedUuid(),
            'webhook_id' => 'webhook-1',
            'event_type' => XenditWebhookEvent::TYPE_VIRTUAL_ACCOUNT_PAID,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        // --- step 1 - Claim the webhook from the second connection - end ---

        // --- step 2 - Deliver the same webhook again - start ---
        $handlerRuns = 0;
        $exception = $this->captureQueryException(
            fn () => app(XenditWebhookRecorder::class)->process(
                'webhook-1',
                XenditWebhookEvent::TYPE_VIRTUAL_ACCOUNT_PAID,
                null,
                null,
                function () use (&$handlerRuns): string {
                    $handlerRuns++;

                    return 'paid';
                },
            ),
        );
        // --- step 2 - Deliver the same webhook again - end ---

        // --- step 3 - Check the wait and the skipped handler - start ---
        $this->assertNotNull($exception);
        $this->assertSame(self::LOCK_NOT_AVAILABLE, $exception->getCode());
        $this->assertStringContainsString(
            'insert into "xendit_webhook_events"',
            $exception->getSql(),
        );
        $this->assertSame(0, $handlerRuns);
        // --- step 3 - Check the wait and the skipped handler - end ---
    }

    /**
     * Runs an action that is expected to fail with a database error.
     *
     * @param  callable(): mixed  $action  Work started while the other path holds its lock.
     *
     * @return QueryException|null The database error, or null when the action finished.
     */
    private function captureQueryException(callable $action): ?QueryException
    {
        try {
            $action();
        } catch (QueryException $exception) {
            return $exception;
        }

        return null;
    }
}
