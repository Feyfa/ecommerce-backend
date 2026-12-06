<?php

namespace App\Services;

use App\Models\Product;
use App\Models\TransactionInvoice;
use App\Models\TransactionProduct;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Mengedaluwarsakan invoice yang tidak dibayar dan mengembalikan stoknya (`transaction:expire`).
 *
 * Checkout memotong stok sebelum pembayaran. Tanpa service ini invoice yang tidak dibayar tetap
 * `pending` selamanya dan stoknya tidak pernah bisa dijual lagi.
 *
 * Sejak TOK-90 setiap invoice ditanyakan ke Transactions API Xendit sebelum dikedaluwarsakan.
 * Ini pertahanan terakhir untuk pembayaran yang webhook-nya hilang, misalnya buyer membayar
 * beberapa menit sebelum batas sementara webhook pertama gagal dan retry Xendit baru datang di
 * menit ke-15, setelah masa tenggang habis. Tanpa cek ini invoice yang sudah dibayar menjadi
 * `expired` dan stoknya dijual lagi. Invoice hanya dikedaluwarsakan bila Xendit memastikan belum
 * ada pembayaran; jawaban yang tidak pasti membuat invoice dicoba lagi pada run berikutnya.
 *
 * @phpstan-type ExpirySummary array{
 *     selected: int,
 *     expired: int,
 *     skipped: int,
 *     paid: int,
 *     unconfirmed: int
 * }
 */
class TransactionExpiryService
{
    private const PAYMENT_METHOD_VA = 'va';

    // --- Keputusan dari pengecekan ke Xendit ---
    private const DECISION_UNPAID = 'unpaid';

    private const DECISION_PAID = 'paid';

    private const DECISION_UNCONFIRMED = 'unconfirmed';

    /**
     * Menyiapkan service dengan pencatat outbox katalog dan gerbang konfirmasi pembayaran.
     *
     * @param  OutboxRecorderService  $outboxRecorder  Mencatat sinkronisasi stok ke katalog buyer.
     * @param  VirtualAccountPaymentService  $payments  Menanyakan pembayaran VA ke Xendit.
     */
    public function __construct(
        private OutboxRecorderService $outboxRecorder,
        private VirtualAccountPaymentService $payments,
    ) {}

    /* ========== KETERSEDIAAN KOLOM START ========== */

    /**
     * Menentukan apakah migration TOK-89 sudah berjalan di environment ini.
     *
     * Deploy tidak menjalankan migration. Kalau scheduler berjalan sebelum migration, invoice lama
     * yang seharusnya ditandai tanpa pengembalian stok akan ikut dikembalikan stoknya.
     *
     * @return bool True ketika kolom `stock_restored_at` sudah ada.
     */
    public function columnExists(): bool
    {
        return Schema::hasColumn('transaction_invoices', 'stock_restored_at');
    }

    /* ========== KETERSEDIAAN KOLOM END ========== */

    /* ========== KEDALUWARSA INVOICE START ========== */

    /**
     * Mengedaluwarsakan invoice pending yang sudah lewat batas bayar ditambah masa tenggang.
     *
     * Setiap invoice ditanyakan ke Xendit lebih dulu, lalu diproses dalam transaksinya sendiri,
     * jadi satu invoice yang gagal tidak membatalkan invoice lain dalam batch yang sama.
     *
     * @param  int  $limit  Jumlah maksimum invoice yang diproses dalam satu run.
     *
     * @return ExpirySummary Jumlah yang dipilih, dikedaluwarsakan, dilewati karena berubah,
     *                       ternyata dibayar, dan belum terkonfirmasi.
     */
    public function expireDue(int $limit): array
    {
        // --- step 1 - pilih invoice yang jatuh tempo - start ---
        $cutoff = $this->expiryCutoff();
        $invoices = $this->dueInvoices($cutoff, $limit);
        // --- step 1 - pilih invoice yang jatuh tempo - end ---

        // --- step 2 - proses setiap invoice - start ---
        $summary = [
            'selected' => $invoices->count(),
            'expired' => 0,
            'skipped' => 0,
            'paid' => 0,
            'unconfirmed' => 0,
        ];

        foreach ($invoices as $invoice) {
            $summary[$this->processOne($invoice, $cutoff)]++;
        }
        // --- step 2 - proses setiap invoice - end ---

        return $summary;
    }

    /**
     * Menanyakan pembayaran satu invoice lalu mengedaluwarsakannya bila memang belum dibayar.
     *
     * @param  TransactionInvoice  $invoice  Invoice yang dipilih run ini, belum dikunci.
     * @param  string  $cutoff  Batas `expired_at` yang sama dengan saat pemilihan.
     *
     * @return 'expired'|'skipped'|'paid'|'unconfirmed' Kunci ringkasan untuk invoice ini.
     */
    private function processOne(TransactionInvoice $invoice, string $cutoff): string
    {
        // Hanya invoice yang dipastikan belum dibayar yang boleh mengembalikan stoknya.
        $decision = $this->paymentDecision($invoice);

        if ($decision !== self::DECISION_UNPAID) {
            return $decision;
        }

        return $this->expireOne($invoice->id, $cutoff) ? 'expired' : 'skipped';
    }

    /**
     * Menanyakan Xendit apakah VA invoice sudah dibayar sebelum invoice dikedaluwarsakan.
     *
     * Pembayaran yang ditemukan langsung diterapkan lewat gerbang yang sama dengan webhook,
     * sehingga invoice menjadi `done` dan stoknya tidak dikembalikan. Hanya jawaban `unpaid` yang
     * mengizinkan kedaluwarsa. Timeout, 5xx, 4xx, nominal berbeda, atau error lain membuat
     * invoice menunggu run berikutnya: mengedaluwarsakan invoice yang ternyata dibayar berarti
     * menjual barang yang sama dua kali, sedangkan menunggu satu menit lagi tidak merugikan siapa
     * pun. Invoice non-VA tidak punya pembayaran untuk ditanyakan dan langsung boleh diproses.
     *
     * @param  TransactionInvoice  $invoice  Invoice yang dipilih, dengan metode dan referensinya.
     *
     * @return 'unpaid'|'paid'|'unconfirmed' Keputusan untuk invoice ini.
     */
    private function paymentDecision(TransactionInvoice $invoice): string
    {
        // --- step 1 - lewati invoice tanpa VA untuk ditanyakan - start ---
        $reference = (string) $invoice->payment_reference;

        if ($invoice->payment_method !== self::PAYMENT_METHOD_VA || $reference === '') {
            return self::DECISION_UNPAID;
        }
        // --- step 1 - lewati invoice tanpa VA untuk ditanyakan - end ---

        // --- step 2 - tanya Xendit - start ---
        try {
            $outcome = $this->payments->confirmWithProvider(
                $reference,
                VirtualAccountPaymentService::SOURCE_EXPIRY_CHECK,
            );
        } catch (Throwable $exception) {
            Log::error('Payment check before expiry failed; the invoice waits for the next run.', [
                'transaction_invoice_id' => $invoice->id,
                'exception' => $exception::class,
            ]);

            return self::DECISION_UNCONFIRMED;
        }
        // --- step 2 - tanya Xendit - end ---

        return match ($outcome) {
            VirtualAccountPaymentService::OUTCOME_UNPAID => self::DECISION_UNPAID,
            VirtualAccountPaymentService::OUTCOME_PAID,
            VirtualAccountPaymentService::OUTCOME_ALREADY_PAID => self::DECISION_PAID,
            default => self::DECISION_UNCONFIRMED,
        };
    }

    /**
     * Mengambil invoice pending yang batas bayarnya sudah lewat sebelum titik potong.
     *
     * Row belum dikunci di sini; status dan batas bayar dicek ulang setelah lock di expireOne().
     * Hanya kolom yang dibutuhkan untuk bertanya ke Xendit yang dibaca.
     *
     * @param  string  $cutoff  Batas `expired_at` dalam jam Asia/Jakarta tanpa zona waktu.
     * @param  int  $limit  Jumlah maksimum invoice yang diambil.
     *
     * @return Collection<int, TransactionInvoice> Invoice, yang paling lama kedaluwarsa lebih dulu.
     */
    private function dueInvoices(string $cutoff, int $limit): Collection
    {
        // Yang paling lama lewat batas diproses lebih dulu agar stoknya kembali paling awal.
        return TransactionInvoice::query()
            ->select(['id', 'payment_method', 'payment_reference'])
            ->where('status', TransactionInvoice::STATUS_PENDING)
            ->where('expired_at', '<=', $cutoff)
            ->orderBy('expired_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Mengubah satu invoice menjadi expired dan mengembalikan stoknya dalam satu transaksi.
     *
     * Row invoice dikunci lalu status dan batas bayarnya dicek ulang. Simulasi pembayaran hanya
     * mengubah invoice yang masih pending, jadi invoice yang sudah dibayar di antara pemilihan dan
     * lock dilewati, dan stok tidak pernah dikembalikan dua kali walaupun dua run berjalan
     * bersamaan. Kegagalan dicatat log `error` dan invoice dicoba lagi pada run berikutnya.
     *
     * @param  string  $invoiceId  ID invoice yang dipilih run ini.
     * @param  string  $cutoff  Batas `expired_at` yang sama dengan saat pemilihan.
     *
     * @return bool True ketika invoice dikedaluwarsakan oleh panggilan ini.
     */
    private function expireOne(string $invoiceId, string $cutoff): bool
    {
        try {
            return DB::transaction(function () use ($invoiceId, $cutoff): bool {
                // --- step 1 - kunci dan cek ulang invoice - start ---
                $invoice = TransactionInvoice::query()
                    ->whereKey($invoiceId)
                    ->lockForUpdate()
                    ->first();

                $stillDue = $invoice !== null
                    && $invoice->status === TransactionInvoice::STATUS_PENDING
                    && $invoice->expired_at <= $cutoff;
                // --- step 1 - kunci dan cek ulang invoice - end ---

                if (! $stillDue) {
                    return false;
                }

                // --- step 2 - kembalikan stok dan tandai invoice - start ---
                $this->restoreStock($invoice);

                $invoice->status = TransactionInvoice::STATUS_EXPIRED;
                $invoice->stock_restored_at = Carbon::now();
                $invoice->save();
                // --- step 2 - kembalikan stok dan tandai invoice - end ---

                return true;
            });
        } catch (Throwable $exception) {
            Log::error('Transaction invoice could not be expired.', [
                'transaction_invoice_id' => $invoiceId,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * Menambahkan kembali jumlah setiap produk invoice ke stoknya dan mencatat sinkronisasinya.
     *
     * Penambahan memakai `stock = stock + qty` di database, sehingga tidak menimpa perubahan stok
     * seller yang terjadi bersamaan. Produk yang sudah dihapus seller tetap dikembalikan stoknya;
     * sinkronisasi katalog untuk produk itu hanya mengeluarkannya dari pencarian. Produk diurutkan
     * menurut ID agar dua proses yang mengunci produk yang sama selalu memakai urutan yang sama.
     *
     * @param  TransactionInvoice  $invoice  Invoice terkunci yang sedang dikedaluwarsakan.
     *
     * @return void Stok dan outbox ditulis dalam transaksi pemanggil.
     */
    private function restoreStock(TransactionInvoice $invoice): void
    {
        // --- step 1 - jumlahkan quantity per produk - start ---
        $quantities = TransactionProduct::query()
            ->join(
                'transaction_users',
                'transaction_users.id',
                '=',
                'transaction_products.transaction_user_id',
            )
            ->where('transaction_users.transaction_invoice_id', $invoice->id)
            ->groupBy('transaction_products.product_id')
            ->orderBy('transaction_products.product_id')
            ->select('transaction_products.product_id')
            ->selectRaw('SUM(transaction_products.total) as quantity')
            ->get();
        // --- step 1 - jumlahkan quantity per produk - end ---

        // --- step 2 - tambahkan stok setiap produk - start ---
        $productIds = [];

        foreach ($quantities as $row) {
            // Alias ini hanya ada di proyeksi agregat di atas, bukan di setiap TransactionProduct.
            // SUM dikembalikan sebagai int oleh SQLite dan sebagai string numerik oleh PostgreSQL.
            /** @var string $productId */
            $productId = $row->getAttribute('product_id');

            /** @var int|numeric-string $rawQuantity */
            $rawQuantity = $row->getAttribute('quantity');
            $quantity = (int) $rawQuantity;

            if ($quantity < 1) {
                continue;
            }

            Product::withTrashed()
                ->whereKey($productId)
                ->increment('stock', $quantity);

            $productIds[] = $productId;
        }
        // --- step 2 - tambahkan stok setiap produk - end ---

        // --- step 3 - catat sinkronisasi katalog - start ---
        $this->outboxRecorder->recordProductSyncMany(
            $productIds,
            OutboxRecorderService::SOURCE_TRANSACTION_EXPIRED,
        );
        // --- step 3 - catat sinkronisasi katalog - end ---
    }

    /* ========== KEDALUWARSA INVOICE END ========== */

    /* ========== KONFIGURASI START ========== */

    /**
     * Menghitung batas `expired_at` yang sudah boleh dikedaluwarsakan.
     *
     * `expired_at` disimpan dalam jam Asia/Jakarta tanpa zona waktu, jadi batas dibandingkan
     * sebagai string dengan format dan zona yang sama, bukan dengan NOW() database.
     *
     * @return string Waktu sekarang dikurangi masa tenggang, format `Y-m-d H:i:s`.
     */
    private function expiryCutoff(): string
    {
        $graceMinutes = $this->positiveIntegerConfig('transaction.expire_grace_minutes');

        return Carbon::now()->subMinutes($graceMinutes)->format('Y-m-d H:i:s');
    }

    /**
     * Membaca konfigurasi bilangan bulat positif dan menolak nilai yang salah.
     *
     * Masa tenggang nol atau salah ketik akan membuat invoice kedaluwarsa saat simulasi pembayaran
     * yang lolos cek batas bayar masih menunggu Xendit.
     *
     * @param  string  $key  Key konfigurasi di `config/transaction.php`.
     *
     * @return int Nilai konfigurasi.
     *
     * @throws RuntimeException Ketika nilai bukan bilangan bulat positif.
     */
    private function positiveIntegerConfig(string $key): int
    {
        $value = config($key);

        if (! is_int($value) || $value <= 0) {
            throw new RuntimeException("Configuration [{$key}] must be a positive integer.");
        }

        return $value;
    }

    /* ========== KONFIGURASI END ========== */
}
