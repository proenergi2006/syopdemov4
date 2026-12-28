<?php

/*
|--------------------------------------------------------------------------
| Pesan Top Up Petty Cash
|--------------------------------------------------------------------------
| Berkas ini lahir bersama fitur export Excel (21 Des 2026). Pesan modul
| Top Up Petty Cash lainnya masih ditulis langsung di controller-nya; yang
| dipindahkan ke sini baru yang dipakai export, karena judul kolomnya harus
| ikut bahasa yang dipilih orangnya.
|--------------------------------------------------------------------------
*/

return [
    'export' => [
        'forbidden_view' => 'You do not have access to view Top Up Petty Cash.',
        'forbidden' => 'You do not have access to export Top Up Petty Cash data.',
        'failed' => 'Failed to export Top Up Petty Cash data.',
        'filename' => 'Top_Up_Petty_Cash',
        'sheet_title' => 'Top Up Petty Cash',
        'no_basis' => '(no basis document)',

        /*
        | Urutannya WAJIB sama persis dengan headings() di
        | App\Exports\PettyCashTopupExport. Diperiksa oleh skrip pemeriksa
        | kolom.
        */
        'columns' => [
            'no' => 'No',
            'topup_number' => 'Top Up No.',
            'date' => 'Date',
            'branch' => 'Branch',
            'department' => 'Department',
            'subject' => 'Subject',
            'basis_period' => 'Basis Period',
            'ceiling_amount' => 'Ceiling',
            'balance_before' => 'Balance Before',
            'basis_number' => 'Basis Document No.',
            'basis_date' => 'Basis Received Date',
            'basis_amount' => 'Basis Amount',
            'amount' => 'Top Up Amount',
            'status' => 'Status',
            'journal_voucher_number' => 'Journal Voucher No.',
            'notes' => 'Notes',
            'created_by' => 'Created By',
        ],
    ],
];
