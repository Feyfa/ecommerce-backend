<?php

namespace Tests\Feature;

use App\Enums\WithdrawalStatus;
use App\Http\Middleware\VerifyXenditWebhookToken;
use App\Models\PaymentList;
use App\Models\PaymentUser;
use App\Models\SaldoHistory;
use App\Models\SaldoUser;
use App\Models\SaldoWithdrawal;
use App\Models\TransactionInvoice;
use App\Models\User;
use App\Models\XenditWebhookEvent;
use App\Services\VirtualAccountPaymentService;
use App\Services\WithdrawalService;
use App\Services\XenditWebhookRecorder;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Verifies the Xendit webhook foundation: token verification and exactly-once processing per
 * `webhook-id`.
 */
class XenditWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_TOKEN = 'local-webhook-token';

    // Test-only route behind the webhook middleware, so the guard is checked on its own.
    private const PROBE_PATH = '/_test/xendit-webhook';

    private const VA_PAID_PATH = '/api/webhook/virtual-accounts/paid';

    private const INVOICE_PRICE = 25000;

    private const EXTERNAL_ID = 'va-bca-buyer-20261205-webhook';

    private const DISBURSEMENT_PATH = '/api/webhook/disbursement/sent';

    private const STARTING_INCOME = 1000000;

    private const WITHDRAWAL_AMOUNT = 100000;

    // Seller of the last withdrawal held by holdWithdrawal().
    private string $sellerId = '';

    /**
     * Sets the webhook token and registers a probe route behind the webhook middleware.
     *
     * @return void Each test starts with a known token and no recorded webhooks.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['xendit.webhook_token' => self::WEBHOOK_TOKEN]);

        Route::post(self::PROBE_PATH, fn () => response()->json(['status' => 'ok']))
            ->middleware('xendit.webhook');
    }

    /* ========== TOKEN VERIFICATION START ========== */

    /**
     * A request with the configured token reaches the handler.
     *
     * @return void Fails when the probe route is not reached.
     */
    public function test_matching_callback_token_is_accepted(): void
    {
        $response = $this->postJson(self::PROBE_PATH, [], [
            'x-callback-token' => self::WEBHOOK_TOKEN,
        ]);

        $response->assertOk();
        $response->assertJson(['status' => 'ok']);
    }

    /**
     * A wrong or missing token is rejected before the handler runs.
     *
     * @return void Fails when either request gets past the middleware.
     */
    public function test_wrong_or_missing_callback_token_is_rejected(): void
    {
        $wrongToken = $this->postJson(self::PROBE_PATH, [], [
            'x-callback-token' => 'someone-else',
        ]);
        $missingToken = $this->postJson(self::PROBE_PATH);

        $wrongToken->assertUnauthorized();
        $missingToken->assertUnauthorized();
    }

    /**
     * An environment without a configured token rejects every webhook, even an empty header.
     *
     * @return void Fails when an unconfigured environment accepts a webhook.
     */
    public function test_empty_configured_token_rejects_every_webhook(): void
    {
        config(['xendit.webhook_token' => '']);

        $emptyHeader = $this->postJson(self::PROBE_PATH, [], ['x-callback-token' => '']);
        $anyHeader = $this->postJson(self::PROBE_PATH, [], ['x-callback-token' => 'anything']);

        $emptyHeader->assertUnauthorized();
        $anyHeader->assertUnauthorized();
    }

    /* ========== TOKEN VERIFICATION END ========== */

    /* ========== EXACTLY-ONCE PROCESSING START ========== */

    /**
     * The first delivery runs the handler and records its outcome.
     *
     * @return void Fails when the handler does not run once or the outcome is not stored.
     */
    public function test_first_delivery_runs_the_handler_and_records_the_outcome(): void
    {
        $runs = 0;

        $outcome = $this->recorder()->process(
            'webhook-1',
            XenditWebhookEvent::TYPE_VIRTUAL_ACCOUNT_PAID,
            'va-external-1',
            'payment-1',
            function () use (&$runs): string {
                $runs++;

                return 'paid';
            },
        );

        $this->assertSame('paid', $outcome);
        $this->assertSame(1, $runs);
        $this->assertDatabaseHas('xendit_webhook_events', [
            'webhook_id' => 'webhook-1',
            'event_type' => XenditWebhookEvent::TYPE_VIRTUAL_ACCOUNT_PAID,
            'external_id' => 'va-external-1',
            'provider_id' => 'payment-1',
            'outcome' => 'paid',
        ]);
    }

    /**
     * A repeated `webhook-id` is reported as a duplicate without running the handler again.
     *
     * @return void Fails when the second delivery runs the handler.
     */
    public function test_repeated_webhook_id_skips_the_handler(): void
    {
        $runs = 0;
        $handler = function () use (&$runs): string {
            $runs++;

            return 'paid';
        };

        $this->recorder()->process('webhook-1', 'virtual_account_paid', null, null, $handler);
        $second = $this->recorder()->process(
            'webhook-1',
            'virtual_account_paid',
            null,
            null,
            $handler,
        );

        $this->assertSame(XenditWebhookRecorder::OUTCOME_DUPLICATE, $second);
        $this->assertSame(1, $runs);
        $this->assertSame(1, XenditWebhookEvent::query()->count());
    }

    /**
     * A failed handler leaves no record, so Xendit's retry processes the event again.
     *
     * @return void Fails when the failed claim survives and blocks the retry.
     */
    public function test_failed_handler_rolls_back_the_claim_for_a_retry(): void
    {
        // --- step 1 - Fail the first delivery - start ---
        try {
            $this->recorder()->process(
                'webhook-1',
                'virtual_account_paid',
                null,
                null,
                function (): string {
                    throw new RuntimeException('database went away');
                },
            );

            $this->fail('The handler exception should reach the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('database went away', $exception->getMessage());
        }

        $this->assertSame(0, XenditWebhookEvent::query()->count());
        // --- step 1 - Fail the first delivery - end ---

        // --- step 2 - Retry the same webhook - start ---
        $retry = $this->recorder()->process(
            'webhook-1',
            'virtual_account_paid',
            null,
            null,
            fn (): string => 'paid',
        );

        $this->assertSame('paid', $retry);
        $this->assertSame(1, XenditWebhookEvent::query()->count());
        // --- step 2 - Retry the same webhook - end ---
    }

    /* ========== EXACTLY-ONCE PROCESSING END ========== */

    /* ========== FVA PAID WEBHOOK START ========== */

    /**
     * A verified FVA paid webhook marks the pending invoice as paid and records the event.
     *
     * @return void Fails when the invoice is not paid or the event is not recorded.
     */
    public function test_fva_paid_webhook_marks_the_invoice_paid(): void
    {
        $invoice = $this->createPendingInvoice();

        $response = $this->postVirtualAccountPaid('webhook-va-1', self::INVOICE_PRICE);

        $response->assertOk();
        $response->assertJson(['outcome' => VirtualAccountPaymentService::OUTCOME_PAID]);
        $this->assertSame(TransactionInvoice::STATUS_DONE, $invoice->refresh()->status);
        $this->assertSame('payment-va-1', $invoice->provider_payment_id);
        $this->assertDatabaseHas('xendit_webhook_events', [
            'webhook_id' => 'webhook-va-1',
            'external_id' => self::EXTERNAL_ID,
            'outcome' => VirtualAccountPaymentService::OUTCOME_PAID,
        ]);
    }

    /**
     * Xendit's retry with the same `webhook-id` is acknowledged without processing again.
     *
     * @return void Fails when the retry is processed a second time.
     */
    public function test_fva_paid_retry_is_acknowledged_as_duplicate(): void
    {
        $this->createPendingInvoice();

        $this->postVirtualAccountPaid('webhook-va-1', self::INVOICE_PRICE);
        $retry = $this->postVirtualAccountPaid('webhook-va-1', self::INVOICE_PRICE);

        $retry->assertOk();
        $retry->assertJson(['outcome' => XenditWebhookRecorder::OUTCOME_DUPLICATE]);
        $this->assertSame(1, XenditWebhookEvent::query()->count());
    }

    /**
     * A webhook with a wrong token never touches the invoice.
     *
     * @return void Fails when a forged webhook marks the invoice paid.
     */
    public function test_fva_paid_webhook_with_wrong_token_changes_nothing(): void
    {
        $invoice = $this->createPendingInvoice();

        $response = $this->postJson(
            self::VA_PAID_PATH,
            $this->virtualAccountPayload(self::INVOICE_PRICE),
            ['x-callback-token' => 'forged', 'webhook-id' => 'webhook-va-1'],
        );

        $response->assertUnauthorized();
        $this->assertSame(TransactionInvoice::STATUS_PENDING, $invoice->refresh()->status);
        $this->assertSame(0, XenditWebhookEvent::query()->count());
    }

    /**
     * A payload without the fields needed to find the invoice is rejected with 422.
     *
     * @return void Fails when an unusable payload is accepted.
     */
    public function test_fva_paid_webhook_with_unusable_payload_is_rejected(): void
    {
        $response = $this->postJson(
            self::VA_PAID_PATH,
            ['payment_id' => 'payment-va-1'],
            ['x-callback-token' => self::WEBHOOK_TOKEN, 'webhook-id' => 'webhook-va-1'],
        );

        $response->assertStatus(422);
        $this->assertSame(0, XenditWebhookEvent::query()->count());
    }

    /**
     * Webhook routes are not throttled by the per-IP `api` limiter.
     *
     * @return void Fails when Xendit's retries could be answered with 429.
     */
    public function test_webhook_routes_are_not_throttled(): void
    {
        // --- step 1 - Resolve middleware groups like a real request - start ---
        // The HTTP kernel registers the `api` group on the router. Without it the group stays
        // an unresolved name and the throttle check below would pass for any route.
        $this->app->make(HttpKernel::class);
        // --- step 1 - Resolve middleware groups like a real request - end ---

        // --- step 2 - Compare the webhook route with a normal API route - start ---
        $webhookMiddleware = $this->resolvedMiddleware(self::VA_PAID_PATH);
        $normalMiddleware = $this->resolvedMiddleware('/api/saldo-withdraw');
        $throttle = ThrottleRequests::class.':api';

        $this->assertContains($throttle, $normalMiddleware);
        $this->assertNotContains($throttle, $webhookMiddleware);
        $this->assertContains(VerifyXenditWebhookToken::class, $webhookMiddleware);
        // --- step 2 - Compare the webhook route with a normal API route - end ---
    }

    /* ========== FVA PAID WEBHOOK END ========== */

    /* ========== DISBURSEMENT WEBHOOK START ========== */

    /**
     * A COMPLETED webhook settles the withdrawal and keeps the balance deducted.
     *
     * @return void Fails when the withdrawal is not completed.
     */
    public function test_disbursement_completed_webhook_completes_the_withdrawal(): void
    {
        $withdrawal = $this->holdWithdrawal();

        $response = $this->postDisbursement('webhook-dis-1', $withdrawal->external_id, 'COMPLETED');

        $response->assertOk();
        $response->assertJson(['outcome' => WithdrawalStatus::COMPLETED->value]);
        $this->assertSame(WithdrawalStatus::COMPLETED, $withdrawal->refresh()->status);
        $this->assertSame('disb-1', $withdrawal->provider_disbursement_id);
        $this->assertIncome(self::STARTING_INCOME - self::WITHDRAWAL_AMOUNT);
    }

    /**
     * A FAILED webhook returns the balance once, even when Xendit sends it again.
     *
     * @return void Fails when the balance is not returned or is returned twice.
     */
    public function test_disbursement_failed_webhook_returns_the_balance_once(): void
    {
        // --- step 1 - Deliver the FAILED webhook twice with new webhook IDs - start ---
        // A manual resend from the dashboard is a new delivery, so only the withdrawal gate
        // stops the second refund here.
        $withdrawal = $this->holdWithdrawal();

        $this->postDisbursement('webhook-dis-1', $withdrawal->external_id, 'FAILED');
        $second = $this->postDisbursement('webhook-dis-2', $withdrawal->external_id, 'FAILED');
        // --- step 1 - Deliver the FAILED webhook twice with new webhook IDs - end ---

        // --- step 2 - Check the single refund - start ---
        $withdrawal->refresh();

        $second->assertOk();
        $this->assertSame(WithdrawalStatus::FAILED, $withdrawal->status);
        $this->assertSame('INVALID_DESTINATION', $withdrawal->failure_code);
        $this->assertIncome(self::STARTING_INCOME);
        $this->assertSame(1, SaldoHistory::where('type', 'withdrawal_refund')->count());
        // --- step 2 - Check the single refund - end ---
    }

    /**
     * A disbursement that is not ours is acknowledged without changing any balance.
     *
     * @return void Fails when an unknown external ID is not acknowledged.
     */
    public function test_disbursement_webhook_for_unknown_withdrawal_is_acknowledged(): void
    {
        $response = $this->postDisbursement(
            'webhook-dis-1',
            'dis-from-another-system',
            'COMPLETED',
        );

        $response->assertOk();
        $response->assertJson(['outcome' => 'not_found']);
    }

    /* ========== DISBURSEMENT WEBHOOK END ========== */

    /**
     * Sends a verified Disbursement webhook shaped like Xendit's documented example.
     *
     * @param  string  $webhookId  Value of the `webhook-id` header.
     * @param  string  $externalId  External ID of the withdrawal.
     * @param  string  $status  `COMPLETED` or `FAILED`.
     *
     * @return \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse> Endpoint response.
     */
    private function postDisbursement(string $webhookId, string $externalId, string $status)
    {
        $payload = [
            'id' => 'disb-1',
            'external_id' => $externalId,
            'user_id' => 'business-1',
            'amount' => self::WITHDRAWAL_AMOUNT,
            'bank_code' => 'BCA',
            'account_holder_name' => 'Pemilik Uji',
            'disbursement_description' => 'Tarik saldo',
            'status' => $status,
            'is_instant' => true,
        ];

        if ($status === 'FAILED') {
            $payload['failure_code'] = 'INVALID_DESTINATION';
        }

        return $this->postJson(self::DISBURSEMENT_PATH, $payload, [
            'x-callback-token' => self::WEBHOOK_TOKEN,
            'webhook-id' => $webhookId,
        ]);
    }

    /**
     * Holds a withdrawal through the real service, as the withdraw endpoint does.
     *
     * @return SaldoWithdrawal Processing withdrawal with its balance deducted.
     */
    private function holdWithdrawal(): SaldoWithdrawal
    {
        // --- step 1 - Create the seller balance and bank account - start ---
        $seller = User::factory()->create();
        $bank = PaymentList::create(['type' => 'withdrawal', 'slug' => 'bca', 'name' => 'BCA']);
        $account = PaymentUser::create([
            'user_id' => $seller->id,
            'payment_id' => $bank->id,
            'account' => '001234',
            'name' => 'Pemilik Uji',
        ]);

        SaldoUser::create([
            'user_id' => $seller->id,
            'saldo_income' => self::STARTING_INCOME,
            'saldo_refund' => 0,
        ]);
        // --- step 1 - Create the seller balance and bank account - end ---

        // --- step 2 - Hold the withdrawal - start ---
        $hold = app(WithdrawalService::class)->hold(
            $seller->id,
            $account->id,
            self::WITHDRAWAL_AMOUNT,
            'dis-bca-'.Str::lower((string) Str::ulid()),
        );

        $this->assertSame('success', $hold['status']);
        $this->sellerId = $seller->id;
        // --- step 2 - Hold the withdrawal - end ---

        return $hold['withdrawal'];
    }

    /**
     * Asserts the income balance of the seller from the last held withdrawal.
     *
     * @param  int  $expected  Expected `saldo_income`.
     *
     * @return void Fails when the balance differs.
     */
    private function assertIncome(int $expected): void
    {
        $saldo = SaldoUser::where('user_id', $this->sellerId)->firstOrFail();

        $this->assertSame($expected, (int) $saldo->saldo_income);
    }

    /**
     * Lists the fully resolved middleware of the POST route at a path.
     *
     * @param  string  $path  Request path of the route.
     *
     * @return array<int, string> Middleware class names with their parameters.
     */
    private function resolvedMiddleware(string $path): array
    {
        $route = Route::getRoutes()->match(Request::create($path, 'POST'));

        return array_map('strval', Route::gatherRouteMiddleware($route));
    }

    /**
     * Sends a verified FVA paid webhook for the test invoice.
     *
     * @param  string  $webhookId  Value of the `webhook-id` header.
     * @param  int  $amount  Amount Xendit reports as paid.
     *
     * @return \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse> Endpoint response.
     */
    private function postVirtualAccountPaid(string $webhookId, int $amount)
    {
        return $this->postJson(self::VA_PAID_PATH, $this->virtualAccountPayload($amount), [
            'x-callback-token' => self::WEBHOOK_TOKEN,
            'webhook-id' => $webhookId,
        ]);
    }

    /**
     * Builds an FVA paid payload shaped like Xendit's documented example.
     *
     * @param  int  $amount  Amount paid.
     *
     * @return array<string, mixed> Webhook body.
     */
    private function virtualAccountPayload(int $amount): array
    {
        return [
            'id' => 'callback-va-1',
            'payment_id' => 'payment-va-1',
            'callback_virtual_account_id' => 'va-object-1',
            'external_id' => self::EXTERNAL_ID,
            'account_number' => '381659999000002',
            'bank_code' => 'BCA',
            'amount' => $amount,
            'currency' => 'IDR',
            'sender_name' => 'Pembeli Uji',
            'transaction_timestamp' => '2026-12-05T08:00:00.000Z',
        ];
    }

    /**
     * Creates a pending VA invoice whose payment reference is EXTERNAL_ID.
     *
     * @return TransactionInvoice Invoice awaiting payment.
     */
    private function createPendingInvoice(): TransactionInvoice
    {
        $buyer = User::factory()->create();

        return TransactionInvoice::create([
            'user_id_buyer' => $buyer->id,
            'payment_method' => 'va',
            'payment_slug' => 'bca',
            'payment_name' => 'BCA Virtual Account',
            'payment_account' => '381659999000002',
            'payment_reference' => self::EXTERNAL_ID,
            'price' => self::INVOICE_PRICE,
            'status' => TransactionInvoice::STATUS_PENDING,
            'expired_at' => Carbon::now()->addDay()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Resolves the recorder from the container, as controllers do.
     *
     * @return XenditWebhookRecorder Recorder bound to the test database.
     */
    private function recorder(): XenditWebhookRecorder
    {
        return app(XenditWebhookRecorder::class);
    }
}
