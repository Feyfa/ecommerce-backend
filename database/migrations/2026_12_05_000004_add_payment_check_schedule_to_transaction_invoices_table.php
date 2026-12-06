<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DUE_INDEX = 'transaction_invoices_payment_check_due_index';

    /**
     * Menambahkan jadwal pengecekan pembayaran untuk cron `transaction:check-payment`.
     *
     * Cron ini jaring pengaman bila webhook FVA paid hilang (server mati lebih lama dari jendela
     * retry Xendit 24 jam, atau token/URL webhook salah). Setiap invoice pending punya jadwal cek
     * sendiri dengan jeda yang makin jarang, agar invoice yang tidak pernah dibayar tidak
     * menghabiskan rate limit Xendit. Invoice tanpa jadwal (invoice lama, atau yang dibuat
     * sebelum migration ini jalan) dianggap jatuh tempo setelah jeda pertama sejak dibuat,
     * sehingga checkout tidak perlu menulis kolom ini.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function up(): void
    {
        Schema::table('transaction_invoices', function (Blueprint $table): void {
            $table->unsignedSmallInteger('payment_check_attempts')->default(0);

            // Tanpa zona waktu, sama seperti `expired_at`: jam Asia/Jakarta dari Laravel.
            $table->timestamp('next_payment_check_at', 6)->nullable();

            // Cron mencari invoice pending yang jadwal ceknya sudah lewat.
            $table->index(['status', 'next_payment_check_at'], self::DUE_INDEX);
        });
    }

    /**
     * Menghapus jadwal pengecekan pembayaran.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function down(): void
    {
        Schema::table('transaction_invoices', function (Blueprint $table): void {
            $table->dropIndex(self::DUE_INDEX);
            $table->dropColumn(['payment_check_attempts', 'next_payment_check_at']);
        });
    }
};
