<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Mencatat satu webhook Xendit yang sudah diterima beserta hasil pemrosesannya.
 *
 * Baris ditulis di transaksi yang sama dengan pemrosesan, jadi baris hanya ada untuk webhook yang
 * prosesnya selesai. Webhook yang gagal di tengah jalan ikut di-rollback dan diproses ulang saat
 * Xendit mencoba lagi.
 *
 * @property string $id
 * @property string $webhook_id
 * @property string $event_type
 * @property string|null $external_id
 * @property string|null $provider_id
 * @property string|null $outcome
 * @property \Carbon\CarbonImmutable|null $created_at
 * @property \Carbon\CarbonImmutable|null $updated_at
 */
class XenditWebhookEvent extends Model
{
    use HasUuids;

    public const TYPE_VIRTUAL_ACCOUNT_PAID = 'virtual_account_paid';

    public const TYPE_DISBURSEMENT = 'disbursement';

    protected $table = 'xendit_webhook_events';

    protected $fillable = [
        'webhook_id',
        'event_type',
        'external_id',
        'provider_id',
        'outcome',
    ];

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
