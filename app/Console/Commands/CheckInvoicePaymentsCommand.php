<?php

namespace App\Console\Commands;

use App\Services\TransactionPaymentCheckService;
use Illuminate\Console\Command;

/**
 * Menanyakan pembayaran invoice VA pending ke Xendit dan menyelesaikan yang sudah dibayar.
 *
 * Dijalankan scheduler setiap menit sebagai jaring pengaman webhook FVA paid. Setiap invoice punya
 * jadwal cek sendiri, jadi satu run hanya mengambil invoice yang sudah jatuh tempo.
 */
class CheckInvoicePaymentsCommand extends Command
{
    protected $signature = 'transaction:check-payment
        {--limit= : Jumlah maksimum invoice yang dicek dalam satu run}';

    protected $description =
        'Ask Xendit about pending VA invoices whose payment webhook may have been missed.';

    /**
     * Menjalankan satu batch pengecekan pembayaran invoice yang jatuh tempo.
     *
     * @param  TransactionPaymentCheckService  $checker  Service pengecekan pembayaran.
     *
     * @return int Kode keluar Artisan; INVALID untuk `--limit` yang bukan bilangan bulat positif.
     */
    public function handle(TransactionPaymentCheckService $checker): int
    {
        // --- step 1 - lewati environment yang belum migrate - start ---
        if (! $checker->columnExists()) {
            $this->warn('The payment check columns are not available; the check was skipped.');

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

        // --- step 3 - cek invoice dan laporkan ringkasan - start ---
        $summary = $checker->checkDue($limit);

        $this->info(sprintf(
            'Invoice payment check completed: claimed=%d paid=%d unpaid=%d unknown=%d other=%d.',
            $summary['claimed'],
            $summary['paid'],
            $summary['unpaid'],
            $summary['unknown'],
            $summary['other'],
        ));
        // --- step 3 - cek invoice dan laporkan ringkasan - end ---

        return self::SUCCESS;
    }

    /**
     * Membaca `--limit`, atau `transaction.payment_check_batch_size` ketika opsi tidak diisi.
     *
     * @return int|null Batas batch positif, atau null ketika nilainya tidak valid.
     */
    private function batchLimit(): ?int
    {
        // Batas default dijaga di bawah rate limit Xendit; lihat config/transaction.php.
        $input = $this->option('limit') ?? config('transaction.payment_check_batch_size');
        $limit = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $limit === false ? null : $limit;
    }
}
