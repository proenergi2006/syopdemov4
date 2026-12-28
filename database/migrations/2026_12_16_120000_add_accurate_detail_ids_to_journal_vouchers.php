<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| id baris jurnal di Accurate
|--------------------------------------------------------------------------
| journal-voucher/save.do memakai endpoint yang sama untuk membuat dan
| mengubah; yang membedakan hanya ada tidaknya field `id`. Pola yang sama
| berlaku pada barisnya: baris yang menyertakan id-nya diperbarui, yang
| tidak menyertakan dibuat baru.
|
| Tanpa kedua kolom ini, menyimpan ulang satu voucher akan meninggalkan
| baris jurnal berlipat di pembukuan -- dan jurnal yang barisnya berlipat
| tidak lagi seimbang.
|
| Satu voucher PERSIS dua baris: satu debit, satu kredit. Karena itu dua
| kolom, bukan tabel rincian tersendiri seperti Other Payment yang barisnya
| memang bisa berapa saja.
|
| Nullable, dan tetap null sampai Accurate mengembalikan id barisnya. Kalau
| ternyata endpoint ini tidak pernah mengembalikannya, kolomnya tinggal
| kosong dan tidak ada yang rusak -- lihat catatan di
| JournalVoucherAccuratePostingService::catatIdBaris().
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    private const KOLOM = [
        'accurate_debit_detail_id',
        'accurate_credit_detail_id',
    ];

    public function up(): void
    {
        Schema::table('journal_vouchers', function (Blueprint $table): void {
            foreach (self::KOLOM as $kolom) {
                if (!Schema::hasColumn('journal_vouchers', $kolom)) {
                    $table->string($kolom, 50)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('journal_vouchers', function (Blueprint $table): void {
            foreach (self::KOLOM as $kolom) {
                if (Schema::hasColumn('journal_vouchers', $kolom)) {
                    $table->dropColumn($kolom);
                }
            }
        });
    }
};
