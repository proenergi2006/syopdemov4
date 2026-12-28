<?php

return [
    'forbidden_view' => 'Anda tidak memiliki akses melihat Other Payment.',

    'forbidden_create' => 'Anda tidak memiliki akses membuat Other Payment.',

    'not_found' => 'Other Payment tersebut tidak ditemukan.',

    'unknown_document_type' => 'Jenis dokumen tersebut tidak terdaftar sebagai sumber Other Payment.',

    'document_not_found' => 'Dokumen yang dipilih tidak ditemukan.',

    /*
    | Sengaja satu kalimat untuk tiga keadaan sekaligus -- belum diterima,
    | sudah dicairkan, atau sudah diangkat Other Payment lain. Membedakannya hanya
    | membocorkan keberadaan dokumen yang memang tidak boleh dilihat.
    */
    'document_not_available' => 'Dokumen itu tidak bisa diangkat menjadi Other Payment. Mungkin berkasnya belum diterima, sudah dicairkan, atau sudah dipakai pada Other Payment lain.',

    /*
    |--------------------------------------------------------------------------
    | Menyimpan
    |--------------------------------------------------------------------------
    */
    'forbidden_update' => 'Anda tidak memiliki akses mengubah Other Payment.',

    'not_draft' => 'Hanya Other Payment berstatus draft yang bisa diubah.',

    /*
    | Dipakai pintu Ubah, yang sejak ada pengembalian untuk revisi menerima
    | dua status, bukan satu. not_draft di atas dibiarkan berdiri: pintu lain
    | masih memakainya, dan pesan yang menyebut dua status pada pintu yang
    | hanya menerima satu justru menyesatkan.
    */
    'not_editable' => 'Hanya Other Payment berstatus draft atau butuh revisi yang bisa diubah.',

    'number_taken' => 'Nomor Other Payment tersebut sudah dipakai dokumen lain.',

    'duplicate_source' => 'Dokumen itu sudah diangkat menjadi Other Payment lain.',

    'item_line_unknown' => 'Baris rincian nomor :line tidak ada pada dokumen sumbernya.',

    'sources_required' => 'Pilih minimal satu dokumen yang akan dicairkan.',

    'duplicate_document_in_voucher' => 'Ada dokumen yang dipilih dua kali pada voucher ini.',

    /*
    | Nomor dokumennya disebutkan beserta cabangnya masing-masing. Pesan yang
    | hanya berkata "cabangnya berbeda" meninggalkan orangnya membuka satu
    | per satu untuk tahu yang mana.
    */
    /*
    | FPU dan Claim tidak boleh bercampur dalam satu voucher: keduanya
    | dokumen yang berbeda sifatnya, dan cetakannya tidak bisa menyebut
    | dirinya voucher apa bila keduanya ada di dalamnya.
    */
    'mixed_document_type' => 'Satu Other Payment hanya boleh mencairkan satu jenis dokumen. Yang dipilih bercampur :types.',

    'mixed_department' => 'Seluruh dokumen dalam satu Other Payment harus berasal dari department yang sama. Yang dipilih: :documents.',

    'mixed_branch' => 'Seluruh dokumen dalam satu Other Payment harus berasal dari cabang yang sama. Yang dipilih: :documents.',

    'item_line_unknown_on' => 'Baris rincian nomor :line tidak ada pada dokumen :document.',

    'items_required' => 'Rincian Other Payment tidak boleh kosong.',

    'created' => 'Other Payment berhasil disimpan.',

    'updated' => 'Perubahan Other Payment berhasil disimpan.',

    'save_failed' => 'Other Payment gagal disimpan.',

    /*
    |--------------------------------------------------------------------------
    | Menghapus
    |--------------------------------------------------------------------------
    */
    'forbidden_delete' => 'Anda tidak memiliki akses menghapus Other Payment.',

    'delete_draft_only' => 'Hanya Other Payment berstatus draft yang bisa dihapus.',

    /*
    | Penghapusan di Accurate yang gagal membatalkan penghapusan di sini juga.
    | Disebutkan terang-terangan supaya yang membacanya tahu dokumennya masih
    | utuh di kedua tempat, bukan setengah terhapus.
    */
    'delete_accurate_failed' => 'Dokumen ini gagal dihapus di Accurate, jadi penghapusannya dibatalkan. Other Payment-nya masih utuh. Alasan dari Accurate: :reason',

    /*
    | Ditolak dan dibatalkan sama-sama MENCABUT dokumennya dari Accurate, dan
    | kegagalan pencabutan itu membatalkan tindakannya -- dengan alasan yang
    | sama seperti pada penghapusan di atas. Dikembalikan untuk revisi tidak
    | ikut: dokumennya masih hidup dan akan diajukan ulang.
    */
    'reject_accurate_failed' => 'Dokumen ini gagal dicabut dari Accurate, jadi penolakannya dibatalkan. Other Payment-nya masih berjalan. Alasan dari Accurate: :reason',

    'cancel_accurate_failed' => 'Dokumen ini gagal dicabut dari Accurate, jadi pembatalannya dibatalkan. Other Payment-nya masih berlaku. Alasan dari Accurate: :reason',

    'forbidden_cancel' => 'Anda tidak memiliki akses membatalkan Other Payment.',

    'cancel_not_approved' => 'Hanya Other Payment yang sudah disetujui penuh yang bisa dibatalkan.',

    'cancel_reason_required' => 'Alasan pembatalan wajib diisi, minimal 3 huruf.',

    'cancelled' => 'Other Payment berhasil dibatalkan, dan dokumennya sudah dicabut dari Accurate. Dokumen di dalamnya bisa dipakai voucher lain.',

    /*
    | Kebalikannya, dan jauh lebih jarang: Accurate sudah menerima
    | penghapusannya tetapi baris di sini gagal dibuang.
    */
    'delete_local_failed' => 'Dokumennya sudah terhapus di Accurate, tetapi Other Payment-nya gagal dihapus di sini. Jangan menekan Simpan pada voucher ini -- itu akan menerbitkan dokumen baru di Accurate. Coba hapus sekali lagi, dan laporkan bila tetap gagal.',

    'deleted' => 'Other Payment berhasil dihapus.',

    /*
    |--------------------------------------------------------------------------
    | Pengiriman ke Accurate
    |--------------------------------------------------------------------------
    */
    'accurate_no_cash_bank' => 'Akun kas/bank belum dipilih, jadi tidak ada sumber dana yang bisa dicatat di Accurate.',

    'accurate_no_payee' => 'Penerima pembayaran belum diisi. Accurate mewajibkannya pada setiap Other Payment.',

    'accurate_no_items' => 'Other Payment tanpa rincian tidak bisa dikirim ke Accurate.',

    'accurate_item_no_account' => 'Akun Accurate pada baris :lines belum dipilih.',

    'accurate_rejected' => 'Accurate menolak dokumen ini: :reason',

    'accurate_failed' => 'Pengiriman ke Accurate gagal, dan Accurate tidak menyebutkan alasannya.',

    'accurate_no_id' => 'Accurate menjawab berhasil tetapi tidak mengirimkan id dokumennya. Periksa langsung di Accurate sebelum mencoba ulang.',

    'accurate_sent_not_recorded' => 'Dokumen sudah masuk Accurate dengan id :id, tetapi gagal dicatat di sini. Jangan menyimpan ulang sebelum diperiksa -- hubungi IT dengan menyebutkan id tersebut.',

    /*
    | Dipakai saat Other Payment-nya sendiri sudah tersimpan tetapi pengirimannya ke
    | Accurate gagal. Dua kabar sekaligus, dan keduanya perlu: yang sudah
    | diisi tidak hilang, tetapi pembukuannya belum menerima apa pun.
    */
    'saved_accurate_failed' => 'Other Payment tersimpan sebagai draft, tetapi belum masuk Accurate. :reason',

    /*
    |--------------------------------------------------------------------------
    | Mengirim bukti ke Accurate
    |--------------------------------------------------------------------------
    | Satu kalimat untuk tiap sebab, bukan satu kalimat umum untuk semuanya.
    | Yang membaca kabar ini harus bisa langsung tahu apa yang perlu ia
    | lakukan: mengecilkan berkasnya, mengubah jenisnya, atau menekan Simpan
    | sekali lagi karena sebabnya ada di luar kendalinya.
    |--------------------------------------------------------------------------
    */
    'attachment_file_missing' => 'Berkasnya tidak ada lagi di penyimpanan, unggah ulang di dokumen sumbernya',

    'attachment_unreadable' => 'Berkasnya tidak bisa dibaca, unggah ulang di dokumen sumbernya',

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
    | Mengajukan dan approval
    |--------------------------------------------------------------------------
    */
    'forbidden_submit' => 'Anda tidak memiliki akses mengajukan Other Payment.',

    'forbidden_approve' => 'Anda tidak memiliki akses menyetujui Other Payment.',

    'submit_draft_only' => 'Hanya Other Payment berstatus draft atau perlu revisi yang bisa diajukan.',

    'submitted' => 'Other Payment berhasil diajukan.',

    /*
    | Belum masuk Accurate berarti angka di sini belum tentu sama dengan angka
    | di pembukuan. Mengajukannya sekarang berarti meminta orang menyetujui
    | sesuatu yang belum tercatat di mana pun.
    */
    /*
    | Dokumennya ADA di Accurate, tetapi isinya di sana bukan isi yang
    | sekarang. Disebutkan terang-terangan supaya tidak dikira sama dengan
    | pesan di atas -- jalan keluarnya kebetulan sama, sebabnya tidak.
    */
    'submit_needs_resync' => 'Perubahan terakhir Other Payment ini belum masuk Accurate, jadi angka di sini berbeda dari pembukuan. Buka halaman ubahnya lalu tekan Simpan untuk mengirimnya ulang sebelum diajukan.',

    'submit_needs_accurate' => 'Other Payment ini belum masuk Accurate, jadi belum bisa diajukan. Buka halaman ubahnya lalu tekan Simpan untuk mengirimnya ulang.',

    'approved' => 'Persetujuan Anda tersimpan.',

    'approved_final' => 'Other Payment disetujui sepenuhnya.',

    'rejected' => 'Other Payment ditolak.',

    'approval_not_in_progress' => 'Other Payment ini sedang tidak dalam proses approval.',

    'approval_not_yours' => 'Anda bukan approver aktif untuk Other Payment ini.',

    'approval_no_signature' => 'Anda belum memiliki tanda tangan digital, jadi belum bisa menyetujui.',

    'approval_reject_needs_notes' => 'Alasan penolakan wajib diisi.',

    'approval_requester_needs_single_source' => 'Step ":step" menyetujui atas nama pemohon dokumen sumbernya, jadi voucher ini harus berisi tepat satu dokumen -- sekarang berisi :count. Satu persetujuan tidak boleh mencairkan uang lebih dari satu orang.',
    'approval_requester_unknown_source' => 'Step ":step" tidak mengenali jenis dokumen sumber ":type", jadi pemohonnya tidak bisa ditentukan.',
    'approval_requester_source_missing' => 'Step ":step" tidak menemukan dokumen sumber voucher ini, jadi pemohonnya tidak bisa ditentukan.',
    'approval_requester_not_found' => 'Step ":step" tidak menemukan pemohon pada dokumen sumbernya. Periksa pemohon di dokumen itu, lalu ajukan ulang.',
    'approval_already_built' => 'Rantai approval Other Payment ini sudah pernah dibuat.',

    'approval_amount_zero' => 'Nilai Other Payment harus lebih besar dari 0 untuk bisa diajukan.',

    'approval_no_department' => 'Department Other Payment tidak tersedia untuk mencari approval flow.',

    'approval_no_branch' => 'Cabang Other Payment belum ditentukan.',

    /*
    | Kriterianya dirangkai di OtherPaymentApprovalGeneratorService, dari sakelar
    | module: hanya yang benar-benar dipakai yang ikut disebut.
    */
    'approval_flow_missing' => 'Approval flow Other Payment tidak ditemukan untuk :criteria. Lengkapi matriks approval Other Payment untuk kombinasi tersebut.',

    /*
    | Module Other Payment disetel global: menyuruh admin melengkapi "matriks" di sini
    | justru menyesatkan, sebab matriksnya memang tidak dipakai.
    */
    'approval_flow_missing_global' => 'Belum ada approval flow Other Payment yang aktif untuk nominal Rp :amount. Module Other Payment disetel berlaku global -- tanpa kondisi matriks dan tanpa keterangan transaksi -- jadi satu alur Other Payment yang aktif dan mencakup nominal tersebut sudah cukup. Buat atau aktifkan alurnya di menu Approval Flow.',

    'approval_criteria_area' => 'area :value',
    'approval_criteria_department' => 'department :value',
    'approval_criteria_category' => 'keterangan transaksi :value',
    'sources_single_type' => 'Satu Other Payment hanya boleh merangkum satu jenis dokumen sumber. Yang terpilih sekarang: :types.',
    'approval_criteria_source_type' => 'jenis dokumen sumber :value',
    'approval_criteria_amount' => 'nominal Rp :value',
    'approval_criteria_join' => 'dan',

    'approval_flow_no_steps' => 'Approval flow Other Payment ditemukan, tetapi belum memiliki approver.',

    'approval_no_approver_left' => 'Tidak ada approver yang tersisa pada approval flow Other Payment ini untuk Anda. Hubungi admin untuk memeriksa matriks approval-nya.',

    'approval_step_empty' => 'Approver untuk step ":step" pada cabang Other Payment ini belum ditemukan.',

    'approval_step_no_approver' => 'Approver pada step ":step" belum dikonfigurasi.',

    'approval_step_no_branches' => 'Cabang yang ditangani approver pada step ":step" belum dikonfigurasi.',

    'approval_step_scope_must_global' => 'Step ":step" memakai department atau aturan rekan setingkat, sehingga scope-nya harus Global.',

    'approval_scope_unsupported' => 'Approver scope ":scope" pada step ":step" tidak didukung.',

    'approval_type_unsupported' => 'Tipe approver ":type" pada step ":step" tidak didukung.',

    'approval_skipped_any' => 'Dilewati karena approval mode ANY sudah dipenuhi oleh :name.',

    'approval_cancelled_by_reject' => 'Dibatalkan karena Other Payment ditolak.',
    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    | Judul kolomnya dibaca OtherPaymentExport lewat __(), jadi nama kuncinya
    | ikut menentukan urutan kolom di berkas -- lihat headings() di sana.
    |--------------------------------------------------------------------------
    */
    'export' => [
        'forbidden' => 'Anda tidak memiliki akses untuk export data Other Payment.',
        'failed' => 'Export data Other Payment gagal diproses.',
        'filename' => 'Other_Payment',
        'sheet_title' => 'Other Payment',
        'no_item' => '(tanpa rincian)',

        'columns' => [
            'no' => 'No',
            'other_payment_number' => 'Nomor Other Payment',
            'date' => 'Tanggal',
            'branch' => 'Cabang',
            'department' => 'Department',
            'document_type' => 'Jenis Dokumen',
            'source_documents' => 'Dokumen Sumber',
            'notes' => 'Catatan',
            'item_date' => 'Tanggal Rincian',
            'item_description' => 'Deskripsi Rincian',
            'item_category' => 'Kategori Rincian',
            'item_qty' => 'Qty',
            'item_unit_price' => 'Harga Satuan',
            'item_amount' => 'Nominal Rincian',
            'item_source_document' => 'Dokumen Asal Rincian',
            'total_amount' => 'Total Voucher',
            'status' => 'Status',
            'accurate_number' => 'Nomor Accurate',
            'created_by' => 'Dibuat Oleh',
        ],
    ],
];
