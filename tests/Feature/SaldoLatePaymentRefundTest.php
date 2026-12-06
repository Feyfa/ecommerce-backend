<?php

namespace Tests\Feature;

use App\Models\SaldoHistory;
use App\Models\SaldoUser;
use App\Models\User;
use App\Services\SaldoService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Verifies that a VA payment recorded after its invoice expired goes back to the buyer's refund
 * balance exactly once.
 */
class SaldoLatePaymentRefundTest extends TestCase
{
    use RefreshDatabase;

    private const PAID_AMOUNT = 25000;

    private const EXISTING_INCOME = 40000;

    private const EXISTING_REFUND = 5000;

    /**
     * A buyer without a balance row gets one holding the refund, plus a described history row.
     *
     * @return void Fails when the refund or its history row is missing or wrong.
     */
    public function test_buyer_without_balance_row_receives_the_refund(): void
    {
        // --- step 1 - Credit a buyer who never had a balance - start ---
        $buyer = User::factory()->create();
        $invoiceId = (string) Str::uuid();

        $historyId = DB::transaction(fn (): string => $this->service()->creditLatePaymentRefund(
            $buyer->id,
            $invoiceId,
            self::PAID_AMOUNT,
        ));
        // --- step 1 - Credit a buyer who never had a balance - end ---

        // --- step 2 - Check the balance row - start ---
        $saldo = SaldoUser::where('user_id', $buyer->id)->firstOrFail();

        $this->assertSame(self::PAID_AMOUNT, (int) $saldo->saldo_refund);
        $this->assertSame(0, (int) $saldo->saldo_income);
        // --- step 2 - Check the balance row - end ---

        // --- step 3 - Check the history row as the API shows it - start ---
        $row = $this->service()->getSaldoById($historyId)['saldoHistory'];

        $this->assertSame(SaldoService::TYPE_PAYMENT_REFUND, $row['type']);
        $this->assertSame('Pengembalian Pembayaran', $row['title']);
        $this->assertSame(
            "Pembayaran Terlambat Untuk Invoice Kedaluwarsa - INV {$invoiceId}",
            $row['description'],
        );
        $this->assertNull($row['withdrawal_status']);
        // --- step 3 - Check the history row as the API shows it - end ---
    }

    /**
     * An existing balance keeps its income and gains the refund, with continuous before/after.
     *
     * @return void Fails when the existing buckets or the running total are disturbed.
     */
    public function test_existing_balance_keeps_income_and_gains_refund(): void
    {
        // --- step 1 - Credit a buyer who already has a balance - start ---
        $buyer = User::factory()->create();

        SaldoUser::create([
            'user_id' => $buyer->id,
            'saldo_income' => self::EXISTING_INCOME,
            'saldo_refund' => self::EXISTING_REFUND,
        ]);

        $historyId = DB::transaction(fn (): string => $this->service()->creditLatePaymentRefund(
            $buyer->id,
            (string) Str::uuid(),
            self::PAID_AMOUNT,
        ));
        // --- step 1 - Credit a buyer who already has a balance - end ---

        // --- step 2 - Check both buckets and the history totals - start ---
        $saldo = SaldoUser::where('user_id', $buyer->id)->firstOrFail();
        $history = SaldoHistory::findOrFail($historyId);
        $totalBefore = self::EXISTING_INCOME + self::EXISTING_REFUND;

        $this->assertSame(self::EXISTING_INCOME, (int) $saldo->saldo_income);
        $this->assertSame(self::EXISTING_REFUND + self::PAID_AMOUNT, (int) $saldo->saldo_refund);
        $this->assertSame($totalBefore, (int) $history->saldo_before);
        $this->assertSame($totalBefore + self::PAID_AMOUNT, (int) $history->saldo_after);
        // --- step 2 - Check both buckets and the history totals - end ---
    }

    /**
     * A second refund for the same invoice is refused by the database and rolled back.
     *
     * @return void Fails when one invoice can be refunded twice.
     */
    public function test_second_refund_for_the_same_invoice_is_rejected(): void
    {
        // --- step 1 - Refund the invoice once - start ---
        $buyer = User::factory()->create();
        $invoiceId = (string) Str::uuid();
        $credit = fn (): string => $this->service()->creditLatePaymentRefund(
            $buyer->id,
            $invoiceId,
            self::PAID_AMOUNT,
        );

        DB::transaction($credit);
        // --- step 1 - Refund the invoice once - end ---

        // --- step 2 - Try to refund it again - start ---
        // Without the row-lock gate in the caller, this unique index is the last defence.
        try {
            DB::transaction($credit);

            $this->fail('A second refund for the same invoice should be refused.');
        } catch (QueryException $exception) {
            $this->assertStringContainsStringIgnoringCase('unique', $exception->getMessage());
        }
        // --- step 2 - Try to refund it again - end ---

        // --- step 3 - Check that only the first refund stayed - start ---
        $saldo = SaldoUser::where('user_id', $buyer->id)->firstOrFail();

        $this->assertSame(self::PAID_AMOUNT, (int) $saldo->saldo_refund);
        $this->assertSame(1, SaldoHistory::where('transaction_invoice_id', $invoiceId)->count());
        // --- step 3 - Check that only the first refund stayed - end ---
    }

    /**
     * Resolves the saldo service from the container.
     *
     * @return SaldoService Service under test.
     */
    private function service(): SaldoService
    {
        return app(SaldoService::class);
    }
}
