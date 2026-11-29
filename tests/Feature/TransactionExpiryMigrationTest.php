<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\TransactionInvoice;
use App\Models\TransactionProduct;
use App\Models\TransactionUser;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Memverifikasi migration TOK-89 yang menandai invoice lama tanpa mengembalikan stok.
 */
class TransactionExpiryMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_29_000001_add_stock_restored_at_to_'
        .'transaction_invoices_table.php';

    // Stok setelah checkout lama memotong 3 dari 10; migration tidak boleh menambahkannya lagi.
    private const STOCK_AFTER_CHECKOUT = 7;

    private const CHECKOUT_QUANTITY = 3;

    /**
     * Memastikan hanya invoice pending yang lewat batas yang menjadi expired, tanpa stok kembali.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_migration_expires_overdue_pending_invoices_without_restoring_stock(): void
    {
        // --- step 1 - siapkan invoice lama dengan tiga kondisi - start ---
        $migration = $this->loadMigration();
        $migration->down();

        $overdue = $this->createInvoiceWithProduct(TransactionInvoice::STATUS_PENDING, -1);
        $stillPayable = $this->createInvoiceWithProduct(TransactionInvoice::STATUS_PENDING, 1);
        $paid = $this->createInvoiceWithProduct(TransactionInvoice::STATUS_DONE, -1);
        // --- step 1 - siapkan invoice lama dengan tiga kondisi - end ---

        // --- step 2 - jalankan migration - start ---
        $migration->up();
        // --- step 2 - jalankan migration - end ---

        // --- step 3 - periksa invoice yang lewat batas - start ---
        $overdueInvoice = $overdue['invoice']->fresh();

        $this->assertTrue(Schema::hasColumn('transaction_invoices', 'stock_restored_at'));
        $this->assertSame(TransactionInvoice::STATUS_EXPIRED, $overdueInvoice?->status);
        $this->assertNull($overdueInvoice?->stock_restored_at);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT, $overdue['product']->fresh()?->stock);
        // --- step 3 - periksa invoice yang lewat batas - end ---

        // --- step 4 - periksa invoice yang tidak boleh berubah - start ---
        $stillPayableInvoice = $stillPayable['invoice']->fresh();
        $paidInvoice = $paid['invoice']->fresh();

        $this->assertSame(TransactionInvoice::STATUS_PENDING, $stillPayableInvoice?->status);
        $this->assertSame(TransactionInvoice::STATUS_DONE, $paidInvoice?->status);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT, $stillPayable['product']->fresh()?->stock);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT, $paid['product']->fresh()?->stock);
        // --- step 4 - periksa invoice yang tidak boleh berubah - end ---
    }

    /**
     * Memastikan rollback tidak mengembalikan invoice expired menjadi pending.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_rollback_keeps_expired_invoices_expired(): void
    {
        // --- step 1 - tandai invoice lama lewat migration - start ---
        $migration = $this->loadMigration();
        $migration->down();

        $overdue = $this->createInvoiceWithProduct(TransactionInvoice::STATUS_PENDING, -1);

        $migration->up();
        // --- step 1 - tandai invoice lama lewat migration - end ---

        // --- step 2 - rollback migration - start ---
        $migration->down();
        // --- step 2 - rollback migration - end ---

        // --- step 3 - periksa status dan kolom - start ---
        $overdueInvoice = $overdue['invoice']->fresh();

        $this->assertFalse(Schema::hasColumn('transaction_invoices', 'stock_restored_at'));
        $this->assertSame(TransactionInvoice::STATUS_EXPIRED, $overdueInvoice?->status);
        // --- step 3 - periksa status dan kolom - end ---
    }

    /**
     * Memuat instance migration TOK-89 agar bisa dijalankan ulang di atas data yang sudah ada.
     *
     * @return Migration Migration anonim dari file migration.
     */
    private function loadMigration(): Migration
    {
        return require database_path(self::MIGRATION);
    }

    /**
     * Membuat invoice checkout satu produk yang stoknya sudah dipotong.
     *
     * @param  string  $status  Status invoice yang disimpan.
     * @param  int  $expiresInHours  Jam sampai batas bayar; negatif berarti sudah lewat.
     *
     * @return array{invoice: TransactionInvoice, product: Product} Invoice dan produknya.
     */
    private function createInvoiceWithProduct(string $status, int $expiresInHours): array
    {
        // --- step 1 - buat buyer, seller, dan produk - start ---
        $buyer = User::factory()->create();
        $seller = User::factory()->create();

        $product = Product::create([
            'user_id_seller' => $seller->id,
            'name' => 'Produk Checkout Lama',
            'price' => 10000,
            'stock' => self::STOCK_AFTER_CHECKOUT,
        ]);
        // --- step 1 - buat buyer, seller, dan produk - end ---

        // --- step 2 - buat invoice dan transaksi seller - start ---
        $invoice = TransactionInvoice::create([
            'user_id_buyer' => $buyer->id,
            'payment_method' => 'va',
            'payment_slug' => 'bca',
            'payment_name' => 'BCA Virtual Account',
            'payment_account' => '381659999000001',
            'payment_reference' => 'va-bca-reference',
            'price' => 30000,
            'status' => $status,
            'expired_at' => now()->addHours($expiresInHours)->format('Y-m-d H:i:s'),
        ]);

        $transaction = TransactionUser::create([
            'user_id_seller' => $seller->id,
            'user_id_buyer' => $buyer->id,
            'transaction_invoice_id' => $invoice->id,
            'transaction_number' => "transaction-{$invoice->id}",
            'product_price' => 30000,
        ]);
        // --- step 2 - buat invoice dan transaksi seller - end ---

        // --- step 3 - catat produk yang dibeli - start ---
        TransactionProduct::create([
            'user_id_seller' => $seller->id,
            'user_id_buyer' => $buyer->id,
            'product_id' => $product->id,
            'transaction_user_id' => $transaction->id,
            'price' => 10000,
            'total' => self::CHECKOUT_QUANTITY,
        ]);
        // --- step 3 - catat produk yang dibeli - end ---

        return [
            'invoice' => $invoice,
            'product' => $product,
        ];
    }
}
