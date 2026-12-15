<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| BDV berganti nama menjadi Other Payment
|--------------------------------------------------------------------------
| Hanya penggantian NAMA. Tidak ada kolom yang lahir atau mati, tidak ada
| baris yang pindah tabel, dan tidak ada alur yang berubah.
|
| Kenapa berkas migrasi lama TIDAK ikut diganti namanya
| ------------------------------------------------------
| Nama berkas migrasi tercatat apa adanya di tabel `migrations`. Mengganti
| nama berkasnya membuat Laravel menganggapnya migrasi baru lalu
| menjalankannya ulang -- dan `create_bdv_sources_table` yang jalan dua kali
| berakhir dengan "relation already exists". Jadi migrasi lama dibiarkan
| sebagai catatan sejarah: ia tetap membuat tabel bernama lama, lalu berkas
| inilah yang mengganti namanya. Dengan begitu `migrate` (bertahap) dan
| `migrate:fresh` (dari nol) sama-sama berakhir di keadaan yang sama.
|
| Kenapa nama indeks dicari dari katalog, bukan dihafal
| ------------------------------------------------------
| PostgreSQL TIDAK ikut mengganti nama indeks, constraint, dan sequence saat
| tabelnya di-rename -- semuanya tetap memakai nama lama. Menyebutkannya satu
| per satu di sini berarti berkas ini gagal di environment mana pun yang
| indeksnya sedikit berbeda. Maka namanya dibaca dari katalog PostgreSQL saat
| migrasi berjalan, lalu yang memuat "bdv"/"bank_disbursement_vouchers" saja
| yang diganti. Yang tidak ada, tidak disentuh; tidak ada yang bisa gagal.
|
| Semua langkah berpenjaga (hasTable/hasColumn/cek katalog), jadi menjalankan
| ulang berkas ini tidak menimbulkan galat.
*/
return new class extends Migration
{
    /**
     * Nama tabel lama => baru.
     */
    private const TABEL = [
        'bank_disbursement_vouchers' => 'other_payments',
        'bdv_approvals' => 'other_payment_approvals',
        'bdv_items' => 'other_payment_items',
        'bdv_sources' => 'other_payment_sources',
        'bdv_attachment_uploads' => 'other_payment_attachment_uploads',
    ];

    /**
     * [tabel setelah di-rename, kolom lama, kolom baru].
     */
    private const KOLOM = [
        ['other_payments', 'bdv_number', 'other_payment_number'],
        ['other_payment_approvals', 'bdv_id', 'other_payment_id'],
        ['other_payment_items', 'bdv_id', 'other_payment_id'],
        ['other_payment_items', 'bdv_source_id', 'other_payment_source_id'],
        ['other_payment_sources', 'bdv_id', 'other_payment_id'],
        ['other_payment_attachment_uploads', 'bdv_id', 'other_payment_id'],
    ];

    public function up(): void
    {
        $this->gantiTabel(self::TABEL);
        $this->gantiKolom(self::KOLOM);
        $this->gantiNamaKatalog([
            'bank_disbursement_vouchers' => 'other_payments',
            'bdv_' => 'other_payment_',
        ], array_values(self::TABEL));
        $this->gantiData();
    }

    public function down(): void
    {
        $this->pulihkanData();
        $this->gantiKolom(array_map(
            static fn (array $satu): array => [$satu[0], $satu[2], $satu[1]],
            self::KOLOM,
        ));
        $this->gantiTabel(array_flip(self::TABEL));
        $this->gantiNamaKatalog([
            'other_payments' => 'bank_disbursement_vouchers',
            'other_payment_' => 'bdv_',
        ], array_keys(self::TABEL));
    }

    /*
    |----------------------------------------------------------------------
    | Tabel
    |----------------------------------------------------------------------
    */
    private function gantiTabel(array $peta): void
    {
        foreach ($peta as $lama => $baru) {
            if (Schema::hasTable($lama) && ! Schema::hasTable($baru)) {
                Schema::rename($lama, $baru);
            }
        }
    }

    /*
    |----------------------------------------------------------------------
    | Kolom
    |----------------------------------------------------------------------
    | Sengaja memakai SQL mentah, bukan renameColumn(): renameColumn pada
    | Laravel 9 menuntut paket doctrine/dbal terpasang, dan pada PostgreSQL ia
    | sempat membuang default/komentar kolom. ALTER ... RENAME COLUMN tidak
    | menyentuh apa pun selain namanya.
    */
    private function gantiKolom(array $daftar): void
    {
        foreach ($daftar as [$tabel, $lama, $baru]) {
            if (! Schema::hasTable($tabel)) {
                continue;
            }

            if (Schema::hasColumn($tabel, $lama) && ! Schema::hasColumn($tabel, $baru)) {
                DB::statement(sprintf(
                    'ALTER TABLE %s RENAME COLUMN %s TO %s',
                    $this->kutip($tabel),
                    $this->kutip($lama),
                    $this->kutip($baru),
                ));
            }
        }
    }

    /*
    |----------------------------------------------------------------------
    | Constraint, indeks, dan sequence
    |----------------------------------------------------------------------
    | Urutannya penting: constraint lebih dulu, karena mengganti nama sebuah
    | constraint ikut mengganti nama indeks yang menopangnya. Kalau indeksnya
    | diganti duluan, nama constraint-nya tertinggal dan pasangannya pecah.
    */
    private function gantiNamaKatalog(array $peta, array $tabel): void
    {
        $this->gantiConstraint($peta, $tabel);
        $this->gantiIndex($peta, $tabel);
        $this->gantiSequence($peta);
    }

    private function gantiConstraint(array $peta, array $tabel): void
    {
        foreach ($tabel as $satu) {
            if (! Schema::hasTable($satu)) {
                continue;
            }

            $baris = DB::select(
                'select c.conname
                   from pg_constraint c
                   join pg_class t on t.oid = c.conrelid
                   join pg_namespace n on n.oid = t.relnamespace
                  where n.nspname = current_schema()
                    and t.relname = ?',
                [$satu],
            );

            foreach ($baris as $satuConstraint) {
                $baru = $this->namaBaru($satuConstraint->conname, $peta);

                if ($baru === null) {
                    continue;
                }

                DB::statement(sprintf(
                    'ALTER TABLE %s RENAME CONSTRAINT %s TO %s',
                    $this->kutip($satu),
                    $this->kutip($satuConstraint->conname),
                    $this->kutip($baru),
                ));
            }
        }
    }

    private function gantiIndex(array $peta, array $tabel): void
    {
        foreach ($tabel as $satu) {
            if (! Schema::hasTable($satu)) {
                continue;
            }

            $baris = DB::select(
                'select indexname from pg_indexes
                  where schemaname = current_schema() and tablename = ?',
                [$satu],
            );

            foreach ($baris as $satuIndex) {
                $baru = $this->namaBaru($satuIndex->indexname, $peta);

                if ($baru === null) {
                    continue;
                }

                DB::statement(sprintf(
                    'ALTER INDEX %s RENAME TO %s',
                    $this->kutip($satuIndex->indexname),
                    $this->kutip($baru),
                ));
            }
        }
    }

    private function gantiSequence(array $peta): void
    {
        $baris = DB::select(
            "select sequencename from pg_sequences where schemaname = current_schema()",
        );

        foreach ($baris as $satu) {
            $baru = $this->namaBaru($satu->sequencename, $peta);

            if ($baru === null) {
                continue;
            }

            DB::statement(sprintf(
                'ALTER SEQUENCE %s RENAME TO %s',
                $this->kutip($satu->sequencename),
                $this->kutip($baru),
            ));
        }
    }

    /**
     * Mengembalikan nama baru, atau null bila tidak perlu/tidak boleh diganti.
     *
     * Batas 63 karakter adalah batas keras identifier PostgreSQL; melewatinya
     * membuat namanya terpotong diam-diam sehingga bisa bentrok. Nama yang
     * melewati batas itu dibiarkan apa adanya -- nama indeks tidak dibaca kode
     * mana pun, jadi membiarkannya jauh lebih baik daripada menggagalkan
     * migrasi karenanya.
     */
    private function namaBaru(string $nama, array $peta): ?string
    {
        $baru = $nama;

        foreach ($peta as $cari => $ganti) {
            $baru = str_replace($cari, $ganti, $baru);
        }

        if ($baru === $nama || strlen($baru) > 63) {
            return null;
        }

        /* Nama tujuan sudah dipakai orang lain: lebih baik tidak disentuh. */
        $bentrok = DB::selectOne(
            'select 1 as ada from pg_class c
               join pg_namespace n on n.oid = c.relnamespace
              where n.nspname = current_schema() and c.relname = ?',
            [$baru],
        );

        return $bentrok ? null : $baru;
    }

    private function kutip(string $nama): string
    {
        return '"'.str_replace('"', '""', $nama).'"';
    }

    /*
    |----------------------------------------------------------------------
    | Baris data yang menyimpan kata "bdv"
    |----------------------------------------------------------------------
    | Tanpa langkah ini kodenya sudah berganti nama tetapi datanya belum, dan
    | akibatnya tidak kelihatan sebagai galat: menu hilang dari sidebar, izin
    | tidak dikenali, approval flow BDV tidak lagi ketemu, dan lonceng
    | notifikasi berhenti menyegarkan daftarnya.
    */
    private function gantiData(): void
    {
        DB::table('permission_modules')
            ->where('code', 'bdv')
            ->update([
                'code' => 'other_payment',
                'name' => 'Other Payment',
                'route_prefix' => '/cash_bank/other_payment',
                'approval_document_type' => 'OTHER_PAYMENT',
                'approval_document_label' => 'Other Payment',
            ]);

        DB::statement(
            "update permissions set
                module = 'other_payment',
                code = replace(code, 'bdv.', 'other_payment.'),
                name = replace(name, 'BDV', 'Other Payment'),
                description = replace(replace(coalesce(description, ''),
                    'Bank Disbursement Voucher', 'Other Payment'), 'BDV', 'Other Payment')
             where module = 'bdv'"
        );

        DB::table('menus')
            ->where('path', '/cash_bank/bdv')
            ->update([
                'name' => 'Other Payment',
                'path' => '/cash_bank/other_payment',
                'route_name' => 'other_payment',
            ]);

        DB::statement(
            "update approval_flows set document_type = 'OTHER_PAYMENT'
              where upper(trim(document_type)) = 'BDV'"
        );

        /*
        | Notifikasi lama ikut dibetulkan supaya tetap bisa diklik: url-nya
        | menunjuk halaman yang sudah pindah, dan kunci terjemahannya menunjuk
        | blok lang yang sudah berganti nama.
        */
        DB::statement(
            "update notifications set
                module = 'other_payment',
                type = replace(type, 'bdv', 'other_payment'),
                reference_type = replace(coalesce(reference_type, ''),
                    'BankDisbursementVoucher', 'OtherPayment'),
                url = replace(coalesce(url, ''), '/cash_bank/bdv', '/cash_bank/other_payment'),
                title = replace(title, 'BDV', 'Other Payment'),
                title_key = replace(coalesce(title_key, ''), '.bdv.', '.other_payment.'),
                message_key = replace(coalesce(message_key, ''), '.bdv.', '.other_payment.'),
                title_params = nullif(replace(coalesce(title_params::text, ''),
                    'bdv_number', 'other_payment_number'), '')::json,
                message_params = nullif(replace(coalesce(message_params::text, ''),
                    'bdv_number', 'other_payment_number'), '')::json
             where module = 'bdv'"
        );

        DB::statement(
            "update approval_flows set
                name = replace(name, 'BDV', 'Other Payment'),
                description = replace(coalesce(description, ''), 'BDV', 'Other Payment')
              where name ilike '%bdv%' or description ilike '%bdv%'"
        );

        /*
        | Riwayat revisi menyimpan nama kelas model dan potret dokumen apa
        | adanya. Tanpa ikut diganti, riwayat BDV lama tidak lagi ketemu oleh
        | kode yang sekarang mencari OtherPayment::class, dan potret lamanya
        | akan terbaca sebagai kolom yang sudah hilang.
        |
        | Hanya NAMA KUNCI di dalam JSON-nya yang diganti -- nilainya tidak.
        | Nomor dokumen seperti "BDV123" adalah ketikan orangnya dan tetap
        | berlaku; menggantinya berarti mengubah nomor dokumen yang sudah
        | terbit.
        */
        DB::statement(<<<'SQL'
            update fund_request_revisions set
                document_type = 'App\Models\OtherPayment',
                snapshot_before = replace(replace(replace(coalesce(snapshot_before::text, ''),
                    '"bdv_source_id"', '"other_payment_source_id"'),
                    '"bdv_number"', '"other_payment_number"'),
                    '"bdv_id"', '"other_payment_id"')::json,
                snapshot_after = nullif(replace(replace(replace(coalesce(snapshot_after::text, ''),
                    '"bdv_source_id"', '"other_payment_source_id"'),
                    '"bdv_number"', '"other_payment_number"'),
                    '"bdv_id"', '"other_payment_id"'), '')::json
             where document_type = 'App\Models\BankDisbursementVoucher'
            SQL
        );
    }

    private function pulihkanData(): void
    {
        DB::table('permission_modules')
            ->where('code', 'other_payment')
            ->update([
                'code' => 'bdv',
                'name' => 'Bank Disbursement Voucher',
                'route_prefix' => '/cash_bank/bdv',
                'approval_document_type' => 'BDV',
                'approval_document_label' => 'Bank Disbursement Voucher',
            ]);

        DB::statement(
            "update permissions set
                module = 'bdv',
                code = replace(code, 'other_payment.', 'bdv.'),
                name = replace(name, 'Other Payment', 'BDV'),
                description = replace(coalesce(description, ''), 'Other Payment', 'BDV')
             where module = 'other_payment'"
        );

        DB::table('menus')
            ->where('path', '/cash_bank/other_payment')
            ->update([
                'name' => 'BDV',
                'path' => '/cash_bank/bdv',
                'route_name' => 'bdv',
            ]);

        DB::statement(
            "update approval_flows set document_type = 'BDV'
              where upper(trim(document_type)) = 'OTHER_PAYMENT'"
        );

        DB::statement(
            "update notifications set
                module = 'bdv',
                type = replace(type, 'other_payment', 'bdv'),
                reference_type = replace(coalesce(reference_type, ''),
                    'OtherPayment', 'BankDisbursementVoucher'),
                url = replace(coalesce(url, ''), '/cash_bank/other_payment', '/cash_bank/bdv'),
                title = replace(title, 'Other Payment', 'BDV'),
                title_key = replace(coalesce(title_key, ''), '.other_payment.', '.bdv.'),
                message_key = replace(coalesce(message_key, ''), '.other_payment.', '.bdv.'),
                title_params = nullif(replace(coalesce(title_params::text, ''),
                    'other_payment_number', 'bdv_number'), '')::json,
                message_params = nullif(replace(coalesce(message_params::text, ''),
                    'other_payment_number', 'bdv_number'), '')::json
             where module = 'other_payment'"
        );

        DB::statement(
            "update approval_flows set
                name = replace(name, 'Other Payment', 'BDV'),
                description = replace(coalesce(description, ''), 'Other Payment', 'BDV')
              where name ilike '%other payment%' or description ilike '%other payment%'"
        );

        DB::statement(<<<'SQL'
            update fund_request_revisions set
                document_type = 'App\Models\BankDisbursementVoucher',
                snapshot_before = replace(replace(replace(coalesce(snapshot_before::text, ''),
                    '"other_payment_source_id"', '"bdv_source_id"'),
                    '"other_payment_number"', '"bdv_number"'),
                    '"other_payment_id"', '"bdv_id"')::json,
                snapshot_after = nullif(replace(replace(replace(coalesce(snapshot_after::text, ''),
                    '"other_payment_source_id"', '"bdv_source_id"'),
                    '"other_payment_number"', '"bdv_number"'),
                    '"other_payment_id"', '"bdv_id"'), '')::json
             where document_type = 'App\Models\OtherPayment'
            SQL
        );
    }
};
