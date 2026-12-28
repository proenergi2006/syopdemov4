<?php

namespace App\Models;

use App\Models\Concerns\HasRevisions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/*
|--------------------------------------------------------------------------
| Claim
|--------------------------------------------------------------------------
| Kebalikan FPU: uangnya sudah lebih dulu dikeluarkan pemohon, lalu diminta
| penggantiannya. Karena itu tidak ada pencairan di muka dan tidak ada dokumen
| realisasi -- bukti pengeluarannya sudah menempel sejak dokumen dibuat.
|
| PAID dipisahkan dari APPROVED dengan alasan yang sama seperti DISBURSED pada
| FPU: approval hanya menyatakan persetujuan, sedangkan PAID menyatakan uang
| penggantinya benar-benar sudah diterima pemohon.
|--------------------------------------------------------------------------
*/
class Claim extends Model
{
    use HasFactory, HasRevisions, SoftDeletes;

    protected $table = 'claims';

    protected $fillable = [
        'claim_number',
        'date',
        'subject',

        /*
        | Ikut menentukan approval flow, bersama area, department, dan nominal.
        */
        'transaction_category_id',
        'business_trip_id',

        'branch',
        'department_id',
        'total_amount',
        'original_total_amount',
        'amount_revision_notes',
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

        'received_by',
        'received_at',
        'receipt_notes',
        'receipt_reverted_by',
        'receipt_reverted_at',
        'receipt_reversal_notes',
        'scheduled_payment_date',
        'paid_by',
        'paid_at',
        'payment_notes',
    ];

    protected $casts = [
        'revision_count' => 'integer',
        'date' => 'date',
        'department_id' => 'integer',
        'transaction_category_id' => 'integer',
        'business_trip_id' => 'integer',
        'total_amount' => 'decimal:2',
        'original_total_amount' => 'decimal:2',

        'submitted_at' => 'datetime',
        'requester_signed_at' => 'datetime',
        'final_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'received_at' => 'datetime',
        'receipt_reverted_at' => 'datetime',
        'scheduled_payment_date' => 'date',
        'paid_at' => 'datetime',
    ];

    /*
    |--------------------------------------------------------------------------
    | Status
    |--------------------------------------------------------------------------
    */

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_IN_PROGRESS = 'IN PROGRESS';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';

    /*
    | Dikembalikan approver ke pemohon untuk diperbaiki.
    |
    | Statusnya HIDUP, dan justru di situ ia berbeda dari REJECTED yang
    | sudah selesai: dokumennya masih berjalan dan masih akan menjadi
    | uang, hanya sedang ada di tangan pemohonnya.
    |
    | Nomornya sengaja TIDAK dikembalikan ke DRAFT. Dokumen ini sudah
    | pernah beredar; approver yang pernah membukanya harus masih bisa
    | menemukannya dengan nomor yang sama, dan nomor yang dipakai ulang
    | adalah nomor yang menunjuk dua dokumen sekaligus.
    */
    public const STATUS_NEED_REVISION = 'NEED REVISION';
    /*
    | Dokumen sudah disetujui penuh dan berkasnya diterima, tetapi belum
    | tuntas. Tahap antara ini yang membedakan "berkasnya sudah di tangan"
    | dari "uangnya sudah dibayarkan".
    */
    public const STATUS_RECEIVED = 'RECEIVED';

    public const STATUS_PAID = 'PAID';

    /*
    |--------------------------------------------------------------------------
    | Area approval
    |--------------------------------------------------------------------------
    | Cabang ID 1 adalah kantor pusat, selebihnya dianggap cabang -- sama
    | dengan aturan pada FPU sehingga satu master approval flow tetap berlaku.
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

    public function items()
    {
        return $this->hasMany(ClaimItem::class, 'claim_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Petty Cash yang memegang claim ini
    |--------------------------------------------------------------------------
    | Dipakai DocumentChainGuard untuk menentukan boleh tidaknya claim ini
    | dibatalkan. Statusnya SENGAJA tidak disaring di sini -- aturan status
    | mana yang sudah mati tinggal di DocumentChainGuard, satu rumah untuk
    | semua modul.
    |
    | Yang disaring hanya nisannya: petty_cash_claims.released_at terisi saat
    | petty cash-nya dihapus, ditolak, atau dibatalkan, dan sejak saat itu
    | claim ini memang bebas diangkat dokumen berikutnya.
    |
    | hasManyThrough, bukan belongsToMany, karena yang dibutuhkan pemanggilnya
    | adalah kueri atas PettyCash-nya -- nomor dan statusnya ikut disebut di
    | pesan penolakan, dan keduanya ada di sana, bukan di tabel penghubungnya.
    |--------------------------------------------------------------------------
    */
    public function pettyCashHolders()
    {
        return $this->hasManyThrough(
            PettyCash::class,
            PettyCashClaim::class,
            'claim_id',
            'id',
            'id',
            'petty_cash_id',
        )->whereNull('petty_cash_claims.released_at');
    }

    public function attachments()
    {
        return $this->hasMany(ClaimAttachment::class, 'claim_id');
    }

    public function approvals()
    {
        return $this->hasMany(ClaimApproval::class, 'claim_id');
    }

    /**
     * Cabang disimpan sebagai teks -- mengikuti cash_advances.
     */
    /**
     * Perjalanan dinas yang ditagihkan lewat Claim ini.
     *
     * Kosong untuk keterangan transaksi yang tidak menuntut perdin.
     */
    public function businessTrip()
    {
        return $this->belongsTo(BusinessTrip::class, 'business_trip_id');
    }

    public function branchData()
    {
        return $this->belongsTo(Cabang::class, 'branch', 'id');
    }

    public function departmentData()
    {
        return $this->belongsTo(Department::class, 'department_id', 'id');
    }

    /**
     * Keterangan transaksi PENENTU.
     *
     * Satu, dan masih yang memilih jadwal pembayaran -- satu-satunya hal
     * yang memang hanya bisa satu per dokumen. Sejak keterangan transaksi
     * bisa lebih dari satu, ia berisi yang pertama menurut urutan masternya.
     *
     * Berbeda dari FPU, alur approval Claim TIDAK bergantung keterangan
     * transaksi, jadi tidak ada pertanyaan "kategori mana yang menentukan
     * alurnya" di sini.
     */
    public function transactionCategory()
    {
        return $this->belongsTo(
            FundRequestTransactionCategory::class,
            'transaction_category_id',
        );
    }

    /**
     * Himpunan keterangan transaksi yang boleh dipakai baris rinciannya.
     */
    public function transactionCategories()
    {
        return $this->belongsToMany(
            FundRequestTransactionCategory::class,
            'claim_transaction_categories',
            'claim_id',
            'transaction_category_id',
        )->withTimestamps();
    }

    /**
     * Seluruh keterangan transaksinya, siap ditulis apa adanya.
     *
     * Dipakai cetakan. Aturan jatuhnya ke keterangan tunggal -- untuk
     * dokumen yang dibuat sebelum himpunan ini ada -- ditulis sekali di
     * sini, sama seperti pada FPU.
     */
    public function transactionCategoryLabel(): string
    {
        /*
        | Relasi yang sudah dimuat dipakai apa adanya.
        |
        | Tanpa ini, ekspor Excel -- yang memanggil label ini sekali per
        | dokumen -- melahirkan satu kueri per baris daftarnya.
        */
        $himpunan = ($this->relationLoaded('transactionCategories')
            ? $this->transactionCategories
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->pluck('name')
            : $this->transactionCategories()
                ->orderBy('sort_order')
                ->orderBy('fund_request_transaction_categories.id')
                ->pluck('name'))
            ->filter(fn ($nama): bool => trim((string) $nama) !== '');

        if ($himpunan->isNotEmpty()) {
            return $himpunan->implode(', ');
        }

        return trim((string) ($this->transactionCategory?->name ?? '')) ?: '-';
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

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /*
    |--------------------------------------------------------------------------
    | Accessors
    |--------------------------------------------------------------------------
    */

    public function getEncryptedIdAttribute()
    {
        return Crypt::encryptString($this->id);
    }
}
