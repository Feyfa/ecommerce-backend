<?php

/*
 * Kedaluwarsa invoice yang tidak dibayar (`transaction:expire`).
 *
 * Invoice yang kedaluwarsa mengembalikan stok yang dipotong saat checkout. Nilai di bawah ini
 * menentukan kapan stok itu kembali ke seller, jadi perubahan nilai langsung memengaruhi stok
 * yang bisa dijual dan risiko barang terjual dua kali.
 */
return [
    // --- Batas per menit ---
    // Scheduler berjalan setiap menit dan setiap invoice diproses dalam transaksi singkatnya
    // sendiri. Sejak TOK-90 setiap invoice juga ditanyakan ke Transactions API Xendit sebelum
    // dikedaluwarsakan. Xendit Test Mode membatasi 60 request per menit per endpoint, dan
    // `transaction:check-payment` memakai endpoint yang sama, jadi masing-masing 20 per run.
    // Invoice sisanya diambil run berikutnya.
    'expire_batch_size' => 20,

    // --- Masa tenggang setelah batas bayar ---
    // Simulasi bayar mengecek `expired_at` sebelum memanggil Xendit, lalu menunggu Xendit paling
    // lama 25 detik (connect 5 + request 20 detik, lihat config/xendit.php). Invoice baru
    // dikedaluwarsakan setelah masa tenggang ini, sehingga pembayaran yang lolos cek tepat
    // sebelum batas sudah selesai lebih dulu. Nilai ini harus tetap lebih besar dari total
    // batas waktu Xendit.
    'expire_grace_minutes' => 5,

    /*
     * Pengecekan pembayaran VA yang webhook-nya hilang (`transaction:check-payment`, TOK-90).
     *
     * Webhook FVA paid adalah jalur utama. Cron ini hanya menanyakan Transactions API Xendit untuk
     * invoice pending yang belum terkonfirmasi, agar seller tidak menunggu sampai batas bayar.
     */

    // --- Batas per menit ---
    // Xendit Test Mode membatasi 60 request per menit per endpoint. Cron ini dan cek sebelum
    // `transaction:expire` sama-sama memakai `/transactions`, jadi masing-masing 20 per run.
    'payment_check_batch_size' => 20,

    // --- Jeda pengecekan per invoice ---
    // Jeda dalam menit: nilai pertama dihitung dari pembuatan invoice, nilai berikutnya dari
    // pengecekan sebelumnya, dan nilai terakhir dipakai seterusnya. Cek pertama menunggu 30
    // menit agar webhook (yang normalnya tiba dalam hitungan detik, dan retry pertamanya di
    // menit ke-15) menyelesaikan invoice lebih dulu. Kebanyakan VA tidak pernah dibayar, jadi
    // sesudahnya cukup sekali per jam sampai batas bayar.
    'payment_check_backoff_minutes' => [30, 60],
];
