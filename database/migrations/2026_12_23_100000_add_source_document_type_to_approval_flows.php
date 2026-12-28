<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| KRITERIA BARU: JENIS DOKUMEN SUMBER
|--------------------------------------------------------------------------
|
| Dua modul merangkum dokumen lain: Other Payment (FPU, Claim, Petty Cash)
| dan Jurnal Umum (Top Up Petty Cash). Sampai sekarang seluruh voucher
| Other Payment jatuh ke alur yang sama, apa pun sumbernya -- padahal
| pencairan atas Petty Cash dan atas FPU/Claim melewati meja yang berbeda.
|
| Dua kolom, dan keduanya BERSIFAT MENAMBAH, bukan mengubah:
|
|   - approval_flows.source_document_type
|     NULL berarti "berlaku untuk semua jenis sumber". Seluruh alur yang ada
|     sekarang terisi NULL, jadi tidak satu pun kehilangan kecocokannya.
|     Polanya mengikuti approval_flows.all_transaction_categories, yang juga
|     ber-default "berlaku semua".
|
|   - permission_modules.approval_uses_source_type
|     Sakelar ketiga, bersebelahan dengan approval_uses_area_matrix dan
|     approval_uses_transaction_category. Default MATI: selama mati,
|     cariFlow() tidak menambahkan satu pun syarat baru ke kueri, sehingga
|     perilakunya identik dengan hari ini.
|
| Jadi yang mengubah alur bukan naiknya kode ini, melainkan admin yang
| menyalakan sakelarnya dari layar Pengaturan Approval Flow. Itu disengaja:
| alur persetujuan tidak boleh berubah diam-diam saat rilis.
|
| Kolomnya sengaja TIDAK diberi foreign key. Isinya kode jenis dokumen
| sumber milik modulnya sendiri (PETTY_CASH, FPU, CLAIM, PETTY_CASH_TOPUP),
| yang hidup di config modul masing-masing, bukan di sebuah tabel master.
*/
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('approval_flows', 'source_document_type')) {
            Schema::table('approval_flows', function (Blueprint $table) {
                $table
                    ->string('source_document_type', 50)
                    ->nullable()
                    ->after('document_type')
                    ->comment('Kode jenis dokumen sumber; NULL = berlaku semua');
            });

            /*
            | Dipakai cariFlow() pada setiap pengajuan, selalu berpasangan
            | dengan document_type. Indeks gabungan, bukan dua indeks
            | terpisah, karena keduanya tidak pernah ditanya sendiri-sendiri.
            */
            Schema::table('approval_flows', function (Blueprint $table) {
                $table->index(
                    ['document_type', 'source_document_type'],
                    'approval_flows_doctype_sourcetype_index',
                );
            });
        }

        if (!Schema::hasColumn('permission_modules', 'approval_uses_source_type')) {
            Schema::table('permission_modules', function (Blueprint $table) {
                $table
                    ->boolean('approval_uses_source_type')
                    ->default(false)
                    ->after('approval_uses_transaction_category')
                    ->comment('Alur dibedakan per jenis dokumen sumber');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('approval_flows', 'source_document_type')) {
            Schema::table('approval_flows', function (Blueprint $table) {
                $table->dropIndex('approval_flows_doctype_sourcetype_index');
                $table->dropColumn('source_document_type');
            });
        }

        if (Schema::hasColumn('permission_modules', 'approval_uses_source_type')) {
            Schema::table('permission_modules', function (Blueprint $table) {
                $table->dropColumn('approval_uses_source_type');
            });
        }
    }
};
