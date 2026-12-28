<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| IZIN APPROVE DICABUT DARI MATRIKS
|--------------------------------------------------------------------------
|
| Siapa yang boleh menyetujui sebuah dokumen ditentukan ALUR PERSETUJUAN --
| baris pada tabel *_approvals yang dibekukan saat dokumen diajukan -- bukan
| sebuah izin.
|
| Dua izin ini satu-satunya sisa pola lama, dan keduanya membingungkan:
|
|   - journal_voucher.approve sudah tidak dibaca kode mana pun sejak gerbangnya
|     dicabut 17 Desember 2026. Sebelum itu ia justru MENUTUP pintu: tidak ada
|     satu pun role di basis data yang memegangnya, jadi badge sidebar
|     menunjukkan angka sementara satu tombol pun tidak ada.
|
|   - other_payment.approve masih menjaga tiga tempat sampai hari ini, dan
|     gerbangnya dicabut bersama migrasi ini. Pemegang aktifnya -- Finance
|     Manager, CFO, CEO -- memang persis role yang berdiri di alurnya, jadi
|     tidak ada yang kehilangan apa pun: mereka tetap menyetujui lewat rantai.
|
| purchase_order_trade.approve TIDAK ikut dicabut. Modul PO Supplier belum
| memakai approval_flows sama sekali -- penyetujunya ditentukan nama role dan
| disposisi_po di layar -- jadi di sana tidak ada rantai yang bisa
| menggantikannya, dan izinnya menjaga tombol yang sungguhan.
|
| Entri keduanya sudah dibuang dari ModuleRegistrySeeder, jadi seeder yang
| dijalankan ulang tidak membangkitkannya lagi.
*/
return new class extends Migration
{
    private const KODE = [
        'other_payment.approve',
        'journal_voucher.approve',
    ];

    public function up(): void
    {
        $ids = DB::table('permissions')->whereIn('code', self::KODE)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        /* Pemberiannya ke role lebih dulu -- tidak ada FK cascade di sini. */
        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }

    /*
    | Membangkitkan kembali BARIS IZINNYA saja.
    |
    | Pemberiannya ke role tidak ikut dipulihkan: tidak ada tempat
    | menyimpannya, dan karena kodenya sudah tidak membacanya, memulihkannya
    | pun tidak mengubah apa pun. Yang menentukan tetap alur persetujuan.
    */
    public function down(): void
    {
        $now = now();

        $baris = [
            [
                'code' => 'other_payment.approve',
                'module' => 'other_payment',
                'name' => 'Approve Other Payment',
                'description' => 'Menyetujui atau menolak Other Payment pada tahap approval yang sedang menunggu orang ini.',
            ],
            [
                'code' => 'journal_voucher.approve',
                'module' => 'journal_voucher',
                'name' => 'Approve Journal Voucher',
                'description' => 'Menyetujui atau menolak Journal Voucher pada tahap approval yang sedang menunggu orang ini.',
            ],
        ];

        foreach ($baris as $b) {
            DB::table('permissions')->updateOrInsert(
                ['code' => $b['code']],
                [
                    'module' => $b['module'],
                    'action' => 'approve',
                    'name' => $b['name'],
                    'description' => $b['description'],
                    'requires_scope' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }
    }
};
