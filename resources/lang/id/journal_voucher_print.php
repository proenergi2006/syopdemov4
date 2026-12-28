<?php

/*
|--------------------------------------------------------------------------
| Teks cetakan Jurnal Umum
|--------------------------------------------------------------------------
| Dua bahasa sejak 21 Des 2026, menyusul Other Payment. Sebelumnya cetakan
| ini Indonesia saja.
|
| Berkas ini DIPAKAI CETAKANNYA SAJA, bukan oleh layar. Layarnya memakai
| JSON di resources/ts/plugins/i18n. Memisahkannya disengaja: kalimat di
| atas kertas berumur panjang dan dibaca orang yang tidak pernah membuka
| aplikasinya, sedangkan kalimat di layar berubah mengikuti tata letaknya.
|
| Pasangannya di resources/lang/en/journal_voucher_print.php WAJIB punya
| kunci yang sama persis. Kunci yang hanya ada di satu bahasa akan tercetak
| sebagai "journal_voucher_print.sesuatu" di tengah dokumen keuangan.
|--------------------------------------------------------------------------
*/

return [
    'title' => 'Jurnal Umum',
    'subtitle' => 'Journal Voucher &middot; Buku Besar',

    'info_title' => 'Informasi Jurnal Umum',

    'number' => 'Nomor Voucher',
    'date' => 'Tanggal',
    'branch' => 'Cabang',
    'department' => 'Department',
    'document_type' => 'Jenis Dokumen',
    'source_document' => 'Dokumen Sumber',
    'requester' => 'Dibuat Oleh',
    'status' => 'Status',
    'accurate_number' => 'Nomor Accurate',

    'detail_title' => 'Rincian Jurnal',

    'col_no' => 'No',
    'col_account' => 'Akun',
    'col_position' => 'Posisi',
    'col_amount' => 'Nominal',

    'debit' => 'Debit',
    'credit' => 'Kredit',

    'total' => 'Nilai Jurnal',
    'say' => 'Terbilang:',

    'source_title' => 'Dokumen yang Dijurnal',
    'col_number' => 'Nomor',
    'col_date' => 'Tanggal',
    'col_subject' => 'Perihal',
    'source_requester' => 'Pemohon: :name',
    'basis_period' => 'Periode dasar: :from &ndash; :to',

    'notes' => 'Catatan',

    'prepared_by' => 'Dibuat Oleh',
    'requester_role' => 'Pemohon',
    'approved_by' => 'Disetujui Oleh',
    'approver_role' => 'Penyetuju',
    'no_approval' => 'Belum ada persetujuan.',

    'footer' => 'Dokumen ini dicetak dari sistem SYOP pada :waktu WIB.',
];
