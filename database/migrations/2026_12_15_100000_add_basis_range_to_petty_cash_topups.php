<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Rentang tanggal dasar pengajuan top up
|--------------------------------------------------------------------------
| Dua kolom tanggal. Sebelum ini rentangnya hanya hidup di formulir: orang
| memilih "dari" dan "sampai", layar memakainya untuk memanggil
| eligible-petty-cash, lalu rentangnya ikut hilang bersama dialog yang
| ditutup. Dokumen yang tersimpan tidak menyebut periode mana yang ia
| gantikan -- jadi modal detailnya pun tidak punya apa-apa untuk ditunjukkan,
| dan tidak ada yang bisa menjawab "pengisian ini menutup belanja yang mana".
|
| KENAPA NULLABLE.
|
| Karena dokumen yang terlanjur tersimpan sebelum hari ini memang tidak
| pernah merekamnya, dan menebak rentangnya dari tanggal dokumen akan
| melahirkan angka yang terbaca seperti fakta padahal karangan. Null berarti
| "tidak pernah dicatat", dan layar menampilkannya apa adanya sebagai itu.
|
| KENAPA TIDAK DIPAKSA TERISI PADA DOKUMEN BARU.
|
| Penahannya ada di layar, bukan di kolomnya: tombol Simpan baru hidup
| sesudah rentangnya lengkap. Memaksanya NOT NULL di sini berarti satu-
| satunya cara memperbaiki baris lama adalah mengarang isinya.
|
| YANG TIDAK IKUT DISIMPAN DI SINI: DAFTAR DOKUMENNYA.
|
| Rentangnya direkam, dokumen petty cash yang jatuh di dalamnya tidak --
| belum ada tabel penghubungnya, dan nominal yang tersimpan masih dihitung
| dari plafon dikurangi saldo, bukan dari dokumen-dokumen itu. Modal detail
| menyusun ulang daftarnya dari rentang ini setiap kali dibuka, dan menyebut
| dirinya hasil penyusunan ulang, bukan salinan beku.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('petty_cash_topups', 'basis_from')) {
            return;
        }

        Schema::table('petty_cash_topups', function (Blueprint $table): void {
            $table->date('basis_from')->nullable()->after('date');
            $table->date('basis_to')->nullable()->after('basis_from');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('petty_cash_topups', 'basis_from')) {
            return;
        }

        Schema::table('petty_cash_topups', function (Blueprint $table): void {
            $table->dropColumn(['basis_from', 'basis_to']);
        });
    }
};
