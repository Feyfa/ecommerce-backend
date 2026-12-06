<?php

namespace Tests\Feature;

use App\Models\TransactionInvoice;
use App\Models\User;
use App\Services\XenditService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as HttpStatus;
use Tests\TestCase;
use Throwable;

/**
 * Verifies `transaction:check-payment`: which pending invoices it asks Xendit about, and how a
 * paid, unpaid, or unanswered lookup is applied.
 */
class TransactionPaymentCheckCommandTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_05_000004_add_payment_check_schedule_to_'
        .'transaction_invoices_table.php';

    // Fixed start so every schedule assertion compares exact times.
    private const START_TIME = '2026-12-05 10:00:00';

    private const INVOICE_PRICE = 25000;

    // Shipped schedule: first check 30 minutes after checkout, then hourly.
    private const FIRST_CHECK_MINUTES = 30;

    private const LATER_CHECK_MINUTES = 60;

    // Invoices in these tests stay payable for a day, like checkout.
    private const PAYMENT_WINDOW_HOURS = 24;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> Lookups sent. */
    private array $lookups = [];

    /**
     * Freezes time and starts without provider answers.
     *
     * @return void Any unexpected lookup fails on the empty queue instead of reaching Xendit.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::START_TIME));
        $this->useLookupAnswers([]);
    }

    /* ========== PROVIDER ANSWERS START ========== */

    /**
     * A paid answer completes an invoice whose webhook never arrived.
     *
     * @return void Fails when the paid invoice stays pending.
     */
    public function test_paid_answer_completes_the_invoice(): void
    {
        // --- step 1 - Answer that the invoice is paid - start ---
        $invoice = $this->createPendingInvoice();

        $this->useLookupAnswers([$this->transactionsResponse('SUCCESSFUL', $invoice)]);
        $this->travel(self::FIRST_CHECK_MINUTES)->minutes();
        // --- step 1 - Answer that the invoice is paid - end ---

        // --- step 2 - Run the check - start ---
        $this->artisan('transaction:check-payment')
            ->expectsOutputToContain('claimed=1 paid=1 unpaid=0 unknown=0 other=0')
            ->assertSuccessful();
        // --- step 2 - Run the check - end ---

        // --- step 3 - Check the invoice is paid - start ---
        $invoice->refresh();

        $this->assertSame(TransactionInvoice::STATUS_DONE, $invoice->status);
        $this->assertSame('f68-payment-1', $invoice->provider_payment_id);
        // --- step 3 - Check the invoice is paid - end ---
    }

    /**
     * An unpaid answer keeps the invoice pending and schedules the next hourly check.
     *
     * @return void Fails when the invoice changes or the schedule is wrong.
     */
    public function test_unpaid_answer_schedules_the_next_check(): void
    {
        // --- step 1 - Check an unpaid invoice - start ---
        $invoice = $this->createPendingInvoice();

        $this->useLookupAnswers([$this->emptyTransactionsResponse()]);
        $this->travel(self::FIRST_CHECK_MINUTES)->minutes();
        $this->runCheck();
        // --- step 1 - Check an unpaid invoice - end ---

        // --- step 2 - Check the invoice waits for the next hourly check - start ---
        $invoice->refresh();
        $checkedAt = CarbonImmutable::now();

        $this->assertSame(TransactionInvoice::STATUS_PENDING, $invoice->status);
        $this->assertSame(1, $invoice->payment_check_attempts);
        $this->assertEquals(
            $checkedAt->addMinutes(self::LATER_CHECK_MINUTES)->format('Y-m-d H:i:s'),
            CarbonImmutable::parse($invoice->next_payment_check_at)->format('Y-m-d H:i:s'),
        );
        // --- step 2 - Check the invoice waits for the next hourly check - end ---
    }

    /**
     * A lookup without a usable answer leaves the invoice for the next scheduled check.
     *
     * @return void Fails when a timeout changes the invoice or skips the schedule.
     */
    public function test_unanswered_lookup_keeps_the_invoice_pending(): void
    {
        // --- step 1 - Make the lookup time out - start ---
        $invoice = $this->createPendingInvoice();
        $timeout = new ConnectException(
            'cURL error 28: Operation timed out',
            new Request('GET', 'https://api.xendit.co/transactions'),
            null,
            ['errno' => 28, 'error' => 'Operation timed out'],
        );

        $this->useLookupAnswers([$timeout]);
        $this->travel(self::FIRST_CHECK_MINUTES)->minutes();
        // --- step 1 - Make the lookup time out - end ---

        // --- step 2 - Run the check - start ---
        $this->artisan('transaction:check-payment')
            ->expectsOutputToContain('unknown=1')
            ->assertSuccessful();
        // --- step 2 - Run the check - end ---

        // --- step 3 - Check the invoice is still pending - start ---
        $invoice->refresh();

        $this->assertSame(TransactionInvoice::STATUS_PENDING, $invoice->status);
        $this->assertSame(1, $invoice->payment_check_attempts);
        // --- step 3 - Check the invoice is still pending - end ---
    }

    /* ========== PROVIDER ANSWERS END ========== */

    /* ========== INVOICE SELECTION START ========== */

    /**
     * Fresh, already paid, and overdue invoices are not asked about.
     *
     * @return void Fails when any lookup is sent.
     */
    public function test_only_due_pending_invoices_are_checked(): void
    {
        // --- step 1 - Create invoices that must be left alone - start ---
        // Overdue invoices belong to `transaction:expire`, which asks Xendit itself.
        $this->createPendingInvoice(expiresInHours: 0);
        $paid = $this->createPendingInvoice();
        $paid->forceFill(['status' => TransactionInvoice::STATUS_DONE])->save();

        $this->travel(self::FIRST_CHECK_MINUTES)->minutes();
        $fresh = $this->createPendingInvoice();
        // --- step 1 - Create invoices that must be left alone - end ---

        // --- step 2 - Run the check - start ---
        $this->artisan('transaction:check-payment')
            ->expectsOutputToContain('claimed=0')
            ->assertSuccessful();
        // --- step 2 - Run the check - end ---

        // --- step 3 - Check nothing was looked up - start ---
        $this->assertCount(0, $this->lookups);
        $this->assertSame(0, $fresh->refresh()->payment_check_attempts);
        // --- step 3 - Check nothing was looked up - end ---
    }

    /**
     * One run asks about no more invoices than the limit.
     *
     * @return void Fails when the limit is exceeded.
     */
    public function test_one_run_checks_at_most_the_limit(): void
    {
        // --- step 1 - Create three due invoices - start ---
        $this->createPendingInvoice();
        $this->createPendingInvoice();
        $this->createPendingInvoice();
        // --- step 1 - Create three due invoices - end ---

        // --- step 2 - Run with a limit of two - start ---
        $this->useLookupAnswers([
            $this->emptyTransactionsResponse(),
            $this->emptyTransactionsResponse(),
        ]);
        $this->travel(self::FIRST_CHECK_MINUTES)->minutes();
        $this->runCheck(['--limit' => 2]);
        // --- step 2 - Run with a limit of two - end ---

        $this->assertCount(2, $this->lookups);
    }

    /**
     * A limit that is not a positive integer is rejected before anything is claimed.
     *
     * @return void Fails when the command accepts a zero limit.
     */
    public function test_invalid_limit_is_rejected(): void
    {
        $this->artisan('transaction:check-payment', ['--limit' => '0'])
            ->assertExitCode(Command::INVALID);
    }

    /**
     * The command is skipped, not failed, while the migration has not run yet.
     *
     * @return void Fails when the scheduler would error between deploy and migrate.
     */
    public function test_check_is_skipped_until_the_migration_runs(): void
    {
        $this->loadMigration()->down();

        $this->artisan('transaction:check-payment')
            ->expectsOutputToContain('the check was skipped')
            ->assertSuccessful();

        $this->loadMigration()->up();
    }

    /* ========== INVOICE SELECTION END ========== */

    /* ========== SCHEDULER START ========== */

    /**
     * The check is scheduled every minute with overlap protection.
     *
     * @return void Fails when the schedule is missing or can overlap.
     */
    public function test_scheduler_runs_the_check_every_minute_without_overlap(): void
    {
        // --- step 1 - Find the payment check schedule - start ---
        $events = array_filter(
            app(Schedule::class)->events(),
            fn (Event $event): bool => str_contains(
                (string) $event->command,
                'transaction:check-payment',
            ),
        );

        $this->assertCount(1, $events);
        // --- step 1 - Find the payment check schedule - end ---

        // --- step 2 - Check its frequency and overlap guard - start ---
        $event = array_values($events)[0];

        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        // --- step 2 - Check its frequency and overlap guard - end ---
    }

    /* ========== SCHEDULER END ========== */

    /* ========== TEST HELPERS START ========== */

    /**
     * Creates a pending VA invoice with a unique payment reference.
     *
     * @param  int  $expiresInHours  Hours until the payment deadline; 0 means already overdue.
     *
     * @return TransactionInvoice Pending invoice created now.
     */
    private function createPendingInvoice(
        int $expiresInHours = self::PAYMENT_WINDOW_HOURS,
    ): TransactionInvoice {
        $buyer = User::factory()->create();
        $expiredAt = CarbonImmutable::now()->addHours($expiresInHours);

        return TransactionInvoice::create([
            'user_id_buyer' => $buyer->id,
            'payment_method' => 'va',
            'payment_slug' => 'bca',
            'payment_name' => 'BCA Virtual Account',
            'payment_account' => '381659999000002',
            'payment_reference' => 'va-bca-'.Str::lower((string) Str::ulid()),
            'price' => self::INVOICE_PRICE,
            'status' => TransactionInvoice::STATUS_PENDING,
            'expired_at' => $expiredAt->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Builds a Transactions API answer with one payment row for the invoice.
     *
     * @param  string  $status  Transaction status, `SUCCESSFUL` as seen in the probe.
     * @param  TransactionInvoice  $invoice  Invoice whose reference the row carries.
     *
     * @return Response HTTP 200 list envelope.
     */
    private function transactionsResponse(string $status, TransactionInvoice $invoice): Response
    {
        $row = [
            'product_id' => 'f68-payment-1',
            'type' => 'PAYMENT',
            'status' => $status,
            'channel_category' => 'VIRTUAL_ACCOUNT',
            'reference_id' => $invoice->payment_reference,
            'amount' => self::INVOICE_PRICE,
        ];

        return new Response(HttpStatus::HTTP_OK, [], (string) json_encode([
            'has_more' => false,
            'data' => [$row],
            'links' => [],
        ]));
    }

    /**
     * Builds a Transactions API answer without rows, meaning the VA is unpaid.
     *
     * @return Response HTTP 200 empty list envelope.
     */
    private function emptyTransactionsResponse(): Response
    {
        return new Response(HttpStatus::HTTP_OK, [], '{"has_more":false,"data":[],"links":[]}');
    }

    /**
     * Replaces the Xendit client with queued answers and records each lookup.
     *
     * @param  list<Response|Throwable>  $answers  Responses or failures in request order.
     *
     * @return void The container resolves XenditService to this client.
     */
    private function useLookupAnswers(array $answers): void
    {
        $this->lookups = [];

        $handler = HandlerStack::create(new MockHandler($answers));
        $handler->push(Middleware::history($this->lookups));

        $this->instance(
            XenditService::class,
            new XenditService('test-key', new Client(['handler' => $handler])),
        );
    }

    /**
     * Runs the command and requires success.
     *
     * @param  array<string, mixed>  $options  Command options.
     *
     * @return void Fails when the command does not succeed.
     */
    private function runCheck(array $options = []): void
    {
        $this->artisan('transaction:check-payment', $options)->assertSuccessful();
    }

    /**
     * Loads the TOK-90 schedule migration.
     *
     * @return Migration Anonymous migration from the file.
     */
    private function loadMigration(): Migration
    {
        return require database_path(self::MIGRATION);
    }

    /* ========== TEST HELPERS END ========== */
}
