<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Bukti Jurnal Umum yang sudah terkirim ke Accurate
|--------------------------------------------------------------------------
| Satu baris = satu berkas yang sudah benar-benar diterima Accurate untuk
| satu voucher. Kembaran other_payment_attachment_uploads, dengan alasan
| yang sama persis.
|
| GUNANYA MENAHAN PENGIRIMAN ULANG. Menyimpan Jurnal Umum berarti mengirim
| ulang dokumennya ke Accurate -- dan orang memang menyimpan berkali-kali,
| memperbaiki akun atau mengganti catatannya. Tanpa catatan ini setiap simpan
| melampirkan ulang berkas yang sama sampai jatah lampiran per transaksi
| habis oleh salinan dari berkas yang itu-itu juga.
|
| Dicatat SESUDAH Accurate menjawab berhasil, bukan sebelum mengirim. Yang
| gagal harus tetap bisa dicoba lagi: menekan Simpan sekali lagi adalah cara
| menyelesaikannya.
|
| KUNCINYA BERTIGA: journal_voucher_id, document_type, attachment_id.
|
| document_type ikut meski untuk sekarang jenisnya baru satu. Begitu jenis
| dokumen sumber kedua ditambahkan ke config/journal_voucher.php, id lampiran
| akan datang dari tabel yang berbeda -- dan setiap tabel menomori dirinya
| sendiri mulai dari satu. Tanpa jenisnya, lampiran nomor 5 milik jenis A
| dianggap sama dengan lampiran nomor 5 milik jenis B, dan salah satunya
| diam-diam tidak pernah terkirim. Menambahkannya kelak berarti mengubah
| kunci unik pada tabel yang sudah berisi data.
|
| Tidak ada foreign key ke tabel lampirannya: relasinya polimorfis, dan
| lampiran yang dihapus di dokumen sumber tidak boleh menyeret catatan ini --
| berkasnya terlanjur ada di Accurate, dan catatan itulah satu-satunya bukti
| bahwa ia pernah dikirim dari sini.
|--------------------------------------------------------------------------
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_voucher_attachment_uploads', function (Blueprint $table) {
            $table->id();

            $table->foreignId('journal_voucher_id')
                ->constrained('journal_vouchers')
                ->cascadeOnDelete();

            $table->string('document_type', 30);
            $table->unsignedBigInteger('attachment_id');

            /* Id lampiran di Accurate, untuk menelusurinya kembali ke sana. */
            $table->string('accurate_id', 50)->nullable();

            /*
            | Nama berkasnya ikut disalin. Lampiran bisa dihapus di dokumen
            | sumber, dan tanpa salinan ini catatan yang tertinggal hanya
            | berupa deretan angka yang tidak bisa dibaca siapa pun.
            */
            $table->string('filename', 255)->nullable();

            $table->timestamp('uploaded_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['journal_voucher_id', 'document_type', 'attachment_id'],
                'journal_voucher_attachment_uploads_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_voucher_attachment_uploads');
    }
};
