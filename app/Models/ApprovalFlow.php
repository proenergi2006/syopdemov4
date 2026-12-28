<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApprovalFlow extends Model
{
    use SoftDeletes;

    protected $table = 'approval_flows';

    protected $fillable = [
        'document_type',

        /*
        | Jenis dokumen SUMBER yang alur ini berlaku untuknya. NULL = semua.
        | Hanya dipakai modul yang merangkum dokumen lain (Other Payment,
        | Jurnal Umum), dan hanya saat sakelar modulnya menyala.
        */
        'source_document_type',
        'module_name',
        'area_type',
        'cabang',
        'creator_department_id',
        'all_departments',
        'all_transaction_categories',
        'permission_module_id',

        'name',
        'description',
        'min_amount',
        'max_amount',
        'is_active',

        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'is_active' => 'boolean',
        'all_departments' => 'boolean',
        'all_transaction_categories' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
        'permission_module_id' => 'integer',
    ];

    public const DOCUMENT_TYPE_PO = 'PO';
    public const DOCUMENT_TYPE_PR = 'PR';

    // FPU = Form Pengajuan Uang, modul Pengajuan Dana.
    public const DOCUMENT_TYPE_FPU = 'FPU';

    // Realisasi = pertanggungjawaban atas FPU yang sudah dicairkan.
    public const DOCUMENT_TYPE_REALISASI = 'REALISASI';

    // Claim = penggantian uang yang sudah lebih dulu dikeluarkan pemohon.
    public const DOCUMENT_TYPE_CLAIM = 'CLAIM';

    // Perdin = izin perjalanan dinas, mendahului FPU yang membiayainya.
    public const DOCUMENT_TYPE_PERDIN = 'PERDIN';

    /*
    | Petty cash = pembayaran beberapa claim kecil sekaligus dari kas kecil
    | cabang, dan pengisian kembali kas kecil itu.
    |
    | Keduanya dokumen terpisah dengan alur terpisah: yang pertama diputuskan
    | di cabang, yang kedua harus sampai ke Finance di HO karena uangnya
    | dikirim dari sana.
    */
    public const DOCUMENT_TYPE_PETTY_CASH = 'PETTY_CASH';
    public const DOCUMENT_TYPE_PETTY_CASH_TOPUP = 'PETTY_CASH_TOPUP';

    /*
    | Other Payment = Other Payment, voucher pencairan lewat bank atas FPU
    | atau Claim yang sudah disetujui penuh dan berkasnya sudah diterima.
    |
    | Alurnya terpisah dari dokumen yang diangkatnya, dan itu memang perlu:
    | yang disetujui di sini bukan lagi "layak tidaknya pengeluaran ini"
    | -- itu sudah diputuskan pada FPU/Claim-nya -- melainkan "uangnya boleh
    | keluar dari kas/bank ini sekarang". Dua pertanyaan berbeda, dua meja
    | berbeda.
    */
    public const DOCUMENT_TYPE_OTHER_PAYMENT = 'OTHER_PAYMENT';

    /*
    | Jurnal Umum (General Ledger).
    |
    | Yang diputuskan di sini bukan lagi layak tidaknya pengeluarannya --
    | itu sudah selesai pada dokumen sumbernya -- melainkan boleh tidaknya
    | jurnal ini membukukan dokumen itu. Persetujuan terakhirnya yang
    | mengisi saldo plafon kas kecil.
    */
    public const DOCUMENT_TYPE_JOURNAL_VOUCHER = 'JOURNAL_VOUCHER';

    public const AREA_HO = 'HO';
    public const AREA_CABANG = 'CABANG';

    public function steps()
    {
        return $this->hasMany(ApprovalFlowStep::class, 'approval_flow_id')
            ->orderBy('step_order')
            ->orderBy('id');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(
            ApprovalFlowRule::class,
            'approval_flow_id',
        );
    }

    public function permissionModule(): BelongsTo
    {
        return $this->belongsTo(
            PermissionModule::class,
            'permission_module_id',
        );
    }

    public function activeSteps()
    {
        return $this->hasMany(ApprovalFlowStep::class, 'approval_flow_id')
            ->where('is_active', true)
            ->orderBy('step_order')
            ->orderBy('id');
    }

    public function creatorDepartment()
    {
        return $this->belongsTo(Department::class, 'creator_department_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Cakupan flow
    |--------------------------------------------------------------------------
    | Satu flow bisa berlaku untuk beberapa department dan beberapa keterangan
    | transaksi sekaligus, atau untuk semuanya lewat penanda all_*.
    |--------------------------------------------------------------------------
    */

    public function departments()
    {
        return $this->belongsToMany(
            Department::class,
            'approval_flow_departments',
            'approval_flow_id',
            'department_id',
        )->withTimestamps();
    }

    public function transactionCategories()
    {
        return $this->belongsToMany(
            FundRequestTransactionCategory::class,
            'approval_flow_transaction_categories',
            'approval_flow_id',
            'transaction_category_id',
        )->withTimestamps();
    }

    /**
     * Daftar department yang dicakup flow ini.
     *
     * Bila pivot kosong, creator_department_id dipakai sebagai cadangan agar
     * data lama yang belum ter-backfill tetap punya pasangan.
     *
     * @return array<int, int>
     */
    public function resolvedDepartmentIds(): array
    {
        $this->loadMissing('departments');

        $ids = $this->departments
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->all();

        if ($ids) {
            return $ids;
        }

        return $this->creator_department_id
            ? [(int) $this->creator_department_id]
            : [];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForDocument($query, string $documentType)
    {
        return $query->where('document_type', strtoupper($documentType));
    }

    public function scopeForAmount($query, $amount)
    {
        return $query
            ->where('min_amount', '<=', $amount)
            ->where(function ($q) use ($amount) {
                $q->whereNull('max_amount')
                    ->orWhere('max_amount', '>=', $amount);
            });
    }

    public function scopeForPurchaseRequestMatrix($query, string $areaType, ?string $cabang, ?int $creatorDepartmentId, $amount)
    {
        return $query
            ->active()
            ->forDocument(self::DOCUMENT_TYPE_PR)
            ->where('area_type', strtoupper($areaType))
            ->where(function ($q) use ($cabang) {
                /*
                |--------------------------------------------------------------------------
                | Cabang optional
                |--------------------------------------------------------------------------
                | Jika flow cabang null, berarti berlaku global untuk area tersebut.
                | Jika flow cabang diisi, berarti spesifik cabang tersebut.
                |--------------------------------------------------------------------------
                */
                $q->whereNull('cabang');

                if (!empty($cabang)) {
                    $q->orWhere('cabang', $cabang);
                }
            })
            ->where(function ($q) use ($creatorDepartmentId) {
                /*
                |--------------------------------------------------------------------------
                | Department optional
                |--------------------------------------------------------------------------
                | Untuk PR sebaiknya diisi.
                | Tapi dibuat nullable supaya bisa ada flow fallback global.
                |--------------------------------------------------------------------------
                */
                $q->whereNull('creator_department_id');

                if (!empty($creatorDepartmentId)) {
                    $q->orWhere('creator_department_id', $creatorDepartmentId);
                }
            })
            ->forAmount($amount);
    }
}
