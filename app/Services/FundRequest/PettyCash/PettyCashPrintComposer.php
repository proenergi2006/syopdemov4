<?php

namespace App\Services\FundRequest\PettyCash;

use App\Models\Claim;
use App\Models\PettyCash;
use App\Services\FundRequest\ClaimPrintBlock;

/*
|--------------------------------------------------------------------------
| Menyusun cetakan gabungan Petty Cash
|--------------------------------------------------------------------------
| Petty cash adalah dokumen RANGKUMAN: ia tidak menerangkan satu pun
| pengeluaran, hanya menyebut nomor claim dan nominalnya. Yang memeriksanya
| -- apalagi yang menandatanganinya basah saat uangnya diserahkan -- perlu
| melihat claim-claim itu sendiri: untuk apa uangnya, siapa yang menyetujui,
| dan notanya mana.
|
| SUSUNANNYA SELALU SAMA: rangkumannya di atas, claim-claimnya menyusul
| sesuai urutan pemasangannya di formulir. Berkas yang tersusun berbeda
| tergantung dari mana dicetak tidak bisa dibandingkan dan sulit diarsipkan.
|
| URUTANNYA DIAMBIL DARI petty_cash_claims.id, sama persis dengan rincian di
| halaman pertamanya dan dengan layar detailnya. Daftar yang berbeda urutan
| dari tabel di atasnya memaksa pembacanya mencocokkan nomor satu per satu.
|
| TIAP CLAIM MEMBAWA LAMPIRANNYA SENDIRI, tepat di belakangnya -- aturan
| yang sama dengan cetakan gabungan Other Payment. Dengan begitu tiap bagian
| tetap lengkap bila kelak dipisahkan, dan tidak ada kuitansi yang tercetak
| dua kali.
|--------------------------------------------------------------------------
*/
class PettyCashPrintComposer
{
    public function __construct(
        private readonly ClaimPrintBlock $penyusunClaim,
    ) {
    }

    /**
     * Satu blok cetakan per claim di dalam dokumen ini, siap di-include blade.
     *
     * displayClaimLinks, bukan activeClaimLinks -- sama dengan yang dipakai
     * halaman pertamanya, supaya kertas dan layar tidak bisa berselisih.
     *
     * @return array<int, array{style: string, body: string, number: string, data: array<string, mixed>}>
     */
    public function blokClaim(PettyCash $pettyCash, bool $denganLampiran): array
    {
        $pettyCash->loadMissing('displayClaimLinks');

        $urutan = $pettyCash->displayClaimLinks
            ->sortBy('id')
            ->pluck('claim_id')
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values();

        if ($urutan->isEmpty()) {
            return [];
        }

        /*
        | CLAIM-NYA DIAMBIL UTUH DI SINI, bukan dipakai dari relasi yang
        | kebetulan sudah termuat.
        |
        | Pemanggilnya memuat claim dengan kolom secukupnya untuk rincian di
        | halaman pertama -- nomor, tanggal, perihal, kategori. Badan cetakan
        | claim menuntut jauh lebih banyak: branch dan department_id untuk
        | kedua relasinya, status, submitted_by, created_by, total_amount.
        |
        | Model yang kolomnya dipangkas TIDAK melempar galat saat kolom yang
        | hilang dibaca: ia menjawab null, relasinya ikut null, dan
        | cetakannya keluar dengan "Informasi Pengajuan" yang separuh berisi
        | tanda hubung -- tanpa satu baris pun di log. Itu persis yang
        | terjadi pada cetakan gabungan pertama.
        |
        | Diambil ulang satu kueri untuk seluruh claim-nya, bukan satu per
        | satu di dalam gelung.
        */
        $claim = Claim::query()
            ->whereIn('id', $urutan->all())
            ->get()
            ->keyBy('id');

        $blok = [];

        foreach ($urutan as $id) {
            $satu = $claim->get($id);

            if (!$satu) {
                /*
                | Claim-nya sudah tidak ada. Dilewati diam-diam, bukan
                | menggagalkan seluruh cetakan: rangkumannya sendiri tetap
                | sah dan tetap perlu dicetak, dan nomor claim yang hilang
                | itu tetap tercantum di rincian halaman pertamanya.
                */
                continue;
            }

            $blok[] = $this->penyusunClaim->susun($satu, $denganLampiran);
        }

        return $blok;
    }
}
