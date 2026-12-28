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
        'needs_other_payment' => 'The cash is not available yet. The Other Payment for this petty cash has to be fully approved first.',
    ],

    'export' => [
        'forbidden_view' => 'You do not have access to view Petty Cash.',
        'forbidden' => 'You do not have access to export Petty Cash data.',
        'failed' => 'Failed to export Petty Cash data.',
        'filename' => 'Petty_Cash',
        'sheet_title' => 'Petty Cash',
        'no_claim' => '(no claim)',

        /*
        | Urutannya WAJIB sama persis dengan headings() di
        | App\Exports\PettyCashExport. Diperiksa oleh skrip pemeriksa kolom.
        */
        'columns' => [
            'no' => 'No',
            'petty_cash_number' => 'Petty Cash No.',
            'date' => 'Date',
            'branch' => 'Branch',
            'department' => 'Department',
            'subject' => 'Subject',
            'requester' => 'Requester',
            'claim_number' => 'Claim No.',
            'claim_date' => 'Claim Date',
            'claim_subject' => 'Claim Subject',
            'claim_amount' => 'Claim Amount',
            'total_amount' => 'Petty Cash Total',
            'status' => 'Status',
            'received_at' => 'Received Date',
            'other_payment_number' => 'Other Payment No.',
            'topup_number' => 'Top Up No.',
            'created_by' => 'Created By',
        ],
    ],
];
