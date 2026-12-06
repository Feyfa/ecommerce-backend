<?php

namespace Tests\Feature;

use App\Models\SaldoHistory;
use App\Models\SaldoUser;
use App\Models\TransactionInvoice;
use App\Models\User;
use App\Services\SaldoService;
use App\Services\VirtualAccountPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Verifies the single gate that applies a confirmed VA payment: an invoice is paid or refunded
 * exactly once, whichever path confirms it.
 */
class VirtualAccountPaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    private const INVOICE_PRICE = 25000;

    private const EXTERNAL_ID = 'va-bca-buyer-20261205-abc';

    private const PAYMENT_ID = 'xendit-payment-1';

    // Delay before a repeated confirmation, e.g. the cron after the webhook.
    private const LATER_CONFIRMATION_MINUTES = 5;

    /* ========== PENDING INVOICE START ========== */

    /**
     * A pending invoice becomes done with the Xendit payment ID and payment time.
     *
     * @return void Fails when the invoice is not marked paid.
     */
    public function test_pending_invoice_becomes_paid(): void
    {
        $invoice = $this->createInvoice(TransactionInvoice::STATUS_PENDING);

        $outcome = $this->applyPaid(self::INVOICE_PRICE);

        $invoice->refresh();
        $this->assertSame(VirtualAccountPaymentService::OUTCOME_PAID, $outcome);
        $this->assertSame(TransactionInvoice::STATUS_DONE, $invoice->status);
        $this->assertSame(self::PAYMENT_ID, $invoice->provider_payment_id);
        $this->assertNotNull($invoice->paid_at);
    }

    /**
     * A second confirmation of the same payment changes nothing.
     *
     * @return void Fails when the repeated confirmation is applied again.
     */
    public function test_repeated_confirmation_is_ignored(): void
    {
        // --- step 1 - Pay the invoice once - start ---
        $invoice = $this->createInvoice(TransactionInvoice::STATUS_PENDING);

        $this->applyPaid(self::INVOICE_PRICE);
        $paidAt = $invoice->refresh()->paid_at;
        // --- step 1 - Pay the invoice once - end ---

        // --- step 2 - Confirm the same payment later - start ---
        // A later time would show up in `paid_at` if the second confirmation were applied.
        $this->travel(self::LATER_CONFIRMATION_MINUTES)->minutes();
        $second = $this->applyPaid(self::INVOICE_PRICE);
        // --- step 2 - Confirm the same payment later - end ---

        $this->assertSame(VirtualAccountPaymentService::OUTCOME_ALREADY_PAID, $second);
        $this->assertEquals($paidAt, $invoice->refresh()->paid_at);
    }

    /* ========== PENDING INVOICE END ========== */

    /* ========== EXPIRED INVOICE START ========== */

    /**
     * A payment for an expired invoice stays expired and goes to the buyer's refund balance once.
     *
     * @return void Fails when the order is revived or the refund is missing or doubled.
     */
    public function test_payment_for_expired_invoice_is_refunded_once(): void
    {
        // --- step 1 - Confirm a payment for an expired invoice twice - start ---
        $invoice = $this->createInvoice(TransactionInvoice::STATUS_EXPIRED);

        $first = $this->applyPaid(self::INVOICE_PRICE);
        $second = $this->applyPaid(self::INVOICE_PRICE);
        // --- step 1 - Confirm a payment for an expired invoice twice - end ---

        // --- step 2 - Check the invoice stays expired - start ---
        $invoice->refresh();

        $this->assertSame(VirtualAccountPaymentService::OUTCOME_LATE_REFUNDED, $first);
        $this->assertSame(VirtualAccountPaymentService::OUTCOME_ALREADY_REFUNDED, $second);
        $this->assertSame(TransactionInvoice::STATUS_EXPIRED, $invoice->status);
        $this->assertNotNull($invoice->late_payment_refunded_at);
        // --- step 2 - Check the invoice stays expired - end ---

        // --- step 3 - Check the buyer was refunded once - start ---
        $saldo = SaldoUser::where('user_id', $invoice->user_id_buyer)->firstOrFail();
        $refunds = SaldoHistory::where('transaction_invoice_id', $invoice->id)->get();

        $this->assertSame(self::INVOICE_PRICE, (int) $saldo->saldo_refund);
        $this->assertCount(1, $refunds);
        $this->assertSame(SaldoService::TYPE_PAYMENT_REFUND, $refunds->first()?->type);
        // --- step 3 - Check the buyer was refunded once - end ---
    }

    /* ========== EXPIRED INVOICE END ========== */

    /* ========== UNUSABLE CONFIRMATION START ========== */

    /**
     * A payment that matches no invoice is logged and changes nothing.
     *
     * @return void Fails when an unknown reference touches an invoice.
     */
    public function test_unknown_reference_changes_nothing(): void
    {
        // --- step 1 - Confirm a payment of another reference - start ---
        Log::spy();
        $invoice = $this->createInvoice(TransactionInvoice::STATUS_PENDING);

        $outcome = app(VirtualAccountPaymentService::class)->applyPaid(
            'va-some-other-business',
            self::INVOICE_PRICE,
            self::PAYMENT_ID,
            VirtualAccountPaymentService::SOURCE_WEBHOOK,
        );
        // --- step 1 - Confirm a payment of another reference - end ---

        // --- step 2 - Check the invoice is untouched and the miss is logged - start ---
        $this->assertSame(VirtualAccountPaymentService::OUTCOME_NOT_FOUND, $outcome);
        $this->assertSame(TransactionInvoice::STATUS_PENDING, $invoice->refresh()->status);
        Log::shouldHaveReceived('warning')->once();
        // --- step 2 - Check the invoice is untouched and the miss is logged - end ---
    }

    /**
     * A different amount is not applied and is logged as critical.
     *
     * @return void Fails when a wrong amount marks the invoice paid.
     */
    public function test_amount_mismatch_is_not_applied(): void
    {
        // --- step 1 - Confirm one rupiah less than the invoice price - start ---
        Log::spy();
        $invoice = $this->createInvoice(TransactionInvoice::STATUS_PENDING);
        $wrongAmount = self::INVOICE_PRICE - 1;

        $outcome = $this->applyPaid($wrongAmount);
        // --- step 1 - Confirm one rupiah less than the invoice price - end ---

        // --- step 2 - Check nothing was applied and the mismatch is critical - start ---
        $this->assertSame(VirtualAccountPaymentService::OUTCOME_AMOUNT_MISMATCH, $outcome);
        $this->assertSame(TransactionInvoice::STATUS_PENDING, $invoice->refresh()->status);
        $this->assertNull($invoice->provider_payment_id);
        Log::shouldHaveReceived('critical')->once();
        // --- step 2 - Check nothing was applied and the mismatch is critical - end ---
    }

    /* ========== UNUSABLE CONFIRMATION END ========== */

    /**
     * Applies a payment for the test invoice through the webhook path.
     *
     * @param  int  $amount  Amount Xendit reports as paid.
     *
     * @return string Outcome returned by the service.
     */
    private function applyPaid(int $amount): string
    {
        return app(VirtualAccountPaymentService::class)->applyPaid(
            self::EXTERNAL_ID,
            $amount,
            self::PAYMENT_ID,
            VirtualAccountPaymentService::SOURCE_WEBHOOK,
        );
    }

    /**
     * Creates a VA invoice for a new buyer.
     *
     * @param  string  $status  Invoice status.
     *
     * @return TransactionInvoice Invoice whose payment reference is EXTERNAL_ID.
     */
    private function createInvoice(string $status): TransactionInvoice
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
            'status' => $status,
            'expired_at' => Carbon::now()->addDay()->format('Y-m-d H:i:s'),
        ]);
    }
}
