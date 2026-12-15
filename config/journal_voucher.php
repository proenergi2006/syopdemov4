<?php

use App\Models\PettyCashTopup;

return [

    /*
    |--------------------------------------------------------------------------
    | Jenis dokumen yang bisa diangkat menjadi Journal Voucher
    |--------------------------------------------------------------------------
    | Untuk sekarang baru satu: Top Up Petty Cash. Daftarnya tetap ditulis
    | sebagai peta berkunci, bukan satu nilai tunggal, supaya jenis kedua
    | kelak cukup menambah satu entri di sini -- tanpa menyentuh controller,
    | tabel, maupun halaman.
    |
    | eligible_status APPROVED: top up yang sudah disetujui penuh. Sebelum
    | titik itu belum ada yang pantas dijurnal; top up tidak punya tahap
    | "berkasnya diterima Finance" seperti FPU dan Claim.
    |
    | branch_column dipakai menyaring daftar ke cabang yang dipilih di layar.
    | Berbeda dari Other Payment, di sini TIDAK ada penyaring department:
    | satu top up memang satu cabang, dan departmentnya mengikuti plafon --
    | bukan sesuatu yang dipilih orangnya saat menerbitkan jurnal.
    |--------------------------------------------------------------------------
    */
    'document_types' => [
        'PETTY_CASH_TOPUP' => [
            'label' => 'Top Up Petty Cash',
            'model' => PettyCashTopup::class,
            'number_column' => 'topup_number',
            'branch_column' => 'branch',
            'amount_column' => 'amount',
            'eligible_status' => PettyCashTopup::STATUS_APPROVED,
            'sort_order' => 1,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Banyaknya dokumen yang ditawarkan pada pencarian
    |--------------------------------------------------------------------------
    | Sama alasannya dengan Other Payment: dokumen yang layak bisa ratusan,
    | dan menurunkan semuanya ke layar hanya memperlambat tanpa membantu
    | siapa pun menemukan nomornya.
    |--------------------------------------------------------------------------
    */
    'search_limit' => 30,

    /*
    |--------------------------------------------------------------------------
    | Jenis akun Accurate untuk kolom Debit dan Kredit
    |--------------------------------------------------------------------------
    | BELUM DIPAKAI. Daftar akunnya akan datang dari Accurate Online dan
    | endpoint-nya belum ditentukan; selama itu kolom akun di layar masih
    | ketikan bebas.
    |
    | Ditaruh di sini sejak sekarang supaya ketika pemilih akunnya terpasang,
    | yang perlu diubah satu baris config -- bukan berkas layar.
    |--------------------------------------------------------------------------
    */
    'account_type' => null,

];
