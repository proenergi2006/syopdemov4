<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Modul Petty Cash
|--------------------------------------------------------------------------
| Tiga modul sekaligus, karena ketiganya memang tiga layar yang berbeda
| wewenangnya:
|
|   petty_cash                 formulir pembayaran claim kecil dari kas kecil
|   petty_cash_topup           pengisian kembali kas kecil
|   master_petty_cash_ceiling  plafon per cabang
|
| SEEDER INI TIDAK MEMBERIKAN PERMISSION BARU KEPADA SIAPA PUN. Ia hanya
| mendaftarkan permission-nya supaya muncul di layar Role Permission. Siapa
| yang memegang kas kecil di tiap cabang adalah keputusan yang harus terlihat
| di layar itu, bukan keputusan yang terkubur di dalam seeder.
|
| SATU PENGECUALIAN, dan bukan pemberian wewenang baru: wariskanIzinPemegang()
| memindahkan pegangan yang SUDAH ADA ke nama barunya. Lihat keterangannya.
|
| Tiga permission yang dahulu satu:
|
|   petty_cash.create        boleh mengajukan petty cash. SCOPE-nya yang
|                            menentukan claim siapa: OWN_DATA/NONE hanya claim
|                            sendiri, OWN_DEPARTMENT menambah department yang
|                            bisa ia akses, OWN_CABANG/ALL seluruh claim di
|                            cabangnya -- itulah ADH cabang dan Finance HO.
|                            Diberikan luas, kebanyakan dengan OWN_DATA, dan
|                            karena itu tidak boleh lagi menjadi penentu siapa
|                            pemegang kas kecil.
|
|   petty_cash.holder        pemegang kas kecil. Inilah penentunya sekarang:
|                            yang memegangnya di sebuah cabang adalah yang
|                            boleh MENERIMA claim kecil di cabang itu. Tetap
|                            sempit -- diberikan per orang, bukan per role.
|
|   petty_cash.view_balance  boleh melihat plafon dan saldo kas kecil. Pemohon
|                            tidak boleh: yang perlu ia tahu hanya cukup atau
|                            tidak, bukan berapa isi kas cabangnya.
|
| Aman dijalankan berulang: seluruhnya updateOrInsert.
|--------------------------------------------------------------------------
*/
class PettyCashModuleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $this->seedPermissionModules($now);
        $this->seedPermissions($now);
        $this->wariskanIzinPemegang($now);
        $this->seedMenus($now);
    }

    /*
    |--------------------------------------------------------------------------
    | Permission module
    |--------------------------------------------------------------------------
    | route_prefix dipakai frontend untuk mencocokkan halaman dengan
    | permission. Nilainya harus sama persis dengan folder halaman Vue.
    |--------------------------------------------------------------------------
    */
    private function seedPermissionModules($now): void
    {
        $modules = [
            [
                'code' => 'petty_cash',
                'name' => 'Petty Cash',
                'description' => 'Pembayaran beberapa claim kecil sekaligus dari kas kecil cabang, pada menu Pengajuan Dana.',
                'route_prefix' => '/fund_request/petty_cash',
                'sort_order' => 63,

                /*
                | Alurnya dipilih dari area dan department, seperti Claim.
                | Nominal ikut dibandingkan oleh generatornya -- itu perilaku
                | generator, bukan matriks, jadi tidak ada penanda tersendiri
                | untuknya di sini.
                */
                'approval_document_type' => 'PETTY_CASH',
                'approval_document_label' => 'Petty Cash',
                'approval_uses_area_matrix' => true,
            ],
            [
                'code' => 'petty_cash_topup',
                'name' => 'Top Up Petty Cash',
                'description' => 'Pengisian kembali kas kecil cabang sampai plafonnya, pada menu Pengajuan Dana.',
                'route_prefix' => '/fund_request/petty_cash_topup',
                'sort_order' => 64,
                'approval_document_type' => 'PETTY_CASH_TOPUP',
                'approval_document_label' => 'Top Up Petty Cash',
                'approval_uses_area_matrix' => true,
            ],
            [
                'code' => 'master_petty_cash_ceiling',
                'name' => 'Master Plafon Petty Cash',
                'description' => 'Plafon kas kecil per cabang, ambang claim yang wajib lewat petty cash, dan ambang peringatan saldo.',
                'route_prefix' => '/master/petty-cash-ceiling',
                'sort_order' => 28,

                /* Master, bukan dokumen -- tidak punya approval flow. */
                'approval_document_type' => null,
                'approval_document_label' => null,
                'approval_uses_area_matrix' => false,
            ],
        ];

        foreach ($modules as $module) {
            DB::table('permission_modules')->updateOrInsert(
                ['code' => $module['code']],
                [
                    'name' => $module['name'],
                    'description' => $module['description'],
                    'route_prefix' => $module['route_prefix'],
                    'sort_order' => $module['sort_order'],
                    'is_active' => true,
                    'approval_document_type' => $module['approval_document_type'],
                    'approval_document_label' => $module['approval_document_label'],
                    'approval_uses_area_matrix' => $module['approval_uses_area_matrix'],
                    'updated_at' => $now,
                ],
            );

            DB::table('permission_modules')
                ->where('code', $module['code'])
                ->whereNull('created_at')
                ->update(['created_at' => $now]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Permission
    |--------------------------------------------------------------------------
    | Tidak ada permission "approve". Mengikuti keempat modul yang sudah ada:
    | yang boleh menyetujui adalah orang yang namanya tercatat pada baris
    | approval dokumen itu, bukan orang yang punya permission tertentu.
    |--------------------------------------------------------------------------
    */
    private function seedPermissions($now): void
    {
        $permissions = [
            /*
            |------------------------------------------------------------------
            | Petty Cash
            |------------------------------------------------------------------
            */
            ['petty_cash', 'view', 'View Petty Cash',
                'Melihat daftar dan detail Petty Cash sesuai scope akses.', true],

            /*
            | Izin MENGAJUKAN, dan SCOPE-nya menentukan claim siapa.
            |
            | Dahulu permission ini sekaligus penentu pemegang kas kecil.
            | Tidak lagi: yang mengajukan petty cash sekarang adalah pemohon
            | claim-nya sendiri, jadi permission ini diberikan luas -- dan
            | wewenang yang dahulu menumpang di sini pindah ke
            | petty_cash.holder dan petty_cash.view_balance.
            |
            | requires_scope DIHIDUPKAN supaya pilihan scope-nya muncul di
            | layar Role Permission. Pegangan lama yang bernilai NONE tetap
            | berarti "claim sendiri saja" -- jadi menghidupkannya tidak
            | melonggarkan apa pun sampai ada yang mengubahnya dengan sengaja.
            */
            ['petty_cash', 'create', 'Create Petty Cash',
                'Mengajukan Petty Cash. Scope menentukan claim siapa yang bisa dibundel: OWN_DATA hanya '
                . 'claim sendiri; OWN_DEPARTMENT menambah claim department yang bisa diakses; OWN_CABANG '
                . 'atau ALL seluruh claim di cabangnya, yaitu pola ADH cabang dan Finance HO. Claim milik '
                . 'role level 1 dan 2 -- staf sampai supervisor -- tidak pernah bisa diwakilkan; mereka '
                . 'wajib mengajukan sendiri.', true],

            /*
            | PERMISSION PENENTU PEMEGANG KAS KECIL.
            |
            | Siapa pun yang memegangnya di sebuah cabang adalah orang yang
            | boleh menerima claim kecil di cabang itu, dan yang dikabari saat
            | saldo kas kecilnya menipis. Diberikan per orang, bukan per role,
            | supaya HO dan cabang yang belum punya ADH tetap bisa ditunjuk
            | tanpa menambah pemegang role Admin Head yang artinya lebih luas.
            |
            | TIDAK diberikan ke pemohon. Kalau diberikan luas, aturan "claim
            | kecil hanya diterima pemegang kas kecil" tidak berarti apa-apa.
            */
            ['petty_cash', 'holder', 'Pemegang Kas Kecil',
                'Menandai pemegang kas kecil sebuah cabang. Hanya pemegangnya yang boleh menerima claim '
                . 'yang wajib lewat petty cash, mengajukan top up, dan dikabari saat saldonya menipis.', false],

            /*
            | Plafon dan saldo kas kecil: angka yang tidak boleh dilihat
            | pemohon.
            |
            | Bukan sekadar menyembunyikan panelnya di layar. Tanpa permission
            | ini, saldo dan plafon tidak dikirim sama sekali di jawaban API
            | -- termasuk di pesan penolakan "saldo tidak cukup", yang kalau
            | menyebut angkanya akan membocorkan tepat apa yang disembunyikan.
            */
            ['petty_cash', 'view_balance', 'Lihat Saldo Kas Kecil',
                'Melihat plafon dan saldo kas kecil cabang pada panel daftar Petty Cash, pada detail '
                . 'dokumennya, dan pada pesan penolakan saldo tidak cukup.', false],

            /*
            | Export buku mutasi dari PANEL SALDO, bukan dari layar master.
            |
            | Sengaja BUKAN master_petty_cash_ceiling.export. Panel saldo ada
            | justru karena ADH cabang tidak memegang izin master mana pun --
            | itulah sebab endpoint my-ceilings berdiri terpisah. Menuntut
            | izin master di sini akan mengembalikan persoalan yang sama:
            | orang yang memegang uangnya tidak bisa membawa keluar buku
            | miliknya sendiri.
            |
            | Dipasangkan dengan view_balance: yang satu melihat di layar,
            | yang satu membawanya keluar sebagai berkas. Dua akibat yang
            | berbeda, jadi dua izin.
            */
            ['petty_cash', 'export_balance', 'Export Buku Mutasi Kas Kecil',
                'Mengunduh buku mutasi kas kecil cabang sebagai berkas Excel dari panel saldo. '
                . 'Butuh izin Lihat Saldo Kas Kecil juga.', false],

            ['petty_cash', 'update', 'Update Petty Cash',
                'Mengubah Petty Cash yang masih berstatus draft.', true],
            ['petty_cash', 'delete', 'Delete Petty Cash',
                'Menghapus Petty Cash yang masih berstatus draft.', true],
            ['petty_cash', 'submit', 'Submit Petty Cash',
                'Mengajukan Petty Cash ke proses approval.', true],

            /*
            | Pembatalan hanya tersedia antara disetujui penuh dan diterimanya
            | uang. Sesudah uangnya keluar, yang masuk akal bukan pembatalan
            | melainkan penyesuaian saldo yang tercatat alasannya.
            */
            ['petty_cash', 'cancel', 'Cancel Petty Cash',
                'Membatalkan Petty Cash yang sudah disetujui penuh tetapi uangnya belum diterima pemohon.', true],

            /*
            | TIDAK ADA PERMISSION UNTUK MENERIMA UANG, dan itu disengaja.
            |
            | Aksi terakhir petty cash adalah pemohonnya menyatakan uangnya
            | sudah ia terima -- di saat itulah saldo terpotong dan claim-nya
            | menjadi PAID. Yang dinyatakan bukan wewenang melainkan
            | kenyataan: uangnya sudah ada di tangannya, dan tidak ada orang
            | lain yang bisa menyatakannya untuk dia. Gerbangnya kepemilikan
            | dokumen, bukan izin.
            |
            | petty_cash.disburse yang dahulu menjaga pencairan dinonaktifkan
            | di bawah -- lihat matikanIzinPencairan().
            */

            ['petty_cash', 'export', 'Export Petty Cash',
                'Export data Petty Cash ke Excel, sesuai data yang tampil pada daftar.', false],

            /*
            |------------------------------------------------------------------
            | Top Up Petty Cash
            |------------------------------------------------------------------
            */
            ['petty_cash_topup', 'view', 'View Top Up Petty Cash',
                'Melihat daftar dan detail Top Up Petty Cash sesuai scope akses.', true],
            ['petty_cash_topup', 'create', 'Create Top Up Petty Cash',
                'Mengajukan pengisian kembali kas kecil. Nominalnya dihitung sistem dari plafon dikurangi saldo.', false],
            ['petty_cash_topup', 'update', 'Update Top Up Petty Cash',
                'Mengubah Top Up Petty Cash yang masih berstatus draft.', true],
            ['petty_cash_topup', 'delete', 'Delete Top Up Petty Cash',
                'Menghapus Top Up Petty Cash yang masih berstatus draft.', true],
            ['petty_cash_topup', 'submit', 'Submit Top Up Petty Cash',
                'Mengajukan Top Up Petty Cash ke proses approval.', true],
            ['petty_cash_topup', 'cancel', 'Cancel Top Up Petty Cash',
                'Membatalkan Top Up Petty Cash yang belum disetujui penuh.', true],
            ['petty_cash_topup', 'export', 'Export Top Up Petty Cash',
                'Export data Top Up Petty Cash ke Excel.', false],

            /*
            |------------------------------------------------------------------
            | Master plafon
            |------------------------------------------------------------------
            */
            ['master_petty_cash_ceiling', 'view', 'View Plafon Petty Cash',
                'Melihat plafon kas kecil per cabang beserta saldo berjalannya.', false],
            ['master_petty_cash_ceiling', 'create', 'Create Plafon Petty Cash',
                'Menetapkan plafon kas kecil sebuah cabang. Saldo awalnya langsung tercatat sebesar plafon.', false],
            ['master_petty_cash_ceiling', 'update', 'Update Plafon Petty Cash',
                'Mengubah plafon, ambang claim, atau ambang peringatan sebuah cabang. Tidak mengubah saldo berjalan.', false],
            ['master_petty_cash_ceiling', 'delete', 'Delete Plafon Petty Cash',
                'Menonaktifkan plafon kas kecil sebuah cabang.', false],

            /*
            | Satu-satunya cara mengubah saldo tanpa dokumen.
            |
            | Dipisah dari update karena bobotnya jauh berbeda: mengubah plafon
            | tidak memindahkan uang, menyesuaikan saldo iya. Alasannya wajib
            | diisi, dan barisnya masuk buku mutasi seperti pergerakan lain.
            */
            ['master_petty_cash_ceiling', 'adjust', 'Adjust Saldo Petty Cash',
                'Menyesuaikan saldo kas kecil secara manual, misalnya karena selisih hasil hitung fisik. Wajib beralasan dan tercatat di buku mutasi.', false],

            /*
            | Export buku mutasi sebuah plafon ke Excel.
            |
            | DIPISAH dari view, dan itu bukan kerepotan tanpa guna. Melihat
            | buku mutasi di layar dan membawanya keluar sebagai berkas adalah
            | dua hal yang berbeda akibatnya: yang pertama berhenti di layar,
            | yang kedua jadi salinan saldo kas yang bisa diteruskan ke mana
            | saja. Mengikuti kelima modul yang sudah punya export sendiri.
            |
            | Tanpa scope, sama dengan izin modul ini yang lain: siapa yang
            | boleh melihat plafon cabang mana sudah ditentukan view-nya.
            */
            ['master_petty_cash_ceiling', 'export', 'Export Buku Mutasi Kas Kecil',
                'Mengunduh buku mutasi kas kecil sebuah cabang sebagai berkas Excel. Butuh izin view juga.', false],
        ];

        foreach ($permissions as [$module, $action, $name, $description, $requiresScope]) {
            $code = $module . '.' . $action;

            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                [
                    'module' => $module,
                    'action' => $action,
                    'name' => $name,
                    'description' => $description,
                    'requires_scope' => $requiresScope,
                    'is_active' => true,
                    'updated_at' => $now,
                ],
            );

            DB::table('permissions')
                ->where('code', $code)
                ->whereNull('created_at')
                ->update(['created_at' => $now]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pewarisan pegangan kas kecil
    |--------------------------------------------------------------------------
    | SATU-SATUNYA tempat seeder ini menyentuh pegangan permission, dan ia
    | tidak memberikan wewenang baru kepada siapa pun -- ia memindahkan
    | wewenang yang SUDAH DIPEGANG ke nama barunya.
    |
    | Sebabnya: sampai perombakan ini, yang menandai pemegang kas kecil adalah
    | petty_cash.create. Sesudahnya, penandanya petty_cash.holder dan
    | petty_cash.view_balance. Dibiarkan kosong, hasilnya bukan "lebih aman"
    | melainkan BERHENTINYA satu aturan yang sudah berjalan: tidak ada seorang
    | pun yang boleh menerima claim kecil, di cabang mana pun, sampai ada
    | admin yang kebetulan membaca catatan rilis. Claim kecil akan tertahan di
    | APPROVED tanpa satu pun pesan yang menjelaskan sebabnya.
    |
    | Karena itu pegangan petty_cash.create yang ada hari ini disalin ke
    | keduanya, SEKALI, dan hanya bila nama barunya memang belum dipegang
    | siapa pun. Begitu seorang admin menyentuhnya di layar Role Permission,
    | seeder ini tidak pernah menyentuhnya lagi -- keputusan manusia tidak
    | boleh ditimpa seeder yang dijalankan ulang.
    |
    | Yang harus dikerjakan admin SESUDAH ini: memberikan petty_cash.create
    | kepada seluruh pemohon. Itu memang pemberian wewenang baru, dan itu
    | keputusan yang harus diambil orang, bukan seeder.
    |--------------------------------------------------------------------------
    */
    private function wariskanIzinPemegang($now): void
    {
        $asal = DB::table('permissions')
            ->where('code', 'petty_cash.create')
            ->value('id');

        if (!$asal) {
            return;
        }

        foreach (['petty_cash.holder', 'petty_cash.view_balance'] as $kode) {
            $tujuan = DB::table('permissions')->where('code', $kode)->value('id');

            if (!$tujuan) {
                continue;
            }

            $sudahDiurus = DB::table('role_permissions')->where('permission_id', $tujuan)->exists()
                || DB::table('user_permissions')->where('permission_id', $tujuan)->exists();

            if ($sudahDiurus) {
                continue;
            }

            $peran = DB::table('role_permissions')->where('permission_id', $asal)->get();

            foreach ($peran as $baris) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $baris->role_id, 'permission_id' => $tujuan],
                    [
                        /*
                        | Scope TIDAK diwarisi: kedua permission baru tidak
                        | memakai scope sama sekali. Cabang mana yang berlaku
                        | ditentukan cabang yang bisa diakses akunnya -- lihat
                        | PettyCashEligibilityService.
                        |
                        | 'NONE', bukan null: kolomnya NOT NULL, dan itulah
                        | tulisan yang dipakai seluruh permission tanpa scope
                        | di tabel ini.
                        */
                        'scope' => 'NONE',
                        'is_active' => $baris->is_active,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );
            }

            $akun = DB::table('user_permissions')->where('permission_id', $asal)->get();

            foreach ($akun as $baris) {
                DB::table('user_permissions')->updateOrInsert(
                    ['user_id' => $baris->user_id, 'permission_id' => $tujuan],
                    [
                        'scope' => 'NONE',
                        'is_active' => $baris->is_active,
                        'created_by' => $baris->created_by,
                        'updated_by' => $baris->updated_by,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );
            }

            $this->command?->info(sprintf(
                '  %s diwarisi dari petty_cash.create: %d role, %d akun.',
                $kode,
                $peran->count(),
                $akun->count(),
            ));
        }

        $this->matikanIzinPencairan($now);
    }

    /**
     * Menonaktifkan petty_cash.disburse.
     *
     * Dinonaktifkan, BUKAN dihapus. Pegangannya di tabel role_permissions dan
     * user_permissions dibiarkan utuh: kalau suatu saat diputuskan bahwa
     * penyerahan uang perlu dicatat pemegang kasnya juga, yang dulu
     * memegangnya masih bisa dibaca. Menghapus barisnya berarti kehilangan
     * jawaban itu tanpa ada yang menuntutnya hilang.
     *
     * Yang sudah tidak ada kodenya: tidak satu pun jalur aplikasi membaca
     * permission ini lagi.
     */
    private function matikanIzinPencairan($now): void
    {
        DB::table('permissions')
            ->where('code', 'petty_cash.disburse')
            ->update([
                'is_active' => false,
                'description' => 'TIDAK DIPAKAI LAGI. Pencairan petty cash diganti aksi "Terima Uang" '
                    . 'oleh pemohonnya sendiri, yang tidak menuntut permission.',
                'updated_at' => $now,
            ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Menu
    |--------------------------------------------------------------------------
    | Dua dokumen menempel pada "Pengajuan Dana", masternya pada "Master".
    | Keduanya menu induk yang sudah ada; bila salah satu tidak ditemukan,
    | bagian itu dilewati tanpa membatalkan sisanya -- menu bisa dirapikan
    | sendiri lewat Manajemen Menu.
    |--------------------------------------------------------------------------
    */
    private function seedMenus($now): void
    {
        $this->seedChildMenu($now, 'Pengajuan Dana', [
            [
                'name' => 'Petty Cash',
                'path' => '/fund_request/petty_cash',
                'route_name' => 'petty-cash',
                'icon' => 'tabler-cash',
                'order_no' => 4,
            ],
            [
                'name' => 'Top Up Petty Cash',
                'path' => '/fund_request/petty_cash_topup',
                'route_name' => 'petty-cash-topup',
                'icon' => 'tabler-cash-banknote',
                'order_no' => 5,
            ],
        ]);

        $this->seedChildMenu($now, 'Master', [
            [
                'name' => 'Plafon Petty Cash',
                'path' => '/master/petty-cash-ceiling',
                'route_name' => 'petty-cash-ceiling',
                'icon' => 'tabler-wallet',
                'order_no' => 20,
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $children
     */
    private function seedChildMenu($now, string $parentName, array $children): void
    {
        $parentId = DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', $parentName)
            ->value('id');

        if (!$parentId) {
            $this->command?->warn(
                "Menu induk \"{$parentName}\" tidak ditemukan -- menu anaknya dilewati."
            );

            return;
        }

        foreach ($children as $child) {
            DB::table('menus')->updateOrInsert(
                [
                    'name' => $child['name'],
                    'parent_id' => $parentId,
                ],
                [
                    'path' => $child['path'],
                    'route_name' => $child['route_name'],
                    'icon' => $child['icon'],
                    'order_no' => $child['order_no'],
                    'is_active' => true,
                    'show_in_sidebar' => true,
                    'updated_at' => $now,
                ],
            );

            DB::table('menus')
                ->where('parent_id', $parentId)
                ->where('name', $child['name'])
                ->whereNull('created_at')
                ->update(['created_at' => $now]);
        }
    }
}
