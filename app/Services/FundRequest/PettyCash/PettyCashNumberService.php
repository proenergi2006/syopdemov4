<?php

namespace App\Services\FundRequest\PettyCash;

use App\Models\PettyCash;
use App\Models\PettyCashTopup;
use App\Support\DocumentNumberLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Penomoran Petty Cash dan Top Up
|--------------------------------------------------------------------------
| Petty Cash : PC/{cabang}/{department}/{tahun 2 angka}/{bulan romawi}/{urut 3 digit}
|              contoh PC/SLW/GA/26/XI/004
|
| Top Up     : TUPC/{cabang}/{tahun 2 angka}/{bulan romawi}/{urut 3 digit}
|              contoh TUPC/SLW/26/XI/004
|
| KEDUANYA TIDAK SESUSUN, DAN ITU DISENGAJA.
|
| Petty cash menyebut department karena claim di dalam satu formulir wajib
| sedepartment: department itu benar-benar berbeda dari dokumen ke dokumen,
| jadi ia keterangan.
|
| Top up tidak. Satu cabang hanya punya satu plafon kas kecil, dan plafon
| itu selalu dipegang Finance -- department-nya tidak pernah jadi pilihan
| siapa pun dan tidak pernah berubah. Segmen yang selalu berbunyi sama tidak
| membedakan apa pun; ia hanya memanjangkan nomor yang harus diketik ulang
| orang di buku dan email. Yang membedakan top up satu dari yang lain adalah
| CABANGNYA.
|
| Kolom department_id tetap diisi -- ia faktual, datang dari plafonnya, dan
| dibaca pencocokan matriks approval. Yang dicabut hanya penyebutannya di
| nomor dan di layar.
|
| Aturan lainnya sama persis dengan CLM dan FPU:
|
|   - nomor sementara selama DRAFT, supaya deret nomor resmi tidak terpakai
|     oleh draft yang batal diajukan;
|   - deret direset tiap tahun, dan berjalan per kombinasi yang IKUT TAMPIL
|     di nomornya -- cabang saja untuk petty cash, cabang+department untuk
|     top up. Keduanya harus sejalan: deret yang lebih halus daripada
|     nomornya menghasilkan nomor kembar;
|   - dokumen terhapus tetap dihitung, supaya nomornya tidak dipakai ulang.
|
| Satu kelas untuk dua dokumen, sejalan dengan generator approval-nya.
|--------------------------------------------------------------------------
*/
class PettyCashNumberService
{
    private const ROMAN_MONTHS = [
        1 => 'I',
        2 => 'II',
        3 => 'III',
        4 => 'IV',
        5 => 'V',
        6 => 'VI',
        7 => 'VII',
        8 => 'VIII',
        9 => 'IX',
        10 => 'X',
        11 => 'XI',
        12 => 'XII',
    ];

    /**
     * @return array{prefix: string, draft: string, kunci: string, kelas: class-string<Model>, kolom: string, pakai_department: bool}
     */
    private function config(string $jenis): array
    {
        if ($jenis === PettyCashTopup::class) {
            return [
                'prefix' => 'TUPC',
                'draft' => 'TUPC',
                'kunci' => 'petty_cash_topup',
                'kelas' => PettyCashTopup::class,
                'kolom' => 'topup_number',

                /*
                | MATI untuk top up. Lihat keterangan di kepala berkas.
                |
                | Satu penanda ini dibaca DUA tempat -- susunan nomornya dan
                | kunci deretnya -- dan memang harus satu untuk keduanya:
                | deret yang lebih halus daripada nomornya menghasilkan nomor
                | kembar. Mematikannya di sini membuat deret top up berjalan
                | per CABANG, sejalan dengan nomornya yang kini juga hanya
                | menyebut cabang.
                */
                'pakai_department' => false,
            ];
        }

        return [
            'prefix' => 'PC',
            'draft' => 'PC',
            'kunci' => 'petty_cash',
            'kelas' => PettyCash::class,
            'kolom' => 'petty_cash_number',

            /*
            | Penanda ini dibaca di DUA tempat -- susunan nomornya dan kunci
            | deretnya -- dan memang harus satu penanda untuk keduanya. Dua
            | penanda terpisah adalah dua tempat yang bisa menjauh diam-diam,
            | dan akibatnya nomor kembar.
            |
            | Menyala sejak claim di dalam satu formulir wajib sedepartment.
            */
            'pakai_department' => true,
        ];
    }

    /**
     * Nomor sementara saat dokumen masih DRAFT.
     *
     * @param  class-string<Model>  $jenis
     */
    public function generateDraftNumber(string $jenis = PettyCash::class): string
    {
        $cfg = $this->config($jenis);

        /** @var class-string<Model> $kelas */
        $kelas = $cfg['kelas'];

        $tahun = (int) now()->format('Y');

        /*
        | Deret draft dipakai bersama seluruh dokumen jenis ini, jadi kuncinya
        | cukup satu per tahun.
        */
        DocumentNumberLock::acquire($cfg['kunci'], 'draft', (string) $tahun);

        $urut = $kelas::withTrashed()
            ->whereYear('created_at', $tahun)
            ->count() + 1;

        do {
            $nomor = sprintf('DRAFT/%s/%d/%04d', $cfg['draft'], $tahun, $urut);

            $ada = $kelas::withTrashed()
                ->where($cfg['kolom'], $nomor)
                ->exists();

            if ($ada) {
                $urut++;
            }
        } while ($ada);

        return $nomor;
    }

    /**
     * Nomor final saat dokumen disubmit.
     */
    public function generateFinalNumber(Model $document): string
    {
        $cfg = $this->config($document::class);

        /** @var class-string<Model> $kelas */
        $kelas = $cfg['kelas'];

        $pakaiDepartment = $cfg['pakai_department'];

        $kodeCabang = $this->resolveBranchCode($document->branch);

        $sekarang = now();
        $tahun = (int) $sekarang->format('Y');

        /*
        | Kuncian dan deretnya SEPERSIS susunan nomornya.
        |
        | Mengunci lebih halus daripada nomornya -- misalnya per department
        | pada nomor yang tidak memuat department -- berarti dua pengajuan di
        | department berbeda berjalan bersamaan, sama-sama menghitung deret
        | cabang yang sama, dan sama-sama memperoleh angka yang sama.
        */
        $komponenKunci = array_values(array_filter([
            (string) $document->branch,
            $pakaiDepartment ? (string) $document->department_id : null,
            (string) $tahun,
        ]));

        DocumentNumberLock::acquire($cfg['kunci'], 'final', ...$komponenKunci);

        $terpakai = $kelas::withTrashed()
            ->where('branch', $document->branch)
            ->when(
                $pakaiDepartment,
                fn ($query) => $query->where('department_id', $document->department_id),
            )
            ->whereYear('created_at', $tahun)
            ->where($cfg['kolom'], 'NOT LIKE', 'DRAFT/%')
            ->count();

        $urut = $terpakai + 1;

        $segmen = array_values(array_filter([
            $cfg['prefix'],
            $kodeCabang,
            $pakaiDepartment ? $this->resolveDepartmentCode($document->department_id) : null,
            $sekarang->format('y'),
            self::ROMAN_MONTHS[(int) $sekarang->format('n')],
        ]));

        do {
            $nomor = implode('/', $segmen) . sprintf('/%03d', $urut);

            $ada = $kelas::withTrashed()
                ->where($cfg['kolom'], $nomor)
                ->exists();

            if ($ada) {
                $urut++;
            }
        } while ($ada);

        return $nomor;
    }

    /*
    |--------------------------------------------------------------------------
    | Helper
    |--------------------------------------------------------------------------
    | Bila kode tidak ditemukan, dipakai penanda agar nomor tetap terbentuk
    | dan kejanggalannya langsung terlihat -- lebih baik daripada gagal
    | menyimpan dokumen atau menghasilkan nomor dengan segmen kosong.
    |--------------------------------------------------------------------------
    */

    private function resolveBranchCode($branch): string
    {
        return $this->normalizeCode(
            DB::table('cabang')->where('id', (int) $branch)->value('inisial_cabang'),
        );
    }

    private function resolveDepartmentCode($departmentId): string
    {
        return $this->normalizeCode(
            DB::table('departments')->where('id', (int) $departmentId)->value('kode'),
        );
    }

    private function normalizeCode($code, string $fallback = 'NA'): string
    {
        $code = strtoupper(trim((string) $code));

        if ($code === '') {
            return $fallback;
        }

        /*
        | Garis miring adalah pemisah segmen nomor, jadi tidak boleh muncul
        | di dalam kode.
        */
        return str_replace('/', '-', $code);
    }
}
