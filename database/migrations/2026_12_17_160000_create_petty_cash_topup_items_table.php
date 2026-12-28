<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dokumen petty cash yang menjadi dasar sebuah top up.
 *
 * Sampai 17 Desember 2026 sebuah top up hanya menyimpan RENTANG tanggalnya;
 * dokumen petty cash di dalamnya tidak pernah dicatat, melainkan disusun
 * ulang dari rentang itu setiap kali layar membukanya. Akibatnya satu
 * dokumen petty cash bisa muncul lagi sebagai dasar top up berikutnya --
 * uang yang sama diganti dua kali, tanpa satu pun layar yang memberi tahu.
 *
 * Tabel ini yang menguncinya. Bentuknya disalin dari other_payment_sources,
 * beserta cara melepasnya: baris tidak pernah dihapus, hanya diberi nisan
 * released_at. Yang menegakkan aturannya indeks parsial di bawah, bukan
 * kode -- dua permintaan yang tiba pada detik yang sama tidak bisa
 * dipisahkan oleh pemeriksaan di PHP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('petty_cash_topup_items', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('petty_cash_topup_id');
            $table->unsignedBigInteger('petty_cash_id');

            /*
            | Salinan, bukan bacaan lewat relasi.
            |
            | Nominal dan jam terima petty cash-nya direkam apa adanya pada
            | saat ia ditarik. Dokumen sumbernya masih bisa berubah sesudah
            | itu; yang pernah diajukan harus tetap terbaca seperti saat ia
            | diajukan.
            */
            $table->decimal('amount', 18, 2)->default(0);
            $table->timestamp('received_at')->nullable();

            /*
            | Nisan pelepasan.
            |
            | Terisi ketika top up-nya ditolak, dibatalkan, atau dihapus --
            | sejak itu dokumen petty cash-nya bebas ditarik top up lain.
            | Barisnya sendiri tetap berdiri supaya detail top up yang sudah
            | mati masih bisa menyebut dokumen apa saja yang pernah ia
            | tanggung.
            */
            $table->timestamp('released_at')->nullable();

            $table->timestamps();

            $table->foreign('petty_cash_topup_id')
                ->references('id')->on('petty_cash_topups')
                ->cascadeOnDelete();

            $table->foreign('petty_cash_id')
                ->references('id')->on('petty_cashes')
                ->cascadeOnDelete();

            $table->index('petty_cash_topup_id');
            $table->index('petty_cash_id');
        });

        /*
        | Satu dokumen petty cash hanya boleh dipegang SATU top up hidup.
        |
        | Syaratnya released_at, bukan status top up-nya: status berubah di
        | banyak tempat, sementara nisan ini ditulis di satu tempat saja.
        */
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX petty_cash_topup_items_document_active_unique
            ON petty_cash_topup_items (petty_cash_id)
            WHERE released_at IS NULL
        SQL);

        /*
        | Mengisi mundur top up yang sudah berdiri.
        |
        | Tanpa ini, dokumen petty cash yang sudah ditanggung top up lama
        | tetap ditawarkan sebagai dasar top up berikutnya -- tabel barunya
        | kosong, jadi tidak ada yang menguncinya. Kriterianya disalin dari
        | PettyCashTopupController::dokumenDasar(): cabang yang sama, status
        | RECEIVED, dan received_at di dalam rentang dasarnya.
        |
        | Hanya top up yang masih HIDUP yang mengunci. Yang ditolak atau
        | dibatalkan memang sudah melepaskan dokumennya, dan detailnya tetap
        | bisa disusun ulang dari rentangnya seperti sebelumnya.
        |
        | DISTINCT ON menjaga indeks di atas: kalau dua top up hidup
        | kebetulan menanggung dokumen yang sama, yang tertua yang memegang.
        | Keadaan itu seharusnya tidak ada -- petty_cash_topups_running_unique
        | sudah membatasi satu top up hidup per plafon -- tetapi migrasi yang
        | gagal di tengah jalan lebih mahal daripada satu baris SQL ini.
        */
        DB::statement(<<<'SQL'
            INSERT INTO petty_cash_topup_items
                (petty_cash_topup_id, petty_cash_id, amount, received_at, created_at, updated_at)
            SELECT DISTINCT ON (pc.id)
                tu.id, pc.id, COALESCE(pc.total_amount, 0), pc.received_at, NOW(), NOW()
            FROM petty_cash_topups tu
            JOIN petty_cashes pc
                ON pc.branch = tu.branch
                AND pc.deleted_at IS NULL
                AND pc.status = 'RECEIVED'
                AND pc.received_at IS NOT NULL
                AND pc.received_at >= tu.basis_from::date
                AND pc.received_at < (tu.basis_to::date + INTERVAL '1 day')
            WHERE tu.deleted_at IS NULL
              AND tu.basis_from IS NOT NULL
              AND tu.basis_to IS NOT NULL
              AND tu.status IN ('DRAFT', 'IN PROGRESS', 'NEED REVISION', 'APPROVED')
            ORDER BY pc.id, tu.id
        SQL);

        DB::statement("COMMENT ON TABLE petty_cash_topup_items IS "
            . "'Dokumen petty cash yang menjadi dasar sebuah top up; released_at melepasnya kembali.'");
        DB::statement("COMMENT ON COLUMN petty_cash_topup_items.released_at IS "
            . "'Terisi saat top up ditolak, dibatalkan, atau dihapus. NULL berarti dokumennya masih terpakai.'");
    }

    public function down(): void
    {
        Schema::dropIfExists('petty_cash_topup_items');
    }
};
