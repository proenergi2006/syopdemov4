<?php

namespace App\Services\JournalVoucher;

use App\Models\JournalVoucher;
use App\Services\AccurateApiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| Mengirim Jurnal Umum ke Accurate sebagai Journal Voucher
|--------------------------------------------------------------------------
| Bentuknya sama persis: satu dokumen, dua baris jurnal -- satu didebit,
| satu dikredit, keduanya sebesar nilai dokumen sumbernya.
|
| DIKIRIM SEJAK DISIMPAN, TERMASUK SAAT MASIH DRAFT.
|
| Mengikuti Other Payment, dan alasannya sama: Accurate-lah yang memegang
| catatan sesungguhnya sejak awal. Approval di aplikasi ini tidak mengirim
| apa pun lagi.
|
| SIMPAN KEDUA MEMPERBARUI, BUKAN MEMBUAT LAGI.
|
| Accurate memakai endpoint yang sama untuk menyimpan dan mengubah; yang
| membedakan hanya ada tidaknya field `id`. Karena itu accurate_id yang sudah
| tersimpan selalu disertakan -- tanpa itu, tiap kali Simpan ditekan akan
| lahir satu dokumen baru di pembukuan.
|
|--------------------------------------------------------------------------
| PAYLOAD -- MENGIKUTI DOKUMENTASI journal-voucher/save.do
|--------------------------------------------------------------------------
| Yang WAJIB:
|
|   transDate                            tanggal, bergaya 31/03/2016
|   detailJournalVoucher[n].accountNo    nomor akun tiap baris
|   detailJournalVoucher[n].amount       nominal tiap baris
|   detailJournalVoucher[n].amountType   DEBIT atau CREDIT
|
| Yang OPSIONAL dan dipakai di sini:
|
|   id            ada berarti mengubah, tidak ada berarti baru
|   number        No. Bukti -- lihat catatan di bawah
|   branchName    nama cabang sebagaimana dikenal Accurate
|   description   keterangan dokumen
|
| Yang sengaja TIDAK dipakai: branchId (sudah diwakili branchName).
|
| NOMOR BUKTI DITENTUKAN DI SINI, BUKAN OLEH ACCURATE.
|
| Sama seperti Other Payment: `number` dikirim berisi nomor Jurnal Umum yang
| diketik orangnya, supaya satu dokumen tidak punya dua nomor berbeda di dua
| sistem. Akibatnya nomornya harus unik di Accurate juga, dan penolakan
| karena nomor kembar akan sampai ke layar sebagai peringatan -- itu memang
| yang diinginkan.
|
| TENTANG id BARIS JURNAL
|
| Dokumentasi yang ada di tangan hanya menyebut accountNo, amount, dan
| amountType untuk tiap baris; ia TIDAK menyebut apakah barisnya menerima
| `id` seperti pada other-payment. Di sini id-nya tetap dikirim bila kita
| memilikinya, dan dicatat bila Accurate mengembalikannya. Bila ternyata
| endpoint ini tidak mengenal keduanya, kolomnya tinggal kosong dan
| payloadnya tetap sah -- field yang tidak dikenal dibuang sebelum dikirim
| oleh buangYangKosong(). Yang BELUM bisa dipastikan tanpa mencoba ke
| Accurate sungguhan: apakah menyimpan ulang mengganti kedua barisnya atau
| menambahkan dua baris lagi. Periksa itu pada pengiriman pertama.
|--------------------------------------------------------------------------
*/
class JournalVoucherAccuratePostingService
{
    private const ENDPOINT = '/accurate/api/journal-voucher/save.do';

    private const ENDPOINT_HAPUS = '/accurate/api/journal-voucher/delete.do';

    /**
     * Menyimpan satu Jurnal Umum ke Accurate -- membuat baru atau memperbarui.
     *
     * Kegagalan dilempar sebagai pengecualian, tidak dikembalikan sebagai
     * false: pemanggilnya yang memutuskan apa yang disampaikan ke layar, dan
     * kegagalan yang terbaca sebagai "selesai" adalah yang paling mahal di
     * sini -- jurnalnya tercatat di satu sistem saja.
     *
     * @throws RuntimeException
     */
    public function kirim(JournalVoucher $voucher): bool
    {
        $this->pastikanLayakDikirim($voucher);

        $perbarui = (bool) $voucher->accurate_id;

        $jawaban = app(AccurateApiService::class)->post(
            rtrim((string) config('services.accurate.base_url'), '/') . self::ENDPOINT,
            $this->buatPayload($voucher),
        );

        /*
        | Accurate tidak selalu gagal lewat HTTP error. Ia menjawab 200 dengan
        | s:false ketika muatannya ditolak -- akun tidak ditemukan, cabang
        | tidak dikenal, periode sudah ditutup. Tanpa pemeriksaan ini,
        | dokumennya tercatat "terkirim" padahal tidak ada apa pun di sana.
        */
        if (!($jawaban['s'] ?? false)) {
            Log::error('[JOURNAL VOUCHER] Ditolak Accurate', [
                'journal_voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'memperbarui' => $perbarui,
                'jawaban' => $jawaban['d'] ?? $jawaban,
            ]);

            throw new RuntimeException($this->pesanPenolakan($jawaban));
        }

        $hasil = $jawaban['r'] ?? [];

        $id = $hasil['id'] ?? $voucher->accurate_id;

        if (!$id) {
            /*
            | Berhasil tetapi tanpa id adalah keadaan yang tidak boleh
            | didiamkan: dokumennya mungkin benar-benar terbentuk di sana,
            | sementara kita kehilangan satu-satunya cara menemukannya lagi.
            */
            Log::error('[JOURNAL VOUCHER] Accurate menjawab berhasil tanpa id', [
                'journal_voucher_id' => $voucher->id,
                'jawaban' => $jawaban,
            ]);

            throw new RuntimeException(__('journal_voucher_messages.accurate_no_id'));
        }

        /*
        | Kegagalan MENCATAT berbeda dari kegagalan MENGIRIM, dan bedanya
        | besar: di titik ini dokumennya sudah benar-benar ada di Accurate.
        | Yang perlu diketahui orangnya adalah bahwa dokumennya SUDAH masuk
        | sana dan pencatatannya yang tertinggal, bukan sebaliknya.
        */
        try {
            DB::transaction(function () use ($voucher, $id, $hasil): void {
                $voucher->forceFill([
                    'accurate_id' => (string) $id,
                    'accurate_number' => $hasil['number'] ?? $voucher->accurate_number,
                    'accurate_sent_at' => now(),

                    /*
                    | Satu-satunya tempat kolom ini menjadi true. Setiap
                    | penyimpanan berikutnya menandainya false lagi sampai
                    | pengirimannya berhasil.
                    */
                    'accurate_in_sync' => true,
                ])->save();

                $this->catatIdBaris($voucher, $hasil);
            });
        } catch (\Throwable $e) {
            Log::critical('[JOURNAL VOUCHER] Tersimpan di Accurate tetapi gagal dicatat', [
                'journal_voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'accurate_id' => $id,
                'message' => $e->getMessage(),
            ]);

            throw new RuntimeException(
                __('journal_voucher_messages.accurate_sent_not_recorded', ['id' => $id]),
            );
        }

        Log::info('[JOURNAL VOUCHER] Tersimpan di Accurate', [
            'journal_voucher_id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'accurate_id' => $id,
            'memperbarui' => $perbarui,
        ]);

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Menghapus dokumennya di Accurate
    |--------------------------------------------------------------------------
    | Dijalankan LEBIH DULU, sebelum penghapusan lokal commit, dan kegagalannya
    | harus membatalkan penghapusan itu.
    |
    | Urutannya kebalikan dari menyimpan, dan itu disengaja. Saat menyimpan,
    | yang lebih berbahaya adalah dokumen yatim di Accurate, jadi lokal dulu.
    | Saat menghapus justru sebaliknya: kalau lokal dihapus duluan lalu
    | Accurate menolak, kita kehilangan accurate_id -- satu-satunya cara
    | menemukan dokumen itu lagi.
    |
    | @throws RuntimeException
    |--------------------------------------------------------------------------
    */
    public function hapus(JournalVoucher $voucher): bool
    {
        if (!$voucher->accurate_id) {
            return true;
        }

        $jawaban = app(AccurateApiService::class)->delete(
            rtrim((string) config('services.accurate.base_url'), '/') . self::ENDPOINT_HAPUS,
            ['id' => $voucher->accurate_id],
        );

        if (!($jawaban['s'] ?? false)) {
            Log::error('[JOURNAL VOUCHER] Penghapusan ditolak Accurate', [
                'journal_voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'accurate_id' => $voucher->accurate_id,
                'jawaban' => $jawaban['d'] ?? $jawaban,
            ]);

            throw new RuntimeException($this->pesanPenolakan($jawaban));
        }

        Log::info('[JOURNAL VOUCHER] Terhapus di Accurate', [
            'journal_voucher_id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'accurate_id' => $voucher->accurate_id,
        ]);

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Syarat yang harus dipenuhi sebelum dikirim
    |--------------------------------------------------------------------------
    | Diperiksa di sini, bukan hanya di pemanggilnya. Layanan ini kelak dipakai
    | dari beberapa tempat -- menyimpan, mengubah, mungkin perintah artisan
    | untuk mengirim ulang yang gagal -- dan syarat yang hanya dijaga satu
    | pemanggil adalah syarat yang cepat atau lambat terlewati.
    |
    | TIDAK ADA SYARAT STATUS. Draft pun masuk Accurate.
    |--------------------------------------------------------------------------
    */
    private function pastikanLayakDikirim(JournalVoucher $voucher): void
    {
        foreach (['debit_account_no' => 'accurate_no_debit', 'credit_account_no' => 'accurate_no_credit'] as $kolom => $pesan) {
            if (trim((string) $voucher->{$kolom}) === '') {
                throw new RuntimeException(__('journal_voucher_messages.' . $pesan));
            }
        }

        /*
        | Jurnal bernilai nol tidak memindahkan apa pun, dan Accurate
        | menolaknya. Ditahan di sini supaya penolakannya terbaca sebagai
        | kalimat, bukan sebagai keluhan dari sana.
        */
        if ((float) $voucher->total_amount <= 0) {
            throw new RuntimeException(__('journal_voucher_messages.accurate_no_amount'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buatPayload(JournalVoucher $voucher): array
    {
        $nilai = (float) $voucher->total_amount;

        $muatan = [
            /*
            | Accurate memakai tanggal bergaya Indonesia pada API-nya, sama
            | seperti X-Api-Timestamp yang dirangkai AccurateApiService.
            */
            'transDate' => optional($voucher->date)->format('d/m/Y'),

            /*
            | No. Bukti di Accurate = nomor Jurnal Umum yang diketik orangnya.
            | Lihat catatan di kepala kelas.
            */
            'number' => $voucher->voucher_number ?: null,

            'branchName' => $voucher->branch_name ?: null,

            /*
            | Keterangan yang terbaca dari sisi Accurate. Isinya nomor dokumen
            | sumbernya lalu catatan yang diketik orangnya -- lihat
            | keterangan().
            */
            'description' => $this->keterangan($voucher),

            /*
            | PERSIS DUA BARIS, dan nilainya sama besar. Keseimbangan itu
            | bukan kebetulan yang dijaga di layar: nilainya satu angka yang
            | sama dipakai dua kali, jadi tidak ada jalan bagi keduanya untuk
            | berbeda.
            |
            | departmentName di Accurate adalah cost/profit center, dan di
            | sini SENGAJA diisi nama cabang dokumennya -- nilai yang sama
            | persis dengan branchName di kepala, dibaca dari kolom yang sama
            | pula. Ia bukan department pada dokumen kita; department itu
            | tidak pernah dikirim ke Accurate.
            |
            | Satu kolom, dua tempat: kalau suatu hari cost center-nya harus
            | berbeda dari cabang, yang perlu ditambah adalah kolomnya, bukan
            | tebakan di sini.
            */
            'detailJournalVoucher' => [
                [
                    'accountNo' => $voucher->debit_account_no,
                    'amount' => $nilai,
                    'amountType' => 'DEBIT',
                    'departmentName' => $voucher->branch_name ?: null,
                    'id' => $voucher->accurate_debit_detail_id ?: null,
                ],
                [
                    'accountNo' => $voucher->credit_account_no,
                    'amount' => $nilai,
                    'amountType' => 'CREDIT',
                    'departmentName' => $voucher->branch_name ?: null,
                    'id' => $voucher->accurate_credit_detail_id ?: null,
                ],
            ],
        ];

        /*
        | id hanya disertakan bila dokumennya SUDAH ada di Accurate. Ada-nya
        | field inilah yang membedakan "simpan baru" dari "ubah".
        */
        if ($voucher->accurate_id) {
            $muatan['id'] = $voucher->accurate_id;
        }

        /*
        | Field kosong dibuang, tidak dikirim sebagai null. Accurate
        | memperlakukan field yang hadir-tetapi-null berbeda dari field yang
        | memang tidak disebut, dan yang kedua itulah maksud kita untuk isian
        | yang opsional.
        */
        return $this->buangYangKosong($muatan);
    }

    /*
    |--------------------------------------------------------------------------
    | Mencatat id baris jurnal dari jawaban Accurate
    |--------------------------------------------------------------------------
    | Urutan yang dikirim selalu DEBIT lalu KREDIT, dan pencocokannya memakai
    | urutan itu -- tetapi HANYA bila yang dikembalikan memang dua baris.
    | Jumlah yang berbeda berarti anggapan itu tidak berlaku, dan memaksakan
    | pencocokan akan memasangkan id ke baris yang salah; kesalahan itu baru
    | muncul pada simpan berikutnya, sebagai nominal yang berpindah sisi
    | tanpa ada yang mengubahnya.
    |
    | Bila endpoint ini memang tidak mengembalikan rinciannya, tidak ada yang
    | dicatat dan tidak ada yang rusak -- lihat catatan di kepala kelas.
    |
    | @param  array<string, mixed>  $hasil
    |--------------------------------------------------------------------------
    */
    private function catatIdBaris(JournalVoucher $voucher, array $hasil): void
    {
        $baris = $hasil['detailJournalVoucher'] ?? null;

        if (!is_array($baris) || count($baris) !== 2) {
            if (is_array($baris)) {
                Log::warning('[JOURNAL VOUCHER] Jumlah baris dari Accurate bukan dua, id baris tidak dicatat', [
                    'journal_voucher_id' => $voucher->id,
                    'dikembalikan' => count($baris),
                ]);
            }

            return;
        }

        $debit = $baris[0]['id'] ?? null;
        $kredit = $baris[1]['id'] ?? null;

        if (!$debit && !$kredit) {
            return;
        }

        $voucher->forceFill([
            'accurate_debit_detail_id' => $debit ? (string) $debit : $voucher->accurate_debit_detail_id,
            'accurate_credit_detail_id' => $kredit ? (string) $kredit : $voucher->accurate_credit_detail_id,
        ])->save();
    }

    /*
    |--------------------------------------------------------------------------
    | Keterangan dokumen -- dipisah baris, bukan dirangkai dengan tanda
    |--------------------------------------------------------------------------
    | Pemisahnya ganti baris sungguhan ("\n"), BUKAN <br>. Kolom keterangan di
    | Accurate adalah teks biasa, bukan HTML: <br> yang dikirim ke sana muncul
    | di layar sebagai tulisan "<br>". Ini sudah pernah dicoba di Other
    | Payment, jadi jangan diulang.
    |--------------------------------------------------------------------------
    */
    private function keterangan(JournalVoucher $voucher): string
    {
        $bagian = array_filter([
            /*
            | Nomor dokumen sumbernya saja, tanpa awalan apa pun -- jenisnya
            | sudah terbaca dari nomornya sendiri. Nomor vouchernya tidak
            | diulang: ia sudah menjadi No. Bukti dokumen ini di sana.
            */
            trim((string) $voucher->source_number) ?: null,

            /* Lalu catatan yang diketik orangnya, apa adanya. */
            trim((string) $voucher->notes) ?: null,
        ]);

        return mb_substr(implode("\n", $bagian), 0, 255);
    }

    /**
     * @param  array<string, mixed>  $muatan
     * @return array<string, mixed>
     */
    private function buangYangKosong(array $muatan): array
    {
        foreach ($muatan as $kunci => $nilai) {
            if (is_array($nilai)) {
                $muatan[$kunci] = array_map(
                    fn ($baris) => is_array($baris)
                        ? array_filter($baris, fn ($v): bool => $v !== null && $v !== '')
                        : $baris,
                    $nilai,
                );

                continue;
            }

            if ($nilai === null || $nilai === '') {
                unset($muatan[$kunci]);
            }
        }

        return $muatan;
    }

    /**
     * Keluhan Accurate dirangkai menjadi satu kalimat yang bisa dibaca.
     *
     * Bentuk 'd' pada jawabannya tidak tetap: kadang daftar kalimat, kadang
     * satu kalimat, kadang objek. Ketiganya ditangani supaya yang sampai ke
     * layar tidak pernah berupa potongan JSON.
     *
     * @param  array<string, mixed>  $jawaban
     */
    private function pesanPenolakan(array $jawaban): string
    {
        $d = $jawaban['d'] ?? null;

        if (is_string($d) && trim($d) !== '') {
            return __('journal_voucher_messages.accurate_rejected', ['reason' => $d]);
        }

        if (is_array($d)) {
            $kalimat = collect($d)
                ->flatten()
                ->filter(fn ($v): bool => is_string($v) && trim($v) !== '')
                ->implode('; ');

            if (trim($kalimat) !== '') {
                return __('journal_voucher_messages.accurate_rejected', ['reason' => $kalimat]);
            }
        }

        return __('journal_voucher_messages.accurate_failed');
    }
}
