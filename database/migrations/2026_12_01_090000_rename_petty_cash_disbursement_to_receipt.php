<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Petty Cash: pencairan diganti penerimaan uang
|--------------------------------------------------------------------------
| Yang mengakhiri formulir petty cash bukan lagi pencairan oleh pemegang kas
| kecil, melainkan PEMOHONNYA SENDIRI yang menyatakan uangnya sudah ia terima.
| Dialah yang membuat dokumennya, atas claim-claim miliknya sendiri, dan
| karenanya dialah yang bertanggung jawab atas uangnya.
|
| Tiga kolomnya berganti nama, bukan ditambah di samping yang lama:
|
|   disbursed_by        -> received_by
|   disbursed_at        -> received_at
|   disbursement_notes  -> receipt_notes
|
| Dibiarkan hidup berdampingan, kolom lama akan selamanya kosong dan siapa
| pun yang membaca tabel ini nanti harus menebak mana yang berlaku. Yang
| dicatat memang berubah artinya: bukan "siapa yang mengeluarkan uang"
| melainkan "siapa yang menerimanya".
|
| Status DISBURSED ikut berganti menjadi RECEIVED dengan alasan yang sama.
| Barisnya nihil saat migration ini ditulis -- modulnya belum dipakai -- tapi
| UPDATE-nya tetap ada: migration yang benar hanya pada basis data yang
| kosong bukan migration, melainkan kebetulan.
|
| renameColumn() Laravel 9 menuntut doctrine/dbal; ALTER TABLE RENAME COLUMN
| sudah ada di Postgres sejak lama dan tidak menyentuh datanya sama sekali,
| jadi dipakai langsung.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    /**
     * @var array<string, string>  nama lama => nama baru
     */
    private array $kolom = [
        'disbursed_by' => 'received_by',
        'disbursed_at' => 'received_at',
        'disbursement_notes' => 'receipt_notes',
    ];

    public function up(): void
    {
        foreach ($this->kolom as $lama => $baru) {
            $this->ganti($lama, $baru);
        }

        DB::table('petty_cashes')
            ->where('status', 'DISBURSED')
            ->update(['status' => 'RECEIVED']);
    }

    public function down(): void
    {
        DB::table('petty_cashes')
            ->where('status', 'RECEIVED')
            ->update(['status' => 'DISBURSED']);

        foreach ($this->kolom as $lama => $baru) {
            $this->ganti($baru, $lama);
        }
    }

    /**
     * Mengganti nama satu kolom, dan diam bila sudah berganti.
     *
     * Aman dijalankan berulang: migration yang gagal di tengah -- karena
     * sambungan terputus, misalnya -- bisa dijalankan ulang tanpa harus
     * dibetulkan tangan lebih dulu.
     */
    private function ganti(string $dari, string $ke): void
    {
        if (!Schema::hasColumn('petty_cashes', $dari)) {
            return;
        }

        if (Schema::hasColumn('petty_cashes', $ke)) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE petty_cashes RENAME COLUMN %s TO %s',
            $dari,
            $ke,
        ));
    }
};
