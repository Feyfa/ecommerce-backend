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
    // sendiri. Batas ini menjaga satu run tetap singkat; invoice sisanya diambil run berikutnya.
    'expire_batch_size' => 100,

    // --- Masa tenggang setelah batas bayar ---
    // Simulasi bayar mengecek `expired_at` sebelum memanggil Xendit, lalu menunggu Xendit paling
    // lama 25 detik (connect 5 + request 20 detik, lihat config/xendit.php). Invoice baru
    // dikedaluwarsakan setelah masa tenggang ini, sehingga pembayaran yang lolos cek tepat
    // sebelum batas sudah selesai lebih dulu. Nilai ini harus tetap lebih besar dari total
    // batas waktu Xendit.
    'expire_grace_minutes' => 5,
];
