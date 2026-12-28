<?php

/*
|--------------------------------------------------------------------------
| Urutan pembatalan dokumen
|--------------------------------------------------------------------------
| Dipakai App\Support\DocumentChainGuard untuk semua modul. Satu bentuk
| kalimat, supaya yang pernah membacanya di satu modul mengenalinya di modul
| berikutnya.
|--------------------------------------------------------------------------
*/

return [
    'blocked' => ':child ini sudah ditarik ke :parent :number (:status), jadi pembatalannya harus dimulai dari sana. '
        . 'Batalkan atau tolak dulu dokumen itu, baru :child ini bisa dibatalkan.',

    'blocked_no_number' => ':child ini sudah ditarik ke :parent yang masih :status, jadi pembatalannya harus dimulai dari sana. '
        . 'Batalkan atau tolak dulu dokumen itu, baru :child ini bisa dibatalkan.',

    /*
    | Bentuk yang sama untuk PENOLAKAN, bukan pembatalan.
    |
    | Kalimatnya dipisah karena yang membacanya baru saja menekan tombol
    | Tolak; menjawabnya dengan "pembatalannya harus dimulai dari sana ...
    | baru dokumen ini bisa dibatalkan" membuatnya mengira ia salah tombol.
    |
    | Yang menahannya tetap sama persis: satu dokumen atas yang masih hidup.
    | Hanya kata kerjanya yang mengikuti pintu yang sedang dicoba.
    */
    'blocked_reject' => ':child ini sudah ditarik ke :parent :number (:status), jadi penolakannya harus dimulai dari sana. '
        . 'Batalkan atau tolak dulu dokumen itu, baru :child ini bisa ditolak.',

    'blocked_reject_no_number' => ':child ini sudah ditarik ke :parent yang masih :status, jadi penolakannya harus dimulai dari sana. '
        . 'Batalkan atau tolak dulu dokumen itu, baru :child ini bisa ditolak.',

    /*
    | Kosakata yang sama dengan chip status di tabel. Yang tidak terdaftar
    | ditampilkan apa adanya oleh DocumentChainGuard::statusLabel().
    */
    'status' => [
        'DRAFT' => 'Draft',
        'IN PROGRESS' => 'Proses Approval',
        'NEED REVISION' => 'Perlu Revisi',
        'APPROVED' => 'Disetujui',
        'POSTED' => 'Diposting',
        'RECEIVED' => 'Diterima',
        'REJECTED' => 'Ditolak',
        'CANCELLED' => 'Dibatalkan',
    ],

    /*
    | Nama modul, dipakai sebagai :child dan :parent. Di satu tempat supaya
    | penggantian nama modul -- seperti BDV menjadi Other Payment -- tidak
    | menyisakan nama lama di pesan penolakan.
    */
    'module' => [
        'petty_cash' => 'Petty Cash',
        'petty_cash_topup' => 'Top Up Petty Cash',
        'other_payment' => 'Other Payment',
        'journal_voucher' => 'Jurnal Umum',
        'claim' => 'Claim',
        'cash_advance' => 'FPU',
        'cash_advance_realization' => 'Realisasi FPU',
        'purchase_request' => 'Purchase Requisition',
        'purchase_order' => 'Purchase Order',
        'goods_receive' => 'Goods Receipt',
        'goods_return' => 'Goods Return',
    ],
];
