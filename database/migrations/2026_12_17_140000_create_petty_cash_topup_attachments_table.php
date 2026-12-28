<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Lampiran Top Up Petty Cash
|--------------------------------------------------------------------------
| Bentuknya sengaja disalin dari petty_cash_attachments, bukan dirancang
| ulang: kedua modul bersaudara, lampirannya dibaca layar yang sama bentuknya,
| dan dua tabel bukti yang berbeda kolomnya memaksa dua jalur baca yang
| berbeda pula.
|
| Satu kolom yang TIDAK ikut: attachment_type. Di Petty Cash ia membedakan
| bukti pengajuan dari bukti serah terima tunai -- dua peristiwa yang memang
| ada di sana. Top Up tidak punya peristiwa kedua itu, jadi kolomnya akan
| selalu berisi satu nilai yang sama dan tidak pernah menjawab apa pun.
|
| Satu kolom yang DITAMBAHKAN: uploaded_by. Lampiran top up boleh disusulkan
| lewat Ubah, berkali-kali, oleh siapa pun yang berhak mengubah dokumennya --
| jadi "siapa yang menaruh bukti ini" bukan pertanyaan yang bisa dijawab dari
| created_by dokumennya.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('petty_cash_topup_attachments', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('petty_cash_topup_id');

            $table->string('filename');
            $table->string('original_filename')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('filepath');

            $table->unsignedBigInteger('uploaded_by')->nullable();

            $table->timestamps();

            $table->foreign('petty_cash_topup_id')
                ->references('id')
                ->on('petty_cash_topups')
                ->cascadeOnDelete();

            /*
            | Pengunggahnya TIDAK cascade: orang boleh dinonaktifkan atau
            | terhapus, dan buktinya tetap harus berdiri. nullOnDelete
            | menyisakan barisnya tanpa nama, bukan membuang berkasnya.
            */
            $table->foreign('uploaded_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->index('petty_cash_topup_id');
        });

        DB::statement("COMMENT ON COLUMN petty_cash_topup_attachments.filepath IS 'Jalur relatif di disk public. Berkasnya dibuang bersama barisnya saat dokumen dihapus'");
        DB::statement("COMMENT ON COLUMN petty_cash_topup_attachments.uploaded_by IS 'Siapa yang mengunggah lampiran ini, bukan siapa yang membuat dokumennya'");
    }

    public function down(): void
    {
        Schema::dropIfExists('petty_cash_topup_attachments');
    }
};
