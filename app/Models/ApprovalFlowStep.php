<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApprovalFlowStep extends Model
{
    protected $table = 'approval_flow_steps';

    protected $fillable = [
        'approval_flow_id',
        'step_order',
        'label',
        'approver_type',
        'approver_id',
        'approval_mode',
        'is_required',
        'approver_scope',
        'allow_peer_approval',
        'skip_for_role_ids',
    ];

    protected $casts = [
        'approval_flow_id' => 'integer',
        'step_order' => 'integer',
        'approver_id' => 'integer',
        'is_required' => 'boolean',
        'allow_peer_approval' => 'boolean',
        'skip_for_role_ids' => 'array',
    ];

    /*
    |--------------------------------------------------------------------------
    | Approver Scope
    |--------------------------------------------------------------------------
    */

    public const APPROVER_SCOPE_GLOBAL = 'GLOBAL';

    public const APPROVER_SCOPE_SAME_BRANCH = 'SAME_BRANCH';

    public const APPROVER_SCOPE_SELECTED_BRANCHES = 'SELECTED_BRANCHES';

    /*
    |--------------------------------------------------------------------------
    | Approver Type
    |--------------------------------------------------------------------------
    */

    public const APPROVER_TYPE_USER = 'USER';

    public const APPROVER_TYPE_ROLE = 'ROLE';

    /*
    | approver_id menunjuk departments.id.
    |
    | Step diisi SELURUH akun aktif department itu saat approval dibuat --
    | dicairkan menjadi baris USER, sama seperti scope cabang. Dengan begitu
    | tidak ada satu pun pembaca di hilir (persetujuan, notifikasi, cetakan)
    | yang perlu mengenal tipe baru ini.
    |
    | Lahir dari ketentuan BOD: "disetujui akun BOD lain". Daftar berbasis
    | role tidak bisa menyatakannya -- ada akun BOD yang belum punya role, dan
    | aturan yang bersandar pada role akan melewatkannya diam-diam.
    */
    public const APPROVER_TYPE_DEPARTMENT = 'DEPARTMENT';

    public const APPROVER_TYPES = [
        self::APPROVER_TYPE_USER,
        self::APPROVER_TYPE_ROLE,
        self::APPROVER_TYPE_DEPARTMENT,
    ];

    /*
    | Pemohon dokumen sumbernya sendiri, dan approver_id tidak menunjuk
    | siapa-siapa -- orangnya baru diketahui saat rantai dibekukan, karena ia
    | berbeda dari dokumen ke dokumen.
    |
    | SENGAJA DI LUAR APPROVER_TYPES. Konstanta itu dipakai tiga generator
    | lain (Perjalanan Dinas, Claim, Petty Cash) sebagai gerbang "tipe ini
    | didukung". Memasukkannya ke sana membuat ketiganya MENERIMA step
    | bertipe REQUESTER lalu mencoba memprosesnya sebagai USER dengan
    | approver_id = 0 -- step tanpa penyetuju, dengan pesan yang tidak
    | menyebut sebabnya. Dibiarkan di luar, ketiganya menolaknya di muka
    | dengan kalimat yang menyebut tipe dan nama step-nya.
    |
    | Yang mendukungnya hanya modul yang MERANGKUM dokumen lain, sebab hanya
    | di sana "pemohon" punya arti: pemohon dokumen sumbernya. Daftarnya di
    | config('approval_flow.requester_approver_document_types').
    */
    public const APPROVER_TYPE_REQUESTER = 'REQUESTER';

    /*
    |--------------------------------------------------------------------------
    | Approval Mode
    |--------------------------------------------------------------------------
    */

    public const APPROVAL_MODE_ANY = 'ANY';

    public const APPROVAL_MODE_ALL = 'ALL';

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function flow(): BelongsTo
    {
        return $this->belongsTo(
            ApprovalFlow::class,
            'approval_flow_id',
        );
    }

    public function approvalFlow(): BelongsTo
    {
        return $this->belongsTo(
            ApprovalFlow::class,
            'approval_flow_id',
        );
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(
            Role::class,
            'approver_id',
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'approver_id',
        );
    }

    public function approverRole(): BelongsTo
    {
        return $this->belongsTo(
            Role::class,
            'approver_id',
        );
    }

    public function approverUser(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'approver_id',
        );
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by',
        );
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'updated_by',
        );
    }

    /**
     * Daftar mapping cabang yang boleh ditangani oleh approver.
     *
     * Relasi ini digunakan ketika approver_scope adalah
     * SELECTED_BRANCHES.
     */
    public function branchMappings(): HasMany
    {
        return $this->hasMany(
            ApprovalFlowStepBranch::class,
            'approval_flow_step_id',
        );
    }

    /**
     * Approver pengganti untuk tipe dokumen khusus.
     */
    public function specialApprovers(): HasMany
    {
        return $this->hasMany(
            ApprovalFlowStepSpecialApprover::class,
            'approval_flow_step_id',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Substitusi Approver untuk Tipe Dokumen Khusus
    |--------------------------------------------------------------------------
    | Menimpa approver pada instance DI MEMORI saja -- sengaja tidak disimpan.
    | Generator approval hanya membaca step untuk membentuk baris approval dan
    | tidak pernah menyimpannya kembali, sehingga konfigurasi flow di database
    | tidak ikut berubah.
    |
    | Dengan menimpa di satu titik, seluruh pembacaan turunan -- termasuk
    | snapshot nama approver -- otomatis memakai approver pengganti.
    |
    | Mengembalikan true bila substitusi benar-benar diterapkan.
    |--------------------------------------------------------------------------
    */
    public function applySpecialDocumentApprover(
        ?int $specialDocumentTypeId,
    ): bool {
        if (!$specialDocumentTypeId) {
            return false;
        }

        /*
        | Memakai relasi yang sudah ter-load bila tersedia, supaya generator
        | dapat melakukan eager load dan tidak menimbulkan query per step.
        */
        $override = $this->relationLoaded('specialApprovers')
            ? $this->specialApprovers
                ->firstWhere(
                    'special_document_type_id',
                    $specialDocumentTypeId,
                )
            : $this->specialApprovers()
                ->where(
                    'special_document_type_id',
                    $specialDocumentTypeId,
                )
                ->first();

        if (!$override || !$override->isValid()) {
            return false;
        }

        $this->approver_type = strtoupper(
            trim((string) $override->approver_type),
        );

        $this->approver_id = (int) $override->approver_id;

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Query Scopes
    |--------------------------------------------------------------------------
    */

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query
            ->orderBy('step_order')
            ->orderBy('id');
    }

    /*
    |--------------------------------------------------------------------------
    | Approver Type Helpers
    |--------------------------------------------------------------------------
    */

    public function isRoleApprover(): bool
    {
        return strtoupper(
            trim((string) $this->approver_type),
        ) === self::APPROVER_TYPE_ROLE;
    }

    public function isUserApprover(): bool
    {
        return strtoupper(
            trim((string) $this->approver_type),
        ) === self::APPROVER_TYPE_USER;
    }

    /*
    |--------------------------------------------------------------------------
    | Approval Mode Helpers
    |--------------------------------------------------------------------------
    */

    public function isAnyMode(): bool
    {
        return strtoupper(
            trim((string) $this->approval_mode),
        ) === self::APPROVAL_MODE_ANY;
    }

    public function isAllMode(): bool
    {
        return strtoupper(
            trim((string) $this->approval_mode),
        ) === self::APPROVAL_MODE_ALL;
    }

    /*
    |--------------------------------------------------------------------------
    | Approver Scope Helpers
    |--------------------------------------------------------------------------
    */

    public function isGlobalScope(): bool
    {
        return strtoupper(
            trim((string) $this->approver_scope),
        ) === self::APPROVER_SCOPE_GLOBAL;
    }

    public function isSameBranchScope(): bool
    {
        return strtoupper(
            trim((string) $this->approver_scope),
        ) === self::APPROVER_SCOPE_SAME_BRANCH;
    }

    public function isSelectedBranchesScope(): bool
    {

        return strtoupper(
            trim((string) $this->approver_scope),
        ) === self::APPROVER_SCOPE_SELECTED_BRANCHES;
    }
}
