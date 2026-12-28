<?php

use App\Models\CashAdvance;
use App\Models\Claim;
use App\Models\PettyCash;

return [
    /*
    |--------------------------------------------------------------------------
    | Jenis dokumen yang boleh diangkat menjadi Other Payment
    |--------------------------------------------------------------------------
    | Untuk sekarang FPU dan Claim. Daftar ini sengaja dijadikan SATU sumber
    | kebenaran -- dipakai bersama oleh pilihan jenis dokumen di formulir,
    | penyaring di daftar, dan pencarian dokumen yang layak diangkat.
    |
    | Rencananya daftar ini kelak dipindahkan ke tabel supaya bisa diatur dari
    | layar Master tanpa menyentuh kode. Ketika saat itu tiba, yang berubah
    | hanya isi OtherPaymentSourceRegistry -- seluruh pemanggilnya tidak perlu diubah,
    | karena mereka sudah bertanya ke registry, bukan membaca config ini
    | langsung. Bentuk tiap barisnya pun sudah disusun menyerupai baris tabel.
    |
    | Arti tiap kunci:
    |
    |   label                nama yang dibaca manusia di layar
    |   model                model Eloquent dokumen sumbernya
    |   number_column        kolom nomor dokumen, dipakai mencari dan menampilkan
    |   eligible_status      status yang membuat dokumen layak diangkat
    |   item_attachment_key  kolom pada tabel lampiran yang menunjuk baris rincian
    |                        -- null bila lampirannya tidak menempel per baris
    |   ho_only              hanya ditawarkan kepada akun yang mencakup HO
    |   sort_order           urutan tampil pada pilihan
    |
    | ho_only memisahkan dua kenyataan yang berbeda, bukan sekadar membatasi
    | pilihan. FPU dan Claim dicairkan TERPUSAT DI HO -- Finance HO menerbitkan
    | vouchernya untuk cabang mana pun. Petty cash sebaliknya: kas kecilnya ada
    | di tiap cabang, dan ADH cabang sendiri yang menerbitkan vouchernya.
    |
    | Karena itu penentunya adalah CABANG MILIK AKUN, bukan cabang yang dipilih
    | di formulir. Memakai cabang pilihan akan mencabut kemampuan Finance HO
    | menerbitkan voucher untuk FPU cabang -- padahal justru itu yang berjalan
    | sekarang.
    |
    | item_attachment_key berbeda antar dokumen -- claim_attachments memakai
    | claim_item_id, cash_advance_attachments memakai cash_advance_item_id --
    | dan disebutkan di sini alih-alih ditebak dari nama modelnya. Nama kolom
    | yang ditebak adalah nama kolom yang diam-diam salah: lampirannya tidak
    | muncul, dan tidak ada satu pun galat yang memberi tahu kenapa.
    |
    | eligible_status untuk keduanya adalah RECEIVED, dan itu bukan kebetulan:
    | RECEIVED berarti dokumen sudah disetujui penuh DAN berkas fisiknya sudah
    | diterima Finance. Sebelum titik itu belum ada yang pantas dicairkan;
    | sesudah dicairkan (DISBURSED/PAID) sudah tidak perlu lagi.
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Siapa "pemohon" dokumen ini
    |--------------------------------------------------------------------------
    | Dibaca HANYA oleh step approval bertipe REQUESTER. Bila alurnya tidak
    | memakai tipe itu, ketiga kunci di bawah tidak pernah disentuh.
    |
    | requester_column
    |     Kolom berisi id orang yang uangnya. Untuk petty cash itu BUKAN
    |     pembuat formulirnya: satu petty cash dibuat untuk satu pemohon
    |     claim, dan orang itulah yang mengambil uangnya.
    |
    | requester_fallback_column
    |     Dibaca bila kolom di atas kosong. FPU dan Claim diajukan sendiri
    |     oleh pemohonnya, jadi submitted_by sudah benar -- tetapi dokumen
    |     yang entah bagaimana belum sempat terisi tetap punya pembuatnya.
    |
    | representative_column
    |     Orang yang menyiapkan formulirnya atas nama pemohon. Hanya diikut-
    |     sertakan bila pemohonnya BOLEH diwakilkan (level role >= 3, lihat
    |     PettyCashEligibilityService::LEVEL_WAJIB_SENDIRI). null berarti
    |     dokumen jenis ini memang tidak mengenal perwakilan.
    |
    | on_requester_approval
    |     Aksi milik pemohon yang digabungkan ke persetujuannya. Hanya petty
    |     cash yang punya: "terima uang" memang tindakan pemohon sendiri dan
    |     tanpa izin. FPU dicairkan pemegang cash_advance.disburse dan Claim
    |     dibayar pemegang claim.pay -- keduanya meja Finance, bukan pemohon,
    |     jadi tidak ada yang boleh ikut berjalan di sini.
    |
    | detail_fields
    |     Kolom mana yang BERARTI bagi jenis dokumen ini, dan urutannya, pada
    |     bagian "Dokumen Sumber" di layar. Bukan sekadar rapi: kolom yang
    |     tidak dikenal dokumennya selalu berisi "-", dan deretan strip
    |     terbaca sebagai data yang hilang, bukan sebagai pertanyaan yang
    |     memang tidak berlaku di sini. Petty cash tidak punya keterangan
    |     transaksi maupun jadwal pembayaran, dan "berkas diterima" di sana
    |     berarti uangnya sudah diambil -- tiga hal yang menyesatkan bila
    |     dipajang dengan label milik FPU.
    |
    |     Jenis dokumen yang tidak menyetelnya mendapat daftar penuh, supaya
    |     jenis baru tidak kehilangan kolomnya diam-diam.
    |--------------------------------------------------------------------------
    */

    'document_types' => [
        'FPU' => [
            'label' => 'FPU (Formulir Pengajuan Uang)',
            'model' => CashAdvance::class,
            'number_column' => 'advance_number',
            'eligible_status' => CashAdvance::STATUS_RECEIVED,
            'item_attachment_key' => 'cash_advance_item_id',
            'ho_only' => true,
            'sort_order' => 1,
            'requester_column' => 'submitted_by',
            'requester_fallback_column' => 'created_by',
            'representative_column' => null,
            'on_requester_approval' => null,
            'detail_fields' => [
                'date', 'subject', 'branch', 'department', 'transaction_category',
                'requester', 'received_at', 'scheduled_payment_date', 'total_amount',
            ],
        ],

        'CLAIM' => [
            'label' => 'Claim',
            'model' => Claim::class,
            'number_column' => 'claim_number',
            'eligible_status' => Claim::STATUS_RECEIVED,
            'item_attachment_key' => 'claim_item_id',
            'ho_only' => true,
            'sort_order' => 2,
            'requester_column' => 'submitted_by',
            'requester_fallback_column' => 'created_by',
            'representative_column' => null,
            'on_requester_approval' => null,
            'detail_fields' => [
                'date', 'subject', 'branch', 'department', 'transaction_category',
                'requester', 'received_at', 'scheduled_payment_date', 'total_amount',
            ],
        ],

        /*
        | PETTY CASH
        |
        | eligible_status-nya APPROVED, BUKAN RECEIVED seperti dua di atas --
        | dan itu bukan kelonggaran. Petty cash punya status RECEIVED, tetapi
        | artinya berbeda: di FPU dan Claim, RECEIVED berarti BERKASNYA sudah
        | diterima Finance dan uangnya belum keluar; di petty cash, RECEIVED
        | berarti UANGNYA sudah diambil pemohonnya -- tahap terakhir,
        | sesudahnya tidak ada apa-apa lagi.
        |
        | Petty cash tidak punya tahap "berkasnya diterima Finance" sebab
        | berkasnya tidak ke mana-mana: claim-claimnya sudah lebih dulu
        | diterima satu per satu sebelum dirangkum ke sini. Jadi yang setara
        | dengan RECEIVED di FPU justru APPROVED di sini -- sudah disetujui
        | penuh dan sudah pantas dibayar.
        |
        | Memakai RECEIVED di sini akan menutup pintunya sama sekali: begitu
        | uangnya diambil, dokumennya memang tidak pantas diangkat lagi, dan
        | sejak 22 Desember 2026 uang itu justru TIDAK BISA diambil sebelum
        | vouchernya terbit. Keduanya akan saling menunggu selamanya.
        |
        | item_attachment_key null: lampiran petty cash menempel pada
        | DOKUMENNYA, bukan pada baris. Bukti pengeluarannya ada di claim
        | masing-masing, dan itulah yang dikumpulkan PettyCash::otherPaymentLineItems().
        |
        | ho_only false: HO punya kas kecil, cabang pun punya.
        */
        'PETTY_CASH' => [
            'label' => 'Petty Cash',
            'model' => PettyCash::class,
            'number_column' => 'petty_cash_number',
            'eligible_status' => PettyCash::STATUS_APPROVED,
            'item_attachment_key' => null,
            'ho_only' => false,
            'sort_order' => 3,
            'requester_column' => 'claim_requester_id',
            'requester_fallback_column' => 'created_by',
            'representative_column' => 'created_by',
            'on_requester_approval' => 'petty_cash_receive',

            /*
            | Sama dengan kartu keterangan di modal detail modul Petty Cash:
            | tanggal, pemohon, perihal. Cabang dan department ikut karena di
            | sini dokumennya berdiri di antara dokumen lain -- satu voucher
            | bisa merangkum dokumen dari cabang yang berbeda, dan di modul
            | aslinya pertanyaan itu tidak pernah muncul.
            |
            | prepared_by muncul sendiri hanya bila formulirnya diwakilkan.
            */
            'detail_fields' => [
                'date', 'subject', 'branch', 'department',
                'requester', 'prepared_by', 'total_amount',
            ],
        ],
    ],


    /*
    |--------------------------------------------------------------------------
    | Banyaknya dokumen yang ditawarkan pada pencarian
    |--------------------------------------------------------------------------
    | Pilihan nomor dokumen memakai pencarian ketik, bukan daftar penuh:
    | dokumen yang layak diangkat bisa ratusan, dan menurunkan semuanya ke
    | layar hanya memperlambat tanpa membantu siapa pun menemukan nomornya.
    |--------------------------------------------------------------------------
    */
    'search_limit' => 30,

    /*
    |--------------------------------------------------------------------------
    | Jenis akun Accurate untuk kolom Kas / Bank
    |--------------------------------------------------------------------------
    | Kolom Kas/Bank tidak menawarkan seluruh bagan akun, hanya akun bertipe
    | kas dan bank -- voucher ini mencairkan uang, dan uang hanya keluar dari
    | akun semacam itu. Menawarkan seluruhnya membuat akun pendapatan dan
    | persediaan ikut muncul sebagai pilihan yang mustahil benar.
    |
    | Nilainya kode enum milik Accurate, bukan tulisan yang dibaca manusia.
    | Ditaruh di sini, bukan dituliskan di dalam kode, supaya bisa dikoreksi
    | tanpa menyentuh controller maupun halaman -- termasuk bila Accurate
    | memakai kode yang berbeda dari dugaan awal.
    |--------------------------------------------------------------------------
    */
    'cash_bank_account_type' => 'CASH_BANK',

    /*
    |--------------------------------------------------------------------------
    | Pencairan ditahan sampai vouchernya terbit
    |--------------------------------------------------------------------------
    | true: FPU tidak bisa ditandai "dicairkan" dan Claim tidak bisa ditandai
    | "dibayarkan" sebelum ada Other Payment yang mengangkatnya.
    |
    | Aturannya ditegakkan App\Support\OtherPaymentDisbursementGuard, dan alasan
    | lengkapnya ada di sana. Yang perlu diketahui di tempat ini hanya satu
    | hal: aturan ini menahan SELURUH pencairan di perusahaan. Bila Other Payment
    | ternyata belum dipakai Finance sehari-hari, menyalakannya berarti
    | menghentikan pembayaran sampai ada yang menerbitkan vouchernya.
    |
    | SAKELARNYA DI .env, BUKAN DI BERKAS INI.
    |
    | Paragraf di atas sudah menjanjikan "bisa dicapai tanpa menunggu rilis
    | kode", tetapi nilainya dahulu ditulis langsung di sini -- sehingga
    | mematikannya tetap berarti menyunting berkas lalu menaikkannya. Janjinya
    | baru benar setelah dibaca dari env.
    |
    | BAWAANNYA MATI. Other Payment baru saja ikut naik ke production sementara Finance
    | belum memakainya sehari-hari, dan menyala secara bawaan berarti setiap
    | pemasangan baru -- termasuk yang tidak sengaja -- langsung menghentikan
    | seluruh pencairan perusahaan. Aturan yang menahan uang perusahaan tidak
    | pantas menyala karena kelalaian; ia harus dinyalakan dengan sengaja.
    |
    | Menyalakannya kelak: OTHER_PAYMENT_REQUIRE_VOUCHER_BEFORE_DISBURSEMENT=true pada
    | .env, lalu `php artisan config:clear` (atau `config:cache` ulang bila
    | config-nya memang di-cache -- tanpa itu nilai lamanya masih terpakai).
    |--------------------------------------------------------------------------
    */
    'require_voucher_before_disbursement' => (bool) env(
        'OTHER_PAYMENT_REQUIRE_VOUCHER_BEFORE_DISBURSEMENT',
        false,
    ),

    /*
    |--------------------------------------------------------------------------
    | Uang kas kecil ditahan sampai vouchernya terbit
    |--------------------------------------------------------------------------
    | true: pemohon petty cash -- dan perwakilannya -- tidak bisa menekan
    | "Terima Uang" sebelum ada Other Payment yang mengangkat dokumen petty
    | cash itu.
    |
    | SAKELAR TERSENDIRI, BUKAN MENUMPANG YANG DI ATAS, dan alasannya ada di
    | AppSupportOtherPaymentDisbursementGuard: yang di atas bawaannya MATI
    | karena ia keputusan peluncuran yang menahan seluruh pencairan
    | perusahaan, sedangkan yang ini bawaannya HIDUP karena ia aturan yang
    | memang diminta -- urutan kerjanya di cabang sudah begitu, PIC
    | menerbitkan voucher lebih dulu, baru pemegang kas mengeluarkan uang
    | tunainya.
    |
    | Siapa "PIC"-nya tidak disebut di sini dan tidak di mana pun dalam kode:
    | yang boleh menerbitkan voucher ditentukan izin other_payment.create
    | lewat matriks, jadi menambah atau memindahkan orangnya tidak menuntut
    | rilis kode.
    |
    | Mematikannya kelak: OTHER_PAYMENT_REQUIRE_VOUCHER_BEFORE_PETTY_CASH_RECEIVE=false
    | pada .env, lalu `php artisan config:clear`.
    |--------------------------------------------------------------------------
    */
    'require_voucher_before_petty_cash_receive' => (bool) env(
        'OTHER_PAYMENT_REQUIRE_VOUCHER_BEFORE_PETTY_CASH_RECEIVE',
        true,
    ),

    /*
    |--------------------------------------------------------------------------
    | Mengirim bukti ke Accurate
    |--------------------------------------------------------------------------
    | Bukti yang menempel pada tiap baris rincian ikut diunggah ke dokumen
    | Other Payment di Accurate lewat attachment/attach.do. Berkasnya dikirim
    | sebagai Base64 di dalam body JSON, bukan sebagai multipart upload.
    |
    | Ketiga batas di bawah ADALAH BATAS ACCURATE, bukan batas kita. Ditulis
    | di sini supaya bisa diikuti bila Accurate mengubahnya, dan supaya
    | berkas yang pasti ditolak bisa disaring lebih dulu -- berkas 20 MB yang
    | dikirim hanya untuk ditolak membuang waktu orang yang menunggu, dan
    | menghabiskan jatah permintaan per detik untuk sesuatu yang sia-sia.
    |
    |   max_file_size      10 MB per berkas
    |   max_files          30 berkas per transaksi
    |   allowed_extensions jenis yang diterima Accurate
    |
    | transaction_type 'PAY' adalah kode Accurate untuk Pembayaran (other
    | payment) -- jenis dokumen yang dipakai Other Payment. Dinyatakan di sini, bukan
    | ditulis di dalam kode, karena ia pasangan dari endpoint yang dipakai
    | OtherPaymentAccuratePostingService: bila kelak Other Payment dikirim sebagai jenis dokumen
    | yang lain, keduanya harus berubah berbarengan.
    |--------------------------------------------------------------------------
    */
    'attachment' => [
        'transaction_type' => 'PAY',

        'max_file_size' => 10 * 1024 * 1024,
        'max_files' => 30,

        'allowed_extensions' => [
            'gif', 'png', 'jpg', 'jpeg', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'heic',
        ],

        /*
        | Unggahan Base64 jauh lebih besar dan lebih lambat daripada
        | permintaan JSON biasa: 10 MB berkas menjadi sekitar 13,4 MB badan
        | permintaan. Batas waktu bawaan Laravel (30 detik) terlalu pendek
        | untuk itu pada sambungan yang biasa saja.
        */
        'timeout' => 120,
    ],
];
