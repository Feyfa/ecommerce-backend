<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\XenditWebhookEvent;
use App\Services\VirtualAccountPaymentService;
use App\Services\XenditWebhookRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Menerima webhook "FVA paid" dari Xendit untuk pembayaran virtual account checkout.
 */
class XenditVirtualAccountController extends Controller
{
    /**
     * Menyiapkan controller dengan pencatat webhook dan gerbang konfirmasi pembayaran.
     *
     * @param  XenditWebhookRecorder  $recorder  Menjalankan pemrosesan tepat sekali per webhook.
     * @param  VirtualAccountPaymentService  $payments  Menerapkan pembayaran ke invoice.
     */
    public function __construct(
        private XenditWebhookRecorder $recorder,
        private VirtualAccountPaymentService $payments,
    ) {}

    /**
     * Menerapkan pembayaran VA yang dilaporkan Xendit ke invoice checkout.
     *
     * Token sudah diverifikasi middleware `xendit.webhook`. Hasil bisnis apa pun (dibayar,
     * duplikat, invoice tidak dikenal, nominal berbeda, atau dikembalikan ke saldo) dibalas 200,
     * karena retry Xendit tidak akan mengubah hasilnya. Hanya kegagalan teknis yang dibalas 500
     * lewat exception handler, sehingga Xendit mencoba lagi dan seluruh perubahan di-rollback.
     * Payload yang bentuknya tidak dikenal dibalas 422 dan tetap terlihat gagal di tab Webhook
     * dashboard; pembayarannya masih tertangkap oleh cron `transaction:check-payment`. Nama dan
     * rekening pengirim di payload tidak pernah dibaca ke log.
     *
     * @param  Request  $request  Webhook FVA paid dari Xendit.
     *
     * @return JsonResponse Hasil pemrosesan, atau 422 untuk payload yang tidak bisa dipakai.
     *
     * @throws \Throwable Jika query gagal; Laravel membalas 500 dan Xendit mencoba lagi.
     */
    public function paid(Request $request): JsonResponse
    {
        // --- step 1 - validasi bentuk payload - start ---
        $validator = Validator::make($request->all(), [
            'external_id' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:1'],
            'payment_id' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            Log::warning('Xendit FVA paid webhook has an unusable payload.', [
                'invalid_fields' => $validator->errors()->keys(),
            ]);

            return response()->json(['status' => 'error', 'message' => 'Invalid payload'], 422);
        }

        /**
         * @var array{
         *     external_id: string,
         *     amount: int|float|string,
         *     payment_id?: string|null
         * } $payload
         */
        $payload = $validator->validated();
        // --- step 1 - validasi bentuk payload - end ---

        // --- step 2 - siapkan data pembayaran - start ---
        // Rupiah VA selalu bulat; nominal pecahan tidak akan cocok dengan harga invoice.
        $externalId = $payload['external_id'];
        $amount = (int) round((float) $payload['amount']);
        $paymentId = $payload['payment_id'] ?? null;
        $webhookId = $this->recorder->webhookIdFrom($request);
        // --- step 2 - siapkan data pembayaran - end ---

        // --- step 3 - terapkan pembayaran tepat sekali - start ---
        $outcome = $this->recorder->process(
            $webhookId,
            XenditWebhookEvent::TYPE_VIRTUAL_ACCOUNT_PAID,
            $externalId,
            $paymentId,
            fn (): string => $this->payments->applyPaid(
                $externalId,
                $amount,
                $paymentId,
                VirtualAccountPaymentService::SOURCE_WEBHOOK,
            ),
        );
        // --- step 3 - terapkan pembayaran tepat sekali - end ---

        return response()->json(['status' => 'success', 'outcome' => $outcome]);
    }
}
