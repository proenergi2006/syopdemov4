<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Journal Voucher (Jurnal Umum) -- modul General Ledger
|--------------------------------------------------------------------------
| Satu voucher jurnal mengangkat SATU dokumen sumber, dan untuk sekarang
| jenisnya baru satu: Top Up Petty Cash.
|
| Kenapa dokumen sumbernya menempel di kepala, bukan di tabel anak
| -------------------------------------------------------------------
| Other Payment punya tabel `other_payment_sources` karena satu voucher di
| sana boleh memegang belasan dokumen. Di sini aturannya satu voucher satu
| dokumen -- tabel anak dengan paling banyak satu baris hanya menambah satu
| join pada setiap kueri tanpa menyimpan apa pun yang belum ada di kepala.
|
| `document_type` tetap disimpan walau isinya baru satu nilai. Itu yang
| membuat jenis dokumen kedua kelak cukup menambah satu entri config, bukan
| membongkar tabelnya.
|
| Akun debit dan kredit boleh kosong untuk sekarang
| --------------------------------------------------
| Daftar akunnya akan datang dari Accurate Online, dan endpoint-nya belum
| ditentukan. Kolomnya sudah disiapkan sepasang (`_no` dan `_name`) mengikuti
| bentuk yang sudah dipakai `other_payment_items`, supaya begitu pemilih
| akunnya terpasang tidak ada perubahan skema yang perlu menyusul.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('journal_vouchers')) {
            Schema::create('journal_vouchers', function (Blueprint $table) {
                $table->id();

                $table->string('voucher_number', 100);
                $table->date('date');

                /*
                | Cabang disimpan sebagai teks berisi id, sama seperti
                | other_payments.branch dan petty_cash_topups.branch. Bukan
                | pilihan yang bagus, tetapi menyimpangkannya di satu modul
                | saja membuat kueri gabungan antar modul berhenti bekerja.
                */
                $table->string('branch', 50)->nullable();

                /*
                | Department TIDAK ditanyakan di layar -- top up sudah punya
                | satu, dan menanyakannya lagi hanya mengundang jawaban yang
                | berbeda dari dokumennya sendiri. Disalin dari dokumen
                | sumbernya saat disimpan.
                |
                | Disimpan, bukan dibaca lewat join setiap kali: penjaga
                | DocumentActionScope membaca kolom ini pada barisnya sendiri,
                | dan dokumen tanpa department_id ditolaknya untuk SETIAP akun
                | bercakupan OWN_DEPARTMENT maupun OWN_CABANG.
                */
                $table->unsignedBigInteger('department_id')->nullable();

                /* Dokumen sumber -- satu, dan jenisnya dari config. */
                $table->string('document_type', 30);
                $table->unsignedBigInteger('source_id');
                $table->string('source_number', 100)->nullable();
                $table->decimal('source_amount', 18, 2)->default(0);

                /* Akun jurnal. Kosong selama pemilih akun Accurate belum ada. */
                $table->string('debit_account_no', 50)->nullable();
                $table->string('debit_account_name', 255)->nullable();
                $table->string('credit_account_no', 50)->nullable();
                $table->string('credit_account_name', 255)->nullable();

                $table->decimal('total_amount', 18, 2)->default(0);
                $table->text('notes')->nullable();

                $table->string('status', 30)->default('DRAFT');

                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();

                $table->unsignedBigInteger('submitted_by')->nullable();
                $table->timestamp('submitted_at')->nullable();

                $table->unsignedBigInteger('final_approved_by')->nullable();
                $table->timestamp('final_approved_at')->nullable();

                $table->unsignedBigInteger('rejected_by')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->text('rejection_notes')->nullable();

                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->text('cancellation_notes')->nullable();

                /*
                | Jejak Accurate, disiapkan sejak awal dengan bentuk yang sama
                | seperti other_payments. Belum ada yang mengisinya.
                */
                $table->string('accurate_id', 100)->nullable();
                $table->string('accurate_number', 100)->nullable();
                $table->timestamp('accurate_sent_at')->nullable();
                $table->boolean('accurate_in_sync')->default(false);

                $table->integer('revision_count')->default(0);

                $table->timestamps();
                $table->softDeletes();

                $table->index('branch');
                $table->index('department_id');
                $table->index('date');
                $table->index('status');
                $table->index('created_by');
                $table->index(['document_type', 'source_id']);
            });
        }

        /*
        | Dua indeks unik PARSIAL, bukan unique biasa.
        |
        | Voucher yang sudah dihapus, ditolak, atau dibatalkan tidak akan
        | pernah hidup kembali -- menahan nomornya, dan menahan dokumen
        | sumbernya, hanya membuat keduanya tidak bisa dipakai lagi selamanya.
        | Syaratnya harus sama persis dengan aturan validasi di controller;
        | dua aturan yang berbeda sedikit saja menghasilkan keadaan yang
        | paling membingungkan -- layar meloloskan, basis data menolak.
        */
        $this->buatIndeksParsial(
            'journal_vouchers_voucher_number_unique',
            'journal_vouchers',
            '(voucher_number)',
        );

        $this->buatIndeksParsial(
            'journal_vouchers_source_unique',
            'journal_vouchers',
            '(document_type, source_id)',
        );

        if (! Schema::hasTable('journal_voucher_approvals')) {
            Schema::create('journal_voucher_approvals', function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger('journal_voucher_id');

                $table->unsignedBigInteger('approval_flow_id')->nullable();
                $table->unsignedBigInteger('approval_flow_step_id')->nullable();

                $table->integer('step_order');
                $table->string('label', 150)->nullable();

                $table->string('approver_type', 20);
                $table->unsignedBigInteger('approver_id');
                $table->string('approver_name_snapshot', 255)->nullable();

                $table->string('approval_mode', 20)->default('SINGLE');
                $table->string('status', 20)->default('WAITING');

                $table->string('signature_path', 255)->nullable();
                $table->timestamp('signed_at')->nullable();

                $table->timestamp('approved_at')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->text('notes')->nullable();

                $table->timestamps();

                $table->foreign('journal_voucher_id')
                    ->references('id')
                    ->on('journal_vouchers')
                    ->cascadeOnDelete();

                $table->index(['journal_voucher_id', 'step_order']);
                $table->index(['approver_type', 'approver_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_voucher_approvals');
        Schema::dropIfExists('journal_vouchers');
    }

    /**
     * Indeks unik parsial; dilewati bila namanya sudah ada.
     */
    private function buatIndeksParsial(string $nama, string $tabel, string $kolom): void
    {
        if (! Schema::hasTable($tabel)) {
            return;
        }

        $ada = DB::selectOne(
            'select 1 as ada from pg_indexes
              where schemaname = current_schema() and indexname = ?',
            [$nama],
        );

        if ($ada) {
            return;
        }

        DB::statement(sprintf(
            "CREATE UNIQUE INDEX %s ON %s %s
             WHERE deleted_at IS NULL AND status NOT IN ('REJECTED', 'CANCELLED')",
            $nama,
            $tabel,
            $kolom,
        ));
    }
};
