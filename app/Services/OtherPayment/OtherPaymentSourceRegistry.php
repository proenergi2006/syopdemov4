<?php

namespace App\Services\OtherPayment;

use App\Models\OtherPaymentSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| Daftar jenis dokumen yang boleh diangkat menjadi Other Payment
|--------------------------------------------------------------------------
| Seluruh pertanyaan tentang "jenis dokumen apa saja yang bisa masuk Other Payment"
| bermuara ke kelas ini -- pilihan di formulir, penyaring di daftar, dan
| pencarian dokumen yang layak. Tidak ada satu pun pemanggil yang membaca
| config('other_payment') langsung.
|
| Itu disengaja. Ketika daftarnya kelak dipindahkan ke tabel supaya bisa
| diatur dari layar Master, yang berubah hanya isi kelas ini.
|--------------------------------------------------------------------------
*/
class OtherPaymentSourceRegistry
{
    /**
     * Seluruh jenis dokumen, terurut untuk ditampilkan.
     *
     * @return array<int, array{code: string, label: string}>
     */
    public function all(): array
    {
        $jenis = collect(config('other_payment.document_types', []))
            ->map(fn (array $isi, string $kode): array => [
                'code' => $kode,
                'label' => $isi['label'] ?? $kode,
                'sort_order' => $isi['sort_order'] ?? 999,
            ])
            ->sortBy('sort_order')
            ->values();

        return $jenis->map(fn (array $i): array => [
            'code' => $i['code'],
            'label' => $i['label'],
        ])->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Jenis dokumen yang boleh dipilih SEORANG PENGGUNA
    |--------------------------------------------------------------------------
    | Dua kenyataan yang berbeda, bukan sekadar pembatasan pilihan:
    |
    |   FPU dan Claim  dicairkan TERPUSAT di HO. Finance HO menerbitkan
    |                  vouchernya untuk cabang mana pun.
    |   Petty cash     kas kecilnya ada di tiap cabang, dan ADH cabang
    |                  sendiri yang menerbitkan vouchernya.
    |
    | Penentunya CABANG MILIK AKUN, bukan cabang yang dipilih di formulir --
    | lihat keterangan ho_only di config/other_payment.php. Akun yang cakupannya
    | mencakup HO memperoleh ketiganya; akun yang hanya memegang cabang
    | memperoleh petty cash saja.
    |
    | @return array<int, array{code: string, label: string}>
    |--------------------------------------------------------------------------
    */
    public function tersediaUntuk(bool $punyaHo): array
    {
        if ($punyaHo) {
            return $this->all();
        }

        $khususHo = collect(config('other_payment.document_types', []))
            ->filter(fn (array $isi): bool => (bool) ($isi['ho_only'] ?? false))
            ->keys()
            ->all();

        return collect($this->all())
            ->reject(fn (array $jenis): bool => in_array($jenis['code'], $khususHo, true))
            ->values()
            ->all();
    }

    public function has(string $kode): bool
    {
        return array_key_exists(
            strtoupper(trim($kode)),
            config('other_payment.document_types', []),
        );
    }

    /**
     * Keterangan satu jenis dokumen.
     *
     * @return array<string, mixed>
     */
    public function get(string $kode): array
    {
        $kode = strtoupper(trim($kode));

        $isi = config('other_payment.document_types.' . $kode);

        if (!is_array($isi)) {
            throw ValidationException::withMessages([
                'document_type' => [__('other_payment_messages.unknown_document_type')],
            ]);
        }

        return $isi + ['code' => $kode];
    }

    public function label(string $kode): string
    {
        return $this->get($kode)['label'] ?? $kode;
    }

    /*
    |--------------------------------------------------------------------------
    | Dokumen yang layak diangkat
    |--------------------------------------------------------------------------
    | Dua syarat, dan keduanya perlu:
    |
    | 1. Statusnya tepat -- sudah disetujui penuh dan berkasnya sudah diterima.
    | 2. Belum pernah diangkat Other Payment lain yang masih berlaku. Tanpa syarat kedua,
    |    satu dokumen bisa tercairkan dua kali lewat dua Other Payment.
    |
    | Other Payment yang dibatalkan tidak menahan dokumennya: yang batal memang tidak
    | jadi mencairkan apa pun, jadi dokumennya harus bisa diangkat ulang.
    |
    | $kecualiOtherPaymentId dipakai halaman UBAH: dokumen milik voucher yang sedang
    | diubah memang sudah tidak "layak diangkat" -- justru karena sudah
    | diangkat voucher itu sendiri. Tanpa pengecualian ini, dokumen yang
    | sudah terpilih tidak muncul di pilihannya sendiri, dan yang membuka
    | halaman ubah akan melihat daftarnya seolah kosong.
    |--------------------------------------------------------------------------
    */
    public function eligibleQuery(string $kode, ?int $kecualiOtherPaymentId = null): Builder
    {
        $jenis = $this->get($kode);

        /** @var class-string<Model> $model */
        $model = $jenis['model'];

        /*
        | Dibaca dari other_payment_sources, bukan dari kepala voucher: satu Other Payment bisa
        | mencairkan beberapa dokumen sekaligus, dan daftarnya ada di sana.
        |
        | Saringannya cukup released_at -- nisan itu DIISI saat vouchernya
        | dihapus atau dibatalkan, jadi ia sekaligus mewakili kedua keadaan
        | yang dulu diperiksa terpisah lewat deleted_at dan status.
        */
        $sudahTerpakai = OtherPaymentSource::query()
            ->where('document_type', $jenis['code'])
            ->whereNull('released_at')
            ->when($kecualiOtherPaymentId !== null, fn ($q) => $q->where('other_payment_id', '!=', $kecualiOtherPaymentId))
            ->select('source_id');

        return $model::query()
            ->whereRaw('UPPER(status) = ?', [strtoupper((string) $jenis['eligible_status'])])
            ->whereNotIn('id', $sudahTerpakai);
    }

    /**
     * Satu dokumen sumber, bila memang layak diangkat.
     */
    public function findEligible(string $kode, int $id): ?Model
    {
        return $this->eligibleQuery($kode)->find($id);
    }

    /*
    |--------------------------------------------------------------------------
    | Satu dokumen sumber, TANPA syarat kelayakan
    |--------------------------------------------------------------------------
    | Dipakai untuk membaca dokumen yang SUDAH terikat pada sebuah Other Payment.
    |
    | Kenapa perlu pintu tersendiri: eligibleQuery justru MENGECUALIKAN dokumen
    | yang sudah dipakai Other Payment lain -- itulah gunanya. Tetapi begitu sebuah Other Payment
    | terbit, dokumen sumbernya sendiri ikut tersaring keluar, sehingga halaman
    | ubah dan halaman detail Other Payment itu tidak bisa lagi membaca rincian dokumen
    | yang justru menjadi isinya. Halaman ubahnya terbuka dengan rincian
    | kosong, dan sebabnya tidak kelihatan dari layar.
    |
    | BERBEDA DARI findEligible, INI TIDAK MENJAGA APA PUN.
    |
    | Ia hanya mencari menurut jenis dan id. Pemanggilnya yang harus sudah
    | memastikan orangnya memang berhak membaca dokumen itu -- di OtherPaymentController
    | kepastian itu datang dari Other Payment-nya sendiri, yang sudah lolos batas akses
    | sebelum method ini dipanggil. Jangan memanggilnya dengan id yang berasal
    | langsung dari layar.
    |--------------------------------------------------------------------------
     */
    public function cari(string $kode, int $id): ?Model
    {
        $jenis = $this->get($kode);

        /** @var class-string<Model> $model */
        $model = $jenis['model'];

        return $model::query()->find($id);
    }

    /*
    |--------------------------------------------------------------------------
    | Bentuk seragam untuk ditampilkan
    |--------------------------------------------------------------------------
    | FPU dan Claim punya bentuk kolom yang hampir sama persis, dan nama
    | relasinya memang sudah sama. Diseragamkan di sini supaya layar tidak
    | perlu tahu sedang menampilkan dokumen jenis apa.
    |--------------------------------------------------------------------------
    */

    /**
     * Baris ringkas untuk pilihan nomor dokumen.
     *
     * @return array<string, mixed>
     */
    public function ringkasan(string $kode, Model $dokumen): array
    {
        $jenis = $this->get($kode);

        return [
            'id' => $dokumen->getKey(),
            'number' => (string) $dokumen->{$jenis['number_column']},
            'date' => optional($dokumen->date)->toDateString() ?? $dokumen->date,
            'subject' => $dokumen->subject,
            'total_amount' => (float) $dokumen->total_amount,
        ];
    }

    /**
     * Rincian lengkap, ditampilkan setelah nomornya dipilih.
     *
     * @return array<string, mixed>
     */
    public function rincian(string $kode, Model $dokumen): array
    {
        $jenis = $this->get($kode);

        /*
        | Hanya relasi yang memang ada pada modelnya.
        |
        | loadMissing() atas relasi yang tidak didefinisikan BUKAN tindakan
        | yang diabaikan diam-diam -- ia melempar BadMethodCallException.
        | Petty cash tidak punya keterangan transaksi sama sekali (tidak ada
        | kolomnya, tidak ada himpunannya), jadi daftar tetap seperti dulu
        | akan menjatuhkan halaman ini begitu petty cash dipilih.
        */
        $this->muatBilaAda($dokumen, [
            'branchData',
            'departmentData',
            'transactionCategory',
            'transactionCategories',
            'creator',
        ]);

        /*
        | Item dimuat terpisah dan hanya bila dokumennya memang punya, supaya
        | jenis dokumen baru yang kelak ditambahkan tanpa rincian item tidak
        | menjatuhkan halaman ini.
        */
        if (method_exists($dokumen, 'items')) {
            $dokumen->loadMissing('items.transactionCategory');

            /* expenseCategory hanya ada pada item FPU. */
            $contoh = $dokumen->items->first();

            if ($contoh && method_exists($contoh, 'expenseCategory')) {
                $dokumen->loadMissing('items.expenseCategory');
            }
        }

        /*
        | Lampiran dimuat SEKALI di sini, lalu dikelompokkan menurut baris.
        |
        | Bukan diambil per baris di dalam perulangan: dokumen dengan dua puluh
        | rincian akan menjadi dua puluh query, dan halaman yang terasa lambat
        | tanpa sebab yang jelas adalah yang paling jarang diperbaiki.
        */
        if (method_exists($dokumen, 'attachments')) {
            $dokumen->loadMissing('attachments');
        }

        return [
            'document_type' => $jenis['code'],
            'document_type_label' => $jenis['label'],

            'id' => $dokumen->getKey(),
            'number' => (string) $dokumen->{$jenis['number_column']},
            'date' => optional($dokumen->date)->toDateString() ?? $dokumen->date,
            'subject' => $dokumen->subject,
            'status' => $dokumen->status,

            'branch_id' => $dokumen->branch,
            'branch' => $this->namaCabang($dokumen),

            'department_id' => $dokumen->department_id,
            'department' => $this->namaDepartment($dokumen),

            'transaction_category_id' => $dokumen->transaction_category_id,

            /*
            | Memakai method milik dokumennya, bukan membaca relasi sendiri:
            | sejak keterangan transaksi bisa lebih dari satu per dokumen,
            | method itulah yang tahu cara merangkai himpunannya. Membaca
            | transactionCategory saja hanya memperlihatkan yang pertama.
            */
            'transaction_category' => method_exists($dokumen, 'transactionCategoryLabel')
                ? $dokumen->transactionCategoryLabel()
                : ($dokumen->transactionCategory->name ?? null),

            'total_amount' => (float) $dokumen->total_amount,
            'notes' => $dokumen->notes,

            'requester' => $dokumen->creator->name ?? null,

            'received_at' => $dokumen->received_at,
            'scheduled_payment_date' => $dokumen->scheduled_payment_date,

            'items' => $this->rincianItem($dokumen, $jenis),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Rincian item dokumen sumber
    |--------------------------------------------------------------------------
    | Diurutkan menurut id, yaitu urutan pemohon memasukkannya. Bukan menurut
    | tanggal atau nominal: yang memeriksa Other Payment membandingkannya dengan cetakan
    | dokumen aslinya, dan di sana urutannya seperti ini.
    |
    | qty dan unit_price hanya ada pada item FPU. Pada Claim keduanya null, dan
    | layar memang tidak menampilkan kolomnya bila seluruh item tidak punya --
    | kolom kosong yang selalu bergaris hanya menambah lebar tanpa isi.
    |--------------------------------------------------------------------------
    */
    private function rincianItem(Model $dokumen, array $jenis): array
    {
        /*
        | Dokumen yang menyusun barisnya sendiri didahulukan.
        |
        | Tidak semua dokumen punya items(). Petty cash isinya claim-claim
        | yang dirangkum, bukan rincian yang diketik, sehingga barisnya harus
        | dibentuk -- lihat PettyCash::otherPaymentLineItems(). Jalur ini ada supaya
        | pengetahuan itu tinggal di modelnya, bukan menumpuk di sini sebagai
        | rentetan if per jenis dokumen.
        */
        if (method_exists($dokumen, 'otherPaymentLineItems')) {
            return collect($dokumen->otherPaymentLineItems())
                ->values()
                ->map(fn (array $baris, int $urutan): array => [
                    'no' => $urutan + 1,

                    'date' => $baris['date'] instanceof \DateTimeInterface
                        ? $baris['date']->format('Y-m-d')
                        : ($baris['date'] ?? null),

                    'description' => $baris['description'] ?? '-',

                    'qty' => $baris['qty'] ?? null,
                    'unit_price' => $baris['unit_price'] ?? null,

                    'amount' => (float) ($baris['amount'] ?? 0),
                    'category' => $baris['category'] ?? null,

                    'attachments' => $this->bentukLampiran(
                        collect($baris['attachments'] ?? []),
                    ),
                ])
                ->all();
        }

        if (!method_exists($dokumen, 'items')) {
            return [];
        }

        $lampiran = $this->lampiranPerItem($dokumen, $jenis);

        return $dokumen->items
            ->sortBy('id')
            ->values()
            ->map(fn ($item, int $urutan): array => [
                'no' => $urutan + 1,
                'date' => optional($item->date)->toDateString() ?? $item->date,
                'description' => $item->description,

                'qty' => $item->qty !== null ? (float) $item->qty : null,
                'unit_price' => $item->unit_price !== null ? (float) $item->unit_price : null,

                'amount' => (float) $item->amount,

                /*
                | Satu kolom untuk dua jenis kategori: item FPU memakai
                | kategori biaya perjalanan, item Claim memakai keterangan
                | transaksi. Keduanya menjawab pertanyaan yang sama bagi yang
                | membaca -- "ini pengeluaran apa".
                */
                'category' => $item->expenseCategory?->name
                    ?? $item->transactionCategory?->name,

                /*
                | Bukti milik baris ini. Inilah yang dibuka orang Finance
                | sebelum menandatangani voucher -- nominal tanpa buktinya
                | hanya angka yang harus dipercaya begitu saja.
                */
                'attachments' => $lampiran[$item->getKey()] ?? [],
            ])
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Lampiran dikelompokkan menurut baris rincian
    |--------------------------------------------------------------------------
    | Hanya lampiran PENGAJUAN (REQUEST) dan hanya yang menempel pada sebuah
    | baris. Dua pembatas itu keduanya perlu:
    |
    | - Lampiran tingkat dokumen (item_id null) bukan milik baris mana pun;
    |   menempelkannya ke semua baris membuat satu berkas tampak berulang di
    |   setiap baris, seolah-olah tiap pengeluaran punya buktinya sendiri.
    |
    | - Lampiran RECEIPT, PAYMENT, dan DISBURSEMENT lahir SESUDAH dokumennya
    |   dibayar. Pada Other Payment, uangnya justru belum keluar -- berkas-berkas itu
    |   belum ada, dan kalaupun ada, ia menjawab pertanyaan yang berbeda.
    |
    | @param  array<string, mixed>  $jenis
    | @return array<int, array<int, array<string, mixed>>>
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Bukti yang menempel pada baris rincian, sebagai model
    |--------------------------------------------------------------------------
    | Satu-satunya tempat yang memutuskan bukti MANA yang dianggap milik
    | sebuah dokumen: hanya lampiran REQUEST, dan hanya yang menunjuk sebuah
    | baris rincian. Lampiran tingkat dokumen (item_id kosong) dan jenis
    | RECEIPT/PAYMENT/DISBURSEMENT sengaja dibuang -- yang terakhir itu bukti
    | transfer yang dilampirkan Finance, bukan bukti pengeluarannya.
    |
    | Dipakai bersama oleh dua hal yang harus melihat himpunan yang SAMA
    | PERSIS: apa yang tampil di layar, dan apa yang diunggah ke Accurate.
    | Dua aturan penyaring yang berdiri sendiri adalah dua aturan yang cepat
    | atau lambat menyimpang, dan menyimpangnya tidak akan terlihat -- yang
    | terjadi hanyalah bukti yang ada di layar tetapi tidak ada di pembukuan.
    |
    | @return \Illuminate\Support\Collection
    |--------------------------------------------------------------------------
    */
    public function lampiranBaris(string $kode, Model $dokumen)
    {
        /*
        | Dokumen yang mengumpulkan buktinya sendiri. Petty cash mengambilnya
        | dari claim-claimnya, sehingga tidak ada satu pun kolom pada
        | petty_cash_attachments yang bisa menjawabnya.
        */
        if (method_exists($dokumen, 'otherPaymentLineAttachments')) {
            return collect($dokumen->otherPaymentLineAttachments());
        }

        $jenis = $this->get($kode);

        $kolom = $jenis['item_attachment_key'] ?? null;

        if (!$kolom || !method_exists($dokumen, 'attachments')) {
            return collect();
        }

        $dokumen->loadMissing('attachments');

        return $dokumen->attachments
            ->filter(fn ($berkas): bool => (bool) ($berkas->{$kolom} ?? null))
            ->filter(fn ($berkas): bool => strtoupper(trim((string) $berkas->attachment_type)) === 'REQUEST')
            ->values();
    }

    private function lampiranPerItem(Model $dokumen, array $jenis): array
    {
        $kolom = $jenis['item_attachment_key'] ?? null;

        if (!$kolom || !method_exists($dokumen, 'attachments')) {
            return [];
        }

        /*
        | Dikelompokkan dulu sebagai model, baru dibentuk sekali per baris.
        | Membentuknya di dalam perulangan berarti seluruh daftar baris itu
        | dipetakan ulang setiap kali satu berkas bertambah.
        */
        return collect($this->lampiranBaris((string) $jenis['code'], $dokumen))
            ->groupBy(fn ($berkas): int => (int) $berkas->{$kolom})
            ->map(fn ($kelompok): array => $this->bentukLampiran($kelompok))
            ->all();
    }

    /**
     * Berkas lampiran menjadi bentuk yang dibaca layar.
     *
     * Satu tempat, dipakai jalur items() maupun jalur otherPaymentLineItems(): dua
     * bentuk yang berbeda untuk benda yang sama akan membuat layar harus
     * memeriksa dua-duanya, dan yang ketiga pasti terlewat.
     *
     * @param  \Illuminate\Support\Collection  $berkas
     * @return array<int, array<string, mixed>>
     */
    private function bentukLampiran($berkas): array
    {
        return collect($berkas)
            ->map(fn ($satu): array => is_array($satu) ? $satu : [
                'id' => $satu->id,
                'filename' => $satu->filename,
                'original_filename' => $satu->original_filename,
                'mime_type' => $satu->mime_type,
                'file_size' => $satu->file_size !== null ? (int) $satu->file_size : null,

                'url' => $satu->filepath
                    ? Storage::disk('public')->url($satu->filepath)
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Memuat relasi yang memang didefinisikan modelnya, melewati sisanya.
     *
     * @param  array<int, string>  $relasi
     */
    private function muatBilaAda(Model $dokumen, array $relasi): void
    {
        $ada = array_values(array_filter(
            $relasi,
            fn (string $nama): bool => method_exists($dokumen, $nama),
        ));

        if ($ada !== []) {
            $dokumen->loadMissing($ada);
        }
    }

    private function namaCabang(Model $dokumen): ?string
    {
        $cabang = $dokumen->branchData;

        if (!$cabang) {
            return null;
        }

        $inisial = trim((string) ($cabang->inisial_cabang ?? ''));
        $nama = trim((string) ($cabang->nama_cabang ?? ''));

        return trim($inisial !== '' ? $inisial . ' - ' . $nama : $nama) ?: null;
    }

    private function namaDepartment(Model $dokumen): ?string
    {
        $dept = $dokumen->departmentData;

        if (!$dept) {
            return null;
        }

        $kode = trim((string) ($dept->kode ?? ''));
        $nama = trim((string) ($dept->nama ?? ''));

        return trim($kode !== '' ? $kode . ' - ' . $nama : $nama) ?: null;
    }
}
