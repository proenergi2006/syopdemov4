<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Modul FPU (Form Pengajuan Uang)
|--------------------------------------------------------------------------
| Mendaftarkan permission module, permission, dan menu untuk modul Pengajuan
| Dana. Aman dijalankan berulang -- seluruhnya memakai updateOrInsert.
|--------------------------------------------------------------------------
*/
class CashAdvanceModuleSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $this->seedPermissionModule($now);
        $this->seedPermissions($now);
        $this->seedMenus($now);
    }

    /*
    |--------------------------------------------------------------------------
    | Permission module
    |--------------------------------------------------------------------------
    | route_prefix dipakai frontend untuk mencocokkan halaman dengan permission.
    | Nilainya harus sama persis dengan folder halaman Vue.
    |--------------------------------------------------------------------------
    */
    private function seedPermissionModule($now): void
    {
        DB::table('permission_modules')->updateOrInsert(
            ['code' => 'cash_advance'],
            [
                'name' => 'FPU (Form Pengajuan Uang)',
                'description' => 'Module pengajuan uang muka pada menu Pengajuan Dana.',
                'route_prefix' => '/fund_request/cash_advance',
                'sort_order' => 60,
                'is_active' => true,

                /*
                | Mendaftarkan FPU sebagai jenis dokumen Approval Flow. Kolom
                | inilah yang mengisi dropdown "Jenis Dokumen" -- daftarnya
                | tidak ada di kode.
                |
                | approval_uses_area_matrix true karena flow FPU dibedakan per
                | area + department + nominal, sama seperti PR.
                */
                'approval_document_type' => 'FPU',
                'approval_document_label' => 'FPU (Form Pengajuan Uang)',
                'approval_uses_area_matrix' => true,

                /*
                | Alur FPU juga dibedakan menurut keterangan transaksinya.
                | Kolom inilah yang memunculkan medan "Keterangan Transaksi"
                | pada form approval flow; tanpa nilai true, medannya tidak
                | pernah digambar.
                |
                | DISEBUT DI SINI, BUKAN HANYA DI MIGRASINYA.
                |
                | Migrasi yang menambah kolom ini juga mengisinya lewat satu
                | UPDATE pada baris cash_advance. Itu bekerja di tempat yang
                | barisnya sudah ada saat migrasi dijalankan -- dan DIAM-DIAM
                | tidak mengenai apa pun di tempat yang modulnya baru dibuat
                | sesudahnya, karena UPDATE pada nol baris bukan galat.
                | Migrasinya pun tidak akan terulang.
                |
                | Akibatnya tidak terlihat sebagai kesalahan: jenis dokumen
                | FPU tetap muncul, hanya keterangan transaksinya yang hilang
                | dari form -- dan flow yang disimpan dari sana diam-diam
                | berlaku untuk SEMUA keterangan transaksi.
                */
                'approval_uses_transaction_category' => true,

                'updated_at' => $now,
            ],
        );

        DB::table('permission_modules')
            ->where('code', 'cash_advance')
            ->whereNull('created_at')
            ->update(['created_at' => $now]);
    }

    private function seedPermissions($now): void
    {
        $permissions = [
            [
                'action' => 'view',
                'name' => 'View FPU',
                'description' => 'Melihat daftar dan detail FPU sesuai scope akses.',
                'requires_scope' => true,
            ],
            [
                'action' => 'create',
                'name' => 'Create FPU',
                'description' => 'Membuat FPU baru.',
                'requires_scope' => false,
            ],
            [
                'action' => 'update',
                'name' => 'Update FPU',
                'description' => 'Mengubah FPU yang masih berstatus draft.',
                'requires_scope' => true,
            ],
            [
                'action' => 'delete',
                'name' => 'Delete FPU',
                'description' => 'Menghapus FPU yang masih berstatus draft.',
                'requires_scope' => true,
            ],
            [
                'action' => 'submit',
                'name' => 'Submit FPU',
                'description' => 'Mengajukan FPU ke proses approval.',
                'requires_scope' => true,
            ],
            [
                'action' => 'cancel',
                'name' => 'Cancel FPU',
                'description' => 'Membatalkan FPU yang sudah disetujui.',
                'requires_scope' => true,
            ],
            /*
            | Pencairan adalah wewenang Finance, terpisah dari approval. Tidak
            | memakai scope karena Finance melayani seluruh cabang.
            */
            /*
            | Penerimaan mendahului pencairan: PIC menandai dokumennya sudah
            | diterima untuk diproses, baru setelah itu Finance mencairkan.
            | Sama seperti pencairan, tidak memakai scope -- PIC-nya melayani
            | seluruh cabang.
            */
            [
                'action' => 'receive',
                'name' => 'Receive FPU',
                'description' => 'Menandai FPU yang sudah disetujui sudah diterima, sebelum dicairkan.',
                'requires_scope' => false,
            ],
            /*
            | Jalan mundur dari meja penerimaan.
            |
            | Dipisah dari receive karena bobotnya lain: menerima berkas
            | menambah dokumen ke antrean pembayaran, menariknya kembali
            | mencabut tanggal yang sudah dijanjikan ke pemohon lewat email.
            |
            | Tanpa aksi ini, dokumen yang terlanjur diterima keliru tidak
            | punya pintu keluar selain dicairkan.
            */
            [
                'action' => 'unreceive',
                'name' => 'Undo Receive FPU',
                'description' => 'Membatalkan penerimaan berkas FPU sehingga dokumennya kembali ke status disetujui. Tanggal pembayaran yang sudah dijanjikan ikut dibatalkan.',
                'requires_scope' => false,
            ],
            /*
            | Mengubah angka yang diajukan orang lain.
            |
            | Dipisah dari receive karena keduanya keputusan yang berbeda:
            | menerima berkas itu pekerjaan administrasi, merevisi angkanya
            | tidak. Yang memegangnya bisa menurunkan atau menaikkan nominal
            | yang sudah disetujui berjenjang, jadi ia tidak diberikan hanya
            | karena seseorang kebetulan bertugas di meja penerimaan.
            |
            | Tanpa scope: revisinya selalu dikerjakan pada dokumen yang
            | sudah lolos penyaringan view.
            */
            [
                'action' => 'revise_amount',
                'name' => 'Revise FPU Amount',
                'description' => 'Mengubah nominal rincian FPU saat menandai berkasnya diterima. Angka yang diajukan pemohon tetap tersimpan sebagai pembanding.',
                'requires_scope' => false,
            ],
            [
                'action' => 'disburse',
                'name' => 'Disburse FPU',
                'description' => 'Menandai FPU sudah dibayarkan oleh Finance.',
                'requires_scope' => false,
            ],
            /*
            | Penolakan di meja Finance, DI LUAR approval flow.
            |
            | Berbeda dari penolakan approval: yang itu dikerjakan penyetuju
            | yang namanya ada di rantai dokumen, pada saat gilirannya tiba.
            | Yang ini dikerjakan PIC Finance setelah approval tuntas, ketika
            | dokumennya sudah di mejanya dan uangnya belum berpindah.
            |
            | Dipisah dari cancel, bukan ditumpangkan padanya, karena hasil
            | akhirnya berbeda bagi yang membacanya: dokumen yang DIBATALKAN
            | ditarik kembali oleh pihak pemohon, yang DITOLAK tidak diterima
            | oleh pihak yang memeriksanya. Keduanya menutup dokumen, tetapi
            | hanya satu yang berarti "ada yang salah dengan pengajuan ini".
            |
            | Tanpa scope, sama seperti izin meja Finance lainnya: Finance
            | melayani seluruh cabang dari satu meja.
            */
            [
                'action' => 'finance_reject',
                'name' => 'Finance Reject FPU',
                'description' => 'Menolak FPU di tahap Finance, setelah approval tuntas dan sebelum uangnya berpindah. Dokumennya menjadi ditolak, sama seperti penolakan di tahap approval.',
                'requires_scope' => false,
            ],
            /*
            | Export tidak memakai scope. Isi file sudah dibatasi visibility
            | permission view, jadi permission ini hanya menjawab boleh atau
            | tidaknya menarik data keluar sistem.
            */
            [
                'action' => 'export',
                'name' => 'Export FPU',
                'description' => 'Export data FPU ke Excel, sesuai data yang tampil pada daftar.',
                'requires_scope' => false,
            ],
        ];

        foreach ($permissions as $permission) {
            $code = 'cash_advance.' . $permission['action'];

            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                [
                    'module' => 'cash_advance',
                    'action' => $permission['action'],
                    'name' => $permission['name'],
                    'description' => $permission['description'],
                    'requires_scope' => $permission['requires_scope'],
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
    | Menu
    |--------------------------------------------------------------------------
    | Menu induk baru "Pengajuan Dana", sejajar dengan Non Stock. FPU dan modul
    | turunannya nanti bernaung di bawahnya.
    |--------------------------------------------------------------------------
    */
    private function seedMenus($now): void
    {
        /*
        | Pengajuan Dana ditempatkan tepat setelah Non Stock (order_no 3),
        | sehingga Auth dan Monitoring digeser satu posisi. Tanpa penggeseran
        | ini, urutan menu bernomor sama menjadi tidak menentu.
        */
        DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', 'Auth')
            ->update(['order_no' => 5, 'updated_at' => $now]);

        DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', 'Monitoring')
            ->update(['order_no' => 6, 'updated_at' => $now]);

        DB::table('menus')->updateOrInsert(
            [
                'name' => 'Pengajuan Dana',
                'parent_id' => null,
            ],
            [
                'path' => null,
                'route_name' => null,
                'icon' => 'tabler-cash',
                'order_no' => 4,
                'is_active' => true,
                'show_in_sidebar' => true,
                'updated_at' => $now,
            ],
        );

        DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', 'Pengajuan Dana')
            ->whereNull('created_at')
            ->update(['created_at' => $now]);

        $parentId = DB::table('menus')
            ->whereNull('parent_id')
            ->where('name', 'Pengajuan Dana')
            ->value('id');

        if (!$parentId) {
            return;
        }

        DB::table('menus')->updateOrInsert(
            [
                'name' => 'FPU',
                'parent_id' => $parentId,
            ],
            [
                'path' => '/fund_request/cash_advance',
                'route_name' => 'cash-advance',
                'icon' => 'tabler-cash-banknote',
                'order_no' => 1,
                'is_active' => true,
                'show_in_sidebar' => true,
                'updated_at' => $now,
            ],
        );

        DB::table('menus')
            ->where('parent_id', $parentId)
            ->where('name', 'FPU')
            ->whereNull('created_at')
            ->update(['created_at' => $now]);
    }
}
