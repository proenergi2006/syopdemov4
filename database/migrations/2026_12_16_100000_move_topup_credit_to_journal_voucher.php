<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Saldo plafon tidak lagi diisi saat top up disetujui penuh
|--------------------------------------------------------------------------
| Sebelumnya: top up disetujui penuh -> saat itu juga satu baris TOPUP masuk
| buku mutasi dan saldo plafon kembali penuh.
|
| Sekarang: persetujuan top up berhenti pada "disetujui". Pengisian saldonya
| menunggu Jurnal Umum atas dokumen itu disetujui penuh. Alasannya akuntansi:
| kas kecil baru benar-benar terisi ketika jurnalnya terbit, bukan ketika
| pengajuannya disetujui.
|
| Yang dibawa migrasi ini
| -----------------------
| 1. credited_at / credited_by -- jam dan pelaku pengisian saldo. NULL berarti
|    saldonya belum pernah diisi dari dokumen ini. Kolom ini yang kelak
|    distempel saat Jurnal Umum disetujui penuh.
|
| 2. Isian surut: top up yang SUDAH terlanjur mengisi saldo (ada baris TOPUP
|    di petty_cash_ledgers yang menunjuk kepadanya) distempel memakai jam dan
|    pelaku baris mutasinya sendiri. Tanpa ini, dokumen lama akan terbaca
|    "belum diisi" lalu menahan top up berikutnya selamanya -- lihat nomor 3.
|
| 3. petty_cash_topups_running_unique diperluas.
|
|    Indeks itu menjaga SATU TOP UP BERJALAN PER PLAFON, karena dua sekaligus
|    berarti satu kekurangan yang sama dipulihkan dua kali. Selama ini
|    APPROVED boleh keluar dari penjagaan -- aman, sebab saat itu juga
|    saldonya sudah naik, jadi top up berikutnya akan dihitung nol dan
|    ditolak dengan sendirinya.
|
|    Begitu pengisiannya ditunda, pengaman itu hilang: dokumen APPROVED yang
|    jurnalnya belum terbit meninggalkan saldo apa adanya, jadi top up kedua
|    untuk plafon yang sama akan dihitung dengan kekurangan yang sama persis,
|    lalu keduanya mengisi saldo masing-masing sekali. Karena itu APPROVED
|    yang BELUM diisi ikut masuk ke dalam indeks; yang sudah diisi keluar
|    lagi, supaya plafonnya bisa di-top up lagi di periode berikutnya.
|
| Dibuat ulang, bukan ditambal: PostgreSQL tidak bisa mengubah klausa WHERE
| sebuah indeks parsial di tempat.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    private const NAMA_INDEKS = 'petty_cash_topups_running_unique';

    public function up(): void
    {
        Schema::table('petty_cash_topups', function (Blueprint $table): void {
            if (!Schema::hasColumn('petty_cash_topups', 'credited_at')) {
                $table->timestamp('credited_at')->nullable();
            }

            if (!Schema::hasColumn('petty_cash_topups', 'credited_by')) {
                $table->unsignedBigInteger('credited_by')->nullable();
            }
        });

        /*
        | Isian surut dari buku mutasinya sendiri.
        |
        | Sumbernya baris TOPUP yang menunjuk dokumen ini -- itulah bukti
        | saldonya memang sudah pernah diisi, lengkap dengan jam dan
        | pelakunya. Menstempel dengan now() akan mengarang jam yang tidak
        | pernah terjadi.
        */
        DB::statement(
            "UPDATE petty_cash_topups t
                SET credited_at = l.created_at,
                    credited_by = l.created_by
               FROM petty_cash_ledgers l
              WHERE l.reference_type = 'PETTY_CASH_TOPUP'
                AND l.entry_type = 'TOPUP'
                AND l.reference_id = t.id
                AND t.credited_at IS NULL"
        );

        $this->pasangIndeks(
            "deleted_at IS NULL
               AND (
                     status IN ('DRAFT', 'IN PROGRESS', 'NEED REVISION')
                     OR (status = 'APPROVED' AND credited_at IS NULL)
                   )"
        );
    }

    public function down(): void
    {
        /*
        | Indeksnya dikembalikan lebih dulu: predikat lamanya tidak menyebut
        | credited_at, jadi kolomnya baru boleh hilang sesudah itu.
        */
        $this->pasangIndeks(
            "deleted_at IS NULL
               AND status IN ('DRAFT', 'IN PROGRESS', 'NEED REVISION')"
        );

        Schema::table('petty_cash_topups', function (Blueprint $table): void {
            foreach (['credited_at', 'credited_by'] as $kolom) {
                if (Schema::hasColumn('petty_cash_topups', $kolom)) {
                    $table->dropColumn($kolom);
                }
            }
        });
    }

    private function pasangIndeks(string $predikat): void
    {
        DB::statement('DROP INDEX IF EXISTS ' . self::NAMA_INDEKS);

        DB::statement(
            'CREATE UNIQUE INDEX ' . self::NAMA_INDEKS . '
             ON petty_cash_topups (petty_cash_ceiling_id)
             WHERE ' . $predikat
        );
    }
};
