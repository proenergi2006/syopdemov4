<?php

namespace App\Http\Controllers\Api;

use App\Exports\ClaimExport;
use App\Support\ModuleApproverCheck;
use App\Exceptions\BulkDocumentActionException;
use App\Http\Controllers\Concerns\ProcessesBulkDocumentAction;
use App\Http\Controllers\Concerns\SchedulesPayment;
use App\Http\Controllers\Api\BusinessTripController;
use App\Http\Controllers\Controller;
use App\Support\OtherPaymentDisbursementGuard;
use App\Support\DocumentActionScope;
use App\Support\DocumentChainGuard;
use App\Support\LineAttachment;
use App\Support\UserHomeAccess;
use App\Services\FundRequest\CombinedPrintComposer;
use App\Services\FundRequest\PrintAttachmentCollector;
use App\Services\FundRequest\ReceiptReversalService;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\RevisionNotifier;
use App\Models\FundRequestRevision;
use App\Models\BusinessTrip;
use App\Models\Claim;
use App\Services\FundRequest\AmountRevisionService;
use App\Models\ClaimApproval;
use App\Models\ClaimAttachment;
use App\Models\ClaimItem;
use App\Services\FundRequest\Claim\ClaimApprovalGeneratorService;
use App\Services\FundRequest\Claim\ClaimApprovalService;
use App\Services\FundRequest\Claim\ClaimMailService;
use App\Services\FundRequest\Claim\ClaimNotificationService;
use App\Services\FundRequest\Claim\ClaimNumberService;
use App\Models\PettyCashCeiling;
use App\Services\FundRequest\PettyCash\PettyCashEligibilityService;
use App\Services\FundRequest\RupiahWords;
use App\Services\FundRequest\TransactionCategorySetService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/*
|--------------------------------------------------------------------------
| Claim
|--------------------------------------------------------------------------
| Modul Pengajuan Dana. Kebalikan FPU: uangnya sudah lebih dulu dikeluarkan
| pemohon, lalu diminta penggantiannya -- sehingga bukti pengeluaran sudah
| menempel sejak dokumen dibuat dan tidak ada dokumen realisasi.
|
| Alur dokumen:
|
|   DRAFT -> IN PROGRESS -> APPROVED -> PAID
|                        \-> REJECTED
|             (APPROVED) \-> CANCELLED
|
| Yang sudah dibangun: CRUD, submit, dan approval. Tahap Finance (menandai
| penggantian sudah dibayarkan), pembatalan, export, dan cetak menyusul.
|--------------------------------------------------------------------------
*/
class ClaimController extends Controller
{
    use ProcessesBulkDocumentAction;
    use SchedulesPayment;

    private const ALLOWED_SCOPES = [
        'NONE',
        'OWN_DATA',
        'OWN_DEPARTMENT',
        'OWN_CABANG',
        'ALL',
    ];

    private const ATTACHMENT_MIMES = 'jpg,jpeg,png,pdf';

    private const ATTACHMENT_MAX_KB = 3000;

    /*
    |--------------------------------------------------------------------------
    | Daftar Claim
    |--------------------------------------------------------------------------
    */
    public function index(
        Request $request,
        ClaimApprovalService $approvalService,
    ): JsonResponse {
        $user = $request->user();

        $perPage = (int) $request->input('per_page', 10);
        $perPage = $perPage > 0 ? $perPage : 10;

        try {
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.user_not_authenticated'),
                    'data' => [],
                    'meta' => $this->emptyMeta($perPage),
                    'abilities' => $this->emptyAbilities(),
                ], 401);
            }

            $context = $this->resolveViewContext($user);

            $canSubmit = $user->hasPermission('claim.submit');

            $abilities = [
                /*
                | Berdiri di rantai approval modul ini.
                |
                | Penentu tampil tidaknya saringan "hanya yang menunggu approval
                | saya". Bagi yang tidak pernah menyetujui apa pun di sini,
                | saringan itu hanya tombol yang selalu mengosongkan daftar --
                | dan yang menyalakannya akan mengira datanya hilang.
                */
                'is_approver' => ModuleApproverCheck::isApprover($user, 'claim_approvals'),

                'can_view' => $user->hasPermission('claim.view'),
                'view_scope' => $context['scope'],
                'can_create' => $user->hasPermission('claim.create'),
                'can_update' => $user->hasPermission('claim.update'),
                'can_submit' => $canSubmit,
                'can_delete' => $user->hasPermission('claim.delete'),
                'can_cancel' => $user->hasPermission('claim.cancel'),
                'can_receive' => $user->hasPermission('claim.receive'),
                /*
                | Menentukan bentuk layar penerimaan: sekadar pertanyaan,
                | atau modal berisi rincian yang nominalnya bisa dibetulkan.
                */
                'can_revise_amount' => $user->hasPermission('claim.revise_amount'),
                'can_pay' => $user->hasPermission('claim.pay'),

                /*
                | Penolakan di meja Finance. Dipakai layar untuk menentukan
                | perlu tidaknya kolom saringan dan tombolnya disiapkan sama
                | sekali -- boleh tidaknya BARIS TERTENTU ditolak dijawab
                | per baris, karena statusnya ikut menentukan.
                */
                'can_finance_reject' => $user->hasPermission('claim.finance_reject'),
            ];

            $query = Claim::query()
                ->withCount('attachments')
                ->with([
                    'businessTrip:id,trip_number,depart_date,return_date,status',
                    'branchData',
                    'departmentData',
                    'transactionCategory',
                    'items.transactionCategory:id,name',
                    'approvals' => function ($approvalQuery) {
                        $approvalQuery
                            ->orderBy('step_order')
                            ->orderBy('id');
                    },
                ]);

            $this->applyVisibilityScope(
                $query,
                $user,
                $context['scope'],
                $context['userRoleIds'],
                $context['branchIds'],
                $context['departmentIds'],
            );

            /*
            | Filter "menunggu approval saya" harus diterapkan pada query, bukan
            | setelah paginate, agar jumlah halaman tetap benar.
            */
            if ($request->boolean('waiting_my_approval')) {
                $query
                    ->where('claims.status', Claim::STATUS_IN_PROGRESS)
                    ->whereHas('approvals', function ($approvalQuery) use ($context, $user) {
                        $approvalQuery->where(
                            'claim_approvals.status',
                            ClaimApproval::STATUS_WAITING,
                        );

                        $this->applyApproverMatch($approvalQuery, $user, $context['userRoleIds']);
                    });
            }

            $this->applyListFilters($query, $request);

            /*
            | Dokumen yang menunggu approval user login selalu tampil di atas.
            | Hanya memengaruhi urutan -- scope, filter, dan isi response tidak
            | terpengaruh.
            */
            $query->withExists([
                'approvals as is_waiting_my_approval' => function ($approvalQuery) use (
                    $context,
                    $user,
                ) {
                    $approvalQuery
                        ->whereRaw('claims.status = ?', [Claim::STATUS_IN_PROGRESS])
                        ->where(
                            'claim_approvals.status',
                            ClaimApproval::STATUS_WAITING,
                        );

                    $this->applyApproverMatch($approvalQuery, $user, $context['userRoleIds']);
                },
            ]);

            /*
            | Bahan bendera "tidak bisa dibatalkan karena ada Petty Cash di
            | atasnya".
            |
            | withExists, bukan panggilan per baris: pertanyaannya menembak
            | tabel penghubung, dan menanyakannya di dalam perulangan baris
            | berarti satu query tambahan untuk setiap claim yang tampil.
            |
            | Status disaring DocumentChainGuard dengan kolom berkualifikasi --
            | kueri ini melakukan join, dan 'status' tanpa nama tabel ambigu
            | antara claims dan petty_cashes.
            */
            $query->withExists([
                'pettyCashHolders as ditahan_petty_cash' => fn ($q) => DocumentChainGuard::scopeLive(
                    $q,
                    'petty_cashes.status',
                ),
            ]);

            $records = $query
                ->orderByDesc('is_waiting_my_approval')
                ->orderByDesc('claims.id')
                ->paginate($perPage);

            /*
            |--------------------------------------------------------------------------
            | Bahan penanda "wajib lewat kas kecil"
            |--------------------------------------------------------------------------
            | Claim yang nominalnya di bawah ambang cabangnya TIDAK boleh
            | diterima dari layar ini oleh siapa pun -- aturannya sudah
            | ditegakkan di pettyCashBlockingReceipt(), tapi selama ini baru
            | berbicara SESUDAH tombolnya ditekan.
            |
            | Ambangnya dikumpulkan di sini, bukan di dalam perulangan baris:
            | ceilingForBranch() menembak database setiap kali dipanggil, dan
            | memanggilnya per baris berarti satu query tambahan untuk setiap
            | claim yang tampil.
            */
            $ambangPerCabang = PettyCashCeiling::query()
                ->where('is_active', true)
                ->pluck('claim_threshold', 'branch_id')
                ->mapWithKeys(
                    fn ($ambang, $branchId): array => [
                        (int) $branchId => (float) $ambang,
                    ],
                );

            $canReceive = $user->hasPermission('claim.receive');
            $canFinanceReject = $user->hasPermission('claim.finance_reject');

            /*
            | Claim yang sedang dipegang Other Payment yang masih hidup.
            |
            | SATU kueri untuk seluruh halaman, bukan satu per baris: penjaga
            | rantainya menembak database setiap kali ditanya, dan daftar ini
            | memuat sampai 100 baris sekaligus.
            |
            | Petty Cash tidak ikut di sini -- ia sudah dijawab withExists
            | 'ditahan_petty_cash' di atas, yang memang sudah ada sebelum
            | penolakan Finance lahir.
            */
            $ditahanVoucher = $canFinanceReject
                ? collect(
                    OtherPaymentDisbursementGuard::holdingSourceIds('CLAIM')
                        ->whereIn('ops.source_id', $records->pluck('id')->all())
                        ->pluck('source_id'),
                )->map(fn ($id): int => (int) $id)->flip()
                : collect();

            $records->through(
                function (Claim $claim) use (
                    $user,
                    $approvalService,
                    $canSubmit,
                    $canReceive,
                    $canFinanceReject,
                    $ditahanVoucher,
                    $ambangPerCabang,
                ): array {
                    $status = strtoupper(trim((string) $claim->status));

                    $isCreator = (int) $claim->created_by === (int) $user->id;

                    $isSameDepartment = (
                        $user->departemen_id !== null
                        && (int) $claim->department_id === (int) $user->departemen_id
                    );

                    /*
                    | Draft dan dokumen revisian sama-sama bisa diajukan,
                    | oleh orang yang sama: pembuatnya atau rekan satu
                    | departmentnya. Mempersempitnya khusus untuk revisi akan
                    | menahan dokumen saat pemohonnya tidak di tempat.
                    */
                    $rowCanSubmit = (
                        $canSubmit
                        && in_array(
                            $status,
                            [Claim::STATUS_DRAFT, Claim::STATUS_NEED_REVISION],
                            true,
                        )
                        && ($isCreator || $isSameDepartment)
                    );

                    /*
                    | Claim ini wajib dibayar lewat petty cash: nominalnya
                    | tidak lebih dari ambang kas kecil cabangnya. Cabang
                    | tanpa plafon hidup tidak punya ambang, jadi claimnya
                    | tetap lewat jalur Finance seperti biasa.
                    */
                    $wajibPettyCash = (
                        $ambangPerCabang->has((int) $claim->branch)
                        && (float) $claim->total_amount
                            <= (float) $ambangPerCabang->get((int) $claim->branch)
                    );

                    /*
                    | Boleh tidaknya BARIS INI diterima, bukan sekadar "punya
                    | izin terima". Claim kecil tidak diterima siapa pun --
                    | uangnya keluar dari kas kecil, bukan dari kas Finance,
                    | dan Petty Cash mengambilnya langsung dari APPROVED.
                    */
                    $rowCanReceive = ($canReceive && !$wajibPettyCash);

                    $currentApproval = $claim->approvals->first(
                        fn(ClaimApproval $approval): bool =>
                        strtoupper((string) $approval->status) === ClaimApproval::STATUS_WAITING
                            && !$approvalService->isRequester($claim, $user)
                            && $approvalService->userCanApprove($approval, $user),
                    );

                    return [
                        'id' => $claim->id,
                        'public_id' => $claim->encrypted_id,
                        'claim_number' => $claim->claim_number,
                        'date' => optional($claim->date)->toDateString(),
                        'subject' => $claim->subject,

                        'transaction_category_id' => $claim->transaction_category_id,

                        /*
                        | Perjalanan dinas yang ditagihkan Claim ini, bila ada.
                        |
                        | Nomornya ikut supaya layar tidak perlu menebaknya dari id --
                        | pada rincian dan daftar tidak ada daftar perdin apa pun untuk
                        | mencocokkannya.
                        */
                        'business_trip_id' => $claim->business_trip_id,
                        'business_trip_number' => $claim->businessTrip?->trip_number,

                        /* Penentu boleh tidaknya cetakan digabung dengan perdinnya. */
                        'business_trip_status' => $claim->businessTrip?->status,
                        'transaction_category' => $claim->transactionCategory?->name,

                        'branch' => $claim->branchData?->nama_cabang ?? '-',
                        'branch_id' => $claim->branch,

                        'department' => $claim->departmentData?->kode ?? '-',
                        'department_name' => $claim->departmentData?->nama ?? '-',
                        'department_id' => $claim->department_id,

                        'total_amount' => (float) $claim->total_amount,

                        /*
                        | Jumlah lampiran, dipakai layar untuk menentukan perlu tidaknya
                        | bertanya "gabungkan lampiran ke dalam cetakan?". Dokumen tanpa
                        | lampiran tidak semestinya ditanyai.
                        */
                        'attachment_count' => (int) ($claim->attachments_count ?? 0),

                        /*
                        | Total yang diajukan pemohon sebelum revisi Finance. Null
                        | berarti angkanya apa adanya -- bukan nol, dan bukan salinan.
                        */
                        'original_total_amount' => $claim->original_total_amount !== null
                            ? (float) $claim->original_total_amount
                            : null,
                        'amount_revision_notes' => $claim->amount_revision_notes,
                        'notes' => $claim->notes,
                        'status' => $claim->status,

                        'can_submit' => $rowCanSubmit,
                        'can_approve' => $currentApproval !== null,

                        /* Nominalnya di bawah ambang: jalurnya petty cash. */
                        'petty_cash_only' => $wajibPettyCash,

                        /* Penentu tombol "Terima", DIHITUNG PER BARIS. */
                        'can_receive' => $rowCanReceive,
                        /*
                        | Penentu tombol "Batalkan", DIHITUNG PER BARIS.
                        |
                        | Izin batal punya cakupannya sendiri -- OWN_DATA,
                        | OWN_CABANG, dan seterusnya -- dan cakupan itu
                        | selama ini hanya ditegakkan di server. Layarnya
                        | cukup bertanya "punya izin batal atau tidak",
                        | sehingga tombolnya muncul di SETIAP dokumen yang
                        | boleh dilihat, termasuk milik orang lain.
                        |
                        | Yang menekannya memang tidak berhasil membatalkan
                        | apa pun; servernya menjawab "tidak ditemukan". Tapi
                        | kalimat itu tiba setelah ia mengetik alasan
                        | pembatalan, dan yang ia simpulkan bukan "saya tidak
                        | berhak" melainkan "sistemnya rusak".
                        |
                        | Dihitung dengan penjaga yang SAMA PERSIS dengan
                        | yang dipakai cancel(), bukan aturan tiruan.
                        */
                        'can_cancel' => DocumentActionScope::allows(
                            $user,
                            'claim.cancel',
                            $claim,
                            [
                                'branch' => 'branch',
                                'department' => 'department_id',
                                'owner' => 'created_by',
                            ],
                        ) && !$claim->ditahan_petty_cash,

                        /*
                        | Penentu tombol "Tolak" di meja Finance, DIHITUNG
                        | PER BARIS -- syaratnya sama persis dengan yang
                        | ditegakkan financeReject(), bukan aturan tiruan.
                        |
                        | Tanpa pemeriksaan rantai di sini, tombolnya muncul
                        | pada dokumen yang sudah ditarik ke Petty Cash atau
                        | Other Payment, dan yang menekannya baru tahu
                        | setelah mengetik alasan penolakan.
                        */
                        'can_finance_reject' => $canFinanceReject
                            && in_array(
                                $status,
                                [Claim::STATUS_APPROVED, Claim::STATUS_RECEIVED],
                                true,
                            )
                            && !$claim->ditahan_petty_cash
                            && !$ditahanVoucher->has((int) $claim->id),

                        'approval_id' => $currentApproval?->id,
                        'approval_step_order' => $currentApproval
                            ? (int) $currentApproval->step_order
                            : null,
                        'approval_label' => $currentApproval?->label,
                        'approval_mode' => $currentApproval?->approval_mode,

                        /*
                        | Penanda revisi untuk daftar. Inilah satu-satunya
                        | hal yang memberi tahu approver bahwa yang akan ia
                        | setujui pernah dikembalikan -- notifikasi bisa
                        | terlewat, lencana di barisnya tidak.
                        */
                        'revision_count' => (int) ($claim->revision_count ?? 0),

                        'item_count' => $claim->items->count(),

                        'created_at' => $claim->created_at,
                        'created_by' => $claim->created_by,

                        'submitted_at' => $claim->submitted_at,
                        'submitted_by' => $claim->submitted_by,

                        'received_at' => $claim->received_at,
                        'scheduled_payment_date' => $claim->scheduled_payment_date,
                        'payment_timing' => $this->paymentTiming(
                            $claim->scheduled_payment_date,
                            $claim->paid_at,
                        ),
                        'paid_at' => $claim->paid_at,
                    ];
                },
            );

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.index.loaded'),
                'data' => $records->items(),
                'meta' => [
                    'current_page' => $records->currentPage(),
                    'last_page' => $records->lastPage(),
                    'per_page' => $records->perPage(),
                    'total' => $records->total(),
                ],
                'abilities' => $abilities,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Claim] Index error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'user_id' => $user?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.index.load_failed'),
                'data' => [],
                'meta' => $this->emptyMeta($perPage),
                'abilities' => $this->emptyAbilities(),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Simpan Claim baru
    |--------------------------------------------------------------------------
    */
    public function store(
        Request $request,
        ClaimNumberService $numberService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.create')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.store.forbidden'),
            ], 403);
        }

        $storedPaths = [];

        DB::beginTransaction();

        try {
            $request->validate([
                'date' => ['required', 'date_format:Y-m-d'],
                'subject' => ['required', 'string', 'max:1000'],

                /*
                | Keterangan transaksi ikut menentukan approval flow, jadi
                | wajib diisi dan harus mengacu pada master yang aktif.
                */
                'transaction_category_id' => [
                    'required',
                    'integer',
                    'exists:fund_request_transaction_categories,id',
                ],

                /*
                | Himpunan keterangan transaksi yang boleh dipakai baris
                | rinciannya. Aturan isinya ada di TransactionCategorySetService
                | -- layanan yang sama dengan FPU, bukan aturan yang ditulis
                | ulang.
                */
                'transaction_category_ids' => ['nullable', 'array'],
                'transaction_category_ids.*' => ['integer'],

                'branch' => ['required'],
                'department_id' => ['required', 'integer'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'items' => ['required', 'string'],

                /*
                | Lampiran kini dikirim per baris rincian: line_attachments[i][].
                */
                'line_attachments.*.*' => [
                    'file',
                    'mimes:' . self::ATTACHMENT_MIMES,
                    'max:' . self::ATTACHMENT_MAX_KB,
                ],

                /*
                | Jumlah lampiran yang DINYATAKAN layar. Dipakai
                | ExplainUploadFailure untuk menangkap berkas yang dibuang
                | PHP tanpa jejak; di sini cukup dipastikan bentuknya.
                */
                'attachment_count' => ['nullable', 'integer', 'min:0'],

            ], LineAttachment::messages(), LineAttachment::attributes($request));

            $this->assertUserAccessAssignment(
                $user,
                $request->input('branch'),
                $request->input('department_id'),
            );

            /*
            | Himpunan keterangan transaksi headernya.
            |
            | Claim tidak punya sifat pengajuan, jadi tidak ada aturan "Non
            | Rutin hanya boleh satu" -- himpunannya boleh berisi berapa pun.
            | Pengirim yang belum mengenalnya jatuh ke penentu tunggalnya,
            | sehingga Claim tetap bisa dibuat seperti sebelumnya.
            */
            $himpunanKategori = $this->layananHimpunanKategori()->normalize(
                $request->filled('transaction_category_ids')
                    ? (array) $request->input('transaction_category_ids')
                    : [(int) $request->input('transaction_category_id')],
                null,
            );

            $items = $this->decodeItems($request->input('items'));

            /*
            | Tiap baris hanya boleh memakai keterangan transaksi dari himpunan
            | headernya, dan tiap anggota himpunan wajib punya minimal satu
            | baris. Keduanya dijaga layanan yang sama dengan FPU.
            */
            $items = $this->layananHimpunanKategori()->applyToItems(
                $items,
                $himpunanKategori,
            );

            /*
            | Perdinnya ditentukan sebelum apa pun disimpan. Kiriman yang
            | ditolak di sini tidak boleh meninggalkan draft separuh jadi.
            */
            $businessTripId = $this->resolveBusinessTripId($request, $user);

            $this->assertItemDatesWithinTrip($items, $businessTripId);

            $totalAmount = round(
                array_sum(array_map(fn(array $item) => (float) $item['amount'], $items)),
                2,
            );

            $claim = Claim::create([
                // Nomor final dibentuk saat submit, bukan saat draft dibuat.
                'claim_number' => $numberService->generateDraftNumber(),

                'date' => $request->input('date'),
                'subject' => $this->clean($request->input('subject')),

                'transaction_category_id'
                => (int) $request->input('transaction_category_id'),

                'business_trip_id' => $businessTripId,

                'branch' => (string) $request->input('branch'),
                'department_id' => (int) $request->input('department_id'),
                'total_amount' => $totalAmount,
                'notes' => $this->clean($request->input('notes')) ?: null,
                'status' => Claim::STATUS_DRAFT,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $itemIdsByIndex = [];

            foreach ($items as $index => $item) {
                $row = ClaimItem::create([
                    'claim_id' => $claim->id,
                    'date' => $item['date'],
                    'description' => $item['description'],
                    'amount' => $item['amount'],
                    'transaction_category_id' => $item['transaction_category_id'] ?? null,
                ]);

                $itemIdsByIndex[(int) $index] = (int) $row->id;
            }

            $this->simpanHimpunanKategori($claim, $himpunanKategori);

            $this->assertEveryLineHasAttachment($request, $itemIdsByIndex, []);

            $storedPaths = $this->storeLineAttachments(
                $request,
                $claim,
                $itemIdsByIndex,
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.store.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                ],
            ], 201);
        } catch (ValidationException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('claim_messages.store.invalid'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Claim] Store error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.store.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Detail Claim
    |--------------------------------------------------------------------------
    */
    public function show(
        string $publicId,
        Request $request,
        ClaimApprovalService $approvalService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.user_not_authenticated'),
            ], 401);
        }

        try {
            $claim = $this->findVisibleClaim($publicId, $user);

            if (!$claim) {
                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.show.not_found'),
                ], 404);
            }

            $claim->load([
                'businessTrip',
                'branchData',
                'departmentData',
                'transactionCategory',
                'items.transactionCategory:id,name',
                'attachments',
                'creator:id,name',
                'submitter:id,name',
                'finalApprover:id,name',
                'rejecter:id,name',
                'canceller:id,name',
                'receiver:id,name',
                'payer:id,name',
                'approvals' => function ($approvalQuery) {
                    $approvalQuery->orderBy('step_order')->orderBy('id');
                },
            ]);

            $currentApproval = $claim->approvals->first(
                fn(ClaimApproval $approval): bool =>
                strtoupper((string) $approval->status) === ClaimApproval::STATUS_WAITING
                    && !$approvalService->isRequester($claim, $user)
                            && $approvalService->userCanApprove($approval, $user),
            );

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.show.loaded'),
                'data' => $this->transformDetail($claim, $currentApproval),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Claim] Show error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.show.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Data untuk form edit
    |--------------------------------------------------------------------------
    */
    public function edit(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.update')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.update.forbidden'),
            ], 403);
        }

        try {
            $claim = $this->findVisibleClaim($publicId, $user);

            if (!$claim) {
                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.show.not_found'),
                ], 404);
            }

            $claim->load([
                'items.transactionCategory:id,name',
                'attachments',
                'businessTrip',
            ]);

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.show.loaded'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                    'date' => optional($claim->date)->toDateString(),
                    'subject' => $claim->subject,
                    'transaction_category_id' => $claim->transaction_category_id,

                    /*
                    | Himpunan keterangan transaksinya. Tanpa ini, menyunting Claim
                    | lalu menyimpannya kembali akan menyusutkan himpunannya menjadi
                    | satu -- dan baris yang memakai keterangan lain mendadak berada
                    | di luar himpunan headernya sendiri.
                    */
                    'transaction_category_ids' => $this->layananHimpunanKategori()->idsFor($claim),

                    /*
                    | Perjalanan dinas yang ditagihkan Claim ini, bila ada.
                    |
                    | Nomornya ikut supaya layar tidak perlu menebaknya dari id --
                    | pada rincian dan daftar tidak ada daftar perdin apa pun untuk
                    | mencocokkannya.
                    */
                    'business_trip_id' => $claim->business_trip_id,
                    'business_trip_number' => $claim->businessTrip?->trip_number,
                    'branch' => $claim->branch,
                    'department_id' => $claim->department_id,
                    'total_amount' => (float) $claim->total_amount,

                    /*
                    | Total yang diajukan pemohon sebelum revisi Finance. Null
                    | berarti angkanya apa adanya -- bukan nol, dan bukan salinan.
                    */
                    'original_total_amount' => $claim->original_total_amount !== null
                        ? (float) $claim->original_total_amount
                        : null,
                    'amount_revision_notes' => $claim->amount_revision_notes,
                    'notes' => $claim->notes,
                    'status' => $claim->status,

                    /*
                    | Alasan pengembalian, bila dokumennya sedang butuh revisi.
                    |
                    | Dibaca pemohon di atas formnya, tepat saat ia hendak
                    | memperbaikinya. Null untuk dokumen lain -- termasuk yang
                    | pernah direvisi lalu sudah diajukan ulang: yang sudah
                    | selesai tidak perlu lagi diminta mengerjakannya.
                    */
                    'revision_count' => (int) ($claim->revision_count ?? 0),
                    'revision_open' => ($terbukaEdit = $claim->openRevision())
                        ? app(DocumentRevisionService::class)->sajikan($terbukaEdit)
                        : null,
                    'items' => $this->transformItems($claim),
                    'attachments' => $this->transformAttachments($claim),
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Claim] Edit error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.show.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ubah Claim
    |--------------------------------------------------------------------------
    | Hanya berlaku pada dokumen DRAFT. Setelah disubmit, isi dokumen sudah
    | menjadi dasar approval sehingga tidak boleh berubah.
    |--------------------------------------------------------------------------
    */
    public function update(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.update')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.update.forbidden'),
            ], 403);
        }

        $storedPaths = [];

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "claim.update" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'claim.update', $claim, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Claim tidak ditemukan.',
                ], 404);
            }

            /*
            | Draft, dan dokumen yang sedang butuh revisi.
            |
            | Keduanya sama-sama berada di tangan pemohon dan tidak sedang
            | menunggu keputusan siapa pun -- itulah yang membuat keduanya
            | boleh disunting. Statusnya sendiri yang menjaga sisanya.
            */
            $statusSaatIni = strtoupper((string) $claim->status);
            $sedangDirevisi = $statusSaatIni === Claim::STATUS_NEED_REVISION;

            if (
                !in_array(
                    $statusSaatIni,
                    [Claim::STATUS_DRAFT, Claim::STATUS_NEED_REVISION],
                    true,
                )
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.editable_only'),
                ], 422);
            }

            $request->validate([
                'date' => ['required', 'date_format:Y-m-d'],
                'subject' => ['required', 'string', 'max:1000'],

                /*
                | Keterangan transaksi ikut menentukan approval flow, jadi
                | wajib diisi dan harus mengacu pada master yang aktif.
                */
                'transaction_category_id' => [
                    'required',
                    'integer',
                    'exists:fund_request_transaction_categories,id',
                ],

                /*
                | Himpunan keterangan transaksi yang boleh dipakai baris
                | rinciannya. Aturan isinya ada di TransactionCategorySetService
                | -- layanan yang sama dengan FPU, bukan aturan yang ditulis
                | ulang.
                */
                'transaction_category_ids' => ['nullable', 'array'],
                'transaction_category_ids.*' => ['integer'],

                'branch' => ['required'],
                'department_id' => ['required', 'integer'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'items' => ['required', 'string'],
                'deleted_attachment_ids' => ['nullable', 'string'],

                /*
                | Lampiran kini dikirim per baris rincian: line_attachments[i][].
                */
                'line_attachments.*.*' => [
                    'file',
                    'mimes:' . self::ATTACHMENT_MIMES,
                    'max:' . self::ATTACHMENT_MAX_KB,
                ],

                /*
                | Jumlah lampiran yang DINYATAKAN layar. Dipakai
                | ExplainUploadFailure untuk menangkap berkas yang dibuang
                | PHP tanpa jejak; di sini cukup dipastikan bentuknya.
                */
                'attachment_count' => ['nullable', 'integer', 'min:0'],

            ], LineAttachment::messages(), LineAttachment::attributes($request));

            $this->assertUserAccessAssignment(
                $user,
                $request->input('branch'),
                $request->input('department_id'),
            );

            /*
            | Himpunan keterangan transaksi headernya.
            |
            | Claim tidak punya sifat pengajuan, jadi tidak ada aturan "Non
            | Rutin hanya boleh satu" -- himpunannya boleh berisi berapa pun.
            | Pengirim yang belum mengenalnya jatuh ke penentu tunggalnya,
            | sehingga Claim tetap bisa dibuat seperti sebelumnya.
            */
            $himpunanKategori = $this->layananHimpunanKategori()->normalize(
                $request->filled('transaction_category_ids')
                    ? (array) $request->input('transaction_category_ids')
                    : [(int) $request->input('transaction_category_id')],
                null,
            );

            $items = $this->decodeItems($request->input('items'));

            /*
            | Tiap baris hanya boleh memakai keterangan transaksi dari himpunan
            | headernya, dan tiap anggota himpunan wajib punya minimal satu
            | baris. Keduanya dijaga layanan yang sama dengan FPU.
            */
            $items = $this->layananHimpunanKategori()->applyToItems(
                $items,
                $himpunanKategori,
            );

            /*
            | Claim ini sendiri dikecualikan dari penyaring "sudah terpakai".
            | Tanpa itu, membuka Claim lama lalu menyimpannya kembali akan
            | ditolak oleh tautannya sendiri.
            */
            $businessTripId = $this->resolveBusinessTripId($request, $user, (int) $claim->id);

            $this->assertItemDatesWithinTrip($items, $businessTripId);

            $totalAmount = round(
                array_sum(array_map(fn(array $item) => (float) $item['amount'], $items)),
                2,
            );

            $claim->update([
                'date' => $request->input('date'),
                'subject' => $this->clean($request->input('subject')),

                'transaction_category_id'
                => (int) $request->input('transaction_category_id'),

                'business_trip_id' => $businessTripId,

                'branch' => (string) $request->input('branch'),
                'department_id' => (int) $request->input('department_id'),
                'total_amount' => $totalAmount,
                'notes' => $this->clean($request->input('notes')) ?: null,
                'updated_by' => $user->id,
            ]);

            /*
            | Baris rincian TIDAK lagi ditulis ulang seluruhnya.
            |
            | Sejak lampiran melekat pada baris, id baris menjadi identitas yang
            | dipakai baris lampiran maupun nama folder di server. Menghapus lalu
            | membuat ulang akan memutus keduanya setiap kali draft disunting.
            | Karena itu baris lama dicocokkan lewat id yang dikirim formulir.
            */
            $itemIdsByIndex = $this->syncItems($claim, $items);

            $deletedIds = $this->requestedDeletedAttachmentIds($request);

            $this->simpanHimpunanKategori($claim, $himpunanKategori);

            $this->assertEveryLineHasAttachment($request, $itemIdsByIndex, $deletedIds);

            $this->deleteRequestedAttachments($request, $claim);

            $storedPaths = $this->storeLineAttachments(
                $request,
                $claim,
                $itemIdsByIndex,
            );

            /*
            | Revisinya ditandai sudah mulai dikerjakan -- sekali saja, pada
            | penyimpanan pertama. Approver yang mengembalikannya dikabari di
            | situ, supaya ia tahu dokumennya sedang ditangani.
            */
            $revisiBerjalan = null;

            if ($sedangDirevisi) {
                if (app(DocumentRevisionService::class)->tandaiDirevisi($claim)) {
                    $revisiBerjalan = $claim->openRevision();
                }
            }

            DB::commit();

            if ($revisiBerjalan) {
                try {
                    app(RevisionNotifier::class)->sedangDirevisi($claim, $revisiBerjalan);
                } catch (\Throwable $notifyError) {
                    Log::error('[Claim] Notifikasi revisi dikerjakan gagal', [
                        'claim_id' => $claim->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.update.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('claim_messages.store.invalid'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Claim] Update error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.update.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Hapus Claim
    |--------------------------------------------------------------------------
    | Hanya draft yang boleh dihapus. Dokumen yang sudah masuk approval harus
    | melalui reject atau cancel supaya jejaknya tetap ada.
    |--------------------------------------------------------------------------
    */
    public function destroy(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.delete')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.destroy.forbidden'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "claim.delete" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'claim.delete', $claim, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Claim tidak ditemukan.',
                ], 404);
            }

            if (strtoupper((string) $claim->status) !== Claim::STATUS_DRAFT) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.destroy.only_draft'),
                ], 422);
            }

            $claim->items()->delete();
            $claim->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.destroy.success'),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Claim] Destroy error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.destroy.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Submit ke proses approval
    |--------------------------------------------------------------------------
    */
    public function submit(
        string $publicId,
        Request $request,
        ClaimNumberService $numberService,
        ClaimApprovalGeneratorService $approvalGenerator,
        ClaimNotificationService $notificationService,
        ClaimMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.submit')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.submit.forbidden'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::with(['items'])
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "claim.submit" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'claim.submit', $claim, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Claim tidak ditemukan.',
                ], 404);
            }

            /*
            | Draft, dan dokumen revisian yang sudah diperbaiki.
            |
            | Keduanya masuk lewat pintu yang sama karena yang terjadi
            | setelahnya memang sama persis: rantai approval dibuat,
            | statusnya menjadi berjalan, approver tahap pertama dikabari.
            */
            $statusSaatIni = strtoupper((string) $claim->status);
            $pengajuanUlang = $statusSaatIni === Claim::STATUS_NEED_REVISION;

            if (
                !in_array(
                    $statusSaatIni,
                    [Claim::STATUS_DRAFT, Claim::STATUS_NEED_REVISION],
                    true,
                )
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.submittable_only'),
                ], 422);
            }

            if ($claim->items->isEmpty()) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.submit.items_unavailable'),
                ], 422);
            }

            $requesterSignaturePath = $user->signature_path;

            if (blank($requesterSignaturePath)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.submit.signature_missing'),
                ], 422);
            }

            /*
            | Nomor final baru dibentuk di sini supaya deret nomor tidak habis
            | terpakai oleh draft yang batal diajukan.
            */
            if (str_starts_with((string) $claim->claim_number, 'DRAFT/')) {
                $claim->claim_number = $numberService->generateFinalNumber($claim);
            }

            $approvalGenerator->generate($claim);

            $submittedAt = now();

            /*
            | Revisinya ditutup: potret sesudahnya, daftar perubahannya, dan
            | siapa yang mengajukan ulang, sekaligus. Dipanggil setelah
            | rinciannya final dan sebelum statusnya berpindah.
            */
            $revisiDitutup = $pengajuanUlang
                ? app(DocumentRevisionService::class)->tutup($claim, $user)
                : null;

            $claim->status = Claim::STATUS_IN_PROGRESS;
            $claim->submitted_by = $user->id;

            /*
            | Tanggal pengajuan pertamanya dipertahankan: umur dokumen
            | dihitung sejak ia masuk antrean, dan revisi tidak membuatnya
            | muda kembali. Kapan diajukan ulang tercatat di riwayat revisinya.
            */
            if (!$pengajuanUlang || $claim->submitted_at === null) {
                $claim->submitted_at = $submittedAt;
            }

            $claim->requester_signed_by = $user->id;
            $claim->requester_signature_path = $requesterSignaturePath;
            $claim->requester_signed_at = $submittedAt;

            $claim->save();

            DB::commit();

            $claim->refresh();

            try {
                /*
                | Dokumen revisian dikabarkan dengan kalimatnya sendiri:
                | approver yang menerima permintaan biasa akan membacanya
                | sebagai dokumen baru, lalu menyetujui perubahan yang justru
                | menjadi sebab pengembaliannya tanpa melihatnya.
                */
                if ($revisiDitutup) {
                    app(RevisionNotifier::class)->diajukanUlang(
                        $claim,
                        $revisiDitutup,
                        fn($approval) => $notificationService->resolveApproverUsers($approval),
                    );
                } else {
                    $notificationService->notifyApprovalRequest($claim);
                }
            } catch (\Throwable $notificationError) {
                Log::error('[Claim] Notifikasi approver gagal dibuat', [
                    'claim_id' => $claim->id,
                    'claim_number' => $claim->claim_number,
                    'message' => $notificationError->getMessage(),
                ]);
            }

            /*
            | Email dipisah dari notifikasi in-app supaya kegagalan salah satu
            | tidak ikut membatalkan yang lain.
            */
            try {
                $mailService->sendApprovalRequest($claim);
            } catch (\Throwable $mailError) {
                Log::error('[Claim] Email approver gagal dikirim', [
                    'claim_id' => $claim->id,
                    'claim_number' => $claim->claim_number,
                    'message' => $mailError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.submit.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                    'status' => $claim->status,
                    'submitted_at' => $claim->submitted_at,
                    'submitted_by' => $claim->submitted_by,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('claim_messages.submit.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Claim] Submit error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.submit.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Approve step aktif
    |--------------------------------------------------------------------------
    */
    public function approve(
        string $publicId,
        Request $request,
        ClaimApprovalService $approvalService,
        ClaimNotificationService $notificationService,
        ClaimMailService $mailService,
    ): JsonResponse {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $user = $request->user();

            if (!$user) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $claim->status)
                !== Claim::STATUS_IN_PROGRESS
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.approve.not_in_progress'),
                ], 422);
            }

            $result = $approvalService->approveCurrentStep(
                $claim,
                $user,
                $validated['notes'] ?? null,
            );

            DB::commit();

            $claim->refresh();

            try {
                $notificationService->notifyApprovalStep(
                    $claim,
                    $user,
                    $result['approval'],
                    $result['has_pending_approval'],
                );

                /*
                | Pemohon hanya diemail saat approval tuntas; tahap tengah cukup
                | lewat notifikasi in-app.
                */
                if ($result['is_final_approved']) {
                    $mailService->sendApprovalStep($claim, $user, false);

                    /*
                    | Approval tuntas berarti dokumennya berpindah ke meja PIC
                    | penerimaan -- bukan langsung ke Finance. Pemberitahuannya
                    | berada di luar approval flow, jadi penerimanya pemegang
                    | permission penerimaan.
                    */
                    $notificationService->notifyReceiptRequest($claim);

                    $mailService->sendReceiptRequest($claim);
                }
            } catch (\Throwable $notifyError) {
                Log::error('[Claim] Notify approval result gagal', [
                    'claim_id' => $claim->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            if (
                $result['step_completed']
                && $result['has_pending_approval']
                && $result['next_step_order'] !== null
            ) {
                try {
                    $notificationService->notifyApprovalRequest($claim);

                    $mailService->sendApprovalRequest($claim);
                } catch (\Throwable $nextApproverError) {
                    Log::error('[Claim] Notify next approver gagal', [
                        'claim_id' => $claim->id,
                        'next_step_order' => $result['next_step_order'],
                        'message' => $nextApproverError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,

                'message' => $result['is_final_approved']
                    ? __('claim_messages.approve.final_success')
                    : (
                        $result['step_completed']
                        ? __('claim_messages.approve.step_success')
                        : __('claim_messages.approve.waiting_others')
                    ),

                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                    'status' => $claim->status,
                    'step_completed' => $result['step_completed'],
                    'has_pending_approval' => $result['has_pending_approval'],
                    'is_final_approved' => $result['is_final_approved'],
                    'next_step_order' => $result['next_step_order'],
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('claim_messages.approve.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Claim] Approve error', [
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.approve.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reject step aktif
    |--------------------------------------------------------------------------
    */
    public function reject(
        string $publicId,
        Request $request,
        ClaimApprovalService $approvalService,
        ClaimNotificationService $notificationService,
        ClaimMailService $mailService,
    ): JsonResponse {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $user = $request->user();

            if (!$user) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $claim->status)
                !== Claim::STATUS_IN_PROGRESS
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.reject.not_in_progress'),
                ], 422);
            }

            $approval = $approvalService->rejectCurrentStep(
                $claim,
                $user,
                $validated['notes'] ?? null,
            );

            DB::commit();

            $claim->refresh();

            try {
                $notificationService->notifyRejected($claim, $user);

                $mailService->sendRejected(
                    $claim,
                    $user,
                    $validated['notes'] ?? null,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Claim] Notify reject gagal', [
                    'claim_id' => $claim->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.reject.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                    'status' => $claim->status,
                    'approval_id' => $approval->id,
                    'rejected_at' => $approval->rejected_at,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('claim_messages.reject.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Claim] Reject error', [
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.reject.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pembayaran oleh Finance
    |--------------------------------------------------------------------------
    | Tahap terakhir Claim. Berada di luar approval flow: yang berwenang adalah
    | pemegang permission claim.pay, bukan approver dokumen ini.
    |
    | Tidak ada realisasi setelahnya -- bukti pengeluarannya sudah menempel
    | sejak dokumen dibuat, jadi PAID adalah akhir alurnya.
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Pembayaran banyak Claim sekaligus
    |--------------------------------------------------------------------------
    | Finance lazimnya membayar sekumpulan claim dalam satu kali proses, bukan
    | satu per satu. Tindakannya sama persis dengan pembayaran satuan --
    | hanya tanpa catatan dan lampiran, yang memang sudah tidak diisi dari
    | layar mana pun.
    |
    | Tiap dokumen berdiri sendiri: satu yang gagal tidak menggagalkan yang
    | lain. Lihat ProcessesBulkDocumentAction untuk alasannya.
    |--------------------------------------------------------------------------
    */
    /**
     * Menandai dokumen yang sudah disetujui sebagai sudah diterima.
     *
     * Tahap antara approval dan tahap penutup: berkasnya dinyatakan sudah di
     * tangan, baru setelah itu uangnya berpindah. Sama seperti FPU.
     *
     * Catatan dan lampiran masih diterima di sini walau layarnya tidak lagi
     * mengirimnya -- jalurnya sengaja dibiarkan utuh.
     */
    public function receive(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.receive')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.receive.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],

            'attachments' => ['nullable', 'array'],
            'attachments.*' => [
                'file',
                'mimes:' . self::ATTACHMENT_MIMES,
                'max:' . self::ATTACHMENT_MAX_KB,
            ],

            /*
            | Nominal hasil pembetulan Finance, bila ada. Wewenang dan
            | kewajiban alasannya diperiksa AmountRevisionService, dan hanya
            | kalau angkanya memang berubah -- lihat keterangan di sana.
            */
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required', 'integer'],
            'items.*.amount' => ['required', 'numeric', 'min:0'],

            'revision_notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'items.*.amount' => __('fund_request_messages.revision.amount_label'),
        ]);

        DB::beginTransaction();

        $storedPaths = [];

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (strtoupper((string) $claim->status) !== Claim::STATUS_APPROVED) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.receive.only_approved'),
                ], 422);
            }

            /*
            | Claim kecil di cabang berkas kecil hanya diterima pemegangnya.
            | Diperiksa sesudah status, supaya Finance yang menyentuh dokumen
            | yang memang belum waktunya tetap mendapat pesan yang tepat.
            */
            $penahanPettyCash = $this->pettyCashBlockingReceipt($claim);

            if ($penahanPettyCash) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahanPettyCash,
                ], 422);
            }

            /*
            | Nominalnya dibetulkan lebih dulu, selagi statusnya masih
            | Approved. Kalau revisinya ditolak, dokumennya tidak boleh
            | terlanjur tercatat diterima.
            */
            $revisi = app(AmountRevisionService::class)->apply(
                document: $claim,
                permission: 'claim.revise_amount',
                user: $user,
                requested: $validated['items'] ?? [],
                notes: $validated['revision_notes'] ?? null,
            );

            if (!$revisi['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __($revisi['message_key']),
                ], $revisi['status']);
            }

            $diterimaPada = now();

            $claim->update([
                'status' => Claim::STATUS_RECEIVED,
                'received_by' => $user->id,
                'received_at' => $diterimaPada,
                'receipt_notes' => $this->clean($validated['notes'] ?? '') ?: null,
                'scheduled_payment_date' => $this->freezePaymentDateUnlessPettyCash(
                    $claim,
                    $diterimaPada,
                ),
            ]);

            $storedPaths = $request->hasFile('attachments')
                ? $this->persistUploadedFiles(
                    $request->file('attachments'),
                    $claim,
                    ClaimAttachment::TYPE_RECEIPT,
                    null,
                )
                : [];

            DB::commit();

            $claim->refresh();

            $this->notifyReceiptStage($claim, $user, $revisi);

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.receive.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'status' => $claim->status,
                    'received_at' => $claim->received_at,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Claim] Receive error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.receive.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Menandai banyak dokumen sekaligus sebagai sudah diterima.
     */
    /**
     * Menarik kembali penerimaan berkas.
     *
     * Dokumennya kembali ke status disetujui, dan dari sana bisa dibatalkan
     * seperti biasa. Tanpa jalan mundur ini, dokumen yang terlanjur diterima
     * keliru tidak punya pintu keluar selain dicairkan -- uang keluar hanya
     * karena tidak ada tombol untuk mengurungkannya.
     *
     * Aturannya ada di ReceiptReversalService, dipakai bersama tiga modul.
     */
    public function unreceive(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        /*
        | Diperiksa di sini SELAIN di layanannya.
        |
        | Kalau hanya di layanan, yang tidak berwenang akan lebih dulu
        | menabrak validasi dan menerima "alasan wajib diisi" -- pesan yang
        | mengajaknya mengisi formulir yang tidak akan pernah ia lewati.
        */
        if (!$user || !$user->hasPermission('claim.unreceive')) {
            return response()->json([
                'success' => false,
                'message' => __('fund_request_messages.receipt_reversal.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'min:3', 'max:2000'],
        ], [], [
            'notes' => __('fund_request_messages.receipt_reversal.notes_label'),
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Claim yang sudah terikat formulir petty cash hidup tidak boleh
            | turun ke APPROVED. Diperiksa sebelum layanannya dipanggil,
            | supaya pesannya menyebut nomor formulir yang menahannya --
            | bukan sekadar "tidak bisa".
            */
            $penahanPettyCash = $this->pettyCashBlockingUnreceive($claim);

            if ($penahanPettyCash) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahanPettyCash,
                ], 422);
            }

            $hasil = app(ReceiptReversalService::class)->revert(
                document: $claim,
                approvedStatus: Claim::STATUS_APPROVED,
                receivedStatus: Claim::STATUS_RECEIVED,
                user: $user,
                permission: 'claim.unreceive',
                notes: $validated['notes'],
            );

            if (!$hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __($hasil['message_key']),
                ], $hasil['status']);
            }

            DB::commit();

            $claim->refresh();

            /*
            | Pemohon dikabari SESUDAH transaksinya tuntas.
            |
            | Tanggal pembayarannya sudah pernah dikirim ke dia lewat email;
            | sekarang tanggal itu batal. Kalau ia tidak diberi tahu, yang
            | terjadi adalah ia menunggu uang pada hari yang tidak akan
            | pernah datang.
            */
            try {
                app(ClaimNotificationService::class)->notifyReceiptReverted(
                    $claim,
                    $user,
                    $hasil['scheduled_date'],
                    $validated['notes'],
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Claim] Notify batal terima gagal', [
                    'id' => $claim->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('fund_request_messages.receipt_reversal.success'),
                'data' => [
                    'id' => $claim->id,
                    'status' => $claim->status,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Claim] Batal terima gagal', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('fund_request_messages.receipt_reversal.failed'),
            ], 500);
        }
    }

    public function bulkReceive(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.receive')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.receive.forbidden'),
            ], 403);
        }

        $validated = $request->validate($this->bulkDocumentRules());

        $hasil = $this->processBulkDocuments(
            $validated['public_ids'],
            '[Claim] Bulk receive',
            function (string $publicId) use ($user): string {
                $dokumen = DB::transaction(function () use ($publicId, $user): Claim {
                    $terlihat = $this->findVisibleClaim($publicId, $user);

                    if (!$terlihat) {
                        throw new BulkDocumentActionException('-', __('bulk_action.not_found'));
                    }

                    $terkunci = Claim::query()->lockForUpdate()->find($terlihat->id);

                    if (strtoupper((string) $terkunci->status) !== Claim::STATUS_APPROVED) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->claim_number,
                            __('claim_messages.receive.only_approved'),
                        );
                    }

                    /*
                    | Aturan yang sama berlaku pada penerimaan massal.
                    |
                    | Tanpa ini, aturan "claim kecil hanya diterima pemegang
                    | kas kecil" bisa dilewati justru lewat jalan pintas:
                    | centang semuanya, tekan sekali, dan tidak ada yang
                    | memeriksa nominalnya.
                    */
                    $penahanPettyCash = $this->pettyCashBlockingReceipt($terkunci);

                    if ($penahanPettyCash) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->claim_number,
                            $penahanPettyCash,
                        );
                    }

                    $diterimaPada = now();

                    $terkunci->update([
                        'status' => Claim::STATUS_RECEIVED,
                        'received_by' => $user->id,
                        'received_at' => $diterimaPada,
                        'scheduled_payment_date' => $this->freezePaymentDateUnlessPettyCash(
                            $terkunci,
                            $diterimaPada,
                        ),
                    ]);

                    return $terkunci;
                });

                $this->notifyReceiptStage($dokumen, $user);

                return (string) $dokumen->claim_number;
            },
        );

        return response()->json([
            'success' => $hasil['succeeded'] !== [],
            'message' => $this->bulkResultMessage($hasil),
            'data' => $hasil,
        ], 200);
    }

    /**
     * Pemberitahuan setelah dokumen ditandai diterima.
     *
     * Dua arah: pemohon diberi tahu berkasnya sudah diterima, dan giliran
     * pemegang tahap penutup dimulai di sini -- bukan lagi sejak approval
     * tuntas. Kegagalannya dicatat saja, tidak membatalkan yang sudah
     * tersimpan.
     */
    private function notifyReceiptStage(
        Claim $dokumen,
        $user,

        /*
        | Ringkasan revisi nominalnya, bila memang ada yang berubah.
        |
        | Dikirim sebagai parameter, bukan dibaca ulang dari dokumen: dari
        | dokumen hanya terbaca keadaan terakhir, sedangkan yang perlu
        | dikabarkan adalah perubahannya -- dari berapa menjadi berapa.
        */
        ?array $revisi = null,
    ): void {
        try {
            $notificationService = app(ClaimNotificationService::class);
            $mailService = app(ClaimMailService::class);

            $notificationService->notifyReceived($dokumen, $user);
            $mailService->sendReceived($dokumen, $user);

            /* Nominal yang berubah adalah kabar tersendiri, bukan titipan. */
            if ($revisi && ($revisi['changed'] ?? false)) {
                $notificationService->notifyAmountRevised(
                    $dokumen,
                    $user,
                    $revisi['old_total'],
                    $revisi['new_total'],
                );
            }

            $notificationService->notifyPaymentRequest($dokumen);
                    $mailService->sendPaymentRequest($dokumen);
        } catch (\Throwable $notifyError) {
            Log::error('[Claim] Notify received gagal', [
                'claim_id' => $dokumen->id,
                'message' => $notifyError->getMessage(),
            ]);
        }
    }

    public function bulkPay(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.pay')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.pay.forbidden'),
            ], 403);
        }

        $validated = $request->validate($this->bulkDocumentRules());

        $hasil = $this->processBulkDocuments(
            $validated['public_ids'],
            '[Claim] Bulk pay',
            function (string $publicId) use ($user): string {
                $claim = DB::transaction(function () use ($publicId, $user): Claim {
                    /*
                    | findVisibleClaim ikut menerapkan batas akses, jadi dokumen
                    | di luar wewenang user tidak bisa ikut terbawa hanya karena
                    | id-nya dikirim.
                    */
                    $claim = $this->findVisibleClaim($publicId, $user);

                    if (!$claim) {
                        throw new BulkDocumentActionException('-', __('bulk_action.not_found'));
                    }

                    $terkunci = Claim::query()->lockForUpdate()->find($claim->id);

                    if (strtoupper((string) $terkunci->status) !== Claim::STATUS_RECEIVED) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->claim_number,
                            __('claim_messages.pay.only_received'),
                        );
                    }

                    /* Claim kecil dibayar lewat formulir petty cash, juga di sini. */
                    $penahanPettyCash = $this->pettyCashBlockingPayment($terkunci);

                    if ($penahanPettyCash) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->claim_number,
                            $penahanPettyCash,
                        );
                    }

                    /*
                    | Vouchernya harus sudah terbit -- aturan yang sama dengan
                    | pay(). Dipasang di sini juga, sebab penjaga yang hanya
                    | ada di jalur satuan adalah penjaga yang bisa dilewati
                    | hanya dengan mencentang beberapa baris sekaligus.
                    */
                    $penahanVoucher = OtherPaymentDisbursementGuard::blocking(
                        'CLAIM',
                        (int) $terkunci->id,
                        'claim_messages.pay.needs_other_payment',
                    );

                    if ($penahanVoucher) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->claim_number,
                            $penahanVoucher,
                        );
                    }

                    $terkunci->update([
                        'status' => Claim::STATUS_PAID,
                        'paid_by' => $user->id,
                        'paid_at' => now(),
                    ]);

                    return $terkunci;
                });

                /*
                | Pemberitahuan dikirim setelah transaksinya selesai, dan
                | kegagalannya tidak boleh membatalkan pembayaran yang sudah
                | tercatat.
                */
                try {
                    app(ClaimNotificationService::class)->notifyPaid($claim, $user);

                    app(ClaimMailService::class)->sendPaid($claim, $user);
                } catch (\Throwable $notifyError) {
                    Log::error('[Claim] Notify bulk paid gagal', [
                        'claim_id' => $claim->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }

                return (string) $claim->claim_number;
            },
        );

        return response()->json([
            'success' => $hasil['succeeded'] !== [],
            'message' => $this->bulkResultMessage($hasil),
            'data' => $hasil,
        ], 200);
    }

    /*
    |--------------------------------------------------------------------------
    | Claim kecil yang wajib lewat kas kecil
    |--------------------------------------------------------------------------
    | Tiga penjaga, ditulis berdekatan supaya terbaca sebagai satu aturan.
    |
    | Aturannya DITURUNKAN DARI NOMINAL, bukan dari pengaturan terpisah.
    | Permission tidak punya tempat untuk menyimpan rentang nominal, dan satu
    | pun tabel pemetaan tidak dibuat untuk ini: yang menentukan adalah plafon
    | kas kecil cabang claim itu -- ada atau tidak, dan ambangnya berapa.
    |
    | Akibatnya menyeluruh dan sengaja: pada cabang yang punya kas kecil,
    | claim di bawah ambangnya TIDAK LAGI bisa diterima maupun dibayar dari
    | layar Claim oleh siapa pun -- pemegang kas kecilnya sekalipun. Claim itu
    | tidak punya meja penerimaan: Petty Cash mengambilnya langsung dari
    | APPROVED, dan ia menjadi PAID saat formulirnya dicairkan. Daftar dan
    | dashboard tidak berubah -- Finance tetap melihat seluruhnya, hanya tidak
    | mengerjakan yang kecil.
    |--------------------------------------------------------------------------
    */

    /**
     * Penahan penerimaan claim, bila claim ini wajib lewat kas kecil.
     *
     * Tidak memandang siapa pelakunya: claim kecil tidak diterima siapa pun.
     */
    private function pettyCashBlockingReceipt(Claim $claim): ?string
    {
        $kelayakan = app(PettyCashEligibilityService::class);

        if (!$kelayakan->requiresPettyCash($claim)) {
            return null;
        }

        /*
        | Tidak ada pengecualian, pemegang kas kecil sekalipun.
        |
        | Claim di bawah ambang tidak punya meja penerimaan sama sekali:
        | Petty Cash mengambilnya langsung dari APPROVED. Menyisakan
        | pengecualian untuk pemegang kas kecil berarti claim yang sama bisa
        | masuk lewat dua pintu, dan pintu yang satu lagi hanya menambah satu
        | status tanpa menambah satu catatan uang pun.
        */

        return __('claim_messages.petty_cash.receive_via_petty_cash', [
            'amount' => angka((float) $claim->total_amount, 0),
            'branch' => $this->branchLabel($claim),
            'threshold' => angka((float) $kelayakan->thresholdForBranch((int) $claim->branch), 0),
        ]);
    }

    /**
     * Penahan pembayaran claim dari layar Claim.
     *
     * Berbeda dari penerimaan: di sini tidak ada pengecualian untuk pemegang
     * kas kecil sekalipun. Pembayaran claim kecil TIDAK dikerjakan satu per
     * satu dari layar ini, melainkan sebagai akibat dari dicairkannya
     * formulir petty cash -- supaya tidak ada claim yang berpindah ke PAID
     * tanpa plafon yang terpotong.
     */
    private function pettyCashBlockingPayment(Claim $claim): ?string
    {
        if (!app(PettyCashEligibilityService::class)->requiresPettyCash($claim)) {
            return null;
        }

        return __('claim_messages.petty_cash.pay_via_petty_cash', [
            'branch' => $this->branchLabel($claim),
        ]);
    }

    /**
     * Penahan penarikan kembali penerimaan.
     *
     * Claim yang sudah masuk formulir petty cash hidup tidak boleh turun ke
     * APPROVED: formulirnya akan tetap menunjuknya dan memotong plafon atas
     * dokumen yang statusnya sudah tidak layak dibayar.
     */
    private function pettyCashBlockingUnreceive(Claim $claim): ?string
    {
        $nomor = app(PettyCashEligibilityService::class)
            ->livePettyCashNumberFor((int) $claim->id);

        if (!$nomor) {
            return null;
        }

        return __('claim_messages.petty_cash.unreceive_locked', ['number' => $nomor]);
    }

    /**
     * Tanggal pembayaran yang dibekukan saat berkas diterima.
     *
     * Claim yang wajib lewat kas kecil TIDAK mendapat tanggal.
     *
     * Jadwal pembayaran itu jadwal kasir Finance; kas kecil tidak menunggu
     * hari. Kalau tanggalnya tetap dibekukan, claim-claim ini akan muncul di
     * penyaring "jadwal pembayaran" milik Finance dan tampak terlambat
     * dibayar, padahal bukan Finance yang membayarnya.
     */
    private function freezePaymentDateUnlessPettyCash(Claim $claim, $diterimaPada)
    {
        if (app(PettyCashEligibilityService::class)->requiresPettyCash($claim)) {
            return null;
        }

        return $this->freezePaymentDate(
            'CLAIM',
            $diterimaPada,
            $claim->transaction_category_id,
        );
    }

    private function branchLabel(Claim $claim): string
    {
        $claim->loadMissing('branchData');

        return (string) ($claim->branchData?->nama_cabang ?? $claim->branch ?? '-');
    }

    /**
     * Perjalanan dinas yang menahan pembayaran Claim ini, bila ada.
     *
     * Kembaran businessTripBlockingDisbursement() pada FPU, dan sengaja
     * ditulis semirip mungkin dengannya: dua modul yang menjalankan aturan
     * yang sama sebaiknya terbaca sama, supaya yang berubah di satu sisi
     * terlihat tidak berubah di sisi lain.
     */
    private function businessTripBlockingPayment(Claim $claim): ?string
    {
        if (!$claim->business_trip_id) {
            return null;
        }

        $trip = BusinessTrip::find($claim->business_trip_id);

        if (!$trip) {
            return null;
        }

        $status = strtoupper((string) $trip->status);

        if ($status === BusinessTrip::STATUS_APPROVED) {
            return null;
        }

        return in_array(
            $status,
            [BusinessTrip::STATUS_REJECTED, BusinessTrip::STATUS_CANCELLED],
            true,
        )
            ? __('claim_messages.business_trip.trip_not_valid', [
                'number' => (string) $trip->trip_number,
            ])
            : __('claim_messages.business_trip.trip_not_approved', [
                'number' => (string) $trip->trip_number,
            ]);
    }
    public function pay(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.pay')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.pay.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],

            /*
            | Aturan berkasnya sengaja sama persis dengan bukti pengeluaran
            | supaya user tidak menghadapi dua batasan berbeda di satu modul.
            */
            'attachments' => ['nullable', 'array'],
            'attachments.*' => [
                'file',
                'mimes:' . self::ATTACHMENT_MIMES,
                'max:' . self::ATTACHMENT_MAX_KB,
            ],
        ]);

        DB::beginTransaction();

        $storedPaths = [];

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (strtoupper((string) $claim->status) !== Claim::STATUS_RECEIVED) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.pay.only_received'),
                ], 422);
            }

            /*
            | Claim kecil dibayar lewat formulir petty cash, bukan dari sini.
            | Tanpa penjaga ini, claim bisa berpindah ke PAID tanpa plafon
            | yang terpotong -- dan kas kecil akan tampak utuh padahal uangnya
            | sudah keluar.
            */
            $penahanPettyCash = $this->pettyCashBlockingPayment($claim);

            if ($penahanPettyCash) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahanPettyCash,
                ], 422);
            }

            /*
            | Perjalanannya harus masih berdiri. Diperiksa di sini, bukan hanya
            | saat Claim dibuat: yang berubah di antara keduanya justru keadaan
            | perdinnya, dan uang tidak boleh keluar untuk perjalanan yang
            | sudah tidak jadi ada.
            */
            $penahan = $this->businessTripBlockingPayment($claim);

            if ($penahan) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahan,
                ], 422);
            }

            /*
            | VOUCHERNYA HARUS SUDAH TERBIT LEBIH DULU -- aturan yang sama
            | dengan pencairan FPU, dan sengaja dipasang di sini juga.
            |
            | Claim sama-sama bisa diangkat Other Payment, jadi membiarkan pintu ini
            | terbuka berarti menyisakan persis lubang yang hendak ditutup:
            | dokumen yang sudah PAID keluar dari daftar yang layak diangkat,
            | sehingga vouchernya tidak akan pernah bisa dibuat.
            |
            | Keterangan lengkapnya di OtherPaymentDisbursementGuard.
            */
            $penahanVoucher = OtherPaymentDisbursementGuard::blocking(
                'CLAIM',
                (int) $claim->id,
                'claim_messages.pay.needs_other_payment',
            );

            if ($penahanVoucher) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahanVoucher,
                ], 422);
            }

            $claim->update([
                'status' => Claim::STATUS_PAID,
                'paid_by' => $user->id,
                'paid_at' => now(),
                'payment_notes' => $this->clean($validated['notes'] ?? '') ?: null,
            ]);

            $storedPaths = $this->storePaymentAttachments($request, $claim);

            DB::commit();

            $claim->refresh();

            try {
                app(ClaimNotificationService::class)->notifyPaid($claim, $user);

                app(ClaimMailService::class)->sendPaid($claim, $user);
            } catch (\Throwable $notifyError) {
                Log::error('[Claim] Notify paid gagal', [
                    'claim_id' => $claim->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.pay.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'status' => $claim->status,
                    'paid_at' => $claim->paid_at,

                    'payment_attachments' => $this->transformPaymentAttachments(
                        $claim->load('attachments'),
                    ),
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            /*
            | Berkas sudah terlanjur ditulis ke disk sebelum transaksi gagal.
            | Tanpa pembersihan ini, disk terisi berkas yatim tanpa baris
            | lampiran yang menunjuknya.
            */
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Claim] Pay error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.pay.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Kembalikan Claim ke pemohon untuk direvisi
    |--------------------------------------------------------------------------
    | SATU PINTU: APPROVER YANG SEDANG MEMEGANG DOKUMENNYA.
    |
    | Statusnya harus IN PROGRESS, dan penjaganya sama dengan tombol Setujui --
    | getUserCurrentApproval sekaligus menolak pemohon atas dokumennya sendiri.
    |
    | PINTU PENERIMAAN SENGAJA DITUTUP.
    |
    | Dahulu Finance pun bisa menyuruh revisi dari status RECEIVED lewat izin
    | unreceive. Itu menaruh dua wewenang berbeda di satu tombol: menarik
    | penerimaan berkas urusan Finance, sedangkan menilai isi dokumen dan
    | menyuruh memperbaikinya urusan approver. Pemegang izin unreceive belum
    | tentu pernah menilai dokumen itu, sementara dokumen yang ia kembalikan
    | berputar ulang lewat SELURUH rantai approval atas penilaian orang yang
    | tidak berdiri di dalam rantai itu.
    |
    | Jalan mundur Finance tetap utuh lewat "Batalkan Terima": dokumennya
    | kembali ke APPROVED, jadwal pembayarannya dibatalkan, isinya tidak
    | disentuh, dan tidak ada yang perlu mengulang approval.
    |
    | Yang sudah dibayarkan juga tidak lewat sini: uang penggantinya sudah di
    | tangan pemohon, dan tidak ada yang bisa direvisi lagi.
    |--------------------------------------------------------------------------
    */
    public function returnForRevision(
        string $publicId,
        Request $request,
        ClaimApprovalService $approvalService,
        ClaimMailService $mailService,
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
                    'message' => __('claim_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $status = strtoupper((string) $claim->status);

            if ($status === Claim::STATUS_IN_PROGRESS) {
                $approval = $approvalService->getUserCurrentApproval($claim, $user, true);

                if (!$approval) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => __('fund_request_messages.return_for_revision.not_active_approver'),
                    ], 403);
                }

                $hasil = $revisionService->kembalikan(
                    document: $claim,
                    user: $user,
                    reason: $validated['reason'],
                    permission: null,
                    from: FundRequestRevision::FROM_APPROVAL,
                    stepOrder: (int) $approval->step_order,
                    stepLabel: $approval->label,
                );
            } else {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.only_in_progress'),
                ], 422);
            }

            if (!$hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __($hasil['message_key'], $hasil['message_replace']),
                ], $hasil['status']);
            }

            DB::commit();

            $revisi = $hasil['revision'];

            $claim->refresh();

            try {
                app(RevisionNotifier::class)->dikembalikan($claim, $revisi);

                $mailService->sendReturnedForRevision(
                    $claim,
                    $user,
                    $validated['reason'],
                    (int) $revisi->revision_number,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Claim] Notifikasi pengembalian gagal', [
                    'claim_id' => $claim->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => $hasil['scheduled_date']
                    ? __('fund_request_messages.return_for_revision.success_with_schedule', [
                        'date' => $hasil['scheduled_date'],
                    ])
                    : __('fund_request_messages.return_for_revision.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                    'status' => $claim->status,
                    'revision_count' => (int) $claim->revision_count,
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

            Log::error('[Claim] Kembalikan untuk revisi error', [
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

    /*
    |--------------------------------------------------------------------------
    | Batalkan Claim yang sudah approved
    |--------------------------------------------------------------------------
    | Hanya status APPROVED yang boleh dibatalkan:
    |
    |  - DRAFT       : cukup dihapus, tidak perlu dibatalkan.
    |  - IN PROGRESS : approver masih bisa menolaknya lewat jalur reject.
    |  - PAID        : uang penggantinya sudah diterima pemohon, jadi tidak
    |                  bisa ditarik kembali lewat pembatalan.
    |
    | Tidak ada pemeriksaan dokumen lanjutan seperti pada FPU -- Claim selesai
    | pada dirinya sendiri.
    |--------------------------------------------------------------------------
    */
    public function cancel(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.cancel')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.cancel.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "claim.cancel" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'claim.cancel', $claim, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Claim tidak ditemukan.',
                ], 404);
            }

            /*
            | Dokumen yang sudah diterima tetapi belum dibayarkan masih boleh
            | dibatalkan -- sama seperti FPU.
            */
            /*
            | Hanya yang BELUM diterima Finance.
            |
            | Begitu berkasnya diterima, dokumennya masuk antrean pembayaran
            | dan sudah punya tanggal yang dijanjikan ke pemohon. Yang sudah
            | telanjur diterima dibatalkan lewat dua langkah: Finance menarik
            | penerimaannya dulu, baru dokumennya dibatalkan -- supaya yang
            | memegang berkasnya ikut tahu, bukan dilangkahi.
            |
            | Aturan yang sama berlaku di FPU dan Claim.
            */
            if (strtoupper((string) $claim->status) !== Claim::STATUS_APPROVED) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.cancel.only_approved'),
                ], 422);
            }

            /*
            | DOKUMEN TERATAS DULU
            |
            | Claim yang sudah masuk formulir Petty Cash tidak boleh
            | dibatalkan dari sini. Petty Cash-nya sudah menghitung nominal
            | claim ini ke dalam totalnya, dan totalnya itulah yang menahan
            | plafon serta menentukan nominal pencairannya -- membatalkan
            | claim-nya lebih dulu meninggalkan petty cash yang jumlahnya
            | tidak lagi cocok dengan isinya, dan tidak ada satu pun layar yang
            | menghitung ulang.
            |
            | Draft pun menahan: formulir petty cash yang belum diajukan sudah
            | memegang claim ini, dan selama ia ada tidak ada petty cash lain
            | yang bisa mengangkat claim yang sama.
            */
            $pettyCash = DocumentChainGuard::firstLive($claim->pettyCashHolders(), 'petty_cashes.status');

            if ($pettyCash) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => DocumentChainGuard::message(
                        __('document_chain.module.claim'),
                        __('document_chain.module.petty_cash'),
                        $pettyCash,
                        'petty_cash_number',
                    ),
                ], 422);
            }

            $claim->update([
                'status' => Claim::STATUS_CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_notes' => $this->clean($validated['notes']),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.cancel.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'status' => $claim->status,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Claim] Cancel error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.cancel.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Penolakan di meja Finance
    |--------------------------------------------------------------------------
    | Dokumen yang sudah lolos approval masih bisa ditolak -- oleh PIC Finance,
    | bukan oleh penyetuju. Berada DI LUAR approval flow: yang berwenang adalah
    | pemegang permission claim.finance_reject, dan rantai approval dokumennya
    | sudah tuntas sebelum pintu ini terbuka.
    |
    | KENAPA PERLU, padahal sudah ada Batalkan.
    |
    | Keduanya menutup dokumen, tetapi berbunyi berbeda bagi yang membacanya
    | kemudian: dokumen yang DIBATALKAN ditarik kembali oleh pihak pemohon,
    | yang DITOLAK tidak diterima oleh pihak yang memeriksanya. Memaksa Finance
    | memakai Batalkan menuliskan sejarah yang keliru di dokumen -- seolah
    | pemohonnya sendiri yang berubah pikiran.
    |
    | JENDELANYA: APPROVED dan RECEIVED.
    |
    | Seluruh rentang saat dokumennya ada di meja Finance dan uangnya belum
    | berpindah. Setelah PAID pintunya tertutup: yang sudah dibayarkan tidak
    | ditolak, melainkan ditagih kembali -- dan itu bukan pekerjaan tombol.
    |
    | RANTAI APPROVAL TIDAK DISENTUH.
    |
    | Berbeda dari reject() yang membatalkan step-step yang masih menunggu,
    | di sini tidak ada yang menunggu: approvalnya sudah selesai seluruhnya.
    | Menandai baris-baris itu "dibatalkan" akan menghapus catatan bahwa
    | approvalnya memang pernah terjadi, padahal justru itu yang menjelaskan
    | kenapa dokumen ini sempat sampai ke meja Finance.
    |--------------------------------------------------------------------------
    */
    public function financeReject(
        string $publicId,
        Request $request,
        ClaimApprovalService $approvalService,
        ClaimNotificationService $notificationService,
        ClaimMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('claim.finance_reject')) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.finance_reject.forbidden'),
            ], 403);
        }

        /*
        | Alasan WAJIB, tidak seperti penolakan approval yang boleh kosong.
        |
        | Penyetuju yang menolak berdiri di dalam alur yang pemohonnya ikuti;
        | Finance berdiri di luarnya, dan dokumen yang sudah disetujui
        | berjenjang lalu ditolak tanpa sepatah kata adalah keadaan yang tidak
        | bisa ditelusuri siapa pun.
        */
        $validated = $request->validate([
            'notes' => ['required', 'string', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $status = strtoupper(trim((string) $claim->status));

            if (!in_array($status, [Claim::STATUS_APPROVED, Claim::STATUS_RECEIVED], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.finance_reject.wrong_status'),
                ], 422);
            }

            /*
            | DOKUMEN TERATAS DULU -- aturan yang sama dengan pembatalan.
            |
            | Claim yang sudah masuk formulir Petty Cash atau sudah diangkat
            | Other Payment tidak ditolak dari sini. Dokumen atasnya sudah
            | menghitung nominal claim ini ke dalam totalnya, dan tidak ada
            | satu pun layar yang menghitung ulang bila claim-nya mati lebih
            | dulu. Draft pun menahan: ia memegang claim ini, dan selama ia
            | ada tidak ada dokumen lain yang bisa mengangkat claim yang sama.
            */
            $penahan = $this->penahanRantai($claim);

            if ($penahan !== null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahan,
                ], 422);
            }

            $approvalService->markClaimRejected(
                $claim,
                $user,
                $this->clean($validated['notes']),
            );

            DB::commit();

            $claim->refresh();

            /*
            | Kabarnya sama persis dengan penolakan approval: yang membacanya
            | pemohon, dan yang perlu ia ketahui sama -- dokumennya ditolak,
            | oleh siapa, dengan alasan apa. Dari mana penolakannya datang
            | adalah urusan dalam, bukan urusan orang yang menunggu uangnya.
            */
            try {
                $notificationService->notifyRejected($claim, $user);

                $mailService->sendRejected(
                    $claim,
                    $user,
                    $validated['notes'],
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Claim] Notify finance reject gagal', [
                    'claim_id' => $claim->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('claim_messages.finance_reject.success'),
                'data' => [
                    'id' => $claim->id,
                    'public_id' => $claim->encrypted_id,
                    'claim_number' => $claim->claim_number,
                    'status' => $claim->status,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('claim_messages.finance_reject.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Claim] Finance reject error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.finance_reject.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Kalimat penolakan bila ada dokumen atas yang masih berdiri -- null bila bebas.
     *
     * Dua rantai diperiksa berurutan karena claim bisa ditarik ke dua arah:
     * ke Petty Cash (claim kecil) atau langsung ke Other Payment (claim
     * besar). Yang pertama ditemukan yang disebut; menyebut keduanya sekaligus
     * tidak menambah tindakan apa pun bagi yang membacanya, sebab ia tetap
     * harus menutup yang satu dulu lalu mencoba lagi.
     */
    private function penahanRantai(Claim $claim): ?string
    {
        $pettyCash = DocumentChainGuard::firstLive(
            $claim->pettyCashHolders(),
            'petty_cashes.status',
        );

        if ($pettyCash) {
            return DocumentChainGuard::message(
                __('document_chain.module.claim'),
                __('document_chain.module.petty_cash'),
                $pettyCash,
                'petty_cash_number',
                'blocked_reject',
            );
        }

        $voucher = DocumentChainGuard::firstLive(
            OtherPaymentDisbursementGuard::vouchersHolding('CLAIM', (int) $claim->id),
            'other_payments.status',
        );

        if ($voucher) {
            return DocumentChainGuard::message(
                __('document_chain.module.claim'),
                __('document_chain.module.other_payment'),
                $voucher,
                'other_payment_number',
                'blocked_reject',
            );
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel Claim
    |--------------------------------------------------------------------------
    | Menerima parameter filter yang sama persis dengan index(), sehingga isi
    | file selalu sama dengan daftar yang sedang dilihat user -- termasuk
    | batasan visibility scope-nya. Tanpa filter, seluruh data yang boleh
    | dilihat user ikut terekspor.
    |
    | Judul kolom mengikuti ?lang=id|en, seperti pola export PR dan PO.
    |--------------------------------------------------------------------------
    */
    public function exportExcel(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.user_not_authenticated'),
                ], 401);
            }

            $lang = strtolower(trim((string) $request->query('lang', 'id')));

            if (!in_array($lang, ['id', 'en'], true)) {
                $lang = 'id';
            }

            app()->setLocale($lang);

            /*
            | Permission export berdiri sendiri dan tidak memakai scope. Yang
            | menentukan ISI file adalah visibility view yang sama persis dengan
            | daftar; permission ini hanya menjawab "boleh menarik data keluar
            | atau tidak", bukan "boleh melihat data siapa".
            */
            if (!$user->hasPermission('claim.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.export.forbidden'),
                ], 403);
            }

            $context = $this->resolveViewContext($user);

            /*
            | Scope NONE berarti tidak ada satu pun Claim yang terlihat olehnya,
            | sehingga export pun tidak akan ada isinya.
            */
            if ($context['scope'] === 'NONE') {
                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.export.forbidden'),
                ], 403);
            }

            $query = Claim::query()
                ->with([
                    'items.transactionCategory:id,name',
                    'branchData',
                    'departmentData',
                    'transactionCategory',

                    /* Himpunannya, supaya labelnya tidak menagih satu kueri per baris. */
                    'transactionCategories',
                    'creator',

                ]);

            $this->applyVisibilityScope(
                $query,
                $user,
                $context['scope'],
                $context['userRoleIds'],
                $context['branchIds'],
                $context['departmentIds'],
            );

            $this->applyListFilters($query, $request);

            $data = $query
                ->orderByDesc('claims.id')
                ->get();

            $fileName = __('claim_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new ClaimExport($data),
                $fileName,
            );
        } catch (\Throwable $e) {
            Log::error('[Claim] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Cetakan PDF
    |--------------------------------------------------------------------------
    | Mengikuti pola PR dan PO: frontend meminta signed URL berumur pendek,
    | lalu membuka URL itu di tab baru sehingga browser merender PDF-nya
    | sendiri tanpa menunggu unduhan selesai di sisi Axios.
    |
    | Cetakan Claim hanya berbahasa Indonesia -- dokumen internal.
    |--------------------------------------------------------------------------
    */
    public function generatePrintUrl(Request $request, string $publicId): JsonResponse
    {
        try {
            $id = (int) Crypt::decryptString($publicId);

            Claim::query()->findOrFail($id);

            /*
            | Pilihan menggabung lampiran ikut masuk tanda tangan.
            |
            | Tautannya berlaku sepuluh menit dan bisa disimpan orang.
            | Parameter di luar tanda tangan bisa diubah sesudah tautannya
            | diberikan -- dan yang diubah di sini menentukan berkas siapa
            | saja yang ikut tercetak.
            */
            /*
            | Seluruh pilihan cetak ikut ke dalam tanda tangan URL-nya.
            |
            | Semula hanya lampirannya yang ikut, sehingga pilihan gabung
            | perdin sampai ke sini lalu hilang -- layarnya mengirim, server
            | menerimanya, dan URL yang dibentuk tidak membawanya. Cetakannya
            | keluar tanpa perdin tanpa ada yang bersuara.
            */
            $pilihan = ['publicId' => $publicId];

            if ($request->boolean('with_attachments')) {
                $pilihan['with_attachments'] = 1;
            }

            if ($request->boolean('with_business_trip')) {
                $pilihan['with_business_trip'] = 1;
            }

            $relativeUrl = URL::temporarySignedRoute(
                'fund-request.claim.print-signed',
                now()->addMinutes(10),
                $pilihan,
                false,
            );

            return response()
                ->json([
                    'success' => true,
                    'url' => rtrim(config('app.url'), '/') . $relativeUrl,
                ])
                ->header('Content-Type', 'application/json; charset=UTF-8');
        } catch (DecryptException | ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.print.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[Claim] Generate print URL error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.print.url_failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function printSigned(Request $request, string $publicId)
    {
        return $this->print($request, $publicId);
    }

    public function print(Request $request, string $publicId)
    {
        try {
            $id = Crypt::decryptString($publicId);

            $claim = Claim::with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'transactionCategory:id,code,name',
                'items.transactionCategory:id,name',
                'creator:id,name',
                'submitter:id,name',
                'receiver:id,name',
                'payer:id,name',
                'approvals' => function ($query) {
                    $query->orderBy('step_order')->orderBy('id');
                },
            ])->findOrFail($id);

            /*
            | Draft dan dokumen yang masih berjalan belum boleh dicetak:
            | tanda tangan penyetujunya belum lengkap, sehingga hasil cetak
            | bisa disalahpahami sebagai dokumen sah.
            */
            $status = strtoupper(trim((string) $claim->status));

            if (
                !in_array(
                    $status,
                    [Claim::STATUS_APPROVED, Claim::STATUS_RECEIVED, Claim::STATUS_PAID],
                    true,
                )
            ) {
                return response()->json([
                    'success' => false,
                    'message' => __('claim_messages.print.not_printable'),
                ], 422);
            }

            $totalAmount = (float) (
                $claim->total_amount
                ?: $claim->items->sum(fn($item) => (float) ($item->amount ?? 0))
            );

            /*
            | Lampiran hanya diambil kalau memang diminta. Halaman cetak
            | tanpa lampiran tidak perlu membayar pembacaan berkasnya.
            */
            $attachmentPages = [];
            $attachmentOthers = [];

            if ($request->boolean('with_attachments')) {
                $claim->loadMissing('attachments');

                $terpilah = app(PrintAttachmentCollector::class)->collect(
                    $claim->attachments,
                    [
                        'REQUEST' => 'Lampiran Pengajuan',
                        'RECEIPT' => 'Lampiran Penerimaan',
                        'PAYMENT' => 'Bukti Pembayaran',
                    ],
                );

                $attachmentPages = app(PrintAttachmentCollector::class)
                    ->paginate($terpilah['images']);

                $attachmentOthers = $terpilah['others'];
            }

            /*
            | Cetakan gabungan dengan perjalanan dinasnya.
            |
            | Disisipkan di sini, setelah seluruh data tampilannya tersusun:
            | yang perlu ditambahkan hanya data perdinnya, dan susunan
            | halamannya pun sudah benar -- dokumen ini di atas, perdin
            | menyusul.
            |
            | Syaratnya ditegakkan di sini, bukan di layar. URL cetak
            | bertanda tangan membawa parameternya secara terbuka, dan
            | parameter yang hanya dijaga layar bukan dijaga sama sekali.
            */
            if ($request->boolean('with_business_trip')) {
                $penyusun = app(CombinedPrintComposer::class);

                $penahan = $penyusun->tripBlocker($claim);

                if ($penahan) {
                    return response()->json([
                        'success' => false,
                        'message' => $penahan,
                    ], 422);
                }

                $trip = $penyusun->tripFor($claim);

                $lampiranTrip = $request->boolean('with_attachments')
                    ? $penyusun->tripAttachments($trip)
                    : ['pages' => [], 'others' => []];

                $pdf = Pdf::loadView('pdf.combined', array_merge(
                    app(BusinessTripController::class)->tripViewData($trip),
                    [
                        'judul' => $claim->claim_number . ' + ' . $trip->trip_number,
                        'gayaDokumen' => 'claim-styles',
                        'badanDokumen' => 'claim-body',
                        'claim' => $claim,
                        'totalAmount' => $totalAmount,
                        'terbilang' => RupiahWords::of($totalAmount),
                        'requester' => $this->buildRequesterSigner($claim),
                        'approvers' => $this->buildApproverSigners($claim),

                        'attachmentPages' => $attachmentPages,
                        'attachmentOthers' => $attachmentOthers,

                        /* Lampiran perdinnya, dipisah dari lampiran dokumen ini. */
                        'tripAttachmentPages' => $lampiranTrip['pages'],
                        'tripAttachmentOthers' => $lampiranTrip['others'],
                    ],
                ))->setPaper('a4', 'portrait');

                return $this->pdfResponse(
                    $pdf->output(),
                    'CLAIM-' . $this->safeFileName(
                        (string) $claim->claim_number . '-' . $trip->trip_number,
                        (string) $claim->id,
                    ),
                );
            }

            $pdf = Pdf::loadView('pdf.claim', [
                'claim' => $claim,
                'totalAmount' => $totalAmount,
                'terbilang' => RupiahWords::of($totalAmount),
                'requester' => $this->buildRequesterSigner($claim),
                'approvers' => $this->buildApproverSigners($claim),

                'attachmentPages' => $attachmentPages,
                'attachmentOthers' => $attachmentOthers,
            ])->setPaper('a4', 'portrait');

            return $this->pdfResponse(
                $pdf->output(),
                'Claim-' . $this->safeFileName((string) $claim->claim_number, (string) $claim->id),
            );
        } catch (DecryptException | ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => __('claim_messages.print.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[Claim] Print error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('claim_messages.print.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Blok tanda tangan "Dibuat Oleh".
     */
    private function buildRequesterSigner(Claim $claim): object
    {
        return (object) [
            'name' => $claim->submitter?->name ?? $claim->creator?->name ?? '-',
            'signature_file' => $this->signatureFile($claim->requester_signature_path),
            'signed_at' => $claim->requester_signed_at ?? $claim->submitted_at,
        ];
    }

    /**
     * Blok tanda tangan "Disetujui Oleh".
     *
     * Hanya baris yang benar-benar APPROVED yang ikut dicetak; baris SKIPPED
     * pada mode ANY tidak pernah ditandatangani siapa pun.
     */
    private function buildApproverSigners(Claim $claim)
    {
        return $claim->approvals
            ->filter(
                fn(ClaimApproval $approval) => strtoupper(trim((string) $approval->status))
                    === ClaimApproval::STATUS_APPROVED,
            )
            ->sortBy(
                fn(ClaimApproval $approval) => sprintf(
                    '%010d-%010d',
                    (int) $approval->step_order,
                    (int) $approval->id,
                ),
            )
            ->map(fn(ClaimApproval $approval) => (object) [
                'label' => $approval->label ?: 'Penyetuju',
                'name' => $approval->approver_name_snapshot ?? '-',
                'signature_file' => $this->signatureFile($approval->signature_path),
                'signed_at' => $approval->approved_at ?? $approval->signed_at,
            ])
            ->values();
    }

    /**
     * Mengubah path tanda tangan menjadi path absolut yang bisa dibaca DomPDF.
     */
    private function signatureFile(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        return storage_path('app/public/' . ltrim($path, '/'));
    }

    private function safeFileName(string $number, string $fallback): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $number), '-');

        return $name !== '' ? $name : $fallback;
    }

    private function pdfResponse(string $output, string $fileName)
    {
        $response = response()->make($output, 200);

        $response->headers->set('Content-Type', 'application/pdf');

        /*
        | inline supaya PDF terbuka langsung di tab, bukan terunduh.
        */
        $response->headers->set(
            'Content-Disposition',
            'inline; filename="' . $fileName . '.pdf"',
        );

        return $response;
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: konteks visibilitas
    |--------------------------------------------------------------------------
    */
    private function resolveViewContext($user): array
    {
        $scope = strtoupper(
            trim((string) ($user->getPermissionScope('claim.view') ?? 'NONE')),
        );

        if (!in_array($scope, self::ALLOWED_SCOPES, true)) {
            $scope = 'NONE';
        }

        $userRoleIds = collect();

        if ($user->getAttribute('role_id')) {
            $userRoleIds->push((int) $user->getAttribute('role_id'));
        }

        $activeRoleId = $user->getActiveRoleId();

        if ($activeRoleId) {
            $userRoleIds->push((int) $activeRoleId);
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

        $assignments = $this->getActiveUserAccessAssignments($user);

        $branchIds = collect([(int) ($user->cabang_id ?? 0)])
            ->merge($assignments->pluck('branch_id')->map(fn($id) => (int) $id))
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        $departmentIds = collect([(int) ($user->departemen_id ?? 0)])
            ->merge($assignments->pluck('department_id')->map(fn($id) => (int) $id))
            ->filter(fn($id) => $id > 0)
            ->unique()
            ->values();

        return [
            'scope' => $scope,
            'userRoleIds' => $userRoleIds,
            'branchIds' => $branchIds,
            'departmentIds' => $departmentIds,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: pembatasan data yang boleh dilihat
    |--------------------------------------------------------------------------
    | Approver selalu bisa melihat dokumen yang masuk ke flow-nya, meskipun di
    | luar cabang atau department-nya.
    |--------------------------------------------------------------------------
    */
    private function applyVisibilityScope(
        $query,
        $user,
        string $scope,
        $userRoleIds,
        $branchIds,
        $departmentIds,
    ): void {
        if ($scope === 'ALL') {
            return;
        }

        $query->where(function ($visibilityQuery) use (
            $scope,
            $user,
            $userRoleIds,
            $branchIds,
            $departmentIds,
        ) {
            $visibilityQuery->where(function ($scopeQuery) use (
                $scope,
                $user,
                $branchIds,
                $departmentIds,
            ) {
                if ($scope === 'OWN_DATA') {
                    $user->id
                        ? $scopeQuery->where('claims.created_by', $user->id)
                        : $scopeQuery->whereRaw('1 = 0');

                    return;
                }

                if ($scope === 'OWN_DEPARTMENT') {
                    $departmentIds->isEmpty()
                        ? $scopeQuery->whereRaw('1 = 0')
                        : $scopeQuery->whereIn('claims.department_id', $departmentIds->all());

                    return;
                }

                /*
                | OWN_CABANG = cabang sendiri DAN department sendiri.
                |
                | Urutan keluasannya, dari paling luas:
                |
                |   ALL            seluruh data
                |   OWN_DEPARTMENT department sendiri, seluruh cabang
                |   OWN_CABANG     cabang sendiri, department sendiri
                |   OWN_DATA       dokumen buatan sendiri
                |
                | Tanpa saringan department, OWN_CABANG memperlihatkan seluruh
                | department di cabang itu -- lebih luas daripada
                | OWN_DEPARTMENT yang mestinya berada di atasnya, sehingga
                | urutannya terbalik.
                |
                | Department yang dipakai adalah seluruh department yang
                | benar-benar dipegang akun ini, termasuk dari akses tambahan,
                | bukan hanya department bawaannya.
                */
                if ($scope === 'OWN_CABANG') {
                    if ($branchIds->isEmpty() || $departmentIds->isEmpty()) {
                        $scopeQuery->whereRaw('1 = 0');

                        return;
                    }

                    $scopeQuery
                        ->whereIn(
                            'claims.branch',
                            $branchIds->map(fn($id) => (string) $id)->all(),
                        )
                        ->whereIn('claims.department_id', $departmentIds->all());

                    return;
                }

                // NONE atau scope tidak dikenal.
                $scopeQuery->whereRaw('1 = 0');
            });

            /*
            | DOKUMEN BUATAN SENDIRI SELALU TERLIHAT.
            |
            | Cakupan membatasi data ORANG LAIN yang boleh dilihat. Ia tidak
            | pernah dimaksudkan menyembunyikan dokumen yang dibuat akunnya
            | sendiri -- dan dulu ia melakukannya: pemohon bercakupan
            | OWN_CABANG yang membuat dokumen untuk cabang lain kehilangan
            | dokumennya sendiri dari daftar begitu disimpan, tanpa cara
            | menemukannya kembali.
            |
            | NONE sengaja tidak ikut: cakupan itu pernyataan "tidak ada
            | akses" yang ditulis dengan sadar di Role Permission.
            |
            | Lihat AppSupportPettyCashVisibility::applyScopeOnly(), yang
            | menjawab hal yang sama untuk Petty Cash dan Top Up.
            */
            if ($scope !== 'NONE' && $user->id) {
                $visibilityQuery->orWhere('claims.created_by', $user->id);
            }

            $visibilityQuery->orWhereHas(
                'approvals',
                function ($approvalQuery) use ($user, $userRoleIds) {
                    $this->applyApproverMatch($approvalQuery, $user, $userRoleIds);
                },
            );
        });
    }

    /**
     * Menyaring baris approval yang ditujukan ke user login atau salah satu role-nya.
     */
    private function applyApproverMatch($approvalQuery, $user, $userRoleIds): void
    {
        $approvalQuery->where(function ($approverQuery) use ($user, $userRoleIds) {
            $approverQuery->where(function ($userQuery) use ($user) {
                $userQuery
                    ->where(
                        'claim_approvals.approver_type',
                        ClaimApproval::APPROVER_TYPE_USER,
                    )
                    ->where('claim_approvals.approver_id', $user->id);
            });

            if ($userRoleIds->isNotEmpty()) {
                $approverQuery->orWhere(function ($roleQuery) use ($userRoleIds) {
                    $roleQuery
                        ->where(
                            'claim_approvals.approver_type',
                            ClaimApproval::APPROVER_TYPE_ROLE,
                        )
                        ->whereIn('claim_approvals.approver_id', $userRoleIds->all());
                });
            }
        });
    }

    private function applyListFilters($query, Request $request): void
    {
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));

            if ($search !== '') {
                $searchLike = "%{$search}%";

                $query->where(function ($q) use ($searchLike) {
                    $q->where('claims.claim_number', 'ILIKE', $searchLike)
                        ->orWhere('claims.subject', 'ILIKE', $searchLike)
                        ->orWhere('claims.notes', 'ILIKE', $searchLike)
                        ->orWhereHas('departmentData', function ($deptQuery) use ($searchLike) {
                            $deptQuery->where('kode', 'ILIKE', $searchLike)
                                ->orWhere('nama', 'ILIKE', $searchLike);
                        })
                        ->orWhereExists(function ($branchQuery) use ($searchLike) {
                            $branchQuery->select(DB::raw(1))
                                ->from('cabang')
                                ->whereRaw('CAST(cabang.id AS VARCHAR) = claims.branch')
                                ->where(function ($sub) use ($searchLike) {
                                    $sub->where('cabang.nama_cabang', 'ILIKE', $searchLike)
                                        ->orWhere('cabang.inisial_cabang', 'ILIKE', $searchLike);
                                });
                        });
                });
            }
        }

        if ($request->filled('start_date')) {
            $query->whereDate('claims.date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('claims.date', '<=', $request->input('end_date'));
        }

        /*
        | Saringan tanggal pembayaran, khusus pemegang wewenang membayar.
        |
        | Penjagaannya di sini, bukan hanya dengan menyembunyikan kotaknya di
        | layar -- parameter tetap bisa dikirim sendiri oleh siapa pun. Yang
        | tidak berwenang tidak boleh memakai tanggal jadwal sebagai jalan
        | menyaring dokumen yang tidak menjadi urusannya.
        */
        if (
            $request->filled('scheduled_payment_date')
            && $request->user()?->hasPermission('claim.pay')
        ) {
            $query->whereDate(
                'claims.scheduled_payment_date',
                '=',
                $request->input('scheduled_payment_date'),
            );
        }

        if ($request->filled('status')) {
            $status = strtoupper(trim((string) $request->input('status')));

            if ($status !== '' && !in_array($status, ['ALL', 'SEMUA'], true)) {
                $query->where('claims.status', $status);
            }
        }

        if ($request->filled('department_id')) {
            $query->where('claims.department_id', (int) $request->input('department_id'));
        }

        if ($request->filled('branch')) {
            $query->where('claims.branch', (string) $request->input('branch'));
        }

        $this->applyPendingActionFilter($query, $request);
    }

    /*
    |--------------------------------------------------------------------------
    | Filter "butuh aksi"
    |--------------------------------------------------------------------------
    | Menyaring dokumen yang masih menunggu tindakan Finance. Definisinya
    | disamakan dengan penanda pada daftar supaya jumlah baris hasil filter
    | selalu cocok dengan jumlah baris bertanda.
    |
    | Tidak dijaga permission di sini: penyaringnya hanya mempersempit baris
    | yang memang sudah boleh dilihat user, bukan membuka data baru. Yang
    | dijaga permission adalah kemunculan pilihannya di layar.
    |--------------------------------------------------------------------------
    */
    private function applyPendingActionFilter($query, Request $request): void
    {
        if (!$request->filled('pending_action')) {
            return;
        }

        $action = strtoupper(trim((string) $request->input('pending_action')));

        if ($action === 'NOT_PAID') {
            $query->where('claims.status', Claim::STATUS_RECEIVED);
        }

        /*
        | "Belum diterima" selama ini ditawarkan layar tapi tidak pernah
        | dikerjakan di sini: nilainya sampai, lalu diabaikan, dan yang
        | menyalakannya melihat daftar yang sama persis seperti sebelumnya.
        |
        | Claim kecil TIDAK dihitung belum diterima. Ia memang tidak akan
        | pernah diterima siapa pun -- jalurnya Petty Cash. Memasukkannya
        | membuat saringan ini memperlihatkan pekerjaan yang tak akan
        | berkurang berapa lama pun ditunggu.
        */
        if ($action === 'NOT_RECEIVED') {
            $query->where('claims.status', Claim::STATUS_APPROVED);

            $plafonAktif = PettyCashCeiling::query()
                ->where('is_active', true)
                ->get(['branch_id', 'claim_threshold']);

            foreach ($plafonAktif as $plafon) {
                $query->whereNot(function ($dalam) use ($plafon): void {
                    $dalam
                        ->where('claims.branch', (string) $plafon->branch_id)
                        ->where(
                            'claims.total_amount',
                            '<=',
                            (float) $plafon->claim_threshold,
                        );
                });
            }
        }
    }

    /**
     * Mengambil dokumen sekaligus memastikan user memang boleh melihatnya.
     */
    private function findVisibleClaim(string $publicId, $user): ?Claim
    {
        $id = Crypt::decryptString($publicId);

        $context = $this->resolveViewContext($user);

        $query = Claim::query()->whereKey($id);

        $this->applyVisibilityScope(
            $query,
            $user,
            $context['scope'],
            $context['userRoleIds'],
            $context['branchIds'],
            $context['departmentIds'],
        );

        return $query->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: akses cabang + department
    |--------------------------------------------------------------------------
    */
    private function assertUserAccessAssignment(
        $user,
        int|string|null $branchId,
        int|string|null $departmentId,
    ): void {
        $branchId = (int) $branchId;
        $departmentId = (int) $departmentId;

        if ($branchId <= 0 || $departmentId <= 0) {
            throw ValidationException::withMessages([
                'access_assignment' => [
                    __('claim_messages.access_assignment.branch_department_required'),
                ],
            ]);
        }

        $hasAnyAssignment = DB::table('user_access_assignments')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        /*
        | User lama yang belum punya assignment sama sekali tetap dilayani lewat
        | master user, supaya modul baru tidak memblokir mereka.
        */
        if (!$hasAnyAssignment) {
            if (
                (int) ($user->cabang_id ?? 0) === $branchId
                && (int) ($user->departemen_id ?? 0) === $departmentId
            ) {
                return;
            }

            throw ValidationException::withMessages([
                'access_assignment' => [
                    __('claim_messages.access_assignment.no_access_branch_department'),
                ],
            ]);
        }

        $hasSelectedAssignment = DB::table('user_access_assignments')
            ->where('user_id', $user->id)
            ->where('branch_id', $branchId)
            ->where('department_id', $departmentId)
            ->where('is_active', true)
            ->exists();

        if (!$hasSelectedAssignment) {
            throw ValidationException::withMessages([
                'access_assignment' => [
                    __('claim_messages.access_assignment.no_access_create'),
                ],
            ]);
        }
    }

    private function getActiveUserAccessAssignments($user)
    {
        if (!$user) {
            return collect();
        }

        $assignments = DB::table('user_access_assignments')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->select(['branch_id', 'department_id'])
            ->get()
            ->map(fn($item) => [
                'branch_id' => (int) $item->branch_id,
                'department_id' => (int) $item->department_id,
            ])
            ->filter(fn($item) => $item['branch_id'] > 0 && $item['department_id'] > 0)
            ->unique(fn($item) => $item['branch_id'] . '-' . $item['department_id'])
            ->values();

        /*
        | Cabang dan department bawaan akun SELALU ikut, bukan hanya ketika
        | daftarnya kosong. Lihat App\Support\UserHomeAccess -- syarat
        | "kosong" yang lama membuat satu akses tambahan menghapus cabang
        | asal pemohon dari pilihan.
        */
        return collect(UserHomeAccess::gabungkan($user, $assignments));
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: item
    |--------------------------------------------------------------------------
    | Item dikirim sebagai JSON string karena form memakai multipart agar bisa
    | membawa lampiran sekaligus.
    |--------------------------------------------------------------------------
    */
    /**
     * Layanan himpunan keterangan transaksi, berkelompok kalimat Claim.
     *
     * Kelompok kalimatnya dioper, bukan dibiarkan memakai bawaannya: kalimat
     * penolakan yang menyebut FPU akan menyuruh yang ditolak mencari isiannya
     * di layar yang tidak sedang ia buka.
     */
    /**
     * Menyimpan himpunan keterangan transaksinya, berikut penentunya.
     *
     * Penentunya dipastikan selalu anggota himpunannya: penentu yang berada di
     * luar himpunan akan memilih jadwal pembayaran yang tidak ada kaitannya
     * dengan isi dokumennya.
     *
     * @param  int[]  $categoryIds  hasil normalize(), sudah terurut masternya
     */
    private function simpanHimpunanKategori(Claim $claim, array $categoryIds): void
    {
        $layanan = $this->layananHimpunanKategori();

        $layanan->sync($claim, $categoryIds);

        $penentu = $layanan->primary($categoryIds);

        if ($penentu !== null && (int) $claim->transaction_category_id !== $penentu) {
            $claim->forceFill(['transaction_category_id' => $penentu])->save();
        }
    }

    private function layananHimpunanKategori(): TransactionCategorySetService
    {
        return app(TransactionCategorySetService::class)
            ->usingMessages('claim_messages.transaction_category_set');
    }

    private function decodeItems(mixed $rawItems): array
    {
        $items = json_decode((string) $rawItems, true);

        if (!is_array($items) || count($items) === 0) {
            throw ValidationException::withMessages([
                'items' => [__('claim_messages.items.required')],
            ]);
        }

        $normalized = [];

        foreach ($items as $index => $item) {
            $description = $this->clean($item['description'] ?? '');

            if ($description === '') {
                throw ValidationException::withMessages([
                    'items' => [
                        __('claim_messages.items.description_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            $amount = (float) ($item['amount'] ?? 0);

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'items' => [
                        __('claim_messages.items.amount_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            $date = trim((string) ($item['date'] ?? ''));

            if ($date === '') {
                throw ValidationException::withMessages([
                    'items' => [
                        __('claim_messages.items.date_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            /*
            | Id baris lama dibawa formulir supaya barisnya bisa diperbarui di
            | tempat, bukan dihapus lalu dibuat ulang. Baris baru mengirim null.
            */
            $id = (int) ($item['id'] ?? 0);

            $normalized[] = [
                'id' => $id > 0 ? $id : null,
                'date' => $date !== '' ? $date : null,
                'description' => $description,
                'amount' => round($amount, 2),

                /*
                | Keterangan transaksi barisnya, dibawa apa adanya. Yang
                | memeriksa keanggotaannya pada himpunan header adalah
                | TransactionCategorySetService.
                */
                'transaction_category_id' => $item['transaction_category_id'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * Menyelaraskan baris rincian dengan isi formulir.
     *
     * Baris lama diperbarui di tempat sehingga id-nya -- yang dipakai baris
     * lampiran dan nama folder di server -- tetap sama. Baris yang hilang dari
     * formulir dihapus beserta lampiran dan berkas fisiknya.
     *
     * @param  array<int, array{id:int|null, date:?string, description:string, amount:float}>  $items
     * @return array<int, int>  nomor urut baris pada formulir -> id baris
     */
    private function syncItems(Claim $claim, array $items): array
    {
        $existingIds = ClaimItem::query()
            ->where('claim_id', $claim->id)
            ->pluck('id')
            ->all();

        $itemIdsByIndex = [];
        $keptIds = [];

        foreach ($items as $index => $item) {
            $id = $item['id'];

            /*
            | Id yang tidak dikenal diperlakukan sebagai baris baru, bukan
            | ditolak: kiriman formulir tidak boleh bisa menyentuh baris milik
            | dokumen lain hanya dengan menebak angka.
            */
            $row = $id !== null && in_array($id, $existingIds, true)
                ? ClaimItem::query()->find($id)
                : null;

            if ($row) {
                $row->update([
                    'date' => $item['date'],
                    'description' => $item['description'],
                    'amount' => $item['amount'],
                    'transaction_category_id' => $item['transaction_category_id'] ?? null,
                ]);
            } else {
                $row = ClaimItem::create([
                    'claim_id' => $claim->id,
                    'date' => $item['date'],
                    'description' => $item['description'],
                    'amount' => $item['amount'],
                    'transaction_category_id' => $item['transaction_category_id'] ?? null,
                ]);
            }

            $itemIdsByIndex[(int) $index] = (int) $row->id;
            $keptIds[] = (int) $row->id;
        }

        $removedIds = array_values(array_diff($existingIds, $keptIds));

        if ($removedIds !== []) {
            $this->purgeItemAttachments($claim, $removedIds);

            ClaimItem::query()->whereIn('id', $removedIds)->delete();
        }

        return $itemIdsByIndex;
    }

    /**
     * Membuang lampiran dan berkas fisik milik baris yang dihapus.
     *
     * Baris lampirannya dihapus di sini, tidak diserahkan pada cascade foreign
     * key: ClaimItem memakai soft delete, sehingga barisnya sebenarnya
     * masih ada di tabel dan cascade tidak pernah terpicu. Berkas di disk juga
     * tidak ikut terhapus sendiri.
     *
     * @param  array<int, int>  $itemIds
     */
    private function purgeItemAttachments(Claim $claim, array $itemIds): void
    {
        $attachments = ClaimAttachment::query()
            ->whereIn('claim_item_id', $itemIds)
            ->get();

        foreach ($attachments as $attachment) {
            if ($attachment->filepath && Storage::disk('public')->exists($attachment->filepath)) {
                Storage::disk('public')->delete($attachment->filepath);
            }

            $attachment->delete();
        }

        foreach ($itemIds as $itemId) {
            $folder = "syopv4/uploads/claims/attachments/{$claim->id}/{$itemId}";

            if (Storage::disk('public')->exists($folder)) {
                Storage::disk('public')->deleteDirectory($folder);
            }
        }
    }

    /**
     * Menulis berkas unggahan ke disk beserta baris lampirannya.
     *
     * Berkas milik baris rincian masuk ke folder bernomor baris itu, sehingga
     * struktur di server mengikuti struktur dokumennya:
     *
     *   attachments/{claim_id}/{claim_item_id}/
     *
     * Bukti pembayaran tidak punya baris induk dan tetap di folder dokumen.
     *
     * @param  array<int, \Illuminate\Http\UploadedFile|null>  $files
     */
    private function persistUploadedFiles(
        array $files,
        Claim $claim,
        string $attachmentType,
        ?int $itemId,
    ): array {
        $storedPaths = [];

        $subfolder = $attachmentType === ClaimAttachment::TYPE_PAYMENT
            ? 'payments'
            : 'attachments';

        $folder = "syopv4/uploads/claims/{$subfolder}/{$claim->id}";

        if ($itemId !== null) {
            $folder .= '/' . $itemId;
        }

        Storage::disk('public')->makeDirectory($folder);

        $fullFolderPath = storage_path('app/public/' . $folder);

        if (File::exists($fullFolderPath)) {
            @chmod($fullFolderPath, 0777);
        }

        foreach ($files as $file) {
            /*
            | DULU DILEWATI DIAM-DIAM.
            |
            | Berkas yang tidak utuh cukup di-continue, sehingga dokumennya
            | tersimpan lengkap sementara buktinya tidak ada -- dan tidak
            | satu kalimat pun menyebutkannya. Sekarang penyimpanannya
            | dibatalkan: dokumen pengeluaran tanpa bukti lebih buruk
            | daripada dokumen yang gagal disimpan.
            */
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                throw ValidationException::withMessages([
                    'line_attachments' => [
                        __('upload.not_received', [
                            'file' => $file instanceof UploadedFile
                                ? ($file->getClientOriginalName() ?: $file->getFilename())
                                : '-',
                        ]),
                    ],
                ]);
            }

            $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
            $extension = strtolower($file->getClientOriginalExtension());

            $safeOriginalName = Str::slug($originalName) ?: 'file';

            $filename = str_replace('/', '-', (string) $claim->claim_number)
                . '_' . now()->format('YmdHis')
                . '_' . uniqid()
                . '_' . $safeOriginalName
                . '.' . $extension;

            $path = $file->storeAs($folder, $filename, 'public');

            $storedPaths[] = $path;

            $fullFilePath = storage_path('app/public/' . $path);

            if (File::exists($fullFilePath)) {
                @chmod($fullFilePath, 0777);
            }

            ClaimAttachment::create([
                'claim_id' => $claim->id,
                'claim_item_id' => $itemId,
                'attachment_type' => $attachmentType,
                'filename' => $filename,
                'original_filename' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
                'filepath' => $path,
            ]);
        }

        return $storedPaths;
    }

    /**
     * Menyimpan lampiran per baris rincian.
     *
     * Frontend mengirim berkas dengan kunci nomor urut baris pada formulir,
     * bukan id -- baris baru belum punya id saat berkasnya dipilih. Pemetaan
     * nomor urut ke id dilakukan di sini, setelah barisnya tersimpan.
     *
     * @param  array<int, int>  $itemIdsByIndex
     */
    private function storeLineAttachments(
        Request $request,
        Claim $claim,
        array $itemIdsByIndex,
    ): array {
        $grouped = $request->file('line_attachments');

        if (!is_array($grouped)) {
            return [];
        }

        $storedPaths = [];

        foreach ($grouped as $index => $files) {
            $itemId = $itemIdsByIndex[(int) $index] ?? null;

            /*
            | Lampiran yang menunjuk baris yang tidak ada pada rincian.
            | Dulu dibuang diam-diam, jadi berkasnya lenyap tanpa jejak --
            | padahal ini pertanda kiriman dan layar sudah tidak sejalan,
            | yang justru harus diketahui, bukan ditutupi.
            */
            if ($itemId === null) {
                throw ValidationException::withMessages([
                    "line_attachments.{$index}" => [
                        __('upload.orphan_row', ['row' => (int) $index + 1]),
                    ],
                ]);
            }

            if (!is_array($files)) {
                continue;
            }

            $storedPaths = array_merge(
                $storedPaths,
                $this->persistUploadedFiles(
                    $files,
                    $claim,
                    ClaimAttachment::TYPE_REQUEST,
                    $itemId,
                ),
            );
        }

        return $storedPaths;
    }

    /**
     * Memastikan setiap baris rincian punya minimal satu bukti.
     *
     * Dihitung dari gabungan berkas yang baru diunggah dan lampiran lama yang
     * tidak dihapus, supaya menyunting draft tanpa menyentuh lampiran tidak
     * memaksa user mengunggah ulang.
     *
     * @param  array<int, int>  $itemIdsByIndex  nomor urut baris -> id baris
     * @param  array<int, int>  $deletedIds
     *
     * @throws ValidationException
     */
    /**
     * Keterangan transaksinya menuntut dokumen perjalanan dinas.
     *
     * Ditentukan master, bukan dari nama kategorinya. Nama bisa disunting
     * orang; penandanya tidak ikut berubah karenanya.
     */
    private function isBusinessTripCategory(Request $request): bool
    {
        return (bool) DB::table('fund_request_transaction_categories')
            ->where('id', (int) $request->input('transaction_category_id'))
            ->value('requires_business_trip');
    }

    /**
     * Perdin yang ditunjuk Claim ini, sesudah diperiksa kelayakannya.
     *
     * Kelayakannya dibaca dari eligibleQuery -- sumber yang sama yang
     * dipakai menyusun pilihan di layar. Di sanalah tertulis bahwa satu
     * perdin hanya boleh dipegang satu dokumen yang masih hidup, FPU
     * maupun Claim; menulis ulang syaratnya di sini berarti dua tempat
     * menjawab pertanyaan yang sama.
     *
     * @param  int|null  $claimId  Claim yang sedang disunting sendiri.
     */
    private function resolveBusinessTripId(
        Request $request,
        $user,
        ?int $claimId = null,
    ): ?int {
        if (!$this->isBusinessTripCategory($request)) {
            return null;
        }

        $tripId = $request->filled('business_trip_id')
            ? (int) $request->input('business_trip_id')
            : 0;

        if ($tripId <= 0) {
            throw ValidationException::withMessages([
                'business_trip_id' => [
                    __('claim_messages.business_trip.required'),
                ],
            ]);
        }

        $layak = app(BusinessTripController::class)
            ->eligibleQuery((int) $user->id, null, $claimId)
            ->whereKey($tripId)
            ->exists();

        if (!$layak) {
            throw ValidationException::withMessages([
                'business_trip_id' => [
                    __('claim_messages.business_trip.not_eligible'),
                ],
            ]);
        }

        return $tripId;
    }

    /**
     * Tanggal baris rincian harus berada di dalam periode perjalanannya.
     *
     * Hanya berlaku bila Claim-nya bertaut ke perdin. Claim biasa tidak
     * dibatasi sama sekali -- pengeluarannya tidak terikat periode apa pun.
     *
     * Ditegakkan di sini juga, bukan hanya di kalender: batas yang hanya
     * ada di layar bukan batas.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function assertItemDatesWithinTrip(array $items, ?int $businessTripId): void
    {
        if (!$businessTripId) {
            return;
        }

        $trip = BusinessTrip::find($businessTripId);

        if (!$trip || !$trip->depart_date || !$trip->return_date) {
            return;
        }

        $mulai = $trip->depart_date->toDateString();
        $akhir = $trip->return_date->toDateString();

        foreach ($items as $index => $item) {
            $tanggal = trim((string) ($item['date'] ?? ''));

            if ($tanggal === '') {
                continue;
            }

            if ($tanggal < $mulai || $tanggal > $akhir) {
                throw ValidationException::withMessages([
                    'items' => [
                        __('claim_messages.business_trip.item_date_outside_trip', [
                            'row' => (int) $index + 1,
                            'number' => $trip->trip_number,
                            'from' => $trip->depart_date->format('d/m/Y'),
                            'to' => $trip->return_date->format('d/m/Y'),
                        ]),
                    ],
                ]);
            }
        }
    }

    private function assertEveryLineHasAttachment(
        Request $request,
        array $itemIdsByIndex,
        array $deletedIds,
    ): void {
        $grouped = $request->file('line_attachments');
        $grouped = is_array($grouped) ? $grouped : [];

        $errors = [];

        foreach ($itemIdsByIndex as $index => $itemId) {
            $uploaded = collect($grouped[$index] ?? [])
                ->filter(fn($file) => $file && $file->isValid())
                ->count();

            $kept = ClaimAttachment::query()
                ->where('claim_item_id', $itemId)
                ->where('attachment_type', ClaimAttachment::TYPE_REQUEST)
                ->when(
                    $deletedIds !== [],
                    fn($query) => $query->whereNotIn('id', $deletedIds),
                )
                ->count();

            if ($uploaded + $kept < 1) {
                $errors["line_attachments.{$index}"] = [
                    __('claim_messages.items.attachment_required', [
                        'row' => (int) $index + 1,
                    ]),
                ];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Id lampiran yang diminta dihapus, sudah dibersihkan.
     *
     * @return array<int, int>
     */
    private function requestedDeletedAttachmentIds(Request $request): array
    {
        $raw = $request->input('deleted_attachment_ids');

        if (blank($raw)) {
            return [];
        }

        $ids = json_decode((string) $raw, true);

        if (!is_array($ids)) {
            return [];
        }

        return collect($ids)
            ->map(fn($id) => (int) $id)
            ->filter(fn(int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function deleteRequestedAttachments(Request $request, Claim $claim): void
    {
        $raw = $request->input('deleted_attachment_ids');

        if (blank($raw)) {
            return;
        }

        $ids = json_decode((string) $raw, true);

        if (!is_array($ids)) {
            return;
        }

        $ids = collect($ids)
            ->map(fn($id) => (int) $id)
            ->filter(fn(int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        /*
        | Dibatasi pada lampiran pengajuan. Bukti transfer milik Finance tidak
        | boleh ikut terhapus lewat form sunting pemohon.
        */
        $attachments = ClaimAttachment::query()
            ->where('claim_id', $claim->id)
            ->where('attachment_type', ClaimAttachment::TYPE_REQUEST)
            ->whereIn('id', $ids->all())
            ->get();

        foreach ($attachments as $attachment) {
            if ($attachment->filepath && Storage::disk('public')->exists($attachment->filepath)) {
                Storage::disk('public')->delete($attachment->filepath);
            }

            $attachment->delete();
        }
    }

    private function cleanupStoredFiles(array $storedPaths): void
    {
        foreach ($storedPaths as $path) {
            if ($path && Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: transform response
    |--------------------------------------------------------------------------
    */
    private function transformDetail(
        Claim $claim,
        ?ClaimApproval $currentApproval = null,
    ): array {
        return [
            'id' => $claim->id,
            'public_id' => $claim->encrypted_id,
            'claim_number' => $claim->claim_number,
            'date' => optional($claim->date)->toDateString(),
            'subject' => $claim->subject,

            'transaction_category_id' => $claim->transaction_category_id,

            /*
            | Perjalanan dinas yang ditagihkan Claim ini, bila ada.
            |
            | Nomornya ikut supaya layar tidak perlu menebaknya dari id --
            | pada rincian dan daftar tidak ada daftar perdin apa pun untuk
            | mencocokkannya.
            */
            'business_trip_id' => $claim->business_trip_id,
            'business_trip_number' => $claim->businessTrip?->trip_number,
            'transaction_category' => $claim->transactionCategory?->name,

            /*
            | Himpunannya berikut nama -- modal detail menampilkan nama, bukan
            | id. Dikirim walau berisi satu: yang membacanya tidak perlu tahu
            | kapan himpunan itu lebih panjang.
            */
            'transaction_categories' => $claim->transactionCategories()
                ->orderBy('sort_order')
                ->orderBy('fund_request_transaction_categories.id')
                ->get(['fund_request_transaction_categories.id', 'name'])
                ->map(fn ($satu): array => [
                    'id' => (int) $satu->id,
                    'name' => (string) $satu->name,
                ])
                ->values()
                ->all(),

            'branch' => $claim->branchData?->nama_cabang ?? '-',
            'branch_id' => $claim->branch,

            'department' => $claim->departmentData?->kode ?? '-',
            'department_name' => $claim->departmentData?->nama ?? '-',
            'department_id' => $claim->department_id,

            'total_amount' => (float) $claim->total_amount,

            /*
            | Total yang diajukan pemohon sebelum revisi Finance. Null
            | berarti angkanya apa adanya -- bukan nol, dan bukan salinan.
            */
            'original_total_amount' => $claim->original_total_amount !== null
                ? (float) $claim->original_total_amount
                : null,
            'amount_revision_notes' => $claim->amount_revision_notes,
            'notes' => $claim->notes,
            'status' => $claim->status,

            'can_approve' => $currentApproval !== null,
            'approval_id' => $currentApproval?->id,
            'approval_step_order' => $currentApproval
                ? (int) $currentApproval->step_order
                : null,
            'approval_label' => $currentApproval?->label,

            /*
            | Riwayat revisinya, terbaru lebih dulu; revision_open hanya
            | terisi selama dokumennya masih di tangan pemohon. Dipisahkan
            | supaya layarnya tidak perlu menebak mana di antara riwayatnya
            | yang masih berlaku.
            */
            'revision_count' => (int) ($claim->revision_count ?? 0),
            'revisions' => app(DocumentRevisionService::class)->riwayat($claim),
            'revision_open' => ($terbuka = $claim->openRevision())
                ? app(DocumentRevisionService::class)->sajikan($terbuka)
                : null,

            'created_at' => $claim->created_at,
            'created_by' => $claim->created_by,
            'created_by_name' => $claim->creator?->name,

            'submitted_at' => $claim->submitted_at,
            'submitted_by_name' => $claim->submitter?->name,
            'requester_signature_path' => $claim->requester_signature_path,

            'final_approved_at' => $claim->final_approved_at,
            'final_approved_by_name' => $claim->finalApprover?->name,

            'rejected_at' => $claim->rejected_at,
            'rejected_by_name' => $claim->rejecter?->name,
            'rejection_notes' => $claim->rejection_notes,

            'cancelled_at' => $claim->cancelled_at,
            'cancelled_by_name' => $claim->canceller?->name,
            'cancellation_notes' => $claim->cancellation_notes,

            'received_at' => $claim->received_at,
            'scheduled_payment_date' => $claim->scheduled_payment_date,
            'payment_timing' => $this->paymentTiming(
                $claim->scheduled_payment_date,
                $claim->paid_at,
            ),
            'received_by_name' => $claim->receiver?->name,
            'receipt_notes' => $claim->receipt_notes,

            'paid_at' => $claim->paid_at,
            'paid_by_name' => $claim->payer?->name,
            'payment_notes' => $claim->payment_notes,

            'items' => $this->transformItems($claim),
            'attachments' => $this->transformAttachments($claim),

            /*
            | Bukti transfer dari Finance. Dipisah dari 'attachments' supaya
            | form sunting pemohon tidak menganggapnya berkas miliknya.
            */
            'payment_attachments' => $this->transformPaymentAttachments($claim),

            'approvals' => $claim->approvals
                ->map(fn(ClaimApproval $approval): array => [
                    'id' => $approval->id,
                    'step_order' => (int) $approval->step_order,
                    'label' => $approval->label,
                    'approver_type' => $approval->approver_type,
                    'approver_id' => $approval->approver_id,
                    'approver_name' => $approval->approver_name_snapshot,
                    'approval_mode' => $approval->approval_mode,
                    'status' => $approval->status,
                    'signature_path' => $approval->signature_path,
                    'approved_at' => $approval->approved_at,
                    'rejected_at' => $approval->rejected_at,
                    'notes' => $approval->notes,
                ])
                ->values(),
        ];
    }

    private function transformItems(Claim $claim)
    {
        /*
        | Lampiran dikelompokkan sekali di sini, bukan diambil per baris,
        | supaya jumlah baris rincian tidak berubah menjadi jumlah query.
        */
        $attachmentsByItem = $claim->attachments
            ->filter(
                fn(ClaimAttachment $attachment): bool =>
                strtoupper(trim((string) $attachment->attachment_type))
                    === ClaimAttachment::TYPE_REQUEST
                && $attachment->claim_item_id !== null,
            )
            ->groupBy('claim_item_id');

        return $claim->items
            ->map(fn(ClaimItem $item): array => [
                'id' => $item->id,
                'date' => optional($item->date)->toDateString(),
                'description' => $item->description,
                'amount' => (float) $item->amount,

                /*
                | Keterangan transaksi barisnya. null berarti baris lama yang
                | ikut headernya, bukan belum diisi.
                */
                'transaction_category_id' => $item->transaction_category_id,
                'transaction_category_name' => $item->relationLoaded('transactionCategory')
                    ? optional($item->transactionCategory)->name
                    : null,

                /*
                | Nominal yang diajukan pemohon, terisi hanya bila Finance
                | pernah membetulkannya. Null berarti angkanya apa adanya.
                */
                'original_amount' => $item->original_amount !== null
                    ? (float) $item->original_amount
                    : null,

                'attachments' => collect($attachmentsByItem->get($item->id, []))
                    ->map(fn(ClaimAttachment $attachment): array => [
                        'id' => $attachment->id,
                        'filename' => $attachment->filename,
                        'original_filename' => $attachment->original_filename,
                        'mime_type' => $attachment->mime_type,
                        'file_size' => $attachment->file_size,
                        'url' => $attachment->filepath
                            ? Storage::disk('public')->url($attachment->filepath)
                            : null,
                    ])
                    ->values(),
            ])
            ->values();
    }

    /**
     * Lampiran pengajuan yang tidak melekat pada baris rincian.
     *
     * Sejak lampiran dipindah ke tingkat baris, isinya hanya berkas lama dari
     * dokumen yang dibuat sebelum aturan itu berlaku. Ditampilkan terpisah
     * supaya dokumen lama tidak kehilangan buktinya, bukan karena masih ada
     * jalur yang membuat lampiran seperti ini.
     */
    /**
     * Bukti transfer dari Finance. Melekat pada dokumen, bukan pada baris.
     */
    private function storePaymentAttachments(Request $request, Claim $claim): array
    {
        if (!$request->hasFile('attachments')) {
            return [];
        }

        return $this->persistUploadedFiles(
            $request->file('attachments'),
            $claim,
            ClaimAttachment::TYPE_PAYMENT,
            null,
        );
    }

    private function transformPaymentAttachments(Claim $claim)
    {
        return $this->mapAttachments($claim, ClaimAttachment::TYPE_PAYMENT);
    }
    private function transformAttachments(Claim $claim)
    {
        return $this->mapAttachments(
            $claim,
            ClaimAttachment::TYPE_REQUEST,
            documentLevelOnly: true,
        );
    }

    private function mapAttachments(
        Claim $claim,
        string $attachmentType,
        bool $documentLevelOnly = false,
    ) {
        return $claim->attachments
            ->filter(
                fn(ClaimAttachment $attachment): bool =>
                strtoupper(trim((string) $attachment->attachment_type)) === $attachmentType
                && (!$documentLevelOnly || $attachment->claim_item_id === null),
            )
            ->map(fn(ClaimAttachment $attachment): array => [
                'id' => $attachment->id,
                'filename' => $attachment->filename,
                'original_filename' => $attachment->original_filename,
                'mime_type' => $attachment->mime_type,
                'file_size' => $attachment->file_size,
                'url' => $attachment->filepath
                    ? Storage::disk('public')->url($attachment->filepath)
                    : null,
            ])
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Helper kecil
    |--------------------------------------------------------------------------
    */

    /**
     * Membersihkan input teks dari tag HTML dan entity yang ter-encode berlapis.
     */
    private function clean(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $text = trim((string) $value);

        // Contoh entity berlapis: &amp;quot; -> &quot; -> "
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if ($decoded === $text) {
                break;
            }

            $text = $decoded;
        }

        $text = strip_tags($text);

        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    private function emptyMeta(int $perPage): array
    {
        return [
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => $perPage,
            'total' => 0,
        ];
    }

    private function emptyAbilities(): array
    {
        return [
            'can_view' => false,

            /* Tanpa izin lihat, tidak ada saringan apa pun yang perlu tampil. */
            'is_approver' => false,
            'view_scope' => 'NONE',
            'can_create' => false,
            'can_update' => false,
            'can_submit' => false,
            'can_delete' => false,
            'can_cancel' => false,
            'can_receive' => false,
            'can_pay' => false,
            'can_finance_reject' => false,
        ];
    }
}
