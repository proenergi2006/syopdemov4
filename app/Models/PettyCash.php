<?php

namespace App\Models;

use App\Models\Concerns\HasRevisions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/*
|--------------------------------------------------------------------------
| Petty Cash
|--------------------------------------------------------------------------
| Formulir yang dibuat PEMOHON atas claim-claim miliknya sendiri, untuk
| mengambil uangnya dari kas kecil cabang. Isinya bukan rincian yang diketik,
| melainkan claim-claim miliknya yang sudah disetujui dan sudah diterima.
|
| RECEIVED dipisahkan dari APPROVED dengan alasan yang sama seperti pada FPU:
| persetujuan adalah izin, penerimaan uang adalah uangnya benar-benar keluar
| dari kas. Dan di sini pemisahan itu punya akibat tambahan -- SALDO KAS KECIL
| BARU TERPOTONG SAAT PEMOHON MENYATAKAN UANGNYA DITERIMA, bukan saat
| disetujui.
|
| Yang menekan tombolnya pemohon itu sendiri, bukan pemegang kas kecil. Itu
| bukan kelonggaran: uang tunai berpindah tangan di cabang tanpa melewati
| sistem, dan satu-satunya orang yang bisa menyatakan ia sudah menerimanya
| adalah orang yang menerimanya. Pertanggungjawabannya pun jatuh ke sana.
|--------------------------------------------------------------------------
*/
class PettyCash extends Model
{
    use HasFactory, HasRevisions, SoftDeletes;

    protected $table = 'petty_cashes';

    protected $fillable = [
        'petty_cash_number',
        'date',
        'subject',
        'branch',
        'department_id',
        'petty_cash_ceiling_id',
        'total_amount',
        'notes',
        'status',
        'revision_count',

        'created_by',
        'claim_requester_id',
        'updated_by',

        'submitted_by',
        'submitted_at',

        'requester_signed_by',
        'requester_signature_path',
        'requester_signed_at',

        'final_approved_by',
        'final_approved_at',

        'rejected_by',
        'rejected_at',
        'rejection_notes',

        'cancelled_by',
        'cancelled_at',
        'cancellation_notes',

        'received_by',
        'received_at',
        'receipt_notes',
    ];

    protected $casts = [
        'date' => 'date',
        'department_id' => 'integer',
        'petty_cash_ceiling_id' => 'integer',
        'total_amount' => 'decimal:2',

        'submitted_at' => 'datetime',
        'requester_signed_at' => 'datetime',
        'final_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'received_at' => 'datetime',
        'revision_count' => 'integer',
    ];

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_IN_PROGRESS = 'IN PROGRESS';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_RECEIVED = 'RECEIVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';

    /*
    | Dikembalikan approver untuk diperbaiki pemohonnya. Nilainya sama persis
    | dengan FPU, Claim, Realisasi, dan Perdin -- DocumentRevisionService
    | menulis status ini lewat konstanta modelnya, dan satu modul yang
    | mengejanya lain akan tersimpan dengan status yang tidak dikenali
    | saringan status mana pun.
    */
    public const STATUS_NEED_REVISION = 'NEED REVISION';

    /*
    |--------------------------------------------------------------------------
    | Yang ikut dipotret saat dikembalikan
    |--------------------------------------------------------------------------
    | Bawaan trait-nya ['items', 'attachments']. Petty cash tidak punya item:
    | isinya DAFTAR CLAIM, dan itulah satu-satunya yang benar-benar diketik
    | pemohon di sini -- perihal dan tanggal ada di header.
    |
    | activeClaimLinks, bukan claimLinks: tautan yang sudah dilepas bukan lagi
    | isi dokumennya, dan memotretnya akan membuat daftar perubahan revisi
    | memuat claim yang justru sengaja dikeluarkan pada putaran sebelumnya.
    |--------------------------------------------------------------------------
    */
    public function revisionSnapshotRelations(): array
    {
        return ['activeClaimLinks', 'attachments'];
    }

    /*
    |--------------------------------------------------------------------------
    | Apa yang mengenali satu baris claim
    |--------------------------------------------------------------------------
    | claim_id, BUKAN kunci utama barisnya.
    |
    | syncClaims() menulis ulang seluruh tautannya setiap kali dokumennya
    | disimpan, jadi id baris pivotnya berganti pada setiap penyimpanan.
    | Memasangkan potret menurut id itu membuat dokumen yang hanya ditambahi
    | satu claim terbaca sebagai "seluruh claim dihapus, seluruh claim
    | ditambah" -- daftar perubahan yang benar secara teknis dan tidak
    | menjawab satu pun pertanyaan approver yang membacanya.
    |
    | claim_id tetap sama selama claim-nya sama, dan itulah yang dicari
    | pembacanya: claim mana yang masuk, mana yang keluar, mana yang
    | nominalnya bergeser.
    |--------------------------------------------------------------------------
    */
    public function revisionSnapshotRowKey(string $relasi): ?string
    {
        /*
        | Relasi lain tetap dikenali kunci utamanya, sama seperti bawaan
        | trait-nya. Ditulis ulang di sini, bukan dipanggil lewat parent::,
        | sebab yang ditimpa adalah method dari trait -- bukan dari induk
        | kelas, dan parent:: di situ menunjuk ke Model yang tidak memilikinya.
        */
        return $relasi === 'activeClaimLinks' ? 'claim_id' : $this->getKeyName();
    }

    /*
    |--------------------------------------------------------------------------
    | Area approval
    |--------------------------------------------------------------------------
    | Sama persis dengan Claim dan FPU, supaya satu master approval flow tetap
    | berlaku dan tidak ada modul yang memakai pengertian "HO" sendiri.
    |--------------------------------------------------------------------------
    */
    public const HO_BRANCH_ID = 1;

    public function getApprovalAreaType(): string
    {
        return (string) $this->branch === (string) self::HO_BRANCH_ID
            ? 'HO'
            : 'CABANG';
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * Pasangan dengan claim, termasuk yang sudah dilepas.
     *
     * Yang dipakai menghitung total dan memotong plafon adalah yang BELUM
     * dilepas -- lihat activeClaims().
     */
    public function claimLinks()
    {
        return $this->hasMany(PettyCashClaim::class, 'petty_cash_id');
    }

    public function activeClaimLinks()
    {
        return $this->claimLinks()->whereNull('released_at');
    }

    /**
     * Kapan dokumennya ditutup, atau null bila masih berjalan.
     *
     * Ditolak dan dibatalkan diperlakukan sama persis: keduanya menghentikan
     * dokumennya dan melepas claim-claimnya, dan tidak ada satu pun pembaca
     * yang perlu membedakan keduanya.
     */
    public function closedAt(): ?Carbon
    {
        return $this->rejected_at ?? $this->cancelled_at;
    }

    /**
     * Tautan claim yang MENYUSUN dokumen ini, siap ditampilkan.
     *
     * Pada dokumen yang masih berjalan: yang belum dilepas, sama seperti
     * activeClaimLinks. Pada dokumen yang sudah ditutup: ditambah yang
     * dilepas OLEH penutupan itu -- yaitu isinya sesaat sebelum berhenti.
     *
     * Yang dilepas lebih awal, sewaktu dokumennya disunting, tetap di luar:
     * claim yang dicoret dari pilihan memang bukan bagian dari dokumennya.
     *
     * Dipakai layar dan cetakan, BUKAN perhitungan. Yang memotong plafon dan
     * menjumlah nominal tetap activeClaimLinks -- claim yang sudah dilepas
     * tidak boleh ikut membebani kas kecil mana pun.
     */
    public function displayClaimLinks()
    {
        return $this->claimLinks()->where(function ($q): void {
            $q->whereNull('petty_cash_claims.released_at')
                ->orWhereRaw(
                    'petty_cash_claims.released_at >= ('
                    . 'select coalesce(induk.rejected_at, induk.cancelled_at) '
                    . 'from petty_cashes induk '
                    . 'where induk.id = petty_cash_claims.petty_cash_id'
                    . ')',
                );
        });
    }

    public function claims()
    {
        return $this->belongsToMany(Claim::class, 'petty_cash_claims', 'petty_cash_id', 'claim_id')
            ->withPivot(['amount', 'released_at'])
            ->withTimestamps();
    }

    public function approvals()
    {
        return $this->hasMany(PettyCashApproval::class, 'petty_cash_id');
    }

    public function attachments()
    {
        return $this->hasMany(PettyCashAttachment::class, 'petty_cash_id');
    }

    public function ceiling()
    {
        return $this->belongsTo(PettyCashCeiling::class, 'petty_cash_ceiling_id');
    }

    public function branchData()
    {
        return $this->belongsTo(Cabang::class, 'branch', 'id');
    }

    public function departmentData()
    {
        return $this->belongsTo(Department::class, 'department_id', 'id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function finalApprover()
    {
        return $this->belongsTo(User::class, 'final_approved_by');
    }

    public function rejecter()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Pemohon claim-claim di dalamnya.
     *
     * BERBEDA dari creator() sejak PIC boleh mewakilkan: yang membuat dokumen
     * bisa ADH, sementara uangnya milik orang lain. Satu formulir hanya boleh
     * memuat claim SATU pemohon, jadi kolom ini selalu punya jawaban tunggal
     * -- lihat PettyCashService::syncClaims().
     */
    public function claimRequester()
    {
        return $this->belongsTo(User::class, 'claim_requester_id');
    }

    /**
     * Yang menyatakan uangnya sudah diterima.
     *
     * BUKAN selalu pembuat dokumennya, dan bukan selalu pemohonnya: tombolnya
     * dipegang dua orang -- pemohon claim-nya, serta pembuat formulirnya yang
     * boleh mewakilkannya saat pemohon tidak masuk. Kolom ini mencatat yang
     * MANA dari keduanya yang menekannya, dan itulah satu-satunya tempat
     * jawabannya tersimpan.
     *
     * Dahulu selalu pembuat dokumennya. Diubah 14 Desember 2026 atas
     * permintaan. Gerbangnya ada di PettyCashController::bolehTerimaUang(),
     * dan angka badge sidebar mengikuti kedua kolom yang sama.
     *
     * Tetap disimpan terpisah dari claimRequester(): siapa pemohonnya dan
     * kapan uangnya dinyatakan diterima adalah dua hal berbeda, dan yang
     * kedua bisa belum terjadi. Menyimpulkan yang satu dari yang lain berarti
     * kehilangan tanggalnya -- dan kehilangan bedanya antara "sudah diterima"
     * dan "belum".
     */
    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function getEncryptedIdAttribute()
    {
        return Crypt::encryptString($this->id);
    }

    /*
    |--------------------------------------------------------------------------
    | Baris rincian untuk Other Payment
    |--------------------------------------------------------------------------
    | Other Payment mewajibkan tiap dokumen sumbernya punya baris yang bisa
    | dipetakan ke satu akun Accurate -- itulah yang ditandatangani dan yang
    | masuk pembukuan. FPU dan Claim sudah punya items(); petty cash tidak,
    | sebab isinya bukan rincian yang diketik melainkan CLAIM-CLAIM yang
    | dirangkum.
    |
    | SATU BARIS PER ITEM CLAIM, berkelompok menurut claimnya (22 Des 2026).
    |
    | Sebelumnya satu baris per claim. Alasannya waktu itu: yang dibayar kas
    | kecil memang per claim -- itulah satuan yang disetujui dan yang punya
    | nomor. Yang terlewat: satu claim bisa memuat pengeluaran berkategori
    | berbeda-beda, dan dirangkum jadi satu baris ketiganya terpaksa dibebankan
    | ke SATU akun Accurate. Pembukuan yang keliru itu tidak menimbulkan galat
    | apa pun; ia hanya salah diam-diam.
    |
    | Claimnya tidak hilang dari layar: tiap baris membawa group_* , dan layar
    | menampilkannya sebagai kepala kelompok di atas item-itemnya.
    |
    | JALUR MUNDUR, dan kenapa ia harus ada.
    |
    | Nominal claim diambil dari PIVOT, bukan dari total claimnya -- pivot-lah
    | yang menjadi dasar pemotongan plafon, jadi pivot pula yang menjadi dasar
    | pencairannya. Pecahan per item hanya dipakai bila jumlah itemnya memang
    | SAMA dengan pivot itu. Bila claimnya tidak punya item sama sekali, atau
    | jumlahnya berbeda (claim lama yang pernah direvisi), claim itu kembali
    | menjadi satu baris sebesar pivotnya.
    |
    | Tanpa penjaga itu, voucher bisa terbit dengan jumlah baris yang tidak
    | sama dengan nominal dokumennya -- dan di Accurate selisihnya baru
    | ketahuan saat tutup buku.
    |
    | Yang sudah DILEPAS tidak ikut: pasangan petty cash dan claim tidak
    | pernah dihapus, ia dilepas supaya jejaknya tetap ada. Claim yang sudah
    | dilepas bukan lagi bagian dari formulir ini.
    |
    | Bentuk kembaliannya disepakati bersama OtherPaymentSourceRegistry::rincianItem().
    |
    | @return \Illuminate\Support\Collection<int, array<string, mixed>>
    |--------------------------------------------------------------------------
    */
    public function otherPaymentLineItems()
    {
        $this->loadMissing([
            'activeClaimLinks.claim.transactionCategories',
            'activeClaimLinks.claim.transactionCategory',
            'activeClaimLinks.claim.attachments',
            'activeClaimLinks.claim.items.transactionCategory',
        ]);

        return $this->activeClaimLinks
            ->sortBy('id')
            ->values()
            ->flatMap(function (PettyCashClaim $pasangan): array {
                $claim = $pasangan->claim;

                $nomor = trim((string) ($claim->claim_number ?? ''));
                $perihal = trim((string) ($claim->subject ?? ''));
                $nilai = (float) $pasangan->amount;

                /*
                | Keterangan kelompok, dibawa setiap barisnya. Layar memakainya
                | untuk kepala kelompok; pengirim ke Accurate mengabaikannya.
                */
                $kelompok = [
                    'group_key' => (int) $pasangan->id,
                    'group_number' => $nomor !== '' ? $nomor : null,
                    'group_subject' => $perihal !== '' ? $perihal : null,
                    'group_amount' => $nilai,
                ];

                /*
                | Bukti claim yang menempel pada sebuah baris rincian, dan
                | hanya jenis REQUEST.
                |
                | Aturan penyaringnya SAMA PERSIS dengan yang dipakai Other
                | Payment bersumber Claim: petty cash tidak boleh melihat
                | himpunan bukti yang berbeda dari yang dilihat claim yang
                | sama bila ia dicairkan sendirian.
                */
                $bukti = $claim
                    ? $claim->attachments
                        ->filter(fn ($berkas): bool => (bool) ($berkas->claim_item_id ?? null))
                        ->filter(fn ($berkas): bool => strtoupper(
                            trim((string) $berkas->attachment_type),
                        ) === ClaimAttachment::TYPE_REQUEST)
                    : collect();

                $item = $claim ? $claim->items->sortBy('id')->values() : collect();

                $jumlahItem = round(
                    $item->sum(fn ($satu): float => (float) $satu->amount),
                    2,
                );

                /* Lihat "JALUR MUNDUR" di atas. */
                if ($item->isEmpty() || $jumlahItem !== round($nilai, 2)) {
                    return [array_merge($kelompok, [
                        'key' => (int) $pasangan->id,
                        'date' => $claim?->date,

                        'description' => trim(
                            $nomor . ($perihal !== '' ? ' - ' . $perihal : ''),
                        ) ?: '-',

                        /* Tidak berkuantitas, sama seperti baris Claim. */
                        'qty' => null,
                        'unit_price' => null,

                        'amount' => $nilai,

                        'category' => $claim && method_exists($claim, 'transactionCategoryLabel')
                            ? $claim->transactionCategoryLabel()
                            : ($claim->transactionCategory->name ?? null),

                        'attachments' => $bukti->values(),
                    ])];
                }

                $perItem = $bukti->groupBy(fn ($berkas): int => (int) $berkas->claim_item_id);

                return $item
                    ->map(fn ($satu): array => array_merge($kelompok, [
                        'key' => (int) $satu->getKey(),

                        'date' => $satu->date ?: $claim?->date,

                        'description' => trim((string) $satu->description) ?: '-',

                        'qty' => null,
                        'unit_price' => null,

                        'amount' => (float) $satu->amount,

                        /*
                        | Kategori ITEMnya, bukan himpunan milik claim.
                        | Inilah yang membuat pemecahan ini ada gunanya:
                        | kategori yang berbeda boleh dibebankan ke akun yang
                        | berbeda.
                        */
                        'category' => $satu->transactionCategory->name ?? null,

                        'attachments' => collect($perItem->get($satu->getKey(), collect()))->values(),
                    ]))
                    ->all();
            });
    }

    /**
     * Seluruh bukti baris, sudah rata.
     *
     * Dipakai OtherPaymentSourceRegistry::lampiranBaris() -- yaitu oleh unggahan ke
     * Accurate dan oleh cetakan gabungan. Dibentuk dari otherPaymentLineItems() supaya
     * himpunannya tidak mungkin berbeda dari yang tampil di layar.
     *
     * @return \Illuminate\Support\Collection
     */
    public function otherPaymentLineAttachments()
    {
        return $this->otherPaymentLineItems()
            ->flatMap(fn (array $baris) => $baris['attachments'])
            ->values();
    }
}