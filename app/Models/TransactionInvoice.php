<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransactionInvoice extends Model
{
    use HasFactory, HasUuids;

    // --- Status invoice ---
    // Belum dibayar dan masih bisa dibayar sampai `expired_at`.
    public const STATUS_PENDING = 'pending';

    // Pembayaran VA sudah dikonfirmasi Xendit lewat webhook, cron, atau cek sebelum expire.
    public const STATUS_DONE = 'done';

    // Lewat batas bayar tanpa pembayaran yang tercatat; tidak pernah berubah menjadi `done`.
    // Pembayaran yang baru tercatat sesudahnya dikembalikan ke saldo buyer.
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'transaction_invoices';

    protected $fillable = [
        'user_id_buyer',
        'checkout_key',
        'alamat_buyer',
        'alamat_buyer_latitude',
        'alamat_buyer_longitude',
        'alamat_buyer_location_source',
        'payment_slug',
        'payment_name',
        'payment_method',
        'payment_account',
        'payment_reference',
        'price',
        'status',
        'expired_at',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'alamat_buyer_latitude' => 'float',
        'alamat_buyer_longitude' => 'float',
        'stock_restored_at' => 'datetime',
        'paid_at' => 'datetime',
        'late_payment_refunded_at' => 'datetime',
    ];

    /**
     * Mengambil buyer pemilik invoice.
     *
     * @return BelongsTo<User, TransactionInvoice> Relasi Eloquent menuju buyer pemilik invoice.
     */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id_buyer');
    }

    /**
     * Mengambil transaksi per seller yang tergabung dalam invoice.
     *
     * @return HasMany<TransactionUser> Relasi Eloquent menuju seluruh transaksi seller dalam invoice.
     */
    public function transactionUsers(): HasMany
    {
        return $this->hasMany(TransactionUser::class, 'transaction_invoice_id');
    }
}
