<?php

namespace App\Services\OtherPayment;

use App\Models\OtherPayment;
use App\Support\DocumentNumberLock;

/*
|--------------------------------------------------------------------------
| Penomoran Other Payment
|--------------------------------------------------------------------------
| PC/{tahun 2 angka}/{bulan romawi}/{urut 3 digit} -- contoh PC/26/XII/001.
|
| DERETNYA DIRESET TIAP BULAN, bukan tiap tahun seperti modul lain. Itu
| permintaan Finance dan konsekuensinya satu: bulan dan tahun sama-sama ikut
| menyusun kunci deretnya, sebab deret yang lebih kasar daripada nomornya
| membuat dua pengajuan di bulan berbeda sama-sama menghitung satu deret dan
| sama-sama memperoleh angka yang sama.
|
| TANPA CABANG DAN TANPA DEPARTMENT, berbeda dari PC/{cabang}/{dept}/...
| milik Petty Cash. Other Payment terbit di satu meja -- PIC di HO -- dan
| dokumen sumbernya boleh datang dari cabang mana pun. Segmen cabang di sini
| hanya akan menyebut meja yang menerbitkannya, bukan asal uangnya, dan itu
| keterangan yang menyesatkan.
|
| NOMORNYA TERBIT SAAT SIMPAN PERTAMA, bukan saat diajukan. Tidak ada nomor
| DRAFT/... sementara seperti di FPU, Claim, dan Top Up.
|
| Akibatnya draft yang dibatalkan meninggalkan lubang di deret: PC/26/XII/002
| bisa tidak pernah ada sementara 001 dan 003 ada. Itu disengaja dan sudah
| diputuskan. Nomor yang pernah terbit memang dipakai Finance untuk menandai
| berkas fisik sejak hari pertama, dan nomor yang berganti setelah berkasnya
| ditandai jauh lebih merepotkan daripada deret yang berlubang.
|
| NOMOR YANG PERNAH TERBIT TIDAK PERNAH DIPAKAI ULANG. Indeks parsial
| other_payments_other_payment_number_unique memang MEMBOLEHKAN nomor kembar
| bila salah satunya sudah ditolak, dibatalkan, atau dihapus -- itu keputusan
| lama, dari zaman nomornya diketik orang dan nomor yang telanjur hangus
| perlu bisa dipakai ulang. Generator ini sengaja tidak memanfaatkan
| kelonggaran itu: nomornya sudah ikut terbang ke Accurate dan ke email
| approver sejak draft disimpan, jadi dua dokumen bernomor sama membuat
| penelusurannya mustahil, betapapun salah satunya sudah mati.
|--------------------------------------------------------------------------
*/
class OtherPaymentNumberService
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
     * Nomor berikutnya untuk bulan berjalan.
     *
     * WAJIB dipanggil di dalam transaksi -- DocumentNumberLock menolak di
     * luar transaksi, sebab kuncinya terlepas seketika dan tidak mencegah
     * apa pun.
     */
    public function generate(): string
    {
        $sekarang = now();

        $tahun = $sekarang->format('y');
        $bulan = self::ROMAN_MONTHS[(int) $sekarang->format('n')];

        /*
        | Sepersis susunan nomornya: per tahun DAN per bulan.
        */
        DocumentNumberLock::acquire('other_payment', 'final', $tahun, $bulan);

        $awalan = sprintf('PC/%s/%s/', $tahun, $bulan);

        $urut = $this->urutBerikutnya($awalan);

        /*
        | Sabuk kedua. Nomor yang diketik tangan sebelum generator ini ada
        | bisa saja memakai pola yang sama dengan ekor yang tidak kami duga,
        | dan nomor hasil hitungan di atas tetap harus terbukti bebas sebelum
        | dikembalikan.
        */
        do {
            $nomor = $awalan . sprintf('%03d', $urut);

            $ada = OtherPayment::withTrashed()
                ->where('other_payment_number', $nomor)
                ->exists();

            if ($ada) {
                $urut++;
            }
        } while ($ada);

        return $nomor;
    }

    /**
     * Angka urut tertinggi yang sudah terpakai pada awalan ini, ditambah satu.
     *
     * Dibaca dari NOMORNYA, bukan dari jumlah baris.
     *
     * Menghitung baris (count() + 1) ikut turun begitu satu dokumen benar-benar
     * hilang dari tabel, dan nomor yang sudah pernah terbit akan terbit lagi.
     * Angka tertinggi tidak pernah turun.
     */
    private function urutBerikutnya(string $awalan): int
    {
        $nomor = OtherPayment::withTrashed()
            ->where('other_payment_number', 'LIKE', $awalan . '%')
            ->pluck('other_payment_number');

        $tertinggi = 0;

        foreach ($nomor as $satu) {
            $ekor = substr((string) $satu, strlen($awalan));

            /*
            | Hanya ekor yang seluruhnya angka. Nomor yang kebetulan berawalan
            | sama tapi berlanjut dengan segmen lain -- misalnya
            | PC/26/XII/001/REV -- bukan anggota deret ini.
            */
            if (preg_match('/^\d+$/', $ekor) === 1) {
                $tertinggi = max($tertinggi, (int) $ekor);
            }
        }

        return $tertinggi + 1;
    }
}
