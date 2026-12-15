<?php

namespace App\Models;

use App\Models\Concerns\HasRevisions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/*
|--------------------------------------------------------------------------
| Pengisian kembali plafon petty cash
|--------------------------------------------------------------------------
| Diajukan ADH, disetujui Kacab, lalu Finance di HO. Sesudah disetujui penuh,
| buku mutasi mencatat satu baris TOPUP dan saldo kembali ke plafon.
|
| Tidak ada tahap pencairan terpisah seperti pada petty cash. Alasannya:
| di petty cash, persetujuan dan keluarnya uang dikerjakan orang yang berbeda
| pada waktu yang berbeda; di sini yang menyetujui terakhir adalah Finance
| yang juga mengirim uangnya, jadi satu tindakan.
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
    | Disebut di satu tempat karena pembacanya ada tiga yang berjauhan:
    | indeks unik parsial di basis data, peringatan saldo rendah di perintah
    | terjadwal, dan keadaan plafon yang dibaca formulir. Ketiganya harus
    | sepakat; yang satu lupa diperbarui akan membuka celah top up ganda
    | tanpa satu pun galat yang terlihat.
    |
    | NEED REVISION ikut di sini, dan itu pokoknya: dokumen yang sedang
    | direvisi justru sedang menunggu dikerjakan, bukan sudah selesai.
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
