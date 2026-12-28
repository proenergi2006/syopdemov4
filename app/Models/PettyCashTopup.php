<?php

namespace App\Models;

use App\Models\Concerns\HasRevisions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/*
|--------------------------------------------------------------------------
| Pengisian kembali plafon petty cash
|--------------------------------------------------------------------------
| Diajukan ADH, disetujui Kacab, lalu Finance di HO.
|
| SALDO PLAFON TIDAK DIISI DI SINI. Persetujuan top up berhenti pada
| "disetujui"; buku mutasi baru mencatat baris TOPUP ketika Jurnal Umum atas
| dokumen ini disetujui penuh. Alasannya akuntansi: kas kecil benar-benar
| terisi saat jurnalnya terbit, bukan saat pengajuannya disetujui.
|
| credited_at menandai sudah atau belumnya pengisian itu. Selama ia NULL,
| dokumen yang sudah APPROVED tetap memegang jatah "satu top up berjalan per
| plafon" -- lihat scopeBerjalan() dan migrasi 2026_12_16_100000.
|
| amount DIBEKUKAN saat diajukan dan tidak dihitung ulang -- lihat keterangan
| di migrasi 2026_11_04_100200 untuk alasannya dan akibatnya.
|--------------------------------------------------------------------------
*/
class PettyCashTopup extends Model
{
    use HasFactory, HasRevisions, SoftDeletes;

    protected $table = 'petty_cash_topups';

    protected $fillable = [
        'topup_number',
        'date',

        /*
        | Rentang tanggal yang jadi DASAR pengajuan: petty cash yang uangnya
        | diterima di antara keduanya. Lihat migrasinya -- yang direkam hanya
        | rentangnya, bukan daftar dokumennya.
        */
        'basis_from',
        'basis_to',

        'subject',
        'branch',
        'department_id',
        'petty_cash_ceiling_id',
        'ceiling_amount',
        'balance_before',
        'amount',
        'notes',
        'status',
        'revision_count',

        'created_by',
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

        /*
        | Jam dan pelaku pengisian saldo plafon. Distempel saat Jurnal Umum
        | atas dokumen ini disetujui penuh, bukan saat top up-nya disetujui.
        */
        'credited_by',
        'credited_at',
    ];

    protected $casts = [
        'date' => 'date',
        'basis_from' => 'date',
        'basis_to' => 'date',
        'department_id' => 'integer',
        'petty_cash_ceiling_id' => 'integer',
        'ceiling_amount' => 'decimal:2',
        'balance_before' => 'decimal:2',
        'amount' => 'decimal:2',

        'submitted_at' => 'datetime',
        'requester_signed_at' => 'datetime',
        'final_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'credited_at' => 'datetime',
        'revision_count' => 'integer',
    ];

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_IN_PROGRESS = 'IN PROGRESS';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';

    /*
    | Dikembalikan approver untuk diperbaiki pemohonnya.
    |
    | Nilainya sama persis dengan FPU, Claim, Realisasi, Perdin, dan Petty
    | Cash -- DocumentRevisionService menulis status ini lewat konstanta
    | modelnya, dan satu modul yang mengejanya lain akan tersimpan dengan
    | status yang tidak dikenali saringan status mana pun.
    */
    public const STATUS_NEED_REVISION = 'NEED REVISION';

    public const HO_BRANCH_ID = 1;

    /*
    |--------------------------------------------------------------------------
    | Status yang masih "berjalan"
    |--------------------------------------------------------------------------
    | Belum selesai nasibnya, jadi masih MEMEGANG jatah satu top up per
    | plafon. Yang sudah disetujui penuh, ditolak, atau dibatalkan tidak lagi
    | menghalangi.
    |
    | NEED REVISION ikut di sini, dan itu pokoknya: dokumen yang sedang
    | direvisi justru sedang menunggu dikerjakan, bukan sudah selesai.
    |
    | TIDAK LENGKAP DENGAN SENDIRINYA. Sejak pengisian saldo dipindahkan ke
    | Jurnal Umum, dokumen APPROVED yang jurnalnya belum terbit juga masih
    | memegang jatahnya. Keadaan itu tidak bisa dinyatakan sebagai daftar
    | status, jadi yang berhak dipakai sebagai penjaga adalah scopeBerjalan()
    | di bawah -- daftar ini hanya salah satu bahannya.
    |
    | @return array<int, string>
    */
    public static function statusBerjalan(): array
    {
        return [
            self::STATUS_DRAFT,
            self::STATUS_IN_PROGRESS,
            self::STATUS_NEED_REVISION,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Masih memegang jatah "satu top up berjalan per plafon"
    |--------------------------------------------------------------------------
    | Bentuknya WAJIB sama persis dengan predikat indeks parsial
    | petty_cash_topups_running_unique. Keduanya menjawab pertanyaan yang
    | sama; yang satu menolak di basis data, yang satu menjelaskannya lebih
    | dulu di layar. Berbeda sedikit saja, layar akan mempersilakan menyimpan
    | sesuatu yang kemudian ditolak dengan pesan yang tidak bisa dibaca
    | siapa pun.
    |
    | Dua hal yang dicakup:
    |   - status yang nasibnya belum selesai (statusBerjalan), DAN
    |   - APPROVED yang saldonya belum diisi -- jurnalnya belum terbit, jadi
    |     kekurangan yang sama masih menganga dan top up kedua akan dihitung
    |     dari angka yang sama persis.
    */
    public function scopeBerjalan(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereIn('status', self::statusBerjalan())
                ->orWhere(function (Builder $r): void {
                    $r->where('status', self::STATUS_APPROVED)
                        ->whereNull('credited_at');
                });
        });
    }

    /**
     * Saldo plafon sudah pernah diisi dari dokumen ini.
     */
    public function sudahMengisiSaldo(): bool
    {
        return $this->credited_at !== null;
    }

    /*
    |--------------------------------------------------------------------------
    | Yang ikut dipotret saat dikembalikan
    |--------------------------------------------------------------------------
    | Bawaan trait-nya ['items', 'attachments']. Top up tidak punya keduanya:
    | nominalnya dihitung sistem, dan tidak ada berkas yang dilampirkan.
    |
    | Yang benar-benar diketik pemohon hanyalah tanggal, perihal, dan catatan
    | -- ketiganya di header, dan header selalu ikut dipotret. Daftar kosong
    | di sini berarti potretnya memuat persis itu, tanpa relasi yang tidak
    | ada yang kemudian terbaca sebagai kesalahan.
    */
    public function revisionSnapshotRelations(): array
    {
        return [];
    }

    /*
    |--------------------------------------------------------------------------
    | Angka yang BUKAN ketikan pemohon
    |--------------------------------------------------------------------------
    | Ketiganya turunan, bukan isian: ceiling_amount disalin dari master
    | plafon, balance_before dibaca dari buku mutasi, dan amount adalah
    | selisih keduanya.
    |
    | Ikut terekam, daftar perubahan setiap revisi akan dipenuhi baris seperti
    | "balance_before: 4.415.310 -> 3.980.000" -- yang berubah karena ada
    | PENCAIRAN di sela-selanya, perbuatan orang lain di dokumen lain. Pemohon
    | akan terbaca mengubah angka yang tidak pernah bisa ia sentuh, dan yang
    | benar-benar ia perbaiki -- tanggal, perihal, catatan -- tenggelam di
    | antaranya.
    |
    | @return array<int, string>
    */
    public function revisionSnapshotSkip(): array
    {
        return ['ceiling_amount', 'balance_before', 'amount'];
    }

    public function getApprovalAreaType(): string
    {
        return (string) $this->branch === (string) self::HO_BRANCH_ID
            ? 'HO'
            : 'CABANG';
    }

    public function approvals()
    {
        return $this->hasMany(PettyCashTopupApproval::class, 'petty_cash_topup_id');
    }

    public function ceiling()
    {
        return $this->belongsTo(PettyCashCeiling::class, 'petty_cash_ceiling_id');
    }

    /*
    | Bukti pendukung pengajuan. Diurutkan dari yang paling lama supaya
    | susunannya di layar sama dengan urutan diunggahnya -- tanpa orderBy,
    | PostgreSQL tidak menjanjikan urutan apa pun, dan daftar yang berubah
    | susunan tiap kali dimuat membuat orang mengira ada yang berganti.
    */
    public function attachments()
    {
        return $this->hasMany(PettyCashTopupAttachment::class, 'petty_cash_topup_id')
            ->orderBy('id');
    }

    /*
    | Dokumen petty cash yang menjadi dasar top up ini.
    |
    | SELURUH barisnya, yang sudah dilepas sekalian -- detail top up yang
    | ditolak harus tetap bisa menyebut dokumen apa saja yang pernah ia
    | tanggung. Yang menyaring "masih memegang" adalah
    | itemsAktif(), bukan relasi ini.
    */
    public function items()
    {
        return $this->hasMany(PettyCashTopupItem::class, 'petty_cash_topup_id')
            ->orderBy('received_at')
            ->orderBy('id');
    }

    /*
    | Yang masih memegang dokumennya. Syaratnya released_at, bentuk yang sama
    | persis dengan indeks parsial petty_cash_topup_items_document_active_unique.
    */
    public function itemsAktif()
    {
        return $this->items()->whereNull('released_at');
    }

    /*
    |--------------------------------------------------------------------------
    | Jurnal Umum yang MASIH HIDUP atas dokumen ini
    |--------------------------------------------------------------------------
    | Tautannya tidak lewat foreign key: Jurnal Umum menampung beberapa jenis
    | dokumen sumber, jadi yang menunjuk ke sini adalah pasangan
    | (document_type, source_id). Syarat document_type karena itu WAJIB ikut --
    | tanpa ia, source_id 80 akan cocok dengan dokumen apa pun bernomor 80 di
    | modul mana pun.
    |
    | "Masih hidup" = statusnya bukan REJECTED/CANCELLED, syarat yang sama
    | persis dengan indeks parsial journal_vouchers_source_unique. DRAFT ikut
    | dihitung hidup: begitu seseorang menarik top up ini ke Jurnal Umum,
    | dokumennya sudah dipegang pembukuan.
    |
    | Dipakai sebagai relasi, bukan kueri lepas, supaya daftar berisi 100
    | baris cukup membayar satu kueri tambahan -- bukan seratus.
    */
    public function jurnalUmumHidup()
    {
        return $this->hasMany(JournalVoucher::class, 'source_id')
            ->where('document_type', 'PETTY_CASH_TOPUP')
            ->whereNotIn('status', JournalVoucher::STATUS_MELEPAS)
            ->orderByDesc('id');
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

    public function getEncryptedIdAttribute()
    {
        return Crypt::encryptString($this->id);
    }
}
