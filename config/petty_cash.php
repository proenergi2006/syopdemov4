<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Batas total satu dokumen Petty Cash
    |--------------------------------------------------------------------------
    |
    | Jumlah seluruh claim dalam SATU formulir petty cash tidak boleh melewati
    | angka ini. Berlaku sama untuk semua cabang dan semua department -- itulah
    | sebabnya ia duduk di config, bukan di tabel plafon: plafon disetel per
    | cabang, dan menaruhnya di sana akan mengundang angka yang berbeda-beda
    | padahal aturannya memang satu.
    |
    | Jangan dikelirukan dengan dua batas lain yang sudah ada:
    |
    |   petty_cash_ceilings.claim_threshold  batas nominal SATU claim
    |   petty_cash_ceilings.ceiling_amount   besar kas kecil cabangnya
    |
    | Ketiganya bekerja bersama dan yang paling ketat yang menentukan. Satu
    | claim Rp 500.000 lolos ambang per claim, tetapi dua claim Rp 300.000
    | tertahan di sini walau masing-masingnya jauh di bawah ambang.
    |
    | Batasnya INKLUSIF: total tepat Rp 500.000 diterima, Rp 500.001 ditolak.
    | Disengaja -- ambang per claim pun 500.000, dan kalau batas ini dibaca
    | eksklusif maka claim bernilai tepat 500.000 tidak akan pernah bisa
    | dibayar lewat petty cash sama sekali.
    |
    */

    'max_document_total' => (float) env('PETTY_CASH_MAX_DOCUMENT_TOTAL', 500000),

];
