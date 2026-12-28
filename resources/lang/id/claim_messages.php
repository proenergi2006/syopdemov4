<?php

/*
|--------------------------------------------------------------------------
| Pesan API Claim
|--------------------------------------------------------------------------
| Baru memuat tahap CRUD. Kunci untuk submit, approval, pembayaran, export,
| dan cetak menyusul bersama tahapnya.
|--------------------------------------------------------------------------
*/

return [
    'user_not_authenticated' => 'Sesi Anda telah berakhir. Silakan login kembali.',

    'index' => [
        'loaded' => 'Data Claim berhasil dimuat.',
        'load_failed' => 'Data Claim gagal dimuat.',
    ],

    'show' => [
        'loaded' => 'Detail Claim berhasil dimuat.',
        'not_found' => 'Claim tidak ditemukan atau Anda tidak memiliki akses.',
        'failed' => 'Detail Claim gagal dimuat.',
    ],

    'store' => [
        'forbidden' => 'Anda tidak memiliki akses untuk membuat Claim.',
        'success' => 'Claim berhasil disimpan sebagai draft.',
        'invalid' => 'Data Claim tidak valid.',
        'failed' => 'Claim gagal disimpan.',
    ],

    'update' => [
        'forbidden' => 'Anda tidak memiliki akses untuk mengubah Claim.',
        'only_draft' => 'Hanya Claim berstatus draft yang dapat diubah.',
        'success' => 'Claim berhasil diperbarui.',
        'failed' => 'Claim gagal diperbarui.',
    ],

    'destroy' => [
        'forbidden' => 'Anda tidak memiliki akses untuk menghapus Claim.',
        'only_draft' => 'Hanya Claim berstatus draft yang dapat dihapus.',
        'success' => 'Claim berhasil dihapus.',
        'failed' => 'Claim gagal dihapus.',
    ],

    'submit' => [
        'forbidden' => 'Anda tidak memiliki akses untuk mengajukan Claim.',
        'only_draft' => 'Hanya Claim berstatus draft yang dapat diajukan.',
        'items_unavailable' => 'Claim belum memiliki rincian pengeluaran.',
        'signature_missing' => 'Anda belum memiliki tanda tangan digital.',
        'success' => 'Claim berhasil diajukan.',
        'failed' => 'Claim gagal diajukan.',
    ],

    'approve' => [
        'not_in_progress' => 'Claim tidak sedang dalam proses approval.',
        'final_success' => 'Claim berhasil disetujui secara final.',
        'step_success' => 'Tahap approval Claim berhasil disetujui.',
        'waiting_others' => 'Approval Anda tersimpan dan masih menunggu approver lain pada tahap yang sama.',
        'failed' => 'Approval Claim tidak dapat diproses.',
    ],

    'reject' => [
        'not_in_progress' => 'Claim tidak sedang dalam proses approval.',
        'success' => 'Claim berhasil ditolak.',
        'failed' => 'Penolakan Claim tidak dapat diproses.',
    ],

    /*
    | Penolakan di meja Finance, setelah approval tuntas.
    |
    | Pesannya dipisah dari 'reject' walau hasil akhirnya sama -- dokumennya
    | sama-sama menjadi REJECTED -- karena sebab penolakannya berbeda, dan
    | kalimat "tidak sedang dalam proses approval" justru benar di sini.
    */
    'finance_reject' => [
        'forbidden' => 'Anda tidak memiliki akses untuk menolak Claim di tahap Finance.',
        'wrong_status' => 'Hanya Claim yang sudah disetujui dan belum dibayarkan yang dapat ditolak di tahap Finance.',
        'success' => 'Claim berhasil ditolak.',
        'failed' => 'Penolakan Claim tidak dapat diproses.',
    ],

    /*
    | Penerimaan mendahului pembayaran: berkasnya diterima dulu, baru
    | uangnya dibayarkan.
    */
    'receive' => [
        'forbidden' => 'Anda tidak memiliki akses untuk menerima Claim.',
        'only_approved' => 'Hanya Claim berstatus approved yang dapat ditandai diterima.',
        'success' => 'Claim berhasil ditandai sudah diterima.',
        'failed' => 'Penerimaan Claim gagal diproses.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Claim yang wajib lewat petty cash
    |--------------------------------------------------------------------------
    | Pesannya menyebut nominal dan ambangnya, bukan sekadar "tidak boleh".
    | Yang membacanya adalah Finance yang biasa menerima claim ini setiap hari
    | dan tiba-tiba ditahan -- ia harus bisa tahu sebabnya dari pesannya
    | sendiri, tanpa menebak atau bertanya.
    |--------------------------------------------------------------------------
    */
    'petty_cash' => [
        'receive_via_petty_cash' => 'Claim ini bernominal Rp :amount, tidak melebihi ambang petty cash cabang :branch (Rp :threshold), '
            . 'sehingga tidak perlu diterima di sini. Uangnya keluar dari kas kecil: pemegang kas kecil cabang tersebut '
            . 'membundelnya ke formulir Petty Cash, dan claim ini otomatis menjadi dibayar saat formulir itu dicairkan.',
        'pay_via_petty_cash' => 'Claim ini dibayarkan lewat formulir Petty Cash, bukan dari sini. '
            . 'Pemegang kas kecil cabang :branch yang membuat formulirnya, dan claim ini otomatis menjadi dibayar saat formulir itu dicairkan.',
        'unreceive_locked' => 'Penerimaan Claim ini tidak bisa ditarik kembali karena sudah masuk formulir Petty Cash :number. '
            . 'Batalkan dulu formulir petty cash tersebut.',
        'no_ceiling' => 'Cabang :branch belum punya plafon petty cash yang aktif.',
    ],

    'pay' => [
        'forbidden' => 'Anda tidak memiliki akses untuk menandai Claim sudah dibayarkan.',
        'only_received' => 'Hanya Claim yang sudah diterima yang dapat dibayarkan.',


        'needs_other_payment' => 'Claim ini belum punya Other Payment, jadi belum bisa dibayarkan. Terbitkan Other Payment atas Claim ini lebih dulu -- Other Payment itulah dokumen pembayarannya. Menandainya dibayar sekarang justru menutup pintunya: Claim yang sudah dibayar tidak bisa lagi diangkat menjadi Other Payment.',
        'only_approved' => 'Hanya Claim berstatus approved yang dapat dibayarkan.',
        'success' => 'Claim berhasil ditandai sudah dibayarkan.',
        'failed' => 'Pembayaran Claim gagal diproses.',
    ],
    'cancel' => [
        'forbidden' => 'Anda tidak memiliki akses untuk membatalkan Claim.',
        'only_approved' => 'Hanya Claim berstatus approved yang dapat dibatalkan.',
        'success' => 'Claim berhasil dibatalkan.',
        'failed' => 'Claim gagal dibatalkan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    */
    'export' => [
        'forbidden' => 'Anda tidak memiliki akses untuk export data Claim.',
        'failed' => 'Export data Claim gagal diproses.',
        'filename' => 'Claim',
        'sheet_title' => 'Claim',
        'no_item' => '(tanpa rincian)',

        'columns' => [
            'no' => 'No',
            'claim_number' => 'Nomor Claim',
            'date' => 'Tanggal',
            'branch' => 'Cabang',
            'department' => 'Department',
            'transaction_category' => 'Keterangan Transaksi',
            'subject' => 'Perihal',
            'item_date' => 'Tanggal Rincian',
            'item_description' => 'Deskripsi Rincian',
            'item_amount' => 'Nominal Rincian',
            'total_amount' => 'Total Claim',
            'status' => 'Status',
            'created_by' => 'Dibuat Oleh',
        ],
    ],

    'print' => [
        'not_found' => 'Claim tidak ditemukan.',
        'not_printable' => 'Claim hanya dapat dicetak setelah disetujui.',
        'url_failed' => 'URL cetak Claim gagal dibuat.',
        'failed' => 'Cetakan Claim gagal dibuat.',
    ],
    'items' => [
        'required' => 'Rincian pengeluaran wajib diisi.',
        'description_required' => 'Deskripsi pada baris :row wajib diisi.',
        'date_required' => 'Tanggal pada baris :row wajib diisi.',
        'amount_required' => 'Nominal pada baris :row wajib diisi dan lebih besar dari 0.',
        'attachment_required' => 'Bukti pada baris :row wajib diisi minimal satu berkas.',
    ],

    'access_assignment' => [
        'branch_department_required' => 'Cabang dan department wajib dipilih.',
        'no_access_branch_department' => 'Anda tidak memiliki akses pada cabang dan department tersebut.',
        'no_access_create' => 'Anda tidak memiliki akses untuk membuat Claim pada cabang dan department tersebut.',
    ],

    /*
    | Claim yang menagihkan perjalanan dinas.
    |
    | Satu perdin hanya boleh dipegang satu dokumen yang masih hidup --
    | FPU atau Claim, tidak keduanya. Tanpa itu, satu perjalanan bisa
    | dibayar dua kali lewat dua pintu yang berbeda.
    */
    'business_trip' => [
        'required' => 'Claim dengan keterangan transaksi perjalanan dinas wajib menunjuk dokumen Perdin yang sudah disetujui.',
        'not_eligible' => 'Dokumen Perdin yang dipilih tidak dapat dipakai: pastikan Perdin tersebut milik Anda, sudah disetujui, dan belum dipakai FPU atau Claim lain yang masih berjalan.',
        'trip_not_approved' => 'Claim ini belum bisa dibayarkan: Perjalanan Dinas :number masih menunggu persetujuan manajemen.',
        'trip_not_valid' => 'Claim ini tidak bisa dibayarkan: Perjalanan Dinas :number sudah dibatalkan atau ditolak.',
        'item_date_outside_trip' => 'Baris :row: tanggalnya di luar periode Perjalanan Dinas :number (:from s/d :to). Biaya perjalanan tidak bisa bertanggal di luar perjalanannya.',
    ],
    /*
    | Himpunan keterangan transaksi sebuah Claim.
    |
    | Headernya menyatakan himpunan yang boleh dipakai baris rinciannya;
    | barisnya memilih dari himpunan itu, bukan dari seluruh master.
    |
    | single_for_non_routine dan request_type_mismatch tidak pernah terpakai
    | di Claim -- ia tidak punya sifat pengajuan. Tetap disediakan karena
    | layanannya dipakai bersama FPU, dan kunci yang hilang akan tampil
    | sebagai nama kuncinya sendiri di layar orang.
    */
    'transaction_category_set' => [
        'required' => 'Keterangan transaksi wajib dipilih minimal satu.',
        'single_for_non_routine' => 'Hanya boleh satu keterangan transaksi.',
        'unknown' => 'Ada keterangan transaksi yang tidak dikenali. Muat ulang halamannya, lalu pilih kembali.',
        'request_type_mismatch' => 'Keterangan transaksi :categories tidak berlaku untuk pengajuan :request_type.',
        'item_required' => 'Baris :row: keterangan transaksinya belum dipilih.',
        'item_not_in_set' => 'Baris :row: keterangan transaksinya tidak termasuk yang dipilih di bagian atas Claim.',
        'category_without_item' => 'Keterangan transaksi :categories belum punya satu pun baris rincian. Tambahkan barisnya, atau cabut keterangan transaksi itu dari bagian atas Claim.',
    ],

];
