<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Petty Cash ikut bisa dikembalikan untuk direvisi
|--------------------------------------------------------------------------
| Satu kolom saja yang perlu ditambahkan. Riwayat revisinya sendiri sudah
| punya tabelnya -- fund_request_revisions, bertautan morph -- jadi tidak ada
| tabel baru di sini; petty cash tinggal ikut sebagai document_type.
|
| KENAPA PENCACAHNYA DI DOKUMEN, BUKAN DIHITUNG DARI RIWAYATNYA.
|
| revision_count bisa saja diturunkan dengan COUNT atas fund_request_revisions
| setiap kali dibutuhkan. Tidak dilakukan karena yang membacanya adalah
| penahan batas revisi, dan penahan itu berjalan di dalam transaksi yang
| sudah mengunci baris dokumennya. Menghitung dari tabel lain di situ berarti
| dua pengembalian yang tiba bersamaan sama-sama membaca cacah lama, dan
| batas tiga kali lolos menjadi empat.
|
| Nilai bawaannya 0, dan dokumen lama ikut terisi 0 -- memang belum pernah
| ada yang dikembalikan sebelum hari ini.
|
| Mengikuti FPU, Claim, Realisasi, dan Perdin yang kolomnya bernama sama;
| HasRevisions membacanya lewat nama itu, jadi menamainya lain di sini berarti
| menulis ulang seluruh trait-nya untuk satu modul.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('petty_cashes', 'revision_count')) {
            return;
        }

        Schema::table('petty_cashes', function (Blueprint $table): void {
            $table->unsignedInteger('revision_count')
                ->default(0)
                ->after('status');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('petty_cashes', 'revision_count')) {
            return;
        }

        Schema::table('petty_cashes', function (Blueprint $table): void {
            $table->dropColumn('revision_count');
        });
    }
};
