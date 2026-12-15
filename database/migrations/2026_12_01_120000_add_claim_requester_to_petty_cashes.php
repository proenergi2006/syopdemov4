<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Petty Cash: pemohon claim-nya disimpan tersendiri
|--------------------------------------------------------------------------
| Satu formulir petty cash kini WAJIB memuat claim satu pemohon saja. Dengan
| aturan itu, "pemohon claim formulir ini" menjadi satu kenyataan tunggal --
| dan kenyataan tunggal lebih baik disimpan daripada dihitung ulang setiap
| kali dibutuhkan.
|
| Dua sebab, dan keduanya bukan soal kecepatan:
|
|   1. created_by TIDAK LAGI menjawabnya. Sejak PIC boleh mewakilkan, pembuat
|      dokumen bisa ADH sementara uangnya milik Budi. Daftar yang menampilkan
|      created_by di kolom "Pemohon" akan menuliskan nama ADH pada seluruh
|      dokumen yang diwakilkan -- keliru, dan kelirunya tidak terlihat.
|
|   2. Diturunkan dari claim-nya, jawabannya HILANG saat formulirnya batal:
|      pembatalan melepas seluruh pasangan claim, dan dokumen batal itu justru
|      yang paling sering ditanyakan "ini tadi punya siapa".
|
| Boleh null: dokumen tanpa claim aktif -- yang batal, yang ditolak -- memang
| tidak punya jawabannya, dan mengarang jawaban lebih buruk daripada kosong.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('petty_cashes', 'claim_requester_id')) {
            return;
        }

        Schema::table('petty_cashes', function (Blueprint $table): void {
            $table->unsignedBigInteger('claim_requester_id')
                ->nullable()
                ->after('created_by');

            $table->index('claim_requester_id');
        });

        /*
        | Dokumen yang sudah ada diisi dari claim aktifnya.
        |
        | Sebelum aturan "satu pemohon" berlaku, sebuah dokumen bisa saja
        | memuat claim beberapa orang. Yang diambil pemohon claim PERTAMANYA
        | -- bukan tebakan yang bagus, tetapi lebih baik daripada kosong, dan
        | hanya berlaku bagi dokumen yang terlanjur dibuat sebelum aturannya
        | ada. Dokumen baru dijaga di PettyCashService::syncClaims().
        */
        DB::statement(<<<'SQL'
            UPDATE petty_cashes pc
            SET claim_requester_id = (
                SELECT c.created_by
                FROM petty_cash_claims pcc
                JOIN claims c ON c.id = pcc.claim_id
                WHERE pcc.petty_cash_id = pc.id
                  AND pcc.released_at IS NULL
                ORDER BY pcc.id
                LIMIT 1
            )
            WHERE pc.claim_requester_id IS NULL
        SQL);
    }

    public function down(): void
    {
        if (!Schema::hasColumn('petty_cashes', 'claim_requester_id')) {
            return;
        }

        Schema::table('petty_cashes', function (Blueprint $table): void {
            $table->dropIndex(['claim_requester_id']);
            $table->dropColumn('claim_requester_id');
        });
    }
};
