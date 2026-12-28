<?php

namespace App\Services\FundRequest;

use App\Models\Claim;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/*
|--------------------------------------------------------------------------
| Satu blok cetakan Claim, siap disisipkan ke cetakan gabungan mana pun
|--------------------------------------------------------------------------
| Dua modul menggabungkan Claim ke dalam cetakannya -- Other Payment
| mencairkannya, Petty Cash merangkumnya -- dan keduanya membutuhkan blok
| yang sama persis: badan cetakan claim, gayanya, nomornya, dan seluruh
| data yang dituntut badan itu.
|
| Berdiri sendiri, bukan menumpang salah satu modulnya. Yang menumpang akan
| disalin saat modul kedua membutuhkannya, dan dua salinan sebuah blok
| cetakan berarti satu kolom yang dirapikan di satu tempat diam-diam
| tertinggal di tempat lain -- persis jenis selisih yang tidak terlihat
| sampai ada yang membandingkan dua berkas PDF di atas meja.
|
| LAMPIRANNYA MENEMPEL PADA CLAIM-NYA SENDIRI, bukan dikumpulkan di
| belakang dokumen induknya. Dengan begitu tiap bagian tetap lengkap bila
| kelak dipisahkan, dan tidak ada kuitansi yang tercetak dua kali.
|--------------------------------------------------------------------------
*/
class ClaimPrintBlock
{
    public function __construct(
        private readonly PrintAttachmentCollector $lampiran,
    ) {
    }

    /**
     * @return array{style: string, body: string, number: string, data: array<string, mixed>}
     */
    public function susun(Claim $claim, bool $denganLampiran): array
    {
        $claim->loadMissing([
            'branchData:id,nama_cabang,inisial_cabang',
            'departmentData:id,kode,nama',
            'transactionCategory:id,code,name',
            'items.transactionCategory:id,name',
            'creator:id,name',
            'submitter:id,name',
            'approvals',
        ]);

        $total = (float) ($claim->total_amount ?: $claim->items->sum(fn ($i) => (float) ($i->amount ?? 0)));

        $berkas = $denganLampiran
            ? $this->pilahLampiran(new Collection($claim->loadMissing('attachments')->attachments ?? []))
            : ['pages' => [], 'others' => []];

        return [
            'style' => 'claim-styles',
            'body' => 'claim-body',
            'number' => (string) $claim->claim_number,

            'data' => [
                'claim' => $claim,
                'totalAmount' => $total,
                'terbilang' => RupiahWords::of($total),
                'requester' => $this->pemohon($claim),
                'approvers' => $this->penyetuju($claim->approvals),
                'attachmentPages' => $berkas['pages'],
                'attachmentOthers' => $berkas['others'],
            ],
        ];
    }

    /**
     * @return array{pages: array<int, mixed>, others: array<int, mixed>}
     */
    private function pilahLampiran(Collection $berkas): array
    {
        $terpilah = $this->lampiran->collect($berkas, [
            'REQUEST' => 'Lampiran Pengajuan',
            'RECEIPT' => 'Lampiran Penerimaan',
            'PAYMENT' => 'Bukti Pembayaran',
            'DISBURSEMENT' => 'Bukti Pencairan',
        ]);

        return [
            'pages' => $this->lampiran->paginate($terpilah['images']),
            'others' => $terpilah['others'],
        ];
    }

    /**
     * Blok tanda tangan "Dibuat Oleh".
     */
    private function pemohon(Claim $claim): object
    {
        return (object) [
            'name' => $claim->submitter?->name ?? $claim->creator?->name ?? '-',
            'signature_file' => $this->berkasTandaTangan($claim->requester_signature_path ?? null),
            'signed_at' => $claim->requester_signed_at ?? $claim->submitted_at ?? null,
        ];
    }

    /**
     * Blok tanda tangan "Disetujui Oleh".
     *
     * Hanya baris yang benar-benar APPROVED. Baris SKIPPED pada mode ANY
     * tidak pernah ditandatangani siapa pun, dan mencetaknya sebagai kolom
     * kosong terbaca seperti persetujuan yang belum diberikan.
     */
    private function penyetuju(?EloquentCollection $approvals): Collection
    {
        return (new Collection($approvals ?? []))
            ->filter(
                fn ($baris): bool => strtoupper(trim((string) $baris->status)) === 'APPROVED',
            )
            ->sortBy(
                fn ($baris): string => sprintf(
                    '%010d-%010d',
                    (int) $baris->step_order,
                    (int) $baris->id,
                ),
            )
            ->map(fn ($baris): object => (object) [
                'label' => $baris->label ?: 'Penyetuju',
                'name' => $baris->approver_name_snapshot ?? '-',
                'signature_file' => $this->berkasTandaTangan($baris->signature_path ?? null),
                'signed_at' => $baris->approved_at ?? $baris->signed_at ?? null,
            ])
            ->values();
    }

    /**
     * Path yang bisa dibaca DomPDF.
     *
     * DomPDF membaca berkas dari disk, bukan lewat URL -- gambar yang
     * dirujuk dengan tautan http akan diam-diam tidak tergambar.
     */
    private function berkasTandaTangan(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        return storage_path('app/public/' . ltrim($path, '/'));
    }
}
