<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Top Up Petty Cash ikut bisa dikembalikan untuk direvisi
|--------------------------------------------------------------------------
| Satu kolom saja. Riwayat revisinya sudah punya tabelnya sendiri --
| fund_request_revisions, bertautan morph -- jadi tidak ada tabel baru di
| sini; top up tinggal ikut sebagai document_type, seperti petty cash pada
| 2 Desember 2026.
|
| KENAPA PENCACAHNYA DI DOKUMEN, BUKAN DIHITUNG DARI RIWAYATNYA.
|
| Alasannya sama persis dengan yang ditulis di migrasi petty_cashes:
| pembacanya adalah penahan batas revisi, dan penahan itu berjalan di dalam
| transaksi yang sudah mengunci baris dokumennya. Menghitung dari tabel lain
| di situ berarti dua pengembalian yang tiba bersamaan sama-sama membaca
| cacah lama, dan batas tiga kali lolos menjadi empat.
|
| Namanya WAJIB revision_count: HasRevisions membacanya lewat nama itu, dan
| menamainya lain di sini berarti menulis ulang seluruh trait-nya untuk satu
| modul.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('petty_cash_topups', 'revision_count')) {
            return;
        }

        Schema::table('petty_cash_topups', function (Blueprint $table): void {
            $table->unsignedInteger('revision_count')
                ->default(0)
                ->after('status');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('petty_cash_topups', 'revision_count')) {
            return;
        }

        Schema::table('petty_cash_topups', function (Blueprint $table): void {
            $table->dropColumn('revision_count');
        });
    }
};
