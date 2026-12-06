<?php

namespace App\Console\Commands;

use App\Services\TransactionExpiryService;
use Illuminate\Console\Command;

/**
 * Mengedaluwarsakan invoice yang tidak dibayar dan mengembalikan stok produknya.
 *
 * Dijalankan scheduler setiap menit. Satu run hanya mengambil invoice yang batas bayarnya sudah
 * lewat ditambah masa tenggang di `config/transaction.php`.
 */
class ExpireTransactionsCommand extends Command
{
    protected $signature = 'transaction:expire
        {--limit= : Jumlah maksimum invoice yang diproses dalam satu run}';

    protected $description =
        'Expire unpaid transaction invoices past their deadline and restore product stock.';

    /**
     * Menjalankan satu batch kedaluwarsa invoice.
     *
     * @param  TransactionExpiryService  $expiry  Service kedaluwarsa invoice.
     *
     * @return int Kode keluar Artisan; INVALID untuk `--limit` yang bukan bilangan bulat positif.
     */
    public function handle(TransactionExpiryService $expiry): int
    {
        // --- step 1 - lewati environment yang belum migrate - start ---
        // Deploy tidak menjalankan migration. Tanpa langkah ini invoice lama yang harus ditandai
        // migration tanpa pengembalian stok bisa lebih dulu diproses di sini.
        if (! $expiry->columnExists()) {
            $this->warn('The stock_restored_at column is not available; the expiry was skipped.');

            return self::SUCCESS;
        }
        // --- step 1 - lewati environment yang belum migrate - end ---

        // --- step 2 - baca batas batch - start ---
        $limit = $this->batchLimit();

        if ($limit === null) {
            $this->error('The --limit option must be a positive integer.');

            return self::INVALID;
        }
        // --- step 2 - baca batas batch - end ---

        // --- step 3 - proses invoice dan laporkan ringkasan - start ---
        $summary = $expiry->expireDue($limit);

        // `paid` = ternyata sudah dibayar di Xendit; `unconfirmed` = jawaban Xendit belum pasti.
        $this->info(sprintf(
            'Transaction expiry completed: selected=%d expired=%d skipped=%d paid=%d '
            .'unconfirmed=%d.',
            $summary['selected'],
            $summary['expired'],
            $summary['skipped'],
            $summary['paid'],
            $summary['unconfirmed'],
        ));
        // --- step 3 - proses invoice dan laporkan ringkasan - end ---

        return self::SUCCESS;
    }

    /**
     * Membaca `--limit`, atau `transaction.expire_batch_size` ketika opsi tidak diisi.
     *
     * @return int|null Batas batch positif, atau null ketika nilainya tidak valid.
     */
    private function batchLimit(): ?int
    {
        $input = $this->option('limit') ?? config('transaction.expire_batch_size');
        $limit = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $limit === false ? null : $limit;
    }
}
