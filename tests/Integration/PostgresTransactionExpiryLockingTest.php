<?php

namespace Tests\Integration;

use App\Models\Product;
use App\Models\TransactionInvoice;
use App\Models\TransactionProduct;
use App\Models\TransactionUser;
use App\Models\User;
use App\Services\XenditService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as HttpStatus;
use Tests\TestCase;

/**
 * Memverifikasi `transaction:expire` di PostgreSQL: lock row invoice dan batas waktu sesi UTC.
 *
 * Koneksi kedua berperan sebagai pembayaran yang sedang mengubah invoice dan belum commit.
 * Koneksi aplikasi menyerah setelah lock timeout singkat, jadi kedaluwarsa yang tidak menunggu
 * lock akan terlihat sebagai stok yang berubah, bukan test yang menggantung.
 */
class PostgresTransactionExpiryLockingTest extends TestCase
{
    use DatabaseMigrations;

    private const HOLDER_CONNECTION = 'transaction_expiry_holder';

    // Cukup singkat agar test cepat gagal; kedaluwarsa harus menunggu lalu menyerah.
    private const LOCK_TIMEOUT = '1s';

    private const STOCK_AFTER_CHECKOUT = 7;

    private const CHECKOUT_QUANTITY = 3;

    private ?Connection $holder = null;

    /**
     * Melewati driver selain PostgreSQL dan menolak database yang bukan database test.
     *
     * @return void Test hanya berlanjut di database PostgreSQL sekali pakai.
     *
     * @throws RuntimeException Ketika nama database PostgreSQL tidak terlihat sekali pakai.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped(
                'PostgreSQL transaction expiry test requires DB_CONNECTION=pgsql.'
            );
        }

        $database = basename((string) DB::connection()->getDatabaseName());

        if (preg_match('/(?:^|[_\-.])test(?:ing)?(?:$|[_\-.])/i', $database) !== 1) {
            throw new RuntimeException(
                'PostgreSQL transaction expiry test requires a database name with test/testing.'
            );
        }

        // Sejak TOK-90 command menanyakan Xendit sebelum mengedaluwarsakan invoice. Adapter palsu
        // selalu menjawab "belum dibayar", sehingga test ini tetap menguji lock dan zona waktu.
        $unpaid = new Response(HttpStatus::HTTP_OK, [], '{"has_more":false,"data":[],"links":[]}');
        $handler = HandlerStack::create(fn (): PromiseInterface => Create::promiseFor($unpaid));
        $client = new Client(['handler' => $handler]);

        $this->instance(XenditService::class, new XenditService('test-key', $client));
    }

    /**
     * Melepas koneksi kedua sebelum DatabaseMigrations menghapus schema.
     *
     * @return void Lock yang ditahan tidak pernah menghalangi rollback schema.
     */
    protected function tearDown(): void
    {
        if ($this->holder !== null) {
            $this->holder->rollBack();
            DB::purge(self::HOLDER_CONNECTION);
        }

        parent::tearDown();
    }

    /**
     * Memastikan invoice yang sedang dikunci pembayaran tidak dikedaluwarsakan.
     *
     * @return void Invoice tetap pending dan stoknya tidak berubah.
     */
    public function test_expiry_does_not_touch_an_invoice_locked_by_a_payment(): void
    {
        // --- step 1 - siapkan invoice jatuh tempo - start ---
        $fixture = $this->createDueInvoice();
        // --- step 1 - siapkan invoice jatuh tempo - end ---

        // --- step 2 - kunci invoice dari koneksi kedua - start ---
        config([
            'database.connections.'.self::HOLDER_CONNECTION => config('database.connections.pgsql'),
        ]);

        $this->holder = DB::connection(self::HOLDER_CONNECTION);
        $this->holder->beginTransaction();
        $this->holder->table('transaction_invoices')
            ->where('id', $fixture['invoice']->id)
            ->lockForUpdate()
            ->first();

        DB::statement("SET lock_timeout = '".self::LOCK_TIMEOUT."'");
        // --- step 2 - kunci invoice dari koneksi kedua - end ---

        // --- step 3 - jalankan kedaluwarsa - start ---
        $this->artisan('transaction:expire')
            ->expectsOutputToContain('selected=1 expired=0 skipped=1')
            ->assertSuccessful();
        // --- step 3 - jalankan kedaluwarsa - end ---

        // --- step 4 - periksa invoice dan stok tidak berubah - start ---
        $invoice = $fixture['invoice']->refresh();

        $this->assertSame(TransactionInvoice::STATUS_PENDING, $invoice->status);
        $this->assertSame(self::STOCK_AFTER_CHECKOUT, $fixture['product']->refresh()->stock);
        // --- step 4 - periksa invoice dan stok tidak berubah - end ---
    }

    /**
     * Memastikan batas masa tenggang tidak bergantung pada zona waktu sesi PostgreSQL.
     *
     * @return void Invoice lewat masa tenggang kedaluwarsa, invoice dalam masa tenggang tidak.
     */
    public function test_expiry_cutoff_does_not_depend_on_the_session_time_zone(): void
    {
        // --- step 1 - siapkan dua invoice di sekitar batas masa tenggang - start ---
        $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00:00'));

        $due = $this->createDueInvoice();
        $withinGrace = $this->createDueInvoice(CarbonImmutable::now()->subMinutes(2));

        DB::statement("SET TIME ZONE 'UTC'");
        // --- step 1 - siapkan dua invoice di sekitar batas masa tenggang - end ---

        // --- step 2 - jalankan kedaluwarsa - start ---
        $this->artisan('transaction:expire')
            ->expectsOutputToContain('selected=1 expired=1 skipped=0')
            ->assertSuccessful();
        // --- step 2 - jalankan kedaluwarsa - end ---

        // --- step 3 - periksa hasil per invoice - start ---
        $this->assertSame(TransactionInvoice::STATUS_EXPIRED, $due['invoice']->refresh()->status);
        $this->assertSame(
            self::STOCK_AFTER_CHECKOUT + self::CHECKOUT_QUANTITY,
            $due['product']->refresh()->stock,
        );
        $withinGraceInvoice = $withinGrace['invoice']->refresh();

        $this->assertSame(TransactionInvoice::STATUS_PENDING, $withinGraceInvoice->status);
        // --- step 3 - periksa hasil per invoice - end ---
    }

    /**
     * Membuat invoice pending satu produk yang batas bayarnya sudah lewat.
     *
     * @param  CarbonImmutable|null  $expiredAt  Batas bayar; default enam menit lalu.
     *
     * @return array{invoice: TransactionInvoice, product: Product} Invoice dan produknya.
     */
    private function createDueInvoice(?CarbonImmutable $expiredAt = null): array
    {
        // --- step 1 - buat buyer, seller, dan produk - start ---
        $buyer = User::factory()->create();
        $seller = User::factory()->create();

        $product = Product::create([
            'user_id_seller' => $seller->id,
            'name' => 'Produk Checkout',
            'price' => 10000,
            'stock' => self::STOCK_AFTER_CHECKOUT,
        ]);
        // --- step 1 - buat buyer, seller, dan produk - end ---

        // --- step 2 - buat invoice, transaksi seller, dan produknya - start ---
        $expiredAt ??= CarbonImmutable::now()->subMinutes(6);

        $invoice = TransactionInvoice::create([
            'user_id_buyer' => $buyer->id,
            'payment_method' => 'va',
            'payment_slug' => 'bca',
            'payment_name' => 'BCA Virtual Account',
            'payment_account' => '381659999000003',
            'payment_reference' => 'va-bca-reference',
            'price' => 30000,
            'status' => TransactionInvoice::STATUS_PENDING,
            'expired_at' => $expiredAt->format('Y-m-d H:i:s'),
        ]);

        $transaction = TransactionUser::create([
            'user_id_seller' => $seller->id,
            'user_id_buyer' => $buyer->id,
            'transaction_invoice_id' => $invoice->id,
            'transaction_number' => "transaction-{$invoice->id}",
            'product_price' => 30000,
        ]);

        TransactionProduct::create([
            'user_id_seller' => $seller->id,
            'user_id_buyer' => $buyer->id,
            'product_id' => $product->id,
            'transaction_user_id' => $transaction->id,
            'price' => 10000,
            'total' => self::CHECKOUT_QUANTITY,
        ]);
        // --- step 2 - buat invoice, transaksi seller, dan produknya - end ---

        return [
            'invoice' => $invoice,
            'product' => $product,
        ];
    }
}
