<?php

/*
|--------------------------------------------------------------------------
| Pesan Master Plafon Petty Cash
|--------------------------------------------------------------------------
| Sejauh ini hanya export buku mutasinya. Pesan lain modul ini masih
| tertulis langsung di controller; memindahkannya ke sini pekerjaan
| tersendiri yang tidak dituntut export.
|
| Urutan kunci 'columns' WAJIB sama persis dengan headings() di
| App\Exports\PettyCashCeilingLedgerExport.
|--------------------------------------------------------------------------
*/

return [
    'export' => [
        'forbidden_view' => 'Anda tidak memiliki akses untuk melihat buku mutasi kas kecil.',
        'forbidden' => 'Anda tidak memiliki akses untuk export buku mutasi kas kecil.',
        'failed' => 'Export buku mutasi kas kecil gagal diproses.',
        'filename' => 'Buku_Mutasi_Kas_Kecil',
        'sheet_title' => 'Buku Mutasi Kas Kecil',

        'columns' => [
            'no' => 'No',
            'branch' => 'Cabang',
            'department' => 'Department',
            'ceiling_amount' => 'Plafon',
            'date' => 'Waktu',
            'type' => 'Jenis',
            'document' => 'Dokumen',
            'notes' => 'Keterangan',
            'amount' => 'Nominal',
            'balance_after' => 'Saldo Sesudah',
            'created_by' => 'Dicatat Oleh',
        ],

        /*
        | Nama jenis mutasi. Dijaga sama dengan pettyCash.ceiling.ledger.types
        | di locale layar -- berkas yang menyebut jenisnya berbeda dari yang
        | terbaca di layar adalah berkas yang memicu pertanyaan, bukan
        | menjawabnya. Jenis yang belum punya terjemahan ditulis apa adanya.
        */
        'types' => [
            'OPENING' => 'Saldo awal',
            'DISBURSEMENT' => 'Pencairan',
            'REVERSAL' => 'Pembalikan',
            'TOPUP' => 'Pengisian kembali',
            'ADJUSTMENT' => 'Penyesuaian',
        ],
    ],
];
