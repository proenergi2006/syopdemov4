<?php

namespace App\Support;

use App\Models\OtherPayment;
use App\Models\OtherPaymentSource;
use App\Support\DocumentChainGuard;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Uang tidak keluar sebelum vouchernya terbit
|--------------------------------------------------------------------------
| FPU dicairkan, Claim dibayarkan, dan uang Petty Cash diterima pemohonnya
| HANYA bila sudah ada Other Payment yang mengangkat dokumennya.
|
| Sebabnya bukan tata tertib belaka. Other Payment-lah dokumen pencairannya: ia yang
| ditandatangani, yang dicatat ke Accurate, dan yang menjadi dasar bank
| mengeluarkan uang. Menandai FPU "dicairkan" lebih dulu membalik urutannya
| -- dan karena dokumen yang sudah DISBURSED/PAID keluar dari daftar yang
| layak diangkat, pintunya ikut tertutup: vouchernya tidak akan pernah bisa
| dibuat, sementara di pembukuan uangnya sudah dinyatakan keluar.
|
| Itu bukan dugaan. Persis itu yang terjadi saat FPU/HO/IT/26/XI/003 ditandai
| cair delapan detik setelah diterima, lalu tidak bisa lagi diangkat Other Payment.
|
| PETTY CASH IKUT SEJAK 22 DESEMBER 2026, dan di sana urutannya lebih tegas
| lagi: pemegang kas kecil cabang baru mengeluarkan uang tunai setelah PIC
| menerbitkan vouchernya, jadi tombol "Terima Uang" yang hidup lebih dulu
| mengundang pemohon menyatakan menerima uang yang belum ada di tangannya.
|
|--------------------------------------------------------------------------
| YANG DIANGGAP "SUDAH ADA VOUCHERNYA"
|--------------------------------------------------------------------------
| Satu baris hidup di other_payment_sources -- released_at masih kosong --
| DAN vouchernya berstatus APPROVED.
|
| Nisan released_at diisi ketika vouchernya dihapus, ditolak, atau
| dibatalkan. Ketiganya berarti voucher itu tidak jadi mencairkan apa pun,
| jadi dokumennya kembali telanjang: pencairannya ditahan lagi, dan dokumen
| sumbernya bebas diangkat voucher baru. Begitulah "harus bikin ulang"
| bekerja -- tidak ada keadaan yang perlu dibereskan tangan.
|
| SYARAT APPROVED DITAMBAHKAN 22 DESEMBER 2026. Sebelumnya voucher berstatus
| draft pun dianggap cukup, dan itu membuka pintunya terlalu awal: draft
| masih bisa disunting, dihapus, bahkan ditolak di tengah jalan, sementara
| uang tunainya sudah dinyatakan diterima pemohon. Yang menandatangani
| pengeluaran uang adalah persetujuan terakhir voucher, bukan penyimpanan
| pertamanya.
|
| Statusnya dibaca lewat relasi, dan relasi itu menghormati soft delete --
| voucher yang terhapus tidak terhitung walau nisannya entah bagaimana
| belum sempat terisi.
|
|--------------------------------------------------------------------------
| DUA SAKELAR, BUKAN SATU
|--------------------------------------------------------------------------
| FPU/Claim dan Petty Cash dijaga kueri yang sama persis, tetapi dinyalakan
| terpisah -- dan itu bukan kelebihan sakelar.
|
| Sakelar FPU/Claim bawaannya MATI karena ia menahan seluruh pencairan
| perusahaan sementara Finance belum tentu memakai Other Payment sehari-hari;
| menyalakannya adalah keputusan peluncuran, bukan keputusan rancangan.
| Penahan Petty Cash bawaannya HIDUP karena ia justru aturan yang diminta:
| uang tunai cabang memang tidak keluar sebelum vouchernya terbit.
|
| Satu sakelar untuk keduanya berarti aturan yang diminta ikut padam demi
| peluncuran yang belum selesai, atau sebaliknya -- peluncuran yang belum
| selesai ikut terpaksa menyala.
|--------------------------------------------------------------------------
*/
class OtherPaymentDisbursementGuard
{
    /**
     * Alasan pencairan harus ditahan -- null berarti boleh jalan.
     *
     * @param  string  $documentType  kode jenis dokumen di config('other_payment'), mis. FPU
     * @param  string  $pesan         kunci terjemahan yang dipakai modul pemanggil
     * @param  string  $sakelar       kunci config yang menyalakan penahan ini
     */
    public static function blocking(
        string $documentType,
        int $sourceId,
        string $pesan,
        string $sakelar = 'other_payment.require_voucher_before_disbursement',
    ): ?string {
        /*
        | Penjaganya bisa dimatikan lewat config.
        |
        | Bukan keragu-raguan: aturan ini menahan SELURUH pencairan di
        | perusahaan, dan bila Other Payment belum dipakai Finance, menyalakannya
        | berarti menghentikan pembayaran sampai ada yang menerbitkan
        | voucher. Tombol matinya harus ada di tempat yang bisa dicapai
        | tanpa menunggu rilis kode.
        */
        if (!config($sakelar, true)) {
            return null;
        }

        return self::hasLiveVoucher($documentType, $sourceId) ? null : __($pesan);
    }

    /*
    |--------------------------------------------------------------------------
    | Apakah dokumen ini sudah dipegang satu voucher yang hidup
    |--------------------------------------------------------------------------
    | Dipisah dari blocking() supaya pertanyaan yang sama bisa diajukan TANPA
    | sakelar dan TANPA pesan -- yang dibutuhkan pembentuk bendera tombol dan
    | penghitung badge, bukan jawaban "boleh atau tidak" melainkan kenyataan
    | "sudah ada vouchernya atau belum".
    |
    | Satu rumah untuk syaratnya: kalau kelak diperketat menjadi "harus sudah
    | disetujui penuh", penahan dan tombolnya berubah bersamaan. Dua salinan
    | akan berpisah jalan, dan yang terlihat pengguna adalah tombol yang ada
    | tetapi menolak saat ditekan.
    |--------------------------------------------------------------------------
    */
    public static function hasLiveVoucher(string $documentType, int $sourceId): bool
    {
        return OtherPaymentSource::query()
            ->where('document_type', $documentType)
            ->where('source_id', $sourceId)
            ->whereNull('released_at')
            ->whereHas(
                'other_payment',
                fn ($q) => $q->where('status', OtherPayment::STATUS_APPROVED),
            )
            ->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | Syarat yang sama, berbentuk subkueri
    |--------------------------------------------------------------------------
    | Dibutuhkan tempat-tempat yang menyaring BANYAK baris sekaligus --
    | saringan antrean di daftar dan penghitung badge di sidebar -- dan yang
    | karena itu tidak bisa memanggil hasLiveVoucher() satu per satu.
    |
    | Ada di sini, bukan ditulis ulang di sana, justru karena ketiganya harus
    | berubah bersamaan. Sebelum hari ini syaratnya memang disalin tiga kali,
    | dan memperketatnya menjadi APPROVED berarti tiga suntingan yang salah
    | satunya cukup terlewat untuk menghasilkan keadaan yang paling
    | membingungkan: angka badge yang menghitung dokumen yang tombolnya tidak
    | ada, atau saringan yang menampilkan baris yang tidak bisa dikerjakan.
    |
    | Mengembalikan subkueri, bukan daftar id: jumlah barisnya tidak boleh
    | ikut menentukan panjang SQL-nya, sebab sidebar dimuat di setiap halaman.
    |--------------------------------------------------------------------------
    */
    public static function liveVoucherSourceIds(string $documentType): Builder
    {
        return DB::table('other_payment_sources as ops')
            ->select('ops.source_id')
            ->join('other_payments as op', 'op.id', '=', 'ops.other_payment_id')
            ->where('ops.document_type', $documentType)
            ->whereNull('ops.released_at')
            ->whereNull('op.deleted_at')
            ->where('op.status', OtherPayment::STATUS_APPROVED);
    }

    /*
    |--------------------------------------------------------------------------
    | Voucher yang memegang dokumen ini, APA PUN statusnya
    |--------------------------------------------------------------------------
    | Pertanyaan yang berbeda dari hasLiveVoucher(), dan bedanya penting.
    |
    | hasLiveVoucher() menjawab "uangnya sudah boleh keluar?" -- dan untuk itu
    | vouchernya harus sudah DISETUJUI PENUH. Yang ini menjawab "ada dokumen
    | yang berdiri di atas dokumen ini?", yang dipakai DocumentChainGuard untuk
    | menentukan boleh tidaknya dokumen bawah dibatalkan. Di situ draft pun
    | sudah cukup: ia memegang dokumen ini lewat indeks unik parsial, dan
    | selama ia ada tidak ada voucher lain yang bisa mengangkat dokumen yang
    | sama.
    |
    | Mengembalikan kueri Eloquent, bukan jawaban, supaya DocumentChainGuard
    | yang menyaring statusnya -- aturan mana yang "mati" tinggal di satu
    | rumah, bukan ikut tersalin ke sini.
    |
    | released_at TETAP disaring di sini: nisan itu urusan tabel ini, dan ia
    | adalah penanda yang paling cepat. Dua lapis memang: nisannya dan status
    | vouchernya. Keduanya hari ini selalu sepakat -- penghapusan, penolakan,
    | dan pembatalan sama-sama mengisi nisannya -- tetapi kalau kelak ada
    | jalur baru yang lupa mengisinya, statusnya tetap menahan dengan benar.
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Pertanyaan yang sama untuk BANYAK dokumen sekaligus
    |--------------------------------------------------------------------------
    | vouchersHolding() menjawabnya untuk satu dokumen. Daftar yang menampilkan
    | 100 baris tidak bisa memanggilnya 100 kali, dan itu bukan soal kerapian:
    | satu kueri per baris pada daftar yang dimuat di setiap pergantian halaman
    | adalah beban yang tumbuh seiring data, bukan seiring kode.
    |
    | Aturan "mati"-nya dibaca dari DocumentChainGuard, bukan ditulis ulang di
    | sini. Kalau kelak ada status mati ketiga, penahan dan bendera tombolnya
    | berubah bersamaan -- dua salinan akan berpisah jalan, dan yang terlihat
    | pengguna adalah tombol yang ada tetapi menolak saat ditekan.
    |
    | Mengembalikan subkueri, bukan daftar id: panjang SQL-nya tidak boleh ikut
    | ditentukan jumlah barisnya.
    |--------------------------------------------------------------------------
    */
    public static function holdingSourceIds(string $documentType): Builder
    {
        return DB::table('other_payment_sources as ops')
            ->select('ops.source_id')
            ->join('other_payments as op', 'op.id', '=', 'ops.other_payment_id')
            ->where('ops.document_type', $documentType)
            ->whereNull('ops.released_at')
            ->whereNull('op.deleted_at')
            ->whereRaw(
                'UPPER(TRIM(op.status)) NOT IN (?, ?)',
                DocumentChainGuard::DEAD_STATUSES,
            );
    }

    public static function vouchersHolding(string $documentType, int $sourceId): EloquentBuilder
    {
        return OtherPayment::query()
            ->whereHas(
                'sources',
                fn ($q) => $q
                    ->where('document_type', $documentType)
                    ->where('source_id', $sourceId)
                    ->whereNull('released_at'),
            );
    }
}
