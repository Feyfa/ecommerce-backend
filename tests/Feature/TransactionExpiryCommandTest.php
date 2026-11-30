<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Models\Product;
use App\Models\TransactionInvoice;
use App\Models\TransactionProduct;
use App\Models\TransactionUser;
use App\Models\User;
use App\Services\OutboxRecorderService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Memverifikasi `transaction:expire`: kedaluwarsa invoice dan pengembalian stoknya tepat sekali.
 */
class TransactionExpiryCommandTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_29_000001_add_stock_restored_at_to_'
        .'transaction_invoices_table.php';

    private const STOCK_AFTER_CHECKOUT = 7;

    // Lebih lama dari masa tenggang 5 menit di config/transaction.php.
    private const MINUTES_PAST_GRACE = 6;

    // Masih di dalam masa tenggang 5 menit.
    private const MINUTES_WITHIN_GRACE = 2;

    /* ========== KEDALUWARSA DAN STOK START ========== */

    /**
     * Memastikan invoice lewat masa tenggang menjadi expired dan stok setiap produk kembali.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_overdue_invoice_expires_and_restores_stock_per_product(): void
    {
        // --- step 1 - siapkan invoice dua seller dengan produk berulang - start ---
        $firstProduct = $this->createProduct();
        $secondProduct = $this->createProduct();

        $invoice = $this->createInvoice(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subMinutes(self::MINUTES_PAST_GRACE),
            [[$firstProduct, 2], [$firstProduct, 1], [$secondProduct, 4]],
        );
        // --- step 1 - siapkan invoice dua seller dengan produk berulang - end ---

        // --- step 2 - jalankan command - start ---
        $this->artisan('transaction:expire')
            ->expectsOutputToContain('selected=1 expired=1 skipped=0')
            ->assertSuccessful();
        // --- step 2 - jalankan command - end ---

        // --- step 3 - periksa invoice dan stok - start ---
        $expiredInvoice = $invoice->fresh();

        $this->assertSame(TransactionInvoice::STATUS_EXPIRED, $expiredInvoice?->status);
        $this->assertNotNull($expiredInvoice?->stock_restored_at);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT + 3, $firstProduct->fresh()?->stock);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT + 4, $secondProduct->fresh()?->stock);
        // --- step 3 - periksa invoice dan stok - end ---

        // --- step 4 - periksa sinkronisasi katalog - start ---
        $outbox = OutboxMessage::query()->orderBy('aggregate_id')->get();
        $expectedIds = collect([$firstProduct->id, $secondProduct->id])->sort()->values()->all();

        $this->assertSame($expectedIds, $outbox->pluck('aggregate_id')->all());
        $this->assertSame(
            [OutboxRecorderService::SOURCE_TRANSACTION_EXPIRED],
            $outbox->pluck('payload.source')->unique()->values()->all(),
        );
        // --- step 4 - periksa sinkronisasi katalog - end ---
    }

    /**
     * Memastikan produk yang sudah dihapus seller tetap menerima stoknya kembali.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_deleted_product_still_gets_its_stock_back(): void
    {
        // --- step 1 - siapkan invoice dengan produk terhapus - start ---
        $product = $this->createProduct();

        $this->createInvoice(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subMinutes(self::MINUTES_PAST_GRACE),
            [[$product, 3]],
        );

        $product->delete();
        // --- step 1 - siapkan invoice dengan produk terhapus - end ---

        // --- step 2 - jalankan command dan periksa stok - start ---
        $this->artisan('transaction:expire')->assertSuccessful();

        $restoredProduct = Product::withTrashed()->find($product->id);

        $this->assertSame(self::STOCK_AFTER_CHECKOUT + 3, $restoredProduct?->stock);
        // --- step 2 - jalankan command dan periksa stok - end ---
    }

    /**
     * Memastikan invoice yang belum jatuh tempo atau tidak pending tidak disentuh.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_invoices_that_are_not_due_are_left_alone(): void
    {
        // --- step 1 - siapkan empat invoice yang tidak boleh berubah - start ---
        $withinGrace = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subMinutes(self::MINUTES_WITHIN_GRACE),
        );
        $stillPayable = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->addHour(),
        );
        $paid = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_DONE,
            Carbon::now()->subDay(),
        );
        $alreadyExpired = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_EXPIRED,
            Carbon::now()->subDay(),
        );
        // --- step 1 - siapkan empat invoice yang tidak boleh berubah - end ---

        // --- step 2 - jalankan command - start ---
        $this->artisan('transaction:expire')
            ->expectsOutputToContain('selected=0 expired=0 skipped=0')
            ->assertSuccessful();
        // --- step 2 - jalankan command - end ---

        // --- step 3 - periksa status dan stok tetap - start ---
        $cases = [
            [$withinGrace, TransactionInvoice::STATUS_PENDING],
            [$stillPayable, TransactionInvoice::STATUS_PENDING],
            [$paid, TransactionInvoice::STATUS_DONE],
            [$alreadyExpired, TransactionInvoice::STATUS_EXPIRED],
        ];

        foreach ($cases as [$fixture, $expectedStatus]) {
            $this->assertSame($expectedStatus, $fixture['invoice']->fresh()?->status);
            $this->assertSame(self::STOCK_AFTER_CHECKOUT, $fixture['product']->fresh()?->stock);
        }

        $this->assertDatabaseCount('outbox_messages', 0);
        // --- step 3 - periksa status dan stok tetap - end ---
    }

    /**
     * Memastikan stok tidak kembali dua kali saat command dijalankan berulang.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_running_twice_restores_stock_once(): void
    {
        // --- step 1 - siapkan satu invoice jatuh tempo - start ---
        $fixture = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subMinutes(self::MINUTES_PAST_GRACE),
        );
        // --- step 1 - siapkan satu invoice jatuh tempo - end ---

        // --- step 2 - jalankan command dua kali - start ---
        $this->artisan('transaction:expire')->assertSuccessful();

        $this->artisan('transaction:expire')
            ->expectsOutputToContain('selected=0 expired=0 skipped=0')
            ->assertSuccessful();
        // --- step 2 - jalankan command dua kali - end ---

        // --- step 3 - periksa stok hanya bertambah sekali - start ---
        $this->assertSame(self::STOCK_AFTER_CHECKOUT + 1, $fixture['product']->fresh()?->stock);
        $this->assertDatabaseCount('outbox_messages', 1);
        // --- step 3 - periksa stok hanya bertambah sekali - end ---
    }

    /**
     * Memastikan invoice yang dibayar di antara pemilihan dan lock tidak dikedaluwarsakan.
     *
     * @return void Invoice tetap done dan stoknya tidak dikembalikan.
     */
    public function test_invoice_paid_after_selection_is_skipped(): void
    {
        // --- step 1 - siapkan invoice jatuh tempo - start ---
        $fixture = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subMinutes(self::MINUTES_PAST_GRACE),
        );
        // --- step 1 - siapkan invoice jatuh tempo - end ---

        // --- step 2 - bayar invoice tepat setelah query pemilihan - start ---
        // Query pemilihan adalah satu-satunya query yang memakai LIMIT tanpa FOR UPDATE.
        $paid = false;

        DB::listen(function (QueryExecuted $query) use ($fixture, &$paid): void {
            $hasLimit = str_contains($query->sql, 'limit');
            $isSelection = $hasLimit && ! str_contains($query->sql, 'for update');

            if ($paid || ! $isSelection) {
                return;
            }

            $paid = true;

            DB::table('transaction_invoices')
                ->where('id', $fixture['invoice']->id)
                ->update(['status' => TransactionInvoice::STATUS_DONE]);
        });
        // --- step 2 - bayar invoice tepat setelah query pemilihan - end ---

        // --- step 3 - jalankan command - start ---
        $this->artisan('transaction:expire')
            ->expectsOutputToContain('selected=1 expired=0 skipped=1')
            ->assertSuccessful();
        // --- step 3 - jalankan command - end ---

        // --- step 4 - periksa invoice dan stok - start ---
        $this->assertTrue($paid);
        $this->assertSame(TransactionInvoice::STATUS_DONE, $fixture['invoice']->fresh()?->status);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT, $fixture['product']->fresh()?->stock);
        $this->assertDatabaseCount('outbox_messages', 0);
        // --- step 4 - periksa invoice dan stok - end ---
    }

    /* ========== KEDALUWARSA DAN STOK END ========== */

    /* ========== BATAS RUN START ========== */

    /**
     * Memastikan satu run memproses paling banyak sejumlah limit, yang paling lama lebih dulu.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_one_run_expires_at_most_the_limit(): void
    {
        // --- step 1 - siapkan tiga invoice jatuh tempo - start ---
        $oldest = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subHours(3),
        );
        $older = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subHours(2),
        );
        $newest = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subHour(),
        );
        // --- step 1 - siapkan tiga invoice jatuh tempo - end ---

        // --- step 2 - jalankan dengan limit dua - start ---
        $this->artisan('transaction:expire', ['--limit' => 2])
            ->expectsOutputToContain('selected=2 expired=2 skipped=0')
            ->assertSuccessful();
        // --- step 2 - jalankan dengan limit dua - end ---

        // --- step 3 - periksa urutan pemrosesan - start ---
        $this->assertSame(TransactionInvoice::STATUS_EXPIRED, $oldest['invoice']->fresh()?->status);
        $this->assertSame(TransactionInvoice::STATUS_EXPIRED, $older['invoice']->fresh()?->status);
        $this->assertSame(TransactionInvoice::STATUS_PENDING, $newest['invoice']->fresh()?->status);
        // --- step 3 - periksa urutan pemrosesan - end ---
    }

    /**
     * Memastikan limit yang bukan bilangan bulat positif ditolak.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_invalid_limit_is_rejected(): void
    {
        $this->artisan('transaction:expire', ['--limit' => 0])
            ->expectsOutputToContain('The --limit option must be a positive integer.')
            ->assertFailed();
    }

    /**
     * Memastikan command tidak memproses apa pun sebelum migration TOK-89 berjalan.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_expiry_is_skipped_until_the_migration_runs(): void
    {
        // --- step 1 - siapkan invoice jatuh tempo tanpa kolom baru - start ---
        $migration = $this->loadMigration();
        $migration->down();

        $fixture = $this->createInvoiceWithOwnProduct(
            TransactionInvoice::STATUS_PENDING,
            Carbon::now()->subDay(),
        );
        // --- step 1 - siapkan invoice jatuh tempo tanpa kolom baru - end ---

        // --- step 2 - jalankan command - start ---
        $this->artisan('transaction:expire')
            ->expectsOutputToContain('the expiry was skipped')
            ->assertSuccessful();
        // --- step 2 - jalankan command - end ---

        // --- step 3 - periksa tidak ada perubahan - start ---
        $invoice = $fixture['invoice']->fresh();

        $this->assertSame(TransactionInvoice::STATUS_PENDING, $invoice?->status);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT, $fixture['product']->fresh()?->stock);
        // --- step 3 - periksa tidak ada perubahan - end ---
    }

    /* ========== BATAS RUN END ========== */

    /* ========== SCHEDULER START ========== */

    /**
     * Memastikan scheduler menjalankan kedaluwarsa setiap menit tanpa run yang tumpang tindih.
     *
     * @return void Kegagalan dinyatakan lewat assertion.
     */
    public function test_scheduler_runs_the_expiry_every_minute_without_overlap(): void
    {
        // --- step 1 - cari jadwal kedaluwarsa - start ---
        $events = app(Schedule::class)->events();
        $expiries = array_filter(
            $events,
            fn (Event $event): bool => str_contains((string) $event->command, 'transaction:expire'),
        );
        // --- step 1 - cari jadwal kedaluwarsa - end ---

        // --- step 2 - periksa frekuensi dan penjaga overlap - start ---
        $this->assertCount(1, $expiries);

        $expiry = array_values($expiries)[0];

        $this->assertSame('* * * * *', $expiry->expression);
        $this->assertTrue($expiry->withoutOverlapping);
        // --- step 2 - periksa frekuensi dan penjaga overlap - end ---
    }

    /* ========== SCHEDULER END ========== */

    /* ========== TEST HELPERS START ========== */

    /**
     * Memuat instance migration TOK-89.
     *
     * @return Migration Migration anonim dari file migration.
     */
    private function loadMigration(): Migration
    {
        return require database_path(self::MIGRATION);
    }

    /**
     * Membuat produk seller baru yang stoknya sudah dipotong checkout.
     *
     * @return Product Produk dengan stok STOCK_AFTER_CHECKOUT.
     */
    private function createProduct(): Product
    {
        $seller = User::factory()->create();

        return Product::create([
            'user_id_seller' => $seller->id,
            'name' => 'Produk Checkout',
            'price' => 10000,
            'stock' => self::STOCK_AFTER_CHECKOUT,
        ]);
    }

    /**
     * Membuat invoice dengan satu produk miliknya sendiri berjumlah satu.
     *
     * @param  string  $status  Status invoice.
     * @param  Carbon  $expiredAt  Batas bayar invoice.
     *
     * @return array{invoice: TransactionInvoice, product: Product} Invoice dan produknya.
     */
    private function createInvoiceWithOwnProduct(string $status, Carbon $expiredAt): array
    {
        $product = $this->createProduct();
        $invoice = $this->createInvoice($status, $expiredAt, [[$product, 1]]);

        return [
            'invoice' => $invoice,
            'product' => $product,
        ];
    }

    /**
     * Membuat invoice checkout dengan satu transaksi seller per pemilik produk.
     *
     * @param  string  $status  Status invoice.
     * @param  Carbon  $expiredAt  Batas bayar invoice.
     * @param  list<array{0: Product, 1: int}>  $items  Produk dan jumlah yang dibeli.
     *
     * @return TransactionInvoice Invoice yang dibuat.
     */
    private function createInvoice(
        string $status,
        Carbon $expiredAt,
        array $items,
    ): TransactionInvoice {
        // --- step 1 - buat invoice buyer - start ---
        $buyer = User::factory()->create();

        $invoice = TransactionInvoice::create([
            'user_id_buyer' => $buyer->id,
            'payment_method' => 'va',
            'payment_slug' => 'bca',
            'payment_name' => 'BCA Virtual Account',
            'payment_account' => '381659999000002',
            'payment_reference' => 'va-bca-reference',
            'price' => 50000,
            'status' => $status,
            'expired_at' => $expiredAt->format('Y-m-d H:i:s'),
        ]);
        // --- step 1 - buat invoice buyer - end ---

        // --- step 2 - buat transaksi seller dan produknya - start ---
        $transactions = [];

        foreach ($items as [$product, $quantity]) {
            $sellerId = $product->user_id_seller;

            $transactions[$sellerId] ??= TransactionUser::create([
                'user_id_seller' => $sellerId,
                'user_id_buyer' => $buyer->id,
                'transaction_invoice_id' => $invoice->id,
                'transaction_number' => "transaction-{$invoice->id}-{$sellerId}",
                'product_price' => 10000,
            ]);

            TransactionProduct::create([
                'user_id_seller' => $sellerId,
                'user_id_buyer' => $buyer->id,
                'product_id' => $product->id,
                'transaction_user_id' => $transactions[$sellerId]->id,
                'price' => 10000,
                'total' => $quantity,
            ]);
        }
        // --- step 2 - buat transaksi seller dan produknya - end ---

        return $invoice;
    }

    /* ========== TEST HELPERS END ========== */
}
