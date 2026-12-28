<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Akses
    |--------------------------------------------------------------------------
    */
    'forbidden_view' => 'Anda tidak memiliki akses melihat Jurnal Umum.',

    'forbidden_create' => 'Anda tidak memiliki akses membuat Jurnal Umum.',

    'forbidden_update' => 'Anda tidak memiliki akses mengubah Jurnal Umum.',

    'forbidden_delete' => 'Anda tidak memiliki akses menghapus Jurnal Umum.',

    'not_found' => 'Jurnal Umum tersebut tidak ditemukan.',

    /*
    |--------------------------------------------------------------------------
    | Dokumen sumber
    |--------------------------------------------------------------------------
    */
    'unknown_document_type' => 'Jenis dokumen tersebut tidak terdaftar sebagai sumber Jurnal Umum.',

    'document_not_found' => 'Dokumen yang dipilih tidak ditemukan.',

    /*
    | Sengaja satu kalimat untuk tiga keadaan sekaligus -- belum disetujui
    | penuh, sudah dijurnal voucher lain, atau memang di luar cakupan akses
    | orang ini. Membedakannya hanya membocorkan keberadaan dokumen yang
    | tidak boleh dilihat.
    */
    'document_not_available' => 'Dokumen itu tidak bisa dijurnal. Mungkin belum disetujui penuh, atau sudah dipakai pada Jurnal Umum lain.',

    'document_taken' => 'Dokumen itu sudah dijurnal pada Jurnal Umum lain.',

    /*
    |--------------------------------------------------------------------------
    | Menyimpan, mengubah, menghapus
    |--------------------------------------------------------------------------
    */
    'created' => 'Jurnal Umum berhasil disimpan.',

    'updated' => 'Perubahan Jurnal Umum berhasil disimpan.',

    'deleted' => 'Jurnal Umum berhasil dihapus.',

    'not_editable' => 'Hanya Jurnal Umum berstatus draft atau butuh revisi yang bisa diubah.',

    'not_deletable' => 'Hanya Jurnal Umum berstatus draft yang bisa dihapus.',

    /*
    |--------------------------------------------------------------------------
    | Isian
    |--------------------------------------------------------------------------
    */
    'validation' => [
        'number_required' => 'Nomor Jurnal Umum wajib diisi.',

        'number_taken' => 'Nomor Jurnal Umum tersebut sudah dipakai dokumen lain.',

        'date_required' => 'Tanggal Jurnal Umum wajib diisi.',

        'source_required' => 'Pilih satu dokumen yang akan dijurnal.',

        'debit_required' => 'Akun debit wajib dipilih.',

        'cancel_reason_required' => 'Alasan pembatalan wajib diisi, minimal 3 huruf.',

        'credit_required' => 'Akun kredit wajib dipilih.',

        'accounts_same' => 'Akun debit dan akun kredit tidak boleh sama.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Accurate Online
    |--------------------------------------------------------------------------
    | Dokumennya dikirim ke Accurate sejak disimpan, termasuk saat masih
    | draft. Kegagalannya TIDAK pernah membatalkan penyimpanan -- yang
    | disampaikan hanyalah peringatan, supaya orangnya tahu angkanya belum
    | sampai pembukuan dan bisa menyimpan ulang.
    |--------------------------------------------------------------------------
    */
    'saved_accurate_failed' => 'Jurnal Umum tersimpan, tetapi belum masuk ke Accurate Online. :reason',

    'accurate_rejected' => 'Accurate Online menolak dokumen ini: :reason',

    'accurate_failed' => 'Accurate Online menolak dokumen ini tanpa menyebut alasan.',

    'accurate_no_id' => 'Accurate Online menjawab berhasil tetapi tidak menyertakan id dokumennya, '
        . 'jadi dokumen itu tidak bisa ditemukan lagi dari sini. Hubungi admin.',

    'accurate_sent_not_recorded' => 'Dokumennya SUDAH masuk ke Accurate Online (id :id), '
        . 'tetapi gagal dicatat di sini. Jangan simpan ulang -- hubungi admin lebih dulu.',

    'accurate_no_debit' => 'Akun debit belum dipilih.',

    'accurate_no_credit' => 'Akun kredit belum dipilih.',

    'accurate_no_amount' => 'Nilai jurnalnya nol, jadi tidak ada yang bisa dibukukan.',

    /*
    | Penghapusan BERBEDA dari penyimpanan: kegagalannya membatalkan, bukan
    | sekadar memperingatkan. Lihat JournalVoucherController::destroy().
    */
    'delete_accurate_failed' => 'Jurnal Umum tidak jadi dihapus karena dokumennya gagal dihapus '
        . 'di Accurate Online. :reason',

    /*
    | Ditolak dan dibatalkan sama-sama MENCABUT jurnalnya dari Accurate, dan
    | kegagalan pencabutan itu membatalkan tindakannya -- dengan alasan yang
    | sama seperti pada penghapusan di atas. Dikembalikan untuk revisi tidak
    | ikut: dokumennya masih hidup dan akan diajukan ulang.
    */
    'reject_accurate_failed' => 'Jurnal Umum tidak jadi ditolak karena jurnalnya gagal dicabut '
        . 'dari Accurate Online. :reason',

    'cancel_accurate_failed' => 'Jurnal Umum tidak jadi dibatalkan karena jurnalnya gagal dicabut '
        . 'dari Accurate Online. :reason',

    'forbidden_cancel' => 'Anda tidak memiliki akses membatalkan Jurnal Umum.',

    'cancel_not_approved' => 'Hanya Jurnal Umum yang sudah disetujui penuh yang bisa dibatalkan.',

    'cancel_balance_credited' => 'Jurnal Umum ini tidak bisa dibatalkan karena saldo kas kecil '
        . 'dari :number sudah terisi. Pembalikan saldo harus dikerjakan lebih dulu.',

    'cancelled' => 'Jurnal Umum berhasil dibatalkan, dan jurnalnya sudah dicabut dari Accurate Online.',

    /*
    |--------------------------------------------------------------------------
    | Alur approval
    |--------------------------------------------------------------------------
    | Kalimatnya disalin dari other_payment_messages dengan nama modul yang
    | diganti. Kesamaan itu disengaja: dua modul yang gagal karena sebab yang
    | sama tidak boleh menjelaskannya dengan dua cara berbeda.
    |--------------------------------------------------------------------------
    */
    'approval_already_built' => 'Rantai approval Jurnal Umum ini sudah pernah dibuat.',

    'approval_amount_zero' => 'Nilai Jurnal Umum harus lebih besar dari 0 untuk bisa diajukan.',

    'approval_cancelled_by_reject' => 'Dibatalkan karena Jurnal Umum ditolak.',

    'approval_criteria_amount' => 'nominal Rp :value',

    'approval_criteria_area' => 'area :value',
    'approval_criteria_source_type' => 'jenis dokumen sumber :value',

    'approval_criteria_department' => 'department :value',

    'approval_criteria_join' => 'dan',

    'approval_flow_missing' => 'Approval flow Jurnal Umum tidak ditemukan untuk :criteria. Lengkapi matriks approval Jurnal Umum untuk kombinasi tersebut.',

    'approval_flow_missing_global' => 'Belum ada approval flow Jurnal Umum yang aktif untuk nominal Rp :amount. Module Jurnal Umum disetel berlaku global -- tanpa kondisi matriks dan tanpa keterangan transaksi -- jadi satu alur Jurnal Umum yang aktif dan mencakup nominal tersebut sudah cukup. Buat atau aktifkan alurnya di menu Approval Flow.',

    'approval_flow_no_steps' => 'Approval flow Jurnal Umum ditemukan, tetapi belum memiliki approver.',

    'approval_no_approver_left' => 'Tidak ada approver yang tersisa pada approval flow Jurnal Umum ini untuk Anda. Hubungi admin untuk memeriksa matriks approval-nya.',

    'approval_no_branch' => 'Cabang Jurnal Umum belum ditentukan.',

    'approval_no_signature' => 'Anda belum memiliki tanda tangan digital, jadi belum bisa menyetujui.',

    'approval_not_in_progress' => 'Jurnal Umum ini sedang tidak dalam proses approval.',

    'approval_not_yours' => 'Anda bukan approver aktif untuk Jurnal Umum ini.',

    'approval_reject_needs_notes' => 'Alasan penolakan wajib diisi.',

    'approval_scope_unsupported' => 'Approver scope ":scope" pada step ":step" tidak didukung.',

    'approval_skipped_any' => 'Dilewati karena approval mode ANY sudah dipenuhi oleh :name.',

    'approval_step_empty' => 'Approver untuk step ":step" pada cabang Jurnal Umum ini belum ditemukan.',

    'approval_step_no_approver' => 'Approver pada step ":step" belum dikonfigurasi.',

    'approval_step_no_branches' => 'Cabang yang ditangani approver pada step ":step" belum dikonfigurasi.',

    'approval_step_scope_must_global' => 'Step ":step" memakai department atau aturan rekan setingkat, sehingga scope-nya harus Global.',

    'approval_type_unsupported' => 'Tipe approver ":type" pada step ":step" tidak didukung.',

    'approve_source_missing' => 'Dokumen sumber voucher ini sudah tidak ada, jadi persetujuannya tidak bisa diselesaikan. Hubungi administrator.',

    'approved' => 'Persetujuan Anda tersimpan.',

    'approved_final' => 'Jurnal Umum disetujui sepenuhnya.',

    'forbidden_approve' => 'Anda tidak memiliki akses menyetujui Jurnal Umum.',

    'forbidden_submit' => 'Anda tidak memiliki akses mengajukan Jurnal Umum.',

    'rejected' => 'Jurnal Umum ditolak.',

    'submit_draft_only' => 'Hanya Jurnal Umum berstatus draft atau perlu revisi yang bisa diajukan.',

    'submit_needs_accurate' => 'Jurnal Umum ini belum masuk Accurate, jadi belum bisa diajukan. Buka halaman ubahnya lalu tekan Simpan untuk mengirimnya ulang.',

    'submit_needs_resync' => 'Perubahan terakhir Jurnal Umum ini belum masuk Accurate, jadi angka di sini berbeda dari pembukuan. Buka halaman ubahnya lalu tekan Simpan untuk mengirimnya ulang sebelum diajukan.',

    'submitted' => 'Jurnal Umum berhasil diajukan.',

    /*
    |--------------------------------------------------------------------------
    | Bukti yang ikut dikirim ke Accurate
    |--------------------------------------------------------------------------
    | Sebabnya disebut SATU PER SATU, bukan sebagai "sebagian bukti gagal".
    | Tindakan yang harus diambil berbeda-beda: yang terlalu besar harus
    | dikecilkan, yang salah jenis harus diganti, yang tidak terbaca harus
    | diunggah ulang di dokumen sumbernya. Kalimat umum memaksa orangnya
    | menebak mana yang mana.
    |
    | "Dokumen sumbernya" di sini adalah Top Up Petty Cash -- bukti Jurnal
    | Umum tidak diunggah di halaman Jurnal Umum, melainkan ikut dari top up
    | yang ditariknya.
    |--------------------------------------------------------------------------
    */
    'attachment_file_missing' => 'Berkasnya tidak ada lagi di penyimpanan, unggah ulang di dokumen top up-nya',

    'attachment_unreadable' => 'Berkasnya tidak bisa dibaca, unggah ulang di dokumen top up-nya',

    'attachment_bad_type' => 'Jenis :type tidak diterima Accurate, yang diterima hanya :allowed',

    'attachment_too_big' => 'Ukurannya :size, lewat batas Accurate :max per berkas',

    'attachment_too_many' => 'Dokumen di Accurate sudah penuh, batasnya :max bukti',

    'attachment_no_answer' => 'Accurate tidak memberi jawaban yang bisa dibaca',

    'attachment_rejected_unknown' => 'Accurate menolaknya tanpa menyebutkan alasan',

    'attachment_delete_failed' => 'Gagal dihapus di Accurate: :reason',

    'attachment_no_remote_id' => 'Id lampirannya tidak pernah tercatat, harus dicabut manual di Accurate',

    /*
    | Dipakai saat vouchernya SUDAH masuk Accurate dan yang gagal hanya
    | sebagian buktinya. Dua kabar sekaligus, dan keduanya perlu -- menyebut
    | salah satunya saja membuat orangnya mengira harus mengulang semuanya,
    | atau sebaliknya mengira semuanya sudah beres.
    */
    'attachment_partial' => ':failed dari :total bukti belum masuk Accurate. :detail',

    'attachment_leftover' => 'Bukti lama masih menempel di Accurate padahal voucher ini sudah tidak memakainya (:count). :detail',

    'attachment_detail' => ':reason (:names)',

    'attachment_and_more' => 'dan :count lainnya',

    /*
    | SATU kalimat penutup untuk seluruh kabar di atas, bukan satu per
    | alasan. Setiap perbaikan berakhir di tempat yang sama -- menekan Simpan
    | sekali lagi -- jadi mengulanginya di tiap alasan hanya memanjangkan
    | toast sampai tidak terbaca.
    */
    'attachment_retry' => 'Simpan sekali lagi sesudah diperbaiki.',


    /*
    |--------------------------------------------------------------------------
    | Cetak PDF
    |--------------------------------------------------------------------------
    | Satu bahasa, Indonesia -- lihat generatePrintUrl(). Kunci 'en'-nya tetap
    | ada karena pesan GALAT-nya yang muncul di layar, bukan di kertasnya, dan
    | layar memang mengikuti bahasa akunnya.
    |--------------------------------------------------------------------------
    */
    'print' => [
        'not_printable' => 'Jurnal Umum hanya bisa dicetak setelah disetujui penuh.',
        'failed' => 'Jurnal Umum gagal dicetak. Coba lagi beberapa saat lagi.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    | Judul kolomnya dibaca JournalVoucherExport lewat __(), jadi nama kuncinya
    | ikut menentukan urutan kolom di berkas -- lihat headings() di sana.
    |
    | "Dokumen Dasar" adalah dokumen yang DITANGGUNG dokumen sumbernya, satu
    | tingkat lebih dalam: Jurnal Umum -> Top Up Petty Cash -> dokumen Petty
    | Cash. Istilahnya sengaja sama dengan yang sudah dipakai layar Top Up.
    |--------------------------------------------------------------------------
    */
    'export' => [
        'forbidden' => 'Anda tidak memiliki akses untuk export data Jurnal Umum.',
        'failed' => 'Export data Jurnal Umum gagal diproses.',
        'filename' => 'Jurnal_Umum',
        'sheet_title' => 'Jurnal Umum',
        'no_basis' => '(tanpa dokumen dasar)',

        'columns' => [
            'no' => 'No',
            'voucher_number' => 'Nomor Voucher',
            'date' => 'Tanggal',
            'branch' => 'Cabang',
            'department' => 'Department',
            'document_type' => 'Jenis Dokumen',
            'source_number' => 'Nomor Dokumen Sumber',
            'source_amount' => 'Nilai Dokumen Sumber',
            'basis_period' => 'Periode Dasar',
            'debit_account' => 'Akun Debit',
            'credit_account' => 'Akun Kredit',
            'basis_number' => 'Nomor Dokumen Dasar',
            'basis_date' => 'Tanggal Diterima',
            'basis_amount' => 'Nominal Dokumen Dasar',
            'total_amount' => 'Nilai Jurnal',
            'status' => 'Status',
            'accurate_number' => 'Nomor Accurate',
            'notes' => 'Catatan',
            'created_by' => 'Dibuat Oleh',
        ],
    ],
];
