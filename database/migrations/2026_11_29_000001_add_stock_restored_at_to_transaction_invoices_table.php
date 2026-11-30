<?php

use App\Models\TransactionInvoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DUE_INDEX = 'transaction_invoices_expiry_due_index';

    /**
     * Menyiapkan kedaluwarsa invoice dan menandai invoice lama yang sudah lewat batas bayar.
     *
     * Sebelum TOK-89 tidak ada proses yang menindaklanjuti `expired_at`, sehingga invoice yang
     * tidak dibayar tetap `pending` dan stok yang dipotong saat checkout tidak pernah kembali.
     * Invoice yang sudah lewat batas saat migration ini jalan ditandai `expired` TANPA
     * mengembalikan stok, sesuai keputusan TOK-89: seller mengubah stok dengan mengisi angka baru,
     * jadi seller yang sudah mengoreksi stoknya akan mendapat stok melebihi barang fisik kalau
     * stok lama ikut dikembalikan. `stock_restored_at` invoice lama dibiarkan kosong sebagai
     * penanda bahwa stoknya sengaja tidak dikembalikan.
     *
     * Urutan dengan scheduler: `transaction:expire` melewati prosesnya selama kolom
     * `stock_restored_at` belum ada. Deploy tidak menjalankan migration, jadi tanpa penjaga itu
     * scheduler bisa mengembalikan stok invoice lama sebelum migration ini menandainya. Di
     * PostgreSQL, Laravel menjalankan migration dalam satu transaksi, sehingga kolom baru dan
     * penandaan invoice lama terlihat bersamaan oleh scheduler.
     *
     * @return void Perubahan diterapkan langsung pada schema dan data database aktif.
     */
    public function up(): void
    {
        // --- step 1 - tambah penanda pengembalian stok - start ---
        Schema::table('transaction_invoices', function (Blueprint $table): void {
            // Tanpa zona waktu, sama seperti `expired_at` dan pelajaran TOK-88: jam Asia/Jakarta
            // yang ditulis Laravel tidak boleh dibaca ulang memakai zona sesi PostgreSQL.
            $table->timestamp('stock_restored_at', 6)->nullable();

            // Scheduler mencari invoice pending yang `expired_at`-nya sudah lewat.
            $table->index(['status', 'expired_at'], self::DUE_INDEX);
        });
        // --- step 1 - tambah penanda pengembalian stok - end ---

        // --- step 2 - tandai invoice lama yang sudah lewat batas bayar - start ---
        // Waktu diambil dari PHP (Asia/Jakarta), bukan NOW() SQL, karena `expired_at` disimpan
        // dalam jam Asia/Jakarta tanpa zona waktu sedangkan sesi PostgreSQL bisa memakai UTC.
        $now = Carbon::now()->format('Y-m-d H:i:s');

        DB::table('transaction_invoices')
            ->where('status', TransactionInvoice::STATUS_PENDING)
            ->where('expired_at', '<=', $now)
            ->update([
                'status' => TransactionInvoice::STATUS_EXPIRED,
                'updated_at' => $now,
            ]);
        // --- step 2 - tandai invoice lama yang sudah lewat batas bayar - end ---
    }

    /**
     * Menghapus penanda pengembalian stok dan index scheduler.
     *
     * Status `expired` sengaja tidak dikembalikan ke `pending`. VA invoice tersebut sudah
     * kedaluwarsa di Xendit, jadi mengembalikannya hanya memunculkan lagi tombol bayar untuk VA
     * yang pasti ditolak. Setelah rollback, `pending_payment` tidak lagi menghitung invoice itu.
     *
     * @return void Perubahan diterapkan langsung pada schema database aktif.
     */
    public function down(): void
    {
        Schema::table('transaction_invoices', function (Blueprint $table): void {
            $table->dropIndex(self::DUE_INDEX);
            $table->dropColumn('stock_restored_at');
        });
    }
};
