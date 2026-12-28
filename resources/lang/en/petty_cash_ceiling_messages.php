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
        'forbidden_view' => 'You do not have access to view the petty cash ledger.',
        'forbidden' => 'You do not have access to export the petty cash ledger.',
        'failed' => 'Petty cash ledger export failed.',
        'filename' => 'Petty_Cash_Ledger',
        'sheet_title' => 'Petty Cash Ledger',

        'columns' => [
            'no' => 'No',
            'branch' => 'Branch',
            'department' => 'Department',
            'ceiling_amount' => 'Ceiling',
            'date' => 'Time',
            'type' => 'Type',
            'document' => 'Document',
            'notes' => 'Notes',
            'amount' => 'Amount',
            'balance_after' => 'Balance After',
            'created_by' => 'Recorded By',
        ],

        'types' => [
            'OPENING' => 'Opening balance',
            'DISBURSEMENT' => 'Disbursement',
            'REVERSAL' => 'Reversal',
            'TOPUP' => 'Top up',
            'ADJUSTMENT' => 'Adjustment',
        ],
    ],
];
