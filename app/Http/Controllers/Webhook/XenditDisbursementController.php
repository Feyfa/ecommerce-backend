<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\SaldoWithdrawal;
use App\Models\XenditWebhookEvent;
use App\Services\WithdrawalService;
use App\Services\XenditService;
use App\Services\XenditWebhookRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Menerima webhook "Disbursement" dari Xendit untuk penarikan saldo.
 *
 * @phpstan-import-type DisbursementSummary from XenditService
 */
class XenditDisbursementController extends Controller
{
    private const OUTCOME_NOT_FOUND = 'not_found';

    /**
     * Menyiapkan controller dengan pencatat webhook dan pengelola status penarikan.
     *
     * @param  XenditWebhookRecorder  $recorder  Menjalankan pemrosesan tepat sekali per webhook.
     * @param  WithdrawalService  $withdrawals  Menerapkan status pencairan dan pengembalian saldo.
     */
    public function __construct(
        private XenditWebhookRecorder $recorder,
        private WithdrawalService $withdrawals,
    ) {}

    /**
     * Menerapkan status pencairan yang dilaporkan Xendit ke penarikan saldo.
     *
     * Penarikan dicari lewat `external_id` yang disimpan sebelum pencairan dikirim. Status
     * diterapkan oleh `WithdrawalService::applyDisbursementState()`, fungsi yang sama dengan cron
     * `withdrawal:check`. Fungsi itu mengunci row penarikan dan mengabaikan penarikan yang sudah
     * tidak processing, sehingga `FAILED` mengembalikan saldo tepat sekali walaupun webhook,
     * retry, dan cron datang bersamaan. Hasil bisnis apa pun dibalas 200; hanya kegagalan teknis
     * yang menjadi 500 agar Xendit mencoba lagi. Nama dan rekening tujuan di payload tidak
     * pernah ditulis ke log.
     *
     * @param  Request  $request  Webhook Disbursement dari Xendit.
     *
     * @return JsonResponse Status penarikan setelah diterapkan, atau 422 untuk payload rusak.
     *
     * @throws \Throwable Jika query gagal; Laravel membalas 500 dan Xendit mencoba lagi.
     */
    public function sent(Request $request): JsonResponse
    {
        // --- step 1 - validasi bentuk payload - start ---
        $validator = Validator::make($request->all(), [
            'external_id' => ['required', 'string', 'max:100'],
            'status' => ['required', 'string', 'max:30'],
            'id' => ['nullable', 'string', 'max:100'],
            'failure_code' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            Log::warning('Xendit disbursement webhook has an unusable payload.', [
                'invalid_fields' => $validator->errors()->keys(),
            ]);

            return response()->json(['status' => 'error', 'message' => 'Invalid payload'], 422);
        }

        /**
         * @var array{
         *     external_id: string,
         *     status: string,
         *     id?: string|null,
         *     failure_code?: string|null
         * } $payload
         */
        $payload = $validator->validated();
        // --- step 1 - validasi bentuk payload - end ---

        // --- step 2 - siapkan ringkasan pencairan - start ---
        $externalId = $payload['external_id'];
        $disbursement = [
            'id' => $payload['id'] ?? null,
            'status' => $payload['status'],
            'failure_code' => $payload['failure_code'] ?? null,
        ];
        // --- step 2 - siapkan ringkasan pencairan - end ---

        // --- step 3 - terapkan status tepat sekali - start ---
        $outcome = $this->recorder->process(
            $this->recorder->webhookIdFrom($request),
            XenditWebhookEvent::TYPE_DISBURSEMENT,
            $externalId,
            $disbursement['id'],
            fn (): string => $this->applyToWithdrawal($externalId, $disbursement),
        );
        // --- step 3 - terapkan status tepat sekali - end ---

        return response()->json(['status' => 'success', 'outcome' => $outcome]);
    }

    /**
     * Mencari penarikan pemilik `external_id` lalu menerapkan status pencairannya.
     *
     * @param  string  $externalId  External ID penarikan dari payload.
     * @param  DisbursementSummary  $disbursement  ID, status, dan kode gagal dari payload Xendit.
     *
     * @return string Status penarikan setelah diterapkan, atau `not_found`.
     */
    private function applyToWithdrawal(string $externalId, array $disbursement): string
    {
        // Penguncian dan pengembalian saldo ditangani applyDisbursementState(), sama dengan cron.
        $withdrawal = SaldoWithdrawal::query()
            ->where('external_id', $externalId)
            ->first();

        if ($withdrawal === null) {
            // Business lain atau penarikan dari sistem lama; tidak ada saldo yang perlu diubah.
            Log::warning('Xendit disbursement webhook does not match any withdrawal.', [
                'external_id' => $externalId,
            ]);

            return self::OUTCOME_NOT_FOUND;
        }

        return $this->withdrawals->applyDisbursementState($withdrawal, $disbursement)->value;
    }
}
