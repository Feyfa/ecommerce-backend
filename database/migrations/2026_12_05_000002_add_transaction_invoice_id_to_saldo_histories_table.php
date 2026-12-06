<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REFUND_PER_INVOICE_UNIQUE = 'saldo_histories_invoice_type_unique';

    /**
     * Menghubungkan riwayat saldo ke invoice untuk pengembalian pembayaran yang terlambat.
     *
     * Pembayaran VA yang baru tercatat setelah invoice kedaluwarsa dikembalikan ke `saldo_refund`
     * buyer. Riwayatnya tidak punya transaksi seller, jadi invoice dirujuk langsung. Unique
     * `(transaction_invoice_id, type)` menjadi penjaga terakhir agar satu invoice tidak pernah
     * dikembalikan dua kali, walaupun webhook, cron, dan cek sebelum expire datang bersamaan.
     * Baris lama bernilai NULL, dan NULL tidak saling bentrok pada unique index.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function up(): void
    {
        Schema::table('saldo_histories', function (Blueprint $table): void {
            $table->uuid('transaction_invoice_id')->nullable();

            $table->unique(['transaction_invoice_id', 'type'], self::REFUND_PER_INVOICE_UNIQUE);
        });
    }

    /**
     * Menghapus rujukan invoice dari riwayat saldo.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function down(): void
    {
        Schema::table('saldo_histories', function (Blueprint $table): void {
            $table->dropUnique(self::REFUND_PER_INVOICE_UNIQUE);
            $table->dropColumn('transaction_invoice_id');
        });
    }
};
