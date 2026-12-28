<?php

/*
|--------------------------------------------------------------------------
| Pesan Petty Cash
|--------------------------------------------------------------------------
| Berkas ini lahir bersama fitur export Excel (21 Des 2026). Pesan modul
| Petty Cash lainnya masih ditulis langsung di controller-nya; yang
| dipindahkan ke sini baru yang dipakai export, karena judul kolomnya harus
| ikut bahasa yang dipilih orangnya.
|--------------------------------------------------------------------------
*/

return [
    /*
    | Uang kas kecil baru bisa diambil setelah vouchernya terbit.
    |
    | Dibaca pemohon atau perwakilannya, bukan Finance -- jadi ia menyebut
    | tindakan yang perlu dilakukan orang lain, bukan nama aturannya.
    | Aturannya sendiri ada di App\Support\OtherPaymentDisbursementGuard.
    */
    'receive' => [
        'needs_other_payment' => 'Uang belum bisa diambil. Other Payment atas petty cash ini harus disetujui penuh lebih dulu.',
    ],

    'export' => [
        'forbidden_view' => 'Anda tidak memiliki akses untuk melihat Petty Cash.',
        'forbidden' => 'Anda tidak memiliki akses untuk export data Petty Cash.',
        'failed' => 'Export data Petty Cash gagal diproses.',
        'filename' => 'Petty_Cash',
        'sheet_title' => 'Petty Cash',
        'no_claim' => '(tanpa claim)',

        /*
        | Urutannya WAJIB sama persis dengan headings() di
        | App\Exports\PettyCashExport. Diperiksa oleh skrip pemeriksa kolom.
        */
        'columns' => [
            'no' => 'No',
            'petty_cash_number' => 'Nomor Petty Cash',
            'date' => 'Tanggal',
            'branch' => 'Cabang',
            'department' => 'Department',
            'subject' => 'Perihal',
            'requester' => 'Pemohon',
            'claim_number' => 'Nomor Claim',
            'claim_date' => 'Tanggal Claim',
            'claim_subject' => 'Perihal Claim',
            'claim_amount' => 'Nominal Claim',
            'total_amount' => 'Total Petty Cash',
            'status' => 'Status',
            'received_at' => 'Tanggal Terima',
            'other_payment_number' => 'Nomor Other Payment',
            'topup_number' => 'Nomor Top Up',
            'created_by' => 'Dibuat Oleh',
        ],
    ],
];
