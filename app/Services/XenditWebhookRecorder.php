<?php

namespace App\Services;

use App\Models\XenditWebhookEvent;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Menjalankan pemrosesan webhook Xendit tepat sekali untuk setiap `webhook-id`.
 */
class XenditWebhookRecorder
{
    public const OUTCOME_DUPLICATE = 'duplicate';

    private const WEBHOOK_ID_HEADER = 'webhook-id';

    // Sama dengan panjang kolom `xendit_webhook_events.webhook_id`.
    private const WEBHOOK_ID_MAX_LENGTH = 100;

    /**
     * Membaca header `webhook-id`, atau membuat pengganti bila Xendit tidak mengirimnya.
     *
     * Docs Xendit menyebut header ini selalu ada. Bila tidak ada, webhook tetap diproses dengan
     * ID baru. Duplikatnya masih ditolak gerbang status invoice atau penarikan, hanya tidak
     * tercatat sebagai `duplicate` di log webhook.
     *
     * @param  Request  $request  Webhook dari Xendit.
     *
     * @return string ID webhook untuk log dan klaim tepat sekali.
     */
    public function webhookIdFrom(Request $request): string
    {
        // --- step 1 - pakai header dari Xendit - start ---
        // Dipotong ke panjang kolom agar header yang aneh tidak menggagalkan insert.
        $webhookId = trim((string) $request->header(self::WEBHOOK_ID_HEADER, ''));

        if ($webhookId !== '') {
            return Str::limit($webhookId, self::WEBHOOK_ID_MAX_LENGTH, '');
        }
        // --- step 1 - pakai header dari Xendit - end ---

        // --- step 2 - buat pengganti untuk header yang hilang - start ---
        Log::warning('Xendit webhook arrived without a webhook-id header.', [
            'path' => $request->path(),
        ]);

        $generatedId = 'missing-'.Str::uuid();
        // --- step 2 - buat pengganti untuk header yang hilang - end ---

        return $generatedId;
    }

    /**
     * Mencatat webhook lalu menjalankan handler-nya dalam satu transaksi database.
     *
     * Xendit mengirim ulang webhook yang tidak dibalas 2xx (enam kali dalam 24 jam) dan bisa
     * mengirim event yang sama lebih dari sekali, selalu dengan `webhook-id` yang sama. Baris log
     * diklaim lebih dulu dengan insert yang mengabaikan konflik unique. Bila `webhook-id` sudah
     * tercatat, handler tidak dijalankan dan hasilnya `duplicate`. Bila dua request yang sama
     * datang bersamaan, PostgreSQL menahan insert kedua sampai yang pertama commit, lalu
     * mengabaikannya. Klaim dan efek handler berada di transaksi yang sama: bila handler gagal,
     * klaim ikut di-rollback, controller membalas 500, dan retry Xendit berikutnya memproses
     * ulang dari awal. Klaim di luar transaksi akan menandai webhook yang gagal sebagai selesai,
     * sehingga pembayaran atau pengembalian saldo itu hilang.
     *
     * @param  string  $webhookId  Header `webhook-id` dari Xendit.
     * @param  string  $eventType  Jenis event, salah satu konstanta `XenditWebhookEvent::TYPE_*`.
     * @param  string|null  $externalId  External ID dari payload, untuk penelusuran.
     * @param  string|null  $providerId  ID pembayaran atau pencairan dari Xendit.
     * @param  Closure(): string  $handler  Pemrosesan bisnis yang mengembalikan nama hasilnya.
     *
     * @return string Hasil handler, atau `duplicate` bila webhook ini sudah pernah diproses.
     *
     * @throws Throwable Jika handler atau query gagal; klaim dan semua efeknya di-rollback.
     */
    public function process(
        string $webhookId,
        string $eventType,
        ?string $externalId,
        ?string $providerId,
        Closure $handler,
    ): string {
        return DB::transaction(function () use (
            $webhookId,
            $eventType,
            $externalId,
            $providerId,
            $handler,
        ): string {
            // --- step 1 - klaim webhook-id - start ---
            $claimed = $this->claim($webhookId, $eventType, $externalId, $providerId);

            if (! $claimed) {
                return self::OUTCOME_DUPLICATE;
            }
            // --- step 1 - klaim webhook-id - end ---

            // --- step 2 - jalankan pemrosesan bisnis - start ---
            $outcome = $handler();
            // --- step 2 - jalankan pemrosesan bisnis - end ---

            // --- step 3 - catat hasil pemrosesan - start ---
            XenditWebhookEvent::query()
                ->where('webhook_id', $webhookId)
                ->update([
                    'outcome' => $outcome,
                    'updated_at' => now(),
                ]);
            // --- step 3 - catat hasil pemrosesan - end ---

            return $outcome;
        });
    }

    /**
     * Menyisipkan baris log untuk `webhook-id` ini kecuali sudah ada.
     *
     * Insert ini melewati Eloquent agar konflik unique tidak menjadi exception. Di PostgreSQL,
     * exception di tengah transaksi membatalkan seluruh transaksi. Karena itu `id` dan
     * timestamps diisi di sini.
     *
     * @param  string  $webhookId  Header `webhook-id` dari Xendit.
     * @param  string  $eventType  Jenis event yang dicatat.
     * @param  string|null  $externalId  External ID dari payload.
     * @param  string|null  $providerId  ID pembayaran atau pencairan dari Xendit.
     *
     * @return bool True bila baris baru dibuat, false bila `webhook-id` sudah tercatat.
     */
    private function claim(
        string $webhookId,
        string $eventType,
        ?string $externalId,
        ?string $providerId,
    ): bool {
        $timestamp = now();

        $inserted = XenditWebhookEvent::query()->insertOrIgnore([
            'id' => (string) Str::orderedUuid(),
            'webhook_id' => $webhookId,
            'event_type' => $eventType,
            'external_id' => $externalId,
            'provider_id' => $providerId,
            'outcome' => null,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        return $inserted === 1;
    }
}
