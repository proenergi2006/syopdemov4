<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Akses
    |--------------------------------------------------------------------------
    */
    'forbidden_view' => 'Anda tidak memiliki akses melihat Journal Voucher.',

    'forbidden_create' => 'Anda tidak memiliki akses membuat Journal Voucher.',

    'forbidden_update' => 'Anda tidak memiliki akses mengubah Journal Voucher.',

    'forbidden_delete' => 'Anda tidak memiliki akses menghapus Journal Voucher.',

    'not_found' => 'Journal Voucher tersebut tidak ditemukan.',

    /*
    |--------------------------------------------------------------------------
    | Dokumen sumber
    |--------------------------------------------------------------------------
    */
    'unknown_document_type' => 'Jenis dokumen tersebut tidak terdaftar sebagai sumber Journal Voucher.',

    'document_not_found' => 'Dokumen yang dipilih tidak ditemukan.',

    /*
    | Sengaja satu kalimat untuk tiga keadaan sekaligus -- belum disetujui
    | penuh, sudah dijurnal voucher lain, atau memang di luar cakupan akses
    | orang ini. Membedakannya hanya membocorkan keberadaan dokumen yang
    | tidak boleh dilihat.
    */
    'document_not_available' => 'Dokumen itu tidak bisa dijurnal. Mungkin belum disetujui penuh, atau sudah dipakai pada Journal Voucher lain.',

    'document_taken' => 'Dokumen itu sudah dijurnal pada Journal Voucher lain.',

    /*
    |--------------------------------------------------------------------------
    | Menyimpan, mengubah, menghapus
    |--------------------------------------------------------------------------
    */
    'created' => 'Journal Voucher berhasil disimpan.',

    'updated' => 'Perubahan Journal Voucher berhasil disimpan.',

    'deleted' => 'Journal Voucher berhasil dihapus.',

    'not_editable' => 'Hanya Journal Voucher berstatus draft atau butuh revisi yang bisa diubah.',

    'not_deletable' => 'Hanya Journal Voucher berstatus draft atau butuh revisi yang bisa dihapus.',

    /*
    |--------------------------------------------------------------------------
    | Isian
    |--------------------------------------------------------------------------
    */
    'validation' => [
        'number_required' => 'Nomor Journal Voucher wajib diisi.',

        'number_taken' => 'Nomor Journal Voucher tersebut sudah dipakai dokumen lain.',

        'date_required' => 'Tanggal Journal Voucher wajib diisi.',

        'source_required' => 'Pilih satu dokumen yang akan dijurnal.',
    ],
];
