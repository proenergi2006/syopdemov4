<?php

namespace App\Http\Controllers\Api;

use App\Exports\PurchaseOrderExport;
use App\Support\ModuleApproverCheck;
use App\Http\Controllers\Controller;
use App\Models\ApprovalFlow;
use App\Models\PoAttachment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderApproval;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\FundRequestRevision;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\RevisionNotifier;
use App\Support\DocumentNumberLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Services\NonTrade\PurchaseOrder\PurchaseOrderNotificationService;
use App\Services\NonTrade\PurchaseOrder\PurchaseOrderMailService;
use App\Services\NonTrade\PurchaseOrder\PurchaseOrderRollbackService;
use App\Services\NonTrade\PurchaseOrder\PurchaseOrderApprovalService;
use App\Services\NonTrade\PurchaseOrder\PurchaseOrderApprovalGeneratorService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\URL;

class PurchaseOrderController extends Controller
{
    protected PurchaseOrderNotificationService $poNotificationService;
    protected PurchaseOrderMailService $poMailService;
    protected PurchaseOrderRollbackService $poRollbackService;
    protected PurchaseOrderApprovalService $poApprovalService;
    protected PurchaseOrderApprovalGeneratorService $poApprovalGeneratorService;

    public function __construct(
        PurchaseOrderNotificationService $poNotificationService,
        PurchaseOrderMailService $poMailService,
        PurchaseOrderRollbackService $poRollbackService,
        PurchaseOrderApprovalService $poApprovalService,
        PurchaseOrderApprovalGeneratorService $poApprovalGeneratorService,
    ) {
        $this->poNotificationService = $poNotificationService;
        $this->poMailService = $poMailService;
        $this->poRollbackService = $poRollbackService;
        $this->poApprovalService = $poApprovalService;
        $this->poApprovalGeneratorService = $poApprovalGeneratorService;
    }

    public function index(Request $request)
    {
        try {
            $user = $request->user();

            /*
        |--------------------------------------------------------------------------
        | Permission Purchase Order
        |--------------------------------------------------------------------------
        | Sesuaikan slug permission ini dengan master permission project.
        |--------------------------------------------------------------------------
        */
            $canView = $user->hasPermission(
                'purchase_order.view',
            );

            $viewScope = strtoupper(
                trim(
                    (string) $user->getPermissionScope(
                        'purchase_order.view',
                    ),
                ),
            );

            $canCreate = $user->hasPermission(
                'purchase_order.create',
            );

            $canUpdate = $user->hasPermission(
                'purchase_order.update',
            );

            $canSubmit = $user->hasPermission(
                'purchase_order.submit',
            );

            $canDelete = $user->hasPermission(
                'purchase_order.delete',
            );

            /*
        |--------------------------------------------------------------------------
        | Normalisasi permission scope
        |--------------------------------------------------------------------------
        */
            $allowedScopes = [
                'NONE',
                'OWN_DATA',
                'OWN_DEPARTMENT',
                'OWN_CABANG',
                'ALL',
            ];

            if (!in_array($viewScope, $allowedScopes, true)) {
                $viewScope = 'NONE';
            }

            /*
        |--------------------------------------------------------------------------
        | Department dan cabang assignment user login
        |--------------------------------------------------------------------------
        | Menggunakan seluruh cabang/department dari user_access_assignments
        | (multi-assignment), dengan fallback ke master user apabila user
        | belum pernah di-assign sama sekali.
        |--------------------------------------------------------------------------
        */
            $userDepartmentIds = $user
                ->accessibleDepartmentIds()
                ->all();

            $userCabangIds = $user
                ->accessibleBranchIds()
                ->all();

            /*
        |--------------------------------------------------------------------------
        | Ambil seluruh role user
        |--------------------------------------------------------------------------
        */
            $userRoleIds = collect();

            /*
        |--------------------------------------------------------------------------
        | Compatibility: users.role_id
        |--------------------------------------------------------------------------
        */
            if (
                isset($user->role_id)
                && $user->role_id
            ) {
                $userRoleIds->push(
                    (int) $user->role_id,
                );
            }

            /*
        |--------------------------------------------------------------------------
        | Compatibility: role_user
        |--------------------------------------------------------------------------
        */
            if (Schema::hasTable('role_user')) {
                $pivotRoleIds = DB::table('role_user')
                    ->where('user_id', $user->id)
                    ->pluck('role_id')
                    ->map(
                        fn($id) => (int) $id,
                    );

                $userRoleIds = $userRoleIds
                    ->merge($pivotRoleIds);
            }

            /*
        |--------------------------------------------------------------------------
        | Struktur utama: user_roles
        |--------------------------------------------------------------------------
        */
            if (Schema::hasTable('user_roles')) {
                $pivotRoleIds = DB::table('user_roles')
                    ->where('user_id', $user->id)
                    ->pluck('role_id')
                    ->map(
                        fn($id) => (int) $id,
                    );

                $userRoleIds = $userRoleIds
                    ->merge($pivotRoleIds);
            }

            $userRoleIds = $userRoleIds
                ->filter(
                    fn($id) => (int) $id > 0,
                )
                ->map(
                    fn($id) => (int) $id,
                )
                ->unique()
                ->values();

            /*
        |--------------------------------------------------------------------------
        | Filter khusus: Menunggu Approval Saya
        |--------------------------------------------------------------------------
        | Param dari FE:
        | waiting_my_approval=1
        |--------------------------------------------------------------------------
        */
            $waitingMyApproval = $request->boolean(
                'waiting_my_approval',
            );

            /*
        |--------------------------------------------------------------------------
        | Query Purchase Order
        |--------------------------------------------------------------------------
        */
            $query = PurchaseOrder::query()
                ->with([
                    'vendor:id,nama_vendor,status_pkp,jenis_pembayaran,top',

                    'cabangData:id,nama_cabang,inisial_cabang',

                    'departmentData:id,kode,nama',

                    'purchaseRequests:id,nomor_pr',

                    /*
                |--------------------------------------------------------------------------
                | Seluruh approval tetap dimuat
                |--------------------------------------------------------------------------
                | Dibutuhkan untuk:
                | - visibility approver;
                | - approval ANY/ALL; 
                | - can_approve;
                | - riwayat approver.
                |--------------------------------------------------------------------------
                */
                    'approvals' => function ($approvalQuery) {
                        $approvalQuery
                            ->select([
                                'id',
                                'purchase_order_id',
                                'approval_flow_id',
                                'approval_flow_step_id',
                                'approver_type',
                                'approver_id',
                                'approver_name_snapshot',
                                'approval_mode',
                                'label',
                                'status',
                                'step_order',
                            ])
                            ->orderBy('step_order')
                            ->orderBy('id');
                    },
                ])
                ->orderByDesc('id');

            /*
            |--------------------------------------------------------------------------
            | Visibility berdasarkan permission dan keterlibatan approval
            |--------------------------------------------------------------------------
            | Dipakai bersama exportExcel(). Jangan diduplikasi di sana -- kalau
            | keduanya sempat berbeda, user bisa mengekspor PO yang tidak boleh ia
            | lihat pada daftar.
            |--------------------------------------------------------------------------
            */
            $this->applyPurchaseOrderVisibilityScope(
                $query,
                $user,
                $canView,
                $viewScope,
                $userRoleIds,
                $userCabangIds,
                $userDepartmentIds,
            );

            /*
        |--------------------------------------------------------------------------
        | Filter: Menunggu Approval Saya
        |--------------------------------------------------------------------------
        | Harus dilakukan sebelum paginate.
        |
        | Syarat:
        | 1. PO status IN PROGRESS.
        | 2. Ada approval WAITING pada step aktif terkecil.
        | 3. Approval tersebut assigned ke user login atau role user login.
        |
        | Kenapa pakai step aktif terkecil?
        | Agar user yang ada di tahap berikutnya tidak muncul sebelum tahap
        | sebelumnya selesai.
        |--------------------------------------------------------------------------
        */
            if ($waitingMyApproval) {
                $query->whereRaw(
                    'UPPER(TRIM(purchase_orders.status)) = ?',
                    ['IN PROGRESS'],
                );

                $query->whereHas(
                    'approvals',
                    function ($approvalQuery) use (
                        $user,
                        $userRoleIds,
                    ) {
                        $approvalQuery
                            ->whereRaw(
                                'UPPER(TRIM(purchase_order_approvals.status)) = ?',
                                [PurchaseOrderApproval::STATUS_WAITING],
                            )
                            ->whereRaw(
                                'purchase_order_approvals.step_order = (
                                SELECT MIN(poa_min.step_order)
                                FROM purchase_order_approvals AS poa_min
                                WHERE poa_min.purchase_order_id = purchase_order_approvals.purchase_order_id
                                  AND UPPER(TRIM(poa_min.status)) = ?
                            )',
                                [PurchaseOrderApproval::STATUS_WAITING],
                            )
                            ->where(function ($approverQuery) use (
                                $user,
                                $userRoleIds,
                            ) {
                                $approverQuery->where(function ($userQuery) use ($user) {
                                    $userQuery
                                        ->whereRaw(
                                            'UPPER(TRIM(purchase_order_approvals.approver_type)) = ?',
                                            [PurchaseOrderApproval::APPROVER_TYPE_USER],
                                        )
                                        ->where(
                                            'purchase_order_approvals.approver_id',
                                            $user->id,
                                        );
                                });

                                if ($userRoleIds->isNotEmpty()) {
                                    $approverQuery->orWhere(function ($roleQuery) use (
                                        $userRoleIds,
                                    ) {
                                        $roleQuery
                                            ->whereRaw(
                                                'UPPER(TRIM(purchase_order_approvals.approver_type)) = ?',
                                                [PurchaseOrderApproval::APPROVER_TYPE_ROLE],
                                            )
                                            ->whereIn(
                                                'purchase_order_approvals.approver_id',
                                                $userRoleIds->all(),
                                            );
                                    });
                                }
                            });
                    },
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Filter daftar
            |--------------------------------------------------------------------------
            | Search, status, rentang tanggal, dan tahun. Dipakai bersama
            | exportExcel() agar isi file sama dengan daftar yang dilihat user.
            |--------------------------------------------------------------------------
            */
            $this->applyPurchaseOrderListFilters($query, $request);


            /*
            |--------------------------------------------------------------------------
            | Prioritas PO yang menunggu approval user login
            |--------------------------------------------------------------------------
            | Hanya memengaruhi urutan data.
            |
            | Syarat prioritas:
            | 1. Status PO masih IN PROGRESS.
            | 2. Ada approval WAITING.
            | 3. Approval berada pada step aktif terkecil.
            | 4. Approval ditujukan kepada user login atau salah satu role user.
            |--------------------------------------------------------------------------
            */
            $query->withExists([
                'approvals as is_waiting_my_approval' => function (
                    $approvalQuery,
                ) use (
                    $user,
                    $userRoleIds,
                ) {
                    $approvalQuery
                        /*
                    |--------------------------------------------------------------------------
                    | PO masih dalam proses approval
                    |--------------------------------------------------------------------------
                    */
                        ->whereRaw(
                            'UPPER(TRIM(purchase_orders.status)) = ?',
                            [
                                'IN PROGRESS',
                            ],
                        )

                        /*
                    |--------------------------------------------------------------------------
                    | Approval masih WAITING
                    |--------------------------------------------------------------------------
                    */
                        ->whereRaw(
                            'UPPER(TRIM(purchase_order_approvals.status)) = ?',
                            [
                                PurchaseOrderApproval::STATUS_WAITING,
                            ],
                        )

                        /*
                    |--------------------------------------------------------------------------
                    | Hanya step aktif terkecil
                    |--------------------------------------------------------------------------
                    | Ini mencegah approver tahap berikutnya mendapat prioritas sebelum
                    | tahap sebelumnya selesai.
                    |--------------------------------------------------------------------------
                    */
                        ->whereRaw(
                            'purchase_order_approvals.step_order = (
                                SELECT MIN(poa_min.step_order)
                                FROM purchase_order_approvals AS poa_min
                                WHERE poa_min.purchase_order_id
                                    = purchase_order_approvals.purchase_order_id
                                AND UPPER(TRIM(poa_min.status)) = ?
                            )',
                            [
                                PurchaseOrderApproval::STATUS_WAITING,
                            ],
                        )

                        /*
                    |--------------------------------------------------------------------------
                    | Approval ditujukan kepada user atau role user login
                    |--------------------------------------------------------------------------
                    */
                        ->where(function ($approverQuery) use (
                            $user,
                            $userRoleIds,
                        ) {
                            /*
                        |--------------------------------------------------------------------------
                        | Approver langsung berdasarkan USER
                        |--------------------------------------------------------------------------
                        */
                            $approverQuery->where(function ($userQuery) use (
                                $user,
                            ) {
                                $userQuery
                                    ->whereRaw(
                                        'UPPER(TRIM(purchase_order_approvals.approver_type)) = ?',
                                        [
                                            PurchaseOrderApproval::APPROVER_TYPE_USER,
                                        ],
                                    )
                                    ->where(
                                        'purchase_order_approvals.approver_id',
                                        $user->id,
                                    );
                            });

                            /*
                        |--------------------------------------------------------------------------
                        | Approver berdasarkan ROLE
                        |--------------------------------------------------------------------------
                        */
                            if ($userRoleIds->isNotEmpty()) {
                                $approverQuery->orWhere(function (
                                    $roleQuery,
                                ) use (
                                    $userRoleIds,
                                ) {
                                    $roleQuery
                                        ->whereRaw(
                                            'UPPER(TRIM(purchase_order_approvals.approver_type)) = ?',
                                            [
                                                PurchaseOrderApproval::APPROVER_TYPE_ROLE,
                                            ],
                                        )
                                        ->whereIn(
                                            'purchase_order_approvals.approver_id',
                                            $userRoleIds->all(),
                                        );
                                });
                            }
                        });
                },
            ]);

            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */
            $perPage = (int) (
                $request->per_page
                ?? 10
            );

            $perPage = $perPage > 0
                ? $perPage
                : 10;

            /*
            |--------------------------------------------------------------------------
            | Urutan data
            |--------------------------------------------------------------------------
            | reorder() diperlukan karena base query sebelumnya sudah memiliki
            | orderByDesc('id').
            |
            | Prioritas:
            | 1. PO yang sedang menunggu approval user login.
            | 2. PO lainnya berdasarkan ID terbaru seperti sebelumnya.
            |--------------------------------------------------------------------------
            */
            $pos = $query
                ->reorder()
                ->orderByDesc('is_waiting_my_approval')
                ->orderByDesc('purchase_orders.id')
                ->paginate($perPage);


            /*
        |--------------------------------------------------------------------------
        | Transform response
        |--------------------------------------------------------------------------
        */
            $pos->getCollection()->transform(
                function ($po) use (
                    $user,
                    $userRoleIds,
                    $canUpdate,
                    $canDelete,
                    $canSubmit,
                    $userDepartmentIds,
                ) {
                    /*
                |--------------------------------------------------------------------------
                | Ambil seluruh approval WAITING
                |--------------------------------------------------------------------------
                */
                    $waitingApprovals = $po->approvals
                        ->filter(function ($approval) {
                            return strtoupper(
                                trim(
                                    (string) $approval->status,
                                ),
                            ) === PurchaseOrderApproval::STATUS_WAITING;
                        })
                        ->values();

                    /*
                |--------------------------------------------------------------------------
                | Cari step aktif terkecil
                |--------------------------------------------------------------------------
                */
                    $currentStepOrder = $waitingApprovals
                        ->min('step_order');

                    /*
                |--------------------------------------------------------------------------
                | Semua kandidat approval pada step aktif
                |--------------------------------------------------------------------------
                */
                    $currentStepApprovals = $currentStepOrder !== null
                        ? $waitingApprovals
                        ->filter(function (
                            $approval
                        ) use (
                            $currentStepOrder,
                        ) {
                            return (int) $approval->step_order
                                === (int) $currentStepOrder;
                        })
                        ->sortBy('id')
                        ->values()
                        : collect();

                    /*
                |--------------------------------------------------------------------------
                | Cari approval aktif yang cocok dengan user login
                |--------------------------------------------------------------------------
                */
                    $userCurrentApproval = $currentStepApprovals
                        ->first(function (
                            $approval
                        ) use (
                            $user,
                            $userRoleIds,
                        ) {
                            $approverType = strtoupper(
                                trim(
                                    (string) $approval->approver_type,
                                ),
                            );

                            /*
                        |--------------------------------------------------------------------------
                        | Approver langsung USER
                        |--------------------------------------------------------------------------
                        */
                            if (
                                $approverType
                                === PurchaseOrderApproval::APPROVER_TYPE_USER
                            ) {
                                return (int) $approval->approver_id
                                    === (int) $user->id;
                            }

                            /*
                        |--------------------------------------------------------------------------
                        | Approver berdasarkan ROLE
                        |--------------------------------------------------------------------------
                        */
                            if (
                                $approverType
                                === PurchaseOrderApproval::APPROVER_TYPE_ROLE
                            ) {
                                return $userRoleIds->contains(
                                    (int) $approval->approver_id,
                                );
                            }

                            return false;
                        });

                    $poStatus = strtoupper(
                        trim((string) $po->status),
                    );

                    /*
                |--------------------------------------------------------------------------
                | Ownership PO
                |--------------------------------------------------------------------------
                */
                    $isCreator = (int) $po->created_by
                        === (int) $user->id;

                    $isSameDepartment = in_array(
                        (int) $po->id_department,
                        $userDepartmentIds,
                        true,
                    );

                    /*
                |--------------------------------------------------------------------------
                | Hak submit per row
                |--------------------------------------------------------------------------
                | Syarat:
                | 1. Memiliki permission purchase_order.submit
                | 2. Status PO masih DRAFT
                | 3. Creator PO atau satu department
                |--------------------------------------------------------------------------
                */
                    /*
                    | Draft dan dokumen revisian sama-sama bisa diajukan
                    | dan disunting: keduanya ada di tangan pemohon dan
                    | tidak sedang menunggu keputusan siapa pun.
                    */
                    $bisaDisunting = in_array(
                        $poStatus,
                        [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_NEED_REVISION],
                        true,
                    );

                    $canSubmitRow = (
                        $canSubmit
                        && $bisaDisunting
                        && (
                            $isCreator
                            || $isSameDepartment
                        )
                    );

                    /*
                |--------------------------------------------------------------------------
                | Hak approve per row
                |--------------------------------------------------------------------------
                */
                    $canApprove = (
                        $poStatus === 'IN PROGRESS'
                        && $userCurrentApproval !== null
                    );

                    /*
                |--------------------------------------------------------------------------
                | Hak update dan delete per row
                |--------------------------------------------------------------------------
                | Hanya PO DRAFT yang dapat diedit/dihapus.
                |--------------------------------------------------------------------------
                */
                    $canUpdateRow = (
                        $canUpdate
                        && $bisaDisunting
                    );

                    $canDeleteRow = (
                        $canDelete
                        && $poStatus === 'DRAFT'
                    );

                    /*
                |--------------------------------------------------------------------------
                | Current approval untuk response
                |--------------------------------------------------------------------------
                | Prioritas:
                | 1. Approval yang cocok dengan user.
                | 2. Kandidat pertama pada step aktif.
                |--------------------------------------------------------------------------
                */
                    $currentApproval = $userCurrentApproval
                        ?? $currentStepApprovals->first();

                    return [
                        'id' => $po->id,

                        'public_id'
                        => $po->encrypted_id,

                        'nomor_po'
                        => $po->nomor_po,

                        'tanggal_po'
                        => $po->tanggal_po,

                        /*
                    |--------------------------------------------------------------------------
                    | Vendor
                    |--------------------------------------------------------------------------
                    */
                        'vendor_id'
                        => $po->vendor_id,

                        'vendor'
                        => $po->vendor?->nama_vendor
                            ?? '-',

                        'status_pkp'
                        => $po->status_pkp
                            ?? 'NON_PKP',

                        'jenis_pembayaran'
                        => $po->vendor?->jenis_pembayaran
                            ?? '-',

                        'top'
                        => $po->vendor?->top,

                        /*
                    |--------------------------------------------------------------------------
                    | Cabang
                    |--------------------------------------------------------------------------
                    */
                        'cabang_id'
                        => $po->cabang,

                        'cabang'
                        => $po->cabangData?->nama_cabang
                            ?? '-',

                        'inisial_cabang'
                        => $po->cabangData?->inisial_cabang
                            ?? '-',

                        /*
                    |--------------------------------------------------------------------------
                    | Department
                    |--------------------------------------------------------------------------
                    */
                        'department_id'
                        => $po->id_department,

                        'department'
                        => $po->departmentData?->kode
                            ?? '-',

                        'department_name'
                        => $po->departmentData?->nama
                            ?? '-',

                        /*
                    |--------------------------------------------------------------------------
                    | Nilai Purchase Order
                    |--------------------------------------------------------------------------
                    */
                        'dpp'
                        => $po->dpp,

                        'ppn'
                        => $po->ppn,

                        'total_nilai'
                        => $po->total_nilai,

                        /*
                    |--------------------------------------------------------------------------
                    | Status
                    |--------------------------------------------------------------------------
                    */
                        'status'
                        => $po->status,

                        'status_receive'
                        => $po->status_receive,

                        'notes'
                        => $po->notes,

                        /*
                    |--------------------------------------------------------------------------
                    | Abilities per row
                    |--------------------------------------------------------------------------
                    */
                        'can_submit'
                        => $canSubmitRow,

                        'can_approve'
                        => $canApprove,

                        /*
                        | Penanda revisi untuk daftar. Inilah satu-satunya
                        | hal yang memberi tahu approver bahwa yang akan
                        | ia setujui pernah dikembalikan.
                        */
                        'revision_count'
                        => (int) ($po->revision_count ?? 0),

                        'can_update'
                        => $canUpdateRow,

                        'can_delete'
                        => $canDeleteRow,

                        'is_owner'
                        => (int) $po->created_by
                            === (int) $user->id,

                        /*
                    |--------------------------------------------------------------------------
                    | Informasi approval aktif
                    |--------------------------------------------------------------------------
                    */
                        'current_step_order'
                        => $currentStepOrder !== null
                            ? (int) $currentStepOrder
                            : null,

                        'current_approval_candidates_count'
                        => $currentStepApprovals->count(),

                        'current_approval'
                        => $currentApproval
                            ? [
                                'id'
                                => $currentApproval->id,

                                'step_order'
                                => (int) $currentApproval
                                    ->step_order,

                                'approver_type'
                                => $currentApproval
                                    ->approver_type,

                                'approver_id'
                                => $currentApproval
                                    ->approver_id,

                                'approver_name_snapshot'
                                => $currentApproval
                                    ->approver_name_snapshot,

                                'approval_mode'
                                => strtoupper(
                                    trim(
                                        (string) (
                                            $currentApproval
                                            ->approval_mode
                                            ?: PurchaseOrderApproval::MODE_ANY
                                        ),
                                    ),
                                ),

                                'label'
                                => $currentApproval->label,

                                'status'
                                => $currentApproval->status,
                            ]
                            : null,

                        /*
                    |--------------------------------------------------------------------------
                    | Daftar Purchase Request
                    |--------------------------------------------------------------------------
                    */
                        'purchase_requests'
                        => $po->purchaseRequests
                            ->pluck('nomor_pr')
                            ->values(),
                    ];
                },
            );

            return response()->json([
                'success' => true,

                'message'
                => 'Data Purchase Order berhasil dimuat.',

                'data'
                => $pos->items(),

                'meta' => [
                    'current_page'
                    => $pos->currentPage(),

                    'last_page'
                    => $pos->lastPage(),

                    'per_page'
                    => $pos->perPage(),

                    'total'
                    => $pos->total(),
                ],

                /*
            |--------------------------------------------------------------------------
            | Global abilities module Purchase Order
            |--------------------------------------------------------------------------
            */
                'abilities' => [
                    /*
                    | Berdiri di rantai approval modul ini.
                    |
                    | Penentu tampil tidaknya saringan "hanya yang menunggu approval
                    | saya". Bagi yang tidak pernah menyetujui apa pun di sini,
                    | saringan itu hanya tombol yang selalu mengosongkan daftar --
                    | dan yang menyalakannya akan mengira datanya hilang.
                    */
                    'is_approver' => ModuleApproverCheck::isApprover($user, 'purchase_order_approvals'),

                    'can_view'
                    => $canView,

                    'view_scope'
                    => $viewScope,

                    'can_create'
                    => $canCreate,

                    'can_update'
                    => $canUpdate,

                    'can_delete'
                    => $canDelete,
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error(
                '[Purchase Order] Index error',
                [
                    'user_id'
                    => $request->user()?->id,

                    'message'
                    => $e->getMessage(),

                    'file'
                    => $e->getFile(),

                    'line'
                    => $e->getLine(),
                ],
            );

            return response()->json([
                'success' => false,

                'message'
                => 'Gagal memuat data Purchase Order.',

                'data' => [],

                'debug'
                => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    public function store(
        Request $request,
    ): JsonResponse {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Permission
        |--------------------------------------------------------------------------
        */
        if (
            !$user
            || !$user->hasPermission(
                'purchase_order.create',
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.store.forbidden'),
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        | Dijalankan sebelum transaction agar validation error tetap menjadi 422,
        | bukan tertangkap sebagai error 500.
        |--------------------------------------------------------------------------
        */
        $validated = $request->validate([
            'tanggal_po' => [
                'required',
                'date_format:Y-m-d',
            ],

            'vendor_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'cabang' => [
                'required',
                'integer',
                'min:1',
            ],

            'id_department' => [
                'required',
                'integer',
                'min:1',
            ],

            'notes' => [
                'nullable',
                'string',
            ],

            'total_nilai' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'dpp' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'ppn' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'purchase_request_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'purchase_request_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:purchase_requests,id',
            ],

            'items' => [
                'required',
                'array',
                'min:1',
            ],

            'items.*.purchase_request_id' => [
                'required',
                'integer',
                'exists:purchase_requests,id',
            ],

            'items.*.purchase_request_item_id' => [
                'required',
                'integer',
                'distinct',
                'exists:purchase_request_items,id',
            ],

            'items.*.qty' => [
                'required',
                'numeric',
                'gt:0',
            ],

            /*
        |--------------------------------------------------------------------------
        | Harga Unit
        |--------------------------------------------------------------------------
        | Dibuat tidak memakai rule numeric langsung agar tetap aman jika suatu saat
        | frontend mengirim harga dalam format uang seperti "2.000.000".
        | Nilainya tetap dinormalisasi dan divalidasi di bawah sebelum disimpan.
        |--------------------------------------------------------------------------
        */
            'items.*.harga_unit' => [
                'required',
            ],

            'items.*.spesifikasi' => [
                'nullable',
                'string',
            ],

            'items.*.keterangan' => [
                'nullable',
                'string',
            ],

            /*
        |--------------------------------------------------------------------------
        | Lampiran Purchase Order
        |--------------------------------------------------------------------------
        | Wajib minimal 1 file, maksimal 3MB per file, mengikuti konsep
        | lampiran Purchase Requisition.
        |--------------------------------------------------------------------------
        */
            'lampiran_po' => [
                'required',
                'array',
                'min:1',
            ],

            'lampiran_po.*' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:3072',
            ],
        ], [
            'lampiran_po.required' => 'Minimal 1 lampiran Purchase Order wajib diisi.',
            'lampiran_po.min' => 'Minimal 1 lampiran Purchase Order wajib diisi.',
        ]);

        $requestedDepartmentId = (int) (
            $validated['id_department']
        );

        /*
        |--------------------------------------------------------------------------
        | Preliminary Department Permission
        |--------------------------------------------------------------------------
        */
        if (
            !$user->canAccessDepartmentForPermission(
                'purchase_order.create',
                $requestedDepartmentId,
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.store.department_forbidden'),
            ], 403);
        }

        $clean = static function (mixed $value): string {
            if ($value === null) {
                return '';
            }

            $text = trim((string) $value);

            /*
        |--------------------------------------------------------------------------
        | Decode entity lama / double encoded
        |--------------------------------------------------------------------------
        | Contoh:
        | &amp;quot; -> &quot; -> "
        |--------------------------------------------------------------------------
        */
            for ($i = 0; $i < 3; $i++) {
                $decoded = html_entity_decode(
                    $text,
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8',
                );

                if ($decoded === $text) {
                    break;
                }

                $text = $decoded;
            }

            /*
        |--------------------------------------------------------------------------
        | Buang tag HTML, tapi jangan encode lagi.
        |--------------------------------------------------------------------------
        */
            $text = strip_tags($text);

            /*
        |--------------------------------------------------------------------------
        | Rapihkan spasi berlebih.
        |--------------------------------------------------------------------------
        */
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

            return trim($text);
        };

        /*
        |--------------------------------------------------------------------------
        | Normalize Money Input
        |--------------------------------------------------------------------------
        | Mendukung:
        | - 2000000
        | - "2000000"
        | - "2.000.000"
        | - "Rp 2.000.000"
        |--------------------------------------------------------------------------
        */
        $normalizeMoney = static function (
            mixed $value,
            string $field,
        ): float {
            if (
                is_int($value)
                || is_float($value)
            ) {
                $amount = (float) $value;

                if ($amount < 0) {
                    throw ValidationException::withMessages([
                        $field => [
                            __('purchase_order_messages.item.unit_price_negative'),
                        ],
                    ]);
                }

                return $amount;
            }

            $text = trim((string) $value);

            if ($text === '') {
                throw ValidationException::withMessages([
                    $field => [
                        __('purchase_order_messages.item.unit_price_required'),
                    ],
                ]);
            }

            $normalizedText = str_replace(
                [
                    'Rp',
                    'rp',
                    'IDR',
                    'idr',
                    ' ',
                ],
                '',
                $text,
            );

            /*
        |--------------------------------------------------------------------------
        | Format Indonesia:
        | 2.000.000,50 -> 2000000.50
        |--------------------------------------------------------------------------
        */
            if (
                str_contains($normalizedText, '.')
                && str_contains($normalizedText, ',')
            ) {
                $normalizedText = str_replace('.', '', $normalizedText);
                $normalizedText = str_replace(',', '.', $normalizedText);
            }
            /*
        |--------------------------------------------------------------------------
        | Format ribuan Indonesia:
        | 2.000.000 -> 2000000
        |--------------------------------------------------------------------------
        */ elseif (
                preg_match(
                    '/^\d{1,3}(\.\d{3})+$/',
                    $normalizedText,
                )
            ) {
                $normalizedText = str_replace('.', '', $normalizedText);
            }
            /*
        |--------------------------------------------------------------------------
        | Format decimal pakai koma:
        | 2000000,50 -> 2000000.50
        |--------------------------------------------------------------------------
        */ else {
                $normalizedText = str_replace(',', '.', $normalizedText);
            }

            if (!is_numeric($normalizedText)) {
                throw ValidationException::withMessages([
                    $field => [
                        __('purchase_order_messages.item.unit_price_numeric'),
                    ],
                ]);
            }

            $amount = (float) $normalizedText;

            if ($amount < 0) {
                throw ValidationException::withMessages([
                    $field => [
                        __('purchase_order_messages.item.unit_price_negative'),
                    ],
                ]);
            }

            return $amount;
        };

        /*
        |--------------------------------------------------------------------------
        | Normalize PR IDs
        |--------------------------------------------------------------------------
        */
        $purchaseRequestIds = collect(
            $validated['purchase_request_ids'],
        )
            ->map(
                fn($id): int => (int) $id,
            )
            ->filter(
                fn($id): bool => $id > 0,
            )
            ->unique()
            ->values();

        $itemPayloads = collect(
            $validated['items'],
        )->values();

        $itemPurchaseRequestIds = $itemPayloads
            ->pluck('purchase_request_id')
            ->map(
                fn($id): int => (int) $id,
            )
            ->filter(
                fn($id): bool => $id > 0,
            )
            ->unique()
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Daftar PR header harus sama dengan PR dari item
        |--------------------------------------------------------------------------
        | Mencegah PR tambahan disisipkan ke pivot tanpa mempunyai item.
        |--------------------------------------------------------------------------
        */
        $normalizedHeaderPrIds = $purchaseRequestIds
            ->sort()
            ->values()
            ->all();

        $normalizedItemPrIds = $itemPurchaseRequestIds
            ->sort()
            ->values()
            ->all();

        if (
            $normalizedHeaderPrIds
            !== $normalizedItemPrIds
        ) {
            throw ValidationException::withMessages([
                'purchase_request_ids' => [
                    __('purchase_order_messages.purchase_request.mismatch_with_items'),
                ],
            ]);
        }

        $storedPaths = [];

        try {
            $po = DB::transaction(
                function () use (
                    $validated,
                    $user,
                    $clean,
                    $normalizeMoney,
                    $purchaseRequestIds,
                    $itemPayloads,
                    $requestedDepartmentId,
                    $request,
                    &$storedPaths,
                ) {
                    /*
                |--------------------------------------------------------------------------
                | Lock Purchase Requests
                |--------------------------------------------------------------------------
                */
                    $purchaseRequests = PurchaseRequest::query()
                        ->whereIn(
                            'id',
                            $purchaseRequestIds->all(),
                        )
                        ->lockForUpdate()
                        ->get([
                            'id',
                            'nomor_pr',
                            'cabang',
                            'id_department',
                            'status',
                            'status_po',

                            /*
                            | Wajib ikut diambil. Tanpa kolom ini nilainya
                            | selalu null sehingga pemeriksaan pencampuran
                            | tipe dokumen lolos diam-diam.
                            */
                            'special_document_type_id',
                        ])
                        ->keyBy(
                            fn(PurchaseRequest $pr): int =>
                            (int) $pr->id,
                        );

                    if (
                        $purchaseRequests->count()
                        !== $purchaseRequestIds->count()
                    ) {
                        throw ValidationException::withMessages([
                            'purchase_request_ids' => [
                                __('purchase_order_messages.purchase_request.not_found'),
                            ],
                        ]);
                    }

                    /*
                |--------------------------------------------------------------------------
                | Validate PR Status
                |--------------------------------------------------------------------------
                */
                    foreach ($purchaseRequests as $purchaseRequest) {
                        $status = strtoupper(
                            trim(
                                (string) $purchaseRequest->status,
                            ),
                        );

                        if ($status !== 'APPROVED') {
                            throw ValidationException::withMessages([
                                'purchase_request_ids' => [
                                    __('purchase_order_messages.purchase_request.not_approved', ['nomor_pr' => $purchaseRequest->nomor_pr]),
                                ],
                            ]);
                        }

                        $statusPo = $purchaseRequest->status_po;

                        if (
                            $statusPo !== null
                            && !in_array(
                                strtoupper(
                                    trim(
                                        (string) $statusPo,
                                    ),
                                ),
                                [
                                    'OPEN',
                                    'PARTIAL',
                                ],
                                true,
                            )
                        ) {
                            throw ValidationException::withMessages([
                                'purchase_request_ids' => [
                                    __('purchase_order_messages.purchase_request.no_longer_processable_create', ['nomor_pr' => $purchaseRequest->nomor_pr]),
                                ],
                            ]);
                        }
                    }

                    /*
                |--------------------------------------------------------------------------
                | Seluruh PR wajib satu department
                |--------------------------------------------------------------------------
                */
                    $sourceDepartmentIds = $purchaseRequests
                        ->pluck('id_department')
                        ->map(
                            fn($id): int => (int) $id,
                        )
                        ->unique()
                        ->values();

                    if (
                        $sourceDepartmentIds->count()
                        !== 1
                    ) {
                        throw ValidationException::withMessages([
                            'purchase_request_ids' => [
                                __('purchase_order_messages.purchase_request.department_mismatch'),
                            ],
                        ]);
                    }

                    $sourceDepartmentId = (int) (
                        $sourceDepartmentIds->first()
                    );

                    /*
                |--------------------------------------------------------------------------
                | Department payload wajib sama dengan department PR di database
                |--------------------------------------------------------------------------
                */
                    if (
                        $sourceDepartmentId
                        !== $requestedDepartmentId
                    ) {
                        throw ValidationException::withMessages([
                            'id_department' => [
                                __('purchase_order_messages.id_department_mismatch'),
                            ],
                        ]);
                    }

                    /*
                |--------------------------------------------------------------------------
                | Authoritative Department Authorization
                |--------------------------------------------------------------------------
                */
                    if (
                        !$user->canAccessDepartmentForPermission(
                            'purchase_order.create',
                            $sourceDepartmentId,
                        )
                    ) {
                        throw new AuthorizationException(
                            'Anda tidak memiliki akses membuat Purchase Order untuk department Purchase Request tersebut.',
                        );
                    }

                    /*
                |--------------------------------------------------------------------------
                | Seluruh PR wajib satu cabang
                |--------------------------------------------------------------------------
                */
                    $sourceCabangIds = $purchaseRequests
                        ->pluck('cabang')
                        ->map(
                            fn($id): int => (int) $id,
                        )
                        ->unique()
                        ->values();

                    if (
                        $sourceCabangIds->count()
                        !== 1
                    ) {
                        throw ValidationException::withMessages([
                            'purchase_request_ids' => [
                                __('purchase_order_messages.purchase_request.cabang_mismatch'),
                            ],
                        ]);
                    }

                    $sourceCabangId = (int) (
                        $sourceCabangIds->first()
                    );

                    if (
                        $sourceCabangId
                        !== (int) $validated['cabang']
                    ) {
                        throw ValidationException::withMessages([
                            'cabang' => [
                                __('purchase_order_messages.cabang_mismatch'),
                            ],
                        ]);
                    }

                    $this->assertConsistentSpecialDocumentType(
                        $purchaseRequests,
                    );

                    /*
                |--------------------------------------------------------------------------
                | Lock Purchase Request Items
                |--------------------------------------------------------------------------
                */
                    $purchaseRequestItemIds = $itemPayloads
                        ->pluck(
                            'purchase_request_item_id',
                        )
                        ->map(
                            fn($id): int => (int) $id,
                        )
                        ->unique()
                        ->values();

                    $purchaseRequestItems
                        = PurchaseRequestItem::query()
                        ->whereIn(
                            'id',
                            $purchaseRequestItemIds->all(),
                        )
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy(
                            fn(PurchaseRequestItem $item): int =>
                            (int) $item->id,
                        );

                    if (
                        $purchaseRequestItems->count()
                        !== $purchaseRequestItemIds->count()
                    ) {
                        throw ValidationException::withMessages([
                            'items' => [
                                __('purchase_order_messages.purchase_request.items_not_found'),
                            ],
                        ]);
                    }

                    /*
                |--------------------------------------------------------------------------
                | Prepare dan validate item
                |--------------------------------------------------------------------------
                */
                    $preparedItems = [];

                    foreach (
                        $itemPayloads as $index => $itemPayload
                    ) {
                        $purchaseRequestItemId = (int) (
                            $itemPayload['purchase_request_item_id']
                        );

                        $payloadPurchaseRequestId = (int) (
                            $itemPayload['purchase_request_id']
                        );

                        $purchaseRequestItem
                            = $purchaseRequestItems->get(
                                $purchaseRequestItemId,
                            );

                        if (!$purchaseRequestItem) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_item_id" => [
                                    __('purchase_order_messages.purchase_request.item_not_found'),
                                ],
                            ]);
                        }

                        /*
                    |--------------------------------------------------------------------------
                    | Item wajib benar-benar milik PR yang dikirim
                    |--------------------------------------------------------------------------
                    */
                        if (
                            (int) $purchaseRequestItem
                                ->purchase_request_id
                            !== $payloadPurchaseRequestId
                        ) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_item_id" => [
                                    __('purchase_order_messages.purchase_request.item_mismatch'),
                                ],
                            ]);
                        }

                        if (
                            !$purchaseRequestIds->contains(
                                $payloadPurchaseRequestId,
                            )
                        ) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_id" => [
                                    __('purchase_order_messages.purchase_request.item_not_in_pr_list'),
                                ],
                            ]);
                        }

                        $qtyPr = (float) (
                            $purchaseRequestItem->qty
                            ?? 0
                        );

                        $qtyPoExisting = (float) (
                            $purchaseRequestItem->qty_po
                            ?? 0
                        );

                        $qtyOutstanding
                            = $purchaseRequestItem
                            ->qty_outstanding !== null
                            ? (float) $purchaseRequestItem
                                ->qty_outstanding
                            : $qtyPr - $qtyPoExisting;

                        $qtyOutstanding = max(
                            $qtyOutstanding,
                            0,
                        );

                        $qtyPoInput = (float) (
                            $itemPayload['qty']
                        );

                        if (
                            $qtyOutstanding <= 0
                            || $qtyPoInput
                            > $qtyOutstanding
                        ) {
                            throw ValidationException::withMessages([
                                "items.$index.qty" => [
                                    __('purchase_order_messages.item.qty_exceeds_outstanding', ['item_name' => $purchaseRequestItem->nama_item]),
                                ],
                            ]);
                        }

                        $unitId = (int) (
                            $purchaseRequestItem->satuan
                            ?? 0
                        );

                        if ($unitId <= 0) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_item_id" => [
                                    __('purchase_order_messages.item.unit_invalid', ['item_name' => $purchaseRequestItem->nama_item]),
                                ],
                            ]);
                        }

                        /*
                    |--------------------------------------------------------------------------
                    | Harga Unit PO
                    |--------------------------------------------------------------------------
                    | Harga unit sengaja diambil dari payload frontend, bukan dari
                    | purchase_request_items, karena pada Create PO harga boleh diedit.
                    |--------------------------------------------------------------------------
                    */
                        $hargaUnit = $normalizeMoney(
                            $itemPayload['harga_unit'] ?? null,
                            "items.$index.harga_unit",
                        );

                        $itemSubtotal = round(
                            $qtyPoInput * $hargaUnit,
                            2,
                        );

                        $preparedItems[] = [
                            'model' => $purchaseRequestItem,

                            /*
                         * Nama dan satuan diambil dari database,
                         * bukan dipercaya dari payload frontend.
                         */
                            'nama_item'
                            => $purchaseRequestItem
                                ->nama_item,

                            'qty'
                            => $qtyPoInput,

                            'satuan'
                            => $unitId,

                            'spesifikasi'
                            => $clean(
                                $itemPayload['spesifikasi'] ?? '',
                            ),

                            'keterangan'
                            => $clean(
                                $itemPayload['keterangan'] ?? '',
                            ),

                            /*
                         * Harga unit berasal dari input PO yang sudah diedit.
                         */
                            'harga_unit'
                            => $hargaUnit,

                            'subtotal'
                            => $itemSubtotal,
                        ];
                    }

                    /*
                |--------------------------------------------------------------------------
                | Hitung DPP, PPN, dan Total PO dari Backend
                |--------------------------------------------------------------------------
                | Jangan bergantung ke payload frontend, karena di live bisa saja
                | dpp / ppn / total_nilai tidak terkirim atau build FE belum terbaru.
                |--------------------------------------------------------------------------
                */
                    $vendorId = (int) $validated['vendor_id'];

                    $vendorTable = collect([
                        'vendors',
                        'master_vendors',
                        'master_vendor',
                        'm_vendors',
                        'm_vendor',
                    ])->first(
                        fn(string $table): bool =>
                        DB::getSchemaBuilder()->hasTable($table),
                    );

                    if (!$vendorTable) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.master_table_not_found'),
                            ],
                        ]);
                    }

                    if (
                        !DB::getSchemaBuilder()->hasColumn(
                            $vendorTable,
                            'status_pkp',
                        )
                    ) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.pkp_column_not_found'),
                            ],
                        ]);
                    }

                    $vendorExists = DB::table($vendorTable)
                        ->where('id', $vendorId)
                        ->exists();

                    if (!$vendorExists) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.not_found'),
                            ],
                        ]);
                    }

                    $vendor = DB::table($vendorTable)
                        ->where('id', $vendorId)
                        ->first([
                            'id',
                            'status_pkp',
                            'jenis_pembayaran',
                            'top',
                        ]);

                    if (!$vendor) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.not_found'),
                            ],
                        ]);
                    }

                    $vendorStatusPkp = $vendor->status_pkp ?? null;

                    $vendorJenisPembayaranSnapshot = strtoupper(
                        trim((string) ($vendor->jenis_pembayaran ?? '')),
                    );

                    $vendorTopSnapshot = (int) (
                        $vendor->top
                        ?? 0
                    );

                    $vendorStatusPkpNormalized = strtoupper(
                        trim(
                            (string) $vendorStatusPkp,
                        ),
                    );

                    $isPkpVendor = in_array(
                        $vendorStatusPkpNormalized,
                        [
                            'PKP',
                        ],
                        true,
                    );

                    $poStatusPkpSnapshot = $isPkpVendor
                        ? 'PKP'
                        : 'NON_PKP';

                    $subTotalItems = collect($preparedItems)
                        ->sum(function (array $preparedItem): float {
                            return (float) (
                                $preparedItem['subtotal']
                                ?? 0
                            );
                        });

                    /*
                 * Sesuaikan jika rule PPN aplikasi berubah.
                 */
                    $subtotalAmount = round(
                        $subTotalItems,
                        2,
                    );

                    if ($isPkpVendor) {
                        $dppAmount = round(
                            $subtotalAmount * 11 / 12,
                            2,
                        );

                        $ppnAmount = round(
                            $dppAmount * 0.12,
                            2,
                        );

                        $totalPoAmount = round(
                            $subtotalAmount + $ppnAmount,
                            2,
                        );
                    } else {
                        $dppAmount = 0.0;
                        $ppnAmount = 0.0;

                        $totalPoAmount = $subtotalAmount;
                    }

                    /*
                |--------------------------------------------------------------------------
                | Create PO
                |--------------------------------------------------------------------------
                | Cabang dan department berasal dari PR di database.
                |--------------------------------------------------------------------------
                */
                    $nomorPo = $this
                        ->generateDraftPONumber();

                    $po = PurchaseOrder::create([
                        'nomor_po' => $nomorPo,

                        'tanggal_po'
                        => $validated['tanggal_po'],

                        'vendor_id'
                        => $vendorId,

                        'cabang'
                        => $sourceCabangId,

                        'id_department'
                        => $sourceDepartmentId,

                        'notes'
                        => $clean(
                            $validated['notes']
                                ?? '',
                        ),

                        'total_nilai'
                        => $totalPoAmount,

                        'dpp'
                        => $dppAmount,

                        'ppn'
                        => $ppnAmount,

                        'status_pkp' => $poStatusPkpSnapshot,

                        'jenis_pembayaran' => $vendorJenisPembayaranSnapshot,
                        'top' => $vendorTopSnapshot,

                        'status' => 'DRAFT',

                        'created_by'
                        => (int) $user->id,
                    ]);

                    $po->purchaseRequests()->sync(
                        $purchaseRequestIds->all(),
                    );

                    /*
                |--------------------------------------------------------------------------
                | Simpan Lampiran Purchase Order
                |--------------------------------------------------------------------------
                | Konsep sama dengan lampiran Purchase Requisition: disimpan di
                | storage/app/public/syopv4/uploads/purchase_orders/lampiran/{po_id},
                | folder otomatis dibuat apabila belum pernah ada di server.
                |--------------------------------------------------------------------------
                */
                    if ($request->hasFile('lampiran_po')) {
                        $folder = "syopv4/uploads/purchase_orders/lampiran/{$po->id}";

                        Storage::disk('public')->makeDirectory($folder);

                        $fullFolderPath = storage_path('app/public/' . $folder);

                        if (\Illuminate\Support\Facades\File::exists($fullFolderPath)) {
                            @chmod($fullFolderPath, 0777);
                        }

                        foreach ($request->file('lampiran_po') as $file) {
                            if (!$file || !$file->isValid()) {
                                continue;
                            }

                            $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                            $extension = strtolower($file->getClientOriginalExtension());

                            $safeOriginalName = \Illuminate\Support\Str::slug($originalName);

                            if ($safeOriginalName === '') {
                                $safeOriginalName = 'file';
                            }

                            $filename = str_replace('/', '-', $po->nomor_po)
                                . '_' . now()->format('YmdHis')
                                . '_' . uniqid()
                                . '_' . $safeOriginalName
                                . '.' . $extension;

                            $path = $file->storeAs($folder, $filename, 'public');

                            $storedPaths[] = $path;

                            $fullFilePath = storage_path('app/public/' . $path);

                            if (\Illuminate\Support\Facades\File::exists($fullFilePath)) {
                                @chmod($fullFilePath, 0777);
                            }

                            PoAttachment::create([
                                'purchase_order_id' => $po->id,
                                'filename'          => $filename,
                                'original_filename' => $file->getClientOriginalName(),
                                'mime_type'         => $file->getMimeType(),
                                'file_size'         => $file->getSize(),
                                'filepath'          => $path,
                            ]);
                        }
                    }

                    /*
                |--------------------------------------------------------------------------
                | Create PO Items dan update outstanding
                |--------------------------------------------------------------------------
                */
                    foreach ($preparedItems as $preparedItem) {
                        /** @var PurchaseRequestItem $prItem */
                        $prItem = $preparedItem['model'];

                        PurchaseOrderItem::create([
                            'purchase_order_id'
                            => $po->id,

                            'purchase_request_item_id'
                            => $prItem->id,

                            'nama_item'
                            => $preparedItem['nama_item'],

                            'qty'
                            => $preparedItem['qty'],

                            'satuan'
                            => $preparedItem['satuan'],

                            'spesifikasi'
                            => $preparedItem['spesifikasi'],

                            'keterangan'
                            => $preparedItem['keterangan'],

                            /*
                         * Harga unit yang tersimpan adalah harga unit dari PO,
                         * bukan harga unit asli dari PR.
                         */
                            'harga_unit'
                            => $preparedItem['harga_unit'],

                            'subtotal'
                            => $preparedItem['subtotal'],
                        ]);

                        $prItem->qty_po
                            = (float) (
                                $prItem->qty_po
                                ?? 0
                            )
                            + (float) $preparedItem['qty'];

                        $prItem->qty_outstanding
                            = max(
                                (float) $prItem->qty
                                    - (float) $prItem->qty_po,
                                0,
                            );

                        $prItem->save();
                    }

                    foreach (
                        $purchaseRequestIds as $purchaseRequestId
                    ) {
                        $this->poRollbackService->refreshPurchaseRequestPOStatus(
                            (int) $purchaseRequestId,
                        );
                    }

                    return $po;
                },
            );

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.store.success'),
                'data' => [
                    'id' => (int) $po->id,
                    'public_id' => $po->encrypted_id,
                    'nomor_po' => $po->nomor_po,
                ],
            ], 201);
        } catch (ValidationException $e) {
            $this->deleteStoredAttachmentFiles($storedPaths);

            throw $e;
        } catch (AuthorizationException $e) {
            $this->deleteStoredAttachmentFiles($storedPaths);

            Log::warning('[Purchase Order] Store - forbidden', [
                'message' => $e->getMessage(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (\Throwable $e) {
            $this->deleteStoredAttachmentFiles($storedPaths);

            Log::error(
                '[Purchase Order] Store error',
                [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'request' => $request->all(),
                    'user_id' => $request->user()?->id,
                ],
            );

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.store.failed'),
                'error_code' => 'purchase_order.store_failed',
                'error' => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    /**
     * Hapus file lampiran yang sudah terlanjur tersimpan di disk apabila
     * proses penyimpanan Purchase Order gagal setelah file diunggah.
     *
     * @param string[] $paths
     */
    private function deleteStoredAttachmentFiles(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if ($path && Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            } catch (\Throwable $e) {
                Log::error('[Purchase Order] Cleanup attachment file error', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'path' => $path,
                ]);
            }
        }
    }

    public function edit($publicId, Request $request)
    {
        return $this->show($publicId, $request);
    }

    public function show($publicId, Request $request)
    {
        try {
            $id = Crypt::decryptString($publicId);

            $po = PurchaseOrder::with([
                'vendor:id,nama_vendor,status_pkp,jenis_pembayaran,top',
                'cabangData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'purchaseRequests:id,nomor_pr,tanggal_pr,total_amount,recommended_vendor_id,cabang,id_department,special_document_type_id',
                'purchaseRequests.recommendedVendor:id,nama_vendor,status_pkp,jenis_pembayaran,top',
                'purchaseRequests.specialDocumentType:id,code,name',
                'purchaseRequests.attachments',
                'purchaseRequests.items.unit',
                'items.unit:id,kode,nama',
                'items.purchaseRequestItem.unit',

                /*
                | Material group tidak disimpan pada item PO. Diambil dari item
                | PR asalnya supaya tidak ada dua sumber kebenaran yang bisa
                | berbeda bila grup pada PR diubah.
                */
                'items.purchaseRequestItem.materialGroup:id,code,name',
                'attachments',
                'creator',
                'requesterSigner',
                'approvals',
            ])->findOrFail($id);

            $items = $po->getRelation('items');
            $purchaseRequests = $po->getRelation('purchaseRequests');

            /*
        |--------------------------------------------------------------------------
        | Approval yang bisa diproses user login
        |--------------------------------------------------------------------------
        | Sama seperti index(), supaya tombol Approve/Reject di modal detail
        | punya sumber kebenaran yang identik dengan list.
        |--------------------------------------------------------------------------
        */
            $currentApproval = $this->poApprovalService
                ->getUserCurrentApproval(
                    $po,
                    $request->user(),
                );

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.show.loaded'),
                'data' => [
                    'id' => $po->id,
                    'public_id' => $po->encrypted_id,

                    'can_approve' => (
                        strtoupper(trim((string) $po->status)) === 'IN PROGRESS'
                        && $currentApproval !== null
                    ),

                    'approval_id' => $currentApproval?->id,

                    'approval_step_order' => $currentApproval
                        ? (int) $currentApproval->step_order
                        : null,

                    'approval_label' => $currentApproval?->label,

                    /*
                    | Riwayat revisinya, terbaru lebih dulu; revision_open
                    | hanya terisi selama dokumennya masih di tangan
                    | pemohon.
                    */
                    'revision_count' => (int) ($po->revision_count ?? 0),
                    'revisions' => app(DocumentRevisionService::class)->riwayat($po),
                    'revision_open' => ($revisiTerbuka = $po->openRevision())
                        ? app(DocumentRevisionService::class)->sajikan($revisiTerbuka)
                        : null,

                    'nomor_po' => $po->nomor_po,
                    'tanggal_po' => $po->tanggal_po
                        ? \Carbon\Carbon::parse($po->tanggal_po)->format('Y-m-d')
                        : null,

                    'vendor_data' => $po->vendor ? [
                        'vendor_id' => $po->vendor->id,
                        'id' => $po->vendor->id,
                        'nama_vendor' => $po->vendor->nama_vendor ?? '-',
                        'status_pkp' => $po->status_pkp ?? 'NON_PKP',
                        'jenis_pembayaran' => $po->jenis_pembayaran ?? null,
                        'top' => $po->top ?? null,
                    ] : null,

                    'cabang_id' => $po->cabang,
                    'cabang' => $po->cabangData
                        ? ($po->cabangData->inisial_cabang ?? '-')
                        : '-',

                    'department_id' => $po->id_department,
                    'department' => $po->departmentData
                        ? ($po->departmentData->kode ?? '-')
                        : '-',

                    'dpp' => $po->dpp,
                    'ppn' => $po->ppn,
                    'total_nilai' => $po->total_nilai,
                    'status' => $po->status,
                    'status_receive' => $po->status_receive,
                    'notes' => $po->notes,

                    'created_at' => $po->created_at,
                    'created_by' => $po->created_by,
                    'created_by_name' => $po->creator?->name ?? '-',

                    'submitted_at' => $po->submitted_at,
                    'submitted_by' => $po->requester_signed_by,
                    'submitted_by_name' => $po->requesterSigner?->name ?? '-',

                    'attachments' => $po->getRelation('attachments')->map(function (PoAttachment $attachment) {
                        return [
                            'id' => $attachment->id,
                            'filename' => $attachment->filename,
                            'original_filename' => $attachment->original_filename,
                            'mime_type' => $attachment->mime_type,
                            'file_size' => $attachment->file_size,
                            'filepath' => $attachment->filepath,
                            'file_url' => $attachment->filepath
                                ? Storage::disk('public')->url($attachment->filepath)
                                : null,
                        ];
                    })->values(),

                    'purchase_requests' => $purchaseRequests->map(function ($pr) use ($items) {
                        return [
                            'id' => $pr->id,
                            'public_id' => $pr->encrypted_id ?? null,
                            'nomor_pr' => $pr->nomor_pr,
                            'tanggal_pr' => $pr->tanggal_pr,
                            'total_amount' => (float) ($pr->total_amount ?? 0),

                            /*
                            | Bernilai null untuk PR biasa, sehingga frontend
                            | dapat menyembunyikan penandanya sepenuhnya.
                            */
                            'special_document_type' => $pr->specialDocumentType ? [
                                'id' => $pr->specialDocumentType->id,
                                'code' => $pr->specialDocumentType->code,
                                'name' => $pr->specialDocumentType->name,
                            ] : null,

                            'recommended_vendor_id' => $pr->recommended_vendor_id,
                            'recommended_vendor' => $pr->recommendedVendor ? [
                                'id' => $pr->recommendedVendor->id,
                                'nama_vendor' => $pr->recommendedVendor->nama_vendor ?? '-',
                                'status_pkp' => $pr->recommendedVendor->status_pkp ?? 'NON_PKP',
                                'jenis_pembayaran' => $pr->recommendedVendor->jenis_pembayaran ?? null,
                                'top' => $pr->recommendedVendor->top ?? null,
                            ] : null,

                            /*
                        |--------------------------------------------------------------------------
                        | Attachment PR
                        |--------------------------------------------------------------------------
                        | Ditampilkan di Detail PO pada bagian PR terkait.
                        |--------------------------------------------------------------------------
                        */
                            'attachments' => $pr->relationLoaded('attachments')
                                ? $pr->attachments->map(function ($attachment) {
                                    $filePath = $attachment->file_path
                                        ?? $attachment->filepath
                                        ?? $attachment->path
                                        ?? null;

                                    $fileUrl = null;

                                    if ($filePath) {
                                        $fileUrl = filter_var(
                                            $filePath,
                                            FILTER_VALIDATE_URL,
                                        )
                                            ? $filePath
                                            : asset('storage/' . ltrim((string) $filePath, '/'));
                                    }

                                    return [
                                        'id' => $attachment->id,
                                        'filename' => $attachment->filename
                                            ?? $attachment->file_name
                                            ?? $attachment->original_filename
                                            ?? 'Lampiran PR',
                                        'original_filename' => $attachment->original_filename
                                            ?? $attachment->filename
                                            ?? $attachment->file_name
                                            ?? 'Lampiran PR',
                                        'filepath' => $fileUrl,
                                        'file_url' => $fileUrl,
                                        'file_path' => $filePath,
                                        'file_size' => $attachment->file_size
                                            ?? $attachment->size
                                            ?? null,
                                        'mime_type' => $attachment->mime_type
                                            ?? $attachment->type
                                            ?? null,
                                    ];
                                })->values()
                                : [],

                            'items' => $pr->items->map(function ($prItem) use ($items) {
                                $currentPoItem = $items
                                    ->where('purchase_request_item_id', $prItem->id)
                                    ->first();

                                $currentPoQty = $currentPoItem
                                    ? (float) ($currentPoItem->qty ?? 0)
                                    : 0;

                                $qtyPr = (float) ($prItem->qty ?? 0);
                                $qtyPoRaw = (float) ($prItem->qty_po ?? 0);
                                $qtyOutstandingRaw = (float) ($prItem->qty_outstanding ?? 0);

                                $qtyPoExisting = max($qtyPoRaw - $currentPoQty, 0);
                                $editableOutstanding = $qtyOutstandingRaw + $currentPoQty;

                                return [
                                    'id' => $prItem->id,
                                    'purchase_request_item_id' => $prItem->id,
                                    'purchase_request_id' => $prItem->purchase_request_id,

                                    'nama_item' => $prItem->nama_item ?? '-',
                                    'qty' => $qtyPr,
                                    'qty_pr' => $qtyPr,
                                    'qty_po' => $qtyPoExisting,
                                    'qty_po_existing' => $qtyPoExisting,
                                    'qty_outstanding' => $editableOutstanding,

                                    'satuan_id' => $prItem->satuan,
                                    'satuan' => [
                                        'id' => $prItem->unit?->id,
                                        'kode' => $prItem->unit?->kode ?? '-',
                                        'nama' => $prItem->unit?->nama ?? '-',
                                    ],
                                    'unit' => [
                                        'id' => $prItem->unit?->id,
                                        'kode' => $prItem->unit?->kode ?? '-',
                                        'nama' => $prItem->unit?->nama ?? '-',
                                    ],

                                    'harga_unit' => (float) ($prItem->harga_unit ?? $currentPoItem?->harga_unit ?? 0),
                                    'subtotal' => (float) ($prItem->subtotal ?? 0),
                                    'keterangan' => $prItem->keterangan ?? '-',

                                    /*
                            |--------------------------------------------------------------------------
                            | Penanda tambahan untuk FE
                            |--------------------------------------------------------------------------
                            | Tidak wajib dipakai, tapi aman untuk debugging.
                            |--------------------------------------------------------------------------
                            */
                                    'is_in_current_po' => $currentPoItem ? true : false,
                                    'current_po_qty' => $currentPoQty,
                                ];
                            })->values(),
                        ];
                    })->values(),

                    'items' => $items->map(function ($item) {
                        $prItem = $item->purchaseRequestItem;

                        $qtyPo = (float) ($item->qty ?? 0);
                        $qtyReceived = (float) ($item->qty_received ?? 0);
                        $qtyOutstandingReceive = $item->qty_outstanding_receive !== null
                            ? (float) $item->qty_outstanding_receive
                            : max($qtyPo - $qtyReceived, 0);

                        return [
                            'id' => $item->id,
                            'purchase_order_item_id' => $item->id,

                            'purchase_request_id' => $prItem->purchase_request_id ?? $item->purchase_request_id ?? null,
                            'purchase_request_item_id' => $item->purchase_request_item_id,

                            'nama_item' => $item->nama_item,

                            /*
                            | Diturunkan dari item PR, bukan disimpan di item PO.
                            | Bernilai null untuk item lama yang belum punya grup.
                            */
                            'material_group' => $prItem?->materialGroup ? [
                                'id' => $prItem->materialGroup->id,
                                'code' => $prItem->materialGroup->code,
                                'name' => $prItem->materialGroup->name,
                            ] : null,

                            'qty' => $qtyPo,

                            'qty_received' => $qtyReceived,
                            'qty_outstanding_receive' => $qtyOutstandingReceive,

                            'satuan_id' => $item->satuan,
                            'satuan' => $item->unit->nama ?? $item->unit->kode ?? $item->satuan,
                            'unit' => [
                                'id' => $item->unit->id ?? null,
                                'kode' => $item->unit->kode ?? '-',
                                'nama' => $item->unit->nama ?? '-',
                            ],

                            'harga_unit' => $item->harga_unit,
                            'subtotal' => $item->subtotal,
                            'keterangan' => $item->keterangan,

                            'purchase_request_item' => $prItem ? [
                                'id' => $prItem->id,
                                'purchase_request_item_id' => $prItem->id,
                                'purchase_request_id' => $prItem->purchase_request_id,
                                'nama_item' => $prItem->nama_item ?? $item->nama_item,
                                'qty' => $prItem->qty,
                                'qty_pr' => $prItem->qty,
                                'qty_po' => $prItem->qty_po,
                                'qty_outstanding' => $prItem->qty_outstanding,
                                'satuan_id' => $prItem->satuan,
                                'unit' => [
                                    'id' => $prItem->unit?->id,
                                    'kode' => $prItem->unit?->kode ?? '-',
                                    'nama' => $prItem->unit?->nama ?? '-',
                                ],
                            ] : null,
                        ];
                    })->values(),

                    'approvals' => $po->approvals
                        ->sortBy('step_order')
                        ->map(function ($approval) {
                            return [
                                'id' => $approval->id,
                                'step_order' => $approval->step_order,
                                'label' => $approval->label,
                                'approver_type' => $approval->approver_type,
                                'approver_id' => $approval->approver_id,
                                'approver_name_snapshot' => $approval->approver_name_snapshot,
                                'status' => $approval->status,
                                'approved_at' => $approval->approved_at,
                                'rejected_at' => $approval->rejected_at,
                                'signed_at' => $approval->signed_at,
                                'notes' => $approval->notes,
                            ];
                        })
                        ->values(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[Purchase Order] Show error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.show.load_failed'),
                'data' => null,
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(
        Request $request,
        string $publicId,
    ): JsonResponse {
        $user = $request->user();

        /*
        |--------------------------------------------------------------------------
        | Permission Update
        |--------------------------------------------------------------------------
        */
        if (
            !$user
            || !$user->hasPermission(
                'purchase_order.update',
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.update.forbidden'),
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | Decrypt Public ID
        |--------------------------------------------------------------------------
        */
        try {
            $id = (int) Crypt::decryptString(
                $publicId,
            );
        } catch (DecryptException $e) {
            Log::warning('[Purchase Order] Update - invalid id', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.update.invalid_id'),
            ], 404);
        }

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        | subtotal, jenis_pembayaran, dan top tidak divalidasi karena hanya UI FE.
        |--------------------------------------------------------------------------
        */
        $validated = $request->validate([
            'tanggal_po' => [
                'required',
                'date_format:Y-m-d',
            ],

            'vendor_id' => [
                'required',
                'integer',
                'min:1',
                'exists:master_vendor,id',
            ],

            'cabang' => [
                'required',
                'integer',
                'min:1',
            ],

            'id_department' => [
                'required',
                'integer',
                'min:1',
            ],

            'notes' => [
                'nullable',
                'string',
            ],

            'total_nilai' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'dpp' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'ppn' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'purchase_request_ids' => [
                'required',
                'array',
                'min:1',
            ],

            'purchase_request_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:purchase_requests,id',
            ],

            'items' => [
                'required',
                'array',
                'min:1',
            ],

            'items.*.purchase_request_id' => [
                'required',
                'integer',
                'exists:purchase_requests,id',
            ],

            'items.*.purchase_request_item_id' => [
                'required',
                'integer',
                'distinct',
                'exists:purchase_request_items,id',
            ],

            'items.*.nama_item' => [
                'required',
                'string',
            ],

            'items.*.qty' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'items.*.satuan' => [
                'required',
                'integer',
                'exists:units,id',
            ],

            /*
        |--------------------------------------------------------------------------
        | Harga Unit
        |--------------------------------------------------------------------------
        | Sengaja tidak langsung pakai rule numeric agar tetap aman jika FE
        | mengirim format uang seperti "2.000.000" atau "Rp 2.000.000".
        | Nilai tetap dinormalisasi dan divalidasi manual di bawah.
        |--------------------------------------------------------------------------
        */
            'items.*.harga_unit' => [
                'required',
            ],

            'items.*.spesifikasi' => [
                'nullable',
                'string',
            ],

            'items.*.keterangan' => [
                'nullable',
                'string',
            ],

            /*
        |--------------------------------------------------------------------------
        | Lampiran Purchase Order
        |--------------------------------------------------------------------------
        | Minimal 1 lampiran wajib tersisa (lampiran lama yang dipertahankan
        | ditambah lampiran baru), divalidasi manual di bawah karena mencakup
        | dua field sekaligus (existing_attachment_ids + lampiran_po).
        |--------------------------------------------------------------------------
        */
            'existing_attachment_ids' => [
                'nullable',
                'string',
            ],

            'lampiran_po.*' => [
                'sometimes',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'max:3072',
            ],
        ]);

        $existingAttachmentIds = json_decode(
            $request->existing_attachment_ids ?? '[]',
            true,
        );

        if (!is_array($existingAttachmentIds)) {
            $existingAttachmentIds = [];
        }

        $newAttachmentCount = $request->hasFile('lampiran_po')
            ? count($request->file('lampiran_po'))
            : 0;

        if (count($existingAttachmentIds) + $newAttachmentCount < 1) {
            throw ValidationException::withMessages([
                'lampiran_po' => [
                    __('purchase_order_messages.lampiran.min_required'),
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Permission Department
        |--------------------------------------------------------------------------
        */
        $departmentPermissionCode = 'purchase_order.create';

        $requestedDepartmentId = (int) (
            $validated['id_department']
        );

        if (
            !$user->canAccessDepartmentForPermission(
                $departmentPermissionCode,
                $requestedDepartmentId,
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.update.department_forbidden'),
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | Sanitizer
        |--------------------------------------------------------------------------
        */
        $clean = static function (mixed $value): string {
            if ($value === null) {
                return '';
            }

            $text = trim((string) $value);

            for ($i = 0; $i < 3; $i++) {
                $decoded = html_entity_decode(
                    $text,
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8',
                );

                if ($decoded === $text) {
                    break;
                }

                $text = $decoded;
            }

            $text = strip_tags($text);
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

            return trim($text);
        };

        /*
        |--------------------------------------------------------------------------
        | Normalize Money Input
        |--------------------------------------------------------------------------
        | Mendukung:
        | - 2000000
        | - "2000000"
        | - "2.000.000"
        | - "Rp 2.000.000"
        | - "2.000.000,50"
        |--------------------------------------------------------------------------
        */
        $normalizeMoney = static function (
            mixed $value,
            string $field,
        ): float {
            if (
                is_int($value)
                || is_float($value)
            ) {
                $amount = (float) $value;

                if ($amount < 0) {
                    throw ValidationException::withMessages([
                        $field => [
                            __('purchase_order_messages.item.unit_price_negative'),
                        ],
                    ]);
                }

                return $amount;
            }

            $text = trim((string) $value);

            if ($text === '') {
                throw ValidationException::withMessages([
                    $field => [
                        __('purchase_order_messages.item.unit_price_required'),
                    ],
                ]);
            }

            $normalizedText = str_replace(
                [
                    'Rp',
                    'rp',
                    'IDR',
                    'idr',
                    ' ',
                ],
                '',
                $text,
            );

            /*
        |--------------------------------------------------------------------------
        | Format Indonesia:
        | 2.000.000,50 -> 2000000.50
        |--------------------------------------------------------------------------
        */
            if (
                str_contains($normalizedText, '.')
                && str_contains($normalizedText, ',')
            ) {
                $normalizedText = str_replace('.', '', $normalizedText);
                $normalizedText = str_replace(',', '.', $normalizedText);
            }
            /*
        |--------------------------------------------------------------------------
        | Format ribuan Indonesia:
        | 2.000.000 -> 2000000
        |--------------------------------------------------------------------------
        */ elseif (
                preg_match(
                    '/^\d{1,3}(\.\d{3})+$/',
                    $normalizedText,
                )
            ) {
                $normalizedText = str_replace('.', '', $normalizedText);
            }
            /*
        |--------------------------------------------------------------------------
        | Format decimal pakai koma:
        | 2000000,50 -> 2000000.50
        |--------------------------------------------------------------------------
        */ else {
                $normalizedText = str_replace(',', '.', $normalizedText);
            }

            if (!is_numeric($normalizedText)) {
                throw ValidationException::withMessages([
                    $field => [
                        __('purchase_order_messages.item.unit_price_numeric'),
                    ],
                ]);
            }

            $amount = (float) $normalizedText;

            if ($amount < 0) {
                throw ValidationException::withMessages([
                    $field => [
                        __('purchase_order_messages.item.unit_price_negative'),
                    ],
                ]);
            }

            return $amount;
        };

        /*
        |--------------------------------------------------------------------------
        | Normalize PR IDs
        |--------------------------------------------------------------------------
        */
        $purchaseRequestIds = collect(
            $validated['purchase_request_ids'],
        )
            ->map(fn($prId): int => (int) $prId)
            ->filter(fn($prId): bool => $prId > 0)
            ->unique()
            ->values();

        $itemPayloads = collect(
            $validated['items'],
        )->values();

        /*
        |--------------------------------------------------------------------------
        | PR IDs dari Items
        |--------------------------------------------------------------------------
        */
        $itemPurchaseRequestIds = $itemPayloads
            ->pluck('purchase_request_id')
            ->map(fn($prId): int => (int) $prId)
            ->filter(fn($prId): bool => $prId > 0)
            ->unique()
            ->values();

        $normalizedHeaderPrIds = $purchaseRequestIds
            ->sort()
            ->values()
            ->all();

        $normalizedItemPrIds = $itemPurchaseRequestIds
            ->sort()
            ->values()
            ->all();

        if ($normalizedHeaderPrIds !== $normalizedItemPrIds) {
            throw ValidationException::withMessages([
                'purchase_request_ids' => [
                    __('purchase_order_messages.purchase_request.mismatch_with_items'),
                ],
            ]);
        }

        $storedPaths = [];

        /*
        | Revisi yang baru ditandai dikerjakan, bila memang ada.
        |
        | Dideklarasikan di LUAR transaksinya dan ditangkap dengan referensi:
        | yang diisi di dalam closure tidak keluar sendiri, dan kabar yang
        | bergantung padanya akan diam tanpa ada yang tahu kenapa.
        */
        $revisiBerjalan = null;

        try {
            $po = DB::transaction(
                function () use (
                    $id,
                    $validated,
                    $user,
                    $clean,
                    $normalizeMoney,
                    $purchaseRequestIds,
                    $itemPayloads,
                    $requestedDepartmentId,
                    $departmentPermissionCode,
                    $request,
                    $existingAttachmentIds,
                    &$storedPaths,
                    &$revisiBerjalan,
                ) {
                    /*
                |--------------------------------------------------------------------------
                | Lock Purchase Order
                |--------------------------------------------------------------------------
                */
                    $po = PurchaseOrder::query()
                        ->lockForUpdate()
                        ->findOrFail($id);

                    /*
                    |----------------------------------------------------------
                    | Draft, dan dokumen yang sedang butuh revisi
                    |----------------------------------------------------------
                    | Keduanya sama-sama berada di tangan pemohon dan tidak
                    | sedang menunggu keputusan siapa pun -- itulah yang
                    | membuat keduanya boleh disunting.
                    |
                    | Kuota item PR yang dipakai PO ini tetap tercatat selama
                    | status itu, sama seperti saat ia masih draft, dan jalur
                    | penyuntingan yang sama pula yang menghitung ulang
                    | alokasinya. Tidak ada aturan baru yang perlu ditulis di
                    | sini.
                    |----------------------------------------------------------
                    */
                    $statusSaatIni = strtoupper(trim((string) $po->status));
                    $sedangDirevisi = $statusSaatIni === PurchaseOrder::STATUS_NEED_REVISION;

                    if (
                        !in_array(
                            $statusSaatIni,
                            [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_NEED_REVISION],
                            true,
                        )
                    ) {
                        throw ValidationException::withMessages([
                            'status' => [
                                __('fund_request_messages.return_for_revision.editable_only'),
                            ],
                        ]);
                    }

                    /*
                |--------------------------------------------------------------------------
                | PR Lama
                |--------------------------------------------------------------------------
                */
                    $oldPrIds = $po
                        ->purchaseRequests()
                        ->pluck('purchase_requests.id')
                        ->map(fn($prId): int => (int) $prId)
                        ->unique()
                        ->values();

                    /*
                |--------------------------------------------------------------------------
                | Item PO Lama
                |--------------------------------------------------------------------------
                */
                    $oldPoItems = PurchaseOrderItem::query()
                        ->where(
                            'purchase_order_id',
                            $po->id,
                        )
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->get([
                            'id',
                            'purchase_request_item_id',
                            'qty',
                        ]);

                    $oldQtyByPrItemId = $oldPoItems
                        ->groupBy(
                            fn(PurchaseOrderItem $item): int =>
                            (int) $item->purchase_request_item_id,
                        )
                        ->map(
                            fn($items): float =>
                            (float) $items->sum('qty'),
                        );

                    /*
                |--------------------------------------------------------------------------
                | Lock Purchase Requests Baru
                |--------------------------------------------------------------------------
                */
                    $purchaseRequests = PurchaseRequest::query()
                        ->whereIn(
                            'id',
                            $purchaseRequestIds->all(),
                        )
                        ->lockForUpdate()
                        ->get([
                            'id',
                            'nomor_pr',
                            'cabang',
                            'id_department',
                            'status',
                            'status_po',

                            /*
                            | Wajib ikut diambil. Tanpa kolom ini nilainya
                            | selalu null sehingga pemeriksaan pencampuran
                            | tipe dokumen lolos diam-diam.
                            */
                            'special_document_type_id',
                        ])
                        ->keyBy(
                            fn(PurchaseRequest $pr): int =>
                            (int) $pr->id,
                        );

                    if (
                        $purchaseRequests->count()
                        !== $purchaseRequestIds->count()
                    ) {
                        throw ValidationException::withMessages([
                            'purchase_request_ids' => [
                                __('purchase_order_messages.purchase_request.not_found'),
                            ],
                        ]);
                    }

                    /*
                |--------------------------------------------------------------------------
                | Validasi Status PR
                |--------------------------------------------------------------------------
                */
                    foreach ($purchaseRequests as $purchaseRequest) {
                        $prStatus = strtoupper(
                            trim(
                                (string) $purchaseRequest->status,
                            ),
                        );

                        if ($prStatus !== 'APPROVED') {
                            throw ValidationException::withMessages([
                                'purchase_request_ids' => [
                                    __('purchase_order_messages.purchase_request.not_approved', ['nomor_pr' => $purchaseRequest->nomor_pr]),
                                ],
                            ]);
                        }

                        $statusPo = $purchaseRequest->status_po !== null
                            ? strtoupper(
                                trim(
                                    (string) $purchaseRequest->status_po,
                                ),
                            )
                            : null;

                        $isExistingPurchaseRequest = $oldPrIds->contains(
                            (int) $purchaseRequest->id,
                        );

                        $allowedStatuses = $isExistingPurchaseRequest
                            ? [
                                'OPEN',
                                'PARTIAL',
                                'CLOSED',
                            ]
                            : [
                                'OPEN',
                                'PARTIAL',
                            ];

                        if (
                            $statusPo !== null
                            && !in_array(
                                $statusPo,
                                $allowedStatuses,
                                true,
                            )
                        ) {
                            throw ValidationException::withMessages([
                                'purchase_request_ids' => [
                                    __('purchase_order_messages.purchase_request.no_longer_processable_update', ['nomor_pr' => $purchaseRequest->nomor_pr]),
                                ],
                            ]);
                        }
                    }

                    /*
                |--------------------------------------------------------------------------
                | Seluruh PR Harus Satu Department
                |--------------------------------------------------------------------------
                */
                    $sourceDepartmentIds = $purchaseRequests
                        ->pluck('id_department')
                        ->map(
                            fn($departmentId): int =>
                            (int) $departmentId,
                        )
                        ->unique()
                        ->values();

                    if ($sourceDepartmentIds->count() !== 1) {
                        throw ValidationException::withMessages([
                            'purchase_request_ids' => [
                                __('purchase_order_messages.purchase_request.department_mismatch'),
                            ],
                        ]);
                    }

                    $sourceDepartmentId = (int) (
                        $sourceDepartmentIds->first()
                    );

                    if ($sourceDepartmentId !== $requestedDepartmentId) {
                        throw ValidationException::withMessages([
                            'id_department' => [
                                __('purchase_order_messages.id_department_mismatch'),
                            ],
                        ]);
                    }

                    if (
                        !$user->canAccessDepartmentForPermission(
                            $departmentPermissionCode,
                            $sourceDepartmentId,
                        )
                    ) {
                        throw new AuthorizationException(
                            'Anda tidak memiliki akses memperbarui Purchase Order untuk department Purchase Request tersebut.',
                        );
                    }

                    /*
                |--------------------------------------------------------------------------
                | Seluruh PR Harus Satu Cabang
                |--------------------------------------------------------------------------
                */
                    $sourceCabangIds = $purchaseRequests
                        ->pluck('cabang')
                        ->map(fn($cabangId): int => (int) $cabangId)
                        ->unique()
                        ->values();

                    if ($sourceCabangIds->count() !== 1) {
                        throw ValidationException::withMessages([
                            'purchase_request_ids' => [
                                __('purchase_order_messages.purchase_request.cabang_mismatch'),
                            ],
                        ]);
                    }

                    $sourceCabangId = (int) (
                        $sourceCabangIds->first()
                    );

                    if ($sourceCabangId !== (int) $validated['cabang']) {
                        throw ValidationException::withMessages([
                            'cabang' => [
                                __('purchase_order_messages.cabang_mismatch'),
                            ],
                        ]);
                    }

                    $this->assertConsistentSpecialDocumentType(
                        $purchaseRequests,
                    );

                    /*
                |--------------------------------------------------------------------------
                | Lock Purchase Request Items
                |--------------------------------------------------------------------------
                */
                    $purchaseRequestItemIds = $itemPayloads
                        ->pluck('purchase_request_item_id')
                        ->map(fn($itemId): int => (int) $itemId)
                        ->filter(fn($itemId): bool => $itemId > 0)
                        ->unique()
                        ->values();

                    $purchaseRequestItems = PurchaseRequestItem::query()
                        ->whereIn(
                            'id',
                            $purchaseRequestItemIds->all(),
                        )
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy(
                            fn(PurchaseRequestItem $item): int =>
                            (int) $item->id,
                        );

                    if (
                        $purchaseRequestItems->count()
                        !== $purchaseRequestItemIds->count()
                    ) {
                        throw ValidationException::withMessages([
                            'items' => [
                                __('purchase_order_messages.purchase_request.items_not_found'),
                            ],
                        ]);
                    }

                    /*
                |--------------------------------------------------------------------------
                | Validasi dan Persiapkan Item
                |--------------------------------------------------------------------------
                */
                    $preparedItems = [];

                    foreach ($itemPayloads as $index => $itemPayload) {
                        $purchaseRequestItemId = (int) (
                            $itemPayload['purchase_request_item_id']
                        );

                        $payloadPurchaseRequestId = (int) (
                            $itemPayload['purchase_request_id']
                        );

                        $purchaseRequestItem = $purchaseRequestItems->get(
                            $purchaseRequestItemId,
                        );

                        if (!$purchaseRequestItem) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_item_id" => [
                                    __('purchase_order_messages.purchase_request.item_not_found'),
                                ],
                            ]);
                        }

                        if (
                            (int) $purchaseRequestItem->purchase_request_id
                            !== $payloadPurchaseRequestId
                        ) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_item_id" => [
                                    __('purchase_order_messages.purchase_request.item_mismatch'),
                                ],
                            ]);
                        }

                        if (
                            !$purchaseRequestIds->contains(
                                $payloadPurchaseRequestId,
                            )
                        ) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_id" => [
                                    __('purchase_order_messages.purchase_request.item_not_in_pr_list'),
                                ],
                            ]);
                        }

                        $qtyPr = (float) (
                            $purchaseRequestItem->qty
                            ?? 0
                        );

                        $qtyPoCurrent = (float) (
                            $purchaseRequestItem->qty_po
                            ?? 0
                        );

                        $oldQtyInCurrentPo = (float) (
                            $oldQtyByPrItemId->get(
                                $purchaseRequestItemId,
                                0,
                            )
                        );

                        $qtyPoFromOtherPurchaseOrders = max(
                            $qtyPoCurrent - $oldQtyInCurrentPo,
                            0,
                        );

                        $maxEditableQty = max(
                            $qtyPr - $qtyPoFromOtherPurchaseOrders,
                            0,
                        );

                        $qtyPoInput = (float) (
                            $itemPayload['qty']
                        );

                        if (
                            $maxEditableQty <= 0
                            || $qtyPoInput > $maxEditableQty
                        ) {
                            throw ValidationException::withMessages([
                                "items.$index.qty" => [
                                    __('purchase_order_messages.item.qty_exceeds_max_editable', ['item_name' => $purchaseRequestItem->nama_item, 'max_qty' => $maxEditableQty]),
                                ],
                            ]);
                        }

                        $unitId = (int) (
                            $purchaseRequestItem->satuan
                            ?? 0
                        );

                        if ($unitId <= 0) {
                            throw ValidationException::withMessages([
                                "items.$index.purchase_request_item_id" => [
                                    __('purchase_order_messages.item.unit_invalid', ['item_name' => $purchaseRequestItem->nama_item]),
                                ],
                            ]);
                        }

                        /*
                    |--------------------------------------------------------------------------
                    | Harga Unit PO
                    |--------------------------------------------------------------------------
                    | Harga unit sengaja diambil dari payload frontend, bukan dari
                    | purchase_request_items, karena pada Edit PO harga boleh diedit.
                    |--------------------------------------------------------------------------
                    */
                        $hargaUnit = $normalizeMoney(
                            $itemPayload['harga_unit'] ?? null,
                            "items.$index.harga_unit",
                        );

                        $itemSubtotal = round(
                            $qtyPoInput * $hargaUnit,
                            2,
                        );

                        $preparedItems[] = [
                            'model' => $purchaseRequestItem,
                            'nama_item' => $purchaseRequestItem->nama_item,
                            'qty' => $qtyPoInput,
                            'satuan' => $unitId,
                            'spesifikasi' => $clean(
                                $itemPayload['spesifikasi'] ?? '',
                            ),
                            'keterangan' => $clean(
                                $itemPayload['keterangan'] ?? '',
                            ),
                            'harga_unit' => $hargaUnit,
                            'subtotal' => $itemSubtotal,
                        ];
                    }

                    /*
                |--------------------------------------------------------------------------
                | Hitung DPP, PPN, dan Total PO dari Backend
                |--------------------------------------------------------------------------
                */
                    $vendorId = (int) $validated['vendor_id'];

                    $vendorTable = 'master_vendor';

                    if (!DB::getSchemaBuilder()->hasTable($vendorTable)) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.master_table_not_found'),
                            ],
                        ]);
                    }

                    if (
                        !DB::getSchemaBuilder()->hasColumn(
                            $vendorTable,
                            'status_pkp',
                        )
                    ) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.pkp_column_not_found'),
                            ],
                        ]);
                    }

                    $vendor = DB::table($vendorTable)
                        ->where('id', $vendorId)
                        ->first([
                            'id',
                            'status_pkp',
                            'jenis_pembayaran',
                            'top',
                        ]);

                    if (!$vendor) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.not_found'),
                            ],
                        ]);
                    }

                    $vendorJenisPembayaranSnapshot = strtoupper(
                        trim((string) ($vendor->jenis_pembayaran ?? '')),
                    );

                    $vendorTopSnapshot = (int) (
                        $vendor->top
                        ?? 0
                    );

                    $vendorStatusPkpNormalized = strtoupper(
                        trim(
                            (string) ($vendor->status_pkp ?? ''),
                        ),
                    );

                    $isPkpVendor = in_array(
                        $vendorStatusPkpNormalized,
                        [
                            'PKP',
                        ],
                        true,
                    );

                    $poStatusPkpSnapshot = $isPkpVendor
                        ? 'PKP'
                        : 'NON_PKP';

                    $subtotalAmount = round(
                        collect($preparedItems)
                            ->sum(function (array $preparedItem): float {
                                return (float) (
                                    $preparedItem['subtotal']
                                    ?? 0
                                );
                            }),
                        2,
                    );

                    /*
                |--------------------------------------------------------------------------
                | Rumus PKP mengikuti payload FE
                |--------------------------------------------------------------------------
                | subtotal item = nilai sebelum PPN
                | dpp = subtotal * 11 / 12
                | ppn = dpp * 12%
                | total = subtotal + ppn
                |--------------------------------------------------------------------------
                */
                    if ($isPkpVendor) {
                        $dppAmount = round(
                            $subtotalAmount * 11 / 12,
                            2,
                        );

                        $ppnAmount = round(
                            $dppAmount * 0.12,
                            2,
                        );

                        $totalPoAmount = round(
                            $subtotalAmount + $ppnAmount,
                            2,
                        );
                    } else {
                        $dppAmount = 0.0;
                        $ppnAmount = 0.0;
                        $totalPoAmount = $subtotalAmount;
                    }

                    /*
                |--------------------------------------------------------------------------
                | Update Header PO
                |--------------------------------------------------------------------------
                */
                    $purchaseOrderSchema = DB::getSchemaBuilder();

                    $purchaseOrderUpdateData = [
                        'tanggal_po' => $validated['tanggal_po'],
                        'cabang' => $sourceCabangId,
                        'id_department' => $sourceDepartmentId,
                        'notes' => $clean($validated['notes'] ?? ''),
                        'total_nilai' => $totalPoAmount,
                        'dpp' => $dppAmount,
                        'ppn' => $ppnAmount,
                        'status_pkp' => $poStatusPkpSnapshot,
                        'jenis_pembayaran' => $vendorJenisPembayaranSnapshot,
                        'top' => $vendorTopSnapshot,
                        'updated_at' => now(),
                    ];

                    if (
                        $purchaseOrderSchema->hasColumn(
                            'purchase_orders',
                            'vendor_id',
                        )
                    ) {
                        $purchaseOrderUpdateData['vendor_id'] = $vendorId;
                    }

                    if (
                        $purchaseOrderSchema->hasColumn(
                            'purchase_orders',
                            'id_vendor',
                        )
                    ) {
                        $purchaseOrderUpdateData['id_vendor'] = $vendorId;
                    }

                    if (
                        !$purchaseOrderSchema->hasColumn(
                            'purchase_orders',
                            'vendor_id',
                        )
                        && !$purchaseOrderSchema->hasColumn(
                            'purchase_orders',
                            'id_vendor',
                        )
                    ) {
                        throw ValidationException::withMessages([
                            'vendor_id' => [
                                __('purchase_order_messages.vendor.column_not_found'),
                            ],
                        ]);
                    }

                    if (
                        $purchaseOrderSchema->hasColumn(
                            'purchase_orders',
                            'keterangan',
                        )
                    ) {
                        $purchaseOrderUpdateData['keterangan'] = $clean(
                            $validated['notes'] ?? '',
                        );
                    }

                    Log::info('[Purchase Order] Update header payload', [
                        'purchase_order_id' => $po->id,
                        'old_vendor_id' => $po->vendor_id ?? null,
                        'new_vendor_id' => $vendorId,
                        'vendor_status_pkp' => $vendor->status_pkp ?? null,
                        'vendor_status_pkp_normalized' => $vendorStatusPkpNormalized,
                        'is_pkp_vendor' => $isPkpVendor,
                        'subtotal_items' => $subtotalAmount,
                        'dpp' => $dppAmount,
                        'ppn' => $ppnAmount,
                        'total_nilai' => $totalPoAmount,
                        'notes' => $purchaseOrderUpdateData['notes'] ?? null,
                        'update_data' => $purchaseOrderUpdateData,
                    ]);

                    $affectedRows = DB::table('purchase_orders')
                        ->where('id', $po->id)
                        ->update($purchaseOrderUpdateData);

                    $po->refresh();

                    Log::info('[Purchase Order] Update header result', [
                        'purchase_order_id' => $po->id,
                        'affected_rows' => $affectedRows,
                        'current_vendor_id' => $po->vendor_id ?? null,
                        'current_notes' => $po->notes ?? null,
                        'current_dpp' => $po->dpp ?? null,
                        'current_ppn' => $po->ppn ?? null,
                        'current_total_nilai' => $po->total_nilai ?? null,
                    ]);

                    /*
                |--------------------------------------------------------------------------
                | Soft Delete Item PO Lama
                |--------------------------------------------------------------------------
                */
                    PurchaseOrderItem::query()
                        ->where(
                            'purchase_order_id',
                            $po->id,
                        )
                        ->whereNull('deleted_at')
                        ->delete();

                    /*
                |--------------------------------------------------------------------------
                | Sync PR
                |--------------------------------------------------------------------------
                */
                    $po->purchaseRequests()->sync(
                        $purchaseRequestIds->all(),
                    );

                    /*
                |--------------------------------------------------------------------------
                | Hapus Lampiran Lama Yang Dihapus Di FE
                |--------------------------------------------------------------------------
                */
                    $deletedAttachments = PoAttachment::where('purchase_order_id', $po->id)
                        ->when(count($existingAttachmentIds) > 0, function ($query) use ($existingAttachmentIds) {
                            $query->whereNotIn('id', $existingAttachmentIds);
                        })
                        ->when(count($existingAttachmentIds) === 0, function ($query) {
                            $query->whereRaw('1 = 1');
                        })
                        ->get();

                    foreach ($deletedAttachments as $attachment) {
                        if (
                            $attachment->filepath
                            && Storage::disk('public')->exists($attachment->filepath)
                        ) {
                            Storage::disk('public')->delete($attachment->filepath);
                        }

                        $attachment->delete();
                    }

                    /*
                |--------------------------------------------------------------------------
                | Tambah Lampiran Baru
                |--------------------------------------------------------------------------
                */
                    if ($request->hasFile('lampiran_po')) {
                        $folder = "syopv4/uploads/purchase_orders/lampiran/{$po->id}";

                        Storage::disk('public')->makeDirectory($folder);

                        $fullFolderPath = storage_path('app/public/' . $folder);

                        if (\Illuminate\Support\Facades\File::exists($fullFolderPath)) {
                            @chmod($fullFolderPath, 0777);
                        }

                        foreach ($request->file('lampiran_po') as $file) {
                            if (!$file || !$file->isValid()) {
                                continue;
                            }

                            $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                            $extension = strtolower($file->getClientOriginalExtension());

                            $safeOriginalName = \Illuminate\Support\Str::slug($originalName);

                            if ($safeOriginalName === '') {
                                $safeOriginalName = 'file';
                            }

                            $filename = str_replace('/', '-', $po->nomor_po)
                                . '_' . now()->format('YmdHis')
                                . '_' . uniqid()
                                . '_' . $safeOriginalName
                                . '.' . $extension;

                            $path = $file->storeAs($folder, $filename, 'public');

                            $storedPaths[] = $path;

                            $fullFilePath = storage_path('app/public/' . $path);

                            if (\Illuminate\Support\Facades\File::exists($fullFilePath)) {
                                @chmod($fullFilePath, 0777);
                            }

                            PoAttachment::create([
                                'purchase_order_id' => $po->id,
                                'filename'          => $filename,
                                'original_filename' => $file->getClientOriginalName(),
                                'mime_type'         => $file->getMimeType(),
                                'file_size'         => $file->getSize(),
                                'filepath'          => $path,
                            ]);
                        }
                    }

                    /*
                |--------------------------------------------------------------------------
                | Insert Ulang Item PO
                |--------------------------------------------------------------------------
                */
                    foreach ($preparedItems as $preparedItem) {
                        /** @var PurchaseRequestItem $prItem */
                        $prItem = $preparedItem['model'];

                        PurchaseOrderItem::create([
                            'purchase_order_id' => $po->id,
                            'purchase_request_item_id' => $prItem->id,
                            'nama_item' => $preparedItem['nama_item'],
                            'qty' => $preparedItem['qty'],
                            'satuan' => $preparedItem['satuan'],
                            'spesifikasi' => $preparedItem['spesifikasi'],
                            'keterangan' => $preparedItem['keterangan'],

                            /*
                        |--------------------------------------------------------------------------
                        | Harga unit yang tersimpan adalah harga unit dari Edit PO,
                        | bukan harga unit asli dari PR.
                        |--------------------------------------------------------------------------
                        */
                            'harga_unit' => $preparedItem['harga_unit'],

                            'subtotal' => $preparedItem['subtotal'],
                        ]);
                    }

                    /*
                |--------------------------------------------------------------------------
                | Recalculate Semua PR Terdampak
                |--------------------------------------------------------------------------
                */
                    $affectedPrIds = $oldPrIds
                        ->merge(
                            $purchaseRequestIds,
                        )
                        ->unique()
                        ->values();

                    foreach ($affectedPrIds as $purchaseRequestId) {
                        $this->recalculatePurchaseRequestItems(
                            (int) $purchaseRequestId,
                        );

                        $this->poRollbackService->refreshPurchaseRequestPOStatus(
                            (int) $purchaseRequestId,
                        );
                    }

                    /*
                    |----------------------------------------------------------
                    | Revisinya ditandai sudah mulai dikerjakan
                    |----------------------------------------------------------
                    | Hanya sekali, pada penyimpanan pertama. Approver yang
                    | mengembalikannya dikabari sesudah transaksi ini,
                    | supaya ia tahu dokumennya sedang ditangani.
                    |----------------------------------------------------------
                    */
                    if (
                        $sedangDirevisi
                        && app(DocumentRevisionService::class)->tandaiDirevisi($po)
                    ) {
                        $revisiBerjalan = $po->openRevision();
                    }

                    return $po->fresh();
                },
            );

            if ($revisiBerjalan) {
                try {
                    app(RevisionNotifier::class)->sedangDirevisi($po, $revisiBerjalan);
                } catch (\Throwable $notifyError) {
                    Log::error('[Purchase Order] Notifikasi revisi dikerjakan gagal', [
                        'po_id' => $po->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.update.success'),
                'data' => [
                    'id' => (int) $po->id,
                    'public_id' => $po->encrypted_id,
                    'nomor_po' => $po->nomor_po,
                ],
            ], 200);
        } catch (ValidationException $e) {
            $this->deleteStoredAttachmentFiles($storedPaths);

            throw $e;
        } catch (AuthorizationException $e) {
            $this->deleteStoredAttachmentFiles($storedPaths);

            Log::warning('[Purchase Order] Update - forbidden', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (ModelNotFoundException $e) {
            $this->deleteStoredAttachmentFiles($storedPaths);

            Log::warning('[Purchase Order] Update - not found', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.update.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            $this->deleteStoredAttachmentFiles($storedPaths);

            Log::error(
                '[Purchase Order] Update error',
                [
                    'public_id' => $publicId,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'request' => $request->all(),
                    'user_id' => $request->user()?->id,
                ],
            );

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.update.failed'),
                'error_code' => 'purchase_order.update_failed',
                'error' => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    public function destroy($publicId, Request $request)
    {
        $user = $request->user();
        if (!$user || !$user->hasPermission('purchase_order.delete')) {
            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.destroy.forbidden'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $po = PurchaseOrder::with([
                'items.purchaseRequestItem',
                'purchaseRequests',
            ])->lockForUpdate()->findOrFail($id);

            if (strtoupper((string) $po->status) !== 'DRAFT') {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('purchase_order_messages.destroy.only_draft'),
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Rollback PR item allocation sebelum PO dihapus
        |--------------------------------------------------------------------------
        | Ini penting:
        | - qty_po PR item dikurangi qty PO
        | - qty_outstanding dihitung ulang
        | - status_po PR disesuaikan OPEN / PARTIAL / COMPLETED
        |--------------------------------------------------------------------------
        */
            $this->poRollbackService->rollbackPurchaseRequestItems($po);

            /*
        |--------------------------------------------------------------------------
        | Hapus PO item, detach PR, lalu hapus PO
        |--------------------------------------------------------------------------
        */
            PurchaseOrderItem::where('purchase_order_id', $po->id)
                ->whereNull('deleted_at')
                ->delete();

            $po->purchaseRequests()->detach();

            $po->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.destroy.success'),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Purchase Order] Destroy error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.destroy.failed'),
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function cancel(Request $request, string $publicId)
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('purchase_order.cancel')) {
            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.cancel.forbidden'),
            ], 403);
        }

        try {
            $validated = $request->validate([
                'cancel_notes' => ['required', 'string', 'max:2000'],
            ]);

            $id = Crypt::decryptString($publicId);

            $po = PurchaseOrder::with([
                'items.purchaseRequestItem',
                'goodsReceives',
            ])->findOrFail($id);

            $this->poRollbackService->cancel(
                $po,
                $user,
                $validated['cancel_notes'],
            );

            $po->refresh();

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.cancel.success'),

                'data' => [
                    'id' => $po->id,
                    'public_id' => $po->encrypted_id,
                    'nomor_po' => $po->nomor_po,
                    'status' => $po->status,
                    'cancelled_by' => $po->cancelled_by,
                    'cancelled_at' => $po->cancelled_at,
                    'cancel_notes' => $po->cancel_notes,
                ],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('purchase_order_messages.cancel.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (DecryptException $e) {
            Log::warning('[Purchase Order] Cancel - invalid id', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.cancel.invalid_id'),
            ], 422);
        } catch (ModelNotFoundException $e) {
            Log::warning('[Purchase Order] Cancel - not found', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.cancel.not_found'),
            ], 404);
        } catch (\Exception $e) {
            Log::warning('[Purchase Order] Cancel - invalid status', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('[Purchase Order] Cancel error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.cancel.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    // public function submit($publicId)
    // {
    //     DB::beginTransaction();

    //     try {
    //         $id = Crypt::decryptString($publicId);

    //         $po = PurchaseOrder::with(['items'])->findOrFail($id);

    //         if (!$po instanceof PurchaseOrder) {
    //             throw new \Exception('Purchase Order tidak ditemukan.');
    //         }

    //         $items = $po->getRelation('items');

    //         if (strtolower((string) $po->status) !== 'draft') {
    //             DB::rollBack();

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Purchase Order hanya dapat disubmit jika status masih Draft.',
    //             ], 422);
    //         }

    //         if ($items->isEmpty()) {
    //             DB::rollBack();

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Purchase Order tidak dapat disubmit karena item belum tersedia.',
    //             ], 422);
    //         }

    //         if ((float) ($po->total_nilai ?? 0) <= 0) {
    //             DB::rollBack();

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Purchase Order tidak dapat disubmit karena total nilai masih 0.',
    //             ], 422);
    //         }

    //         $po->status = 'IN PROGRESS';
    //         $po->submitted_at = now();
    //         $po->save();

    //         DB::commit();

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Purchase Order berhasil disubmit.',
    //             'data' => [
    //                 'id' => $po->id,
    //                 'public_id' => $po->encrypted_id,
    //                 'nomor_po' => $po->nomor_po,
    //                 'status' => $po->status,
    //                 'submitted_at' => $po->submitted_at,
    //             ],
    //         ], 200);
    //     } catch (\Throwable $e) {
    //         DB::rollBack();

    //         Log::error('[Purchase Order] Submit error', [
    //             'public_id' => $publicId,
    //             'message' => $e->getMessage(),
    //             'file' => $e->getFile(),
    //             'line' => $e->getLine(),
    //         ]);

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Gagal submit Purchase Order.',
    //             'debug' => app()->environment('local') ? $e->getMessage() : null,
    //         ], 500);
    //     }
    // }

    public function submit(
        Request $request,
        $publicId,
    ) {
        DB::beginTransaction();

        try {
            /*
        |--------------------------------------------------------------------------
        | Decrypt public ID
        |--------------------------------------------------------------------------
        */
            $id = Crypt::decryptString($publicId);

            /*
        |--------------------------------------------------------------------------
        | Lock PO selama proses submit
        |--------------------------------------------------------------------------
        | Mencegah dua request submit berjalan bersamaan.
        |--------------------------------------------------------------------------
        */
            $po = PurchaseOrder::query()
                ->with(['items'])
                ->lockForUpdate()
                ->findOrFail($id);

            $items = $po->getRelation('items');

            /*
        |--------------------------------------------------------------------------
        | Validasi status
        |--------------------------------------------------------------------------
        */
            /*
        |--------------------------------------------------------------------------
        | Draft, dan dokumen revisian yang sudah diperbaiki
        |--------------------------------------------------------------------------
        | Keduanya masuk lewat pintu yang sama karena yang terjadi setelahnya
        | memang sama persis: rantai approval dibuat, statusnya menjadi
        | berjalan, approver tahap pertama dikabari.
        |--------------------------------------------------------------------------
        */
            $statusSaatIni = strtoupper(trim((string) $po->status));
            $pengajuanUlang = $statusSaatIni === PurchaseOrder::STATUS_NEED_REVISION;

            if (
                !in_array(
                    $statusSaatIni,
                    [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_NEED_REVISION],
                    true,
                )
            ) {
                throw ValidationException::withMessages([
                    'status' => [
                        __('fund_request_messages.return_for_revision.submittable_only'),
                    ],
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Validasi item
        |--------------------------------------------------------------------------
        */
            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [
                        __('purchase_order_messages.submit.items_unavailable'),
                    ],
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Validasi total nilai
        |--------------------------------------------------------------------------
        */
            if ((float) ($po->total_nilai ?? 0) <= 0) {
                throw ValidationException::withMessages([
                    'total_nilai' => [
                        __('purchase_order_messages.submit.zero_total'),
                    ],
                ]);
            }

            $user = $request->user();

            /*
        |--------------------------------------------------------------------------
        | Validasi tanda tangan requester
        |--------------------------------------------------------------------------
        */
            if (empty($user->signature_path)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'need_signature' => true,
                    'message' => __('purchase_order_messages.submit.signature_missing'),
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Generate nomor PO resmi
        |--------------------------------------------------------------------------
        */
            if (
                str_starts_with(
                    (string) $po->nomor_po,
                    'DRAFT/',
                )
            ) {
                $po->nomor_po = generatePONumber($po);
            }

            /*
        |--------------------------------------------------------------------------
        | Update status dan snapshot tanda tangan requester
        |--------------------------------------------------------------------------
        */
            /*
        |--------------------------------------------------------------------------
        | Revisinya ditutup
        |--------------------------------------------------------------------------
        | Potret sesudahnya, daftar perubahannya, dan siapa yang mengajukan
        | ulang ditulis sekaligus -- setelah rincian dan lampirannya final,
        | sebelum statusnya berpindah.
        |--------------------------------------------------------------------------
        */
            $revisiDitutup = $pengajuanUlang
                ? app(DocumentRevisionService::class)->tutup($po, $user)
                : null;

            $po->status = 'IN PROGRESS';

            /*
        |--------------------------------------------------------------------------
        | Tanggal pengajuan pertamanya dipertahankan
        |--------------------------------------------------------------------------
        | Umur dokumen dihitung sejak ia pertama kali masuk antrean, dan revisi
        | tidak membuatnya muda kembali. Kapan tepatnya diajukan ulang tercatat
        | pada riwayat revisinya.
        |--------------------------------------------------------------------------
        */
            if (!$pengajuanUlang || $po->submitted_at === null) {
                $po->submitted_at = now();
            }

            $po->requester_signature_path
                = $user->signature_path;

            $po->requester_signed_at = now();
            $po->requester_signed_by = $user->id;

            $po->save();

            /*
        |--------------------------------------------------------------------------
        | Generate snapshot approval PO
        |--------------------------------------------------------------------------
        | Menggantikan:
        |
        | $this->generatePurchaseOrderApprovals($po);
        |--------------------------------------------------------------------------
        */
            $this->poApprovalGeneratorService->generate($po);

            DB::commit();

            /*
        |--------------------------------------------------------------------------
        | Notifikasi dan email dijalankan setelah commit
        |--------------------------------------------------------------------------
        | Jika email gagal, submit PO tetap dianggap berhasil.
        |--------------------------------------------------------------------------
        */
            try {
                $po->refresh();

                /*
                | Dokumen revisian dikabarkan dengan kalimatnya sendiri:
                | approver yang menerima permintaan biasa akan membacanya
                | sebagai dokumen baru, lalu menyetujui perubahan yang justru
                | menjadi sebab pengembaliannya tanpa melihatnya.
                */
                if ($revisiDitutup) {
                    app(RevisionNotifier::class)->diajukanUlang(
                        $po,
                        $revisiDitutup,
                        fn($approval) => $this->poNotificationService
                            ->resolveApproverUsers($approval),
                    );
                } else {
                    $this->poNotificationService
                        ->notifyApprovalRequest($po);
                }

                $this->poMailService
                    ->sendApprovalRequest($po);
            } catch (\Throwable $notificationError) {
                Log::error(
                    '[Purchase Order] Notifikasi approver submit gagal dikirim',
                    [
                        'po_id' => $po->id,
                        'nomor_po' => $po->nomor_po,
                        'message'
                        => $notificationError->getMessage(),
                        'file'
                        => $notificationError->getFile(),
                        'line'
                        => $notificationError->getLine(),
                    ],
                );
            }

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.submit.success'),
                'data' => [
                    'id' => $po->id,
                    'public_id' => $po->encrypted_id,
                    'nomor_po' => $po->nomor_po,
                    'status' => $po->status,
                    'submitted_at' => $po->submitted_at,

                    'requester_signature_path'
                    => $po->requester_signature_path
                        ? asset(
                            'storage/'
                                . $po->requester_signature_path
                        )
                        : null,

                    'requester_signed_at'
                    => $po->requester_signed_at,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            /*
        |--------------------------------------------------------------------------
        | Ambil pesan validasi pertama
        |--------------------------------------------------------------------------
        */
            $errors = $e->errors();

            $firstMessage = collect($errors)
                ->flatten()
                ->first();

            return response()->json([
                'success' => false,
                'message' => $firstMessage
                    ?: 'Data Purchase Order tidak valid.',
                'errors' => $errors,
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error(
                '[Purchase Order] Submit error',
                [
                    'public_id' => $publicId,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ],
            );

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.submit.failed'),
                'debug' => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Kembalikan PO ke pemohon untuk direvisi
    |--------------------------------------------------------------------------
    | Pilihan KETIGA di meja approver, di samping menyetujui dan menolak.
    | Dokumennya tidak ditolak -- ia dikembalikan untuk diperbaiki, lalu
    | berjalan lagi dari tahap pertama.
    |
    | SATU PINTU SAJA: approver yang sedang memegang dokumennya, pada status
    | IN PROGRESS. Penjaganya sama dengan tombol Setujui.
    |
    | PO yang sudah APPROVED tidak lewat pintu ini, dan itu disengaja: dari
    | sana barangnya sudah boleh diterima, dan sebagian mungkin sudah masuk
    | gudang. Mengubah qty PO yang sudah diterima berarti mengubah angka yang
    | sudah dicocokkan dengan barang di rak.
    |
    | Kuota item PR yang dipakai PO ini TIDAK dilepas saat dikembalikan --
    | sama seperti PO yang masih draft, alokasinya tetap tercatat. Melepasnya
    | akan membuat orang lain bisa memesan kuota yang sebenarnya masih
    | dipegang dokumen ini, dan pemohon menemukan kuotanya hilang justru saat
    | ia hendak memperbaikinya.
    |--------------------------------------------------------------------------
    */
    public function returnForRevision(
        string $publicId,
        Request $request,
        DocumentRevisionService $revisionService,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ], [], [
            'reason' => __('fund_request_messages.return_for_revision.reason_label'),
        ]);

        DB::beginTransaction();

        try {
            $user = $request->user();

            if (!$user) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('purchase_order_messages.approve.unauthenticated'),
                ], 401);
            }

            $id = (int) Crypt::decryptString($publicId);

            $po = PurchaseOrder::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper(trim((string) $po->status))
                !== PurchaseOrder::STATUS_IN_PROGRESS
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.only_in_progress'),
                ], 422);
            }

            $approval = $this->poApprovalService->getUserCurrentApproval($po, $user, true);

            if (!$approval) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.not_active_approver'),
                ], 403);
            }

            $hasil = $revisionService->kembalikan(
                document: $po,
                user: $user,
                reason: $validated['reason'],
                permission: null,
                from: FundRequestRevision::FROM_APPROVAL,
                stepOrder: (int) $approval->step_order,
                stepLabel: $approval->label,
            );

            if (!$hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __($hasil['message_key'], $hasil['message_replace']),
                ], $hasil['status']);
            }

            DB::commit();

            $revisi = $hasil['revision'];

            $po->refresh();

            try {
                app(RevisionNotifier::class)->dikembalikan($po, $revisi);

                $this->poMailService->sendReturnedForRevision(
                    $po,
                    $user,
                    $validated['reason'],
                    (int) $revisi->revision_number,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Purchase Order] Notifikasi pengembalian gagal', [
                    'po_id' => $po->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('fund_request_messages.return_for_revision.success'),
                'data' => [
                    'id' => (int) $po->id,
                    'public_id' => $po->encrypted_id,
                    'nomor_po' => $po->nomor_po,
                    'status' => $po->status,
                    'revision_count' => (int) $po->revision_count,
                    'revision_number' => (int) $revisi->revision_number,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('fund_request_messages.return_for_revision.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Purchase Order] Kembalikan untuk revisi error', [
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('fund_request_messages.return_for_revision.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function approve(
        Request $request,
        $publicId,
    ) {
        DB::beginTransaction();

        try {
            $request->validate([
                'notes' => [
                    'nullable',
                    'string',
                    'max:2000',
                ],
            ]);

            $id = Crypt::decryptString($publicId);

            /*
        |--------------------------------------------------------------------------
        | Lock PO untuk mencegah approval bersamaan
        |--------------------------------------------------------------------------
        */
            $po = PurchaseOrder::query()
                ->with(['approvals'])
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtolower(trim((string) $po->status))
                !== 'in progress'
            ) {
                throw ValidationException::withMessages([
                    'status' => [
                        __('purchase_order_messages.approve.only_in_progress_status'),
                    ],
                ]);
            }

            $user = $request->user();

            if (empty($user->signature_path)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'need_signature' => true,
                    'message' => __('purchase_order_messages.submit.signature_missing'),
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Ambil approval aktif yang benar-benar cocok dengan user
        |--------------------------------------------------------------------------
        |
        | Tidak lagi memakai getCurrentPendingApproval(), karena satu step dapat
        | mempunyai beberapa kandidat USER/ROLE.
        |--------------------------------------------------------------------------
        */
            $currentApproval = $this->poApprovalService
                ->getUserCurrentApproval(
                    $po,
                    $user,
                    true,
                );

            if (!$currentApproval) {
                $hasWaitingApproval = $po->approvals
                    ->contains(function ($approval) {
                        return strtoupper(
                            trim((string) $approval->status),
                        ) === 'WAITING';
                    });

                if ($hasWaitingApproval) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => __('purchase_order_messages.approve.not_current_approver'),
                    ], 403);
                }

                throw ValidationException::withMessages([
                    'approval' => [
                        __('purchase_order_messages.approve.no_pending_approval'),
                    ],
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Proses ANY / ALL
        |--------------------------------------------------------------------------
        |
        | Return:
        | step_completed
        | has_next_step
        | next_step_order
        | is_final_approved
        |--------------------------------------------------------------------------
        */
            $approvalResult = $this->poApprovalService
                ->approveCurrentStep(
                    $currentApproval,
                    $user,
                    $request->input('notes')
                );

            $stepCompleted = (bool) (
                $approvalResult['step_completed']
                ?? false
            );

            $hasNextStep = (bool) (
                $approvalResult['has_next_step']
                ?? false
            );

            $isFinalApproved = (bool) (
                $approvalResult['is_final_approved']
                ?? false
            );

            $processedApproval = $approvalResult['approval']
                ?? $currentApproval->fresh();

            /*
        |--------------------------------------------------------------------------
        | Final approval
        |--------------------------------------------------------------------------
        */
            if ($isFinalApproved) {
                $this->poApprovalService
                    ->markPurchaseOrderApproved(
                        $po,
                        $user,
                        $this->poRollbackService,
                    );

                $po->refresh();
            }

            /*
        |--------------------------------------------------------------------------
        | Commit perubahan database dahulu
        |--------------------------------------------------------------------------
        |
        | Email dan notifikasi jangan dijalankan di dalam transaksi supaya
        | kegagalan email tidak menahan atau merusak transaksi approval.
        |--------------------------------------------------------------------------
        */
            DB::commit();

            try {
                /*
                |--------------------------------------------------------------------------
                | Status pending approval
                |--------------------------------------------------------------------------
                | Bernilai true selama PO belum final approved.
                |--------------------------------------------------------------------------
                */
                $hasPendingApproval = !$isFinalApproved;

                /*
                |--------------------------------------------------------------------------
                | Notifikasi aplikasi creator
                |--------------------------------------------------------------------------
                | Tetap dibuat pada setiap proses approval.
                |--------------------------------------------------------------------------
                */
                $this->poNotificationService
                    ->notifyApprovalStep(
                        $po,
                        $user,
                        $processedApproval,
                        $hasPendingApproval,
                    );

                /*
                |--------------------------------------------------------------------------
                | Email creator hanya saat final approved
                |--------------------------------------------------------------------------
                */
                if ($isFinalApproved) {
                    $this->poMailService
                        ->sendApprovalStep(
                            $po,
                            $user,
                            false,
                        );
                }
            } catch (\Throwable $notificationError) {
                Log::error(
                    '[Purchase Order] Notifikasi status approval gagal dikirim',
                    [
                        'po_id' => $po->id,
                        'nomor_po' => $po->nomor_po,
                        'approval_id' => $processedApproval?->id,
                        'is_final_approved' => $isFinalApproved,
                        'message' => $notificationError->getMessage(),
                        'file' => $notificationError->getFile(),
                        'line' => $notificationError->getLine(),
                    ],
                );
            }

            /*
        |--------------------------------------------------------------------------
        | Notifikasi approver berikutnya
        |--------------------------------------------------------------------------
        |
        | Hanya dilakukan apabila:
        | - step saat ini sudah selesai; dan
        | - memang ada step berikutnya.
        |
        | Pada mode ALL ketika baru satu kandidat approve, step_completed=false,
        | sehingga approver tahap berikutnya belum menerima notifikasi.
        |--------------------------------------------------------------------------
        */
            if ($stepCompleted && $hasNextStep) {
                try {
                    $po->refresh();

                    $this->poNotificationService
                        ->notifyApprovalRequest($po);

                    $this->poMailService
                        ->sendApprovalRequest($po);
                } catch (\Throwable $nextApproverError) {
                    Log::error(
                        '[Purchase Order] Notifikasi next approver gagal dikirim',
                        [
                            'po_id' => $po->id,
                            'nomor_po' => $po->nomor_po,
                            'next_step_order'
                            => $approvalResult['next_step_order']
                                ?? null,
                            'message'
                            => $nextApproverError->getMessage(),
                            'file'
                            => $nextApproverError->getFile(),
                            'line'
                            => $nextApproverError->getLine(),
                        ],
                    );
                }
            }

            /*
        |--------------------------------------------------------------------------
        | Pesan response sesuai kondisi
        |--------------------------------------------------------------------------
        */
            if ($isFinalApproved) {
                $message = 'Purchase Order berhasil disetujui.';
            } elseif (!$stepCompleted) {
                $message = 'Approval berhasil diproses. Tahap ini masih menunggu persetujuan approver lainnya.';
            } else {
                $message = 'Approval Purchase Order berhasil diproses dan dilanjutkan ke tahap berikutnya.';
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => [
                    'id' => $po->id,
                    'public_id' => $po->encrypted_id,
                    'nomor_po' => $po->nomor_po,
                    'status' => $po->status,
                    'approved_at' => $po->approved_at,

                    'approval' => [
                        'id' => $processedApproval?->id,
                        'step_order'
                        => $processedApproval?->step_order,
                        'approval_mode'
                        => $processedApproval?->approval_mode,
                        'status'
                        => $processedApproval?->status,
                    ],

                    'step_completed' => $stepCompleted,
                    'has_next_step' => $hasNextStep,
                    'next_step_order'
                    => $approvalResult['next_step_order']
                        ?? null,
                    'is_final_approved' => $isFinalApproved,
                ],
            ], 200);
        } catch (ValidationException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $errors = $e->errors();

            return response()->json([
                'success' => false,
                'message' => collect($errors)
                    ->flatten()
                    ->first()
                    ?? 'Data approval Purchase Order tidak valid.',
                'errors' => $errors,
            ], 422);
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::error(
                '[Purchase Order] Approve error',
                [
                    'public_id' => $publicId,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ],
            );

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.approve.failed'),
                'debug' => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    public function reject(
        Request $request,
        $publicId,
    ) {
        DB::beginTransaction();

        try {
            $request->validate([
                'notes' => ['nullable', 'string'],
            ]);

            $id = Crypt::decryptString($publicId);

            /*
        |--------------------------------------------------------------------------
        | Lock PO selama proses reject
        |--------------------------------------------------------------------------
        */
            $po = PurchaseOrder::query()
                ->with([
                    'approvals',
                    'items',
                    'purchaseRequests',
                ])
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtolower(trim((string) $po->status))
                !== 'in progress'
            ) {
                throw ValidationException::withMessages([
                    'status' => [
                        __('purchase_order_messages.reject.only_in_progress_status'),
                    ],
                ]);
            }

            $user = $request->user();

            /*
        |--------------------------------------------------------------------------
        | Cari approval WAITING yang cocok dengan user login
        |--------------------------------------------------------------------------
        */
            $currentApproval = $this->poApprovalService
                ->getUserCurrentApproval(
                    $po,
                    $user,
                    true,
                );

            if (!$currentApproval) {
                $hasWaitingApproval = $po->approvals
                    ->contains(function ($approval) {
                        return strtoupper(
                            trim((string) $approval->status),
                        ) === 'WAITING';
                    });

                if ($hasWaitingApproval) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => __('purchase_order_messages.reject.not_current_approver'),
                    ], 403);
                }

                throw ValidationException::withMessages([
                    'approval' => [
                        __('purchase_order_messages.reject.no_pending_approval'),
                    ],
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | Reject row approval user
        |--------------------------------------------------------------------------
        */
            $rejectedApproval = $this->poApprovalService
                ->rejectCurrentStep(
                    $currentApproval,
                    $user,
                    $request->notes,
                );

            /*
        |--------------------------------------------------------------------------
        | Hentikan seluruh flow
        |--------------------------------------------------------------------------
        |
        | Kandidat lain dalam step yang sama maupun step berikutnya menjadi
        | CANCELLED.
        |--------------------------------------------------------------------------
        */
            $this->poApprovalService
                ->cancelRemainingPendingApprovals($po);

            /*
        |--------------------------------------------------------------------------
        | Rollback alokasi item PR
        |--------------------------------------------------------------------------
        */
            $this->poRollbackService
                ->rollbackPurchaseRequestItems($po);

            /*
        |--------------------------------------------------------------------------
        | Tandai PO rejected
        |--------------------------------------------------------------------------
        */
            $this->poApprovalService
                ->markPurchaseOrderRejected($po);

            $po->refresh();
            $rejectedApproval->refresh();

            /*
        |--------------------------------------------------------------------------
        | Commit terlebih dahulu
        |--------------------------------------------------------------------------
        */
            DB::commit();

            /*
        |--------------------------------------------------------------------------
        | Notifikasi requester setelah commit
        |--------------------------------------------------------------------------
        */
            try {
                $this->poNotificationService
                    ->notifyRejected(
                        $po,
                        $user,
                    );

                $this->poMailService
                    ->sendRejected(
                        $po,
                        $user,
                        $request->notes,
                    );
            } catch (\Throwable $notificationError) {
                Log::error(
                    '[Purchase Order] Notifikasi reject gagal dikirim',
                    [
                        'po_id' => $po->id,
                        'nomor_po' => $po->nomor_po,
                        'approval_id' => $rejectedApproval->id,
                        'message'
                        => $notificationError->getMessage(),
                        'file'
                        => $notificationError->getFile(),
                        'line'
                        => $notificationError->getLine(),
                    ],
                );
            }

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.reject.success'),
                'data' => [
                    'id' => $po->id,
                    'public_id' => $po->encrypted_id,
                    'nomor_po' => $po->nomor_po,
                    'status' => $po->status,
                    'rejected_at'
                    => $rejectedApproval->rejected_at,
                    'rejected_by'
                    => $rejectedApproval
                        ->approver_name_snapshot,
                    'reject_notes'
                    => $rejectedApproval->notes,
                ],
            ], 200);
        } catch (ValidationException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $errors = $e->errors();

            return response()->json([
                'success' => false,
                'message' => collect($errors)
                    ->flatten()
                    ->first()
                    ?? 'Data reject Purchase Order tidak valid.',
                'errors' => $errors,
            ], 422);
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            Log::error(
                '[Purchase Order] Reject error',
                [
                    'public_id' => $publicId,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ],
            );

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.reject.failed'),
                'debug' => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    public function generatePrintUrl(
        Request $request,
        string $publicId,
    ): JsonResponse {
        try {
            $lang = strtolower(
                trim(
                    (string) $request->query(
                        'lang',
                        'id',
                    ),
                ),
            );

            if (!in_array($lang, ['id', 'en'], true)) {
                $lang = 'id';
            }

            $id = (int) Crypt::decryptString(
                $publicId,
            );

            $po = PurchaseOrder::query()
                ->findOrFail($id);

            /*
            |--------------------------------------------------------------------------
            | Validasi permission print PO jika ada
            |--------------------------------------------------------------------------
            */
            // abort_unless($userCanPrint, 403);

            $relativeUrl = URL::temporarySignedRoute(
                'transaction.purchase-order.print-signed',
                now()->addMinutes(10),
                [
                    'publicId' => $publicId,
                    'lang' => $lang,
                ],
                false,
            );

            $url = rtrim(config('app.url'), '/') . $relativeUrl;

            return response()
                ->json([
                    'success' => true,
                    'url' => $url,
                ])
                ->header('Content-Type', 'application/json; charset=UTF-8');
        } catch (DecryptException | ModelNotFoundException $e) {
            Log::warning('[Purchase Order] Generate print URL - invalid id', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.print.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[Purchase Order] Generate print URL error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.print.url_failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function printSigned(
        Request $request,
        string $publicId,
    ) {
        try {
            return $this->print(
                $request,
                $publicId,
            );
        } catch (\Throwable $e) {
            Log::error('[Purchase Order] Print signed error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.print.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function print(
        Request $request,
        string $publicId,
    ) {
        $lang = 'id';

        try {
            /*
        |--------------------------------------------------------------------------
        | Bahasa cetakan
        |--------------------------------------------------------------------------
        */
            $lang = strtolower(
                trim(
                    (string) $request->query(
                        'lang',
                        'id',
                    ),
                ),
            );

            if (!in_array($lang, ['id', 'en'], true)) {
                $lang = 'id';
            }

            app()->setLocale($lang);

            /*
        |--------------------------------------------------------------------------
        | Purchase Order
        |--------------------------------------------------------------------------
        */
            $id = Crypt::decryptString(
                $publicId,
            );

            $po = PurchaseOrder::with([
                'vendor',

                'cabangData:id,nama_cabang,inisial_cabang',

                'departmentData:id,kode,nama',

                'purchaseRequests:id,nomor_pr,tanggal_pr,total_amount',

                'items',

                'items.unit:id,kode,nama',

                'requesterSignedBy:id,name',

                'approvals' => function ($query) {
                    $query
                        ->orderBy('step_order')
                        ->orderBy('id');
                },
            ])->findOrFail($id);

            /*
        |--------------------------------------------------------------------------
        | Validasi status
        |--------------------------------------------------------------------------
        | Sesuaikan daftar ini dengan aturan bisnis PO.
        */
            $currentStatus = strtoupper(
                trim(
                    (string) $po->status,
                ),
            );

            $allowedStatuses = [
                PurchaseOrder::STATUS_APPROVED,
            ];

            if (
                !in_array(
                    $currentStatus,
                    $allowedStatuses,
                    true,
                )
            ) {
                return response()->json([
                    'success' => false,

                    'message' => $lang === 'en'
                        ? 'Purchase Order cannot be printed yet.'
                        : 'Purchase Order belum dapat dicetak.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Amount in words
        |--------------------------------------------------------------------------
        */
            $totalAmount = (float) (
                $po->total_nilai
                ?? 0
            );

            $terbilang = $lang === 'en'
                ? $this->terbilangRupiahEnglish(
                    $totalAmount,
                )
                : $this->terbilangRupiah(
                    $totalAmount,
                );

            /*
        |--------------------------------------------------------------------------
        | Generate PDF
        |--------------------------------------------------------------------------
        */
            $pdf = Pdf::loadView(
                'pdf.purchase-order',
                [
                    'po' => $po,
                    'terbilang' => $terbilang,
                    'lang' => $lang,
                ],
            )->setPaper(
                'a4',
                'portrait',
            );

            $pdfOutput = $pdf->output();

            /*
        |--------------------------------------------------------------------------
        | Nama file
        |--------------------------------------------------------------------------
        */
            $fileName = preg_replace(
                '/[^A-Za-z0-9._-]+/',
                '-',
                (string) $po->nomor_po,
            );

            $fileName = trim(
                (string) $fileName,
                '-',
            );

            if ($fileName === '') {
                $fileName = (string) $po->id;
            }

            $downloadFileName = sprintf(
                'PO-%s-%s.pdf',
                $fileName,
                strtoupper($lang),
            );

            /*
        |--------------------------------------------------------------------------
        | Inline PDF response
        |--------------------------------------------------------------------------
        */
            return response(
                $pdfOutput,
                200,
                [
                    'Content-Type' => 'application/pdf',

                    'Content-Disposition'
                    => 'inline; filename="' . $downloadFileName . '"',

                    'Content-Length'
                    => (string) strlen($pdfOutput),

                    'Cache-Control'
                    => 'private, no-store, no-cache, must-revalidate, max-age=0',

                    'Pragma' => 'no-cache',

                    'Expires' => '0',

                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        } catch (
            DecryptException |
            ModelNotFoundException $e
        ) {
            Log::warning('[Purchase Order] Print - invalid id', [
                'message' => $e->getMessage(),
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,

                'message' => $lang === 'en'
                    ? 'Purchase Order was not found.'
                    : 'Purchase Order tidak ditemukan.',
            ], 404);
        } catch (\Throwable $e) {
            Log::error(
                '[Purchase Order] Print error',
                [
                    'public_id' => $publicId,
                    'lang' => $lang,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'user_id' => $request->user()?->id,
                ],
            );

            return response()->json([
                'success' => false,

                'message' => $lang === 'en'
                    ? 'Failed to print Purchase Order.'
                    : 'Gagal mencetak Purchase Order.',

                'debug' => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    public function dropdownReceivable(Request $request)
    {
        try {
            /*
        |--------------------------------------------------------------------------
        | Department user login
        |--------------------------------------------------------------------------
        | Dropdown PO hanya menampilkan PO milik department user yang
        | sedang melakukan Goods Receipt.
        |--------------------------------------------------------------------------
        */
            $user = $request->user();

            $departmentIds = $user
                ->accessibleDepartmentIds()
                ->all();

            if (empty($departmentIds)) {
                return response()->json([
                    'success' => false,
                    'message' => __('purchase_order_messages.department_unavailable'),
                    'data' => [],
                    'errors' => [
                        'department_id' => [
                            'Department akun login tidak ditemukan. Silakan hubungi administrator.',
                        ],
                    ],
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Outstanding penerimaan normal
            |--------------------------------------------------------------------------
            | GR yang memiliki source_goods_return_id tidak dihitung karena merupakan
            | penerimaan replacement dari Goods Return.
            |--------------------------------------------------------------------------
            */
            $remainingSql = "
            (
                GREATEST(
                    COALESCE(
                        purchase_order_items.qty,
                        0
                    )
                    -
                    COALESCE(
                        purchase_order_items.qty_received,
                        0
                    ),
                    0
                )

                -

                COALESCE(
                    (
                        SELECT SUM(
                            COALESCE(
                                gri.qty_receive,
                                0
                            )
                        )
                        FROM goods_receive_items AS gri
                        INNER JOIN goods_receives AS gr
                            ON gr.id = gri.goods_receive_id
                        WHERE gri.purchase_order_item_id
                            = purchase_order_items.id
                        AND UPPER(TRIM(gr.status)) = 'DRAFT'
                        AND gr.deleted_at IS NULL
                    ),
                    0
                )
            )
        ";

            $purchaseOrders = PurchaseOrder::query()
                ->with([
                    'vendor:id,nama_vendor,status_pkp,jenis_pembayaran,top',

                    'cabangData:id,nama_cabang,inisial_cabang',

                    'departmentData:id,kode,nama',

                    'items' => function ($q) use ($remainingSql) {
                        $q
                            ->with('unit:id,kode,nama')
                            ->whereNull('deleted_at')
                            ->whereRaw(
                                "{$remainingSql} > 0"
                            );
                    },
                ])

                /*
            |--------------------------------------------------------------------------
            | Hanya PO final approved
            |--------------------------------------------------------------------------
            */
                ->whereRaw(
                    'UPPER(TRIM(status)) = ?',
                    ['APPROVED'],
                )

                /*
            |--------------------------------------------------------------------------
            | Filter department user login
            |--------------------------------------------------------------------------
            | Cabang tidak difilter.
            |--------------------------------------------------------------------------
            */
                ->whereIn(
                    'id_department',
                    $departmentIds,
                )

                /*
            |--------------------------------------------------------------------------
            | Status penerimaan
            |--------------------------------------------------------------------------
            */
                ->where(function ($q) {
                    $q
                        ->whereNull('status_receive')
                        ->orWhereRaw(
                            'UPPER(TRIM(status_receive)) IN (?, ?)',
                            [
                                'OPEN',
                                'PARTIAL',
                            ],
                        );
                })

                /*
            |--------------------------------------------------------------------------
            | Harus masih memiliki item outstanding
            |--------------------------------------------------------------------------
            */
                ->whereHas(
                    'items',
                    function ($q) use ($remainingSql) {
                        $q
                            ->whereNull('deleted_at')
                            ->whereRaw(
                                "{$remainingSql} > 0"
                            );
                    },
                )

                ->orderByDesc('id')
                ->get();

            $data = $purchaseOrders
                ->map(function ($po) {
                    $items = $po->items
                        ->map(function ($item) {
                            $qty = (float) (
                                $item->qty
                                ?? 0
                            );

                            $hargaUnit = (float) (
                                $item->harga_unit
                                ?? 0
                            );

                            /*
                    |--------------------------------------------------------------------------
                    | Total GR normal yang sudah POSTED
                    |--------------------------------------------------------------------------
                    | GR replacement tidak dihitung pada dropdown penerimaan normal.
                    |--------------------------------------------------------------------------
                    */
                            $qtyReceived = (float) (
                                $item->qty_received
                                ?? 0
                            );

                            /*
                    |--------------------------------------------------------------------------
                    | Total qty pada GR normal yang masih DRAFT
                    |--------------------------------------------------------------------------
                    */
                            $draftQty = (float) DB::table(
                                'goods_receive_items as gri',
                            )
                                ->join(
                                    'goods_receives as gr',
                                    'gr.id',
                                    '=',
                                    'gri.goods_receive_id',
                                )
                                ->where(
                                    'gri.purchase_order_item_id',
                                    $item->id,
                                )
                                ->whereRaw(
                                    'UPPER(TRIM(gr.status)) = ?',
                                    ['DRAFT'],
                                )
                                ->whereNull(
                                    'gr.deleted_at',
                                )
                                ->sum(
                                    'gri.qty_receive',
                                );

                            $baseOutstanding = (
                                $item->qty_outstanding_receive
                                !== null
                            )
                                ? (float) $item->qty_outstanding_receive
                                : max(
                                    $qty - $qtyReceived,
                                    0,
                                );

                            $qtyOutstanding = max(
                                $baseOutstanding - $draftQty,
                                0,
                            );

                            return [
                                'id' => $item->id,

                                'nama_item'
                                => $item->nama_item,

                                'qty'
                                => $qty,

                                'qty_received'
                                => $qtyReceived,

                                'qty_draft_receive'
                                => $draftQty,

                                'qty_outstanding_receive'
                                => $qtyOutstanding,

                                'satuan_id'
                                => $item->satuan,

                                'satuan'
                                => $item->unit?->nama
                                    ?? $item->unit?->kode
                                    ?? '-',

                                'unit'
                                => $item->unit?->nama
                                    ?? $item->unit?->kode
                                    ?? '-',

                                'harga_unit'
                                => $hargaUnit,

                                'subtotal'
                                => (float) (
                                    $item->subtotal
                                    ?? 0
                                ),

                                'subtotal_gr'
                                => $qtyReceived
                                    * $hargaUnit,

                                'subtotal_draft'
                                => $draftQty
                                    * $hargaUnit,

                                'subtotal_outstanding'
                                => $qtyOutstanding
                                    * $hargaUnit,

                                'keterangan'
                                => $item->keterangan,
                            ];
                        })
                        ->filter(function ($item) {
                            return (float) $item['qty_outstanding_receive'] > 0;
                        })
                        ->values();

                    $encryptedId = Crypt::encryptString(
                        (string) $po->id,
                    );

                    return [
                        'id' => $encryptedId,

                        'public_id' => $encryptedId,

                        'nomor_po' => $po->nomor_po,

                        'tanggal_po' => $po->tanggal_po,

                        'cabang_id' => $po->cabang,

                        'cabang' => $po->cabangData
                            ? (
                                $po->cabangData
                                ->inisial_cabang
                                ?? '-'
                            )
                            : '-',

                        'department_id'
                        => $po->id_department,

                        'department'
                        => $po->departmentData
                            ? (
                                $po->departmentData
                                ->kode
                                ?? '-'
                            )
                            : '-',

                        'status' => $po->status,

                        'status_receive'
                        => $po->status_receive,

                        'vendor_id'
                        => $po->vendor_id,

                        'vendor' => $po->vendor
                            ? [
                                'id'
                                => $po->vendor->id,

                                'nama_vendor'
                                => $po->vendor
                                    ->nama_vendor
                                    ?? '-',

                                'status_pkp'
                                => $po->vendor
                                    ->status_pkp
                                    ?? 'NON_PKP',

                                'jenis_pembayaran'
                                => $po->vendor
                                    ->jenis_pembayaran,

                                'top'
                                => $po->vendor->top,
                            ]
                            : null,

                        'items' => $items,
                    ];
                })
                ->filter(function ($po) {
                    return $po['items']->count() > 0;
                })
                ->values();

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.index.loaded'),
                'data' => $data,
            ], 200);
        } catch (\Throwable $e) {
            Log::error(
                '[Purchase Order] dropdownReceivable error',
                [
                    'user_id'
                    => $request->user()?->id,

                    'department_id'
                    => $request->user()?->departemen_id,

                    'message'
                    => $e->getMessage(),

                    'file'
                    => $e->getFile(),

                    'line'
                    => $e->getLine(),
                ],
            );

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.index.load_failed'),
                'data' => [],
                'debug' => app()->environment('local')
                    ? $e->getMessage()
                    : null,
            ], 500);
        }
    }

    public function receivableItems(Request $request, $publicId)
    {
        try {
            try {
                $poId = Crypt::decryptString($publicId);
            } catch (\Throwable $e) {
                Log::warning('[Purchase Order] Receivable items - invalid id', [
                    'message' => $e->getMessage(),
                    'public_id' => $publicId,
                    'user_id' => $request->user()?->id,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => __('purchase_order_messages.receivable.invalid_id'),
                    'data' => null,
                ], 422);
            }

            $availableQtySql = "
            (
                purchase_order_items.qty
                - COALESCE(purchase_order_items.qty_received, 0)
                - COALESCE((
                    SELECT SUM(gri.qty_receive)
                    FROM goods_receive_items gri
                    JOIN goods_receives gr ON gr.id = gri.goods_receive_id
                    WHERE gri.purchase_order_item_id = purchase_order_items.id
                      AND gr.status = 'DRAFT'
                      AND gr.deleted_at IS NULL
                ), 0)
            )
        ";

            $purchaseOrder = PurchaseOrder::query()
                ->with([
                    'vendor:id,nama_vendor,status_pkp,jenis_pembayaran,top',
                    'cabangData:id,nama_cabang,inisial_cabang',
                    'departmentData:id,kode,nama',
                    'items' => function ($q) use ($availableQtySql) {
                        $q->with('unit:id,kode,nama')
                            ->whereNull('deleted_at')
                            ->whereRaw("{$availableQtySql} > 0");
                    },
                ])
                ->where('id', $poId)
                ->whereRaw('UPPER(status) = ?', ['APPROVED'])
                ->where(function ($q) {
                    $q->whereNull('status_receive')
                        ->orWhereRaw('UPPER(status_receive) IN (?, ?)', ['OPEN', 'PARTIAL']);
                })
                ->first();

            if (!$purchaseOrder) {
                return response()->json([
                    'success' => false,
                    'message' => __('purchase_order_messages.receivable.not_found_or_unavailable'),
                    'data' => null,
                ], 404);
            }

            $items = $purchaseOrder->items
                ->map(function ($item) {
                    $qty = (float) ($item->qty ?? 0);
                    $qtyPosted = (float) ($item->qty_received ?? 0);
                    $hargaUnit = (float) ($item->harga_unit ?? 0);

                    $qtyDraft = (float) DB::table('goods_receive_items as gri')
                        ->join('goods_receives as gr', 'gr.id', '=', 'gri.goods_receive_id')
                        ->where('gri.purchase_order_item_id', $item->id)
                        ->where('gr.status', 'DRAFT')
                        ->whereNull('gr.deleted_at')
                        ->sum('gri.qty_receive');

                    $qtyOutstanding = max($qty - $qtyPosted - $qtyDraft, 0);

                    return [
                        'id' => Crypt::encryptString((string) $item->id),
                        'public_id' => Crypt::encryptString((string) $item->id),
                        'po_item_id' => Crypt::encryptString((string) $item->id),

                        'item_id' => $item->item_id ?? null,
                        'nama_item' => $item->nama_item,
                        'item_name' => $item->nama_item,

                        'qty' => $qty,
                        'ordered_qty' => $qty,

                        'qty_received' => $qtyPosted,
                        'received_qty' => $qtyPosted,

                        'qty_draft_receive' => $qtyDraft,
                        'draft_receive_qty' => $qtyDraft,

                        'qty_outstanding_receive' => $qtyOutstanding,
                        'remaining_qty' => $qtyOutstanding,

                        'satuan_id' => $item->satuan,
                        'satuan' => $item->unit->nama ?? $item->unit->kode ?? '-',
                        'unit' => $item->unit->nama ?? $item->unit->kode ?? '-',

                        'harga_unit' => $hargaUnit,
                        'subtotal' => (float) ($item->subtotal ?? 0),
                        'subtotal_gr' => $qtyPosted * $hargaUnit,
                        'subtotal_draft' => $qtyDraft * $hargaUnit,
                        'subtotal_outstanding' => $qtyOutstanding * $hargaUnit,

                        'keterangan' => $item->keterangan,
                        'notes' => $item->keterangan,
                    ];
                })
                ->filter(fn($item) => (float) $item['remaining_qty'] > 0)
                ->values();

            return response()->json([
                'success' => true,
                'message' => __('purchase_order_messages.receivable.items_loaded'),
                'data' => [
                    'id' => Crypt::encryptString((string) $purchaseOrder->id),
                    'public_id' => Crypt::encryptString((string) $purchaseOrder->id),

                    'po_number' => $purchaseOrder->nomor_po,
                    'nomor_po' => $purchaseOrder->nomor_po,
                    'tanggal_po' => $purchaseOrder->tanggal_po,

                    'vendor_id' => $purchaseOrder->vendor_id,
                    'vendor_name' => $purchaseOrder->vendor->nama_vendor ?? '-',
                    'vendor' => $purchaseOrder->vendor ? [
                        'id' => $purchaseOrder->vendor->id,
                        'nama_vendor' => $purchaseOrder->vendor->nama_vendor ?? '-',
                        'status_pkp' => $purchaseOrder->vendor->status_pkp ?? 'NON_PKP',
                        'jenis_pembayaran' => $purchaseOrder->vendor->jenis_pembayaran ?? null,
                        'top' => $purchaseOrder->vendor->top ?? null,
                    ] : null,

                    'cabang_id' => $purchaseOrder->cabang,
                    'cabang_name' => $purchaseOrder->cabangData->nama_cabang ?? '-',
                    'cabang' => [
                        'id' => $purchaseOrder->cabangData->id ?? null,
                        'nama_cabang' => $purchaseOrder->cabangData->nama_cabang ?? '-',
                        'inisial_cabang' => $purchaseOrder->cabangData->inisial_cabang ?? '-',
                    ],

                    'department_id' => $purchaseOrder->id_department,
                    'department_name' => $purchaseOrder->departmentData->nama ?? '-',
                    'department' => [
                        'id' => $purchaseOrder->departmentData->id ?? null,
                        'kode' => $purchaseOrder->departmentData->kode ?? '-',
                        'nama' => $purchaseOrder->departmentData->nama ?? '-',
                    ],

                    'status' => $purchaseOrder->status,
                    'status_receive' => $purchaseOrder->status_receive,

                    'items' => $items,
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Purchase Order] receivableItems error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.receivable.items_load_failed'),
                'data' => null,
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    private function generatePurchaseOrderApprovals(PurchaseOrder $po): void
    {
        PurchaseOrderApproval::where('purchase_order_id', $po->id)->delete();

        $amount = (float) ($po->total_nilai ?? 0);

        if ($amount <= 0) {
            throw new \Exception('Total nilai Purchase Order tidak valid untuk approval.');
        }

        $flows = ApprovalFlow::with(['steps'])
            ->where('module_name', 'procurement')
            ->where('document_type', 'PO')
            ->where('is_active', true)
            ->where(function ($query) use ($amount) {
                $query
                    ->where(function ($q) {
                        $q->where(function ($qq) {
                            $qq->whereNull('min_amount')
                                ->orWhere('min_amount', '<=', 0);
                        })
                            ->where(function ($qq) {
                                $qq->whereNull('max_amount')
                                    ->orWhere('max_amount', '<=', 0);
                            });
                    })
                    ->orWhere(function ($q) use ($amount) {
                        $q->where(function ($qq) use ($amount) {
                            $qq->whereNull('min_amount')
                                ->orWhere('min_amount', '<=', $amount);
                        })
                            ->where(function ($qq) {
                                $qq->whereNotNull('min_amount')
                                    ->orWhereNotNull('max_amount');
                            });
                    });
            })
            ->orderByRaw('COALESCE(min_amount, 0) ASC')
            ->orderByRaw('COALESCE(max_amount, 0) ASC')
            ->get();

        if ($flows->isEmpty()) {
            throw new \Exception('Approval flow Purchase Order belum disetting untuk nominal PO ini.');
        }

        $approvalSteps = collect();
        $usedApproverKeys = [];

        foreach ($flows as $flow) {
            foreach ($flow->steps->sortBy('step_order') as $step) {
                $approverType = strtoupper((string) $step->approver_type);
                $approverKey = $approverType . '-' . $step->approver_id;

                if (in_array($approverKey, $usedApproverKeys, true)) {
                    continue;
                }

                $usedApproverKeys[] = $approverKey;

                $approvalSteps->push([
                    'approval_flow_id' => $flow->id,
                    'approval_flow_step_id' => $step->id,
                    'approver_type' => $approverType,
                    'approver_id' => $step->approver_id,
                    'label' => $step->label,
                ]);
            }
        }

        if ($approvalSteps->isEmpty()) {
            throw new \Exception('Step approval Purchase Order belum disetting.');
        }

        foreach ($approvalSteps->values() as $index => $step) {
            PurchaseOrderApproval::create([
                'purchase_order_id' => $po->id,
                'step_order' => $index + 1,
                'approver_type' => $step['approver_type'],
                'approver_id' => $step['approver_id'],
                'approver_name_snapshot' => null,
                'label' => $step['label'],
                'status' => $index === 0 ? 'WAITING' : 'PENDING',
            ]);
        }

        Log::info('[Purchase Order] Approval generated', [
            'po_id' => $po->id,
            'nomor_po' => $po->nomor_po,
            'amount' => $amount,
            'flows' => $flows->map(fn($flow) => [
                'id' => $flow->id,
                'name' => $flow->name,
                'document_type' => $flow->document_type,
                'min_amount' => $flow->min_amount,
                'max_amount' => $flow->max_amount,
            ])->values()->toArray(),
            'steps' => $approvalSteps->values()->toArray(),
        ]);
    }

    private function terbilang($angka): string
    {
        $angka = abs((int) $angka);
        $huruf = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];

        if ($angka < 12) {
            return $huruf[$angka];
        }

        if ($angka < 20) {
            return $this->terbilang($angka - 10) . ' Belas';
        }

        if ($angka < 100) {
            return $this->terbilang($angka / 10) . ' Puluh ' . $this->terbilang($angka % 10);
        }

        if ($angka < 200) {
            return 'Seratus ' . $this->terbilang($angka - 100);
        }

        if ($angka < 1000) {
            return $this->terbilang($angka / 100) . ' Ratus ' . $this->terbilang($angka % 100);
        }

        if ($angka < 2000) {
            return 'Seribu ' . $this->terbilang($angka - 1000);
        }

        if ($angka < 1000000) {
            return $this->terbilang($angka / 1000) . ' Ribu ' . $this->terbilang($angka % 1000);
        }

        if ($angka < 1000000000) {
            return $this->terbilang($angka / 1000000) . ' Juta ' . $this->terbilang($angka % 1000000);
        }

        return $this->terbilang($angka / 1000000000) . ' Miliar ' . $this->terbilang($angka % 1000000000);
    }

    private function terbilangRupiah(float $angka): string
    {
        return trim(preg_replace('/\s+/', ' ', $this->terbilang($angka))) . ' Rupiah';
    }

    private function terbilangRupiahEnglish(
        float $amount,
    ): string {
        $number = (int) round($amount);

        if ($number === 0) {
            return 'Zero Rupiah';
        }

        return $this->numberToWordsEnglish(
            $number,
        ) . ' Rupiah';
    }

    private function numberToWordsEnglish(
        int $number,
    ): string {
        if ($number < 0) {
            return 'Minus '
                . $this->numberToWordsEnglish(
                    abs($number),
                );
        }

        $ones = [
            0 => '',
            1 => 'One',
            2 => 'Two',
            3 => 'Three',
            4 => 'Four',
            5 => 'Five',
            6 => 'Six',
            7 => 'Seven',
            8 => 'Eight',
            9 => 'Nine',
            10 => 'Ten',
            11 => 'Eleven',
            12 => 'Twelve',
            13 => 'Thirteen',
            14 => 'Fourteen',
            15 => 'Fifteen',
            16 => 'Sixteen',
            17 => 'Seventeen',
            18 => 'Eighteen',
            19 => 'Nineteen',
        ];

        $tens = [
            2 => 'Twenty',
            3 => 'Thirty',
            4 => 'Forty',
            5 => 'Fifty',
            6 => 'Sixty',
            7 => 'Seventy',
            8 => 'Eighty',
            9 => 'Ninety',
        ];

        if ($number < 20) {
            return $ones[$number];
        }

        if ($number < 100) {
            $tenValue = intdiv(
                $number,
                10,
            );

            $remainder = $number % 10;

            return trim(
                $tens[$tenValue]
                    . (
                        $remainder > 0
                        ? ' ' . $ones[$remainder]
                        : ''
                    ),
            );
        }

        if ($number < 1_000) {
            $hundreds = intdiv(
                $number,
                100,
            );

            $remainder = $number % 100;

            return trim(
                $ones[$hundreds]
                    . ' Hundred'
                    . (
                        $remainder > 0
                        ? ' '
                        . $this->numberToWordsEnglish(
                            $remainder,
                        )
                        : ''
                    ),
            );
        }

        $scales = [
            1_000_000_000_000 => 'Trillion',
            1_000_000_000 => 'Billion',
            1_000_000 => 'Million',
            1_000 => 'Thousand',
        ];

        foreach ($scales as $scaleValue => $scaleName) {
            if ($number >= $scaleValue) {
                $mainNumber = intdiv(
                    $number,
                    $scaleValue,
                );

                $remainder = $number % $scaleValue;

                return trim(
                    $this->numberToWordsEnglish(
                        $mainNumber,
                    )
                        . ' '
                        . $scaleName
                        . (
                            $remainder > 0
                            ? ' '
                            . $this->numberToWordsEnglish(
                                $remainder,
                            )
                            : ''
                        ),
                );
            }
        }

        return '';
    }

    private function recalculatePurchaseRequestItems(int $purchaseRequestId): void
    {
        $prItems = PurchaseRequestItem::where('purchase_request_id', $purchaseRequestId)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->get();

        foreach ($prItems as $prItem) {
            $qtyPo = PurchaseOrderItem::query()
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                ->where('purchase_order_items.purchase_request_item_id', $prItem->id)
                ->whereNull('purchase_order_items.deleted_at')
                ->whereNull('purchase_orders.deleted_at')

                /*
            |--------------------------------------------------------------------------
            | Jangan hitung PO yang sudah reject/cancel
            |--------------------------------------------------------------------------
            */
                ->whereNotIn('purchase_orders.status', [
                    'REJECTED',
                    'CANCELLED',
                ])
                ->sum('purchase_order_items.qty');

            $qtyRequest = (float) ($prItem->qty ?? 0);
            $qtyPo = (float) $qtyPo;

            $prItem->update([
                'qty_po' => $qtyPo,
                'qty_outstanding' => max($qtyRequest - $qtyPo, 0),
            ]);
        }
    }

    private function generateDraftPONumber(): string
    {
        $year = (int) now()->format('Y');

        /*
        | Deret nomor draft dipakai bersama seluruh cabang, jadi dua permintaan
        | yang berjalan bersamaan akan menyimpulkan nomor yang sama bila tidak
        | diserialkan lebih dulu.
        */
        DocumentNumberLock::acquire('po', 'draft', (string) $year);

        /*
        |--------------------------------------------------------------------------
        | Ambil nomor draft PO terbesar pada tahun berjalan
        |--------------------------------------------------------------------------
        | withTrashed() memastikan nomor PO yang sudah dihapus tetap dianggap
        | pernah digunakan dan tidak dipakai ulang.
        */
        $lastNumber = PurchaseOrder::withTrashed()
            ->where(
                'nomor_po',
                'ILIKE',
                "DRAFT/PO/{$year}/%",
            )
            ->selectRaw("
            COALESCE(
                MAX(
                    CAST(
                        SPLIT_PART(nomor_po, '/', 4)
                        AS INTEGER
                    )
                ),
                0
            ) AS last_number
        ")
            ->value('last_number');

        $nextNumber = (int) $lastNumber + 1;

        /*
        |--------------------------------------------------------------------------
        | Pastikan nomor belum pernah digunakan
        |--------------------------------------------------------------------------
        | Tetap periksa data aktif maupun soft deleted.
        */
        do {
            $draftNumber = sprintf(
                'DRAFT/PO/%d/%04d',
                $year,
                $nextNumber,
            );

            $alreadyExists = PurchaseOrder::withTrashed()
                ->where('nomor_po', $draftNumber)
                ->exists();

            if ($alreadyExists) {
                $nextNumber++;
            }
        } while ($alreadyExists);

        return $draftNumber;
    }

    /*
    |--------------------------------------------------------------------------
    | Visibility Scope Purchase Order
    |--------------------------------------------------------------------------
    | Dipakai bersama oleh index() dan exportExcel() supaya aturan visibilitas
    | tidak punya dua salinan yang bisa berbeda.
    |
    | Sumber visibility:
    | 1. Permission view scope.
    | 2. User atau role-nya pernah menjadi approver.
    | 3. User adalah pembuat PR yang ditarik ke PO tersebut.
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Filter daftar Purchase Order
    |--------------------------------------------------------------------------
    | Dipakai bersama index() dan exportExcel().
    |
    | Perhatikan filter tahun: bila parameter 'year' tidak dikirim, nilainya
    | jatuh ke tahun berjalan -- bukan "semua tahun". Perilaku ini sengaja
    | dipertahankan supaya isi file export sama dengan daftar.
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Export Excel Purchase Order
    |--------------------------------------------------------------------------
    | Gerbang aksesnya adalah permission CREATE, bukan view.
    |
    | Alasannya: PO dapat terlihat oleh pihak di luar pembuatnya -- approver,
    | dan pemilik PR yang ditarik ke PO tersebut. Mereka boleh membaca satu
    | dokumen yang menyangkut dirinya, tetapi tidak boleh menarik keseluruhan
    | data PO keluar sistem. Karena itu export dibatasi ke pihak yang memang
    | berwenang membuat PO.
    |
    | Setelah gerbang itu lolos, isi file tetap dibatasi visibility scope yang
    | sama dengan daftar, sehingga user hanya mengekspor yang memang terlihat
    | olehnya.
    |--------------------------------------------------------------------------
    */
    public function exportExcel(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => __('purchase_order_messages.department_unavailable'),
                ], 401);
            }

            $lang = strtolower(trim((string) $request->query('lang', 'id')));

            if (!in_array($lang, ['id', 'en'], true)) {
                $lang = 'id';
            }

            app()->setLocale($lang);

            /*
            |--------------------------------------------------------------------------
            | Gerbang: permission export tersendiri
            |--------------------------------------------------------------------------
            | Permission ini tidak memakai scope. Yang menentukan ISI file adalah
            | visibility PO yang sama persis dengan daftar -- termasuk jalur
            | "user melihat PO karena ada PR miliknya di dalamnya". Jadi permission
            | export hanya menjawab "boleh menarik data keluar atau tidak",
            | bukan "boleh melihat data siapa".
            |--------------------------------------------------------------------------
            */
            if (!$user->hasPermission('purchase_order.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('purchase_order_messages.export.forbidden'),
                ], 403);
            }

            /*
            |--------------------------------------------------------------------------
            | Visibility disamakan dengan index()
            |--------------------------------------------------------------------------
            | $canView sengaja tetap dibaca dari permission view. Bila user tidak
            | punya view, blok scope menghasilkan nol baris, tetapi jalur approver
            | dan pemilik PR tetap berlaku -- persis seperti yang ia lihat di daftar.
            |--------------------------------------------------------------------------
            */
            $canView = $user->hasPermission('purchase_order.view');

            $viewScope = strtoupper(
                trim(
                    (string) (
                        $user->getPermissionScope('purchase_order.view') ?? 'NONE'
                    ),
                ),
            );

            $allowedScopes = [
                'NONE',
                'OWN_DATA',
                'OWN_DEPARTMENT',
                'OWN_CABANG',
                'ALL',
            ];

            if (!in_array($viewScope, $allowedScopes, true)) {
                $viewScope = 'NONE';
            }

            $userDepartmentIds = $user->accessibleDepartmentIds()->all();
            $userCabangIds = $user->accessibleBranchIds()->all();

            $userRoleIds = collect();

            if ($user->getAttribute('role_id')) {
                $userRoleIds->push((int) $user->getAttribute('role_id'));
            }

            if (method_exists($user, 'getActiveRoleId') && $user->getActiveRoleId()) {
                $userRoleIds->push((int) $user->getActiveRoleId());
            }

            $userRoleIds = $userRoleIds
                ->merge(
                    DB::table('user_roles')
                        ->where('user_id', $user->id)
                        ->pluck('role_id'),
                )
                ->filter(fn($roleId) => $roleId !== null && (int) $roleId > 0)
                ->map(fn($roleId) => (int) $roleId)
                ->unique()
                ->values();

            $query = PurchaseOrder::query()
                ->with([
                    'vendor',
                    'cabangData',
                    'departmentData',
                    'items.unit',
                    'purchaseRequests',
                ])
                ->orderByDesc('id');

            /*
            |--------------------------------------------------------------------------
            | Scope + filter yang sama persis dengan index()
            |--------------------------------------------------------------------------
            */
            $this->applyPurchaseOrderVisibilityScope(
                $query,
                $user,
                $canView,
                $viewScope,
                $userRoleIds,
                $userCabangIds,
                $userDepartmentIds,
            );

            $this->applyPurchaseOrderListFilters($query, $request);

            $data = $query->get();

            $fileName = __('purchase_order_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new PurchaseOrderExport($data),
                $fileName,
            );
        } catch (\Throwable $e) {
            Log::error('[Purchase Order] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('purchase_order_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Satu PO tidak boleh mencampur Tipe Dokumen Khusus
    |--------------------------------------------------------------------------
    | Satu PO hanya boleh berisi PR dengan tipe dokumen yang sama -- termasuk
    | tidak boleh mencampur dokumen khusus dengan dokumen biasa.
    |
    | Alasannya: jalur approval diturunkan dari tipe dokumen. Bila satu PO
    | berisi campuran, tidak ada jawaban tunggal yang benar untuk "siapa yang
    | harus menyetujui", dan item dokumen khusus berisiko lolos lewat PO
    | campuran tanpa persetujuan yang semestinya.
    |
    | PR biasa bernilai NULL, sehingga PO dari department lain -- yang tidak
    | mengenal tipe khusus sama sekali -- selalu lolos pemeriksaan ini.
    |--------------------------------------------------------------------------
    */
    private function assertConsistentSpecialDocumentType($purchaseRequests): void
    {
        $types = collect($purchaseRequests)
            ->map(
                fn($pr) => $pr->special_document_type_id
                    ? (int) $pr->special_document_type_id
                    : null,
            )
            ->unique()
            ->values();

        if ($types->count() <= 1) {
            return;
        }

        throw ValidationException::withMessages([
            'purchase_request_ids' => [
                __('purchase_order_messages.purchase_request.special_type_mismatch'),
            ],
        ]);
    }

    private function applyPurchaseOrderListFilters($query, Request $request): void
    {
        /*
    |--------------------------------------------------------------------------
    | Search nomor PO
    |--------------------------------------------------------------------------
    */
        if ($request->filled('search')) {
            $search = trim(
                (string) $request->search,
            );

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where(
                        'nomor_po',
                        'ILIKE',
                        "%{$search}%",
                    );
                });
            }
        }

        /*
    |--------------------------------------------------------------------------
    | Filter status
    |--------------------------------------------------------------------------
    */
        $status = strtoupper(
            trim((string) $request->status),
        );

        if (
            $status !== ''
            && $status !== 'ALL'
            && $status !== 'SEMUA'
        ) {
            $query->whereRaw(
                'UPPER(TRIM(status)) = ?',
                [$status],
            );
        }

        /*
    |--------------------------------------------------------------------------
    | Filter tanggal
    |--------------------------------------------------------------------------
    */
        if ($request->filled('tanggal_mulai')) {
            $query->whereDate(
                'tanggal_po',
                '>=',
                $request->tanggal_mulai,
            );
        }

        if ($request->filled('tanggal_selesai')) {
            $query->whereDate(
                'tanggal_po',
                '<=',
                $request->tanggal_selesai,
            );
        }

        /*
    |--------------------------------------------------------------------------
    | Filter tahun
    |--------------------------------------------------------------------------
    */
        $year = (int) (
            $request->year
            ?? now()->year
        );

        if ($year > 0) {
            $query->whereYear(
                'tanggal_po',
                $year,
            );
        }
    }

    private function applyPurchaseOrderVisibilityScope(
        $query,
        $user,
        bool $canView,
        string $viewScope,
        $userRoleIds,
        $userCabangIds,
        $userDepartmentIds,
    ): void {
        $query->where(function (
            $visibilityQuery
        ) use (
            $user,
            $userRoleIds,
            $canView,
            $viewScope,
            $userDepartmentIds,
            $userCabangIds,
        ) {
            /*
        |--------------------------------------------------------------------------
        | Visibility berdasarkan permission scope
        |--------------------------------------------------------------------------
        */
            $visibilityQuery->where(function (
                $scopeQuery
            ) use (
                $user,
                $canView,
                $viewScope,
                $userDepartmentIds,
                $userCabangIds,
            ) {
                /*
            |--------------------------------------------------------------------------
            | Tidak memiliki permission view
            |--------------------------------------------------------------------------
            */
                if (
                    !$canView
                    || $viewScope === 'NONE'
                ) {
                    $scopeQuery->whereRaw('1 = 0');

                    return;
                }

                /*
            |--------------------------------------------------------------------------
            | Semua data
            |--------------------------------------------------------------------------
            */
                if ($viewScope === 'ALL') {
                    $scopeQuery->whereRaw('1 = 1');

                    return;
                }

                /*
            |--------------------------------------------------------------------------
            | Data yang dibuat/request oleh user login
            |--------------------------------------------------------------------------
            */
                if ($viewScope === 'OWN_DATA') {
                    $scopeQuery->where(function ($q) use ($user) {
                        $q
                            ->where(
                                'created_by',
                                $user->id,
                            )
                            ->orWhere(
                                'requester_signed_by',
                                $user->id,
                            );
                    });

                    return;
                }

                /*
            |--------------------------------------------------------------------------
            | Data department user login
            |--------------------------------------------------------------------------
            */
                if ($viewScope === 'OWN_DEPARTMENT') {
                    if (empty($userDepartmentIds)) {
                        $scopeQuery->whereRaw('1 = 0');

                        return;
                    }

                    $scopeQuery->whereIn(
                        'id_department',
                        $userDepartmentIds,
                    );

                    return;
                }

                /*
            |--------------------------------------------------------------------------
            | Data cabang user login
            |--------------------------------------------------------------------------
            */
                if ($viewScope === 'OWN_CABANG') {
                    if (empty($userCabangIds)) {
                        $scopeQuery->whereRaw('1 = 0');

                        return;
                    }

                    $scopeQuery->whereIn(
                        'cabang',
                        array_map('strval', $userCabangIds),
                    );

                    return;
                }

                $scopeQuery->whereRaw('1 = 0');
            });

            /*
            | DOKUMEN BUATAN SENDIRI SELALU TERLIHAT.
            |
            | Jalur yang setara dengan jalur approver di bawahnya: "boleh
            | karena ini pekerjaan saya", dan "boleh karena ini dokumen saya".
            | Cakupan membatasi dokumen ORANG LAIN; ia tidak pernah
            | dimaksudkan menyembunyikan dokumen dari pembuatnya sendiri.
            |
            | NONE sengaja tidak ikut -- cakupan itu pernyataan "tidak ada
            | akses" yang ditulis dengan sadar di Role Permission. Lihat
            | keterangan lengkapnya di PettyCashVisibility::applyScopeOnly().
            */
            if ($viewScope !== 'NONE' && $user->id) {
                $visibilityQuery->orWhere('purchase_orders.created_by', $user->id);
            }

            /*
        |--------------------------------------------------------------------------
        | Approver langsung USER
        |--------------------------------------------------------------------------
        | Tetap dapat melihat PO tempat dia terlibat meskipun di luar scope.
        |--------------------------------------------------------------------------
        */
            $visibilityQuery->orWhereHas(
                'approvals',
                function ($q) use ($user) {
                    $q
                        ->whereRaw(
                            'UPPER(TRIM(approver_type)) = ?',
                            ['USER'],
                        )
                        ->where(
                            'approver_id',
                            $user->id,
                        );
                },
            );

            /*
        |--------------------------------------------------------------------------
        | Approver berdasarkan ROLE
        |--------------------------------------------------------------------------
        */
            if ($userRoleIds->isNotEmpty()) {
                $visibilityQuery->orWhereHas(
                    'approvals',
                    function ($q) use ($userRoleIds) {
                        $q
                            ->whereRaw(
                                'UPPER(TRIM(approver_type)) = ?',
                                ['ROLE'],
                            )
                            ->whereIn(
                                'approver_id',
                                $userRoleIds->all(),
                            );
                    },
                );
            }

            /*
        |--------------------------------------------------------------------------
        | Pembuat Purchase Requisition yang ditarik ke PO ini
        |--------------------------------------------------------------------------
        | User yang PR-nya dijadikan PO tetap dapat melihat PO tersebut
        | meskipun cabang/department/scope PO di luar aksesnya. Satu PO
        | bisa berisi banyak PR dari user berbeda-beda, jadi cukup salah
        | satu PR di PO tersebut milik user login.
        |--------------------------------------------------------------------------
        */
            $visibilityQuery->orWhereHas(
                'purchaseRequests',
                function ($q) use ($user) {
                    $q->where(
                        'purchase_requests.created_by',
                        $user->id,
                    );
                },
            );
        });
    }

}
