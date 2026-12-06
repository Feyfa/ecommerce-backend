<?php

namespace App\Services;

use App\Models\TransactionInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Menanyakan pembayaran invoice pending ke Xendit untuk `transaction:check-payment`.
 *
 * Jaring pengaman bila webhook FVA paid hilang: server mati lebih lama dari jendela retry Xendit
 * (24 jam), token atau URL webhook salah, atau deploy tepat saat webhook datang. Invoice yang
 * ternyata sudah dibayar diselesaikan lewat gerbang yang sama dengan webhook
 * (`VirtualAccountPaymentService::applyPaid()`), jadi webhook yang datang belakangan tidak
 * mengubah apa pun.
 *
 * @phpstan-type PaymentCheckSummary array{
 *     claimed: int,
 *     paid: int,
 *     unpaid: int,
 *     unknown: int,
 *     other: int
 * }
 */
class TransactionPaymentCheckService
{
    private const PAYMENT_METHOD_VA = 'va';

    /**
     * Menyiapkan service dengan gerbang konfirmasi pembayaran VA.
     *
     * @param  VirtualAccountPaymentService  $payments  Menanyakan Xendit dan menerapkan hasilnya.
     */
    public function __construct(
        private VirtualAccountPaymentService $payments,
    ) {}

    /* ========== KETERSEDIAAN KOLOM START ========== */

    /**
     * Menentukan apakah migration jadwal pengecekan TOK-90 sudah berjalan.
     *
     * @return bool True ketika kolom `next_payment_check_at` sudah ada.
     */
    public function columnExists(): bool
    {
        // Deploy tidak menjalankan migration, jadi scheduler bisa berjalan lebih dulu.
        return Schema::hasColumn('transaction_invoices', 'next_payment_check_at');
    }

    /* ========== KETERSEDIAAN KOLOM END ========== */

    /* ========== PENGECEKAN PEMBAYARAN START ========== */

    /**
     * Mengambil invoice yang jatuh tempo lalu menanyakan pembayarannya satu per satu.
     *
     * Satu invoice yang gagal dicek tidak menghentikan invoice lain dalam batch yang sama.
     *
     * @param  int  $limit  Jumlah maksimum invoice yang diambil dalam satu run.
     *
     * @return PaymentCheckSummary Jumlah yang diambil dan hasil pengecekannya.
     */
    public function checkDue(int $limit): array
    {
        // --- step 1 - klaim invoice yang jatuh tempo - start ---
        // Invoice diklaim dulu agar run lain yang bersamaan tidak menanyakan invoice yang sama.
        $invoices = $this->claimDue($limit);
        // --- step 1 - klaim invoice yang jatuh tempo - end ---

        // --- step 2 - cek setiap invoice - start ---
        $summary = [
            'claimed' => $invoices->count(),
            'paid' => 0,
            'unpaid' => 0,
            'unknown' => 0,
            'other' => 0,
        ];

        foreach ($invoices as $invoice) {
            $outcome = $this->checkOne($invoice);
            $summary[$this->summaryKey($outcome)]++;
        }
        // --- step 2 - cek setiap invoice - end ---

        return $summary;
    }

    /**
     * Mengunci invoice yang jatuh tempo dan menjadwalkan pengecekan berikutnya sebelum HTTP.
     *
     * Jadwal berikutnya ditulis saat klaim, bukan setelah Xendit menjawab. Bila proses mati di
     * tengah, invoice menunggu jeda berikutnya alih-alih dicek ulang setiap menit. PostgreSQL
     * memakai `SKIP LOCKED` agar run manual yang bersamaan dengan scheduler mengambil invoice
     * berbeda. Transaksi selesai sebelum Xendit dipanggil, jadi tidak ada lock selama HTTP.
     *
     * Invoice yang sudah lewat batas bayar tidak diambil: `transaction:expire` menanyakan Xendit
     * sendiri sebelum mengedaluwarsakannya, jadi pertanyaan kedua hanya membuang rate limit.
     *
     * @param  int  $limit  Jumlah maksimum invoice yang diambil.
     *
     * @return Collection<int, TransactionInvoice> Invoice yang diambil run ini.
     */
    private function claimDue(int $limit): Collection
    {
        return DB::transaction(function () use ($limit): Collection {
            // --- step 1 - kunci invoice yang jatuh tempo - start ---
            $now = CarbonImmutable::now();
            $query = $this->dueQuery($now)->limit($limit);

            if (DB::connection()->getDriverName() === 'pgsql') {
                $query->lock('FOR UPDATE SKIP LOCKED');
            } else {
                $query->lockForUpdate();
            }

            $invoices = $query->get();
            // --- step 1 - kunci invoice yang jatuh tempo - end ---

            // --- step 2 - jadwalkan pengecekan berikutnya - start ---
            foreach ($invoices as $invoice) {
                $invoice->payment_check_attempts++;
                $invoice->next_payment_check_at = $this->nextCheckAt(
                    $invoice->payment_check_attempts,
                    $now,
                );
                $invoice->save();
            }
            // --- step 2 - jadwalkan pengecekan berikutnya - end ---

            return $invoices;
        });
    }

    /**
     * Menyusun query invoice VA pending yang sudah waktunya ditanyakan ke Xendit.
     *
     * Invoice tanpa jadwal (invoice lama, atau yang dibuat sebelum migration TOK-90) jatuh
     * tempo setelah jeda pertama sejak dibuat, sama seperti invoice baru.
     *
     * @param  CarbonImmutable  $now  Waktu acuan run ini.
     *
     * @return Builder<TransactionInvoice> Query yang belum dibatasi jumlahnya.
     */
    private function dueQuery(CarbonImmutable $now): Builder
    {
        // Kolom tanpa zona waktu berisi jam Asia/Jakarta, jadi dibandingkan dengan waktu PHP.
        $nowText = $now->format('Y-m-d H:i:s');
        $firstCheckBefore = $now->subMinutes($this->backoffMinutes()[0])->format('Y-m-d H:i:s');

        return TransactionInvoice::query()
            ->where('status', TransactionInvoice::STATUS_PENDING)
            ->where('payment_method', self::PAYMENT_METHOD_VA)
            ->where('expired_at', '>', $nowText)
            ->where(function (Builder $due) use ($nowText, $firstCheckBefore): void {
                $due->where('next_payment_check_at', '<=', $nowText)
                    ->orWhere(function (Builder $unscheduled) use ($firstCheckBefore): void {
                        $unscheduled->whereNull('next_payment_check_at')
                            ->where('created_at', '<=', $firstCheckBefore);
                    });
            })
            ->orderBy('next_payment_check_at')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Menanyakan satu invoice ke Xendit dan menerapkan pembayaran yang ditemukan.
     *
     * @param  TransactionInvoice  $invoice  Invoice yang sudah diklaim run ini.
     *
     * @return string Hasil dari `VirtualAccountPaymentService::confirmWithProvider()`.
     */
    private function checkOne(TransactionInvoice $invoice): string
    {
        // Kegagalan satu invoice tidak boleh menghentikan invoice lain dalam batch yang sama.
        try {
            return $this->payments->confirmWithProvider(
                (string) $invoice->payment_reference,
                VirtualAccountPaymentService::SOURCE_PAYMENT_CHECK,
            );
        } catch (Throwable $exception) {
            // Invoice ini dicek lagi sesuai jadwal yang sudah ditulis saat klaim.
            Log::error('Invoice payment check failed; the next scheduled check will retry.', [
                'transaction_invoice_id' => $invoice->id,
                'exception' => $exception::class,
            ]);

            return VirtualAccountPaymentService::OUTCOME_PROVIDER_UNKNOWN;
        }
    }

    /**
     * Memetakan hasil pengecekan ke kunci ringkasan command.
     *
     * @param  string  $outcome  Hasil pengecekan satu invoice.
     *
     * @return 'paid'|'unpaid'|'unknown'|'other' Kunci ringkasan.
     */
    private function summaryKey(string $outcome): string
    {
        // Hasil gerbang selain `paid` (duplikat, nominal beda, dsb.) dikelompokkan sebagai other.
        return match ($outcome) {
            VirtualAccountPaymentService::OUTCOME_PAID => 'paid',
            VirtualAccountPaymentService::OUTCOME_UNPAID => 'unpaid',
            VirtualAccountPaymentService::OUTCOME_PROVIDER_UNKNOWN => 'unknown',
            default => 'other',
        };
    }

    /* ========== PENGECEKAN PEMBAYARAN END ========== */

    /* ========== JADWAL DAN KONFIGURASI START ========== */

    /**
     * Menghitung waktu pengecekan berikutnya dari jumlah pengecekan yang sudah diambil.
     *
     * @param  int  $checksDone  Jumlah pengecekan yang sudah diambil, termasuk yang sekarang.
     * @param  CarbonImmutable  $from  Waktu acuan, biasanya sekarang.
     *
     * @return CarbonImmutable Waktu paling awal invoice boleh dicek lagi.
     */
    private function nextCheckAt(int $checksDone, CarbonImmutable $from): CarbonImmutable
    {
        // Jeda terakhir dipakai seterusnya, agar invoice yang lama tidak dibayar
        // dicek paling jarang.
        $backoffMinutes = $this->backoffMinutes();
        $lastIndex = count($backoffMinutes) - 1;

        return $from->addMinutes($backoffMinutes[min($checksDone, $lastIndex)]);
    }

    /**
     * Membaca jeda pengecekan dan menolak konfigurasi yang bisa membanjiri Xendit.
     *
     * Jeda nol atau kosong membuat invoice yang sama ditanyakan setiap menit, sehingga rate limit
     * Xendit habis dan cek sebelum `transaction:expire` ikut gagal.
     *
     * @return non-empty-list<positive-int> Jeda dalam menit.
     *
     * @throws RuntimeException Ketika konfigurasi bukan daftar bilangan bulat positif.
     */
    private function backoffMinutes(): array
    {
        // Konfigurasi rusak dihentikan di sini, sebelum sempat membanjiri Xendit.
        $minutes = config('transaction.payment_check_backoff_minutes');

        if (! $this->isPositiveIntegerList($minutes)) {
            throw new RuntimeException(
                'Configuration [transaction.payment_check_backoff_minutes] must be a list of '
                .'positive integers.',
            );
        }

        /** @var non-empty-list<positive-int> $minutes */
        return $minutes;
    }

    /**
     * Memeriksa bahwa nilai adalah daftar tidak kosong berisi bilangan bulat positif.
     *
     * @param  mixed  $value  Nilai konfigurasi yang diperiksa.
     *
     * @return bool True bila setiap elemen adalah bilangan bulat lebih dari nol.
     */
    private function isPositiveIntegerList(mixed $value): bool
    {
        // Daftar kosong juga ditolak, karena jadwal pertama dibaca dari elemen pertama.
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! is_int($item) || $item <= 0) {
                return false;
            }
        }

        return true;
    }

    /* ========== JADWAL DAN KONFIGURASI END ========== */
}
