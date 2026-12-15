<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| "Butuh Revisi" ikut menahan top up kedua
|--------------------------------------------------------------------------
| petty_cash_topups_running_unique menjaga satu hal: SATU TOP UP BERJALAN PER
| PLAFON. Dua sekaligus berarti plafon dipulihkan dua kali dari satu
| kekurangan yang sama -- uang lebih yang tidak akan ketahuan dari saldo,
| karena saldonya memang naik seperti yang diharapkan.
|
| Indeks itu dibuat sebelum ada status "NEED REVISION", jadi ia hanya
| menyebut DRAFT dan IN PROGRESS. Dibiarkan begitu, dokumen yang baru saja
| dikembalikan approver akan KELUAR dari penjagaan: pemegang kas kecil bisa
| membuat top up kedua untuk plafon yang sama, lalu mengajukan ulang yang
| pertama. Keduanya sah, keduanya menambah saldo.
|
| Dokumen yang sedang direvisi jelas belum selesai nasibnya -- ia justru
| sedang menunggu dikerjakan -- jadi tempatnya memang di dalam indeks ini.
|
| Dibuat ulang, bukan ditambal: PostgreSQL tidak bisa mengubah klausa WHERE
| sebuah indeks parsial di tempat.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    private const NAMA = 'petty_cash_topups_running_unique';

    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS ' . self::NAMA);

        DB::statement(
            'CREATE UNIQUE INDEX ' . self::NAMA . '
             ON petty_cash_topups (petty_cash_ceiling_id)
             WHERE deleted_at IS NULL
               AND status IN (\'DRAFT\', \'IN PROGRESS\', \'NEED REVISION\')'
        );
    }

    public function down(): void
    {
        /*
        | Kembali ke dua status. Dokumen yang sedang berstatus NEED REVISION
        | saat ini akan lepas dari penjagaan -- itu memang keadaan sebelum
        | migrasi ini, dan turun versi berarti kembali ke sana.
        */
        DB::statement('DROP INDEX IF EXISTS ' . self::NAMA);

        DB::statement(
            'CREATE UNIQUE INDEX ' . self::NAMA . '
             ON petty_cash_topups (petty_cash_ceiling_id)
             WHERE deleted_at IS NULL
               AND status IN (\'DRAFT\', \'IN PROGRESS\')'
        );
    }
};
