<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Daftar modul: satu berkas untuk semuanya
|--------------------------------------------------------------------------
| Dua belas seeder modul sebelumnya menuliskan tiga langkah yang sama persis
| -- daftarkan permission module, daftarkan permission-nya, buat menunya --
| dengan hanya datanya yang berbeda. Di sini datanya menjadi daftar, dan
| langkahnya ditulis satu kali.
|
| MODUL BARU TIDAK PERLU BERKAS BARU. Cukup satu entri di dalam MODULES.
|
| YANG SENGAJA TIDAK DIKERJAKAN DI SINI: memberikan izin kepada role.
|
| Registry ini mendaftarkan, tidak memutuskan. Siapa yang boleh menerbitkan,
| menyetujui, atau membayarkan apa pun adalah keputusan yang harus terlihat di
| layar Role Permission -- bukan sesuatu yang menyala diam-diam karena sebuah
| seeder dijalankan. Konsekuensinya: sesudah seeder ini, modulnya terdaftar
| tetapi belum terlihat oleh siapa pun. Itu bukan kegagalan, itu memang
| langkah berikutnya, dan langkah itu milik manusia.
|
| AMAN DIJALANKAN BERULANG -- seluruhnya updateOrInsert.
|--------------------------------------------------------------------------
*/
class ModuleRegistrySeeder extends Seeder
{
    /*
    |--------------------------------------------------------------------------
    | Daftar modulnya
    |--------------------------------------------------------------------------
    | Bentuk tiap entri:
    |
    |   'kode_module' => [
    |       'name'         nama yang dibaca manusia
    |       'description'  keterangan di layar Role Permission
    |       'route_prefix' HARUS sama persis dengan folder halaman Vue-nya
    |       'sort_order'   urutan tampil di layar Role Permission
    |
    |       'approval'     null bila modul ini tidak punya approval flow
    |           'type'              kode dokumen di layar Approval Flow
    |           'label'             namanya di layar itu
    |           'uses_area_matrix'  lihat catatan pada Other Payment di bawah
    |
    |       'permissions'  action => [nama, keterangan, butuh scope]
    |           Kodenya disusun sendiri menjadi "module.action", persis seperti
    |           yang dilakukan layar Permission Modules.
    |
    |       'menu'         null bila modul ini tidak punya menu sendiri
    |           'parent'   menu induknya; dibuat bila belum ada
    |           'child'    halamannya
    |   ]
    |--------------------------------------------------------------------------
    */
    private const MODULES = [
        /*
        |----------------------------------------------------------------------
        | Other Payment
        |----------------------------------------------------------------------
        | Dokumen pencairan lewat bank atas dokumen yang sudah disetujui dan
        | berkasnya sudah diterima Finance -- untuk sekarang FPU dan Claim.
        |
        | approval_document_type sudah diisi walau alurnya belum dibangun,
        | supaya Other Payment langsung bisa dipilih di layar Approval Flow begitu
        | alurnya menyusul.
        |
        | uses_area_matrix SENGAJA false: alur Other Payment berlaku global, tidak
        | dibatasi area maupun department. Konsekuensinya mengikat generator
        | yang menyusul nanti -- ia harus mencocokkan alur TANPA menyaring
        | area_type, seperti generator PO dan Vendor. Generator bermatriks
        | membandingkan area_type dengan kesamaan tegas, sehingga alur Other Payment yang
        | area_type-nya kosong tidak akan pernah cocok dengan apa pun bila
        | disaring begitu.
        |
        | Tidak ada permission "approve", mengikuti seluruh modul pengajuan
        | dana: yang boleh menyetujui adalah orang yang namanya tercatat pada
        | baris approval dokumen itu, bukan pemegang permission tertentu.
        |----------------------------------------------------------------------
        */
        'other_payment' => [
            'name' => 'Other Payment',
            'description' => 'Voucher pencairan lewat bank atas FPU dan Claim yang sudah disetujui dan berkasnya sudah diterima.',
            'route_prefix' => '/cash_bank/other_payment',
            'sort_order' => 65,

            'approval' => [
                'type' => 'OTHER_PAYMENT',
                'label' => 'Other Payment',
                'uses_area_matrix' => false,
            ],

            'permissions' => [
                'view' => [
                    'View Other Payment',
                    'Melihat daftar dan detail Other Payment sesuai scope akses.',
                    true,
                ],

                'create' => [
                    'Create Other Payment',
                    'Menerbitkan Other Payment baru atas dokumen yang sudah disetujui dan berkasnya sudah diterima.',
                    false,
                ],

                'update' => [
                    'Update Other Payment',
                    'Mengubah Other Payment yang masih berstatus draft.',
                    true,
                ],

                'delete' => [
                    'Delete Other Payment',
                    'Menghapus Other Payment yang masih berstatus draft.',
                    true,
                ],

                'submit' => [
                    'Submit Other Payment',
                    'Mengajukan Other Payment ke proses approval.',
                    true,
                ],

                /*
                | TIDAK ADA permission 'approve', dan itu disengaja.
                |
                | Siapa yang boleh menyetujui ditentukan ALUR PERSETUJUAN
                | (tabel *_approvals yang dibekukan saat pengajuan), bukan
                | izin. Izinnya dihapus 17 Desember 2026 lewat migrasi
                | 2026_12_17_180000 karena ia menuntut syarat kedua yang
                | membuat alur yang sudah benar tetap diam: badge sidebar dan
                | saringan "menunggu approval saya" membaca rantai, sementara
                | tombolnya membaca izin -- dua jawaban untuk satu pertanyaan.
                |
                | Modul ber-approval BERIKUTNYA jangan mendaftarkannya lagi.
                */

                'cancel' => [
                    'Cancel Other Payment',
                    'Membatalkan Other Payment. Dokumen sumbernya kembali bisa diangkat pada Other Payment yang baru.',
                    true,
                ],

                'export' => [
                    'Export Other Payment',
                    'Export data Other Payment ke Excel, sesuai data yang tampil pada daftar.',
                    false,
                ],
            ],

            /*
            | Other Payment TIDAK menempel pada "Pengajuan Dana", melainkan pada menu
            | induk tersendiri bernama "Cash & Bank", tepat di bawahnya dan
            | masih di dalam section Finance yang sama.
            |
            | Pemisahan itu ada artinya: "Pengajuan Dana" berisi permintaan
            | uang, "Cash & Bank" berisi pengeluarannya. Dua hal yang berbeda,
            | dikerjakan orang yang berbeda pula.
            |
            | Induknya dibuat di sini bila belum ada, karena Other Payment adalah
            | penghuni pertamanya. Isinya akan bertambah.
            */
            'menu' => [
                'parent' => [
                    'name' => 'Cash & Bank',
                    'section' => 'Finance',
                    'icon' => 'tabler-building-bank',
                    'order' => 5,
                ],

                'child' => [
                    'name' => 'Other Payment',
                    'path' => '/cash_bank/other_payment',
                    'route_name' => 'other_payment',
                    'icon' => 'tabler-file-dollar',
                    'order' => 1,
                ],
            ],
        ],

        'journal_voucher' => [
            'name' => 'Journal Voucher',
            'description' => 'Jurnal umum atas dokumen yang sudah disetujui. Untuk sekarang jenisnya baru satu: Top Up Petty Cash.',
            'route_prefix' => '/general_ledger/journal_voucher',
            'sort_order' => 70,

            'approval' => [
                'type' => 'JOURNAL_VOUCHER',
                'label' => 'Journal Voucher',
                'uses_area_matrix' => false,
            ],

            'permissions' => [
                'view' => [
                    'View Journal Voucher',
                    'Melihat daftar dan detail Journal Voucher sesuai scope akses.',
                    true,
                ],

                'create' => [
                    'Create Journal Voucher',
                    'Menerbitkan Journal Voucher baru atas dokumen yang sudah disetujui dan belum pernah dijurnal.',
                    false,
                ],

                'update' => [
                    'Update Journal Voucher',
                    'Mengubah Journal Voucher yang masih berstatus draft atau sedang direvisi.',
                    true,
                ],

                'delete' => [
                    'Delete Journal Voucher',
                    'Menghapus Journal Voucher yang masih berstatus draft atau sedang direvisi.',
                    true,
                ],

                /*
                | Tiga izin di bawah ini DIDAFTARKAN LEBIH DULU DARI PINTUNYA.
                |
                | Alur approval Journal Voucher belum dibangun -- belum ada
                | submit/approve/reject di routes/api.php. Izinnya tetap
                | didaftarkan sekarang supaya matriks izin tidak perlu
                | disentuh ulang saat alurnya menyusul, dan supaya tabel
                | journal_voucher_approvals yang sudah terlanjur ada punya
                | pasangan izin yang jelas.
                |
                | Memberi izin ini ke sebuah role TIDAK membuat tombolnya
                | muncul: tombolnya belum ada.
                */
                'submit' => [
                    'Submit Journal Voucher',
                    'Mengajukan Journal Voucher ke proses approval.',
                    true,
                ],

                /*
                | TIDAK ADA permission 'approve', dan itu disengaja.
                |
                | Siapa yang boleh menyetujui ditentukan ALUR PERSETUJUAN
                | (tabel *_approvals yang dibekukan saat pengajuan), bukan
                | izin. Izinnya dihapus 17 Desember 2026 lewat migrasi
                | 2026_12_17_180000 karena ia menuntut syarat kedua yang
                | membuat alur yang sudah benar tetap diam: badge sidebar dan
                | saringan "menunggu approval saya" membaca rantai, sementara
                | tombolnya membaca izin -- dua jawaban untuk satu pertanyaan.
                |
                | Modul ber-approval BERIKUTNYA jangan mendaftarkannya lagi.
                */

                'cancel' => [
                    'Cancel Journal Voucher',
                    'Membatalkan Journal Voucher. Dokumen sumbernya kembali bisa dijurnal pada voucher yang baru.',
                    true,
                ],

                'export' => [
                    'Export Journal Voucher',
                    'Export data Journal Voucher ke Excel, sesuai data yang tampil pada daftar.',
                    false,
                ],
            ],

            /*
            | Induk tersendiri: "General Ledger", bukan menempel pada
            | "Cash & Bank".
            |
            | Keduanya memang berdekatan, tapi berbeda pekerjaan: Cash & Bank
            | mengeluarkan uangnya, General Ledger mencatat jurnalnya. Orang
            | yang mengerjakannya pun belum tentu sama.
            |
            | Nomor urutnya diminta 6; bila sudah terpakai, urutanAman() di
            | bawah menggesernya ke nomor bebas berikutnya -- lihat
            | keterangan panjang di sana soal menu induk bernomor kembar.
            */
            'menu' => [
                'parent' => [
                    'name' => 'General Ledger',
                    'section' => 'Finance',
                    'icon' => 'tabler-book',
                    'order' => 6,
                ],

                'child' => [
                    'name' => 'Journal Voucher',
                    'path' => '/general_ledger/journal_voucher',
                    'route_name' => 'journal_voucher',
                    'icon' => 'tabler-notebook',
                    'order' => 1,
                ],
            ],
        ],
    ];

    public function run(): void
    {
        $now = now();

        foreach (self::MODULES as $code => $spec) {
            $this->command?->info("Modul \"{$code}\":");

            $this->daftarkanModule($code, $spec, $now);
            $this->daftarkanPermission($code, $spec['permissions'] ?? [], $now);
            $this->daftarkanMenu($spec['menu'] ?? null, $now);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Permission module
    |--------------------------------------------------------------------------
    | route_prefix dipakai frontend untuk mencocokkan halaman dengan
    | permission. Nilainya harus sama persis dengan folder halaman Vue.
    |--------------------------------------------------------------------------
    */
    private function daftarkanModule(string $code, array $spec, $now): void
    {
        $approval = $spec['approval'] ?? null;

        DB::table('permission_modules')->updateOrInsert(
            ['code' => $code],
            [
                'name' => $spec['name'],
                'description' => $spec['description'] ?? null,
                'route_prefix' => $spec['route_prefix'],
                'sort_order' => $spec['sort_order'] ?? 0,

                'approval_document_type' => $approval['type'] ?? null,
                'approval_document_label' => $approval['label'] ?? null,
                'approval_uses_area_matrix' => (bool) ($approval['uses_area_matrix'] ?? false),

                'is_active' => true,
                'updated_at' => $now,
            ],
        );

        DB::table('permission_modules')
            ->where('code', $code)
            ->whereNull('created_at')
            ->update(['created_at' => $now]);

        $this->command?->info('  permission module terdaftar.');
    }

    /*
    |--------------------------------------------------------------------------
    | Permission
    |--------------------------------------------------------------------------
    */
    private function daftarkanPermission(string $module, array $permissions, $now): void
    {
        foreach ($permissions as $action => [$name, $description, $requiresScope]) {
            $code = $module . '.' . $action;

            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                [
                    'module' => $module,
                    'action' => $action,
                    'name' => $name,
                    'description' => $description,
                    'requires_scope' => (bool) $requiresScope,
                    'is_active' => true,
                    'updated_at' => $now,
                ],
            );

            DB::table('permissions')
                ->where('code', $code)
                ->whereNull('created_at')
                ->update(['created_at' => $now]);
        }

        $this->command?->info('  ' . count($permissions) . ' permission terdaftar.');
    }

    /*
    |--------------------------------------------------------------------------
    | Menu
    |--------------------------------------------------------------------------
    */
    private function daftarkanMenu(?array $menu, $now): void
    {
        if (!$menu) {
            return;
        }

        $parentId = $this->pastikanInduk($menu['parent'], $now);

        if (!$parentId) {
            return;
        }

        $anak = $menu['child'];

        $sudahAda = DB::table('menus')
            ->where('parent_id', $parentId)
            ->where('name', $anak['name'])
            ->first(['id', 'order_no']);

        $urutan = $this->urutanAman(
            (int) $anak['order'],
            $parentId,
            $sudahAda?->id,
            $sudahAda ? (int) $sudahAda->order_no : null,
            $anak['name'],
        );

        DB::table('menus')->updateOrInsert(
            [
                'name' => $anak['name'],
                'parent_id' => $parentId,
            ],
            [
                'path' => $anak['path'] ?? null,
                'route_name' => $anak['route_name'] ?? null,
                'icon' => $anak['icon'] ?? null,
                'order_no' => $urutan,
                'is_active' => true,
                'show_in_sidebar' => true,
                'updated_at' => $now,
            ],
        );

        DB::table('menus')
            ->where('parent_id', $parentId)
            ->where('name', $anak['name'])
            ->whereNull('created_at')
            ->update(['created_at' => $now]);

        $this->command?->info("  menu \"{$anak['name']}\" terdaftar pada \"{$menu['parent']['name']}\".");
    }

    /**
     * Menu induknya, dibuat bila belum ada. Mengembalikan null bila gagal.
     */
    private function pastikanInduk(array $induk, $now): ?int
    {
        $sectionId = DB::table('menu_sections')
            ->where('name', $induk['section'])
            ->value('id');

        if (!$sectionId) {
            $this->command?->warn(
                "  section \"{$induk['section']}\" tidak ada -- menunya dilewati."
                . ' Jalankan MenuSectionSeeder lebih dulu.',
            );

            return null;
        }

        $sudahAda = DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', $induk['name'])
            ->first(['id', 'order_no']);

        $urutan = $this->urutanAman(
            (int) $induk['order'],
            null,
            $sudahAda?->id,
            $sudahAda ? (int) $sudahAda->order_no : null,
            $induk['name'],
        );

        DB::table('menus')->updateOrInsert(
            [
                'name' => $induk['name'],
                'parent_id' => null,
            ],
            [
                /* Menu induk hanya wadah: tidak punya halaman sendiri. */
                'path' => null,
                'route_name' => null,
                'icon' => $induk['icon'] ?? null,
                'order_no' => $urutan,
                'menu_section_id' => $sectionId,
                'is_active' => true,
                'show_in_sidebar' => true,
                'updated_at' => $now,
            ],
        );

        DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', $induk['name'])
            ->whereNull('created_at')
            ->update(['created_at' => $now]);

        return DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', $induk['name'])
            ->value('id');
    }

    /*
    |--------------------------------------------------------------------------
    | Nomor urut yang juga diterima layar Menu Management
    |--------------------------------------------------------------------------
    | Seeder menulis langsung ke tabel dan melewati validasi controller. Itulah
    | sebabnya basis data bisa memuat tiga menu induk yang sama-sama bernomor
    | 5, padahal MenuController::validateOrderNoIsUnique() menolak nomor kembar
    | -- dan akibatnya ketiga menu itu tidak bisa lagi DISUNTING dari layar,
    | meski nomornya tidak ikut diubah.
    |
    | Jadi yang dijaga di sini bukan kerapian, melainkan agar seeder tidak
    | pernah menuliskan keadaan yang layarnya sendiri menolak.
    |
    | Keunikannya dihitung per induk, dan untuk menu induk berarti LINTAS
    | SECTION -- sama seperti controllernya, yang menyaring whereNull
    | ('parent_id') tanpa melihat section sama sekali.
    |--------------------------------------------------------------------------
    */
    private function urutanAman(
        int $diminta,
        ?int $parentId,
        ?int $menuIdSekarang,
        ?int $urutanSekarang,
        string $namaMenu,
    ): int {
        $bentrok = function (int $nomor) use ($parentId, $menuIdSekarang): bool {
            $query = DB::table('menus')->where('order_no', $nomor);

            $parentId === null
                ? $query->whereNull('parent_id')
                : $query->where('parent_id', $parentId);

            if ($menuIdSekarang) {
                $query->where('id', '!=', $menuIdSekarang);
            }

            return $query->exists();
        };

        if (!$bentrok($diminta)) {
            return $diminta;
        }

        /*
        | Menunya sudah ada: nomornya DIBIARKAN. Menggesernya diam-diam akan
        | mengubah susunan sidebar yang mungkin sudah ditata orang lewat layar.
        */
        if ($menuIdSekarang !== null && $urutanSekarang !== null) {
            $this->command?->warn(
                "  nomor urut {$diminta} sudah dipakai menu lain --"
                . " \"{$namaMenu}\" dibiarkan pada nomor {$urutanSekarang}.",
            );

            return $urutanSekarang;
        }

        /* Menu baru: diberi nomor bebas terdekat supaya tidak gagal. */
        $nomor = $diminta;

        while ($bentrok($nomor) && $nomor < $diminta + 1000) {
            $nomor++;
        }

        $this->command?->warn(
            "  nomor urut {$diminta} sudah dipakai --"
            . " \"{$namaMenu}\" memakai nomor {$nomor}.",
        );

        return $nomor;
    }
}
