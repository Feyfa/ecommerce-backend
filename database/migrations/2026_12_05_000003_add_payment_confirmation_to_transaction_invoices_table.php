<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROVIDER_PAYMENT_UNIQUE = 'transaction_invoices_provider_payment_unique';

    private const PAYMENT_REFERENCE_INDEX = 'transaction_invoices_payment_reference_index';

    /**
     * Menambahkan jejak konfirmasi pembayaran VA dari Xendit.
     *
     * Sejak TOK-90, invoice menjadi `done` lewat webhook FVA paid, cron
     * `transaction:check-payment`, atau cek sebelum `transaction:expire`, bukan lagi di request
     * simulasi. Ketiga jalur mencari invoice lewat `payment_reference` (external ID VA), jadi
     * kolom itu diberi index. `provider_payment_id` menyimpan ID pembayaran dari Xendit dengan
     * unique sebagai penjaga terakhir agar satu pembayaran tidak menyelesaikan dua invoice.
     * `late_payment_refunded_at` menandai invoice kedaluwarsa yang pembayarannya sudah
     * dikembalikan ke saldo buyer, sehingga pengembalian tidak terjadi dua kali.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function up(): void
    {
        Schema::table('transaction_invoices', function (Blueprint $table): void {
            // --- step 1 - referensi pembayaran dari Xendit - start ---
            $table->string('provider_payment_id', 100)->nullable();
            $table->unique('provider_payment_id', self::PROVIDER_PAYMENT_UNIQUE);
            $table->index('payment_reference', self::PAYMENT_REFERENCE_INDEX);
            // --- step 1 - referensi pembayaran dari Xendit - end ---

            // --- step 2 - waktu konfirmasi - start ---
            // Tanpa zona waktu, sama seperti `expired_at` dan `stock_restored_at`.
            $table->timestamp('paid_at', 6)->nullable();
            $table->timestamp('late_payment_refunded_at', 6)->nullable();
            // --- step 2 - waktu konfirmasi - end ---
        });
    }

    /**
     * Menghapus jejak konfirmasi pembayaran.
     *
     * Status `done` invoice yang sudah dikonfirmasi tetap dipertahankan.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function down(): void
    {
        Schema::table('transaction_invoices', function (Blueprint $table): void {
            $table->dropUnique(self::PROVIDER_PAYMENT_UNIQUE);
            $table->dropIndex(self::PAYMENT_REFERENCE_INDEX);
            $table->dropColumn(['provider_payment_id', 'paid_at', 'late_payment_refunded_at']);
        });
    }
};
