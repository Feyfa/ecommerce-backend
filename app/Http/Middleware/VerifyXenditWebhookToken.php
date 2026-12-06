<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Memastikan request webhook benar-benar dikirim oleh Xendit sebelum data bisnis dibaca.
 */
class VerifyXenditWebhookToken
{
    private const TOKEN_HEADER = 'x-callback-token';

    /**
     * Mencocokkan header `x-callback-token` dengan Verification Token business di config.
     *
     * Route webhook berada di luar autentikasi user, jadi token ini satu-satunya bukti bahwa
     * pengirimnya Xendit. Tanpa pemeriksaan ini siapa pun bisa menandai invoice dibayar atau
     * penarikan gagal, lalu mengambil barang atau saldo. Token kosong di config menolak semua
     * webhook (fail closed), sehingga environment yang lupa diisi tidak pernah terbuka. Xendit
     * akan mencoba lagi sampai 24 jam, dan cron jaring pengaman tetap mencatat statusnya.
     * Perbandingan memakai `hash_equals` agar lama perbandingan tidak membocorkan isi token.
     * Token tidak pernah ditulis ke log.
     *
     * @param  Request  $request  Request webhook dari Xendit.
     * @param  Closure  $next  Callback middleware berikutnya pada pipeline request.
     *
     * @return Response 401 untuk token kosong atau salah, selain itu respons handler berikutnya.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // --- step 1 - baca token yang diharapkan - start ---
        $expectedToken = $this->configuredToken();

        if ($expectedToken === '') {
            Log::warning('Xendit webhook rejected because XENDIT_WEBHOOK_TOKEN is not set.', [
                'path' => $request->path(),
            ]);

            return $this->reject();
        }
        // --- step 1 - baca token yang diharapkan - end ---

        // --- step 2 - cocokkan token dari header - start ---
        $receivedToken = (string) $request->header(self::TOKEN_HEADER, '');

        if (! hash_equals($expectedToken, $receivedToken)) {
            Log::warning('Xendit webhook rejected because the callback token does not match.', [
                'path' => $request->path(),
                'token_present' => $receivedToken !== '',
            ]);

            return $this->reject();
        }
        // --- step 2 - cocokkan token dari header - end ---

        return $next($request);
    }

    /**
     * Membaca token webhook dari config sebagai string yang sudah dirapikan.
     *
     * @return string Token business aktif, atau string kosong bila belum diisi.
     */
    private function configuredToken(): string
    {
        $token = config('xendit.webhook_token', '');

        return is_string($token) ? trim($token) : '';
    }

    /**
     * Menyusun respons penolakan tanpa menjelaskan alasan ke pengirim.
     *
     * @return JsonResponse Respons 401 yang sama untuk token kosong maupun salah.
     */
    private function reject(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Unauthorized',
        ], 401);
    }
}
