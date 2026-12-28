<?php

namespace App\Services\JournalVoucher;

use App\Models\JournalVoucher;
use App\Models\JournalVoucherAttachmentUpload;
use App\Services\AccurateApiService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Mengunggah bukti Jurnal Umum ke Accurate
|--------------------------------------------------------------------------
| Endpoint attachment/attach.do, dengan transactionType dari
| config('journal_voucher.attachment.transaction_type') -- 'JV' -- dan
| transactionId berisi id dokumen Jurnal Umum di Accurate. Berkasnya dikirim
| sebagai Base64 di dalam body JSON, BUKAN multipart upload.
|
| Yang diunggah adalah lampiran DOKUMEN SUMBERNYA: berkas yang diunggah
| orang pada Top Up Petty Cash. Satu tempat yang memutuskannya,
| JournalVoucherSourceRegistry::lampiran().
|
| Kembaran OtherPaymentAttachmentUploadService, dan sengaja sedekat mungkin
| dengannya. Satu beda yang mendasar: Jurnal Umum memegang SATU dokumen
| sumber, bukan himpunan -- jadi tidak ada perulangan atas tabel sumber.
|
|--------------------------------------------------------------------------
| TIDAK PERNAH MENGGAGALKAN PENYIMPANAN
|--------------------------------------------------------------------------
| Dipanggil SESUDAH dokumennya diterima Accurate. Di titik itu jurnalnya
| sudah tercatat di pembukuan, dan melempar pengecualian karena sebuah
| berkas gagal terkirim akan menampilkan "gagal" untuk sesuatu yang
| sebenarnya berhasil -- lalu orangnya menekan Simpan lagi, dan lagi.
|
| Karena itu seluruh kegagalan dikembalikan sebagai LAPORAN, bukan
| dilemparkan. Pemanggilnya yang memutuskan bagaimana menyampaikannya.
|
|--------------------------------------------------------------------------
| MENGIRIM ULANG DITAHAN
|--------------------------------------------------------------------------
| Menyimpan Jurnal Umum berarti mengirim ulang dokumennya ke Accurate, dan
| orang memang menyimpan berkali-kali. Tanpa catatan
| journal_voucher_attachment_uploads, setiap simpan melampirkan ulang berkas
| yang sama sampai jatah lampiran per transaksi habis oleh salinan dari
| berkas yang itu-itu juga.
|
| Sebaliknya, yang GAGAL tidak dicatat -- menekan Simpan sekali lagi adalah
| cara menyelesaikannya.
|
|--------------------------------------------------------------------------
| BATASNYA DIPERIKSA LEBIH DULU, BUKAN DISERAHKAN KE ACCURATE
|--------------------------------------------------------------------------
| Berkas 20 MB yang dikirim hanya untuk ditolak menghabiskan waktu orang
| yang menunggu DAN satu jatah permintaan per detik, sementara alasan
| penolakannya sudah bisa diketahui tanpa mengirim apa pun.
|
| Yang disaring tetap dilaporkan dengan sebabnya, bukan didiamkan. Bukti
| yang hilang tanpa keterangan adalah bukti yang baru ketahuan hilang saat
| diperiksa auditor.
|--------------------------------------------------------------------------
*/
class JournalVoucherAttachmentUploadService
{
    private const ENDPOINT = '/accurate/api/attachment/attach.do';

    private const ENDPOINT_HAPUS = '/accurate/api/attachment/delete.do';

    public function __construct(private JournalVoucherSourceRegistry $registry)
    {
    }

    /*
    |--------------------------------------------------------------------------
    | Menyelaraskan bukti voucher ini dengan yang ada di Accurate
    |--------------------------------------------------------------------------
    | Dua arah, dan dihitung sebagai SELISIH -- bukan "hapus semuanya lalu
    | unggah ulang".
    |
    |   yang harus ada  = lampiran dokumen sumber yang SEKARANG terpasang
    |   yang tercatat   = isi journal_voucher_attachment_uploads
    |
    |   dihapus  = tercatat - harus ada
    |   diunggah = harus ada - tercatat
    |
    | Kenapa bukan hapus-semua-lalu-unggah-ulang, walau hasil akhirnya sama:
    | penghapusan di Accurate TIDAK BISA DITARIK KEMBALI dari sini. Kalau
    | penghapusannya berhasil lalu unggah ulangnya gagal -- jaringan putus,
    | jatah permintaan per detik habis, satu berkas melampaui batas -- bukti
    | yang tadinya sudah sah ada di sana menjadi hilang, dan pemicunya cuma
    | mengganti catatan satu baris.
    |
    | Satu aturan ini sekaligus menangani dua keadaan: dokumen sumbernya
    | diganti dengan top up lain, dan buktinya diunggah ulang di dokumen
    | asalnya (barisnya baru, id-nya berganti).
    |
    | URUTANNYA: hapus dulu, baru unggah. Yang dihapus memang sudah tidak
    | boleh ada di sana, jadi tidak ada yang hilang bila langkah berikutnya
    | gagal -- sementara mendahulukan unggahan bisa menabrak batas jumlah
    | lampiran oleh berkas yang justru sedang menunggu dibuang.
    |
    | @return array{terkirim: int, sudah_ada: int, dihapus: int, gagal: array<int, array{nama: string, alasan: string}>, gagal_hapus: array<int, array{nama: string, alasan: string}>}
    |--------------------------------------------------------------------------
    */
    public function selaraskan(JournalVoucher $voucher): array
    {
        $laporan = [
            'terkirim' => 0,
            'sudah_ada' => 0,
            'dihapus' => 0,

            /* Gagal DIUNGGAH -- buktinya belum sampai Accurate. */
            'gagal' => [],

            /*
            | Gagal DIHAPUS -- kebalikannya: buktinya masih di sana padahal
            | sudah tidak lagi milik voucher ini. Dipisahkan karena kalimat
            | yang menyampaikannya pun berlawanan, dan menggabungkan keduanya
            | menghasilkan kabar yang menyesatkan.
            */
            'gagal_hapus' => [],
        ];

        if (!$voucher->accurate_id) {
            /*
            | Tidak ada tempat untuk melampirkannya. Bukan kegagalan: voucher
            | yang belum sampai Accurate memang belum punya dokumen di sana,
            | dan pemanggilnya sudah melaporkan hal itu sendiri.
            */
            return $laporan;
        }

        $seharusnya = $this->berkasVoucher($voucher);

        $kunciSeharusnya = collect($seharusnya)
            ->map(fn (array $b): string => $b['document_type'] . ':' . $b['attachment_id'])
            ->flip();

        $this->buangYangTertinggal($voucher, $kunciSeharusnya->all(), $laporan);

        /* Dibaca ULANG: baris yang barusan dihapus tidak boleh ikut terhitung. */
        $sudah = JournalVoucherAttachmentUpload::where('journal_voucher_id', $voucher->id)
            ->get()
            ->keyBy(fn (JournalVoucherAttachmentUpload $u): string => $u->document_type . ':' . $u->attachment_id);

        $laporan['sudah_ada'] = $sudah->count();

        $terpakai = $sudah->count();
        $batasJumlah = (int) config('journal_voucher.attachment.max_files', 30);

        foreach ($seharusnya as $berkas) {
            $kunci = $berkas['document_type'] . ':' . $berkas['attachment_id'];

            if ($sudah->has($kunci)) {
                continue;
            }

            if ($terpakai >= $batasJumlah) {
                $laporan['gagal'][] = [
                    'nama' => $berkas['nama'],
                    'alasan' => __('journal_voucher_messages.attachment_too_many', ['max' => $batasJumlah]),
                ];

                continue;
            }

            $salah = $this->alasanTidakLayak($berkas);

            if ($salah !== null) {
                $laporan['gagal'][] = ['nama' => $berkas['nama'], 'alasan' => $salah];

                continue;
            }

            $hasil = $this->kirimSatu($voucher, $berkas);

            if ($hasil !== true) {
                $laporan['gagal'][] = ['nama' => $berkas['nama'], 'alasan' => $hasil];

                continue;
            }

            $laporan['terkirim']++;
            $terpakai++;
        }

        $adaKabar = $laporan['terkirim'] > 0 || $laporan['dihapus'] > 0
            || $laporan['gagal'] !== [] || $laporan['gagal_hapus'] !== [];

        if ($adaKabar) {
            Log::info('[JOURNAL VOUCHER] Penyelarasan bukti dengan Accurate selesai', [
                'journal_voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'accurate_id' => $voucher->accurate_id,
                'terkirim' => $laporan['terkirim'],
                'dihapus' => $laporan['dihapus'],
                'sudah_ada' => $laporan['sudah_ada'],
                'gagal' => $laporan['gagal'],
                'gagal_hapus' => $laporan['gagal_hapus'],
            ]);
        }

        return $laporan;
    }

    /**
     * Berapa bukti yang dipegang voucher ini, dan berapa yang sudah di sana.
     *
     * Dipakai layar untuk mengatakannya terang-terangan pada detail voucher:
     * toast hanya lewat sekali, dan yang perlu tahu bukti sudah sampai atau
     * belum biasanya baru bertanya beberapa hari kemudian.
     *
     * @return array{total: int, terkirim: int}
     */
    public function ringkasan(JournalVoucher $voucher): array
    {
        $total = count($this->berkasVoucher($voucher));

        return [
            'total' => $total,

            /*
            | Dibatasi $total supaya tidak pernah melampaui penyebutnya.
            | Catatan unggahan BERTAHAN ketika dokumen sumbernya diganti --
            | berkasnya memang sudah telanjur di Accurate -- jadi tanpa batas
            | ini layar bisa menulis "7 dari 4".
            */
            'terkirim' => min(
                $total,
                JournalVoucherAttachmentUpload::where('journal_voucher_id', $voucher->id)->count(),
            ),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Bukti yang sudah tidak lagi milik voucher ini, dibuang dari Accurate
    |--------------------------------------------------------------------------
    | KEGAGALAN MENGHAPUS TIDAK MENGHAPUS CATATANNYA.
    |
    | Catatan inilah satu-satunya yang tahu berkas itu ada di Accurate dan
    | milik voucher ini. Membuangnya saat penghapusan gagal berarti berkasnya
    | tinggal di sana selamanya tanpa ada yang bisa menemukannya lagi. Dengan
    | catatannya utuh, menekan Simpan sekali lagi mengulang penghapusan yang
    | tertunda.
    |
    | @param  array<string, mixed>  $kunciSeharusnya
    | @param  array<string, mixed>  $laporan
    |--------------------------------------------------------------------------
    */
    private function buangYangTertinggal(
        JournalVoucher $voucher,
        array $kunciSeharusnya,
        array &$laporan,
    ): void {
        $tertinggal = JournalVoucherAttachmentUpload::where('journal_voucher_id', $voucher->id)
            ->get()
            ->reject(fn (JournalVoucherAttachmentUpload $u): bool => array_key_exists(
                $u->document_type . ':' . $u->attachment_id,
                $kunciSeharusnya,
            ));

        foreach ($tertinggal as $catatan) {
            $nama = (string) ($catatan->filename ?: $catatan->attachment_id);

            /*
            | Tanpa id dari Accurate tidak ada yang bisa disebut pada
            | delete.do. Catatannya dibuang -- ia memang bukan lagi milik
            | voucher ini -- tetapi orangnya DIBERI TAHU bahwa berkasnya
            | tinggal di sana dan harus dicabut manual.
            */
            if (!$catatan->accurate_id) {
                Log::warning('[JOURNAL VOUCHER] Bukti tertinggal di Accurate tanpa id -- tidak bisa dihapus', [
                    'journal_voucher_id' => $voucher->id,
                    'voucher_number' => $voucher->voucher_number,
                    'accurate_id' => $voucher->accurate_id,
                    'berkas' => $nama,
                ]);

                $laporan['gagal_hapus'][] = [
                    'nama' => $nama,
                    'alasan' => __('journal_voucher_messages.attachment_no_remote_id'),
                ];

                $catatan->delete();

                continue;
            }

            $jawaban = app(AccurateApiService::class)->delete(
                rtrim((string) config('services.accurate.base_url'), '/') . self::ENDPOINT_HAPUS,
                ['id' => $catatan->accurate_id],
            );

            if (!is_array($jawaban) || !($jawaban['s'] ?? false)) {
                Log::warning('[JOURNAL VOUCHER] Penghapusan bukti ditolak Accurate', [
                    'journal_voucher_id' => $voucher->id,
                    'accurate_id' => $voucher->accurate_id,
                    'attachment_accurate_id' => $catatan->accurate_id,
                    'berkas' => $nama,
                    'jawaban' => is_array($jawaban) ? ($jawaban['d'] ?? $jawaban) : $jawaban,
                ]);

                $laporan['gagal_hapus'][] = [
                    'nama' => $nama,
                    'alasan' => __('journal_voucher_messages.attachment_delete_failed', [
                        'reason' => rtrim(
                            is_array($jawaban)
                                ? $this->pesanPenolakan($jawaban)
                                : __('journal_voucher_messages.attachment_no_answer'),
                            '.',
                        ),
                    ]),
                ];

                continue;
            }

            $catatan->delete();

            $laporan['dihapus']++;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Seluruh bukti yang dipegang voucher ini
    |--------------------------------------------------------------------------
    | Dibaca dari dokumen sumbernya yang SEKARANG terpasang. Dokumen yang
    | sudah diganti tidak ikut: buktinya tidak lagi menjelaskan apa pun pada
    | voucher ini.
    |
    | @return array<int, array<string, mixed>>
    |--------------------------------------------------------------------------
    */
    private function berkasVoucher(JournalVoucher $voucher): array
    {
        $kode = (string) $voucher->document_type;

        if ($kode === '' || !$this->registry->has($kode) || !$voucher->source_id) {
            return [];
        }

        $dokumen = $this->registry->cari($kode, (int) $voucher->source_id);

        if (!$dokumen) {
            return [];
        }

        $hasil = [];

        foreach ($this->registry->lampiran($kode, $dokumen) as $berkas) {
            $hasil[] = [
                'document_type' => $kode,
                'attachment_id' => (int) $berkas->id,

                /*
                | Nama aslinya yang dipakai, bukan nama simpanannya: yang
                | kedua berupa deretan acak hasil unggahan, dan itulah yang
                | akan terbaca orang akuntansi di Accurate.
                */
                'nama' => $this->namaBerkas($berkas),

                'filepath' => (string) ($berkas->filepath ?? ''),
                'ukuran' => $berkas->file_size !== null ? (int) $berkas->file_size : null,
                'nomor_dokumen' => (string) ($voucher->source_number ?? ''),
            ];
        }

        return $hasil;
    }

    /**
     * Nama berkas yang dikirim ke Accurate, lengkap dengan ekstensinya.
     *
     * Ekstensi WAJIB ada: Accurate menentukan jenis berkas dari namanya, dan
     * nama tanpa ekstensi ditolak tanpa menyebut sebabnya dengan jelas.
     */
    private function namaBerkas($berkas): string
    {
        foreach ([$berkas->original_filename, $berkas->filename] as $calon) {
            $bersih = trim((string) $calon);

            if ($bersih !== '' && pathinfo($bersih, PATHINFO_EXTENSION) !== '') {
                return mb_substr(basename($bersih), 0, 200);
            }
        }

        /* Tidak ada nama yang berekstensi -- diambil dari jalur simpanannya. */
        $dariJalur = basename((string) ($berkas->filepath ?? ''));

        return $dariJalur !== '' ? mb_substr($dariJalur, 0, 200) : 'lampiran-' . $berkas->id;
    }

    /*
    |--------------------------------------------------------------------------
    | Sebab sebuah berkas tidak layak dikirim -- null berarti layak
    |--------------------------------------------------------------------------
    | Urutan pemeriksaannya disengaja: keberadaan berkas lebih dulu, karena
    | ukuran dan jenis yang dibaca dari catatan basis data tidak berarti apa
    | pun kalau berkasnya sendiri sudah tidak ada di disk.
    |
    | Ukuran dibaca dari DISK, bukan dari kolom file_size. Kolom itu diisi
    | saat berkasnya diunggah dan tidak pernah diperiksa ulang; yang
    | menentukan ditolak atau tidak adalah berkas yang benar-benar dikirim.
    |--------------------------------------------------------------------------
    */
    private function alasanTidakLayak(array $berkas): ?string
    {
        $disk = Storage::disk('public');

        if ($berkas['filepath'] === '' || !$disk->exists($berkas['filepath'])) {
            return __('journal_voucher_messages.attachment_file_missing');
        }

        $ekstensi = strtolower(pathinfo($berkas['nama'], PATHINFO_EXTENSION));

        $boleh = array_map('strtolower', (array) config('journal_voucher.attachment.allowed_extensions', []));

        if ($ekstensi === '' || !in_array($ekstensi, $boleh, true)) {
            return __('journal_voucher_messages.attachment_bad_type', [
                'type' => $ekstensi !== '' ? $ekstensi : '-',
                'allowed' => implode(', ', $boleh),
            ]);
        }

        $batas = (int) config('journal_voucher.attachment.max_file_size', 10 * 1024 * 1024);
        $ukuran = (int) $disk->size($berkas['filepath']);

        if ($ukuran > $batas) {
            return __('journal_voucher_messages.attachment_too_big', [
                'size' => $this->ukuranTerbaca($ukuran),
                'max' => $this->ukuranTerbaca($batas),
            ]);
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Mengirim satu berkas -- true bila berhasil, kalimat alasan bila gagal
    |--------------------------------------------------------------------------
    | Tidak melempar apa pun. Satu berkas yang gagal tidak boleh menghentikan
    | berkas berikutnya: lima bukti yang terkirim dari enam jauh lebih berguna
    | daripada nol karena yang pertama kebetulan rusak.
    |
    | @return true|string
    |--------------------------------------------------------------------------
    */
    private function kirimSatu(JournalVoucher $voucher, array $berkas)
    {
        try {
            $isi = Storage::disk('public')->get($berkas['filepath']);
        } catch (\Throwable $e) {
            Log::warning('[JOURNAL VOUCHER] Berkas bukti gagal dibaca', [
                'journal_voucher_id' => $voucher->id,
                'filepath' => $berkas['filepath'],
                'message' => $e->getMessage(),
            ]);

            return __('journal_voucher_messages.attachment_unreadable');
        }

        if ($isi === null || $isi === '') {
            return __('journal_voucher_messages.attachment_unreadable');
        }

        $muatan = [
            'contentBase64' => base64_encode($isi),
            'name' => $berkas['nama'],
            'transactionType' => (string) config('journal_voucher.attachment.transaction_type', 'JV'),

            /*
            | Accurate memberi contoh transactionId berupa ANGKA, sedangkan
            | accurate_id disimpan sebagai teks supaya id panjang tidak
            | kehilangan ketelitiannya. Dikembalikan ke angka di sini, dan
            | hanya di sini.
            */
            'transactionId' => (int) $voucher->accurate_id,
        ];

        $keterangan = $this->keteranganBerkas($berkas);

        if ($keterangan !== null) {
            $muatan['description'] = $keterangan;
        }

        $jawaban = app(AccurateApiService::class)->post(
            rtrim((string) config('services.accurate.base_url'), '/') . self::ENDPOINT,
            $muatan,
            (int) config('journal_voucher.attachment.timeout', 120),
        );

        /*
        | Jawaban yang bukan JSON sama sekali -- badan kosong, halaman galat
        | server, sambungan putus -- sampai di sini sebagai null. Dibedakan
        | dari penolakan yang bisa dibaca supaya yang terbaca di layar bukan
        | kalimat kosong.
        */
        if (!is_array($jawaban)) {
            return __('journal_voucher_messages.attachment_no_answer');
        }

        if (!($jawaban['s'] ?? false)) {
            Log::warning('[JOURNAL VOUCHER] Bukti ditolak Accurate', [
                'journal_voucher_id' => $voucher->id,
                'accurate_id' => $voucher->accurate_id,
                'berkas' => $berkas['nama'],
                'jawaban' => $jawaban['d'] ?? $jawaban,
            ]);

            return $this->pesanPenolakan($jawaban);
        }

        JournalVoucherAttachmentUpload::updateOrCreate(
            [
                'journal_voucher_id' => $voucher->id,
                'document_type' => $berkas['document_type'],
                'attachment_id' => $berkas['attachment_id'],
            ],
            [
                'accurate_id' => $this->idLampiran($jawaban, $voucher, $berkas),
                'filename' => $berkas['nama'],
                'uploaded_at' => now(),
            ],
        );

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Id lampiran di Accurate -- yang dipakai nanti untuk menghapusnya
    |--------------------------------------------------------------------------
    | Bentuk jawaban attach.do tidak didokumentasikan, dan yang terjadi di
    | lapangan pada Other Payment: id-nya TIDAK ada di r.id seperti endpoint
    | Accurate lainnya. Beberapa kemungkinan letaknya dicoba berurutan,
    | daripada menyerah pada satu bentuk tebakan.
    |
    | Tanpa id ini berkasnya tetap terunggah -- yang hilang hanya kemampuan
    | menghapusnya lewat API nanti. Karena itu bentuk jawaban yang sebenarnya
    | dicatat di log: sekali terlihat, letaknya bisa dipakai langsung.
    |--------------------------------------------------------------------------
    */
    private function idLampiran(array $jawaban, JournalVoucher $voucher, array $berkas): ?string
    {
        $hasil = $jawaban['r'] ?? null;

        $calon = [
            is_array($hasil) ? ($hasil['id'] ?? null) : null,
            is_array($hasil) ? ($hasil['attachmentId'] ?? null) : null,
            is_array($hasil) ? ($hasil['fileId'] ?? null) : null,
            is_scalar($hasil) ? $hasil : null,
            $jawaban['id'] ?? null,
        ];

        foreach ($calon as $satu) {
            if (is_scalar($satu) && trim((string) $satu) !== '') {
                return (string) $satu;
            }
        }

        Log::warning('[JOURNAL VOUCHER] Bukti terunggah tanpa id Accurate', [
            'journal_voucher_id' => $voucher->id,
            'berkas' => $berkas['nama'],
            'jawaban' => $jawaban,
        ]);

        return null;
    }

    /**
     * Keterangan lampiran di Accurate: nama asli berkasnya, sama dengan name.
     *
     * Sengaja kembar. Accurate menampilkan keterangan inilah sebagai label
     * lampiran, bukan name-nya, jadi apa pun yang ditaruh di sini terbaca
     * orang sebagai "nama berkas".
     *
     * Nomor dokumen asalnya tidak hilang: bukti mana milik dokumen mana
     * terjawab di SYOP, di halaman Jurnal Umum-nya sendiri.
     */
    private function keteranganBerkas(array $berkas): ?string
    {
        $nama = trim((string) $berkas['nama']);

        return $nama !== '' ? mb_substr($nama, 0, 200) : null;
    }

    /*
    | Byte menjadi angka yang bisa dibaca orang, bukan deretan tujuh digit.
    |
    | Yang di bawah satu KB disebut byte-nya, tidak dibulatkan. Dibulatkan,
    | kalimatnya menjadi "ukurannya 0 KB, melampaui batas 0 KB" -- benar
    | secara angka, dan sama sekali tidak menjelaskan apa pun.
    */
    private function ukuranTerbaca(int $byte): string
    {
        $byte = max($byte, 0);

        if ($byte >= 1024 * 1024) {
            return number_format($byte / (1024 * 1024), 1) . ' MB';
        }

        if ($byte >= 1024) {
            return number_format($byte / 1024, 0) . ' KB';
        }

        return $byte . ' byte';
    }

    /**
     * Keluhan Accurate dirangkai menjadi satu kalimat yang bisa dibaca.
     *
     * Bentuk 'd' pada jawabannya tidak tetap -- kadang daftar kalimat, kadang
     * satu kalimat. Keduanya ditangani supaya yang sampai ke layar tidak
     * pernah berupa potongan JSON.
     *
     * @param  array<string, mixed>  $jawaban
     */
    private function pesanPenolakan(array $jawaban): string
    {
        $d = $jawaban['d'] ?? null;

        if (is_string($d) && trim($d) !== '') {
            return trim($d);
        }

        if (is_array($d)) {
            $kalimat = collect($d)
                ->flatten()
                ->filter(fn ($v): bool => is_string($v) && trim($v) !== '')
                ->implode('; ');

            if (trim($kalimat) !== '') {
                return $kalimat;
            }
        }

        return __('journal_voucher_messages.attachment_rejected_unknown');
    }
}
