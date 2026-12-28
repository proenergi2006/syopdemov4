<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Jenis dokumen sumber per jenis dokumen approval
    |--------------------------------------------------------------------------
    |
    | Hanya modul yang MERANGKUM dokumen lain yang punya entri di sini. Kunci
    | array = approval_flows.document_type; nilainya = jalur config tempat
    | daftar jenis sumber modul itu tinggal.
    |
    | Daftarnya sendiri TIDAK ditulis ulang di sini -- ia dibaca dari config
    | modul masing-masing, yang memang sudah jadi sumber kebenarannya untuk
    | label, model, dan kolom nomor. Menambah satu jenis sumber baru cukup
    | satu entri di config modulnya, dan dropdown di layar Approval Flow ikut
    | bertambah sendiri.
    |
    | Modul yang tidak merangkum apa pun (FPU, Claim, PR, PO, Perdin) sengaja
    | tidak punya entri: bagi mereka kriteria "jenis dokumen sumber" memang
    | tidak punya arti, dan sakelarnya pun tidak akan pernah dinyalakan.
    |
    | Bentuk yang diharapkan pada config tujuan:
    |
    |   'document_types' => [
    |       'KODE' => ['label' => 'Nama Tampilan', ...],
    |   ]
    |
    */
    'source_document_types' => [
        'OTHER_PAYMENT' => 'other_payment.document_types',
        'JOURNAL_VOUCHER' => 'journal_voucher.document_types',
    ],

    /*
    |--------------------------------------------------------------------------
    | Jenis dokumen yang boleh memakai penyetuju "Pemohon"
    |--------------------------------------------------------------------------
    |
    | Tipe penyetuju REQUESTER menunjuk pemohon DOKUMEN SUMBERNYA, jadi ia
    | hanya punya arti di modul yang merangkum dokumen lain. Di alur PR, PO,
    | FPU, atau Perdin tidak ada "dokumen sumber" -- pemohonnya adalah pembuat
    | dokumen itu sendiri, dan menjadikannya penyetuju berarti meminta orang
    | menyetujui pengajuannya sendiri.
    |
    | Daftar ini menjaga layar DAN server: dropdown tipe penyetuju hanya
    | menawarkan "Pemohon" pada jenis dokumen yang terdaftar, dan payload yang
    | menyebutnya di luar daftar ditolak 422 -- bukan diterima lalu gagal
    | belakangan saat dokumen pertama diajukan.
    |
    | JOURNAL_VOUCHER sengaja BELUM masuk. Ia merangkum Top Up, dan "pemohon
    | top up" memang ada -- tetapi di sana tidak ada aksi milik pemohon yang
    | perlu digabungkan, dan menambahkannya tanpa kebutuhan hanya memperlebar
    | pintu yang belum ada yang melewatinya.
    |
    */
    'requester_approver_document_types' => [
        'OTHER_PAYMENT',
    ],

];
