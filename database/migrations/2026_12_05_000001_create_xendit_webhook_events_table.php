<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Membuat log webhook Xendit yang sudah diterima, satu baris per `webhook-id`.
     *
     * Xendit bisa mengirim event yang sama lebih dari sekali (retry atau kirim ulang dari
     * dashboard) dengan `webhook-id` yang sama. Unique pada kolom itu menjadi penjaga terakhir
     * agar event yang sama tidak diproses dua kali. Payload mentah sengaja tidak disimpan karena
     * memuat nama dan nomor rekening pengirim; yang disimpan hanya referensi untuk menelusuri.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function up(): void
    {
        Schema::create('xendit_webhook_events', function (Blueprint $table): void {
            // --- step 1 - identitas event - start ---
            $table->uuid('id')->primary();
            $table->string('webhook_id', 100)->unique();
            $table->string('event_type', 50);
            // --- step 1 - identitas event - end ---

            // --- step 2 - referensi untuk penelusuran - start ---
            // External ID VA sepanjang format checkout, jadi mengikuti panjang
            // `transaction_invoices.payment_reference`.
            $table->string('external_id', 255)->nullable()->index();
            $table->string('provider_id', 100)->nullable();
            $table->string('outcome', 30)->nullable();
            // --- step 2 - referensi untuk penelusuran - end ---

            // Tanpa zona waktu, sama seperti tabel lain yang ditulis Laravel dalam Asia/Jakarta.
            $table->timestamps(6);
        });
    }

    /**
     * Menghapus log webhook Xendit ketika migration dibatalkan.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function down(): void
    {
        Schema::dropIfExists('xendit_webhook_events');
    }
};
