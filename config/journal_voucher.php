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

            /*
            | Dokumen yang DITANGGUNG dokumen sumbernya.
            |
            | Satu Jurnal Umum tidak punya rincian sendiri -- isinya dua baris
            | akun, itu saja. Yang menerangkan nominalnya ada satu tingkat
            | lebih dalam: top up ini menanggung beberapa dokumen Petty Cash,
            | dan nomor-nomor itulah yang dicari orang ketika membuka laporan.
            |
            | Ditulis sebagai penjelas, bukan ditanam di kelas export, supaya
            | jenis dokumen kedua kelak cukup menyebut relasinya sendiri di
            | sini. Kosongkan (atau hapus kuncinya) bila jenis itu memang
            | tidak menanggung dokumen lain -- exportnya akan menulis satu
            | baris per voucher, bukan gagal.
            |
            | 'relation'   : relasi baris pada dokumen sumber
            | 'document'   : relasi dari baris itu ke dokumen yang ditanggung
            | 'number'     : kolom nomor pada dokumen yang ditanggung
            | 'date'       : kolom tanggal pada BARIS-nya
            | 'amount'     : kolom nominal pada BARIS-nya
            */
            'lines' => [
                'relation' => 'items',
                'document' => 'pettyCash',
                'number' => 'petty_cash_number',
                'date' => 'received_at',
                'amount' => 'amount',
            ],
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

    /*
    |--------------------------------------------------------------------------
    | Bukti yang ikut dikirim ke Accurate
    |--------------------------------------------------------------------------
    | Lampiran dokumen sumbernya -- untuk sekarang berkas yang diunggah pada
    | Top Up Petty Cash -- ditempelkan ke dokumen Jurnal Umum di Accurate
    | lewat attachment/attach.do, sebagai Base64 di dalam body JSON.
    |
    | transaction_type MENENTUKAN KE MANA berkasnya menempel. Other Payment
    | memakai 'PAY'; untuk Journal Voucher nilainya 'JV'. Ditaruh di config,
    | bukan ditulis di dalam layanannya, supaya kalau Accurate ternyata
    | menamainya lain yang perlu diubah satu baris di sini -- bukan kode yang
    | sudah berjalan.
    |
    | Batas ukuran, jenis, dan jumlahnya disamakan dengan Other Payment.
    | Keduanya mengirim bukti ke pembukuan yang sama, dan batas yang
    | berbeda-beda antar modul hanya melatih orang mencoba dulu lalu ditolak.
    |--------------------------------------------------------------------------
    */
    'attachment' => [
        'transaction_type' => env('JOURNAL_VOUCHER_ATTACHMENT_TYPE', 'JV'),

        'max_file_size' => 10 * 1024 * 1024,
        'max_files' => 30,

        'allowed_extensions' => [
            'gif', 'png', 'jpg', 'jpeg', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'heic',
        ],

        /*
        | Unggahan Base64 jauh lebih besar dan lebih lambat daripada
        | permintaan JSON biasa: 10 MB berkas menjadi sekitar 13,4 MB badan
        | permintaan. Batas waktu bawaan Laravel (30 detik) terlalu pendek
        | untuk itu pada sambungan yang biasa saja.
        */
        'timeout' => 120,
    ],

];
