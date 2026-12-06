<?php

use App\Services\XenditService;

return [
    // Kredensial API
    'key' => env('XENDIT_KEY', ''),

    // Verification Token dari Webhook Settings di dashboard Xendit. Setiap business (local,
    // staging, production) punya token sendiri, dan Xendit mengirimnya di header
    // `x-callback-token`. Nilai kosong membuat semua webhook ditolak (fail closed); status tetap
    // tercatat lewat cron `transaction:check-payment` dan `withdrawal:check`.
    'webhook_token' => env('XENDIT_WEBHOOK_TOKEN', ''),

    // Batas waktu semua request Xendit; alasan nilai default ada di XenditService.
    'connect_timeout_seconds' => env(
        'XENDIT_CONNECT_TIMEOUT_SECONDS',
        XenditService::DEFAULT_CONNECT_TIMEOUT_SECONDS,
    ),
    'request_timeout_seconds' => env(
        'XENDIT_REQUEST_TIMEOUT_SECONDS',
        XenditService::DEFAULT_REQUEST_TIMEOUT_SECONDS,
    ),
];
