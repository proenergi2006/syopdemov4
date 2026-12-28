<?php

namespace App\Http\Controllers\Api;

use App\Exports\CashAdvanceExport;
use App\Support\ModuleApproverCheck;
use App\Exceptions\BulkDocumentActionException;
use App\Http\Controllers\Concerns\ProcessesBulkDocumentAction;
use App\Http\Controllers\Concerns\SchedulesPayment;
use App\Http\Controllers\Controller;
use App\Support\OtherPaymentDisbursementGuard;
use App\Support\DocumentActionScope;
use App\Support\DocumentChainGuard;
use App\Support\LineAttachment;
use App\Support\UserHomeAccess;
use App\Services\FundRequest\CombinedPrintComposer;
use App\Http\Controllers\Api\BusinessTripController;
use App\Services\FundRequest\PrintAttachmentCollector;
use App\Services\FundRequest\ReceiptReversalService;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\RevisionNotifier;
use App\Models\FundRequestRevision;
use App\Models\BusinessTrip;
use App\Models\BusinessTripApproval;
use App\Models\CashAdvance;
use App\Models\FundRequestArrangedCategory;
use App\Services\FundRequest\BusinessTripExpenseBreakdownService;
use App\Services\FundRequest\TransactionCategorySetService;
use App\Services\FundRequest\AmountRevisionService;
use App\Models\CashAdvanceApproval;
use App\Models\CashAdvanceAttachment;
use App\Models\CashAdvanceItem;
use App\Models\CashAdvanceRealization;
use App\Services\FundRequest\FundRequestLimitService;
use App\Services\BusinessTrip\BusinessTripPresenter;
use App\Services\FundRequest\CashAdvance\CashAdvanceApprovalGeneratorService;
use App\Services\FundRequest\CashAdvance\CashAdvanceApprovalService;
use App\Services\FundRequest\CashAdvance\CashAdvanceMailService;
use App\Services\FundRequest\CashAdvance\CashAdvanceNotificationService;
use App\Services\FundRequest\CashAdvance\CashAdvanceNumberService;
use App\Services\FundRequest\RupiahWords;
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
| FPU -- Form Pengajuan Uang (Cash Advance)
|--------------------------------------------------------------------------
| Modul Pengajuan Dana. Alur dokumen:
|
|   DRAFT -> IN PROGRESS -> APPROVED -> DISBURSED
|                        \-> REJECTED
|             (APPROVED) \-> CANCELLED
|
| Pertanggungjawaban dana dicatat pada dokumen Realisasi terpisah, yang hanya
| boleh dibuat setelah FPU berstatus DISBURSED.
|--------------------------------------------------------------------------
*/
class CashAdvanceController extends Controller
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
    | Daftar FPU
    |--------------------------------------------------------------------------
    */
    public function index(
        Request $request,
        CashAdvanceApprovalService $approvalService,
    ): JsonResponse {
        $user = $request->user();

        $perPage = (int) $request->input('per_page', 10);
        $perPage = $perPage > 0 ? $perPage : 10;

        try {
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.user_not_authenticated'),
                    'data' => [],
                    'meta' => $this->emptyMeta($perPage),
                    'abilities' => $this->emptyAbilities(),
                ], 401);
            }

            $context = $this->resolveViewContext($user);

            $canSubmit = $user->hasPermission('cash_advance.submit');

            $abilities = [
                /*
                | Berdiri di rantai approval modul ini.
                |
                | Penentu tampil tidaknya saringan "hanya yang menunggu approval
                | saya". Bagi yang tidak pernah menyetujui apa pun di sini,
                | saringan itu hanya tombol yang selalu mengosongkan daftar --
                | dan yang menyalakannya akan mengira datanya hilang.
                */
                'is_approver' => ModuleApproverCheck::isApprover($user, 'cash_advance_approvals'),

                'can_view' => $user->hasPermission('cash_advance.view'),
                'view_scope' => $context['scope'],
                'can_create' => $user->hasPermission('cash_advance.create'),
                'can_update' => $user->hasPermission('cash_advance.update'),
                'can_submit' => $canSubmit,
                'can_delete' => $user->hasPermission('cash_advance.delete'),
                'can_cancel' => $user->hasPermission('cash_advance.cancel'),
                'can_receive' => $user->hasPermission('cash_advance.receive'),
                'can_disburse' => $user->hasPermission('cash_advance.disburse'),

                /*
                | Penolakan di meja Finance. Dipakai layar untuk menentukan
                | perlu tidaknya kolom saringan dan tombolnya disiapkan sama
                | sekali -- boleh tidaknya BARIS TERTENTU ditolak dijawab
                | per baris, karena statusnya ikut menentukan.
                */
                'can_finance_reject' => $user->hasPermission('cash_advance.finance_reject'),

                /*
                | Menentukan bentuk layar penerimaan: sekadar pertanyaan
                | "terima berkas ini?", atau modal berisi rincian yang
                | nominalnya bisa dibetulkan.
                */
                'can_revise_amount' => $user->hasPermission('cash_advance.revise_amount'),

                /*
                | Menarik kembali penerimaan berkas. Dipisah dari receive
                | karena bobotnya lain: yang satu menambah dokumen ke antrean
                | pembayaran, yang ini mencabut tanggal yang sudah dijanjikan.
                */
                'can_unreceive' => $user->hasPermission('cash_advance.unreceive'),

                /*
                | Menentukan tampil-tidaknya pintasan "Buat Realisasi" pada
                | daftar. Permission-nya milik modul Realisasi, bukan FPU.
                */
                'can_create_realization' => $user->hasPermission(
                    'cash_advance_realization.create',
                ),
            ];

            $query = CashAdvance::query()
                ->withCount('attachments')
                ->with([
                    'branchData',
                    'departmentData',
                    'transactionCategory',
                    'items',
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
                    ->where('cash_advances.status', CashAdvance::STATUS_IN_PROGRESS)
                    ->whereHas('approvals', function ($approvalQuery) use ($context, $user) {
                        $approvalQuery->where(
                            'cash_advance_approvals.status',
                            CashAdvanceApproval::STATUS_WAITING,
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
                        ->whereRaw('cash_advances.status = ?', [CashAdvance::STATUS_IN_PROGRESS])
                        ->where(
                            'cash_advance_approvals.status',
                            CashAdvanceApproval::STATUS_WAITING,
                        );

                    $this->applyApproverMatch($approvalQuery, $user, $context['userRoleIds']);
                },

                /*
                | Satu subquery, bukan pemuatan relasi -- daftar hanya perlu
                | tahu ada atau tidaknya, bukan isi dokumen realisasinya.
                */
                'realization as has_realization',

                /*
                | Realisasi yang masih hidup menahan tombol Batalkan. Yang sudah
                | ditolak atau dibatalkan tidak dihitung.
                */
                'realization as has_active_realization' => function ($realizationQuery) {
                    $realizationQuery->whereNotIn(
                        'cash_advance_realizations.status',
                        CashAdvanceRealization::RELEASED_STATUSES,
                    );
                },
            ]);

            $records = $query
                ->orderByDesc('is_waiting_my_approval')
                ->orderByDesc('cash_advances.id')
                ->paginate($perPage);

            /*
            | Persetujuan perdin yang PERNAH DIBERIKAN si pembuka, untuk seluruh
            | dokumen di halaman ini sekaligus. Ditanyakan per baris berarti
            | kueri yang berlipat mengikuti jumlah baris -- dan daftar ini
            | dibuka berulang kali.
            */
            $perdinSaya = $this->myBusinessTripApprovals(
                $user,
                collect($records->items())
                    ->pluck('business_trip_id')
                    ->filter()
                    ->map(fn ($id): int => (int) $id)
                    ->unique()
                    ->all(),
            );

            $canFinanceReject = $user->hasPermission('cash_advance.finance_reject');

            /*
            | FPU yang sedang dipegang dokumen lain yang masih hidup.
            |
            | SATU kueri per halaman untuk masing-masing rantai, bukan satu
            | per baris: penjaga rantainya menembak database setiap kali
            | ditanya, dan daftar ini memuat sampai 100 baris sekaligus.
            |
            | Dua rantai, sama persis dengan yang ditegakkan financeReject():
            | realisasi yang sudah dibuat, dan voucher yang sudah mengangkat.
            */
            $idHalaman = collect($records->items())
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $ditahanRealisasi = $canFinanceReject
                ? DocumentChainGuard::scopeLive(
                    CashAdvanceRealization::query()->whereIn('cash_advance_id', $idHalaman),
                )->pluck('cash_advance_id')->map(fn ($id): int => (int) $id)->flip()
                : collect();

            $ditahanVoucher = $canFinanceReject
                ? collect(
                    OtherPaymentDisbursementGuard::holdingSourceIds('FPU')
                        ->whereIn('ops.source_id', $idHalaman)
                        ->pluck('source_id'),
                )->map(fn ($id): int => (int) $id)->flip()
                : collect();

            $records->through(
                function (CashAdvance $cashAdvance) use (
                    $user,
                    $approvalService,
                    $canSubmit,
                    $canFinanceReject,
                    $ditahanRealisasi,
                    $ditahanVoucher,
                    $perdinSaya,
                ): array {
                    $status = strtoupper(trim((string) $cashAdvance->status));

                    $isCreator = (int) $cashAdvance->created_by === (int) $user->id;

                    $isSameDepartment = (
                        $user->departemen_id !== null
                        && (int) $cashAdvance->department_id === (int) $user->departemen_id
                    );

                    /*
                    | Draft dan dokumen revisian sama-sama bisa diajukan.
                    |
                    | Siapa yang boleh mengajukannya pun sama: pembuatnya,
                    | atau rekan satu departmentnya. Mempersempitnya khusus
                    | untuk revisi akan membuat dokumen terhenti saat
                    | pemohonnya sedang tidak di tempat -- padahal yang
                    | diminta approver justru diperbaiki segera.
                    */
                    $rowCanSubmit = (
                        $canSubmit
                        && in_array(
                            $status,
                            [CashAdvance::STATUS_DRAFT, CashAdvance::STATUS_NEED_REVISION],
                            true,
                        )
                        && ($isCreator || $isSameDepartment)
                    );

                    $currentApproval = $cashAdvance->approvals->first(
                        fn(CashAdvanceApproval $approval): bool =>
                        strtoupper((string) $approval->status) === CashAdvanceApproval::STATUS_WAITING
                            && !$approvalService->isRequester($cashAdvance, $user)
                            && $approvalService->userCanApprove($approval, $user),
                    );

                    return [
                        'id' => $cashAdvance->id,
                        'public_id' => $cashAdvance->encrypted_id,
                        'advance_number' => $cashAdvance->advance_number,

                        /*
                        | Konteks perdin: memberi tahu penyetuju bahwa ia sudah
                        | menyetujui perjalanannya, supaya tidak perlu
                        | mencari-cari sebelum memutuskan. BUKAN untuk melewati
                        | persetujuannya.
                        */
                        'business_trip' => $cashAdvance->businessTrip ? [
                            'trip_number' => $cashAdvance->businessTrip->trip_number,
                            'destination' => $cashAdvance->businessTrip->destination,
                            'depart_date' => optional($cashAdvance->businessTrip->depart_date)->toDateString(),
                            'return_date' => optional($cashAdvance->businessTrip->return_date)->toDateString(),
                            'status' => $cashAdvance->businessTrip->status,
                            'my_approval' => $perdinSaya[(int) $cashAdvance->business_trip_id] ?? null,
                        ] : null,
                        'date' => optional($cashAdvance->date)->toDateString(),
                        'subject' => $cashAdvance->subject,

                        'transaction_category_id' => $cashAdvance->transaction_category_id,
                        'transaction_category' => $cashAdvance->transactionCategory?->name,
                        'request_type' => $cashAdvance->request_type,

                        'branch' => $cashAdvance->branchData?->nama_cabang ?? '-',
                        'branch_id' => $cashAdvance->branch,

                        'department' => $cashAdvance->departmentData?->kode ?? '-',
                        'department_name' => $cashAdvance->departmentData?->nama ?? '-',
                        'department_id' => $cashAdvance->department_id,

                        'total_amount' => (float) $cashAdvance->total_amount,

                        /*
                        | Total yang diajukan pemohon, terisi hanya bila Finance pernah
                        | membetulkannya. Null berarti angkanya apa adanya -- bukan nol,
                        | dan bukan salinan dari total_amount.
                        */
                        'original_total_amount' => $cashAdvance->original_total_amount !== null
                            ? (float) $cashAdvance->original_total_amount
                            : null,
                        'amount_revision_notes' => $cashAdvance->amount_revision_notes,
                        'notes' => $cashAdvance->notes,
                        'status' => $cashAdvance->status,

                        /*
                        | Jumlah lampiran, dipakai layar untuk menentukan perlu tidaknya
                        | bertanya "gabungkan lampiran ke dalam cetakan?". Dokumen tanpa
                        | lampiran tidak semestinya ditanyai.
                        */
                        'attachment_count' => (int) ($cashAdvance->attachments_count ?? 0),

                        'can_submit' => $rowCanSubmit,
                        'can_approve' => $currentApproval !== null,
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
                            'cash_advance.cancel',
                            $cashAdvance,
                            [
                                'branch' => 'branch',
                                'department' => 'department_id',
                                'owner' => 'created_by',
                            ],
                        ),

                        /*
                        | Penentu tombol "Tolak" di meja Finance, DIHITUNG
                        | PER BARIS -- syaratnya sama persis dengan yang
                        | ditegakkan financeReject(), bukan aturan tiruan.
                        |
                        | Tanpa pemeriksaan rantai di sini, tombolnya muncul
                        | pada dokumen yang sudah punya realisasi atau sudah
                        | diangkat Other Payment, dan yang menekannya baru
                        | tahu setelah mengetik alasan penolakan.
                        */
                        'can_finance_reject' => $canFinanceReject
                            && in_array(
                                $status,
                                [CashAdvance::STATUS_APPROVED, CashAdvance::STATUS_RECEIVED],
                                true,
                            )
                            && !$ditahanRealisasi->has((int) $cashAdvance->id)
                            && !$ditahanVoucher->has((int) $cashAdvance->id),

                        /*
                        | Penanda revisi untuk daftar.
                        |
                        | Dibawa pada setiap baris -- termasuk baris yang
                        | sudah berjalan lagi -- karena inilah satu-satunya
                        | hal yang memberi tahu approver bahwa yang akan ia
                        | setujui pernah dikembalikan. Notifikasi bisa
                        | terlewat; lencana di barisnya tidak.
                        */
                        'revision_count' => (int) ($cashAdvance->revision_count ?? 0),

                        'approval_id' => $currentApproval?->id,
                        'approval_step_order' => $currentApproval
                            ? (int) $currentApproval->step_order
                            : null,
                        'approval_label' => $currentApproval?->label,
                        'approval_mode' => $currentApproval?->approval_mode,

                        'item_count' => $cashAdvance->items->count(),

                        'created_at' => $cashAdvance->created_at,
                        'created_by' => $cashAdvance->created_by,

                        'submitted_at' => $cashAdvance->submitted_at,
                        'submitted_by' => $cashAdvance->submitted_by,

                        'received_at' => $cashAdvance->received_at,
                        'scheduled_payment_date' => $cashAdvance->scheduled_payment_date,
                        'payment_timing' => $this->paymentTiming(
                            $cashAdvance->scheduled_payment_date,
                            $cashAdvance->disbursed_at,
                        ),
                        'disbursed_at' => $cashAdvance->disbursed_at,

                        /*
                         * Dipakai daftar untuk menawarkan pintasan "Buat
                         * Realisasi" hanya pada FPU yang memang belum
                         * dipertanggungjawabkan.
                         */
                        'has_realization' => (bool) $cashAdvance->has_realization,

                        /*
                         * Menahan pilihan "Batalkan" selama realisasinya belum
                         * ditolak atau dibatalkan.
                         */
                        'has_active_realization' => (bool) $cashAdvance->has_active_realization,
                    ];
                },
            );

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.index.loaded'),
                'data' => $records->items(),
                'meta' => [
                    'current_page' => $records->currentPage(),
                    'last_page' => $records->lastPage(),
                    'per_page' => $records->perPage(),
                    'total' => $records->total(),
                ],
                'abilities' => $abilities,

                /*
                | Keadaan batas pengajuan milik pengguna ini. Dikirim supaya
                | ia diberi tahu sebelum mengisi formulir, bukan setelah
                | ditolak -- memakai angka yang sama persis dengan yang
                | dipakai penolakannya.
                */
                'submission_limit' => $this->ringkasBatasFpuPerCabang($user),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[FPU] Index error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'user_id' => $user?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.index.load_failed'),
                'data' => [],
                'meta' => $this->emptyMeta($perPage),
                'abilities' => $this->emptyAbilities(),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Simpan FPU baru
    |--------------------------------------------------------------------------
    */
    public function store(
        Request $request,
        CashAdvanceNumberService $numberService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.create')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.store.forbidden'),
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
                | rinciannya. Aturan isinya -- minimal satu, tepat satu pada Non
                | Rutin, dan harus cocok sifat pengajuannya -- ada di
                | TransactionCategorySetService, bukan di sini: ia dipakai dua
                | jalur dan satu pembaca ketiga.
                */
                'transaction_category_ids' => ['nullable', 'array'],
                'transaction_category_ids.*' => ['integer'],

                /*
                | Dokumen Perdin yang mendasari FPU ini. Wajib atau tidaknya
                | ditentukan keterangan transaksinya -- lihat
                | resolveBusinessTripId() di bawah.
                */
                'business_trip_id' => ['nullable', 'integer'],

                // Rutin / Non Rutin, mengikuti pr_type pada PR.
                'request_type' => ['required', 'string', 'max:50', 'in:Rutin,Non Rutin'],
                'branch' => ['required'],
                'department_id' => ['required', 'integer'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'items' => ['required', 'string'],

                /*
                | Catatan pemohon untuk GA, per kategori. Opsional, tetapi tetap
                | berbatas: isian tanpa batas yang akhirnya ditolak basis data
                | akan gagal sebagai galat 500, bukan sebagai pesan yang bisa
                | dibaca orang yang mengisinya.
                */
                'arranged_notes' => ['nullable', 'array'],
                'arranged_notes.*' => ['nullable', 'string', 'max:1000'],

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
            | Bentuk rinciannya ditentukan keterangan transaksinya, jadi
            | penandanya dibaca sebelum rinciannya dibaca.
            |
            | Rincian perdin berkategori dan berkuantitas, tanpa tanggal;
            | nominalnya dihitung dari qty x harga satuan, bukan diterima
            | dari layar.
            */
            $rincianPerdin = $this->isBusinessTripCategory($request);

            /*
            | Himpunan keterangan transaksi headernya.
            |
            | Dibaca SEBELUM rinciannya, karena ia yang membatasi pilihan di
            | tiap barisnya. Pengirim yang belum mengenal himpunan ini -- layar
            | lama, atau permintaan tanpa layar -- jatuh ke penentu tunggalnya,
            | sehingga FPU tetap bisa dibuat seperti sebelumnya.
            */
            $himpunanKategori = app(TransactionCategorySetService::class)->normalize(
                $request->filled('transaction_category_ids')
                    ? (array) $request->input('transaction_category_ids')
                    : [(int) $request->input('transaction_category_id')],
                $request->input('request_type'),
            );

            /*
            | Kategori yang ditandai diurus GA. Dikirim sebagai daftar id;
            | kategori di dalamnya tidak boleh punya baris rincian.
            |
            | Dibaca SEBELUM rinciannya, karena ia yang menentukan boleh
            | tidaknya rincian itu kosong.
            */
            $arrangedCategories = $rincianPerdin
                ? (array) $request->input('arranged_categories', [])
                : [];

            /*
            | Catatan pemohon untuk GA, per kategori. Opsional.
            |
            | Diangkut terpisah dari daftar idnya, dan itu disengaja: daftar
            | id tetap satu-satunya yang menentukan kategori mana yang
            | ditandai. Catatan untuk kategori yang tidak ditandai diabaikan
            | di penyimpanannya, bukan ditolak -- yang mengirimnya tidak
            | sedang melakukan kesalahan, hanya mengirim keterangan yang
            | sudah kehilangan sandarannya.
            */
            $arrangedNotes = $rincianPerdin
                ? (array) $request->input('arranged_notes', [])
                : [];

            $items = $this->decodeItems(
                $request->input('items'),
                $rincianPerdin,
                $rincianPerdin && $arrangedCategories !== [],
            );

            /*
            | Tiap baris hanya boleh memakai keterangan transaksi dari himpunan
            | headernya. Bila himpunannya tepat satu, baris yang tidak menyebut
            | apa pun diisikan yang satu itu -- isian berpilihan tunggal tidak
            | pantas diminta dari pengguna, tetapi datanya tetap harus lengkap.
            */
            $items = app(TransactionCategorySetService::class)->applyToItems(
                $items,
                $himpunanKategori,
            );

            if ($rincianPerdin) {
                $items = app(BusinessTripExpenseBreakdownService::class)->normalize(
                    $items,
                    $arrangedCategories,
                    'cash_advance_messages.breakdown',
                );
            }

            $totalAmount = round(
                array_sum(array_map(fn(array $item) => (float) $item['amount'], $items)),
                2,
            );

            $businessTripId = $this->resolveBusinessTripId($request, $user);

            $this->assertItemDatesWithinTrip($items, $businessTripId);

            $cashAdvance = CashAdvance::create([
                // Nomor final dibentuk saat submit, bukan saat draft dibuat.
                'advance_number' => $numberService->generateDraftNumber(),

                'business_trip_id' => $businessTripId,

                'date' => $request->input('date'),
                'subject' => $this->clean($request->input('subject')),

                'transaction_category_id'
                => (int) $request->input('transaction_category_id'),

                'request_type' => $request->input('request_type'),

                'branch' => (string) $request->input('branch'),
                'department_id' => (int) $request->input('department_id'),
                'total_amount' => $totalAmount,
                'notes' => $this->clean($request->input('notes')) ?: null,
                'status' => CashAdvance::STATUS_DRAFT,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $itemIdsByIndex = [];

            foreach ($items as $index => $item) {
                $row = CashAdvanceItem::create([
                    'cash_advance_id' => $cashAdvance->id,
                    'date' => $item['date'],
                    'description' => $item['description'],
                    'amount' => $item['amount'],
                    'transaction_category_id' => $item['transaction_category_id'] ?? null,
                    'expense_category_id' => $item['expense_category_id'] ?? null,
                    'qty' => $item['qty'] ?? null,
                    'unit_price' => $item['unit_price'] ?? null,
                ]);

                $itemIdsByIndex[(int) $index] = (int) $row->id;
            }

            $this->assertEveryLineHasAttachment($request, $itemIdsByIndex, []);

            /*
            | Himpunan keterangan transaksinya, ditulis ulang seluruhnya.
            |
            | Kolom penentunya sudah terisi dari kiriman layar. Dipastikan lagi
            | di sini supaya ia selalu salah satu anggota himpunannya: penentu
            | yang berada di luar himpunan akan memilih alur approval yang tidak
            | ada kaitannya dengan isi dokumennya.
            */
            app(TransactionCategorySetService::class)->sync($cashAdvance, $himpunanKategori);

            $penentu = app(TransactionCategorySetService::class)->primary($himpunanKategori);

            if ($penentu !== null && (int) $cashAdvance->transaction_category_id !== $penentu) {
                $cashAdvance->forceFill(['transaction_category_id' => $penentu])->save();
            }

            /* Penanda kategori yang diurus GA, ditulis ulang seluruhnya. */
            app(BusinessTripExpenseBreakdownService::class)->syncArranged(
                FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                (int) $cashAdvance->id,
                $arrangedCategories,
                $arrangedNotes,
            );

            $storedPaths = $this->storeLineAttachments(
                $request,
                $cashAdvance,
                $itemIdsByIndex,
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.store.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                ],
            ], 201);
        } catch (ValidationException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_messages.store.invalid'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[FPU] Store error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.store.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Detail FPU
    |--------------------------------------------------------------------------
    */
    public function show(
        string $publicId,
        Request $request,
        CashAdvanceApprovalService $approvalService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.user_not_authenticated'),
            ], 401);
        }

        try {
            $cashAdvance = $this->findVisibleCashAdvance($publicId, $user);

            if (!$cashAdvance) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.show.not_found'),
                ], 404);
            }

            $cashAdvance->load([
                'branchData',
                'departmentData',
                'transactionCategory',

                /*
                | Perdin beserta rundown, pesertanya, dan rantai
                | persetujuannya: detail FPU membuka modal rincian perdin yang
                | sama persis dengan yang di halaman perdin, dan modal itu
                | menampilkan semuanya.
                |
                | Pesertanya ikut karena jumlah orang yang berangkat itulah
                | yang menjelaskan besarnya uang muka yang diminta -- dan
                | layar FPU adalah tempat angka itu dibaca.
                */
                'businessTrip.itineraries',
                'businessTrip.participants',
                'businessTrip.approvals' => function ($tripApprovalQuery) {
                    $tripApprovalQuery->orderBy('step_order')->orderBy('id');
                },

                /*
                | Berikut pemesanan hotel dan tiketnya. Pemohon lebih sering
                | membuka layar FPU daripada layar perdin -- di sanalah
                | angkanya. Tanpa ini, kabar bahwa hotelnya sudah dipesan
                | berakhir di modal yang tidak pernah ia buka.
                */
                'businessTrip.arrangements.files',
                'businessTrip.arrangements.creator:id,name',
                'businessTrip.arrangements.canceller:id,name',
                'items.expenseCategory',
                'items.transactionCategory:id,name',
                'attachments',
                'creator:id,name',
                'submitter:id,name',
                'finalApprover:id,name',
                'rejecter:id,name',
                'canceller:id,name',
                'receiver:id,name',
                'disburser:id,name',
                'approvals' => function ($approvalQuery) {
                    $approvalQuery->orderBy('step_order')->orderBy('id');
                },
            ]);

            $currentApproval = $cashAdvance->approvals->first(
                fn(CashAdvanceApproval $approval): bool =>
                strtoupper((string) $approval->status) === CashAdvanceApproval::STATUS_WAITING
                    && !$approvalService->isRequester($cashAdvance, $user)
                            && $approvalService->userCanApprove($approval, $user),
            );

            /*
            | Persetujuan perdin yang PERNAH DIBERIKAN pembacanya sendiri.
            | Dipakai untuk mengatakan "Anda sudah menyetujui perjalanannya",
            | bukan untuk melewati persetujuan FPU-nya.
            */
            $perdinSaya = $this->myBusinessTripApprovals(
                $user,
                $cashAdvance->business_trip_id
                    ? [(int) $cashAdvance->business_trip_id]
                    : [],
            );

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.show.loaded'),
                'data' => $this->transformDetail(
                    $cashAdvance,
                    $currentApproval,
                    $perdinSaya[(int) $cashAdvance->business_trip_id] ?? null,
                ),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[FPU] Show error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.show.failed'),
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

        if (!$user || !$user->hasPermission('cash_advance.update')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.update.forbidden'),
            ], 403);
        }

        try {
            $cashAdvance = $this->findVisibleCashAdvance($publicId, $user);

            if (!$cashAdvance) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.show.not_found'),
                ], 404);
            }

            $cashAdvance->load([
                'items.expenseCategory',
                'items.transactionCategory:id,name',
                'attachments',
                'transactionCategory:id,name',
            ]);

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.show.loaded'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                    'date' => optional($cashAdvance->date)->toDateString(),
                    'subject' => $cashAdvance->subject,
                    'transaction_category_id' => $cashAdvance->transaction_category_id,
                    'transaction_category' => $cashAdvance->transactionCategory?->name,

                    /*
                    | Himpunan keterangan transaksinya. Tanpa ini, menyunting FPU
                    | lalu menyimpannya kembali akan menyusutkan himpunannya
                    | menjadi satu -- dan baris rincian yang memakai keterangan
                    | lain mendadak di luar himpunan headernya sendiri.
                    |
                    | FPU lama jatuh ke penentu tunggalnya -- lihat idsFor().
                    */
                    'transaction_category_ids' => app(TransactionCategorySetService::class)
                        ->idsFor($cashAdvance),

                    'business_trip_id' => $cashAdvance->business_trip_id,
                    'request_type' => $cashAdvance->request_type,
                    'branch' => $cashAdvance->branch,
                    'department_id' => $cashAdvance->department_id,
                    'total_amount' => (float) $cashAdvance->total_amount,

                    /*
                    | Total yang diajukan pemohon, terisi hanya bila Finance pernah
                    | membetulkannya. Null berarti angkanya apa adanya -- bukan nol,
                    | dan bukan salinan dari total_amount.
                    */
                    'original_total_amount' => $cashAdvance->original_total_amount !== null
                        ? (float) $cashAdvance->original_total_amount
                        : null,
                    'amount_revision_notes' => $cashAdvance->amount_revision_notes,
                    'notes' => $cashAdvance->notes,
                    'status' => $cashAdvance->status,

                    /*
                    | Alasan pengembalian, bila dokumennya sedang butuh revisi.
                    |
                    | Dibaca pemohon di atas formnya, tepat saat ia hendak
                    | memperbaikinya. Null untuk dokumen lain -- termasuk yang
                    | pernah direvisi lalu sudah diajukan ulang: yang sudah
                    | selesai tidak perlu lagi diminta mengerjakannya.
                    */
                    'revision_count' => (int) ($cashAdvance->revision_count ?? 0),
                    'revision_open' => ($terbukaEdit = $cashAdvance->openRevision())
                        ? app(DocumentRevisionService::class)->sajikan($terbukaEdit)
                        : null,
                    'items' => $this->transformItems($cashAdvance),
                    'attachments' => $this->transformAttachments($cashAdvance),

                    /*
                    | Kategori yang ditandai diurus GA. Tanpa ini, membuka FPU
                    | lama lalu menyimpannya kembali akan mencabut penandanya --
                    | dan kategori yang sengaja dikosongkan berubah menjadi
                    | kategori yang lupa diisi.
                    */
                    'arranged_categories' => app(BusinessTripExpenseBreakdownService::class)
                        ->arrangedFor(
                            FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                            (int) $cashAdvance->id,
                        ),

                    /*
                    | Catatan pemohon pada penanda itu. Tanpa ini, menyunting
                    | FPU lalu menyimpannya kembali akan menghapus catatannya
                    | tanpa pemohon pernah menyentuh isiannya.
                    */
                    'arranged_notes' => app(BusinessTripExpenseBreakdownService::class)
                        ->arrangedNotesFor(
                            FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                            (int) $cashAdvance->id,
                        ),
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[FPU] Edit error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.show.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ubah FPU
    |--------------------------------------------------------------------------
    | Hanya berlaku pada dokumen DRAFT. Setelah disubmit, isi dokumen sudah
    | menjadi dasar approval sehingga tidak boleh berubah.
    |--------------------------------------------------------------------------
    */
    public function update(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.update')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.update.forbidden'),
            ], 403);
        }

        $storedPaths = [];

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance.update" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance.update', $cashAdvance, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'FPU tidak ditemukan.',
                ], 404);
            }

            /*
            | Draft, dan dokumen yang sedang butuh revisi.
            |
            | Keduanya sama-sama berada di tangan pemohon dan tidak sedang
            | menunggu keputusan siapa pun -- itulah yang membuat keduanya
            | boleh disunting. Statusnya sendiri yang menjaga sisanya:
            | dokumen yang sedang berjalan, sudah disetujui, sudah diterima,
            | atau sudah selesai tidak termasuk keduanya.
            */
            $statusSaatIni = strtoupper((string) $cashAdvance->status);
            $sedangDirevisi = $statusSaatIni === CashAdvance::STATUS_NEED_REVISION;

            if (
                !in_array(
                    $statusSaatIni,
                    [CashAdvance::STATUS_DRAFT, CashAdvance::STATUS_NEED_REVISION],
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
                | rinciannya. Aturan isinya -- minimal satu, tepat satu pada Non
                | Rutin, dan harus cocok sifat pengajuannya -- ada di
                | TransactionCategorySetService, bukan di sini: ia dipakai dua
                | jalur dan satu pembaca ketiga.
                */
                'transaction_category_ids' => ['nullable', 'array'],
                'transaction_category_ids.*' => ['integer'],

                /*
                | Dokumen Perdin yang mendasari FPU ini. Wajib atau tidaknya
                | ditentukan keterangan transaksinya -- lihat
                | resolveBusinessTripId() di bawah.
                */
                'business_trip_id' => ['nullable', 'integer'],

                // Rutin / Non Rutin, mengikuti pr_type pada PR.
                'request_type' => ['required', 'string', 'max:50', 'in:Rutin,Non Rutin'],
                'branch' => ['required'],
                'department_id' => ['required', 'integer'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'items' => ['required', 'string'],

                /*
                | Catatan pemohon untuk GA, per kategori. Opsional, tetapi tetap
                | berbatas: isian tanpa batas yang akhirnya ditolak basis data
                | akan gagal sebagai galat 500, bukan sebagai pesan yang bisa
                | dibaca orang yang mengisinya.
                */
                'arranged_notes' => ['nullable', 'array'],
                'arranged_notes.*' => ['nullable', 'string', 'max:1000'],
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
            | Bentuk rinciannya ditentukan keterangan transaksinya, jadi
            | penandanya dibaca sebelum rinciannya dibaca.
            |
            | Rincian perdin berkategori dan berkuantitas, tanpa tanggal;
            | nominalnya dihitung dari qty x harga satuan, bukan diterima
            | dari layar.
            */
            $rincianPerdin = $this->isBusinessTripCategory($request);

            /*
            | Himpunan keterangan transaksi headernya.
            |
            | Dibaca SEBELUM rinciannya, karena ia yang membatasi pilihan di
            | tiap barisnya. Pengirim yang belum mengenal himpunan ini -- layar
            | lama, atau permintaan tanpa layar -- jatuh ke penentu tunggalnya,
            | sehingga FPU tetap bisa dibuat seperti sebelumnya.
            */
            $himpunanKategori = app(TransactionCategorySetService::class)->normalize(
                $request->filled('transaction_category_ids')
                    ? (array) $request->input('transaction_category_ids')
                    : [(int) $request->input('transaction_category_id')],
                $request->input('request_type'),
            );

            /*
            | Kategori yang ditandai diurus GA. Dikirim sebagai daftar id;
            | kategori di dalamnya tidak boleh punya baris rincian.
            |
            | Dibaca SEBELUM rinciannya, karena ia yang menentukan boleh
            | tidaknya rincian itu kosong.
            */
            $arrangedCategories = $rincianPerdin
                ? (array) $request->input('arranged_categories', [])
                : [];

            /*
            | Catatan pemohon untuk GA, per kategori. Opsional.
            |
            | Diangkut terpisah dari daftar idnya, dan itu disengaja: daftar
            | id tetap satu-satunya yang menentukan kategori mana yang
            | ditandai. Catatan untuk kategori yang tidak ditandai diabaikan
            | di penyimpanannya, bukan ditolak -- yang mengirimnya tidak
            | sedang melakukan kesalahan, hanya mengirim keterangan yang
            | sudah kehilangan sandarannya.
            */
            $arrangedNotes = $rincianPerdin
                ? (array) $request->input('arranged_notes', [])
                : [];

            $items = $this->decodeItems(
                $request->input('items'),
                $rincianPerdin,
                $rincianPerdin && $arrangedCategories !== [],
            );

            /*
            | Tiap baris hanya boleh memakai keterangan transaksi dari himpunan
            | headernya. Bila himpunannya tepat satu, baris yang tidak menyebut
            | apa pun diisikan yang satu itu -- isian berpilihan tunggal tidak
            | pantas diminta dari pengguna, tetapi datanya tetap harus lengkap.
            */
            $items = app(TransactionCategorySetService::class)->applyToItems(
                $items,
                $himpunanKategori,
            );

            if ($rincianPerdin) {
                $items = app(BusinessTripExpenseBreakdownService::class)->normalize(
                    $items,
                    $arrangedCategories,
                    'cash_advance_messages.breakdown',
                );
            }

            $totalAmount = round(
                array_sum(array_map(fn(array $item) => (float) $item['amount'], $items)),
                2,
            );

            $businessTripId = $this->resolveBusinessTripId($request, $user, $cashAdvance->id);

            $this->assertItemDatesWithinTrip($items, $businessTripId);

            $cashAdvance->update([
                'business_trip_id' => $businessTripId,

                'date' => $request->input('date'),
                'subject' => $this->clean($request->input('subject')),

                'transaction_category_id'
                => (int) $request->input('transaction_category_id'),

                'request_type' => $request->input('request_type'),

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
            $itemIdsByIndex = $this->syncItems($cashAdvance, $items);

            $deletedIds = $this->requestedDeletedAttachmentIds($request);

            $this->assertEveryLineHasAttachment($request, $itemIdsByIndex, $deletedIds);

            /*
            | Himpunan keterangan transaksinya, ditulis ulang seluruhnya.
            |
            | Kolom penentunya sudah terisi dari kiriman layar. Dipastikan lagi
            | di sini supaya ia selalu salah satu anggota himpunannya: penentu
            | yang berada di luar himpunan akan memilih alur approval yang tidak
            | ada kaitannya dengan isi dokumennya.
            */
            app(TransactionCategorySetService::class)->sync($cashAdvance, $himpunanKategori);

            $penentu = app(TransactionCategorySetService::class)->primary($himpunanKategori);

            if ($penentu !== null && (int) $cashAdvance->transaction_category_id !== $penentu) {
                $cashAdvance->forceFill(['transaction_category_id' => $penentu])->save();
            }

            /* Penanda kategori yang diurus GA, ditulis ulang seluruhnya. */
            app(BusinessTripExpenseBreakdownService::class)->syncArranged(
                FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                (int) $cashAdvance->id,
                $arrangedCategories,
                $arrangedNotes,
            );

            $this->deleteRequestedAttachments($request, $cashAdvance);

            $storedPaths = $this->storeLineAttachments(
                $request,
                $cashAdvance,
                $itemIdsByIndex,
            );

            /*
            | Revisinya ditandai sudah mulai dikerjakan.
            |
            | Hanya sekali, pada penyimpanan pertama -- lihat
            | DocumentRevisionService::tandaiDirevisi. Approver yang
            | mengembalikannya dikabari di situ, supaya ia tahu dokumennya
            | sedang ditangani dan tidak terdiam di tangan pemohon.
            */
            $revisiBerjalan = null;

            if ($sedangDirevisi) {
                $revisionService = app(DocumentRevisionService::class);

                if ($revisionService->tandaiDirevisi($cashAdvance)) {
                    $revisiBerjalan = $cashAdvance->openRevision();
                }
            }

            DB::commit();

            if ($revisiBerjalan) {
                try {
                    app(RevisionNotifier::class)->sedangDirevisi($cashAdvance, $revisiBerjalan);
                } catch (\Throwable $notifyError) {
                    Log::error('[FPU] Notifikasi revisi dikerjakan gagal', [
                        'cash_advance_id' => $cashAdvance->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.update.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_messages.store.invalid'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[FPU] Update error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.update.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Hapus FPU
    |--------------------------------------------------------------------------
    | Hanya draft yang boleh dihapus. Dokumen yang sudah masuk approval harus
    | melalui reject atau cancel supaya jejaknya tetap ada.
    |--------------------------------------------------------------------------
    */
    public function destroy(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.delete')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.destroy.forbidden'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance.delete" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance.delete', $cashAdvance, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'FPU tidak ditemukan.',
                ], 404);
            }

            if (strtoupper((string) $cashAdvance->status) !== CashAdvance::STATUS_DRAFT) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.destroy.only_draft'),
                ], 422);
            }

            $cashAdvance->items()->delete();
            $cashAdvance->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.destroy.success'),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[FPU] Destroy error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.destroy.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Submit ke proses approval
    |--------------------------------------------------------------------------
    */
    /**
     * Kalimat penolakan yang menyebut apa yang menahan pemohon.
     *
     * Dua sebab bisa berlaku sekaligus. Yang disebut lebih dulu adalah dokumen
     * yang terlambat, karena itu yang paling mendesak dikerjakan -- sedangkan
     * "sudah 3 dari 3" hanya memberi tahu keadaannya.
     */
    /*
    | Nama cabangnya IKUT DISEBUT, dan itu bukan hiasan: kuotanya per cabang,
    | jadi "sudah 3 dari 3" tanpa menyebut cabang mana membuat pemohon yang
    | memegang beberapa cabang mengira seluruh jatahnya habis -- padahal
    | cabang lainnya masih utuh.
    */
    private function pesanBatasFpu(array $batas, ?string $namaCabang = null): string
    {
        $cabang = trim((string) $namaCabang);

        if (in_array('OVERDUE', $batas['reasons'], true)) {
            $nomor = collect($batas['overdue'])
                ->map(fn (array $d): string => $d['number'] . ' (' . $d['days'] . ' hari)')
                ->implode(', ');

            return __('cash_advance_messages.submit.limit_overdue', [
                'days' => $batas['max_days'],
                'documents' => $nomor,
                'branch' => $cabang !== '' ? $cabang : '-',
            ]);
        }

        return __('cash_advance_messages.submit.limit_too_many', [
            'count' => $batas['outstanding'],
            'max' => $batas['max_outstanding'],
            'branch' => $cabang !== '' ? $cabang : '-',
        ]);
    }

    /**
     * Nama cabang untuk dibaca orang. Id-nya dikembalikan apa adanya bila
     * cabangnya tidak ketemu -- lebih baik daripada kalimat tanpa cabang.
     */
    private function namaCabang(int|string|null $branchId): string
    {
        $id = (int) $branchId;

        if ($id <= 0) {
            return '-';
        }

        return (string) (
            DB::table('cabang')->where('id', $id)->value('nama_cabang')
            ?: ('#' . $id)
        );
    }

    /**
     * Ringkasan batas untuk dibaca layar.
     *
     * Dipakai bersama oleh penolakan dan oleh peringatan di daftar, supaya
     * keduanya menyebut angka yang sama persis.
     */
    private function ringkasBatasFpu(array $batas): array
    {
        return [
            'outstanding' => $batas['outstanding'],
            'max_outstanding' => $batas['max_outstanding'],
            'max_days' => $batas['max_days'],
            'overdue' => $batas['overdue'],
            'blocked' => $batas['blocked'],
            'reasons' => $batas['reasons'],
            'limit_name' => $batas['limit']?->name,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Keadaan kuota pemohon, SATU BARIS PER CABANG
    |--------------------------------------------------------------------------
    | Kuotanya per cabang, jadi satu angka tunggal tidak bisa lagi mewakilinya.
    | Akun yang memegang dua cabang punya dua jatah yang berdiri sendiri: habis
    | di cabang A sama sekali tidak menghalangi pengajuan di cabang B.
    |
    | Bentuk lamanya DIPERTAHANKAN di akar jawaban -- diisi cabang utama
    | pemohon -- supaya layar yang belum tahu soal 'branches' tetap menampilkan
    | angka yang benar untuk cabang yang paling sering dipakainya, bukan
    | kosong.
    |--------------------------------------------------------------------------
    */
    private function ringkasBatasFpuPerCabang(object $user): array
    {
        $service = app(FundRequestLimitService::class);

        $idCabang = collect();

        if (method_exists($user, 'accessibleBranchIds')) {
            $idCabang = collect($user->accessibleBranchIds())
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->unique()
                ->values();
        }

        /*
        | Tidak punya cabang sama sekali -- akun lama atau akun yang belum
        | di-assign. Dinilai tanpa cabang supaya peringatannya tetap ada;
        | angkanya meliputi seluruh cabang, dan untuk akun seperti ini memang
        | itu yang benar.
        */
        if ($idCabang->isEmpty()) {
            return $this->ringkasBatasFpu($service->evaluate((int) $user->id))
                + ['branches' => []];
        }

        $nama = DB::table('cabang')
            ->whereIn('id', $idCabang->all())
            ->pluck('nama_cabang', 'id');

        $perCabang = [];

        foreach ($idCabang as $id) {
            $batas = $service->evaluate(
                (int) $user->id,
                $id,

                /*
                | Department sengaja tidak disebut: FPU-nya belum ada, jadi
                | department-nya belum diketahui. Batas yang dibatasi
                | department tertentu karena itu tidak ikut dipertimbangkan --
                | angka di spanduk memakai batas yang berlaku untuk cabang itu
                | tanpa melihat department.
                */
                null,
            );

            $perCabang[] = $this->ringkasBatasFpu($batas) + [
                'branch_id' => (string) $id,
                'branch_name' => (string) ($nama[$id] ?? ('#' . $id)),
            ];
        }

        /*
        | Yang naik ke akar: cabang utama pemohon bila ada di dalam daftar,
        | selain itu baris pertama.
        */
        $utamaId = (int) ($user->cabang_id ?? 0);

        $utama = collect($perCabang)
            ->firstWhere('branch_id', (string) $utamaId)
            ?? $perCabang[0];

        return $utama + ['branches' => $perCabang];
    }
    public function submit(
        string $publicId,
        Request $request,
        CashAdvanceNumberService $numberService,
        CashAdvanceApprovalGeneratorService $approvalGenerator,
        CashAdvanceNotificationService $notificationService,
        CashAdvanceMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.submit')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.submit.forbidden'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $cashAdvance = CashAdvance::with(['items'])
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance.submit" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance.submit', $cashAdvance, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'FPU tidak ditemukan.',
                ], 404);
            }

            /*
            | Draft, dan dokumen revisian yang sudah diperbaiki.
            |
            | Keduanya masuk lewat pintu yang sama, dan itu disengaja: yang
            | terjadi setelahnya memang sama persis -- rantai approval dibuat,
            | statusnya menjadi berjalan, approver tahap pertama dikabari.
            | Pintu kedua yang terpisah berarti dua salinan aturan pengajuan,
            | dan yang berbeda di antara keduanya adalah uang orang.
            */
            $statusSaatIni = strtoupper((string) $cashAdvance->status);
            $pengajuanUlang = $statusSaatIni === CashAdvance::STATUS_NEED_REVISION;

            if (
                !in_array(
                    $statusSaatIni,
                    [CashAdvance::STATUS_DRAFT, CashAdvance::STATUS_NEED_REVISION],
                    true,
                )
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.submittable_only'),
                ], 422);
            }

            if ($cashAdvance->items->isEmpty()) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.submit.items_unavailable'),
                ], 422);
            }

            /*
            | Batas FPU berjalan. Dinilai di sini -- bukan saat dokumennya
            | dibuat -- supaya draft tetap boleh disiapkan; yang dicegah
            | adalah dokumen baru masuk antrean sebelum yang lama
            | dipertanggungjawabkan.
            |
            | Sengaja tanpa jalan keluar darurat. Memaksa realisasi adalah
            | maksud aturannya, dan tombol terobos akan dipakai begitu ada.
            */
            $limitService = app(FundRequestLimitService::class);

            /*
            | Dinilai terhadap CABANG DOKUMEN INI, bukan seluruh cabang
            | pemohon. Jatah tiap cabang berdiri sendiri: dua FPU di cabang A
            | menyisakan satu di cabang A, dan tidak mengurangi apa pun di
            | cabang B.
            */
            $batas = $limitService->evaluate(
                (int) $cashAdvance->created_by,
                $cashAdvance->branch,
                $cashAdvance->department_id ? (int) $cashAdvance->department_id : null,
            );

            /*
            | Dokumen revisian TIDAK dinilai ulang terhadap batas ini.
            |
            | Batasnya menjaga pintu masuk antrean: dokumen baru tidak boleh
            | masuk sebelum yang lama dipertanggungjawabkan. Dokumen revisian
            | sudah berada di dalam antrean sejak pengajuan pertamanya; yang
            | sedang terjadi adalah perbaikan atas permintaan approver, bukan
            | pengajuan baru.
            |
            | Kalau ikut dinilai, pemohon yang pencairannya bertambah selama
            | dokumennya direvisi akan terjebak: mengajukan ulang ditolak
            | batas, dan membatalkan tidak boleh karena yang diminta approver
            | adalah revisi. Dokumennya berhenti tanpa pintu keluar.
            */
            if (!$pengajuanUlang && $batas['blocked']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $this->pesanBatasFpu(
                        $batas,
                        $this->namaCabang($cashAdvance->branch),
                    ),
                    'data' => [
                        'limit' => $this->ringkasBatasFpu($batas) + [
                            'branch_id' => (string) $cashAdvance->branch,
                            'branch_name' => $this->namaCabang($cashAdvance->branch),
                        ],
                    ],
                ], 422);
            }

            $requesterSignaturePath = $user->signature_path;

            if (blank($requesterSignaturePath)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.submit.signature_missing'),
                ], 422);
            }

            /*
            | Nomor final baru dibentuk di sini supaya deret nomor tidak habis
            | terpakai oleh draft yang batal diajukan.
            */
            if (str_starts_with((string) $cashAdvance->advance_number, 'DRAFT/')) {
                $cashAdvance->advance_number = $numberService->generateFinalNumber($cashAdvance);
            }

            $approvalGenerator->generate($cashAdvance);

            $submittedAt = now();

            /*
            | Revisinya ditutup: potret sesudahnya, daftar perubahannya, dan
            | siapa yang mengajukan ulang ditulis sekaligus. Dipanggil setelah
            | rincian dan lampirannya final, dan sebelum statusnya berpindah,
            | supaya yang terpotret adalah dokumen yang benar-benar diajukan.
            */
            $revisiDitutup = $pengajuanUlang
                ? app(DocumentRevisionService::class)->tutup($cashAdvance, $user)
                : null;

            $cashAdvance->status = CashAdvance::STATUS_IN_PROGRESS;
            $cashAdvance->submitted_by = $user->id;

            /*
            | Tanggal pengajuan pertamanya dipertahankan.
            |
            | Umur dokumen dihitung sejak ia pertama kali masuk antrean, dan
            | revisi tidak membuatnya muda kembali. Kapan tepatnya diajukan
            | ulang tetap tercatat, di resubmitted_at pada riwayat revisinya.
            */
            if (!$pengajuanUlang || $cashAdvance->submitted_at === null) {
                $cashAdvance->submitted_at = $submittedAt;
            }

            /*
            | Tanda tangan pemohon diperbarui, termasuk pada pengajuan ulang:
            | isinya sudah berubah, dan tanda tangan lama menyatakan
            | persetujuan atas angka yang sudah tidak ada lagi.
            */
            $cashAdvance->requester_signed_by = $user->id;
            $cashAdvance->requester_signature_path = $requesterSignaturePath;
            $cashAdvance->requester_signed_at = $submittedAt;

            $cashAdvance->save();

            DB::commit();

            $cashAdvance->refresh();

            try {
                /*
                | Dokumen revisian dikabarkan dengan kalimatnya sendiri.
                |
                | Permintaan persetujuan biasa tidak menyebut apa pun soal
                | revisi, dan approver yang menerimanya akan membacanya
                | sebagai dokumen baru -- lalu menyetujui perubahan yang
                | justru menjadi sebab pengembaliannya tanpa melihatnya.
                | Yang mengembalikan juga dikabari di sini, supaya tahu
                | permintaannya sudah dipenuhi.
                */
                if ($revisiDitutup) {
                    app(RevisionNotifier::class)->diajukanUlang(
                        $cashAdvance,
                        $revisiDitutup,
                        fn($approval) => $notificationService->resolveApproverUsers($approval),
                    );
                } else {
                    $notificationService->notifyApprovalRequest($cashAdvance);
                }
            } catch (\Throwable $notificationError) {
                Log::error('[FPU] Notifikasi approver gagal dibuat', [
                    'cash_advance_id' => $cashAdvance->id,
                    'advance_number' => $cashAdvance->advance_number,
                    'message' => $notificationError->getMessage(),
                ]);
            }

            /*
            | Email dipisah dari notifikasi in-app supaya kegagalan salah satu
            | tidak ikut membatalkan yang lain.
            */
            try {
                $mailService->sendApprovalRequest($cashAdvance);
            } catch (\Throwable $mailError) {
                Log::error('[FPU] Email approver gagal dikirim', [
                    'cash_advance_id' => $cashAdvance->id,
                    'advance_number' => $cashAdvance->advance_number,
                    'message' => $mailError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.submit.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                    'status' => $cashAdvance->status,
                    'submitted_at' => $cashAdvance->submitted_at,
                    'submitted_by' => $cashAdvance->submitted_by,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_messages.submit.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[FPU] Submit error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.submit.failed'),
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
        CashAdvanceApprovalService $approvalService,
        CashAdvanceNotificationService $notificationService,
        CashAdvanceMailService $mailService,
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
                    'message' => __('cash_advance_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $cashAdvance->status)
                !== CashAdvance::STATUS_IN_PROGRESS
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.approve.not_in_progress'),
                ], 422);
            }

            $result = $approvalService->approveCurrentStep(
                $cashAdvance,
                $user,
                $validated['notes'] ?? null,
            );

            DB::commit();

            $cashAdvance->refresh();

            try {
                $notificationService->notifyApprovalStep(
                    $cashAdvance,
                    $user,
                    $result['approval'],
                    $result['has_pending_approval'],
                );

                /*
                | Pemohon hanya diemail saat approval tuntas; tahap tengah cukup
                | lewat notifikasi in-app.
                */
                if ($result['is_final_approved']) {
                    $mailService->sendApprovalStep($cashAdvance, $user, false);

                    /*
                    | Approval tuntas berarti dokumennya berpindah ke meja PIC
                    | penerimaan -- bukan langsung ke Finance. Pemberitahuannya
                    | berada di luar approval flow, jadi penerimanya pemegang
                    | permission penerimaan.
                    */
                    $notificationService->notifyReceiptRequest($cashAdvance);

                    $mailService->sendReceiptRequest($cashAdvance);
                }
            } catch (\Throwable $notifyError) {
                Log::error('[FPU] Notify approval result gagal', [
                    'cash_advance_id' => $cashAdvance->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            if (
                $result['step_completed']
                && $result['has_pending_approval']
                && $result['next_step_order'] !== null
            ) {
                try {
                    $notificationService->notifyApprovalRequest($cashAdvance);

                    $mailService->sendApprovalRequest($cashAdvance);
                } catch (\Throwable $nextApproverError) {
                    Log::error('[FPU] Notify next approver gagal', [
                        'cash_advance_id' => $cashAdvance->id,
                        'next_step_order' => $result['next_step_order'],
                        'message' => $nextApproverError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,

                'message' => $result['is_final_approved']
                    ? __('cash_advance_messages.approve.final_success')
                    : (
                        $result['step_completed']
                        ? __('cash_advance_messages.approve.step_success')
                        : __('cash_advance_messages.approve.waiting_others')
                    ),

                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                    'status' => $cashAdvance->status,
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
                    ?? __('cash_advance_messages.approve.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[FPU] Approve error', [
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.approve.failed'),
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
        CashAdvanceApprovalService $approvalService,
        CashAdvanceNotificationService $notificationService,
        CashAdvanceMailService $mailService,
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
                    'message' => __('cash_advance_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $cashAdvance->status)
                !== CashAdvance::STATUS_IN_PROGRESS
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.reject.not_in_progress'),
                ], 422);
            }

            $approval = $approvalService->rejectCurrentStep(
                $cashAdvance,
                $user,
                $validated['notes'] ?? null,
            );

            DB::commit();

            $cashAdvance->refresh();

            try {
                $notificationService->notifyRejected($cashAdvance, $user);

                $mailService->sendRejected(
                    $cashAdvance,
                    $user,
                    $validated['notes'] ?? null,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[FPU] Notify reject gagal', [
                    'cash_advance_id' => $cashAdvance->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.reject.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                    'status' => $cashAdvance->status,
                    'approval_id' => $approval->id,
                    'rejected_at' => $approval->rejected_at,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_messages.reject.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[FPU] Reject error', [
                'public_id' => $publicId,
                'user_id' => $request->user()?->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.reject.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Kembalikan FPU ke pemohon untuk direvisi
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
    | Yang sudah dicairkan juga tidak lewat sini: uangnya sudah keluar, dan
    | yang tersisa adalah dokumen Realisasi, bukan revisi.
    |--------------------------------------------------------------------------
    */
    public function returnForRevision(
        string $publicId,
        Request $request,
        CashAdvanceApprovalService $approvalService,
        CashAdvanceMailService $mailService,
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
                    'message' => __('cash_advance_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $status = strtoupper((string) $cashAdvance->status);

            if ($status === CashAdvance::STATUS_IN_PROGRESS) {
                $approval = $approvalService->getUserCurrentApproval($cashAdvance, $user, true);

                if (!$approval) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => __('fund_request_messages.return_for_revision.not_active_approver'),
                    ], 403);
                }

                $hasil = $revisionService->kembalikan(
                    document: $cashAdvance,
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

            $cashAdvance->refresh();

            /*
            | Pemohon dikabari di luar transaksi: dokumennya sudah berpindah
            | tangan, dan kabar yang gagal tidak boleh membatalkannya.
            */
            try {
                app(RevisionNotifier::class)->dikembalikan($cashAdvance, $revisi);

                $mailService->sendReturnedForRevision(
                    $cashAdvance,
                    $user,
                    $validated['reason'],
                    (int) $revisi->revision_number,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[FPU] Notifikasi pengembalian gagal', [
                    'cash_advance_id' => $cashAdvance->id,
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
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                    'status' => $cashAdvance->status,
                    'revision_count' => (int) $cashAdvance->revision_count,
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

            Log::error('[FPU] Kembalikan untuk revisi error', [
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
    | Batalkan FPU yang sudah approved
    |--------------------------------------------------------------------------
    | Hanya status APPROVED yang boleh dibatalkan:
    |
    |  - DRAFT           : cukup dihapus, tidak perlu dibatalkan.
    |  - IN PROGRESS     : approver masih bisa menolaknya lewat jalur reject.
    |  - DISBURSED       : dananya sudah keluar dari Finance, penyelesaiannya
    |                      lewat dokumen Realisasi, bukan pembatalan.
    |
    | Selain itu FPU yang realisasinya masih hidup juga ditahan -- realisasinya
    | harus dibatalkan atau ditolak lebih dulu supaya tidak ada dokumen anak
    | yang menggantung pada induk yang sudah batal.
    |--------------------------------------------------------------------------
    */
    public function cancel(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.cancel')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.cancel.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance.cancel" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance.cancel', $cashAdvance, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'FPU tidak ditemukan.',
                ], 404);
            }

            /*
            | Hanya yang BELUM diterima Finance.
            |
            | Begitu berkasnya diterima, dokumennya masuk antrean pembayaran
            | dan sudah punya tanggal yang dijanjikan ke pemohon. Membatalkan
            | dari luar antrean itu membuat janjinya lenyap tanpa ada yang
            | memegang keputusannya -- Finance yang memegang berkasnya justru
            | tidak dilibatkan.
            |
            | Yang terlanjur diterima keliru belum punya jalan mundur; itu
            | lubang yang diketahui dan menunggu aksi "batal terima"
            | tersendiri, bukan dititipkan ke tombol batal pemohon.
            */
            if (strtoupper((string) $cashAdvance->status) !== CashAdvance::STATUS_APPROVED) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.cancel.only_approved'),
                ], 422);
            }

            $activeRealization = $this->findActiveRealization($cashAdvance);

            if ($activeRealization) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => DocumentChainGuard::message(
                        __('document_chain.module.cash_advance'),
                        __('document_chain.module.cash_advance_realization'),
                        $activeRealization,
                        'realization_number',
                    ),
                ], 422);
            }

            $cashAdvance->update([
                'status' => CashAdvance::STATUS_CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_notes' => $this->clean($validated['notes']),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.cancel.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'status' => $cashAdvance->status,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[FPU] Cancel error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.cancel.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Realisasi yang masih mengikat FPU, bila ada.
     *
     * Realisasi yang sudah ditolak atau dibatalkan tidak dihitung -- dokumen
     * itu sudah mati dan tidak lagi menahan induknya.
     */
    private function findActiveRealization(CashAdvance $cashAdvance): ?CashAdvanceRealization
    {
        /*
        | Syaratnya pindah ke App\Support\DocumentChainGuard pada 22 Desember
        | 2026, tanpa mengubah keputusannya: RELEASED_STATUSES berisi
        | REJECTED dan CANCELLED, sama persis dengan DEAD_STATUSES di sana.
        |
        | Konstanta RELEASED_STATUSES SENGAJA dibiarkan di modelnya: ia masih
        | dibaca tempat lain yang bukan soal rantai dokumen.
        */
        $realisasi = DocumentChainGuard::firstLive(
            CashAdvanceRealization::query()->where('cash_advance_id', $cashAdvance->id),
        );

        return $realisasi instanceof CashAdvanceRealization ? $realisasi : null;
    }


    /*
    |--------------------------------------------------------------------------
    | Penolakan di meja Finance
    |--------------------------------------------------------------------------
    | Dokumen yang sudah lolos approval masih bisa ditolak -- oleh PIC Finance,
    | bukan oleh penyetuju. Berada DI LUAR approval flow: yang berwenang adalah
    | pemegang permission cash_advance.finance_reject, dan rantai approval
    | dokumennya sudah tuntas sebelum pintu ini terbuka.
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
    | berpindah. Setelah DISBURSED pintunya tertutup: yang sudah dicairkan
    | tidak ditolak, melainkan ditagih kembali -- dan itu bukan pekerjaan
    | tombol.
    |
    | RANTAI APPROVAL TIDAK DISENTUH.
    |
    | Berbeda dari reject() yang membatalkan step-step yang masih menunggu,
    | di sini tidak ada yang menunggu: approvalnya sudah selesai seluruhnya.
    | Menandai baris-baris itu "dibatalkan" akan menghapus catatan bahwa
    | approvalnya memang pernah terjadi, padahal justru itu yang menjelaskan
    | kenapa dokumen ini sempat sampai ke meja Finance.
    |
    | Aturan yang sama persis berlaku di Claim.
    |--------------------------------------------------------------------------
    */
    public function financeReject(
        string $publicId,
        Request $request,
        CashAdvanceApprovalService $approvalService,
        CashAdvanceNotificationService $notificationService,
        CashAdvanceMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.finance_reject')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.finance_reject.forbidden'),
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

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $status = strtoupper(trim((string) $cashAdvance->status));

            if (!in_array(
                $status,
                [CashAdvance::STATUS_APPROVED, CashAdvance::STATUS_RECEIVED],
                true,
            )) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.finance_reject.wrong_status'),
                ], 422);
            }

            $penahan = $this->penahanRantai($cashAdvance);

            if ($penahan !== null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahan,
                ], 422);
            }

            $approvalService->markCashAdvanceRejected(
                $cashAdvance,
                $user,
                $this->clean($validated['notes']),
            );

            DB::commit();

            $cashAdvance->refresh();

            /*
            | Kabarnya sama persis dengan penolakan approval: yang membacanya
            | pemohon, dan yang perlu ia ketahui sama -- dokumennya ditolak,
            | oleh siapa, dengan alasan apa. Dari mana penolakannya datang
            | adalah urusan dalam, bukan urusan orang yang menunggu uangnya.
            */
            try {
                $notificationService->notifyRejected($cashAdvance, $user);

                $mailService->sendRejected(
                    $cashAdvance,
                    $user,
                    $validated['notes'],
                );
            } catch (\Throwable $notifyError) {
                Log::error('[FPU] Notify finance reject gagal', [
                    'cash_advance_id' => $cashAdvance->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.finance_reject.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'advance_number' => $cashAdvance->advance_number,
                    'status' => $cashAdvance->status,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_messages.finance_reject.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[FPU] Finance reject error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.finance_reject.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Kalimat penolakan bila ada dokumen atas yang masih berdiri -- null bila bebas.
     *
     * Dua rantai diperiksa berurutan: realisasi yang sudah dibuat atas FPU ini,
     * dan Other Payment yang sudah mengangkatnya. Yang pertama ditemukan yang
     * disebut; menyebut keduanya sekaligus tidak menambah tindakan apa pun bagi
     * yang membacanya, sebab ia tetap harus menutup yang satu dulu lalu
     * mencoba lagi.
     */
    private function penahanRantai(CashAdvance $cashAdvance): ?string
    {
        $realisasi = $this->findActiveRealization($cashAdvance);

        if ($realisasi) {
            return DocumentChainGuard::message(
                __('document_chain.module.cash_advance'),
                __('document_chain.module.cash_advance_realization'),
                $realisasi,
                'realization_number',
                'blocked_reject',
            );
        }

        $voucher = DocumentChainGuard::firstLive(
            OtherPaymentDisbursementGuard::vouchersHolding('FPU', (int) $cashAdvance->id),
            'other_payments.status',
        );

        if ($voucher) {
            return DocumentChainGuard::message(
                __('document_chain.module.cash_advance'),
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
    | Export Excel FPU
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
                    'message' => __('cash_advance_messages.user_not_authenticated'),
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
            if (!$user->hasPermission('cash_advance.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.export.forbidden'),
                ], 403);
            }

            $context = $this->resolveViewContext($user);

            /*
            | Scope NONE berarti tidak ada satu pun FPU yang terlihat olehnya,
            | sehingga export pun tidak akan ada isinya.
            */
            if ($context['scope'] === 'NONE') {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.export.forbidden'),
                ], 403);
            }

            $query = CashAdvance::query()
                ->with([
                    /* Kategori ikut dimuat: kolom Kategori Biaya membacanya. */
                    'items.expenseCategory',
                    'items.transactionCategory:id,name',
                    'branchData',
                    'departmentData',
                    'transactionCategory',

                    /* Himpunannya, supaya labelnya tidak menagih satu kueri per baris. */
                    'transactionCategories',
                    'creator',

                    /*
                    | Dipakai untuk kolom referensi Nomor Realisasi. Dokumen yang
                    | belum punya realisasi meninggalkan kolom itu kosong.
                    */
                    'realization',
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
                ->orderByDesc('cash_advances.id')
                ->get();

            $fileName = __('cash_advance_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new CashAdvanceExport($data),
                $fileName,
            );
        } catch (\Throwable $e) {
            Log::error('[FPU] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pencairan oleh Finance
    |--------------------------------------------------------------------------
    | Menandai uang benar-benar sudah keluar. Realisasi hanya boleh dibuat
    | setelah dokumen berada pada status ini.
    |
    | Bukti transfer boleh dilampirkan, boleh juga tidak -- sebagian pencairan
    | tunai memang tidak menghasilkan bukti. Berkasnya disimpan terpisah dari
    | lampiran pengajuan supaya tidak tercampur.
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Penerimaan dokumen
    |--------------------------------------------------------------------------
    | Tahap antara persetujuan dan pencairan. PIC pemegang permission menandai
    | bahwa dokumennya sudah diterima untuk diproses; barulah setelah itu
    | dananya boleh dicairkan.
    |
    | Bentuknya sengaja dibuat sama persis dengan pencairan -- catatan opsional
    | dan lampiran dengan aturan berkas yang sama -- supaya PIC tidak
    | menghadapi dua tata cara berbeda untuk dua tahap yang berurutan.
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Penerimaan dan pencairan banyak FPU sekaligus
    |--------------------------------------------------------------------------
    | Keduanya lumrah dikerjakan berombongan: PIC menerima setumpuk berkas
    | sekaligus, Finance mencairkan sekumpulan dokumen dalam satu proses.
    |
    | Penjagaannya sama persis dengan versi satuan, termasuk batas akses --
    | dokumen di luar wewenang user tidak bisa ikut terbawa hanya karena
    | id-nya dikirim.
    |--------------------------------------------------------------------------
    */
    public function bulkReceive(Request $request): JsonResponse
    {
        return $this->processBulkStage(
            $request,
            permission: 'cash_advance.receive',
            forbiddenKey: 'cash_advance_messages.receive.forbidden',
            fromStatus: CashAdvance::STATUS_APPROVED,
            toStatus: CashAdvance::STATUS_RECEIVED,
            wrongStatusKey: 'cash_advance_messages.receive.only_approved',
            logTag: '[FPU] Bulk receive',
            actorColumn: 'received_by',
            timeColumn: 'received_at',
        );
    }

    public function bulkDisburse(Request $request): JsonResponse
    {
        return $this->processBulkStage(
            $request,
            permission: 'cash_advance.disburse',
            forbiddenKey: 'cash_advance_messages.disburse.forbidden',
            fromStatus: CashAdvance::STATUS_RECEIVED,
            toStatus: CashAdvance::STATUS_DISBURSED,
            wrongStatusKey: 'cash_advance_messages.disburse.only_received',
            logTag: '[FPU] Bulk disburse',
            actorColumn: 'disbursed_by',
            timeColumn: 'disbursed_at',
        );
    }

    /**
     * Inti kedua tindakan massal FPU.
     *
     * Alurnya identik -- yang berbeda hanya permission, status asal dan tujuan,
     * serta kolom pencatat pelakunya. Disatukan supaya aturan status keduanya
     * tidak berpeluang menyimpang seiring waktu.
     */
    private function processBulkStage(
        Request $request,
        string $permission,
        string $forbiddenKey,
        string $fromStatus,
        string $toStatus,
        string $wrongStatusKey,
        string $logTag,
        string $actorColumn,
        string $timeColumn,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission($permission)) {
            return response()->json([
                'success' => false,
                'message' => __($forbiddenKey),
            ], 403);
        }

        $validated = $request->validate($this->bulkDocumentRules());

        $hasil = $this->processBulkDocuments(
            $validated['public_ids'],
            $logTag,
            function (string $publicId) use (
                $user,
                $fromStatus,
                $toStatus,
                $wrongStatusKey,
                $actorColumn,
                $timeColumn,
            ): string {
                $cashAdvance = DB::transaction(function () use (
                    $publicId,
                    $user,
                    $fromStatus,
                    $toStatus,
                    $wrongStatusKey,
                    $actorColumn,
                    $timeColumn,
                ): CashAdvance {
                    $terlihat = $this->findVisibleCashAdvance($publicId, $user);

                    if (!$terlihat) {
                        throw new BulkDocumentActionException('-', __('bulk_action.not_found'));
                    }

                    $terkunci = CashAdvance::query()->lockForUpdate()->find($terlihat->id);

                    if (strtoupper((string) $terkunci->status) !== $fromStatus) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->advance_number,
                            __($wrongStatusKey),
                        );
                    }

                    /* Penjagaan yang sama pada jalur massal -- lihat disburse(). */
                    if ($toStatus === CashAdvance::STATUS_DISBURSED) {
                        $penahan = $this->businessTripBlockingDisbursement($terkunci);

                        if ($penahan) {
                            throw new BulkDocumentActionException(
                                (string) $terkunci->advance_number,
                                $penahan,
                            );
                        }

                        /*
                        | Vouchernya harus sudah terbit -- aturan yang sama
                        | dengan disburse(). Dipasang di sini juga, sebab
                        | penjaga yang hanya ada di jalur satuan adalah
                        | penjaga yang bisa dilewati hanya dengan mencentang
                        | beberapa baris sekaligus.
                        */
                        $penahanVoucher = OtherPaymentDisbursementGuard::blocking(
                            'FPU',
                            (int) $terkunci->id,
                            'cash_advance_messages.disburse.needs_other_payment',
                        );

                        if ($penahanVoucher) {
                            throw new BulkDocumentActionException(
                                (string) $terkunci->advance_number,
                                $penahanVoucher,
                            );
                        }
                    }

                    $sekarang = now();

                    $perubahan = [
                        'status' => $toStatus,
                        $actorColumn => $user->id,
                        $timeColumn => $sekarang,
                    ];

                    /* Jadwal pembayaran hanya lahir pada tahap penerimaan. */
                    if ($toStatus === CashAdvance::STATUS_RECEIVED) {
                        $perubahan['scheduled_payment_date'] = $this->freezePaymentDate(
                            'FPU',
                            $sekarang,
                            $terkunci->transaction_category_id,
                        );
                    }

                    $terkunci->update($perubahan);

                    return $terkunci;
                });

                /*
                | Pemberitahuan menyusul setelah transaksinya selesai, dan
                | kegagalannya tidak membatalkan perubahan yang sudah tercatat.
                */
                try {
                    $notificationService = app(CashAdvanceNotificationService::class);
                    $mailService = app(CashAdvanceMailService::class);

                    if ($toStatus === CashAdvance::STATUS_RECEIVED) {
                        $notificationService->notifyReceived($cashAdvance, $user);
                        $mailService->sendReceived($cashAdvance, $user);

                        /* Giliran Finance dimulai setelah dokumennya diterima. */
                        $notificationService->notifyDisbursementRequest($cashAdvance);
                        $mailService->sendDisbursementRequest($cashAdvance);
                    } else {
                        $notificationService->notifyDisbursed($cashAdvance, $user);
                        $mailService->sendDisbursed($cashAdvance, $user);
                    }
                } catch (\Throwable $notifyError) {
                    Log::error('[FPU] Notify bulk stage gagal', [
                        'cash_advance_id' => $cashAdvance->id,
                        'status' => $toStatus,
                        'message' => $notifyError->getMessage(),
                    ]);
                }

                return (string) $cashAdvance->advance_number;
            },
        );

        return response()->json([
            'success' => $hasil['succeeded'] !== [],
            'message' => $this->bulkResultMessage($hasil),
            'data' => $hasil,
        ], 200);
    }
    public function receive(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.receive')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.receive.forbidden'),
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
            | Nominal hasil pembetulan Finance, bila ada.
            |
            | Boleh tidak dikirim sama sekali: yang tidak memegang izin
            | revisi tetap menerima berkas seperti biasa, dan yang memegangnya
            | pun boleh menutup modalnya tanpa mengubah apa-apa. Wewenang dan
            | kewajiban alasannya diperiksa AmountRevisionService, dan hanya
            | kalau angkanya memang berubah.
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

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (strtoupper((string) $cashAdvance->status) !== CashAdvance::STATUS_APPROVED) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.receive.only_approved'),
                ], 422);
            }

            /*
            | Nominalnya dibetulkan lebih dulu, selagi statusnya masih
            | Approved. Kalau revisinya ditolak -- tanpa izin, atau tanpa
            | alasan -- dokumennya tidak boleh terlanjur tercatat diterima.
            */
            $revisi = app(AmountRevisionService::class)->apply(
                document: $cashAdvance,
                permission: 'cash_advance.revise_amount',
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

            $cashAdvance->update([
                'status' => CashAdvance::STATUS_RECEIVED,
                'received_by' => $user->id,
                'received_at' => $diterimaPada,
                'receipt_notes' => $this->clean($validated['notes'] ?? '') ?: null,
                'scheduled_payment_date' => $this->freezePaymentDate(
                    'FPU',
                    $diterimaPada,
                    $cashAdvance->transaction_category_id,
                ),
            ]);

            $storedPaths = $this->storeAttachments(
                $request,
                $cashAdvance,
                CashAdvanceAttachment::TYPE_RECEIPT,
            );

            DB::commit();

            $cashAdvance->refresh();

            try {
                $notificationService = app(CashAdvanceNotificationService::class);
                $mailService = app(CashAdvanceMailService::class);

                /* Pemohon diberi tahu dokumennya sudah diterima. */
                $notificationService->notifyReceived($cashAdvance, $user);
                $mailService->sendReceived($cashAdvance, $user);

                /*
                | Dan bila nominalnya dibetulkan, itu kabar tersendiri.
                |
                | Tidak dititipkan ke kabar "sudah diterima": yang satu
                | perpindahan status biasa, yang ini memberitahukan bahwa
                | angka yang ia tulis sendiri sudah tidak berlaku. Pemohon yang
                | melewatkannya akan menyusun realisasinya memakai angka lama.
                */
                if ($revisi['changed']) {
                    $notificationService->notifyAmountRevised(
                        $cashAdvance,
                        $user,
                        $revisi['old_total'],
                        $revisi['new_total'],
                    );
                }

                /*
                | Dan giliran Finance dimulai di sini -- bukan lagi sejak
                | approval tuntas.
                */
                $notificationService->notifyDisbursementRequest($cashAdvance);
                $mailService->sendDisbursementRequest($cashAdvance);
            } catch (\Throwable $notifyError) {
                Log::error('[FPU] Notify received gagal', [
                    'cash_advance_id' => $cashAdvance->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.receive.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'status' => $cashAdvance->status,
                    'received_at' => $cashAdvance->received_at,

                    'receipt_attachments' => $this->transformReceiptAttachments(
                        $cashAdvance->load('attachments'),
                    ),
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            $this->cleanupStoredFiles($storedPaths);

            Log::error('[FPU] Receive error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.receive.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }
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
        if (!$user || !$user->hasPermission('cash_advance.unreceive')) {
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

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $hasil = app(ReceiptReversalService::class)->revert(
                document: $cashAdvance,
                approvedStatus: CashAdvance::STATUS_APPROVED,
                receivedStatus: CashAdvance::STATUS_RECEIVED,
                user: $user,
                permission: 'cash_advance.unreceive',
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

            $cashAdvance->refresh();

            /*
            | Pemohon dikabari SESUDAH transaksinya tuntas.
            |
            | Tanggal pembayarannya sudah pernah dikirim ke dia lewat email;
            | sekarang tanggal itu batal. Kalau ia tidak diberi tahu, yang
            | terjadi adalah ia menunggu uang pada hari yang tidak akan
            | pernah datang.
            */
            try {
                app(CashAdvanceNotificationService::class)->notifyReceiptReverted(
                    $cashAdvance,
                    $user,
                    $hasil['scheduled_date'],
                    $validated['notes'],
                );
            } catch (\Throwable $notifyError) {
                Log::error('[FPU] Notify batal terima gagal', [
                    'id' => $cashAdvance->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('fund_request_messages.receipt_reversal.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'status' => $cashAdvance->status,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[FPU] Batal terima gagal', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('fund_request_messages.receipt_reversal.failed'),
            ], 500);
        }
    }

    public function disburse(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance.disburse')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.disburse.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],

            /*
            | Aturan berkasnya sengaja sama persis dengan lampiran pengajuan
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

            $cashAdvance = CashAdvance::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Sejak tahap penerimaan diberlakukan, pencairan tidak lagi
            | langsung menyusul persetujuan: dokumennya harus lebih dulu
            | diterima PIC.
            */
            if (strtoupper((string) $cashAdvance->status) !== CashAdvance::STATUS_RECEIVED) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.disburse.only_received'),
                ], 422);
            }

            /*
            | Perjalanannya harus sudah diizinkan sebelum dananya keluar.
            |
            | FPU boleh berjalan paralel dengan perdin yang diajukan tepat
            | waktu -- tetapi hanya sampai sebelum langkah ini.
            */
            $penahan = $this->businessTripBlockingDisbursement($cashAdvance);

            if ($penahan) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahan,
                ], 422);
            }

            /*
            | VOUCHERNYA HARUS SUDAH TERBIT LEBIH DULU.
            |
            | Other Payment-lah dokumen pencairannya -- yang ditandatangani dan yang
            | dicatat ke Accurate. Menandai FPU cair lebih dulu bukan sekadar
            | membalik urutan: dokumen yang sudah DISBURSED keluar dari daftar
            | yang layak diangkat, jadi vouchernya tidak akan pernah bisa
            | dibuat sementara pembukuan sudah menyatakan uangnya keluar.
            |
            | Keterangan lengkapnya di OtherPaymentDisbursementGuard.
            */
            $penahanVoucher = OtherPaymentDisbursementGuard::blocking(
                'FPU',
                (int) $cashAdvance->id,
                'cash_advance_messages.disburse.needs_other_payment',
            );

            if ($penahanVoucher) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahanVoucher,
                ], 422);
            }

            $cashAdvance->update([
                'status' => CashAdvance::STATUS_DISBURSED,
                'disbursed_by' => $user->id,
                'disbursed_at' => now(),
                'disbursement_notes' => $this->clean($validated['notes'] ?? '') ?: null,
            ]);

            $storedPaths = $this->storeAttachments(
                $request,
                $cashAdvance,
                CashAdvanceAttachment::TYPE_DISBURSEMENT,
            );

            DB::commit();

            $cashAdvance->refresh();

            try {
                app(CashAdvanceNotificationService::class)
                    ->notifyDisbursed($cashAdvance, $user);

                app(CashAdvanceMailService::class)
                    ->sendDisbursed($cashAdvance, $user);
            } catch (\Throwable $notifyError) {
                Log::error('[FPU] Notify disbursed gagal', [
                    'cash_advance_id' => $cashAdvance->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_messages.disburse.success'),
                'data' => [
                    'id' => $cashAdvance->id,
                    'public_id' => $cashAdvance->encrypted_id,
                    'status' => $cashAdvance->status,
                    'disbursed_at' => $cashAdvance->disbursed_at,

                    'disbursement_attachments' => $this->transformDisbursementAttachments(
                        $cashAdvance->load('attachments'),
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

            Log::error('[FPU] Disburse error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.disburse.failed'),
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
    | Cetakan FPU hanya berbahasa Indonesia -- dokumen internal.
    |--------------------------------------------------------------------------
    */
    public function generatePrintUrl(Request $request, string $publicId): JsonResponse
    {
        try {
            $id = (int) Crypt::decryptString($publicId);

            CashAdvance::query()->findOrFail($id);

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
                'fund-request.cash-advance.print-signed',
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
                'message' => __('cash_advance_messages.print.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[FPU] Generate print URL error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.print.url_failed'),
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

            $fpu = CashAdvance::with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'transactionCategory:id,code,name',
                'items.expenseCategory',
                'items.transactionCategory:id,name',
                'creator:id,name',
                'submitter:id,name',
                'receiver:id,name',
                'disburser:id,name',
                'approvals' => function ($query) {
                    $query->orderBy('step_order')->orderBy('id');
                },
            ])->findOrFail($id);

            /*
            | Draft dan dokumen yang masih berjalan belum boleh dicetak:
            | tanda tangan penyetujunya belum lengkap, sehingga hasil cetak
            | bisa disalahpahami sebagai dokumen sah.
            */
            $status = strtoupper(trim((string) $fpu->status));

            if (
                !in_array(
                    $status,
                    [
                        CashAdvance::STATUS_APPROVED,
                        CashAdvance::STATUS_RECEIVED,
                        CashAdvance::STATUS_DISBURSED,
                    ],
                    true,
                )
            ) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_messages.print.not_printable'),
                ], 422);
            }

            $totalAmount = (float) (
                $fpu->total_amount
                ?: $fpu->items->sum(fn($item) => (float) ($item->amount ?? 0))
            );

            /*
            | Lampiran hanya diambil kalau memang diminta. Halaman cetak
            | tanpa lampiran tidak perlu membayar pembacaan berkasnya.
            */
            $attachmentPages = [];
            $attachmentOthers = [];

            if ($request->boolean('with_attachments')) {
                $fpu->loadMissing('attachments');

                $terpilah = app(PrintAttachmentCollector::class)->collect(
                    $fpu->attachments,
                    [
                        'REQUEST' => 'Lampiran Pengajuan',
                        'RECEIPT' => 'Lampiran Penerimaan',
                        'DISBURSEMENT' => 'Bukti Pencairan',
                    ],
                );

                $attachmentPages = app(PrintAttachmentCollector::class)
                    ->paginate($terpilah['images']);

                $attachmentOthers = $terpilah['others'];
            }

            /*
            | Rincian perjalanan dinas dicetak berkelompok menurut
            | kategorinya, mengikuti formulir kertasnya. Null di luar perdin
            | -- di sana rinciannya memang satu daftar bertanggal, dan tidak
            | ada yang perlu diubah.
            */
            $rincianPerdin = $fpu->business_trip_id !== null
                ? app(BusinessTripExpenseBreakdownService::class)->groupedForPrint(
                    FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                    (int) $fpu->id,
                    $fpu->items,
                    'amount',
                )
                : null;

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

                $penahan = $penyusun->tripBlocker($fpu);

                if ($penahan) {
                    return response()->json([
                        'success' => false,
                        'message' => $penahan,
                    ], 422);
                }

                $trip = $penyusun->tripFor($fpu);

                $lampiranTrip = $request->boolean('with_attachments')
                    ? $penyusun->tripAttachments($trip)
                    : ['pages' => [], 'others' => []];

                $pdf = Pdf::loadView('pdf.combined', array_merge(
                    app(BusinessTripController::class)->tripViewData($trip),
                    [
                        'judul' => $fpu->advance_number . ' + ' . $trip->trip_number,
                        'gayaDokumen' => 'cash-advance-styles',
                        'badanDokumen' => 'cash-advance-body',
                        'fpu' => $fpu,
                        'rincianPerdin' => $rincianPerdin,
                        'totalAmount' => $totalAmount,
                        'terbilang' => RupiahWords::of($totalAmount),
                        'requester' => $this->buildRequesterSigner($fpu),
                        'approvers' => $this->buildApproverSigners($fpu),

                        'attachmentPages' => $attachmentPages,
                        'attachmentOthers' => $attachmentOthers,

                        /* Lampiran perdinnya, dipisah dari lampiran dokumen ini. */
                        'tripAttachmentPages' => $lampiranTrip['pages'],
                        'tripAttachmentOthers' => $lampiranTrip['others'],
                    ],
                ))->setPaper('a4', 'portrait');

                return $this->pdfResponse(
                    $pdf->output(),
                    'FPU-' . $this->safeFileName(
                        (string) $fpu->advance_number . '-' . $trip->trip_number,
                        (string) $fpu->id,
                    ),
                );
            }

            $pdf = Pdf::loadView('pdf.cash-advance', [
                'fpu' => $fpu,
                'rincianPerdin' => $rincianPerdin,
                'totalAmount' => $totalAmount,
                'terbilang' => RupiahWords::of($totalAmount),
                'requester' => $this->buildRequesterSigner($fpu),
                'approvers' => $this->buildApproverSigners($fpu),

                'attachmentPages' => $attachmentPages,
                'attachmentOthers' => $attachmentOthers,
            ])->setPaper('a4', 'portrait');

            return $this->pdfResponse(
                $pdf->output(),
                'FPU-' . $this->safeFileName((string) $fpu->advance_number, (string) $fpu->id),
            );
        } catch (DecryptException | ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.print.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[FPU] Print error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_messages.print.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Blok tanda tangan "Dibuat Oleh".
     */
    private function buildRequesterSigner(CashAdvance $fpu): object
    {
        return (object) [
            'name' => $fpu->submitter?->name ?? $fpu->creator?->name ?? '-',
            'signature_file' => $this->signatureFile($fpu->requester_signature_path),
            'signed_at' => $fpu->requester_signed_at ?? $fpu->submitted_at,
        ];
    }

    /**
     * Blok tanda tangan "Disetujui Oleh".
     *
     * Hanya baris yang benar-benar APPROVED yang ikut dicetak; baris SKIPPED
     * pada mode ANY tidak pernah ditandatangani siapa pun.
     */
    private function buildApproverSigners(CashAdvance $fpu)
    {
        return $fpu->approvals
            ->filter(
                fn(CashAdvanceApproval $approval) => strtoupper(trim((string) $approval->status))
                    === CashAdvanceApproval::STATUS_APPROVED,
            )
            ->sortBy(
                fn(CashAdvanceApproval $approval) => sprintf(
                    '%010d-%010d',
                    (int) $approval->step_order,
                    (int) $approval->id,
                ),
            )
            ->map(fn(CashAdvanceApproval $approval) => (object) [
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
            trim((string) ($user->getPermissionScope('cash_advance.view') ?? 'NONE')),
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
                        ? $scopeQuery->where('cash_advances.created_by', $user->id)
                        : $scopeQuery->whereRaw('1 = 0');

                    return;
                }

                if ($scope === 'OWN_DEPARTMENT') {
                    $departmentIds->isEmpty()
                        ? $scopeQuery->whereRaw('1 = 0')
                        : $scopeQuery->whereIn('cash_advances.department_id', $departmentIds->all());

                    return;
                }

                /*
                | OWN_CABANG = cabang sendiri DAN department sendiri.
                |
                | Urutan keluasannya: ALL > OWN_DEPARTMENT (department sendiri
                | di seluruh cabang) > OWN_CABANG > OWN_DATA. Tanpa saringan
                | department, OWN_CABANG memperlihatkan seluruh department di
                | cabang itu -- lebih luas daripada OWN_DEPARTMENT yang
                | mestinya berada di atasnya.
                */
                if ($scope === 'OWN_CABANG') {
                    if ($branchIds->isEmpty() || $departmentIds->isEmpty()) {
                        $scopeQuery->whereRaw('1 = 0');

                        return;
                    }

                    $scopeQuery
                        ->whereIn(
                            'cash_advances.branch',
                            $branchIds->map(fn($id) => (string) $id)->all(),
                        )
                        ->whereIn('cash_advances.department_id', $departmentIds->all());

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
                $visibilityQuery->orWhere('cash_advances.created_by', $user->id);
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
                        'cash_advance_approvals.approver_type',
                        CashAdvanceApproval::APPROVER_TYPE_USER,
                    )
                    ->where('cash_advance_approvals.approver_id', $user->id);
            });

            if ($userRoleIds->isNotEmpty()) {
                $approverQuery->orWhere(function ($roleQuery) use ($userRoleIds) {
                    $roleQuery
                        ->where(
                            'cash_advance_approvals.approver_type',
                            CashAdvanceApproval::APPROVER_TYPE_ROLE,
                        )
                        ->whereIn('cash_advance_approvals.approver_id', $userRoleIds->all());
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
                    $q->where('cash_advances.advance_number', 'ILIKE', $searchLike)
                        ->orWhere('cash_advances.subject', 'ILIKE', $searchLike)
                        ->orWhere('cash_advances.notes', 'ILIKE', $searchLike)
                        ->orWhereHas('departmentData', function ($deptQuery) use ($searchLike) {
                            $deptQuery->where('kode', 'ILIKE', $searchLike)
                                ->orWhere('nama', 'ILIKE', $searchLike);
                        })
                        ->orWhereExists(function ($branchQuery) use ($searchLike) {
                            $branchQuery->select(DB::raw(1))
                                ->from('cabang')
                                ->whereRaw('CAST(cabang.id AS VARCHAR) = cash_advances.branch')
                                ->where(function ($sub) use ($searchLike) {
                                    $sub->where('cabang.nama_cabang', 'ILIKE', $searchLike)
                                        ->orWhere('cabang.inisial_cabang', 'ILIKE', $searchLike);
                                });
                        });
                });
            }
        }

        if ($request->filled('start_date')) {
            $query->whereDate('cash_advances.date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('cash_advances.date', '<=', $request->input('end_date'));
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
            && $request->user()?->hasPermission('cash_advance.disburse')
        ) {
            $query->whereDate(
                'cash_advances.scheduled_payment_date',
                '=',
                $request->input('scheduled_payment_date'),
            );
        }

        if ($request->filled('status')) {
            $status = strtoupper(trim((string) $request->input('status')));

            if ($status !== '' && !in_array($status, ['ALL', 'SEMUA'], true)) {
                $query->where('cash_advances.status', $status);
            }
        }

        if ($request->filled('department_id')) {
            $query->where('cash_advances.department_id', (int) $request->input('department_id'));
        }

        if ($request->filled('branch')) {
            $query->where('cash_advances.branch', (string) $request->input('branch'));
        }

        $this->applyPendingActionFilter($query, $request);
    }

    /*
    |--------------------------------------------------------------------------
    | Filter "butuh aksi"
    |--------------------------------------------------------------------------
    | Menyaring dokumen yang masih menunggu tindakan lanjutan di luar approval.
    | Definisinya disamakan dengan penanda pada daftar supaya angka yang tampil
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

        /*
        | Menunggu diterima PIC: sudah disetujui penuh, belum disentuh tahap
        | penerimaan.
        */
        if ($action === 'NOT_RECEIVED') {
            $query->where('cash_advances.status', CashAdvance::STATUS_APPROVED);

            return;
        }

        /*
        | Menunggu dicairkan: sudah diterima, dananya belum keluar. Sebelum
        | tahap penerimaan ada, penyaring ini menunjuk status APPROVED.
        */
        if ($action === 'NOT_DISBURSED') {
            $query->where('cash_advances.status', CashAdvance::STATUS_RECEIVED);

            return;
        }

        if ($action === 'NOT_REALIZED') {
            $query
                ->where('cash_advances.status', CashAdvance::STATUS_DISBURSED)

                /*
                | "Belum direalisasi" dihitung dari realisasi yang MASIH
                | HIDUP, sama seperti pemilih FPU di modul Realisasi.
                |
                | Yang ditolak atau dibatalkan tidak menggugurkan kewajiban
                | pertanggungjawabannya -- justru sebaliknya. Menghitungnya
                | sebagai "sudah direalisasi" menyembunyikan dokumen yang
                | justru paling perlu dikerjakan ulang.
                */
                ->whereDoesntHave('realization', function ($realizationQuery): void {
                    $realizationQuery->whereNotIn(
                        'cash_advance_realizations.status',
                        CashAdvanceRealization::RELEASED_STATUSES,
                    );
                });
        }
    }

    /**
     * Mengambil dokumen sekaligus memastikan user memang boleh melihatnya.
     */
    private function findVisibleCashAdvance(string $publicId, $user): ?CashAdvance
    {
        $id = Crypt::decryptString($publicId);

        $context = $this->resolveViewContext($user);

        $query = CashAdvance::query()->whereKey($id);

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
    /**
     * Menentukan perdin mana yang ditautkan, sekaligus menjaganya.
     *
     * Empat keadaan:
     *
     *   kategori tidak mewajibkan  -> tautannya dikosongkan, apa pun kiriman
     *                                 layar. FPU biasa tidak boleh menggandeng
     *                                 perdin lewat permintaan buatan.
     *   mewajibkan, tidak dikirim  -> ditolak
     *   mewajibkan, tidak layak    -> ditolak
     *   mewajibkan, layak          -> dipakai
     *
     * @param  int|null  $cashAdvanceId  FPU yang sedang disunting, supaya
     *                                   tautannya sendiri tidak dianggap
     *                                   "sudah dipakai orang lain".
     */
    /**
     * Alasan sebuah FPU belum boleh dicairkan karena perdinnya, bila ada.
     *
     * Mengembalikan null bila tidak ada yang menahan: FPU tanpa tautan perdin,
     * atau perdin yang sudah disetujui.
     *
     * Dua keadaan ditahan, dan pesannya dibedakan karena tindak lanjutnya
     * berbeda jauh:
     *
     *   masih menunggu  -> tunggu manajemen menyetujui perjalanannya
     *   ditolak/batal   -> perjalanannya tidak jadi, FPU-nya ikut dibatalkan
     */
    /**
     * Persetujuan perdin yang PERNAH DIBERIKAN akun ini, per dokumen perdin.
     *
     * Dipakai memberi konteks kepada penyetuju FPU: ia sudah menyetujui
     * perjalanannya, jadi tidak perlu mencari-cari sebelum memutuskan.
     *
     * TIDAK dipakai untuk melewati persetujuan FPU-nya. Yang disetujui pada
     * perdin adalah perjalanannya; formulir perdin tidak memuat nominal sama
     * sekali, sehingga persetujuannya tidak pernah bisa mewakili keputusan
     * yang dasarnya nominal.
     *
     * @param  int[]  $tripIds
     * @return array<int, array{step_order: int, label: string|null, approved_at: string|null}>
     */
    /**
     * Tanggal baris rincian harus berada di dalam periode perjalanannya.
     *
     * Hanya berlaku bila FPU-nya bertaut ke perdin. FPU biasa tidak dibatasi
     * sama sekali -- pengeluarannya tidak terikat periode apa pun.
     *
     * Ditegakkan di sini juga, bukan hanya di kalender: batas yang hanya ada
     * di layar bukan batas.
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
                        __('cash_advance_messages.business_trip.item_date_outside_trip', [
                            'row' => $index + 1,
                            'number' => (string) $trip->trip_number,
                            'from' => $mulai,
                            'to' => $akhir,
                        ]),
                    ],
                ]);
            }
        }
    }

    private function myBusinessTripApprovals($user, array $tripIds): array
    {
        if ($tripIds === []) {
            return [];
        }

        $roleIds = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->pluck('role_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($user->id_role) {
            $roleIds[] = (int) $user->id_role;
        }

        $baris = BusinessTripApproval::query()
            ->whereIn('business_trip_id', $tripIds)
            ->where('status', BusinessTripApproval::STATUS_APPROVED)
            ->where(function ($q) use ($user, $roleIds): void {
                $q->where(function ($perOrang) use ($user): void {
                    $perOrang
                        ->where('approver_type', BusinessTripApproval::APPROVER_TYPE_USER)
                        ->where('approver_id', $user->id);
                });

                if ($roleIds !== []) {
                    $q->orWhere(function ($perRole) use ($roleIds): void {
                        $perRole
                            ->where('approver_type', BusinessTripApproval::APPROVER_TYPE_ROLE)
                            ->whereIn('approver_id', $roleIds);
                    });
                }
            })
            ->orderBy('business_trip_id')
            ->orderBy('step_order')
            ->get(['business_trip_id', 'step_order', 'label', 'approved_at']);

        $hasil = [];

        foreach ($baris as $row) {
            /* Satu saja cukup untuk mengatakan "Anda sudah menyetujuinya". */
            if (isset($hasil[(int) $row->business_trip_id])) {
                continue;
            }

            $hasil[(int) $row->business_trip_id] = [
                'step_order' => (int) $row->step_order,
                'label' => $row->label,
                'approved_at' => optional($row->approved_at)->toIso8601String(),
            ];
        }

        return $hasil;
    }

    private function businessTripBlockingDisbursement(CashAdvance $cashAdvance): ?string
    {
        if (!$cashAdvance->business_trip_id) {
            return null;
        }

        $trip = BusinessTrip::find($cashAdvance->business_trip_id);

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
            ? __('cash_advance_messages.business_trip.trip_not_valid', [
                'number' => (string) $trip->trip_number,
            ])
            : __('cash_advance_messages.business_trip.trip_not_approved', [
                'number' => (string) $trip->trip_number,
            ]);
    }
    /**
     * Apakah keterangan transaksi yang dipilih adalah perjalanan dinas.
     *
     * Dibaca dari kolom requires_business_trip, sumber yang sama yang
     * menentukan wajib tidaknya melampirkan dokumen perdin. Dipakai dua hal
     * yang berbeda -- tautan perdin dan kewajiban lampiran -- dan keduanya
     * harus menjawab dari satu tempat, bukan dua yang bisa berbeda.
     */
    private function isBusinessTripCategory(Request $request): bool
    {
        return (bool) DB::table('fund_request_transaction_categories')
            ->where('id', (int) $request->input('transaction_category_id'))
            ->value('requires_business_trip');
    }

    private function resolveBusinessTripId(
        Request $request,
        $user,
        ?int $cashAdvanceId = null,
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
                    __('cash_advance_messages.business_trip.required'),
                ],
            ]);
        }

        /*
        | Aturan kelayakannya dibaca dari sumber yang sama dengan yang dipakai
        | menyusun pilihan di layar, bukan ditulis ulang di sini.
        */
        $layak = app(BusinessTripController::class)
            ->eligibleQuery((int) $user->id, $cashAdvanceId)
            ->whereKey($tripId)
            ->exists();

        if (!$layak) {
            throw ValidationException::withMessages([
                'business_trip_id' => [
                    __('cash_advance_messages.business_trip.not_eligible'),
                ],
            ]);
        }

        return $tripId;
    }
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
                    __('cash_advance_messages.access_assignment.branch_department_required'),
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
                    __('cash_advance_messages.access_assignment.no_access_branch_department'),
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
                    __('cash_advance_messages.access_assignment.no_access_create'),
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
     * @param  bool  $perdin  Rinciannya berbentuk perjalanan dinas:
     *                        berkategori, berkuantitas, tanpa tanggal.
     */
    /**
     * @param  bool  $bolehKosong  Rinciannya boleh tidak ada sama sekali --
     *                             dipakai FPU perdin yang seluruh kategorinya
     *                             diurus GA, jadi tidak ada yang ditagihkan.
     */
    private function decodeItems(
        mixed $rawItems,
        bool $perdin = false,
        bool $bolehKosong = false,
    ): array {
        $items = json_decode((string) $rawItems, true);

        if (!is_array($items)) {
            $items = [];
        }

        /*
        | Kosongnya harus beralasan. Tanpa satu pun kategori yang ditandai
        | diurus GA, rincian kosong berarti formulir yang belum selesai --
        | bukan dokumen yang memang tidak menagih apa pun.
        */
        if (count($items) === 0 && !$bolehKosong) {
            throw ValidationException::withMessages([
                'items' => [__('cash_advance_messages.items.required')],
            ]);
        }

        $normalized = [];

        foreach ($items as $index => $item) {
            $description = $this->clean($item['description'] ?? '');

            if ($description === '') {
                throw ValidationException::withMessages([
                    'items' => [
                        __('cash_advance_messages.items.description_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            $amount = (float) ($item['amount'] ?? 0);

            /*
            | Pada baris perdin nominalnya tidak diminta di sini: ia dihitung
            | dari qty x harga satuan oleh BusinessTripExpenseBreakdownService,
            | dan angka yang dikirim layar diabaikan sepenuhnya.
            */
            if (!$perdin && $amount <= 0) {
                throw ValidationException::withMessages([
                    'items' => [
                        __('cash_advance_messages.items.amount_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            $date = trim((string) ($item['date'] ?? ''));

            /*
            | Rincian perdin tidak bertanggal. Formulir kertasnya memang
            | tidak berkolom tanggal -- tanggalnya tertulis di dalam nama
            | itemnya sendiri, misalnya "Uang Saku Perdin tgl 1 Oktober".
            |
            | Akibatnya aturan "tanggal rincian harus di dalam periode
            | perdin" tidak lagi berlaku di FPU: tidak ada tanggal untuk
            | diperiksa. Aturan itu tetap hidup di Claim perdin, yang
            | rinciannya masih bertanggal.
            */
            if (!$perdin && $date === '') {
                throw ValidationException::withMessages([
                    'items' => [
                        __('cash_advance_messages.items.date_required', [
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
                | TransactionCategorySetService -- di sini belum diketahui
                | himpunannya.
                |
                | Berlaku pada baris perdin MAUPUN non-perdin: keterangan
                | transaksi bukan bagian dari bentuk rinciannya.
                */
                'transaction_category_id' => $item['transaction_category_id'] ?? null,

                /*
                | Dibawa apa adanya; yang memeriksanya dan menghitung
                | nominalnya adalah BusinessTripExpenseBreakdownService.
                | Kosong pada baris non-perdin.
                */
                'expense_category_id' => $perdin
                    ? ($item['expense_category_id'] ?? null)
                    : null,
                'qty' => $perdin ? ($item['qty'] ?? null) : null,
                'unit_price' => $perdin ? ($item['unit_price'] ?? null) : null,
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
    private function syncItems(CashAdvance $cashAdvance, array $items): array
    {
        $existingIds = CashAdvanceItem::query()
            ->where('cash_advance_id', $cashAdvance->id)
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
                ? CashAdvanceItem::query()->find($id)
                : null;

            if ($row) {
                $row->update([
                    'date' => $item['date'],
                    'description' => $item['description'],
                    'amount' => $item['amount'],
                    'transaction_category_id' => $item['transaction_category_id'] ?? null,
                    'expense_category_id' => $item['expense_category_id'] ?? null,
                    'qty' => $item['qty'] ?? null,
                    'unit_price' => $item['unit_price'] ?? null,
                ]);
            } else {
                $row = CashAdvanceItem::create([
                    'cash_advance_id' => $cashAdvance->id,
                    'date' => $item['date'],
                    'description' => $item['description'],
                    'amount' => $item['amount'],
                    'transaction_category_id' => $item['transaction_category_id'] ?? null,
                    'expense_category_id' => $item['expense_category_id'] ?? null,
                    'qty' => $item['qty'] ?? null,
                    'unit_price' => $item['unit_price'] ?? null,
                ]);
            }

            $itemIdsByIndex[(int) $index] = (int) $row->id;
            $keptIds[] = (int) $row->id;
        }

        $removedIds = array_values(array_diff($existingIds, $keptIds));

        if ($removedIds !== []) {
            $this->purgeItemAttachments($cashAdvance, $removedIds);

            CashAdvanceItem::query()->whereIn('id', $removedIds)->delete();
        }

        return $itemIdsByIndex;
    }

    /**
     * Membuang lampiran dan berkas fisik milik baris yang dihapus.
     *
     * Baris lampirannya dihapus di sini, tidak diserahkan pada cascade foreign
     * key: CashAdvanceItem memakai soft delete, sehingga barisnya sebenarnya
     * masih ada di tabel dan cascade tidak pernah terpicu. Berkas di disk juga
     * tidak ikut terhapus sendiri.
     *
     * @param  array<int, int>  $itemIds
     */
    private function purgeItemAttachments(CashAdvance $cashAdvance, array $itemIds): void
    {
        $attachments = CashAdvanceAttachment::query()
            ->whereIn('cash_advance_item_id', $itemIds)
            ->get();

        foreach ($attachments as $attachment) {
            if ($attachment->filepath && Storage::disk('public')->exists($attachment->filepath)) {
                Storage::disk('public')->delete($attachment->filepath);
            }

            $attachment->delete();
        }

        foreach ($itemIds as $itemId) {
            $folder = "syopv4/uploads/cash_advances/attachments/{$cashAdvance->id}/{$itemId}";

            if (Storage::disk('public')->exists($folder)) {
                Storage::disk('public')->deleteDirectory($folder);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: lampiran
    |--------------------------------------------------------------------------
    */
    /**
     * Menyimpan berkas unggahan menjadi baris lampiran.
     *
     * Dipakai dua jalur: lampiran pengajuan oleh pemohon, dan bukti transfer
     * oleh Finance saat pencairan. Keduanya berbagi tabel yang sama dan
     * dibedakan lewat $attachmentType, sementara berkas fisiknya dipisah ke
     * subfolder masing-masing agar mudah ditelusuri di server.
     */
    private function storeAttachments(
        Request $request,
        CashAdvance $cashAdvance,
        string $attachmentType = CashAdvanceAttachment::TYPE_DISBURSEMENT,
        string $inputName = 'attachments',
        ?int $itemId = null,
    ): array {
        if (!$request->hasFile($inputName)) {
            return [];
        }

        return $this->persistUploadedFiles(
            $request->file($inputName),
            $cashAdvance,
            $attachmentType,
            $itemId,
        );
    }

    /**
     * Menulis berkas unggahan ke disk beserta baris lampirannya.
     *
     * Berkas milik baris rincian masuk ke folder bernomor baris itu, sehingga
     * struktur di server mengikuti struktur dokumennya:
     *
     *   attachments/{cash_advance_id}/{cash_advance_item_id}/
     *
     * Bukti transfer tidak punya baris induk dan tetap di folder dokumen.
     *
     * @param  array<int, \Illuminate\Http\UploadedFile|null>  $files
     */
    private function persistUploadedFiles(
        array $files,
        CashAdvance $cashAdvance,
        string $attachmentType,
        ?int $itemId,
    ): array {
        $storedPaths = [];

        $subfolder = match ($attachmentType) {
            CashAdvanceAttachment::TYPE_DISBURSEMENT => 'disbursements',
            CashAdvanceAttachment::TYPE_RECEIPT => 'receipts',
            default => 'attachments',
        };

        $folder = "syopv4/uploads/cash_advances/{$subfolder}/{$cashAdvance->id}";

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

            $filename = str_replace('/', '-', (string) $cashAdvance->advance_number)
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

            CashAdvanceAttachment::create([
                'cash_advance_id' => $cashAdvance->id,
                'cash_advance_item_id' => $itemId,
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
        CashAdvance $cashAdvance,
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
                    $cashAdvance,
                    CashAdvanceAttachment::TYPE_REQUEST,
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
     * TIDAK berlaku untuk FPU perjalanan dinas. Biaya perjalanan sebagian
     * besar belum punya bukti saat diajukan -- tiket, penginapan, dan
     * transport lokal baru ada kuitansinya setelah perjalanannya berlangsung.
     * Buktinya menyusul di Realisasi, bukan di pengajuan. Mewajibkannya di
     * sini hanya melahirkan lampiran asal ada.
     *
     * @param  array<int, int>  $itemIdsByIndex  nomor urut baris -> id baris
     * @param  array<int, int>  $deletedIds
     *
     * @throws ValidationException
     */
    private function assertEveryLineHasAttachment(
        Request $request,
        array $itemIdsByIndex,
        array $deletedIds,
    ): void {
        if ($this->isBusinessTripCategory($request)) {
            return;
        }

        $grouped = $request->file('line_attachments');
        $grouped = is_array($grouped) ? $grouped : [];

        $errors = [];

        foreach ($itemIdsByIndex as $index => $itemId) {
            $uploaded = collect($grouped[$index] ?? [])
                ->filter(fn($file) => $file && $file->isValid())
                ->count();

            $kept = CashAdvanceAttachment::query()
                ->where('cash_advance_item_id', $itemId)
                ->where('attachment_type', CashAdvanceAttachment::TYPE_REQUEST)
                ->when(
                    $deletedIds !== [],
                    fn($query) => $query->whereNotIn('id', $deletedIds),
                )
                ->count();

            if ($uploaded + $kept < 1) {
                $errors["line_attachments.{$index}"] = [
                    __('cash_advance_messages.items.attachment_required', [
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

    private function deleteRequestedAttachments(Request $request, CashAdvance $cashAdvance): void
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
        $attachments = CashAdvanceAttachment::query()
            ->where('cash_advance_id', $cashAdvance->id)
            ->where('attachment_type', CashAdvanceAttachment::TYPE_REQUEST)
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
    /**
     * @param  array{step_order: int, label: string|null, approved_at: string|null}|null  $myTripApproval
     */
    private function transformDetail(
        CashAdvance $cashAdvance,
        ?CashAdvanceApproval $currentApproval,
        ?array $myTripApproval = null,
    ): array {
        return [
            'id' => $cashAdvance->id,
            'public_id' => $cashAdvance->encrypted_id,
            'advance_number' => $cashAdvance->advance_number,
            'date' => optional($cashAdvance->date)->toDateString(),
            'subject' => $cashAdvance->subject,

            'transaction_category_id' => $cashAdvance->transaction_category_id,
            'transaction_category' => $cashAdvance->transactionCategory?->name,
            'request_type' => $cashAdvance->request_type,

            /*
            | Himpunan keterangan transaksinya, berikut nama -- modal detail
            | menampilkan nama, bukan id. Dikirim walau berisi satu: yang
            | membacanya tidak perlu tahu kapan himpunan itu lebih panjang.
            */
            'transaction_categories' => $cashAdvance->transactionCategories()
                ->orderBy('sort_order')
                ->orderBy('fund_request_transaction_categories.id')
                ->get(['fund_request_transaction_categories.id', 'name'])
                ->map(fn ($satu): array => [
                    'id' => (int) $satu->id,
                    'name' => (string) $satu->name,
                ])
                ->all(),

            /*
            | Perjalanan dinas yang mendasari FPU ini.
            |
            | Dibawa sampai ke detail, bukan hanya ke kotak konfirmasi Approve:
            | detail inilah yang dibaca sebelum memutuskan. Isinya konteks --
            | perdin tidak memuat nominal, jadi persetujuan perjalanan tidak
            | pernah bisa mewakili persetujuan jumlah uangnya.
            */
            'business_trip' => $cashAdvance->businessTrip
                ? array_merge(
                    /*
                    | Bentuknya sama persis dengan baris di halaman perdin,
                    | disusun penyaji yang sama, supaya modal rinciannya bisa
                    | memakai komponen yang sama -- bukan salinan yang lambat
                    | laun berbeda.
                    */
                    BusinessTripPresenter::row($cashAdvance->businessTrip),
                    [
                        /* Persetujuan perjalanan yang pernah diberikan pembacanya. */
                        'my_approval' => $myTripApproval,

                        /*
                        | Kalau perjalanannya belum disetujui, dananya memang
                        | belum bisa cair. Disebut apa adanya supaya penyetuju
                        | FPU tahu keadaannya, bukan menemukannya saat
                        | pencairan ditahan.
                        */
                        'disbursement_block' => $this->businessTripBlockingDisbursement($cashAdvance),
                    ],
                )
                : null,

            'branch' => $cashAdvance->branchData?->nama_cabang ?? '-',
            'branch_id' => $cashAdvance->branch,

            'department' => $cashAdvance->departmentData?->kode ?? '-',
            'department_name' => $cashAdvance->departmentData?->nama ?? '-',
            'department_id' => $cashAdvance->department_id,

            'total_amount' => (float) $cashAdvance->total_amount,

            /*
            | Total yang diajukan pemohon, terisi hanya bila Finance pernah
            | membetulkannya. Null berarti angkanya apa adanya -- bukan nol,
            | dan bukan salinan dari total_amount.
            */
            'original_total_amount' => $cashAdvance->original_total_amount !== null
                ? (float) $cashAdvance->original_total_amount
                : null,
            'amount_revision_notes' => $cashAdvance->amount_revision_notes,
            'notes' => $cashAdvance->notes,
            'status' => $cashAdvance->status,

            'can_approve' => $currentApproval !== null,
            'approval_id' => $currentApproval?->id,
            'approval_step_order' => $currentApproval
                ? (int) $currentApproval->step_order
                : null,
            'approval_label' => $currentApproval?->label,

            /*
            | Riwayat revisinya, terbaru lebih dulu.
            |
            | Seluruhnya dikirim, bukan hanya yang terakhir: yang membaca
            | dokumen yang bolak-balik tiga kali perlu melihat ketiganya
            | untuk mengerti apa yang sebenarnya diperdebatkan.
            |
            | revision_open terisi hanya selama dokumennya di tangan pemohon.
            | Itulah yang dibaca layar pemohon untuk menampilkan alasannya,
            | dan dipisahkan supaya layarnya tidak perlu menebak mana di
            | antara riwayatnya yang masih berlaku.
            */
            'revision_count' => (int) ($cashAdvance->revision_count ?? 0),
            'revisions' => app(DocumentRevisionService::class)->riwayat($cashAdvance),
            'revision_open' => ($terbuka = $cashAdvance->openRevision())
                ? app(DocumentRevisionService::class)->sajikan($terbuka)
                : null,

            'created_at' => $cashAdvance->created_at,
            'created_by' => $cashAdvance->created_by,
            'created_by_name' => $cashAdvance->creator?->name,

            'submitted_at' => $cashAdvance->submitted_at,
            'submitted_by_name' => $cashAdvance->submitter?->name,
            'requester_signature_path' => $cashAdvance->requester_signature_path,

            'final_approved_at' => $cashAdvance->final_approved_at,
            'final_approved_by_name' => $cashAdvance->finalApprover?->name,

            'rejected_at' => $cashAdvance->rejected_at,
            'rejected_by_name' => $cashAdvance->rejecter?->name,
            'rejection_notes' => $cashAdvance->rejection_notes,

            'cancelled_at' => $cashAdvance->cancelled_at,
            'cancelled_by_name' => $cashAdvance->canceller?->name,
            'cancellation_notes' => $cashAdvance->cancellation_notes,

            'received_at' => $cashAdvance->received_at,
            'scheduled_payment_date' => $cashAdvance->scheduled_payment_date,
            'payment_timing' => $this->paymentTiming(
                $cashAdvance->scheduled_payment_date,
                $cashAdvance->disbursed_at,
            ),
            'received_by_name' => $cashAdvance->receiver?->name,
            'receipt_notes' => $cashAdvance->receipt_notes,

            'disbursed_at' => $cashAdvance->disbursed_at,
            'disbursed_by_name' => $cashAdvance->disburser?->name,
            'disbursement_notes' => $cashAdvance->disbursement_notes,

            /*
            | Dipakai detail untuk menandai FPU yang dananya sudah keluar tetapi
            | belum dipertanggungjawabkan. Dihitung dari relasi, bukan disimpan,
            | supaya tidak pernah basi.
            */
            'has_realization' => $cashAdvance->realization()
                ->whereNotIn('status', CashAdvanceRealization::RELEASED_STATUSES)
                ->exists(),

            'items' => $this->transformItems($cashAdvance),

            /*
            | Kategori yang ditandai diurus GA. Ia tidak punya baris -- itulah
            | yang dijelaskannya -- jadi tanpa dikirim terpisah ia hilang sama
            | sekali dari detail, dan FPU yang seluruhnya diurus GA terbaca
            | sebagai FPU yang rinciannya belum diisi.
            */
            'arranged_categories' => $cashAdvance->business_trip_id !== null
                ? collect(app(BusinessTripExpenseBreakdownService::class)->groupedForPrint(
                    FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                    (int) $cashAdvance->id,
                    [],
                    'amount',
                ))

                    /*
                    | Nama BERIKUT catatannya, bukan nama saja.
                    |
                    | Catatan pemohon tidak punya tempat lain untuk muncul:
                    | kategori yang diurus GA tidak punya baris rincian, jadi
                    | tidak ada kolom keterangan yang bisa ditumpanginya.
                    */
                    ->map(fn (array $kelompok): array => [
                        'name' => $kelompok['name'],
                        'notes' => $kelompok['notes'] ?? null,
                    ])
                    ->values()
                    ->all()
                : [],

            'attachments' => $this->transformAttachments($cashAdvance),

            /*
            | Berkas dari PIC saat menandai dokumen diterima, dan bukti
            | transfer dari Finance saat mencairkan. Keduanya dipisah dari
            | 'attachments' supaya form sunting pemohon tidak menganggapnya
            | berkas miliknya.
            */
            'receipt_attachments' => $this->transformReceiptAttachments($cashAdvance),
            'disbursement_attachments' => $this->transformDisbursementAttachments($cashAdvance),

            'approvals' => $cashAdvance->approvals
                ->map(fn(CashAdvanceApproval $approval): array => [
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

    private function transformItems(CashAdvance $cashAdvance)
    {
        /*
        | Lampiran dikelompokkan sekali di sini, bukan diambil per baris,
        | supaya jumlah baris rincian tidak berubah menjadi jumlah query.
        */
        $attachmentsByItem = $cashAdvance->attachments
            ->filter(
                fn(CashAdvanceAttachment $attachment): bool =>
                strtoupper(trim((string) $attachment->attachment_type))
                    === CashAdvanceAttachment::TYPE_REQUEST
                && $attachment->cash_advance_item_id !== null,
            )
            ->groupBy('cash_advance_item_id');

        return $cashAdvance->items
            ->map(fn(CashAdvanceItem $item): array => [
                'id' => $item->id,
                'date' => optional($item->date)->toDateString(),
                'description' => $item->description,
                'amount' => (float) $item->amount,

                /*
                | Rincian berkategori, hanya pada dokumen perjalanan dinas.
                | Null di tempat lain -- di sana rinciannya memang tidak
                | dikelompokkan dan tidak berkuantitas.
                */
                'expense_category_id' => $item->expense_category_id,
                'expense_category_name' => $item->relationLoaded('expenseCategory')
                    ? optional($item->expenseCategory)->name
                    : null,

                /*
                | Keterangan transaksi barisnya. Bukan expense_category di atas:
                | yang ini Telpon atau Perjalanan Dinas, yang itu Tiket atau
                | Penginapan.
                |
                | null berarti baris lama yang ikut keterangan headernya, bukan
                | belum diisi -- yang menampilkannya memang harus jatuh ke sana.
                */
                'transaction_category_id' => $item->transaction_category_id,
                'transaction_category_name' => $item->relationLoaded('transactionCategory')
                    ? optional($item->transactionCategory)->name
                    : null,
                'qty' => $item->qty !== null ? (float) $item->qty : null,
                'unit_price' => $item->unit_price !== null ? (float) $item->unit_price : null,

                /*
                | Nominal yang diajukan pemohon, terisi hanya bila Finance
                | pernah membetulkannya. Null berarti angkanya apa adanya --
                | bukan nol, dan bukan salinan dari amount.
                */
                'original_amount' => $item->original_amount !== null
                    ? (float) $item->original_amount
                    : null,

                'attachments' => collect($attachmentsByItem->get($item->id, []))
                    ->map(fn(CashAdvanceAttachment $attachment): array => [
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
    private function transformAttachments(CashAdvance $cashAdvance)
    {
        return $this->mapAttachments(
            $cashAdvance,
            CashAdvanceAttachment::TYPE_REQUEST,
            documentLevelOnly: true,
        );
    }

    /** Berkas yang dilampirkan PIC saat menandai dokumen diterima. */
    private function transformReceiptAttachments(CashAdvance $cashAdvance)
    {
        return $this->mapAttachments(
            $cashAdvance,
            CashAdvanceAttachment::TYPE_RECEIPT,
        );
    }

    /** Bukti transfer yang dilampirkan Finance saat pencairan. */
    private function transformDisbursementAttachments(CashAdvance $cashAdvance)
    {
        return $this->mapAttachments(
            $cashAdvance,
            CashAdvanceAttachment::TYPE_DISBURSEMENT,
        );
    }

    private function mapAttachments(
        CashAdvance $cashAdvance,
        string $attachmentType,
        bool $documentLevelOnly = false,
    ) {
        return $cashAdvance->attachments
            ->filter(
                fn(CashAdvanceAttachment $attachment): bool =>
                strtoupper(trim((string) $attachment->attachment_type)) === $attachmentType
                && (!$documentLevelOnly || $attachment->cash_advance_item_id === null),
            )
            ->map(fn(CashAdvanceAttachment $attachment): array => [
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
            'can_disburse' => false,
            'can_finance_reject' => false,
            'can_revise_amount' => false,
            'can_unreceive' => false,
            'can_create_realization' => false,
        ];
    }
}
