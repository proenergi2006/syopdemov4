<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Nama cabang untuk Accurate
|--------------------------------------------------------------------------
| journal-voucher/save.do menerima branchId ATAU branchName, keduanya
| opsional. Yang dipakai di sini branchName, sama seperti yang diketik
| orangnya di layar Accurate.
|
| Kenapa kolom tersendiri, padahal voucher ini sudah punya `branch`?
|
| `branch` adalah cabang di aplikasi ini -- penentu cakupan akses, isi
| nomor dokumen, dan dokumen sumber mana yang boleh dipilih. Nama cabang di
| Accurate tidak dijamin sama ejaannya, dan tidak ada tabel yang memetakan
| keduanya. Menurunkan satu dari yang lain berarti menebak, dan tebakan yang
| meleset membuat jurnalnya tercatat di cabang yang salah tanpa satu pun
| galat yang terlihat.
|
| Nullable: Accurate memperlakukannya sebagai opsional, dan voucher lama
| tidak punya nilainya.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_vouchers', function (Blueprint $table): void {
            if (!Schema::hasColumn('journal_vouchers', 'branch_name')) {
                $table->string('branch_name', 255)->nullable()->after('branch');
            }
        });
    }

    public function down(): void
    {
        Schema::table('journal_vouchers', function (Blueprint $table): void {
            if (Schema::hasColumn('journal_vouchers', 'branch_name')) {
                $table->dropColumn('branch_name');
            }
        });
    }
};
