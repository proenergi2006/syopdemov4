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
        'forbidden_view' => 'Anda tidak memiliki akses untuk melihat Top Up Petty Cash.',
        'forbidden' => 'Anda tidak memiliki akses untuk export data Top Up Petty Cash.',
        'failed' => 'Export data Top Up Petty Cash gagal diproses.',
        'filename' => 'Top_Up_Petty_Cash',
        'sheet_title' => 'Top Up Petty Cash',
        'no_basis' => '(tanpa dokumen dasar)',

        /*
        | Urutannya WAJIB sama persis dengan headings() di
        | App\Exports\PettyCashTopupExport. Diperiksa oleh skrip pemeriksa
        | kolom.
        */
        'columns' => [
            'no' => 'No',
            'topup_number' => 'Nomor Top Up',
            'date' => 'Tanggal',
            'branch' => 'Cabang',
            'department' => 'Department',
            'subject' => 'Perihal',
            'basis_period' => 'Periode Dasar',
            'ceiling_amount' => 'Plafon',
            'balance_before' => 'Saldo Sebelum',
            'basis_number' => 'Nomor Dokumen Dasar',
            'basis_date' => 'Tanggal Terima Dasar',
            'basis_amount' => 'Nominal Dasar',
            'amount' => 'Nominal Top Up',
            'status' => 'Status',
            'journal_voucher_number' => 'Nomor Jurnal Umum',
            'notes' => 'Catatan',
            'created_by' => 'Dibuat Oleh',
        ],
    ],
];
