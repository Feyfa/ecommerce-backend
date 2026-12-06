<?php

namespace App\Services;

use App\Models\TransactionInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Satu-satunya tempat pembayaran VA yang dikonfirmasi Xendit diterapkan ke invoice.
 *
 * Webhook FVA paid, cron `transaction:check-payment`, dan cek sebelum `transaction:expire` bisa
 * membawa pembayaran yang sama, bahkan bersamaan. Semuanya lewat gerbang di sini: row invoice
 * dikunci lalu statusnya dicek ulang, sehingga efek intinya (invoice `done` atau pengembalian ke
 * saldo) terjadi tepat sekali dan jalur yang datang belakangan tidak mengubah apa pun.
 */
class VirtualAccountPaymentService
{
    // --- Hasil penerapan pembayaran ---
    public const OUTCOME_PAID = 'paid';

    public const OUTCOME_ALREADY_PAID = 'already_paid';

    public const OUTCOME_LATE_REFUNDED = 'late_refunded';

    public const OUTCOME_ALREADY_REFUNDED = 'already_refunded';

    public const OUTCOME_NOT_FOUND = 'not_found';

    public const OUTCOME_AMOUNT_MISMATCH = 'amount_mismatch';

    public const OUTCOME_UNKNOWN_STATUS = 'unknown_status';

    // --- Hasil pengecekan ke Xendit yang tidak menyentuh invoice ---
    // Xendit memastikan VA belum dibayar; caller boleh melanjutkan keputusannya.
    public const OUTCOME_UNPAID = 'unpaid';

    // Jawaban Xendit tidak pasti; caller tidak boleh mengambil keputusan apa pun.
    public const OUTCOME_PROVIDER_UNKNOWN = 'provider_unknown';

    // --- Sumber konfirmasi, hanya untuk log ---
    public const SOURCE_WEBHOOK = 'webhook';

    public const SOURCE_PAYMENT_CHECK = 'payment_check';

    public const SOURCE_EXPIRY_CHECK = 'expiry_check';

    /**
     * Menyiapkan service dengan pengelola saldo dan adapter Xendit.
     *
     * @param  SaldoService  $saldoService  Mengkredit saldo refund buyer.
     * @param  XenditService  $xenditService  Mencari pembayaran VA di Transactions API.
     */
    public function __construct(
        private SaldoService $saldoService,
        private XenditService $xenditService,
    ) {}

    /* ========== KONFIRMASI PEMBAYARAN START ========== */

    /**
     * Menanyakan pembayaran VA ke Xendit lalu menerapkannya bila sudah dibayar.
     *
     * Dipakai jalur jaring pengaman: cron `transaction:check-payment` dan cek sebelum
     * `transaction:expire`. Request HTTP dijalankan sebelum transaksi database dibuka, sehingga
     * tidak ada lock invoice yang ditahan selama menunggu Xendit (sampai 25 detik). Pembayaran yang
     * ditemukan lalu lewat gerbang `applyPaid()` yang sama dengan webhook.
     *
     * @param  string  $externalId  External ID VA yang disimpan sebagai `payment_reference`.
     * @param  string  $source  Jalur konfirmasi, salah satu konstanta `SOURCE_*`, untuk log.
     *
     * @return string Hasil `applyPaid()` bila sudah dibayar, `unpaid`, atau `provider_unknown`.
     *
     * @throws Throwable Jika query gagal; perubahan invoice dan saldo di-rollback bersama.
     */
    public function confirmWithProvider(string $externalId, string $source): string
    {
        // Hanya pembayaran yang pasti diterapkan; jawaban lain dikembalikan agar caller menunggu.
        $lookup = $this->xenditService->findVirtualAccountPayment($externalId);

        if ($lookup['status'] === 'unpaid') {
            return self::OUTCOME_UNPAID;
        }

        if ($lookup['status'] === 'unknown') {
            return self::OUTCOME_PROVIDER_UNKNOWN;
        }

        return $this->applyPaid($externalId, $lookup['amount'], $lookup['payment_id'], $source);
    }

    /**
     * Menerapkan pembayaran VA yang sudah dikonfirmasi Xendit ke invoice pemiliknya.
     *
     * Invoice dicari lewat `payment_reference` (external ID VA) lalu dikunci dengan
     * `FOR UPDATE`. Tanpa lock, dua jalur yang datang bersamaan sama-sama membaca `pending` atau
     * `expired`, lalu keduanya menulis `done` atau keduanya mengembalikan saldo. Dengan lock,
     * jalur kedua menunggu lalu membaca status yang sudah berubah. Hasilnya:
     *
     * - `pending` menjadi `done`. Stok tetap terpotong karena barangnya memang dibeli.
     * - `done` dibiarkan (`already_paid`).
     * - `expired` tidak dihidupkan lagi, karena stoknya sudah dikembalikan dan mungkin sudah
     *   dibeli orang lain. Nominalnya dikembalikan sekali ke `saldo_refund` buyer.
     * - Nominal yang berbeda dari harga invoice tidak diterapkan dan dicatat `critical`. VA
     *   checkout bersifat closed, jadi Xendit seharusnya hanya menerima nominal yang sama.
     *
     * Bila dipanggil dari dalam transaksi lain (pencatat webhook), transaksi ini menjadi
     * savepoint dan lock dilepas saat transaksi luar selesai.
     *
     * @param  string  $externalId  External ID VA yang disimpan sebagai `payment_reference`.
     * @param  int  $amount  Nominal yang dibayar menurut Xendit, dalam rupiah bulat.
     * @param  string|null  $providerPaymentId  ID pembayaran dari Xendit, bila jalurnya membawa.
     * @param  string  $source  Jalur konfirmasi, salah satu konstanta `SOURCE_*`, untuk log.
     *
     * @return string Salah satu konstanta `OUTCOME_*`.
     *
     * @throws Throwable Jika query gagal; perubahan invoice dan saldo di-rollback bersama.
     */
    public function applyPaid(
        string $externalId,
        int $amount,
        ?string $providerPaymentId,
        string $source,
    ): string {
        return DB::transaction(function () use (
            $externalId,
            $amount,
            $providerPaymentId,
            $source,
        ): string {
            // --- step 1 - kunci invoice pemilik VA - start ---
            $invoice = TransactionInvoice::query()
                ->where('payment_reference', $externalId)
                ->lockForUpdate()
                ->first();

            if ($invoice === null) {
                Log::warning('Confirmed VA payment does not match any invoice.', [
                    'payment_reference' => $externalId,
                    'source' => $source,
                ]);

                return self::OUTCOME_NOT_FOUND;
            }
            // --- step 1 - kunci invoice pemilik VA - end ---

            // --- step 2 - cocokkan nominal - start ---
            $invoicePrice = (int) ($invoice->price ?? 0);

            if ($amount !== $invoicePrice) {
                Log::critical('Confirmed VA payment amount differs from the invoice price.', [
                    'transaction_invoice_id' => $invoice->id,
                    'invoice_price' => $invoicePrice,
                    'paid_amount' => $amount,
                    'source' => $source,
                ]);

                return self::OUTCOME_AMOUNT_MISMATCH;
            }
            // --- step 2 - cocokkan nominal - end ---

            return $this->applyByStatus($invoice, $amount, $providerPaymentId, $source);
        });
    }

    /* ========== KONFIRMASI PEMBAYARAN END ========== */

    /* ========== PENERAPAN PER STATUS START ========== */

    /**
     * Menerapkan pembayaran ke invoice yang sudah dikunci sesuai status terkininya.
     *
     * Status dibaca setelah lock, jadi jalur yang datang belakangan melihat hasil jalur pertama
     * dan tidak mengulang efeknya.
     *
     * @param  TransactionInvoice  $invoice  Invoice yang sudah dikunci dan nominalnya cocok.
     * @param  int  $amount  Nominal yang dibayar buyer.
     * @param  string|null  $providerPaymentId  ID pembayaran Xendit, bila ada.
     * @param  string  $source  Jalur konfirmasi, untuk log.
     *
     * @return string Salah satu konstanta `OUTCOME_*`.
     */
    private function applyByStatus(
        TransactionInvoice $invoice,
        int $amount,
        ?string $providerPaymentId,
        string $source,
    ): string {
        // Invoice expired tidak pernah dihidupkan lagi; pembayarannya dikembalikan ke saldo.
        $outcome = match ($invoice->status) {
            TransactionInvoice::STATUS_PENDING => $this->markPaid($invoice, $providerPaymentId),
            TransactionInvoice::STATUS_DONE => self::OUTCOME_ALREADY_PAID,
            TransactionInvoice::STATUS_EXPIRED => $this->refundLatePayment(
                $invoice,
                $amount,
                $providerPaymentId,
            ),
            default => self::OUTCOME_UNKNOWN_STATUS,
        };

        $this->logNotableOutcome($invoice, $outcome, $source);

        return $outcome;
    }

    /**
     * Menandai invoice pending sebagai dibayar.
     *
     * @param  TransactionInvoice  $invoice  Invoice yang sudah dikunci dan masih `pending`.
     * @param  string|null  $providerPaymentId  ID pembayaran Xendit, bila ada.
     *
     * @return string `OUTCOME_PAID`.
     */
    private function markPaid(TransactionInvoice $invoice, ?string $providerPaymentId): string
    {
        // Stok tidak disentuh: checkout sudah memotongnya, dan barangnya kini memang terjual.
        $invoice->status = TransactionInvoice::STATUS_DONE;
        $invoice->paid_at = now();
        $invoice->provider_payment_id = $providerPaymentId;
        $invoice->save();

        return self::OUTCOME_PAID;
    }

    /**
     * Mengembalikan pembayaran untuk invoice yang sudah kedaluwarsa ke saldo refund buyer.
     *
     * @param  TransactionInvoice  $invoice  Invoice yang sudah dikunci dan berstatus `expired`.
     * @param  int  $amount  Nominal yang dibayar buyer.
     * @param  string|null  $providerPaymentId  ID pembayaran Xendit, bila ada.
     *
     * @return string `OUTCOME_LATE_REFUNDED`, atau `OUTCOME_ALREADY_REFUNDED` bila sudah pernah.
     */
    private function refundLatePayment(
        TransactionInvoice $invoice,
        int $amount,
        ?string $providerPaymentId,
    ): string {
        // --- step 1 - lewati pengembalian yang sudah tercatat - start ---
        if ($invoice->late_payment_refunded_at !== null) {
            return self::OUTCOME_ALREADY_REFUNDED;
        }
        // --- step 1 - lewati pengembalian yang sudah tercatat - end ---

        // --- step 2 - kredit saldo refund buyer - start ---
        $this->saldoService->creditLatePaymentRefund(
            (string) $invoice->user_id_buyer,
            $invoice->id,
            $amount,
        );
        // --- step 2 - kredit saldo refund buyer - end ---

        // --- step 3 - tandai invoice sudah dikembalikan - start ---
        $invoice->late_payment_refunded_at = now();
        $invoice->provider_payment_id = $providerPaymentId;
        $invoice->save();
        // --- step 3 - tandai invoice sudah dikembalikan - end ---

        return self::OUTCOME_LATE_REFUNDED;
    }

    /**
     * Menulis log untuk hasil yang perlu ditelusuri manusia.
     *
     * Pembayaran normal dan duplikat tidak dicatat agar log tetap bersih. Nomor VA dan nama
     * pengirim tidak pernah ditulis.
     *
     * @param  TransactionInvoice  $invoice  Invoice yang diproses.
     * @param  string  $outcome  Hasil penerapan.
     * @param  string  $source  Jalur konfirmasi.
     *
     * @return void Hanya menulis log.
     */
    private function logNotableOutcome(
        TransactionInvoice $invoice,
        string $outcome,
        string $source,
    ): void {
        // Konteks hanya berisi ID agar rekening dan nama pengirim tidak pernah masuk log.
        $context = [
            'transaction_invoice_id' => $invoice->id,
            'status' => $invoice->status,
            'source' => $source,
        ];

        if ($outcome === self::OUTCOME_LATE_REFUNDED) {
            Log::warning(
                'VA payment arrived after its invoice expired; returned to buyer refund balance.',
                $context,
            );
        }

        if ($outcome === self::OUTCOME_UNKNOWN_STATUS) {
            Log::warning(
                'Confirmed VA payment reached an invoice with an unknown status.',
                $context,
            );
        }
    }

    /* ========== PENERAPAN PER STATUS END ========== */
}
