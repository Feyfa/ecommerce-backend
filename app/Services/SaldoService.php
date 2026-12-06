<?php

namespace App\Services;

use App\Enums\WithdrawalStatus;
use App\Models\SaldoHistory;
use App\Models\SaldoUser;
use App\Models\User;
use Carbon\Carbon;
use DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @phpstan-type SaldoHistoryRow array{
 *     id: string,
 *     type: string|null,
 *     title: string,
 *     date: string,
 *     price: float|numeric-string|null,
 *     description: string,
 *     withdrawal_status: 'processing'|'completed'|'failed'|null
 * }
 * @phpstan-type SaldoDeductionResult array{status: 'error', message: string}|array{
 *     status: 'success',
 *     saldoHistoryId: string,
 *     refundPortion: int,
 *     incomePortion: int
 * }
 */
class SaldoService
{
    private const HISTORY_PAGE_SIZE = 30;

    private const RUPIAH_DECIMAL_PLACES = 0;

    // Nominal pengurangan terkecil dalam rupiah, sama dengan minimum tarik saldo di controller.
    private const MINIMUM_DEDUCTION_AMOUNT = 1;

    // Jenis riwayat untuk pembayaran VA yang dikembalikan karena invoice-nya sudah kedaluwarsa.
    public const TYPE_PAYMENT_REFUND = 'payment_refund';

    /**
     * Mengambil saldo milik user berdasarkan ID.
     *
     * User tanpa row saldo tetap mendapat nilai nol untuk income, refund, dan total.
     *
     * @param  string  $user_id  ID pemilik saldo yang dibaca.
     *
     * @return array{status: 'error', message: string}|array{
     *     status: 'success',
     *     saldoTotal: int|float,
     *     saldoIncome: int,
     *     saldoRefund: int
     * }
     */
    public function getSaldo(string $user_id): array
    {
        // --- step 1 - validasi input - start ---
        if (empty($user_id) || trim($user_id) == '') {
            return ['status' => 'error', 'message' => 'user id cannot be empty'];
        }
        // --- step 1 - validasi input - end ---

        // --- step 2 - ambil saldo user - start ---
        $saldoUser = SaldoUser::where('user_id', $user_id)->first();
        $saldoIncome = (int) ($saldoUser->saldo_income ?? 0);
        $saldoRefund = (int) ($saldoUser->saldo_refund ?? 0);
        $saldoTotal = $saldoIncome + $saldoRefund;
        // --- step 2 - ambil saldo user - end ---

        return [
            'status' => 'success',
            'saldoTotal' => $saldoTotal,
            'saldoIncome' => $saldoIncome,
            'saldoRefund' => $saldoRefund,
        ];
    }

    /**
     * Mengunci row saldo user dan mengembalikan total refund ditambah income.
     *
     * Harus dipanggil di dalam DB::transaction. Lock bertahan sampai transaksi selesai, sehingga
     * request lain yang mengunci row yang sama menunggu lalu membaca saldo yang sudah berubah.
     * User tanpa row saldo mendapat nol dan tidak ada row yang dikunci. SQLite mengabaikan
     * klausa lock ini.
     *
     * @param  string  $user_id  ID pemilik saldo yang dikunci.
     *
     * @return int Total saldo dalam rupiah bulat, dengan cast yang sama seperti getSaldo().
     */
    public function lockSaldoTotal(string $user_id): int
    {
        // Cast yang sama dengan getSaldo() menjaga pesan saldo di controller tetap sama.
        $saldoUser = SaldoUser::where('user_id', $user_id)
            ->lockForUpdate()
            ->first();

        $saldoIncome = (int) ($saldoUser->saldo_income ?? 0);
        $saldoRefund = (int) ($saldoUser->saldo_refund ?? 0);

        return $saldoIncome + $saldoRefund;
    }

    /**
     * Mengambil riwayat mutasi saldo user dengan filter tanggal.
     *
     * Query dibatasi ke pemilik saldo. Daftar ID mengecualikan baris yang sudah tampil di client.
     *
     * @param  string  $user_id  ID pemilik riwayat saldo.
     * @param  string  $start_date  Tanggal awal filter riwayat saldo.
     * @param  string  $end_date  Tanggal akhir filter riwayat saldo.
     * @param  list<string>  $saldo_history_current_ids  UUID riwayat yang sudah ditampilkan.
     *
     * @return array{status: 'error', message: string}|array{
     *     status: 'success',
     *     saldoHistory: Collection<int, SaldoHistoryRow>
     * }
     *
     * @throws \Carbon\Exceptions\InvalidFormatException Jika filter tanggal tidak bisa diproses.
     */
    public function getSaldoHistory(
        string $user_id,
        string $start_date,
        string $end_date,
        array $saldo_history_current_ids = [],
    ): array {
        // --- step 1 - validasi input - start ---
        if (empty($user_id) || trim($user_id) == '') {
            return ['status' => 'error', 'message' => 'user id cannot be empty'];
        }
        // --- step 1 - validasi input - end ---

        // --- step 2 - bangun query riwayat milik user - start ---
        // Query daftar dibatasi ke pemilik saldo sebelum filter dari client diterapkan.
        $saldoHistory = $this->historyRowsQuery()->where('sh.user_id', $user_id);
        // --- step 2 - bangun query riwayat milik user - end ---

        // --- step 3 - terapkan rentang tanggal - start ---
        if (
            ! empty($start_date) && trim($start_date) != '' &&
            ! empty($end_date) && trim($end_date) != ''
        ) {
            $start_date = Carbon::parse($start_date)->format('Y-m-d');
            $end_date = Carbon::parse($end_date)->format('Y-m-d');

            $saldoHistory->whereBetween(DB::raw('DATE(sh.created_at)'), [$start_date, $end_date]);
        }
        // --- step 3 - terapkan rentang tanggal - end ---

        // --- step 4 - kecualikan riwayat yang sudah tampil - start ---
        if (count($saldo_history_current_ids) > 0) {
            $saldoHistory->whereNotIn('sh.id', $saldo_history_current_ids);
        }
        // --- step 4 - kecualikan riwayat yang sudah tampil - end ---

        // --- step 5 - bentuk halaman riwayat - start ---
        // Inferensi map() memperlebar numeric-string dari hasil formatter menjadi string.
        /** @var Collection<int, SaldoHistoryRow> $rows */
        $rows = $saldoHistory->orderBy('sh.created_at', 'desc')
            ->limit(self::HISTORY_PAGE_SIZE)
            ->get()
            ->map($this->formatSaldoHistoryRow(...));
        // --- step 5 - bentuk halaman riwayat - end ---

        return ['status' => 'success', 'saldoHistory' => $rows];
    }

    /**
     * Membaca satu entri riwayat berdasarkan ID, termasuk untuk hasil pencairan.
     *
     * @param  string  $id  UUID riwayat yang dicari.
     *
     * @return array{status: 'error', message: string}|array{
     *     status: 'success',
     *     saldoHistory: array{}|SaldoHistoryRow
     * }
     *
     * @throws \Carbon\Exceptions\InvalidFormatException Jika waktu mutasi tidak bisa dibaca.
     */
    public function getSaldoById(string $id): array
    {
        // --- step 1 - validasi input - start ---
        if (empty($id) || trim($id) == '') {
            return ['status' => 'error', 'message' => 'user id cannot be empty'];
        }
        // --- step 1 - validasi input - end ---

        // --- step 2 - cari entri riwayat - start ---
        $saldoHistory = $this->historyRowsQuery()->where('sh.id', $id)->first();
        // --- step 2 - cari entri riwayat - end ---

        // --- step 3 - bentuk detail riwayat - start ---
        $saldoHistoryMap = [];

        if ($saldoHistory !== null) {
            $saldoHistoryMap = $this->formatSaldoHistoryRow($saldoHistory);
        }
        // --- step 3 - bentuk detail riwayat - end ---

        return ['status' => 'success', 'saldoHistory' => $saldoHistoryMap];
    }

    /**
     * Menyusun query riwayat beserta data transaksi, rekening, dan status penarikan.
     *
     * Dipakai daftar riwayat dan detail satu riwayat agar keduanya membaca kolom yang sama.
     *
     * @return Builder<SaldoHistory> Query yang belum dibatasi ke user atau ID tertentu.
     */
    private function historyRowsQuery(): Builder
    {
        return SaldoHistory::from('saldo_histories as sh')
            ->select(
                'sh.*',
                'tu.transaction_number',
                'ti.id as invoice_id',
                'u.name as buyer_name',
                'pu.name as payment_name',
                'pu.account as payment_account',
                'pl.slug as payment_slug',
                'sw.status as withdrawal_status'
            )
            // Relasi transaksi untuk riwayat saldo masuk.
            ->leftJoin('transaction_users as tu', 'tu.id', '=', 'sh.transaction_user_id')
            ->leftJoin('transaction_invoices as ti', 'ti.id', '=', 'tu.transaction_invoice_id')
            ->leftJoin('users as u', 'u.id', '=', 'tu.user_id_buyer')

            // Relasi payment untuk riwayat penarikan dan pengembalian saldo.
            ->leftJoin('payment_users as pu', 'pu.id', '=', 'sh.payment_user_id')
            ->leftJoin('payment_lists as pl', 'pl.id', '=', 'pu.payment_id')

            // Status pencairan hanya ada untuk baris penarikan sejak TOK-88.
            ->leftJoin('saldo_withdrawals as sw', 'sw.saldo_history_id', '=', 'sh.id');
    }

    /**
     * Membentuk baris yang sama untuk daftar riwayat dan detail hasil pencairan.
     *
     * @param  SaldoHistory  $history  Mutasi yang sudah dibaca bersama atribut hasil join.
     *
     * @return SaldoHistoryRow Baris untuk API dengan jenis, nominal, dan status penarikan.
     *
     * @throws \Carbon\Exceptions\InvalidFormatException Jika waktu mutasi tidak bisa dibaca.
     */
    private function formatSaldoHistoryRow(SaldoHistory $history): array
    {
        // --- step 1 - format waktu mutasi - start ---
        $date = Carbon::parse($history->created_at)
            ->timezone('Asia/Jakarta')
            ->translatedFormat('d F Y H:i');
        // --- step 1 - format waktu mutasi - end ---

        // --- step 2 - pilih judul mutasi - start ---
        // Jenis lama tetap ditampilkan tanpa dianggap sebagai pemasukan atau penarikan.
        $type = $history->type;
        $title = match ($type) {
            'incoming' => 'Pemasukan Saldo',
            'withdrawal' => 'Penarikan Saldo',
            'withdrawal_refund' => 'Pengembalian Saldo',
            self::TYPE_PAYMENT_REFUND => 'Pengembalian Pembayaran',
            default => 'Mutasi Saldo',
        };
        // --- step 2 - pilih judul mutasi - end ---

        // --- step 3 - pilih deskripsi mutasi - start ---
        $description = match ($type) {
            'incoming' => $this->formatIncomingHistoryDescription($history),
            'withdrawal' => $this->formatWithdrawalHistoryDescription(
                $history,
                'Penarikan Saldo Sebesar',
                'Ke',
            ),
            'withdrawal_refund' => $this->formatWithdrawalHistoryDescription(
                $history,
                'Pengembalian Penarikan Saldo Sebesar',
                'Dari',
            ),
            self::TYPE_PAYMENT_REFUND => $this->formatPaymentRefundDescription($history),
            default => 'Jenis mutasi saldo tidak dikenali.',
        };
        // --- step 3 - pilih deskripsi mutasi - end ---

        return [
            'id' => $history->id,
            'type' => $type,
            'title' => $title,
            'date' => $date,
            'price' => $history->price,
            'description' => $description,
            'withdrawal_status' => $this->withdrawalStatusOf($history),
        ];
    }

    /**
     * Membaca status penarikan hasil join untuk ditampilkan sebagai label di riwayat.
     *
     * @param  SaldoHistory  $history  Mutasi yang dibaca bersama kolom `withdrawal_status`.
     *
     * @return 'processing'|'completed'|'failed'|null Status penarikan, atau null untuk baris lain.
     */
    private function withdrawalStatusOf(SaldoHistory $history): ?string
    {
        // Penarikan sebelum TOK-88 tidak punya row status; hasilnya null, bukan dianggap berhasil.
        $rawStatus = $history->getAttribute('withdrawal_status');

        if (! is_string($rawStatus)) {
            return null;
        }

        return WithdrawalStatus::tryFrom($rawStatus)?->value;
    }

    /**
     * Menyusun keterangan pemasukan yang merujuk ke pembelian dan invoice terkait.
     *
     * @param  SaldoHistory  $history  Mutasi pemasukan dengan referensi transaksi opsional.
     *
     * @return string Deskripsi pemasukan untuk daftar dan detail.
     */
    private function formatIncomingHistoryDescription(SaldoHistory $history): string
    {
        // Nomor transaksi tetap menjadi referensi ketika LEFT JOIN tidak menemukan invoice.
        /** @var string|null $invoiceNumber */
        $invoiceNumber = $history->invoice_id ?? $history->getAttribute('transaction_number');
        /** @var string|null $buyerName */
        $buyerName = $history->getAttribute('buyer_name');

        return "Pembelian Dari {$buyerName} - INV {$invoiceNumber}";
    }

    /**
     * Menyusun keterangan pengembalian pembayaran yang merujuk ke invoice kedaluwarsa.
     *
     * @param  SaldoHistory  $history  Mutasi `payment_refund` yang merujuk invoice lewat
     *                                 `transaction_invoice_id`.
     *
     * @return string Deskripsi untuk daftar dan detail.
     */
    private function formatPaymentRefundDescription(SaldoHistory $history): string
    {
        // Invoice dibaca dari kolom riwayat, karena pengembalian ini tidak punya transaksi seller.
        /** @var string|null $invoiceId */
        $invoiceId = $history->getAttribute('transaction_invoice_id');

        return "Pembayaran Terlambat Untuk Invoice Kedaluwarsa - INV {$invoiceId}";
    }

    /**
     * Menyusun keterangan penarikan atau pengembaliannya berdasarkan nominal dan rekening.
     *
     * @param  SaldoHistory  $history  Penarikan atau pengembalian dengan atribut rekening.
     * @param  string  $prefix  Awal kalimat sebelum nominal, misalnya `Penarikan Saldo Sebesar`.
     * @param  string  $direction  Kata sebelum bank: `Ke` untuk penarikan, `Dari` untuk refund.
     *
     * @return string Deskripsi untuk daftar dan detail.
     */
    private function formatWithdrawalHistoryDescription(
        SaldoHistory $history,
        string $prefix,
        string $direction,
    ): string {
        // --- step 1 - format nominal penarikan - start ---
        // Nominal yang tidak tercatat tidak boleh terbaca sebagai penarikan Rp0.
        $price = $history->price;
        $formattedPrice = '—';

        if ($price !== null) {
            $formattedPrice = 'Rp'.number_format($price, self::RUPIAH_DECIMAL_PLACES, ',', '.');
        }
        // --- step 1 - format nominal penarikan - end ---

        // --- step 2 - ambil keterangan rekening - start ---
        // LEFT JOIN bisa kosong. Rekening yang ada tetap string agar nol di depan tidak hilang.
        $paymentSlugUpper = strtoupper($history->payment_slug ?? '');
        /** @var string|null $paymentAccount */
        $paymentAccount = $history->getAttribute('payment_account');
        /** @var string|null $paymentName */
        $paymentName = $history->getAttribute('payment_name');
        // --- step 2 - ambil keterangan rekening - end ---

        return "{$prefix} {$formattedPrice} {$direction} Bank "
            ."{$paymentSlugUpper} {$paymentAccount} ({$paymentName})";
    }

    /**
     * Memotong saldo untuk penarikan dan mencatat riwayatnya sebelum Xendit dipanggil.
     *
     * Nominal harus minimal Rp1 dan user harus ada. Row `saldo_users` lalu dikunci di dalam
     * transaksi, sehingga pengurangan saldo dan row riwayat tersimpan bersama atau tidak sama
     * sekali. Row saldo yang tidak ada atau saldo yang kurang ditolak tanpa perubahan. Jika
     * dipanggil dari transaksi lain, transaksi ini menjadi savepoint dan lock baru dilepas saat
     * transaksi luar selesai. Porsi refund dan income dikembalikan agar pengembalian saldo bisa
     * mengisi ulang bucket asalnya.
     *
     * @param  string|null  $user_id  ID pemilik saldo yang dikurangi.
     * @param  string|null  $payment_user_id  ID rekening tujuan yang dicatat di riwayat.
     * @param  int  $price  Nominal penarikan dalam rupiah bulat.
     *
     * @return SaldoDeductionResult ID riwayat dan porsi potongan, atau pesan jika tidak disimpan.
     *
     * @throws \Throwable Jika query gagal; perubahan saldo dan riwayat di-rollback bersama.
     */
    public function deductWithdrawalBalance(
        ?string $user_id = null,
        ?string $payment_user_id = null,
        int $price = 0,
    ): array {
        // --- step 1 - validasi nominal - start ---
        // Mengurangi angka negatif justru menambah saldo, dan kelebihannya bisa ditarik lagi
        // lewat /api/saldo-withdraw. Penjaga ini tetap ada walaupun controller sudah membatasi.
        if ($price < self::MINIMUM_DEDUCTION_AMOUNT) {
            return ['status' => 'error', 'message' => 'price must be at least 1'];
        }
        // --- step 1 - validasi nominal - end ---

        // --- step 2 - validasi user - start ---
        if ($user_id === null || ! User::where('id', $user_id)->exists()) {
            return ['status' => 'error', 'message' => 'user not found'];
        }
        // --- step 2 - validasi user - end ---

        // --- step 3 - kurangi saldo dalam transaksi - start ---
        // Generic DB::transaction melebarkan literal status menjadi string biasa.
        /** @var SaldoDeductionResult $deduction */
        $deduction = DB::transaction(
            fn (): array => $this->deductLockedSaldo($user_id, $payment_user_id, $price)
        );
        // --- step 3 - kurangi saldo dalam transaksi - end ---

        return $deduction;
    }

    /**
     * Mengurangi row saldo yang dikunci lalu menulis riwayat penarikan di transaksi aktif.
     *
     * Hanya dipanggil dari dalam DB::transaction. `FOR UPDATE` membuat penarikan lain milik user
     * yang sama menunggu sampai transaksi ini selesai. Tanpa lock, dua penarikan bisa membaca
     * saldo yang sama dan keduanya lolos cek kecukupan. SQLite mengabaikan klausa lock ini.
     *
     * @param  string  $user_id  ID pemilik saldo yang sudah divalidasi.
     * @param  string|null  $payment_user_id  ID rekening tujuan yang dicatat di riwayat.
     * @param  int  $price  Nominal penarikan positif dalam rupiah bulat.
     *
     * @return SaldoDeductionResult ID riwayat dan porsi potongan, atau pesan jika saldo kurang.
     */
    private function deductLockedSaldo(
        string $user_id,
        ?string $payment_user_id,
        int $price,
    ): array {
        // --- step 1 - kunci row saldo user - start ---
        $saldoUser = SaldoUser::where('user_id', $user_id)
            ->lockForUpdate()
            ->first();

        if ($saldoUser === null) {
            return ['status' => 'error', 'message' => 'saldo not found'];
        }
        // --- step 1 - kunci row saldo user - end ---

        // --- step 2 - cek kecukupan saldo - start ---
        // Sebelumnya kekurangan dipotong diam-diam menjadi nol, sehingga provider mengirim
        // nominal penuh sedangkan saldo hanya berkurang sebagian.
        $saldoRefund = (int) ($saldoUser->saldo_refund ?? 0);
        $saldoIncome = (int) ($saldoUser->saldo_income ?? 0);
        $saldoBefore = $saldoRefund + $saldoIncome;

        if ($saldoBefore < $price) {
            return ['status' => 'error', 'message' => 'saldo is not enough'];
        }
        // --- step 2 - cek kecukupan saldo - end ---

        // --- step 3 - kurangi saldo mulai dari refund - start ---
        // Refund tetap dipakai lebih dulu. Income hanya ditulis ketika ikut terpotong, sama
        // dengan perilaku sebelumnya.
        $refundDeduction = min($saldoRefund, $price);
        $incomeDeduction = $price - $refundDeduction;

        $saldoUser->saldo_refund = $saldoRefund - $refundDeduction;

        if ($incomeDeduction > 0) {
            $saldoUser->saldo_income = $saldoIncome - $incomeDeduction;
        }

        $saldoUser->save();
        // --- step 3 - kurangi saldo mulai dari refund - end ---

        // --- step 4 - buat riwayat saldo - start ---
        $saldoHistory = SaldoHistory::create([
            'user_id' => $user_id,
            'transaction_user_id' => null,
            'payment_user_id' => $payment_user_id,
            'type' => 'withdrawal',
            'price' => $price,
            'saldo_before' => $saldoBefore,
            'saldo_after' => $saldoBefore - $price,
        ]);
        // --- step 4 - buat riwayat saldo - end ---

        return [
            'status' => 'success',
            'saldoHistoryId' => $saldoHistory->id,
            'refundPortion' => $refundDeduction,
            'incomePortion' => $incomeDeduction,
        ];
    }

    /**
     * Mengembalikan saldo penarikan yang gagal ke bucket asalnya dan mencatat riwayatnya.
     *
     * Harus dipanggil di dalam DB::transaction milik pemanggil, setelah row penarikan dikunci,
     * sehingga satu penarikan tidak bisa dikembalikan dua kali. Row `saldo_users` dikunci dengan
     * `FOR UPDATE` yang sama seperti kredit income dan penarikan, agar nilai saldo tidak ditimpa
     * nilai lama. Riwayat `withdrawal_refund` menjaga saldo sebelum dan sesudah tetap nyambung.
     *
     * @param  string  $user_id  ID pemilik saldo yang menerima pengembalian.
     * @param  string|null  $payment_user_id  Rekening tujuan penarikan untuk deskripsi riwayat.
     * @param  int  $refundPortion  Rupiah yang dulu dipotong dari saldo refund.
     * @param  int  $incomePortion  Rupiah yang dulu dipotong dari saldo income.
     *
     * @return string ID riwayat pengembalian yang baru dibuat.
     *
     * @throws RuntimeException Jika row saldo tidak ada; transaksi pemanggil di-rollback.
     */
    public function refundWithdrawalBalance(
        string $user_id,
        ?string $payment_user_id,
        int $refundPortion,
        int $incomePortion,
    ): string {
        // --- step 1 - kunci row saldo user - start ---
        // Row ini pasti ada karena penarikan memotongnya; ketiadaannya berarti data rusak.
        $saldoUser = SaldoUser::where('user_id', $user_id)
            ->lockForUpdate()
            ->first();

        if ($saldoUser === null) {
            throw new RuntimeException('Saldo row for a withdrawal refund was not found.');
        }
        // --- step 1 - kunci row saldo user - end ---

        // --- step 2 - kembalikan saldo ke bucket asal - start ---
        $saldoRefund = (int) ($saldoUser->saldo_refund ?? 0);
        $saldoIncome = (int) ($saldoUser->saldo_income ?? 0);
        $saldoBefore = $saldoRefund + $saldoIncome;
        $refundTotal = $refundPortion + $incomePortion;

        $saldoUser->saldo_refund = $saldoRefund + $refundPortion;
        $saldoUser->saldo_income = $saldoIncome + $incomePortion;
        $saldoUser->save();
        // --- step 2 - kembalikan saldo ke bucket asal - end ---

        // --- step 3 - buat riwayat pengembalian - start ---
        $saldoHistory = SaldoHistory::create([
            'user_id' => $user_id,
            'transaction_user_id' => null,
            'payment_user_id' => $payment_user_id,
            'type' => 'withdrawal_refund',
            'price' => $refundTotal,
            'saldo_before' => $saldoBefore,
            'saldo_after' => $saldoBefore + $refundTotal,
        ]);
        // --- step 3 - buat riwayat pengembalian - end ---

        return $saldoHistory->id;
    }

    /**
     * Mengembalikan pembayaran VA yang terlambat tercatat ke saldo refund buyer.
     *
     * Kasus ini terjadi bila buyer membayar sebelum batas, tetapi semua jalur konfirmasi
     * (webhook, retry, cron, dan cek sebelum expire) baru menangkapnya setelah invoice
     * dikedaluwarsakan dan stoknya dikembalikan. Pesanan tidak dihidupkan lagi karena stok itu
     * mungkin sudah dibeli orang lain. Uang buyer sudah ada di saldo Xendit perusahaan, jadi
     * nominalnya masuk ke `saldo_refund` dan bisa ditarik buyer lewat tarik saldo.
     *
     * Harus dipanggil di dalam DB::transaction milik pemanggil, setelah row invoice dikunci dan
     * status kedaluwarsanya dicek ulang. Unique `(transaction_invoice_id, type)` menolak riwayat
     * kedua untuk invoice yang sama, sehingga pengembalian ganda gagal dan seluruh transaksi
     * pemanggil di-rollback.
     *
     * @param  string  $user_id  ID buyer pemilik invoice.
     * @param  string  $transaction_invoice_id  Invoice kedaluwarsa yang ternyata sudah dibayar.
     * @param  int  $amount  Nominal yang dibayar buyer dalam rupiah bulat.
     *
     * @return string ID riwayat pengembalian yang baru dibuat.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException Jika row saldo tetap tidak ada
     *                                                              setelah dibuat.
     */
    public function creditLatePaymentRefund(
        string $user_id,
        string $transaction_invoice_id,
        int $amount,
    ): string {
        // --- step 1 - buat row saldo kosong bila belum ada - start ---
        // Buyer yang belum pernah berjualan tidak punya row saldo. Sama seperti kredit income
        // pertama, row dibuat dulu agar ada yang bisa dikunci; insert ini melewati Eloquent,
        // jadi `id` dan timestamps diisi di sini.
        $timestamp = now();

        SaldoUser::query()->insertOrIgnore([
            'id' => (string) Str::orderedUuid(),
            'user_id' => $user_id,
            'saldo_income' => 0,
            'saldo_refund' => 0,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        // --- step 1 - buat row saldo kosong bila belum ada - end ---

        // --- step 2 - kunci row saldo buyer - start ---
        // Lock yang sama dengan penarikan dan kredit income, agar nilai saldo tidak ditimpa
        // bacaan lama oleh transaksi lain milik user ini.
        $saldoUser = SaldoUser::where('user_id', $user_id)
            ->lockForUpdate()
            ->firstOrFail();
        // --- step 2 - kunci row saldo buyer - end ---

        // --- step 3 - tambah saldo refund - start ---
        $saldoRefund = (int) ($saldoUser->saldo_refund ?? 0);
        $saldoIncome = (int) ($saldoUser->saldo_income ?? 0);
        $saldoBefore = $saldoRefund + $saldoIncome;

        $saldoUser->saldo_refund = $saldoRefund + $amount;
        $saldoUser->save();
        // --- step 3 - tambah saldo refund - end ---

        // --- step 4 - buat riwayat pengembalian pembayaran - start ---
        $saldoHistory = SaldoHistory::create([
            'user_id' => $user_id,
            'transaction_user_id' => null,
            'transaction_invoice_id' => $transaction_invoice_id,
            'payment_user_id' => null,
            'type' => self::TYPE_PAYMENT_REFUND,
            'price' => $amount,
            'saldo_before' => $saldoBefore,
            'saldo_after' => $saldoBefore + $amount,
        ]);
        // --- step 4 - buat riwayat pengembalian pembayaran - end ---

        return $saldoHistory->id;
    }
}
