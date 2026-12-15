<?php

namespace App\Services\JournalVoucher;

use App\Models\JournalVoucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Jembatan antara Journal Voucher dan dokumen sumbernya
|--------------------------------------------------------------------------
| Satu-satunya tempat yang tahu bentuk dokumen sumber. Controller tidak
| pernah menyebut PettyCashTopup secara langsung; ia bertanya ke sini.
|
| Dibuat begini bukan demi kerapian: jenis dokumen kedua memang direncanakan,
| dan kalau controller sudah tahu bentuk Top Up, menambahkannya berarti
| menambah percabangan di setiap tempat yang membaca dokumen sumber.
|
| Kembarannya OtherPaymentSourceRegistry. Bedanya dua: di sini satu voucher
| hanya memegang SATU dokumen, dan tidak ada rincian per baris -- jurnalnya
| memakai satu nilai total, bukan baris per baris.
|--------------------------------------------------------------------------
*/
class JournalVoucherSourceRegistry
{
    /**
     * Seluruh jenis dokumen, terurut.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $jenis = (array) config('journal_voucher.document_types', []);

        uasort(
            $jenis,
            static fn (array $a, array $b): int => ($a['sort_order'] ?? 99) <=> ($b['sort_order'] ?? 99),
        );

        return $jenis;
    }

    /**
     * Bentuk yang langsung bisa dipakai layar sebagai pilihan.
     *
     * @return array<int, array{code: string, label: string}>
     */
    public function pilihan(): array
    {
        $hasil = [];

        foreach ($this->all() as $kode => $satu) {
            $hasil[] = [
                'code' => $kode,
                'label' => (string) ($satu['label'] ?? $kode),
            ];
        }

        return $hasil;
    }

    public function has(string $kode): bool
    {
        return array_key_exists(strtoupper(trim($kode)), (array) config('journal_voucher.document_types', []));
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $kode): array
    {
        $kode = strtoupper(trim($kode));
        $jenis = (array) config('journal_voucher.document_types', []);

        if (! array_key_exists($kode, $jenis)) {
            throw new \InvalidArgumentException("Jenis dokumen Journal Voucher tidak dikenal: {$kode}");
        }

        return $jenis[$kode];
    }

    public function label(string $kode): string
    {
        return (string) ($this->get($kode)['label'] ?? $kode);
    }

    /**
     * Jenis dokumen BAWAAN ketika layar belum memilih apa pun.
     *
     * Selama jenisnya baru satu, layar tidak perlu menanyakannya -- dan
     * memang tidak menanyakannya. Begitu jenis kedua ada, kolom pemilihnya
     * menyusul dan fungsi ini tinggal tidak dipakai.
     */
    public function kodeBawaan(): ?string
    {
        $kunci = array_keys($this->all());

        return $kunci[0] ?? null;
    }

    /*
    |--------------------------------------------------------------------------
    | Dokumen yang layak diangkat
    |--------------------------------------------------------------------------
    | Dua syarat: statusnya sudah disetujui penuh, DAN belum dipegang voucher
    | lain yang masih hidup.
    |
    | "Masih hidup" berarti belum dihapus, belum ditolak, dan belum
    | dibatalkan -- sama persis dengan syarat indeks parsial
    | journal_vouchers_source_unique. Dua aturan yang berbeda sedikit saja
    | membuat layar menawarkan dokumen yang kemudian ditolak basis data.
    |--------------------------------------------------------------------------
    */
    public function eligibleQuery(string $kode, ?int $kecualiVoucherId = null): Builder
    {
        $jenis = $this->get($kode);

        /** @var class-string<Model> $kelas */
        $kelas = $jenis['model'];

        /** @var Builder $query */
        $query = $kelas::query()->where('status', $jenis['eligible_status']);

        $query->whereNotExists(function ($sub) use ($kode, $kecualiVoucherId, $kelas) {
            $sub->selectRaw('1')
                ->from('journal_vouchers')
                ->whereColumn('journal_vouchers.source_id', (new $kelas)->getTable().'.id')
                ->where('journal_vouchers.document_type', $kode)
                ->whereNull('journal_vouchers.deleted_at')
                ->whereNotIn('journal_vouchers.status', JournalVoucher::STATUS_MELEPAS);

            if ($kecualiVoucherId) {
                $sub->where('journal_vouchers.id', '!=', $kecualiVoucherId);
            }
        });

        return $query;
    }

    /**
     * Dokumen sumber apa adanya, tanpa syarat kelayakan.
     *
     * Dipakai saat MENAMPILKAN voucher yang sudah tersimpan: dokumennya
     * sudah tidak layak dipilih lagi (ia dipegang voucher ini), tetapi
     * rinciannya tetap harus bisa dibaca.
     */
    public function cari(string $kode, int $id): ?Model
    {
        $jenis = $this->get($kode);

        /** @var class-string<Model> $kelas */
        $kelas = $jenis['model'];

        return $kelas::query()->find($id);
    }

    /*
    |--------------------------------------------------------------------------
    | Bentuk yang dibaca layar
    |--------------------------------------------------------------------------
    */

    /**
     * Ringkas -- untuk daftar pilihan nomor dokumen.
     *
     * @return array<string, mixed>
     */
    public function ringkasan(string $kode, Model $dokumen): array
    {
        $jenis = $this->get($kode);

        return [
            'id' => $dokumen->getKey(),
            'number' => (string) $dokumen->{$jenis['number_column']},
            'date' => optional($dokumen->date)->toDateString(),
            'subject' => $dokumen->subject ?? null,
            'total_amount' => (float) ($dokumen->{$jenis['amount_column']} ?? 0),
        ];
    }

    /**
     * Lengkap -- untuk tahap "Rincian Dokumen" dan untuk detail voucher.
     *
     * @return array<string, mixed>
     */
    public function rincian(string $kode, Model $dokumen): array
    {
        $jenis = $this->get($kode);

        $this->muatBilaAda($dokumen, ['branchData', 'departmentData', 'creator', 'submitter', 'ceiling']);

        return [
            'id' => $dokumen->getKey(),
            'document_type' => $kode,
            'document_type_label' => $this->label($kode),

            'number' => (string) $dokumen->{$jenis['number_column']},
            'date' => optional($dokumen->date)->toDateString(),
            'subject' => $dokumen->subject ?? null,
            'status' => $dokumen->status ?? null,

            'branch' => $this->namaCabang($dokumen),
            'department' => $this->namaDepartment($dokumen),

            /*
            | Tiga angka yang menjelaskan dari mana nominalnya datang:
            | plafon, saldo sebelum top up, dan selisihnya. Tanpa ketiganya
            | yang menjurnal hanya melihat satu angka tanpa asal usul.
            */
            'ceiling_amount' => $this->angka($dokumen, 'ceiling_amount'),
            'balance_before' => $this->angka($dokumen, 'balance_before'),
            'total_amount' => (float) ($dokumen->{$jenis['amount_column']} ?? 0),

            'basis_from' => optional($dokumen->basis_from ?? null)->toDateString(),
            'basis_to' => optional($dokumen->basis_to ?? null)->toDateString(),

            'notes' => $dokumen->notes ?? null,
            'requester' => $this->namaPemohon($dokumen),

            'approved_at' => optional($dokumen->final_approved_at ?? null)->toDateTimeString(),
        ];
    }

    /**
     * Nilai yang DISALIN ke kepala voucher saat disimpan.
     *
     * Dipisahkan dari rincian(): yang itu untuk dibaca manusia dan berisi
     * nama cabang yang sudah dirangkai, sedangkan yang ini id mentah yang
     * masuk ke kolom. Mencampur keduanya berarti layar dan basis data
     * membaca kunci yang sama dengan arti yang berbeda.
     *
     * @return array<string, mixed>
     */
    public function kepala(string $kode, Model $dokumen): array
    {
        $jenis = $this->get($kode);

        return [
            'document_type' => $kode,
            'source_id' => (int) $dokumen->getKey(),
            'source_number' => (string) $dokumen->{$jenis['number_column']},
            'source_amount' => (float) ($dokumen->{$jenis['amount_column']} ?? 0),

            'branch' => $dokumen->{$jenis['branch_column']} ?? null,

            /*
            | Department diturunkan dari dokumennya, bukan ditanyakan.
            | Jenis dokumen kedua kelak boleh saja tidak punya -- karena itu
            | dibaca dengan penjaga, bukan diasumsikan ada.
            */
            'department_id' => isset($dokumen->department_id)
                ? (int) $dokumen->department_id
                : null,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Pembantu
    |--------------------------------------------------------------------------
    */

    private function angka(Model $dokumen, string $kolom): ?float
    {
        $nilai = $dokumen->{$kolom} ?? null;

        return $nilai === null ? null : (float) $nilai;
    }

    /**
     * Memuat relasi hanya bila modelnya memang punya.
     *
     * Jenis dokumen kedua kelak belum tentu punya ceiling atau department,
     * dan relasi yang tidak ada membuat load() melempar.
     *
     * @param  array<int, string>  $relasi
     */
    private function muatBilaAda(Model $dokumen, array $relasi): void
    {
        $ada = array_values(array_filter(
            $relasi,
            static fn (string $satu): bool => method_exists($dokumen, $satu),
        ));

        if ($ada !== []) {
            $dokumen->loadMissing($ada);
        }
    }

    private function namaCabang(Model $dokumen): ?string
    {
        $cabang = $dokumen->branchData ?? null;

        if (! $cabang) {
            return null;
        }

        $inisial = trim((string) ($cabang->inisial_cabang ?? ''));
        $nama = trim((string) ($cabang->nama_cabang ?? ''));

        return $inisial !== '' ? trim($inisial.' - '.$nama) : ($nama !== '' ? $nama : null);
    }

    private function namaDepartment(Model $dokumen): ?string
    {
        $department = $dokumen->departmentData ?? null;

        if (! $department) {
            return null;
        }

        $kode = trim((string) ($department->kode ?? ''));
        $nama = trim((string) ($department->nama ?? ''));

        return $kode !== '' ? trim($kode.' - '.$nama) : ($nama !== '' ? $nama : null);
    }

    /**
     * Pemohonnya: yang mengajukan, kalau tidak ada baru yang mengetik.
     *
     * Urutan itu sama dengan yang dipakai seluruh modul pengajuan dana --
     * formulir yang dibuatkan orang lain tetap menyebut pengajunya.
     */
    private function namaPemohon(Model $dokumen): ?string
    {
        foreach (['submitter', 'creator'] as $relasi) {
            $orang = $dokumen->{$relasi} ?? null;

            if ($orang && trim((string) $orang->name) !== '') {
                return (string) $orang->name;
            }
        }

        return null;
    }

    /**
     * Apakah tabel dokumen sumbernya punya kolom tertentu.
     *
     * Dipakai sebelum menyaring menurut kolom yang baru ada di sebagian
     * jenis dokumen.
     */
    public function punyaKolom(string $kode, string $kolom): bool
    {
        $jenis = $this->get($kode);

        /** @var class-string<Model> $kelas */
        $kelas = $jenis['model'];

        return Schema::hasColumn((new $kelas)->getTable(), $kolom);
    }
}
