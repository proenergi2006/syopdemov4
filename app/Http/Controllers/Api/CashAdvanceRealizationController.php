<?php

namespace App\Http\Controllers\Api;

use App\Exports\CashAdvanceRealizationExport;
use App\Support\ModuleApproverCheck;
use App\Exceptions\BulkDocumentActionException;
use App\Http\Controllers\Concerns\ProcessesBulkDocumentAction;
use App\Http\Controllers\Concerns\SchedulesPayment;
use App\Http\Controllers\Controller;
use App\Support\DocumentActionScope;
use App\Support\LineAttachment;
use App\Support\UserHomeAccess;
use App\Services\FundRequest\CombinedPrintComposer;
use App\Http\Controllers\Api\BusinessTripController;
use App\Services\FundRequest\PrintAttachmentCollector;
use App\Services\FundRequest\ReceiptReversalService;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\RevisionNotifier;
use App\Models\FundRequestRevision;
use App\Models\CashAdvance;
use App\Models\CashAdvanceAttachment;
use App\Models\FundRequestArrangedCategory;
use App\Services\FundRequest\BusinessTripExpenseBreakdownService;
use App\Services\FundRequest\TransactionCategorySetService;
use App\Models\CashAdvanceRealization;
use App\Models\CashAdvanceRealizationApproval;
use App\Models\CashAdvanceRealizationAttachment;
use App\Models\CashAdvanceRealizationFinanceLog;
use App\Models\CashAdvanceRealizationItem;
use App\Models\CashAdvanceRealizationReturnDeclaration;
use App\Models\User;
use App\Services\FundRequest\Realization\CashAdvanceRealizationApprovalGeneratorService;
use App\Services\FundRequest\Realization\CashAdvanceRealizationApprovalService;
use App\Services\FundRequest\Realization\CashAdvanceRealizationMailService;
use App\Services\FundRequest\Realization\CashAdvanceRealizationNotificationService;
use App\Services\FundRequest\Realization\CashAdvanceRealizationNumberService;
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
| Realisasi FPU
|--------------------------------------------------------------------------
| Pertanggungjawaban atas uang yang sudah dicairkan lewat FPU.
|
|   DRAFT -> IN PROGRESS -> APPROVED -> SETTLED
|                        \-> REJECTED
|             (APPROVED) \-> CANCELLED
|
| Hanya bisa dibuat dari FPU berstatus DISBURSED, dan satu FPU hanya boleh
| punya satu realisasi yang hidup.
|--------------------------------------------------------------------------
*/
class CashAdvanceRealizationController extends Controller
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

    private const PERMISSION_PREFIX = 'cash_advance_realization';

    /*
    |--------------------------------------------------------------------------
    | Daftar
    |--------------------------------------------------------------------------
    */
    public function index(
        Request $request,
        CashAdvanceRealizationApprovalService $approvalService,
    ): JsonResponse {
        $user = $request->user();

        $perPage = (int) $request->input('per_page', 10);
        $perPage = $perPage > 0 ? $perPage : 10;

        try {
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.user_not_authenticated'),
                    'data' => [],
                    'meta' => $this->emptyMeta($perPage),
                    'abilities' => $this->emptyAbilities(),
                ], 401);
            }

            $context = $this->resolveViewContext($user);

            $canSubmit = $user->hasPermission(self::PERMISSION_PREFIX . '.submit');

            /*
            | Dipisah dari $abilities karena closure pembentuk baris di bawah
            | tidak menangkapnya -- sama seperti $canSubmit. Satu panggilan
            | izin untuk seluruh halaman, bukan satu per baris.
            */
            $canFinanceReturn = $user->hasPermission(self::PERMISSION_PREFIX . '.finance_return');

            $abilities = [
                /*
                | Berdiri di rantai approval modul ini.
                |
                | Penentu tampil tidaknya saringan "hanya yang menunggu approval
                | saya". Bagi yang tidak pernah menyetujui apa pun di sini,
                | saringan itu hanya tombol yang selalu mengosongkan daftar --
                | dan yang menyalakannya akan mengira datanya hilang.
                */
                'is_approver' => ModuleApproverCheck::isApprover($user, 'cash_advance_realization_approvals'),

                'can_view' => $user->hasPermission(self::PERMISSION_PREFIX . '.view'),
                'view_scope' => $context['scope'],
                'can_create' => $user->hasPermission(self::PERMISSION_PREFIX . '.create'),
                'can_update' => $user->hasPermission(self::PERMISSION_PREFIX . '.update'),
                'can_submit' => $canSubmit,
                'can_delete' => $user->hasPermission(self::PERMISSION_PREFIX . '.delete'),
                'can_cancel' => $user->hasPermission(self::PERMISSION_PREFIX . '.cancel'),

                /*
                | Penerimaan mendahului penyelesaian: berkasnya diterima dulu, baru
                | uangnya berpindah.
                */
                'can_receive' => $user->hasPermission(self::PERMISSION_PREFIX . '.receive'),

                /*
                | Mengembalikan dokumen ke pemohon DARI meja Finance.
                |
                | Berdiri sendiri, bukan turunan .receive: yang menerima
                | berkas belum tentu yang berhak memutuskan isinya perlu
                | diperbaiki, dan sebaliknya. Keputusan per barisnya ada
                | pada can_finance_return di tiap baris daftar.
                */
                'can_finance_return' => $canFinanceReturn,

                /*
                | Dua wewenang terpisah mengikuti arah perpindahan uangnya.
                */
                /* Memeriksa lalu meneruskannya ke pembayaran kekurangan. */
                'can_verify' => $user->hasPermission(self::PERMISSION_PREFIX . '.verify'),
                'can_return' => $user->hasPermission(self::PERMISSION_PREFIX . '.return'),
                'can_reimburse' => $user->hasPermission(self::PERMISSION_PREFIX . '.reimburse'),

                /*
                | Tiga izin tersendiri, bukan turunan dari .receive.
                |
                | Mengonfirmasi menutup dokumen, menolak melemparkannya
                | kembali ke pemohon, dan approve tanpa selisih menutup
                | dokumen yang tidak pernah melibatkan perpindahan uang.
                | Ketiganya penilaian yang berbeda dari sekadar menerima
                | berkas, jadi mejanya bisa dipisahkan lewat matriks tanpa
                | menyentuh kode.
                */
                'can_confirm_return' => $user->hasPermission(self::PERMISSION_PREFIX . '.confirm_return'),
                'can_reject_return' => $user->hasPermission(self::PERMISSION_PREFIX . '.reject_return'),
                'can_finalize' => $user->hasPermission(self::PERMISSION_PREFIX . '.finalize'),

                /*
                | Satu tombol Approve, tiga izin di belakangnya.
                |
                | Yang dikirim ke layar hanya "boleh menekan atau tidak" --
                | cabang mana yang berlaku ditentukan per baris, sebab satu
                | orang bisa berwenang pada satu cabang dan tidak pada cabang
                | lain. Lihat can_finance_approve pada tiap baris daftarnya.
                */
                'can_finance_approve' => $user->hasPermission(self::PERMISSION_PREFIX . '.confirm_return')
                    || $user->hasPermission(self::PERMISSION_PREFIX . '.verify')
                    || $user->hasPermission(self::PERMISSION_PREFIX . '.finalize'),
            ];

            $query = CashAdvanceRealization::query()
                ->withCount('attachments')
                ->with([
                    'cashAdvance:id,advance_number,business_trip_id',
                    'cashAdvance.businessTrip:id,trip_number,status',
                    'branchData',
                    'departmentData',
                    'transactionCategory',
                    'approvals' => function ($approvalQuery) {
                        $approvalQuery->orderBy('step_order')->orderBy('id');
                    },
                ]);

            /*
            |------------------------------------------------------------------
            | Meja Finance hanya melihat yang sudah sampai ke mejanya
            |------------------------------------------------------------------
            | Pemegang izin terima dokumen mengerjakan SATU tahap saja, dan
            | tahap itu baru dimulai setelah seluruh approval tuntas. Dokumen
            | yang masih draft, sedang berjalan, butuh revisi, ditolak, atau
            | dibatalkan tidak pernah menjadi pekerjaannya -- menampilkannya
            | hanya membuat ia menyaring sendiri daftar yang seharusnya sudah
            | tersaring.
            |
            | Disaring di sini, bukan di layar: daftar yang disaring di layar
            | tetap mengirim seluruh barisnya, sehingga halamannya bisa berisi
            | lima baris padahal penomorannya menyebut lima puluh.
            |
            | HANYA bagi pemegang izinnya. Pemohon dan approver tetap melihat
            | seluruh dokumennya, termasuk yang masih draft -- di sanalah
            | justru hidup mereka.
            */
            if ($abilities['can_receive']) {
                $query->where(
                    'cash_advance_realizations.status',
                    CashAdvanceRealization::STATUS_APPROVED,
                );
            }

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
                    ->where(
                        'cash_advance_realizations.status',
                        CashAdvanceRealization::STATUS_IN_PROGRESS,
                    )
                    ->whereHas('approvals', function ($approvalQuery) use ($context, $user) {
                        $approvalQuery->where(
                            'cash_advance_realization_approvals.status',
                            CashAdvanceRealizationApproval::STATUS_WAITING,
                        );

                        $this->applyApproverMatch($approvalQuery, $user, $context['userRoleIds']);
                    });
            }

            $this->applyListFilters($query, $request);

            $query->withExists([
                'approvals as is_waiting_my_approval' => function ($approvalQuery) use (
                    $context,
                    $user,
                ) {
                    $approvalQuery
                        ->whereRaw(
                            'cash_advance_realizations.status = ?',
                            [CashAdvanceRealization::STATUS_IN_PROGRESS],
                        )
                        ->where(
                            'cash_advance_realization_approvals.status',
                            CashAdvanceRealizationApproval::STATUS_WAITING,
                        );

                    $this->applyApproverMatch($approvalQuery, $user, $context['userRoleIds']);
                },
            ]);

            $records = $query
                ->orderByDesc('is_waiting_my_approval')
                ->orderByDesc('cash_advance_realizations.id')
                ->paginate($perPage);

            $records->through(
                function (CashAdvanceRealization $realization) use (
                    $user,
                    $approvalService,
                    $canSubmit,
                    $canFinanceReturn,
                ): array {
                    $status = strtoupper(trim((string) $realization->status));

                    $isCreator = (int) $realization->created_by === (int) $user->id;

                    $isSameDepartment = (
                        $user->departemen_id !== null
                        && (int) $realization->department_id === (int) $user->departemen_id
                    );

                    /*
                    | Draft dan dokumen revisian sama-sama bisa diajukan,
                    | oleh orang yang sama: pembuatnya atau rekan satu
                    | departmentnya.
                    */
                    $rowCanSubmit = (
                        $canSubmit
                        && in_array(
                            $status,
                            [
                                CashAdvanceRealization::STATUS_DRAFT,
                                CashAdvanceRealization::STATUS_NEED_REVISION,
                            ],
                            true,
                        )
                        && ($isCreator || $isSameDepartment)
                    );

                    $currentApproval = $realization->approvals->first(
                        fn(CashAdvanceRealizationApproval $approval): bool =>
                        strtoupper((string) $approval->status)
                            === CashAdvanceRealizationApproval::STATUS_WAITING
                            && !$approvalService->isRequester($realization, $user)
                            && $approvalService->userCanApprove($approval, $user),
                    );

                    return [
                        'id' => $realization->id,
                        'public_id' => $realization->encrypted_id,
                        'realization_number' => $realization->realization_number,
                        'date' => optional($realization->date)->toDateString(),

                        'cash_advance_id' => $realization->cash_advance_id,
                        'advance_number' => $realization->cashAdvance?->advance_number,

                        /*
                        | Perdinnya diwarisi dari FPU induknya, bukan disimpan
                        | sendiri. Penentu boleh tidaknya cetakan digabung.
                        */
                        'business_trip_number' => $realization->cashAdvance?->businessTrip?->trip_number,
                        'business_trip_status' => $realization->cashAdvance?->businessTrip?->status,

                        'branch' => $realization->branchData?->nama_cabang ?? '-',
                        'department' => $realization->departmentData?->kode ?? '-',
                        'transaction_category' => $realization->transactionCategory?->name,

                        'total_advance_amount' => (float) $realization->total_advance_amount,
                        'total_realization_amount' => (float) $realization->total_realization_amount,
                        'difference_amount' => (float) $realization->difference_amount,
                        'difference_type' => $realization->difference_type,

                        'status' => $realization->status,

                        /*
                        | Status proses Finance -- INILAH yang digambar daftarnya.
                        |
                        | Status approval sengaja tidak lagi ditampilkan di
                        | sana: yang mengerjakan tahap Finance tidak perlu
                        | ikut memikul enam nama status yang bukan
                        | urusannya. Perjalanan approval tetap utuh dan bisa
                        | dibaca di modal detail.
                        |
                        | Kosong berarti dokumennya belum sampai ke Finance --
                        | masih draft, berjalan, atau butuh revisi.
                        */
                        'finance_status' => $realization->finance_status,

                        /*
                        | Pemohon sudah mengunggah bukti pengembaliannya.
                        |
                        | Penentu dua hal sekaligus: tombol pemohon hilang
                        | sesudah ia mengunggah, dan tombol terima Finance
                        | baru muncul sesudah buktinya ada.
                        */
                        'return_declared' => $realization->return_declared_at !== null,

                        /* Sudah diteruskan ke meja pembayar. Penentu tombol Teruskan. */
                        'verified_at' => $realization->verified_at,

                        /*
                        | Boleh menekan Approve pada baris INI.
                        |
                        | Izinnya berbeda menurut arah uangnya, jadi tidak
                        | bisa dijawab sekali untuk seluruh daftar: satu
                        | orang bisa berwenang menyetujui uang yang masuk
                        | tetapi tidak yang keluar.
                        */
                        'can_finance_approve' => $this->bolehApproveFinance($user, $realization),

                        /*
                        | Boleh mengembalikan baris INI ke pemohon dari meja
                        | Finance.
                        |
                        | Syaratnya disalin dari financeReturn() dan harus
                        | tetap sama persis dengannya: tombol yang muncul di
                        | luar jendelanya akan dijawab "tahapnya tidak
                        | sesuai" setelah alasannya diketik, dan yang
                        | membacanya menyimpulkan sistemnya rusak, bukan
                        | dirinya salah waktu.
                        */
                        'can_finance_return' => $canFinanceReturn
                            && strtoupper((string) $realization->status) === CashAdvanceRealization::STATUS_APPROVED
                            && in_array(
                                strtoupper(trim((string) $realization->finance_status)),
                                [
                                    CashAdvanceRealization::FINANCE_WAITING,
                                    CashAdvanceRealization::FINANCE_ON_CHECKING,
                                ],
                                true,
                            ),

                        /*
                        | Jumlah lampiran, dipakai layar untuk menentukan perlu tidaknya
                        | bertanya "gabungkan lampiran ke dalam cetakan?". Dokumen tanpa
                        | lampiran tidak semestinya ditanyai.
                        */
                        'attachment_count' => (int) ($realization->attachments_count ?? 0),

                        'can_submit' => $rowCanSubmit,
                        'can_approve' => $currentApproval !== null,
                        'approval_label' => $currentApproval?->label,

                        /*
                        | Penentu tombol "Kembalikan Sisa Dana". Izinnya saja
                        | tidak cukup: yang memegang uangnya hanya pemohon,
                        | dan tanpa penanda ini layar akan menawarkan tombol
                        | itu pada dokumen orang lain -- lalu servernya yang
                        | menolak, sesudah formulirnya diisi.
                        */
                        'is_requester' => $this->isRequesterOf($realization, $user),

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
                        | yang dipakai cancel(), bukan aturan tiruan: dua
                        | aturan yang berdiri sendiri-sendiri pada akhirnya
                        | akan berselisih, dan yang berselisih di sini
                        | memunculkan kembali tombol yang baru saja
                        | disembunyikan.
                        */
                        'can_cancel' => DocumentActionScope::allows(
                            $user,
                            self::PERMISSION_PREFIX . '.cancel',
                            $realization,
                            [
                                'branch' => 'branch',
                                'department' => 'department_id',
                                'owner' => 'created_by',
                            ],
                        ),

                        /*
                        | Penanda revisi untuk daftar. Inilah satu-satunya
                        | hal yang memberi tahu approver bahwa yang akan ia
                        | setujui pernah dikembalikan.
                        */
                        'revision_count' => (int) ($realization->revision_count ?? 0),

                        'created_at' => $realization->created_at,
                        'created_by' => $realization->created_by,
                        'received_at' => $realization->received_at,
                        'scheduled_payment_date' => $realization->scheduled_payment_date,
                        'payment_timing' => $this->paymentTiming(
                            $realization->scheduled_payment_date,
                            $realization->settled_at,
                        ),
                        'settled_at' => $realization->settled_at,
                    ];
                },
            );

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.index.loaded'),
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
            Log::error('[Realisasi FPU] Index error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'user_id' => $user?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.index.load_failed'),
                'data' => [],
                'meta' => $this->emptyMeta($perPage),
                'abilities' => $this->emptyAbilities(),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | FPU yang siap direalisasi
    |--------------------------------------------------------------------------
    | Hanya FPU berstatus DISBURSED dan belum punya realisasi hidup.
    |--------------------------------------------------------------------------
    */
    public function realizableCashAdvances(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.create')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.store.forbidden'),
                'data' => [],
            ], 403);
        }

        try {
            /*
            | Batasi ke FPU yang boleh dilihat user, memakai scope FPU-nya
            | sendiri -- bukan scope Realisasi. Realisasi dibuat dari dokumen
            | FPU, jadi haknya mengikuti hak atas FPU tersebut.
            */
            $context = $this->resolveViewContext($user, 'cash_advance.view');

            $query = CashAdvance::query()
                ->with([
                    'branchData',
                    'departmentData',
                    'transactionCategory',

                    /*
                    | Kategorinya ikut dimuat di sini, bukan diambil per baris:
                    | daftar ini bisa panjang, dan satu query per baris akan
                    | terasa persis ketika FPU yang menunggu realisasi menumpuk.
                    */
                    'items.expenseCategory',
                    'items.transactionCategory:id,name',

                    /*
                    | Lampiran tiap baris FPU, supaya form realisasi bisa
                    | menampilkan dasar pengajuannya berdampingan dengan bukti
                    | pengeluaran yang sedang diisi. Dimuat sekaligus di sini,
                    | bukan per FPU saat dipilih: daftar ini sudah dibatasi
                    | seratus baris, dan permintaan kedua hanya menambah
                    | tunggu di saat orang sedang mengisi.
                    */
                    'attachments',
                ])
                ->where('status', CashAdvance::STATUS_DISBURSED)

                /*
                | Yang menahan FPU hanyalah realisasi yang MASIH HIDUP.
                |
                | Realisasi yang ditolak approver atau dibatalkan pemohon
                | tidak menahan apa pun: penolakan memulangkan dokumennya,
                | bukan memulangkan uangnya, dan dana yang sudah cair tetap
                | harus dipertanggungjawabkan. Tanpa pengecualian ini satu
                | penolakan mengunci FPU-nya selamanya.
                */
                ->whereDoesntHave('realization', function ($realizationQuery): void {
                    $realizationQuery->whereNotIn(
                        'cash_advance_realizations.status',
                        CashAdvanceRealization::RELEASED_STATUSES,
                    );
                });

            $this->applyCashAdvanceVisibilityScope(
                $query,
                $user,
                $context['scope'],
                $context['branchIds'],
                $context['departmentIds'],
            );

            if ($request->filled('search')) {
                $search = '%' . trim((string) $request->input('search')) . '%';

                $query->where(function ($q) use ($search) {
                    $q->where('advance_number', 'ILIKE', $search)
                        ->orWhere('subject', 'ILIKE', $search);
                });
            }

            $records = $query
                ->orderByDesc('disbursed_at')
                ->limit(100)
                ->get();

            $pemecah = app(BusinessTripExpenseBreakdownService::class);

            $penandaGa = fn(CashAdvance $cashAdvance): array => $cashAdvance->business_trip_id !== null
                ? $pemecah->arrangedFor(
                    FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                    (int) $cashAdvance->id,
                )
                : [];

            /*
            | Catatannya ikut tersalin bersama penandanya.
            |
            | Catatan itu menjelaskan penandanya; memisahkan keduanya membuat
            | realisasi menyatakan "diurus GA" tanpa keterangan apa pun,
            | padahal FPU-nya punya. Tetap bisa disunting di formulirnya --
            | yang tersalin nilai awal, bukan keputusan akhir.
            */
            $catatanGa = fn(CashAdvance $cashAdvance): array => $cashAdvance->business_trip_id !== null
                ? $pemecah->arrangedNotesFor(
                    FundRequestArrangedCategory::DOC_CASH_ADVANCE,
                    (int) $cashAdvance->id,
                )
                : [];

            /*
            | Pengelompokan lampiran dihitung sekali per FPU, lalu dipakai
            | ulang oleh seluruh barisnya. Tanpa simpanan ini, satu FPU
            | berisi sepuluh baris akan mengelompokkan lampirannya sepuluh
            | kali -- dan daftar ini memuat sampai seratus FPU sekaligus.
            */
            $lampiranPerFpu = [];

            $lampiranBaris = function (
                CashAdvance $cashAdvance,
                int $itemId,
            ) use (&$lampiranPerFpu): array {
                $kunci = (int) $cashAdvance->id;

                $lampiranPerFpu[$kunci] ??= $this->sourceAttachmentsByItem($cashAdvance);

                return $lampiranPerFpu[$kunci]->get($itemId, []);
            };

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.realizable.loaded'),
                'data' => $records
                    ->map(fn(CashAdvance $cashAdvance) => [
                        'id' => $cashAdvance->id,
                        'public_id' => $cashAdvance->encrypted_id,
                        'advance_number' => $cashAdvance->advance_number,
                        'title' => $cashAdvance->advance_number
                            . ' — ' . $cashAdvance->subject,
                        'date' => optional($cashAdvance->date)->toDateString(),
                        'subject' => $cashAdvance->subject,

                        'branch' => $cashAdvance->branchData?->nama_cabang ?? '-',
                        'branch_id' => $cashAdvance->branch,
                        'department' => $cashAdvance->departmentData?->kode ?? '-',
                        'department_id' => $cashAdvance->department_id,

                        'transaction_category' => $cashAdvance->transactionCategory?->name,
                        'transaction_category_id' => $cashAdvance->transaction_category_id,

                        'request_type' => $cashAdvance->request_type,
                        'total_amount' => (float) $cashAdvance->total_amount,
                        'disbursed_at' => $cashAdvance->disbursed_at,

                        /*
                        | Asal perdinnya. Bukan sekadar keterangan: dari sinilah
                        | form realisasi tahu rinciannya harus digambar
                        | berkelompok, bukan sebagai daftar datar bertanggal.
                        */
                        'business_trip_id' => $cashAdvance->business_trip_id,

                        /*
                        | Kategori yang pada FPU-nya ditandai diurus GA. Penandanya
                        | ikut tersalin supaya realisasi tidak menagihkan kembali
                        | apa yang memang tidak pernah dibayar pemohon.
                        */
                        'arranged_categories' => $penandaGa($cashAdvance),
                        'arranged_notes' => $catatanGa($cashAdvance),

                        /*
                        | Himpunan keterangan transaksinya, berikut nama.
                        |
                        | Realisasi tidak bisa mengubahnya -- ia milik FPU ini --
                        | tetapi tetap perlu menampilkannya di kepala formulir dan
                        | menawarkannya per baris rincian.
                        */
                        'transaction_categories' => $cashAdvance->transactionCategories()
                            ->orderBy('sort_order')
                            ->orderBy('fund_request_transaction_categories.id')
                            ->get(['fund_request_transaction_categories.id', 'name'])
                            ->map(fn ($satu): array => [
                                'id' => (int) $satu->id,
                                'name' => (string) $satu->name,
                            ])
                            ->values()
                            ->all(),

                        /*
                         * Baris FPU dikirim sekalian supaya form realisasi bisa
                         * langsung menyalinnya tanpa permintaan kedua.
                         */
                        'items' => $cashAdvance->items
                            ->map(fn($item) => [
                                'id' => $item->id,

                                /*
                                | Lampiran baris FPU ini. Dibawa ke form
                                | realisasi sebagai rujukan yang tidak bisa
                                | diubah -- lihat sourceAttachmentsByItem().
                                */
                                'source_attachments' => $lampiranBaris(
                                    $cashAdvance,
                                    (int) $item->id,
                                ),

                                'date' => optional($item->date)->toDateString(),
                                'description' => $item->description,
                                'amount' => (float) $item->amount,

                                /*
                                | Keterangan transaksi baris FPU-nya, supaya baris
                                | realisasi yang menyalinnya langsung menjawab
                                | keterangan yang sama.
                                */
                                'transaction_category_id' => $item->transaction_category_id,

                                /* Null di luar perdin: di sana rinciannya memang tidak berkelompok. */
                                'expense_category_id' => $item->expense_category_id,
                                'expense_category_name' => optional($item->expenseCategory)->name,
                                'qty' => $item->qty !== null ? (float) $item->qty : null,
                                'unit_price' => $item->unit_price !== null ? (float) $item->unit_price : null,
                            ])
                            ->values(),
                    ])
                    ->values(),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Realisasi FPU] Realizable list error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.realizable.failed'),
                'data' => [],
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Simpan
    |--------------------------------------------------------------------------
    */
    public function store(
        Request $request,
        CashAdvanceRealizationNumberService $numberService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.create')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.store.forbidden'),
            ], 403);
        }

        $storedPaths = [];

        DB::beginTransaction();

        try {
            $request->validate([
                'cash_advance_public_id' => ['required', 'string'],
                'date' => ['required', 'date_format:Y-m-d'],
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
                | Bukti kini dikirim per baris rincian: line_attachments[i][].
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

            $cashAdvance = $this->resolveRealizableCashAdvance(
                $request->input('cash_advance_public_id'),
            );

            $items = $this->decodeItems($request->input('items'), $cashAdvance);

            /*
            | Tiap baris hanya boleh memakai keterangan transaksi dari himpunan
            | FPU SUMBERNYA -- bukan dari seluruh master, dan bukan dari
            | himpunan milik realisasi, yang memang tidak ada.
            |
            | Sekaligus menuntut tiap keterangan transaksi punya minimal satu
            | baris: realisasi yang tidak menjawab salah satu keterangan pada
            | FPU-nya meninggalkan pertanyaan yang tidak terlihat sebagai
            | pertanyaan -- angkanya lengkap, satu keterangan hilang diam-diam.
            */
            $items = app(TransactionCategorySetService::class)->applyToItems(
                $items,
                $this->transactionCategoryIdsOf($cashAdvance),
            );

            /*
            | Rincian perdin dikelompokkan per kategori, dan nominalnya
            | dihitung dari Qty x Rincian Biaya. Hasilnya dipindahkan ke
            | realization_amount -- kolom yang sudah dibaca seluruh sistem.
            */
            $rincianPerdin = $cashAdvance->business_trip_id !== null;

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

            if ($rincianPerdin) {
                $items = app(BusinessTripExpenseBreakdownService::class)->normalize(
                    $items,
                    $arrangedCategories,
                    'cash_advance_realization_messages.breakdown',

                    /*
                    | Realisasi boleh menolkan baris asal FPU: pengeluarannya
                    | tidak jadi, dan barisnya tidak bisa dihapus. FPU tidak
                    | diberi izin ini -- di sana barisnya tinggal dihapus.
                    */
                    izinkanBatal: true,
                );

                foreach ($items as $i => $baris) {
                    $items[$i]['realization_amount'] = $baris['amount'];

                    /*
                    | amount dibuang sesudah dipindahkan. Ia bukan kolom pada
                    | tabel ini, dan membiarkannya berarti bergantung pada
                    | kemurahan hati Eloquent yang mengabaikan kunci asing
                    | secara diam-diam -- kemurahan yang bisa dimatikan.
                    */
                    unset($items[$i]['amount']);
                }
            }

            $totals = $this->calculateTotals($cashAdvance, $items);

            $realization = CashAdvanceRealization::create([
                // Nomor final dibentuk saat submit, bukan saat draft dibuat.
                'realization_number' => $numberService->generateDraftNumber(),

                'cash_advance_id' => $cashAdvance->id,
                'date' => $request->input('date'),
                'notes' => $this->clean($request->input('notes')) ?: null,

                /*
                | Disalin dari FPU: dipakai mesin approval untuk memilih flow,
                | sekaligus menjadi snapshot dokumen.
                */
                'branch' => $cashAdvance->branch,
                'department_id' => $cashAdvance->department_id,
                'transaction_category_id' => $cashAdvance->transaction_category_id,

                'total_advance_amount' => $totals['advance'],
                'total_realization_amount' => $totals['realization'],
                'difference_amount' => $totals['difference'],
                'difference_type' => $totals['difference_type'],

                'status' => CashAdvanceRealization::STATUS_DRAFT,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $itemIdsByIndex = $this->writeItems($realization, $items);

            $this->assertEveryLineHasAttachment($request, $itemIdsByIndex, [], $items);

            /* Penanda kategori yang diurus GA, ditulis ulang seluruhnya. */
            app(BusinessTripExpenseBreakdownService::class)->syncArranged(
                FundRequestArrangedCategory::DOC_REALIZATION,
                (int) $realization->id,
                $arrangedCategories,
                $arrangedNotes,
            );

            $storedPaths = $this->storeLineAttachments(
                $request,
                $realization,
                $itemIdsByIndex,
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.store.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'realization_number' => $realization->realization_number,
                ],
            ], 201);
        } catch (ValidationException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_realization_messages.store.invalid'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Realisasi FPU] Store error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.store.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Detail
    |--------------------------------------------------------------------------
    */
    public function show(
        string $publicId,
        Request $request,
        CashAdvanceRealizationApprovalService $approvalService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.user_not_authenticated'),
            ], 401);
        }

        try {
            $realization = $this->findVisibleRealization($publicId, $user);

            if (!$realization) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.show.not_found'),
                ], 404);
            }

            $realization->load([

                /*
                | Lampirannya ikut: rincian realisasi menampilkan lampiran FPU
                | di samping bukti pengeluarannya, dan tanpa dimuat di sini
                | pemetaannya akan mengambilnya sendiri satu per satu.
                */
                'cashAdvance.attachments',

                'branchData',
                'departmentData',
                'transactionCategory',
                'items.expenseCategory',
                'items.transactionCategory:id,name',
                'attachments',
                'creator:id,name',
                'submitter:id,name',
                'finalApprover:id,name',
                'rejecter:id,name',
                'canceller:id,name',
                'receiver:id,name',
                'settler:id,name',
                'returnDeclarer:id,name',
                'verifier:id,name',
                'approvals' => function ($approvalQuery) {
                    $approvalQuery->orderBy('step_order')->orderBy('id');
                },
            ]);

            $currentApproval = $realization->approvals->first(
                fn(CashAdvanceRealizationApproval $approval): bool =>
                strtoupper((string) $approval->status)
                    === CashAdvanceRealizationApproval::STATUS_WAITING
                    && !$approvalService->isRequester($realization, $user)
                            && $approvalService->userCanApprove($approval, $user),
            );

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.show.loaded'),
                'data' => $this->transformDetail($realization, $currentApproval, $user),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Realisasi FPU] Show error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.show.failed'),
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

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.update')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.update.forbidden'),
            ], 403);
        }

        try {
            $realization = $this->findVisibleRealization($publicId, $user);

            if (!$realization) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.show.not_found'),
                ], 404);
            }

            $realization->load([

                /*
                | Lampirannya ikut: rincian realisasi menampilkan lampiran FPU
                | di samping bukti pengeluarannya, dan tanpa dimuat di sini
                | pemetaannya akan mengambilnya sendiri satu per satu.
                */
                'cashAdvance.attachments',

                'branchData',
                'departmentData',
                'transactionCategory',
                'items.expenseCategory',
                'items.transactionCategory:id,name',
                'attachments',
            ]);

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.show.loaded'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'realization_number' => $realization->realization_number,
                    'date' => optional($realization->date)->toDateString(),
                    'notes' => $realization->notes,
                    'status' => $realization->status,

                    /*
                    | Alasan pengembalian, bila dokumennya sedang butuh revisi.
                    |
                    | Dibaca pemohon di atas formnya, tepat saat ia hendak
                    | memperbaikinya. Null untuk dokumen lain -- termasuk yang
                    | pernah direvisi lalu sudah diajukan ulang: yang sudah
                    | selesai tidak perlu lagi diminta mengerjakannya.
                    */
                    'revision_count' => (int) ($realization->revision_count ?? 0),
                    'revision_open' => ($terbukaEdit = $realization->openRevision())
                        ? app(DocumentRevisionService::class)->sajikan($terbukaEdit)
                        : null,

                    'cash_advance_public_id' => $realization->cashAdvance?->encrypted_id,
                    'advance_number' => $realization->cashAdvance?->advance_number,
                    'subject' => $realization->cashAdvance?->subject,

                    'branch' => $realization->branchData?->nama_cabang ?? '-',
                    'department' => $realization->departmentData?->kode ?? '-',
                    'transaction_category' => $realization->transactionCategory?->name,

                    'total_advance_amount' => (float) $realization->total_advance_amount,
                    'total_realization_amount' => (float) $realization->total_realization_amount,
                    'difference_amount' => (float) $realization->difference_amount,
                    'difference_type' => $realization->difference_type,

                    'items' => $this->transformItems($realization),
                    'attachments' => $this->transformAttachments($realization),

                    /*
                    | Asal perdinnya, diambil dari FPU-nya. Realisasi tidak
                    | menyimpannya sendiri: ia selalu lahir dari satu FPU, dan
                    | dua tempat yang menyimpan jawaban sama cepat atau lambat
                    | menjawab berbeda.
                    */
                    'business_trip_id' => $realization->cashAdvance?->business_trip_id,

                    /*
                    | Kategori yang ditandai diurus GA. Tanpa ini, membuka
                    | realisasi lama lalu menyimpannya kembali akan mencabut
                    | penandanya -- dan kategori yang sengaja dikosongkan
                    | berubah menjadi kategori yang lupa diisi.
                    */
                    'arranged_categories' => app(BusinessTripExpenseBreakdownService::class)
                        ->arrangedFor(
                            FundRequestArrangedCategory::DOC_REALIZATION,
                            (int) $realization->id,
                        ),

                    /* Catatan pemohon pada penanda itu -- lihat keterangan di FPU. */
                    'arranged_notes' => app(BusinessTripExpenseBreakdownService::class)
                        ->arrangedNotesFor(
                            FundRequestArrangedCategory::DOC_REALIZATION,
                            (int) $realization->id,
                        ),
                ],
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Realisasi FPU] Edit error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.show.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ubah
    |--------------------------------------------------------------------------
    | Hanya berlaku pada dokumen DRAFT. FPU induknya tidak boleh berpindah:
    | mengganti induk akan membuat nomor, cabang, dan department dokumen ini
    | tidak lagi cocok dengan isinya.
    |--------------------------------------------------------------------------
    */
    public function update(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.update')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.update.forbidden'),
            ], 403);
        }

        $storedPaths = [];

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance_realization.update" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance_realization.update', $realization, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Realisasi FPU tidak ditemukan.',
                ], 404);
            }

            /*
            | Draft, dan dokumen yang sedang butuh revisi.
            |
            | Keduanya sama-sama berada di tangan pemohon dan tidak sedang
            | menunggu keputusan siapa pun -- itulah yang membuat keduanya
            | boleh disunting. Statusnya sendiri yang menjaga sisanya.
            */
            $statusSaatIni = strtoupper((string) $realization->status);
            $sedangDirevisi = $statusSaatIni === CashAdvanceRealization::STATUS_NEED_REVISION;

            if (
                !in_array(
                    $statusSaatIni,
                    [
                        CashAdvanceRealization::STATUS_DRAFT,
                        CashAdvanceRealization::STATUS_NEED_REVISION,
                    ],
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
                | Bukti kini dikirim per baris rincian: line_attachments[i][].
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

            $cashAdvance = CashAdvance::findOrFail($realization->cash_advance_id);

            $items = $this->decodeItems($request->input('items'), $cashAdvance);

            /*
            | Tiap baris hanya boleh memakai keterangan transaksi dari himpunan
            | FPU SUMBERNYA -- bukan dari seluruh master, dan bukan dari
            | himpunan milik realisasi, yang memang tidak ada.
            |
            | Sekaligus menuntut tiap keterangan transaksi punya minimal satu
            | baris: realisasi yang tidak menjawab salah satu keterangan pada
            | FPU-nya meninggalkan pertanyaan yang tidak terlihat sebagai
            | pertanyaan -- angkanya lengkap, satu keterangan hilang diam-diam.
            */
            $items = app(TransactionCategorySetService::class)->applyToItems(
                $items,
                $this->transactionCategoryIdsOf($cashAdvance),
            );

            /*
            | Rincian perdin dikelompokkan per kategori, dan nominalnya
            | dihitung dari Qty x Rincian Biaya. Hasilnya dipindahkan ke
            | realization_amount -- kolom yang sudah dibaca seluruh sistem.
            */
            $rincianPerdin = $cashAdvance->business_trip_id !== null;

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

            if ($rincianPerdin) {
                $items = app(BusinessTripExpenseBreakdownService::class)->normalize(
                    $items,
                    $arrangedCategories,
                    'cash_advance_realization_messages.breakdown',

                    /*
                    | Realisasi boleh menolkan baris asal FPU: pengeluarannya
                    | tidak jadi, dan barisnya tidak bisa dihapus. FPU tidak
                    | diberi izin ini -- di sana barisnya tinggal dihapus.
                    */
                    izinkanBatal: true,
                );

                foreach ($items as $i => $baris) {
                    $items[$i]['realization_amount'] = $baris['amount'];

                    /*
                    | amount dibuang sesudah dipindahkan. Ia bukan kolom pada
                    | tabel ini, dan membiarkannya berarti bergantung pada
                    | kemurahan hati Eloquent yang mengabaikan kunci asing
                    | secara diam-diam -- kemurahan yang bisa dimatikan.
                    */
                    unset($items[$i]['amount']);
                }
            }

            $totals = $this->calculateTotals($cashAdvance, $items);

            $realization->update([
                'date' => $request->input('date'),
                'notes' => $this->clean($request->input('notes')) ?: null,

                'total_advance_amount' => $totals['advance'],
                'total_realization_amount' => $totals['realization'],
                'difference_amount' => $totals['difference'],
                'difference_type' => $totals['difference_type'],

                'updated_by' => $user->id,
            ]);

            /*
            | Baris rincian TIDAK lagi ditulis ulang seluruhnya.
            |
            | Sejak bukti melekat pada baris, id baris menjadi identitas yang
            | dipakai baris lampiran maupun nama folder di server. Menghapus lalu
            | membuat ulang akan memutus keduanya setiap kali draft disunting.
            */
            $itemIdsByIndex = $this->syncItems($realization, $items);

            $deletedIds = $this->requestedDeletedAttachmentIds($request);

            $this->assertEveryLineHasAttachment($request, $itemIdsByIndex, $deletedIds, $items);

            /* Penanda kategori yang diurus GA, ditulis ulang seluruhnya. */
            app(BusinessTripExpenseBreakdownService::class)->syncArranged(
                FundRequestArrangedCategory::DOC_REALIZATION,
                (int) $realization->id,
                $arrangedCategories,
                $arrangedNotes,
            );

            $this->deleteRequestedAttachments($request, $realization);

            $storedPaths = $this->storeLineAttachments(
                $request,
                $realization,
                $itemIdsByIndex,
            );

            /*
            | Revisinya ditandai sudah mulai dikerjakan -- sekali saja, pada
            | penyimpanan pertama. Approver yang mengembalikannya dikabari di
            | situ, supaya ia tahu dokumennya sedang ditangani.
            */
            $revisiBerjalan = null;

            if ($sedangDirevisi) {
                if (app(DocumentRevisionService::class)->tandaiDirevisi($realization)) {
                    $revisiBerjalan = $realization->openRevision();
                }
            }

            DB::commit();

            if ($revisiBerjalan) {
                try {
                    app(RevisionNotifier::class)->sedangDirevisi($realization, $revisiBerjalan);
                } catch (\Throwable $notifyError) {
                    Log::error('[Realisasi FPU] Notifikasi revisi dikerjakan gagal', [
                        'cash_advance_realization_id' => $realization->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.update.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'realization_number' => $realization->realization_number,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_realization_messages.store.invalid'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Realisasi FPU] Update error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.update.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Hapus
    |--------------------------------------------------------------------------
    */
    public function destroy(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.delete')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.destroy.forbidden'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance_realization.delete" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance_realization.delete', $realization, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Realisasi FPU tidak ditemukan.',
                ], 404);
            }

            if (
                strtoupper((string) $realization->status)
                !== CashAdvanceRealization::STATUS_DRAFT
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.destroy.only_draft'),
                ], 422);
            }

            $realization->items()->delete();
            $realization->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.destroy.success'),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi FPU] Destroy error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.destroy.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Submit
    |--------------------------------------------------------------------------
    */
    public function submit(
        string $publicId,
        Request $request,
        CashAdvanceRealizationNumberService $numberService,
        CashAdvanceRealizationApprovalGeneratorService $approvalGenerator,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.submit')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.submit.forbidden'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::with(['items'])
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance_realization.submit" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance_realization.submit', $realization, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Realisasi FPU tidak ditemukan.',
                ], 404);
            }

            /*
            | Draft, dan dokumen revisian yang sudah diperbaiki.
            |
            | Keduanya masuk lewat pintu yang sama karena yang terjadi
            | setelahnya memang sama persis: rantai approval dibuat,
            | statusnya menjadi berjalan, approver tahap pertama dikabari.
            */
            $statusSaatIni = strtoupper((string) $realization->status);
            $pengajuanUlang = $statusSaatIni === CashAdvanceRealization::STATUS_NEED_REVISION;

            /*
            | Dari pintu mana revisinya datang, dibaca SEBELUM apa pun berubah.
            |
            | Revisi yang terbuka harus dilihat lebih dulu karena jawabannya
            | menentukan apakah rantai approval dibuat ulang -- dan setelah
            | generate() berjalan, keputusannya sudah telanjur diambil.
            |
            | tutup() di bawah membaca baris yang sama; dibiarkan begitu
            | alih-alih dioper, sebab yang dikerjakannya menuntut rinciannya
            | sudah final sementara yang di sini tidak.
            */
            $revisiTerbuka = $pengajuanUlang ? $realization->openRevision() : null;
            $dariFinance = (bool) $revisiTerbuka?->is_from_finance;

            if (
                !in_array(
                    $statusSaatIni,
                    [
                        CashAdvanceRealization::STATUS_DRAFT,
                        CashAdvanceRealization::STATUS_NEED_REVISION,
                    ],
                    true,
                )
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.submittable_only'),
                ], 422);
            }

            if ($realization->items->isEmpty()) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.submit.items_unavailable'),
                ], 422);
            }

            $requesterSignaturePath = $user->signature_path;

            if (blank($requesterSignaturePath)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.submit.signature_missing'),
                ], 422);
            }

            /*
            | Nomor final baru dibentuk di sini supaya deret nomor tidak habis
            | terpakai oleh draft yang batal diajukan.
            */
            if (str_starts_with((string) $realization->realization_number, 'DRAFT/')) {
                $realization->realization_number = $numberService
                    ->generateFinalNumber($realization);
            }

            /*
            | Rantai approvalnya dilewati bila revisinya datang dari Finance.
            |
            | Barisnya memang tidak pernah dibongkar saat dikembalikan, jadi
            | membuatnya ulang di sini akan menggandakannya -- dan dokumen
            | yang tidak melewati approval lagi tidak punya tahap yang perlu
            | dibuka.
            */
            if (!$dariFinance) {
                $approvalGenerator->generate($realization);
            }

            $submittedAt = now();

            /*
            | Revisinya ditutup: potret sesudahnya, daftar perubahannya, dan
            | siapa yang mengajukan ulang, sekaligus. Dipanggil setelah
            | rinciannya final dan sebelum statusnya berpindah.
            */
            $revisiDitutup = $pengajuanUlang
                ? app(DocumentRevisionService::class)->tutup($realization, $user)
                : null;

            /*
            | Revisi dari Finance mendarat kembali di meja Finance.
            |
            | Statusnya langsung disetujui karena approvalnya memang tidak
            | pernah dicabut, dan finance_status dikembalikan ke menunggu
            | diterima -- Finance menerima berkas versi perbaikannya lebih
            | dulu, baru memeriksanya. Penerimaan ulang itu yang membekukan
            | jadwal pembayaran dari tanggal yang baru.
            */
            if ($dariFinance) {
                $realization->status = CashAdvanceRealization::STATUS_APPROVED;
                $realization->finance_status = CashAdvanceRealization::FINANCE_WAITING;
            } else {
                $realization->status = CashAdvanceRealization::STATUS_IN_PROGRESS;
            }

            $realization->submitted_by = $user->id;

            /*
            | Tanggal pengajuan pertamanya dipertahankan: umur dokumen
            | dihitung sejak ia masuk antrean, dan revisi tidak membuatnya
            | muda kembali. Kapan diajukan ulang tercatat di riwayat revisinya.
            */
            if (!$pengajuanUlang || $realization->submitted_at === null) {
                $realization->submitted_at = $submittedAt;
            }

            $realization->requester_signed_by = $user->id;
            $realization->requester_signature_path = $requesterSignaturePath;
            $realization->requester_signed_at = $submittedAt;

            $realization->save();

            if ($dariFinance) {
                $this->catatFinance(
                    $realization,
                    CashAdvanceRealizationFinanceLog::EVENT_REVISION_RESUBMITTED,
                    CashAdvanceRealization::FINANCE_WAITING,
                    CashAdvanceRealization::FINANCE_WAITING,
                    $user,
                    $revisiTerbuka
                        ? 'Revisi ke-' . $revisiTerbuka->revision_number . ' diajukan ulang.'
                        : null,
                );
            }

            DB::commit();

            $realization->refresh();

            try {
                /*
                | Dokumen revisian dikabarkan dengan kalimatnya sendiri:
                | approver yang menerima permintaan biasa akan membacanya
                | sebagai dokumen baru, lalu menyetujui perubahan yang justru
                | menjadi sebab pengembaliannya tanpa melihatnya.
                */
                if ($dariFinance) {
                    /*
                    | Yang dikabari meja penerimaan, bukan approver.
                    |
                    | diajukanUlang() mencari approver tahap aktif, dan pada
                    | dokumen ini tidak ada satu pun -- kabarnya akan berhenti
                    | di tengah jalan. Pemegang izin penerimaan yang perlu
                    | tahu, termasuk yang mengembalikannya: ia salah satu
                    | dari mereka.
                    */
                    $notificationService->notifyReceiptRequest($realization);
                } elseif ($revisiDitutup) {
                    app(RevisionNotifier::class)->diajukanUlang(
                        $realization,
                        $revisiDitutup,
                        fn($approval) => $notificationService->resolveApproverUsers($approval),
                    );
                } else {
                    $notificationService->notifyApprovalRequest($realization);
                }
            } catch (\Throwable $notificationError) {
                Log::error('[Realisasi FPU] Notifikasi approver gagal dibuat', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notificationError->getMessage(),
                ]);
            }

            /*
            | Email dipisah dari notifikasi in-app supaya kegagalan salah satu
            | tidak ikut membatalkan yang lain.
            */
            try {
                if ($dariFinance) {
                    $mailService->sendReceiptRequest($realization);
                } else {
                    $mailService->sendApprovalRequest($realization);
                }
            } catch (\Throwable $mailError) {
                Log::error('[Realisasi FPU] Email approver gagal dikirim', [
                    'cash_advance_realization_id' => $realization->id,
                    'realization_number' => $realization->realization_number,
                    'message' => $mailError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => $dariFinance
                    ? __('fund_request_messages.return_for_revision.resubmit_success_finance', [
                        'number' => $revisiTerbuka?->revision_number ?? 1,
                    ])
                    : __('cash_advance_realization_messages.submit.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'realization_number' => $realization->realization_number,
                    'status' => $realization->status,
                    'finance_status' => $realization->finance_status,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_realization_messages.submit.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi FPU] Submit error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.submit.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Approve
    |--------------------------------------------------------------------------
    */
    public function approve(
        string $publicId,
        Request $request,
        CashAdvanceRealizationApprovalService $approvalService,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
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
                    'message' => __('cash_advance_realization_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $realization->status)
                !== CashAdvanceRealization::STATUS_IN_PROGRESS
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.approve.not_in_progress'),
                ], 422);
            }

            $result = $approvalService->approveCurrentStep(
                $realization,
                $user,
                $validated['notes'] ?? null,
            );

            DB::commit();

            $realization->refresh();

            try {
                $notificationService->notifyApprovalStep(
                    $realization,
                    $user,
                    $result['approval'],
                    $result['has_pending_approval'],
                );

                /*
                | Pemohon hanya diemail saat approval tuntas; tahap tengah cukup
                | lewat notifikasi in-app.
                */
                if ($result['is_final_approved']) {
                    $mailService->sendApprovalStep($realization, $user, false);

                    /*
                    | Approval tuntas berarti dokumennya berpindah ke meja PIC
                    | penerimaan -- bukan langsung ke pemegang penyelesaian.
                    | Pemberitahuannya berada di luar approval flow, jadi
                    | penerimanya pemegang permission penerimaan.
                    */
                    $notificationService->notifyReceiptRequest($realization);

                    $mailService->sendReceiptRequest($realization);

                    /*
                    | PERMINTAAN PENGEMBALIAN DIKIRIM DI SINI, bukan saat
                    | berkasnya diterima.
                    |
                    | Sejak urutannya diubah, pemohon harus mengembalikan
                    | dananya LEBIH DULU -- Finance tidak boleh menerima
                    | berkasnya sebelum buktinya ada. Mengirim permintaannya
                    | saat penerimaan berarti memintanya sesudah ia selesai
                    | melakukannya, dan menunggu permintaan yang tidak akan
                    | pernah datang sebelum itu.
                    |
                    | Hanya cabang pengembalian. Yang kekurangannya dibayarkan
                    | tidak diminta apa-apa dari pemohon, dan yang nilainya pas
                    | memang tidak punya selisih.
                    */
                    if (
                        strtoupper((string) $realization->difference_type)
                        === CashAdvanceRealization::DIFFERENCE_RETURN
                    ) {
                        $notificationService->notifyDifferenceSettlementRequest($realization);

                        $mailService->sendDifferenceSettlementRequest($realization);
                    }
                }

                if (
                    $result['step_completed']
                    && $result['has_pending_approval']
                    && $result['next_step_order'] !== null
                ) {
                    $notificationService->notifyApprovalRequest($realization);

                    $mailService->sendApprovalRequest($realization);
                }
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notify approval gagal', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,

                'message' => $result['is_final_approved']
                    ? __('cash_advance_realization_messages.approve.final_success')
                    : (
                        $result['step_completed']
                        ? __('cash_advance_realization_messages.approve.step_success')
                        : __('cash_advance_realization_messages.approve.waiting_others')
                    ),

                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'realization_number' => $realization->realization_number,
                    'status' => $realization->status,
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
                    ?? __('cash_advance_realization_messages.approve.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi FPU] Approve error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.approve.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reject
    |--------------------------------------------------------------------------
    */
    public function reject(
        string $publicId,
        Request $request,
        CashAdvanceRealizationApprovalService $approvalService,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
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
                    'message' => __('cash_advance_realization_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $realization->status)
                !== CashAdvanceRealization::STATUS_IN_PROGRESS
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.reject.not_in_progress'),
                ], 422);
            }

            $approval = $approvalService->rejectCurrentStep(
                $realization,
                $user,
                $validated['notes'] ?? null,
            );

            DB::commit();

            $realization->refresh();

            try {
                $notificationService->notifyRejected($realization, $user);

                $mailService->sendRejected(
                    $realization,
                    $user,
                    $validated['notes'] ?? null,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notify reject gagal', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.reject.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                    'approval_id' => $approval->id,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('cash_advance_realization_messages.reject.failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi FPU] Reject error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.reject.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Kembalikan Realisasi ke pemohon untuk direvisi
    |--------------------------------------------------------------------------
    | SATU PINTU: APPROVER YANG SEDANG MEMEGANG DOKUMENNYA.
    |
    | Statusnya harus IN PROGRESS, dan penjaganya sama persis dengan tombol
    | Setujui -- yang berhak menyuruh memperbaiki adalah yang berhak menilai.
    |
    | PINTU PENERIMAAN SENGAJA DITUTUP.
    |
    | Dahulu Finance pun bisa menyuruh revisi dari status RECEIVED, lewat izin
    | unreceive. Pada praktiknya itu menaruh dua wewenang berbeda di satu
    | tombol: menarik penerimaan berkas adalah urusan Finance, sedangkan
    | menilai isi dokumen dan menyuruh memperbaikinya adalah urusan approver.
    | Yang memegang izin unreceive belum tentu pernah menilai dokumen itu,
    | dan dokumen yang dikembalikan olehnya berputar ulang lewat SELURUH
    | rantai approval atas penilaian orang yang tidak ada dalam rantai itu.
    |
    | Finance tetap punya jalan mundurnya sendiri lewat "Batalkan Terima":
    | dokumennya kembali ke APPROVED tanpa menyentuh isinya dan tanpa
    | memaksa siapa pun mengulang approval.
    |--------------------------------------------------------------------------
    */
    public function returnForRevision(
        string $publicId,
        Request $request,
        CashAdvanceRealizationApprovalService $approvalService,
        CashAdvanceRealizationMailService $mailService,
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
                    'message' => __('cash_advance_realization_messages.user_not_authenticated'),
                ], 401);
            }

            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $status = strtoupper((string) $realization->status);

            if ($status === CashAdvanceRealization::STATUS_IN_PROGRESS) {
                $approval = $approvalService->getUserCurrentApproval($realization, $user, true);

                if (!$approval) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => __('fund_request_messages.return_for_revision.not_active_approver'),
                    ], 403);
                }

                $hasil = $revisionService->kembalikan(
                    document: $realization,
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

            $realization->refresh();

            try {
                app(RevisionNotifier::class)->dikembalikan($realization, $revisi);

                $mailService->sendReturnedForRevision(
                    $realization,
                    $user,
                    $validated['reason'],
                    (int) $revisi->revision_number,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notifikasi pengembalian gagal', [
                    'cash_advance_realization_id' => $realization->id,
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
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'realization_number' => $realization->realization_number,
                    'status' => $realization->status,
                    'revision_count' => (int) $realization->revision_count,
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

            Log::error('[Realisasi FPU] Kembalikan untuk revisi error', [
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
    | Kembalikan untuk revisi DARI MEJA FINANCE
    |--------------------------------------------------------------------------
    | Pintu ketiga, di samping pintu approver di atas. Lahir 28 Desember 2026.
    |
    | KENAPA PINTU SENDIRI, PADAHAL SUDAH ADA "KEMBALIKAN UNTUK REVISI".
    |
    | Pintu approver hanya hidup saat IN PROGRESS, dan pengajuan ulangnya
    | memutar dokumennya lewat SELURUH rantai approval dari awal. Pada tahap
    | Finance approvalnya sudah tuntas; memutarnya ulang hanya untuk
    | membetulkan satu baris rincian berarti meminta tiga tanda tangan yang
    | sudah pernah diberikan -- dan pada praktiknya yang dipilih orang bukan
    | itu, melainkan membiarkan dokumennya salah.
    |
    | JENDELANYA: status APPROVED, finance_status BELUM TUNTAS.
    |
    | Kedua tahap Finance dibuka -- menunggu diterima maupun sedang diperiksa.
    | Yang terakhir ikut MENARIK PENERIMAAN BERKASNYA, karena berkas yang
    | sedang dipegang Finance adalah versi lama; tanggal pembayaran yang
    | sudah dibekukan ikut batal, dan itu dikerjakan ReceiptReversalService
    | yang sudah memegang aturan tersebut.
    |
    | RANTAI APPROVAL TIDAK DIBONGKAR.
    |
    | Statusnya memang berpindah ke NEED REVISION, tetapi baris approvalnya
    | dibiarkan utuh beserta tanda tangannya -- sebab pengajuan ulangnya
    | tidak melewati approval lagi. Yang membongkarnya akan menghasilkan
    | dokumen APPROVED tanpa satu pun tanda tangan di cetakannya.
    |
    | Konsekuensinya disadari dan dipilih: isi dokumen bisa berubah sesudah
    | para approver menandatanganinya. Yang menjaga ketelusurannya riwayat
    | revisi -- alasan pengembalian, potret sebelum dan sesudah, serta daftar
    | perubahannya tersimpan per revisi.
    |--------------------------------------------------------------------------
    */
    public function financeReturn(
        string $publicId,
        Request $request,
        CashAdvanceRealizationMailService $mailService,
        DocumentRevisionService $revisionService,
    ): JsonResponse {
        $user = $request->user();

        /*
        | Diperiksa di sini SELAIN di layanannya.
        |
        | Kalau hanya di layanan, yang tidak berwenang akan lebih dulu
        | menabrak validasi dan menerima "alasan wajib diisi" -- pesan yang
        | mengajaknya mengisi formulir yang tidak akan pernah ia lewati.
        */
        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.finance_return')) {
            return response()->json([
                'success' => false,
                'message' => __('fund_request_messages.return_for_revision.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ], [], [
            'reason' => __('fund_request_messages.return_for_revision.reason_label'),
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $financeStatus = strtoupper(trim((string) $realization->finance_status));

            /*
            | Tahap Finance-nya dijaga DI SINI, bukan di DocumentRevisionService.
            |
            | Layanan itu sengaja tidak tahu kolom finance_status ada -- ia
            | melayani empat modul dan hanya tiga di antaranya memilikinya.
            | Yang ia jaga status dokumennya, dan itu memang masih dijaga:
            | FROM_FINANCE bernilai 'APPROVED'.
            */
            if (
                !in_array(
                    $financeStatus,
                    [
                        CashAdvanceRealization::FINANCE_WAITING,
                        CashAdvanceRealization::FINANCE_ON_CHECKING,
                    ],
                    true,
                )
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.only_finance_stage'),
                ], 422);
            }

            /*
            | Berkasnya ditarik lebih dulu bila sedang dipegang Finance.
            |
            | Memakai servis yang sudah ada, bukan menyalin isinya: ia yang
            | tahu tanggal pembayaran harus ikut batal, dan itu satu-satunya
            | tempat aturan tersebut tinggal. Jalannya sama persis dengan
            | unreceive(), termasuk kolom yang ditarik -- finance_status,
            | bukan status.
            */
            $jadwalLama = null;

            if ($financeStatus === CashAdvanceRealization::FINANCE_ON_CHECKING) {
                $pembatalan = app(ReceiptReversalService::class)->revert(
                    document: $realization,
                    approvedStatus: CashAdvanceRealization::FINANCE_WAITING,
                    receivedStatus: CashAdvanceRealization::FINANCE_ON_CHECKING,
                    user: $user,
                    permission: self::PERMISSION_PREFIX . '.finance_return',
                    notes: $validated['reason'],
                    statusColumn: 'finance_status',
                );

                if (!$pembatalan['ok']) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => __($pembatalan['message_key']),
                    ], $pembatalan['status']);
                }

                $jadwalLama = $pembatalan['scheduled_date'];
            }

            $hasil = $revisionService->kembalikan(
                document: $realization,
                user: $user,
                reason: $validated['reason'],
                /* Izinnya sudah diperiksa di atas, sebelum validasi. */
                permission: null,
                from: FundRequestRevision::FROM_FINANCE,
                pertahankanRantai: true,
            );

            if (!$hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __($hasil['message_key'], $hasil['message_replace']),
                ], $hasil['status']);
            }

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_RETURNED_FOR_REVISION,
                $financeStatus,
                CashAdvanceRealization::FINANCE_WAITING,
                $user,
                $validated['reason'],
            );

            DB::commit();

            $revisi = $hasil['revision'];

            $realization->refresh();

            try {
                app(RevisionNotifier::class)->dikembalikan($realization, $revisi);

                $mailService->sendReturnedForRevision(
                    $realization,
                    $user,
                    $validated['reason'],
                    (int) $revisi->revision_number,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notifikasi pengembalian Finance gagal', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => $jadwalLama === null
                    ? __('fund_request_messages.return_for_revision.success_finance')
                    : __('fund_request_messages.return_for_revision.success_finance_with_receipt'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'realization_number' => $realization->realization_number,
                    'status' => $realization->status,
                    'finance_status' => $realization->finance_status,
                    'revision_count' => (int) $realization->revision_count,
                    'revision_number' => (int) $revisi->revision_number,
                    'cancelled_payment_date' => $jadwalLama,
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

            Log::error('[Realisasi FPU] Kembalikan dari Finance error', [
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
    | Batalkan
    |--------------------------------------------------------------------------
    */
    public function cancel(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.cancel')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.cancel.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Scope permission AKSI INI, bukan scope view.
            |
            | Tanpa ini, "cash_advance_realization.cancel" bercakupan OWN_DATA tidak berarti
            | apa-apa: dokumennya tetap diambil dan tetap bisa disentuh.
            |
            | Dijawab 404, sama seperti dokumen yang memang tidak ada --
            | membedakan keduanya memberi tahu keberadaan dokumen orang lain
            | kepada yang tidak berhak mengetahuinya.
            */
            if (!DocumentActionScope::allows($user, 'cash_advance_realization.cancel', $realization, [
                'branch' => 'branch',
                'department' => 'department_id',
                'owner' => 'created_by',
            ])) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Realisasi FPU tidak ditemukan.',
                ], 404);
            }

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
            /*
            | STATUS FINANCE ikut diperiksa, dan sejak pemisahan kolom itu
            | wajib.
            |
            | Dahulu "status = APPROVED" sudah cukup, sebab begitu berkasnya
            | diterima statusnya berpindah ke RECEIVED. Sekarang status
            | bertahan di APPROVED sepanjang tahap Finance -- sehingga
            | pemeriksaan lama meloloskan dokumen yang berkasnya sudah di meja
            | orang, bahkan yang uangnya sudah dibayarkan.
            */
            if (
                strtoupper((string) $realization->status)
                !== CashAdvanceRealization::STATUS_APPROVED
                || strtoupper((string) $realization->finance_status)
                !== CashAdvanceRealization::FINANCE_WAITING
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.cancel.only_approved'),
                ], 422);
            }

            $realization->update([
                'status' => CashAdvanceRealization::STATUS_CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_notes' => $this->clean($validated['notes']),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.cancel.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi FPU] Cancel error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.cancel.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel Realisasi FPU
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
                    'message' => __('cash_advance_realization_messages.user_not_authenticated'),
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
            if (!$user->hasPermission(self::PERMISSION_PREFIX . '.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.export.forbidden'),
                ], 403);
            }

            $context = $this->resolveViewContext($user);

            if ($context['scope'] === 'NONE') {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.export.forbidden'),
                ], 403);
            }

            $query = CashAdvanceRealization::query()
                ->with([
                    /* Kategori ikut dimuat: kolom Kategori Biaya membacanya. */
                    'items.expenseCategory',
                    'items.transactionCategory:id,name',
                    'branchData',
                    'departmentData',
                    'transactionCategory',

                    /*
                    | Dipakai untuk kolom referensi Nomor FPU dan perihalnya.
                    | Berbeda dengan arah sebaliknya, relasi ini selalu ada.
                    |
                    | Himpunan keterangan transaksinya ikut: yang dicetak pada
                    | kolom Keterangan Transaksi adalah himpunan FPU-nya, bukan
                    | penentu tunggal yang tersimpan di Realisasi.
                    */
                    'cashAdvance.transactionCategories',
                    'cashAdvance',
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
                ->orderByDesc('cash_advance_realizations.id')
                ->get();

            $fileName = __('cash_advance_realization_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new CashAdvanceRealizationExport($data),
                $fileName,
            );
        } catch (\Throwable $e) {
            Log::error('[Realisasi FPU] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Penyelesaian selisih
    |--------------------------------------------------------------------------
    | Dua peristiwa yang berbeda, bukan satu aksi generik:
    |
    | - RETURN    : realisasi lebih kecil dari yang dicairkan, sisanya harus
    |               dikembalikan pemohon ke Finance. Bukti transfer WAJIB,
    |               karena yang menyerahkan uang adalah pihak yang juga membuat
    |               dokumennya -- tanpa bukti, tidak ada yang memverifikasi.
    |
    | - REIMBURSE : realisasi melebihi yang dicairkan, Finance wajib membayar
    |               kekurangannya kepada pemohon. Bukti opsional, karena yang
    |               mencatat adalah Finance sendiri dan pemohon akan protes bila
    |               uangnya tidak benar-benar diterima.
    |
    | Realisasi yang nominalnya pas tidak punya aksi apa pun: tidak ada uang
    | yang berpindah, jadi APPROVED sudah merupakan akhir dokumennya.
    |
    | Keduanya hanya bisa dijalankan setelah approval realisasi selesai.
    |--------------------------------------------------------------------------
    */

    /** Pemohon mengembalikan sisa dana ke Finance. Bukti wajib. */
    /*
    |--------------------------------------------------------------------------
    | Penyelesaian selisih atas banyak dokumen sekaligus
    |--------------------------------------------------------------------------
    | Nominal yang diserahkan tidak dikirim pemanggil, melainkan diambil dari
    | selisih tiap dokumennya. Pada tindakan massal memang tidak ada tempat
    | untuk mengetiknya satu per satu -- dan nilainya toh selalu sama dengan
    | selisih dokumen, sebagaimana pada versi satuan.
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
    /**
     * Jadwal pembayaran untuk sebuah Realisasi.
     *
     * Hanya berlaku bila perusahaan yang harus membayar kekurangannya.
     * Pengembalian sisa dana adalah uang MASUK dari pemohon, jadi tidak ada
     * pembayaran Finance yang perlu dijadwalkan.
     */
    private function jadwalBayarRealisasi(CashAdvanceRealization $realization, $diterimaPada): ?string
    {
        $jenis = strtoupper(trim((string) $realization->difference_type));

        if ($jenis !== CashAdvanceRealization::DIFFERENCE_REIMBURSE) {
            return null;
        }

        return $this->freezePaymentDate(
            'REALISASI',
            $diterimaPada,
            $realization->transaction_category_id,
        );
    }

    public function receive(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('cash_advance_realization.receive')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.receive.forbidden'),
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
        ]);

        DB::beginTransaction();

        $storedPaths = [];

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $realization->status) !== CashAdvanceRealization::STATUS_APPROVED
                || strtoupper((string) $realization->finance_status) !== CashAdvanceRealization::FINANCE_WAITING
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.receive.only_approved'),
                ], 422);
            }

            /*
            | CABANG PENGEMBALIAN MENUNGGU BUKTINYA LEBIH DULU.
            |
            | Pemohon mengunggah bukti transfer segera sesudah realisasinya
            | disetujui, sebelum berkasnya diterima Finance. Dengan begitu
            | Finance memeriksa SEKALI -- berkas dan buktinya sekaligus --
            | bukan menerima dulu lalu memeriksa lagi di hari lain.
            */
            if (
                strtoupper((string) $realization->difference_type) === CashAdvanceRealization::DIFFERENCE_RETURN
                && !$this->percobaanBerjalan($realization)
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.receive.awaiting_return_proof'),
                ], 422);
            }

            $diterimaPada = now();

            /*
            | SATU STATUS UNTUK KETIGA CABANG.
            |
            | Dahulu cabang tanpa selisih berhenti di status tersendiri dan
            | cabang lain di status lain lagi, sehingga satu peristiwa yang
            | sama -- berkasnya sampai di tangan Finance -- punya dua nama.
            | Sejak tahap Finance punya kolomnya sendiri, ketiganya memakai
            | nilai yang sama: ON CHECKING.
            |
            | Yang membedakan ketiga cabang bukan statusnya, melainkan siapa
            | yang mengerjakan dan berapa aksi yang dibutuhkan sesudah ini.
            */
            $realization->update([
                'finance_status' => CashAdvanceRealization::FINANCE_ON_CHECKING,

                'received_by' => $user->id,
                'received_at' => $diterimaPada,
                'receipt_notes' => $this->clean($validated['notes'] ?? '') ?: null,

                /*
                | JADWAL PEMBAYARAN TIDAK DIBENTUK DI SINI.
                |
                | Acuannya tanggal dokumennya DISETUJUI Finance, bukan tanggal
                | berkasnya diterima. Di antara keduanya masih ada pemeriksaan
                | yang bisa berakhir dengan penarikan penerimaan -- dan janji
                | tanggal yang terlanjur dikirim ke pemohon atas dokumen yang
                | kemudian ditarik adalah janji yang harus dibatalkan lagi.
                |
                | Dibentuk di financeApprove().
                */
            ]);

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_RECEIVED,
                CashAdvanceRealization::FINANCE_WAITING,
                CashAdvanceRealization::FINANCE_ON_CHECKING,
                $user,
                $realization->receipt_notes,
            );

            $storedPaths = $this->storeAttachments(
                $request,
                $realization,
                CashAdvanceRealizationAttachment::TYPE_RECEIPT,
            );

            DB::commit();

            $realization->refresh();

            $this->notifyReceiptStage($realization, $user);

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.receive.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                    'received_at' => $realization->received_at,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Realisasi FPU] Receive error', [
                'public_id' => $publicId,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.receive.failed'),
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
    /*
    |--------------------------------------------------------------------------
    | Teruskan ke meja pembayar
    |--------------------------------------------------------------------------
    | Langkah SESUDAH disetujui, dan hanya pada cabang kekurangan.
    |
    | Menyetujui dan meneruskan adalah dua pernyataan yang berbeda: yang
    | pertama berkata "dokumennya benar", yang kedua berkata "silakan
    | dibayarkan". Keduanya dikerjakan orang yang sama, tetapi memisahkannya
    | membuat dokumen yang sudah benar tetap bisa ditahan bila pembayarannya
    | belum waktunya -- dan membuat "siapa yang menyerahkan" terbaca terpisah
    | dari "siapa yang menyetujui".
    |
    | Statusnya TIDAK berubah. Dokumennya sudah Approved sejak disetujui; yang
    | berpindah hanya mejanya.
    |--------------------------------------------------------------------------
    */
    public function verify(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.verify')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.verify.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $realization->finance_status)
                !== CashAdvanceRealization::FINANCE_APPROVED
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.verify.only_received'),
                ], 422);
            }

            if (
                strtoupper((string) $realization->difference_type)
                !== CashAdvanceRealization::DIFFERENCE_REIMBURSE
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.verify.only_reimburse'),
                ], 422);
            }

            /* Sudah pernah diteruskan: tidak ada yang perlu diantar dua kali. */
            if ($realization->verified_at !== null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.verify.already_forwarded'),
                ], 422);
            }

            $catatan = $this->clean($validated['notes'] ?? '') ?: null;

            $realization->update([
                'verified_by' => $user->id,
                'verified_at' => now(),
                'verification_notes' => $catatan,
            ]);

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_FORWARDED,
                CashAdvanceRealization::FINANCE_APPROVED,
                CashAdvanceRealization::FINANCE_APPROVED,
                $user,
                $catatan,
            );

            DB::commit();

            $realization->refresh();

            try {
                app(CashAdvanceRealizationNotificationService::class)
                    ->notifyDifferenceSettlementRequest($realization);

                app(CashAdvanceRealizationMailService::class)
                    ->sendDifferenceSettlementRequest($realization);
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notifikasi pembayaran gagal dibuat', [
                    'realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.verify.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                    'finance_status' => $realization->finance_status,
                    'scheduled_payment_date' => $realization->scheduled_payment_date,
                ],
            ], 200);
        } catch (DecryptException | ModelNotFoundException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi FPU] Verify error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.verify.failed'),
            ], 500);
        }
    }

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
        if (!$user || !$user->hasPermission('cash_advance_realization.unreceive')) {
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

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | YANG DITARIK KEMBALI KOLOM FINANCE, BUKAN KOLOM STATUS.
            |
            | Persetujuan dokumennya tidak pernah dicabut saat Finance
            | membatalkan penerimaan berkas -- yang mundur hanya perjalanan di
            | Finance. Karena itu layanannya diarahkan ke finance_status, dan
            | kolom status dibiarkan tetap APPROVED.
            |
            | Ketiga cabang kini menunggu di nilai yang sama, jadi tidak ada
            | lagi yang perlu ditebak dari jenis selisihnya.
            */
            $hasil = app(ReceiptReversalService::class)->revert(
                document: $realization,
                approvedStatus: CashAdvanceRealization::FINANCE_WAITING,
                receivedStatus: CashAdvanceRealization::FINANCE_ON_CHECKING,
                user: $user,
                permission: 'cash_advance_realization.unreceive',
                notes: $validated['notes'],
                statusColumn: 'finance_status',
            );

            if (!$hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __($hasil['message_key']),
                ], $hasil['status']);
            }

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_UNRECEIVED,
                CashAdvanceRealization::FINANCE_ON_CHECKING,
                CashAdvanceRealization::FINANCE_WAITING,
                $user,
                $validated['notes'],
            );

            DB::commit();

            $realization->refresh();

            /*
            | Pemohon dikabari SESUDAH transaksinya tuntas.
            |
            | Tanggal pembayarannya sudah pernah dikirim ke dia lewat email;
            | sekarang tanggal itu batal. Kalau ia tidak diberi tahu, yang
            | terjadi adalah ia menunggu uang pada hari yang tidak akan
            | pernah datang.
            */
            try {
                app(CashAdvanceRealizationNotificationService::class)->notifyReceiptReverted(
                    $realization,
                    $user,
                    $hasil['scheduled_date'],
                    $validated['notes'],
                );

                /*
                | Lewat email juga, bukan hanya di dalam aplikasi.
                |
                | Tanggal pembayarannya sudah pernah dikirim ke pemohon lewat
                | email; pembatalannya harus sampai lewat jalan yang sama.
                */
                app(CashAdvanceRealizationMailService::class)->sendReceiptReverted(
                    $realization,
                    $user,
                    $validated['notes'],
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi] Notify batal terima gagal', [
                    'id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('fund_request_messages.receipt_reversal.success'),
                'data' => [
                    'id' => $realization->id,
                    'status' => $realization->status,
                ],
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi] Batal terima gagal', [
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

        if (!$user || !$user->hasPermission('cash_advance_realization.receive')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.receive.forbidden'),
            ], 403);
        }

        $validated = $request->validate($this->bulkDocumentRules());

        $hasil = $this->processBulkDocuments(
            $validated['public_ids'],
            '[Realisasi FPU] Bulk receive',
            function (string $publicId) use ($user): string {
                $dokumen = DB::transaction(function () use ($publicId, $user): CashAdvanceRealization {
                    $terlihat = $this->findVisibleRealization($publicId, $user);

                    if (!$terlihat) {
                        throw new BulkDocumentActionException('-', __('bulk_action.not_found'));
                    }

                    $terkunci = CashAdvanceRealization::query()->lockForUpdate()->find($terlihat->id);

                    if (
                        strtoupper((string) $terkunci->status) !== CashAdvanceRealization::STATUS_APPROVED
                        || strtoupper((string) $terkunci->finance_status) !== CashAdvanceRealization::FINANCE_WAITING
                    ) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->realization_number,
                            __('cash_advance_realization_messages.receive.only_approved'),
                        );
                    }

                    /* Penjagaan yang sama dengan receive() satuan. */
                    if (
                        strtoupper((string) $terkunci->difference_type) === CashAdvanceRealization::DIFFERENCE_RETURN
                        && !$this->percobaanBerjalan($terkunci)
                    ) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->realization_number,
                            __('cash_advance_realization_messages.receive.awaiting_return_proof'),
                        );
                    }

                    $diterimaPada = now();

                    /* Sama persis dengan receive() satuan: satu nilai untuk ketiganya. */
                    $terkunci->update([
                        'finance_status' => CashAdvanceRealization::FINANCE_ON_CHECKING,

                        'received_by' => $user->id,
                        'received_at' => $diterimaPada,
                        /* Jadwalnya dibentuk saat disetujui -- lihat receive() satuan. */
                    ]);

                    return $terkunci;
                });

                $this->notifyReceiptStage($dokumen, $user);

                return (string) $dokumen->realization_number;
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
    private function notifyReceiptStage(CashAdvanceRealization $dokumen, $user): void
    {
        try {
            $notificationService = app(CashAdvanceRealizationNotificationService::class);
            $mailService = app(CashAdvanceRealizationMailService::class);

            $notificationService->notifyReceived($dokumen, $user);
            $mailService->sendReceived($dokumen, $user);

            /*
            | TIDAK ADA PERMINTAAN APA PUN DI SINI LAGI.
            |
            | Dahulu cabang pengembalian diminta mengembalikan dananya pada
            | saat ini juga. Sejak urutannya diubah, pemohon sudah
            | mengembalikannya SEBELUM berkasnya diterima -- memintanya
            | sekarang berarti menyuruhnya mengerjakan sesuatu yang baru saja
            | ia selesaikan. Permintaannya kini dikirim saat approval tuntas.
            |
            | Pembayar kekurangan juga tidak dipanggil di sini: dokumennya
            | baru diterima, belum disetujui. Ia dipanggil pada verify(),
            | setelah persetujuannya turun.
            */
        } catch (\Throwable $notifyError) {
            Log::error('[Realisasi FPU] Notify received gagal', [
                'cash_advance_realization_id' => $dokumen->id,
                'message' => $notifyError->getMessage(),
            ]);
        }
    }

    public function bulkReimburseDifference(Request $request): JsonResponse
    {
        return $this->processBulkDifference(
            $request,
            CashAdvanceRealization::DIFFERENCE_REIMBURSE,
            self::PERMISSION_PREFIX . '.reimburse',
            'reimburse',
            '[Realisasi FPU] Bulk reimburse',
        );
    }

    /** Inti kedua tindakan massal penyelesaian selisih. */
    private function processBulkDifference(
        Request $request,
        string $expectedDifferenceType,
        string $permission,
        string $messageKey,
        string $logTag,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission($permission)) {
            return response()->json([
                'success' => false,
                'message' => __("cash_advance_realization_messages.{$messageKey}.forbidden"),
            ], 403);
        }

        /*
        | Tanpa lampiran.
        |
        | Yang tersisa di sini hanya pembayaran kekurangan oleh Finance, dan
        | buktinya memang tidak diwajibkan. Pengembalian dana -- satu-satunya
        | yang berbukti wajib -- sengaja tidak punya tindakan massal.
        */
        $validated = $request->validate($this->bulkDocumentRules());

        $hasil = $this->processBulkDocuments(
            $validated['public_ids'],
            $logTag,
            function (string $publicId) use ($user, $expectedDifferenceType, $messageKey): string {
                $realization = DB::transaction(function () use (
                    $publicId,
                    $user,
                    $expectedDifferenceType,
                    $messageKey,
                ): CashAdvanceRealization {
                    $terlihat = $this->findVisibleRealization($publicId, $user);

                    if (!$terlihat) {
                        throw new BulkDocumentActionException('-', __('bulk_action.not_found'));
                    }

                    $terkunci = CashAdvanceRealization::query()
                        ->lockForUpdate()
                        ->find($terlihat->id);

                    if (
                        strtoupper((string) $terkunci->status)
                        !== CashAdvanceRealization::FINANCE_APPROVED
                    ) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->realization_number,
                            __("cash_advance_realization_messages.{$messageKey}.only_received"),
                        );
                    }

                    /*
                    | Jenis selisih harus cocok dengan tindakannya, sama seperti
                    | pada versi satuan: kekurangan tidak boleh ditutup lewat
                    | jalur pengembalian, dan sebaliknya.
                    */
                    if (
                        strtoupper((string) $terkunci->difference_type)
                        !== $expectedDifferenceType
                    ) {
                        throw new BulkDocumentActionException(
                            (string) $terkunci->realization_number,
                            __("cash_advance_realization_messages.{$messageKey}.wrong_difference"),
                        );
                    }

                    $terkunci->update([
                        /* Statusnya sudah APPROVED sejak Finance menyetujui. */
                        'settled_by' => $user->id,
                        'settled_at' => now(),
                        'settlement_amount' => round(abs((float) $terkunci->difference_amount), 2),
                    ]);

                    return $terkunci;
                });

                try {
                    app(CashAdvanceRealizationNotificationService::class)
                        ->notifySettled($realization, $user);

                    app(CashAdvanceRealizationMailService::class)
                        ->sendSettled($realization, $user);
                } catch (\Throwable $notifyError) {
                    Log::error('[Realisasi FPU] Notify bulk settled gagal', [
                        'realization_id' => $realization->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }

                return (string) $realization->realization_number;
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
    | Pemohon menyatakan sisa dananya sudah dikembalikan
    |--------------------------------------------------------------------------
    | UANGNYA BERPINDAH DI LUAR SISTEM. Pemohon mentransfer atau menyerahkan
    | sisa dananya ke Finance, lalu menandainya di sini. Yang direkam aksi ini
    | hanya pengakuan beserta buktinya -- tidak ada uang yang berpindah karena
    | tombol ini ditekan.
    |
    | YANG MENEKAN HARUS PEMOHONNYA SENDIRI.
    |
    | Ini pembeda terbesarnya dari pembayaran kekurangan di seberangnya. Yang
    | membayar kekurangan adalah Finance, dan Finance boleh mengerjakan dokumen
    | siapa pun. Yang mengembalikan sisa dana adalah orang yang memegang
    | uangnya, dan hanya satu orang yang memegang uang itu: pemohon dokumen
    | ini. Tanpa penjagaan di bawah, siapa pun pemegang izin bisa menyatakan
    | uang orang lain sudah kembali -- dan dokumennya tertutup sementara
    | uangnya masih di tangan orang yang tidak pernah diminta mengembalikannya.
    |
    | PENGAKUANNYA TIDAK MENUTUP DOKUMEN.
    |
    | Statusnya berhenti di RETURN DECLARED, bukan SETTLED. Yang mengaku adalah
    | pihak yang berkepentingan atas pengakuannya sendiri; yang berhak menyebut
    | uangnya benar-benar masuk adalah yang menghitungnya, dan itu Finance --
    | lihat confirmReturnDifference() di bawah.
    |
    | Hari pembayaran TIDAK diperiksa di sini. Yang dibatasi hari kasir adalah
    | uang yang keluar dari kas, sedangkan ini uang yang masuk, dan tanggal
    | transfernya sudah lewat sebelum layar ini dibuka. Pemeriksaannya ada di
    | langkah konfirmasi, di meja yang memang memakai kalender itu.
    |--------------------------------------------------------------------------
    */
    public function returnDifference(
        string $publicId,
        Request $request,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.return')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.return.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
            'settlement_amount' => ['required', 'numeric', 'min:0'],

            /*
            | Bukti transfer WAJIB.
            |
            | Yang menyerahkan uang adalah pihak yang berkepentingan atas
            | pengakuannya sendiri. Tanpa bukti, Finance diminta mengonfirmasi
            | sesuatu yang tidak bisa ia periksa.
            */
            'attachments' => ['required', 'array'],
            'attachments.*' => [
                'file',
                'mimes:' . self::ATTACHMENT_MIMES,
                'max:' . self::ATTACHMENT_MAX_KB,
            ],
        ], [
            'attachments.required' => __(
                'cash_advance_realization_messages.return.attachment_required',
            ),
        ]);

        DB::beginTransaction();

        $storedPaths = [];

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | DIUNGGAH SEBELUM BERKASNYA DITERIMA FINANCE.
            |
            | Dahulu pemohon baru boleh menyatakan sesudah Finance menerima
            | dokumennya, sehingga Finance memeriksa dua kali: sekali saat
            | menerima berkas, sekali lagi saat buktinya menyusul.
            |
            | Sekarang buktinya sudah ada lebih dulu, dan Finance memeriksa
            | keduanya sekaligus dalam satu kali duduk.
            */
            if (
                strtoupper((string) $realization->status) !== CashAdvanceRealization::STATUS_APPROVED
                || strtoupper((string) $realization->finance_status) !== CashAdvanceRealization::FINANCE_WAITING
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.return.only_received'),
                ], 422);
            }

            if (
                strtoupper((string) $realization->difference_type)
                !== CashAdvanceRealization::DIFFERENCE_RETURN
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.return.wrong_difference'),
                ], 422);
            }

            if (!$this->isRequesterOf($realization, $user)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.return.only_requester'),
                ], 403);
            }

            /*
            | Nominalnya harus sama persis dengan selisih dokumen. Pengembalian
            | sebagian tidak bisa dicatat: dokumennya hanya punya satu tempat
            | untuk satu angka, jadi sisa yang belum kembali tidak akan punya
            | tempat tinggal.
            */
            $expectedAmount = round(abs((float) $realization->difference_amount), 2);
            $paidAmount = round((float) $validated['settlement_amount'], 2);

            if ($paidAmount !== $expectedAmount) {
                DB::rollBack();

                $pesan = __('cash_advance_realization_messages.return.amount_mismatch', [
                    'expected' => angka($expectedAmount, 0),
                    'given' => angka($paidAmount, 0),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => $pesan,
                    'errors' => ['settlement_amount' => [$pesan]],
                ], 422);
            }

            $dinyatakanPada = now();
            $catatan = $this->clean($validated['notes'] ?? '') ?: null;

            /*
            | STATUS FINANCE TIDAK BERGERAK.
            |
            | Yang menyatakan pemohon, bukan Finance, dan dokumennya memang
            | masih menunggu diterima. Yang memindahkannya ke ON CHECKING
            | tetap Finance, saat ia menerima berkas beserta bukti ini.
            */
            $realization->update([
                'return_declared_by' => $user->id,
                'return_declared_at' => $dinyatakanPada,
                'return_declaration_notes' => $catatan,

                /*
                | Nominalnya ikut direkam sekarang, bukan menunggu konfirmasi.
                | Angka yang diakui pemohon adalah bagian dari pengakuannya;
                | menyimpannya belakangan berarti layar Finance menampilkan
                | angka yang tidak pernah benar-benar dinyatakan siapa pun.
                */
                'settlement_amount' => $paidAmount,
            ]);

            /*
            | Barisnya sendiri untuk percobaan ini.
            |
            | Nomornya dihitung dari yang sudah ada, di dalam transaksi yang
            | sudah mengunci dokumennya -- jadi dua pernyataan yang tiba
            | bersamaan tidak bisa melahirkan dua percobaan bernomor sama.
            */
            $percobaan = CashAdvanceRealizationReturnDeclaration::create([
                'cash_advance_realization_id' => $realization->id,
                'attempt' => 1 + (int) CashAdvanceRealizationReturnDeclaration::query()
                    ->where('cash_advance_realization_id', $realization->id)
                    ->max('attempt'),
                'declared_by' => $user->id,
                'declared_at' => $dinyatakanPada,
                'declared_amount' => $paidAmount,
                'declaration_notes' => $catatan,
                'status' => CashAdvanceRealizationReturnDeclaration::STATUS_PENDING,
            ]);

            $storedPaths = $this->storeAttachments(
                $request,
                $realization,
                CashAdvanceRealizationAttachment::TYPE_SETTLEMENT,
            );

            /*
            | Buktinya diikat ke percobaan ini.
            |
            | Tanpa ini, bukti yang ditolak pada percobaan pertama berbaur
            | dengan bukti percobaan kedua dalam satu daftar, dan yang
            | membacanya tidak punya cara membedakan mana yang keliru.
            |
            | Diikat lewat jalur yang baru saja ditulis, bukan "semua
            | SETTLEMENT milik dokumen ini": yang kedua akan ikut menyeret
            | bukti percobaan sebelumnya.
            */
            if ($storedPaths !== []) {
                CashAdvanceRealizationAttachment::query()
                    ->where('cash_advance_realization_id', $realization->id)
                    ->where('attachment_type', CashAdvanceRealizationAttachment::TYPE_SETTLEMENT)
                    ->whereNull('return_declaration_id')
                    ->whereIn('filepath', $storedPaths)
                    ->update(['return_declaration_id' => $percobaan->id]);
            }

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_RETURN_DECLARED,
                CashAdvanceRealization::FINANCE_WAITING,
                CashAdvanceRealization::FINANCE_WAITING,
                $user,
                $catatan,
            );

            DB::commit();

            $realization->refresh();

            try {
                $notificationService->notifyReturnDeclared($realization, $user);

                $mailService->sendReturnDeclared($realization, $user);
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notify pernyataan pengembalian gagal', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.return.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                    'return_declared_at' => $realization->return_declared_at,

                    'settlement_attachments' => $this->transformSettlementAttachments(
                        $realization->load('attachments'),
                    ),
                ],
            ], 200);
        } catch (DecryptException | ModelNotFoundException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Realisasi FPU] Pernyataan pengembalian error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.return.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Finance menyetujui -- ujung ketiga cabang
    |--------------------------------------------------------------------------
    | SATU AKSI UNTUK TIGA CABANG, dan itu yang membuat tahap Finance cukup
    | berisi tiga status.
    |
    | Dahulu ada tiga tombol berbeda -- konfirmasi pengembalian, approve
    | tanpa selisih, dan teruskan ke pembayaran -- masing-masing dengan
    | statusnya sendiri. Bagi yang mengerjakannya, ketiganya satu pekerjaan
    | yang sama: memeriksa berkasnya lalu menyatakan beres. Yang berbeda
    | hanya apa yang terjadi SESUDAHNYA, dan itu bukan urusan tombolnya.
    |
    | IZINNYA TETAP TERPISAH MENURUT CABANG.
    |
    | Satu tombol tidak berarti satu izin. Menyetujui uang yang masuk,
    | menyetujui angka yang pas, dan meneruskan pembayaran keluar adalah tiga
    | tanggung jawab yang boleh dipegang orang berbeda -- dan matriks yang
    | sudah terlanjur diatur tidak perlu disusun ulang hanya karena
    | tombolnya disatukan.
    |
    | Yang terjadi sesudahnya, per cabang:
    |
    |   Nilainya PAS    : selesai. Tidak ada uang yang berpindah.
    |   Realisasi LEBIH : selesai. Uang pemohon sudah masuk, buktinya sudah
    |                     diperiksa, dan percobaannya ditutup sebagai sah.
    |   Realisasi KURANG: dokumennya berpindah ke meja pembayar. Persetujuan
    |                     ini SEKALIGUS yang meneruskannya -- pemeriksa tidak
    |                     perlu menekan tombol kedua untuk mengantarkan apa
    |                     yang baru saja ia setujui.
    |--------------------------------------------------------------------------
    */
    public function financeApprove(
        string $publicId,
        Request $request,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],

            /* Bukti tambahan dari sisi Finance -- mutasi rekening, misalnya. */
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

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $realization->finance_status)
                !== CashAdvanceRealization::FINANCE_ON_CHECKING
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.finance_approve.only_on_checking'),
                ], 422);
            }

            $jenis = strtoupper((string) $realization->difference_type);

            /*
            | Izin dipilih menurut cabangnya, sesudah dokumennya dikunci.
            | Dibaca dari dokumen, bukan dari kiriman layar: yang menentukan
            | tanggung jawab siapa adalah arah uangnya, dan arah itu milik
            | dokumennya.
            */
            $izin = $this->izinApproveFinance($jenis);

            if (!$user || !$user->hasPermission($izin)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.finance_approve.forbidden'),
                ], 403);
            }

            $sekarang = now();
            $catatan = $this->clean($validated['notes'] ?? '') ?: null;

            $perubahan = [
                'finance_status' => CashAdvanceRealization::FINANCE_APPROVED,
                'settled_by' => $user->id,
                'settled_at' => $sekarang,
                'settlement_notes' => $catatan,
            ];

            /*
            | CABANG KEKURANGAN BELUM SELESAI DI SINI.
            |
            | Persetujuan ini menyatakan dokumennya benar, bukan bahwa uangnya
            | sudah berpindah. Masih ada dua langkah sesudahnya: diteruskan ke
            | meja pembayar (verify), lalu dibayarkan sesuai jadwal.
            |
            | Karena itu settled_* tidak diisi -- yang mengisinya nanti si
            | pembayar. Yang dibentuk di sini justru JADWALNYA: acuan tanggal
            | pembayaran adalah hari dokumennya disetujui, bukan hari berkasnya
            | diterima.
            */
            if ($jenis === CashAdvanceRealization::DIFFERENCE_REIMBURSE) {
                unset($perubahan['settled_by'], $perubahan['settled_at'], $perubahan['settlement_notes']);

                $perubahan['scheduled_payment_date'] = $this->freezePaymentDate(
                    'REALISASI',
                    $sekarang,
                    $realization->transaction_category_id,
                );
            }

            $realization->update($perubahan);

            /* Cabang pengembalian: percobaannya ditutup sebagai sah. */
            if ($jenis === CashAdvanceRealization::DIFFERENCE_RETURN) {
                $this->percobaanBerjalan($realization)?->update([
                    'status' => CashAdvanceRealizationReturnDeclaration::STATUS_CONFIRMED,
                    'reviewed_by' => $user->id,
                    'reviewed_at' => $sekarang,
                    'review_notes' => $catatan,
                ]);
            }

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_APPROVED,
                CashAdvanceRealization::FINANCE_ON_CHECKING,
                CashAdvanceRealization::FINANCE_APPROVED,
                $user,
                $catatan,
            );

            $storedPaths = $this->storeAttachments(
                $request,
                $realization,
                CashAdvanceRealizationAttachment::TYPE_SETTLEMENT,
            );

            DB::commit();

            $realization->refresh();

            try {
                $notificationService->notifyFinanceApproved($realization, $user);

                $mailService->sendFinanceApproved($realization, $user);
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notify approve Finance gagal', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.finance_approve.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                    'finance_status' => $realization->finance_status,

                    'settlement_attachments' => $this->transformSettlementAttachments(
                        $realization->load('attachments'),
                    ),
                ],
            ], 200);
        } catch (DecryptException | ModelNotFoundException $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->cleanupStoredFiles($storedPaths);

            Log::error('[Realisasi FPU] Approve Finance error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.finance_approve.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Finance menolak pernyataan pengembalian
    |--------------------------------------------------------------------------
    | Tanpa pintu ini, langkah konfirmasi jadi perangkap. Uang yang ternyata
    | tidak pernah masuk -- salah rekening, bukti keliru, nominalnya kurang --
    | menyisakan dokumen yang tidak bisa dikonfirmasi dan tidak bisa pula
    | dibatalkan, sehingga Finance tinggal punya dua pilihan: mengakui uang
    | yang tidak ia terima, atau membiarkannya menggantung selamanya.
    |
    | Dokumennya kembali ke RECEIVED, bukan ke status lain: tempatnya sebelum
    | pemohon menyatakan, dan dari sana pemohon bisa menyatakannya lagi dengan
    | bukti yang benar.
    |
    | Percobaan yang ditolak TETAP TERSIMPAN sebagai barisnya sendiri, lengkap
    | dengan alasan penolakannya dan bukti yang diunggahnya. Pemohon yang
    | ditolak dua kali perlu bisa membaca lagi apa yang salah pada percobaan
    | pertamanya, dan tidak seorang pun boleh kehilangan kenyataan bahwa
    | dokumen ini sempat ditolak sebelum akhirnya diterima.
    |
    | Izinnya terpisah dari konfirmasi, sejalan dengan receive dan unreceive:
    | mengonfirmasi menutup dokumen, menolak melemparkannya kembali ke pemohon
    | beserta alasan yang akan ia baca.
    |--------------------------------------------------------------------------
    */
    public function rejectReturnDeclaration(
        string $publicId,
        Request $request,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission(self::PERMISSION_PREFIX . '.reject_return')) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.reject_return.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                strtoupper((string) $realization->finance_status)
                !== CashAdvanceRealization::FINANCE_ON_CHECKING
                || strtoupper((string) $realization->difference_type)
                !== CashAdvanceRealization::DIFFERENCE_RETURN
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.reject_return.only_declared'),
                ], 422);
            }

            $alasan = $this->clean($validated['reason']);
            $ditolakPada = now();

            /* Ditutup lebih dulu, selagi nilainya masih yang ditolak. */
            $this->percobaanBerjalan($realization)?->update([
                'status' => CashAdvanceRealizationReturnDeclaration::STATUS_REJECTED,
                'reviewed_by' => $user->id,
                'reviewed_at' => $ditolakPada,
                'review_notes' => $alasan,
            ]);

            /*
            | Dokumennya mundur ke "menunggu diterima".
            |
            | Buktinya ditolak, jadi yang ditunggu sekarang pemohon lagi --
            | persis keadaan sebelum ia menyatakan. Penerimaan berkasnya ikut
            | ditarik supaya Finance tidak menerima dua kali untuk satu
            | dokumen yang sama.
            */
            $realization->update([
                'finance_status' => CashAdvanceRealization::FINANCE_WAITING,
                'received_by' => null,
                'received_at' => null,

                /*
                | Ketiga kolom cermin ini dikosongkan supaya dokumennya
                | kembali terbaca sebagai "belum dinyatakan" -- riwayat
                | lengkapnya sudah aman di barisnya sendiri.
                */
                'return_declared_by' => null,
                'return_declared_at' => null,
                'return_declaration_notes' => __(
                    'cash_advance_realization_messages.reject_return.rejected_note',
                    ['reason' => $alasan],
                ),
                'settlement_amount' => null,
            ]);

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_RETURN_REJECTED,
                CashAdvanceRealization::FINANCE_ON_CHECKING,
                CashAdvanceRealization::FINANCE_WAITING,
                $user,
                $alasan,
            );

            DB::commit();

            $realization->refresh();

            try {
                $notificationService->notifyReturnRejected($realization, $user, $alasan);

                $mailService->sendReturnRejected($realization, $user, $alasan);
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notify penolakan pengembalian gagal', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('cash_advance_realization_messages.reject_return.success'),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                ],
            ], 200);
        } catch (DecryptException | ModelNotFoundException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Realisasi FPU] Penolakan pengembalian error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.reject_return.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Boleh menyetujui dokumen ini di tahap Finance.
     *
     * Izinnya dipilih menurut arah uangnya, sama persis dengan yang dipakai
     * financeApprove(). Ditulis sekali di sini lalu dibaca keduanya: aturan
     * yang disalin akan berselisih, dan yang berselisih di sini menampilkan
     * tombol yang servernya tolak.
     */
    private function bolehApproveFinance($user, CashAdvanceRealization $realization): bool
    {
        if (!$user) {
            return false;
        }

        return $user->hasPermission(
            $this->izinApproveFinance(strtoupper((string) $realization->difference_type)),
        );
    }

    /**
     * Izin yang berlaku untuk tombol Approve, menurut arah uangnya.
     *
     * Ditulis sekali lalu dibaca server maupun penentu tombolnya. Aturan yang
     * disalin akan berselisih, dan yang berselisih di sini menampilkan tombol
     * yang servernya tolak.
     *
     * .verify TIDAK dipakai di sini: ia milik langkah berikutnya --
     * meneruskan dokumen yang sudah disetujui ke meja pembayar -- dan itu
     * pekerjaan yang berbeda dari menyetujuinya.
     */
    private function izinApproveFinance(string $jenis): string
    {
        return match ($jenis) {
            CashAdvanceRealization::DIFFERENCE_RETURN => self::PERMISSION_PREFIX . '.confirm_return',
            default => self::PERMISSION_PREFIX . '.finalize',
        };
    }

    /**
     * Mencatat satu peristiwa pada riwayat proses Finance.
     *
     * Dipanggil DI DALAM transaksi aksinya, bukan sesudahnya: riwayat yang
     * tersimpan sementara aksinya gagal menceritakan sesuatu yang tidak
     * pernah terjadi, dan riwayat yang berbohong lebih buruk daripada tidak
     * ada riwayat.
     *
     * Statusnya disebutkan oleh pemanggil, bukan dibaca dari dokumennya:
     * saat ini dipanggil, sebagian pemanggil sudah menulis status barunya
     * dan sebagian belum.
     */
    private function catatFinance(
        CashAdvanceRealization $realization,
        string $event,
        ?string $dari,
        ?string $ke,
        $user,
        ?string $catatan = null,
    ): void {
        CashAdvanceRealizationFinanceLog::create([
            'cash_advance_realization_id' => $realization->id,
            'event' => $event,
            'from_status' => $dari,
            'to_status' => $ke,
            'actor_id' => $user?->id,
            'occurred_at' => now(),
            'notes' => $catatan,
        ]);
    }

    /**
     * Percobaan pengembalian yang sedang menunggu diperiksa, bila ada.
     *
     * Dicari menurut STATUS-nya, bukan menurut yang terbaru. Percobaan
     * terbaru belum tentu yang menunggu -- dan menutup percobaan yang sudah
     * ditolak sekali lagi akan menimpa alasan penolakan yang justru sedang
     * dibaca pemohon.
     */
    private function percobaanBerjalan(
        CashAdvanceRealization $realization,
    ): ?CashAdvanceRealizationReturnDeclaration {
        return CashAdvanceRealizationReturnDeclaration::query()
            ->where('cash_advance_realization_id', $realization->id)
            ->where('status', CashAdvanceRealizationReturnDeclaration::STATUS_PENDING)
            ->orderByDesc('attempt')
            ->first();
    }

    /**
     * Apakah user ini pemohon dokumen tersebut.
     *
     * Diteruskan ke service approval, BUKAN dihitung ulang di sini. Aturannya
     * sudah dipakai menentukan siapa yang tidak boleh menyetujui dokumennya
     * sendiri; dua definisi "pemohon" yang berdiri sendiri-sendiri pada
     * akhirnya akan berselisih, dan yang berselisih di sini menentukan siapa
     * yang boleh menyatakan uang sudah kembali.
     */
    private function isRequesterOf(CashAdvanceRealization $realization, $user): bool
    {
        if (!$user instanceof User) {
            return false;
        }

        return app(CashAdvanceRealizationApprovalService::class)
            ->isRequester($realization, $user);
    }

    /** Finance membayar kekurangan kepada pemohon. Bukti opsional. */
    public function reimburseDifference(
        string $publicId,
        Request $request,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
    ): JsonResponse {
        return $this->closeDifference(
            $publicId,
            $request,
            $notificationService,
            $mailService,
            CashAdvanceRealization::DIFFERENCE_REIMBURSE,
            self::PERMISSION_PREFIX . '.reimburse',
            'reimburse',
            attachmentRequired: false,
        );
    }

    /**
     * Penutupan selisih di cabang KEKURANGAN.
     *
     * Dahulu melayani kedua cabang sekaligus, karena keduanya memang satu
     * peristiwa: Finance menekan tombol, dokumennya tertutup. Cabang
     * pengembalian kini dua peristiwa di dua meja -- pemohon menyatakan,
     * Finance mengonfirmasi -- sehingga ia punya jalurnya sendiri di
     * returnDifference() dan confirmReturnDifference().
     *
     * Parameternya sengaja DIPERTAHANKAN apa adanya. Menyederhanakannya
     * menjadi khusus-kekurangan berarti menghapus penjagaan jenis selisih
     * dan permission dari badannya, dan penjagaan itu yang membuat satu
     * cabang tidak bisa menutup dokumen cabang lain.
     */
    private function closeDifference(
        string $publicId,
        Request $request,
        CashAdvanceRealizationNotificationService $notificationService,
        CashAdvanceRealizationMailService $mailService,
        string $expectedDifferenceType,
        string $permission,
        string $messageKey,
        bool $attachmentRequired,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission($permission)) {
            return response()->json([
                'success' => false,
                'message' => __("cash_advance_realization_messages.{$messageKey}.forbidden"),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],

            /*
            | Nominal yang benar-benar diserahkan atau dibayarkan. Kecocokannya
            | dengan selisih dokumen diperiksa setelah dokumennya dikunci, bukan
            | di sini, supaya pembandingnya tidak terbaca dari data basi.
            */
            'settlement_amount' => ['required', 'numeric', 'min:0'],

            /*
            | Aturan berkasnya sengaja sama persis dengan bukti pengeluaran
            | supaya user tidak menghadapi dua batasan berbeda di satu modul.
            */
            'attachments' => [$attachmentRequired ? 'required' : 'nullable', 'array'],
            'attachments.*' => [
                'file',
                'mimes:' . self::ATTACHMENT_MIMES,
                'max:' . self::ATTACHMENT_MAX_KB,
            ],
        ], [
            'attachments.required' => __(
                "cash_advance_realization_messages.{$messageKey}.attachment_required",
            ),
        ]);

        DB::beginTransaction();

        $storedPaths = [];

        try {
            $id = Crypt::decryptString($publicId);

            $realization = CashAdvanceRealization::query()
                ->lockForUpdate()
                ->findOrFail($id);

            /*
            | Dua cabang, dua syarat.
            |
            | Yang membayarkan kekurangan menuntut VERIFIED: pembayar tidak
            | boleh mendahului pemeriksa. Itulah yang menegakkan
            | serah-terimanya -- tanpa ini status pemeriksaannya hanya hiasan
            | yang boleh dilewati.
            |
            | Cabang pengembalian tidak lagi lewat sini -- ia punya dua meja
            | sendiri. Cabangnya tetap ditulis supaya pemanggil yang keliru
            | tertahan di status, bukan menutup dokumen yang salah.
            */
            /*
            | Dibayarkan SESUDAH Finance menyetujui dokumennya.
            |
            | Persetujuan itu sekaligus yang mengantarkannya ke meja ini --
            | lihat financeApprove(). Tanpa verified_at, dokumennya belum
            | pernah diperiksa siapa pun, dan membayar sesuatu yang belum
            | diperiksa persis keadaan yang hendak dihindari pemisahan meja
            | ini sejak awal.
            */
            $belumDisetujui = strtoupper((string) $realization->finance_status)
                !== CashAdvanceRealization::FINANCE_APPROVED;

            if ($belumDisetujui || $realization->verified_at === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __("cash_advance_realization_messages.{$messageKey}.only_received"),
                ], 422);
            }

            /*
            | Jenis selisih dokumen harus cocok dengan aksinya. Tanpa penjagaan
            | ini, kekurangan bisa ditutup lewat jalur pengembalian dan arah
            | perpindahan uangnya tercatat terbalik.
            */
            if (
                strtoupper((string) $realization->difference_type)
                !== $expectedDifferenceType
            ) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __("cash_advance_realization_messages.{$messageKey}.wrong_difference"),
                ], 422);
            }

            /*
            | Nominal yang diserahkan harus sama persis dengan selisih dokumen.
            | Dibandingkan setelah pembulatan 2 desimal supaya galat titik
            | mengambang dari sisi klien tidak menolak angka yang sebenarnya
            | benar.
            |
            | Pembayaran sebagian sengaja tidak diizinkan: dokumennya langsung
            | ditutup begitu aksi ini berhasil, jadi sisa yang belum lunas tidak
            | akan punya tempat untuk dicatat.
            */
            $expectedAmount = round(abs((float) $realization->difference_amount), 2);
            $paidAmount = round((float) $validated['settlement_amount'], 2);

            if ($paidAmount !== $expectedAmount) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __(
                        "cash_advance_realization_messages.{$messageKey}.amount_mismatch",
                        [
                            'expected' => angka($expectedAmount, 0),
                            'given' => angka($paidAmount, 0),
                        ],
                    ),
                    'errors' => [
                        'settlement_amount' => [
                            __(
                                "cash_advance_realization_messages.{$messageKey}.amount_mismatch",
                                [
                                    'expected' => angka($expectedAmount, 0),
                                    'given' => angka($paidAmount, 0),
                                ],
                            ),
                        ],
                    ],
                ], 422);
            }

            /*
            | STATUSNYA TIDAK BERUBAH LAGI.
            |
            | Dokumennya sudah disetujui Finance sebelum sampai ke meja ini.
            | Yang terjadi di sini perpindahan uangnya, dan itu direkam pada
            | kolom settled_* beserta satu baris riwayat -- bukan dengan
            | menambah status keempat yang hanya berarti bagi satu cabang.
            */
            $dibayarPada = now();
            $catatanBayar = $this->clean($validated['notes'] ?? '') ?: null;

            $realization->update([
                'settled_by' => $user->id,
                'settled_at' => $dibayarPada,
                'settlement_notes' => $catatanBayar,
                'settlement_amount' => $paidAmount,
            ]);

            $this->catatFinance(
                $realization,
                CashAdvanceRealizationFinanceLog::EVENT_REIMBURSED,
                CashAdvanceRealization::FINANCE_APPROVED,
                CashAdvanceRealization::FINANCE_APPROVED,
                $user,
                $catatanBayar,
            );

            $storedPaths = $this->storeAttachments(
                $request,
                $realization,
                CashAdvanceRealizationAttachment::TYPE_SETTLEMENT,
            );

            DB::commit();

            $realization->refresh();

            try {
                $notificationService->notifySettled($realization, $user);

                $mailService->sendSettled($realization, $user);
            } catch (\Throwable $notifyError) {
                Log::error('[Realisasi FPU] Notify settled gagal', [
                    'cash_advance_realization_id' => $realization->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __("cash_advance_realization_messages.{$messageKey}.success"),
                'data' => [
                    'id' => $realization->id,
                    'public_id' => $realization->encrypted_id,
                    'status' => $realization->status,
                    'settled_at' => $realization->settled_at,

                    'settlement_attachments' => $this->transformSettlementAttachments(
                        $realization->load('attachments'),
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

            Log::error('[Realisasi FPU] Penyelesaian selisih error', [
                'public_id' => $publicId,
                'difference_type' => $expectedDifferenceType,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __("cash_advance_realization_messages.{$messageKey}.failed"),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Cetakan PDF
    |--------------------------------------------------------------------------
    | Mengikuti pola PR, PO, dan FPU: frontend meminta signed URL berumur
    | pendek, lalu membuka URL itu di tab baru.
    |
    | Cetakan hanya berbahasa Indonesia -- dokumen internal.
    |--------------------------------------------------------------------------
    */
    public function generatePrintUrl(Request $request, string $publicId): JsonResponse
    {
        try {
            $id = (int) Crypt::decryptString($publicId);

            CashAdvanceRealization::query()->findOrFail($id);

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
                'fund-request.cash-advance-realization.print-signed',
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
                'message' => __('cash_advance_realization_messages.print.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[Realisasi FPU] Generate print URL error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.print.url_failed'),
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

            $realization = CashAdvanceRealization::with([
                /*
                | business_trip_id ikut diambil: dari situlah cetakan tahu
                | rinciannya harus dikelompokkan. Tanpa kolom itu di daftar
                | pilih, nilainya selalu null dan perdin tercetak dengan
                | bentuk yang bukan miliknya.
                */
                'cashAdvance:id,advance_number,date,subject,request_type,business_trip_id',
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'transactionCategory:id,code,name',
                'items',
                'creator:id,name',
                'submitter:id,name',
                'receiver:id,name',
                'settler:id,name',
                'items.expenseCategory',
                'items.transactionCategory:id,name',
                'approvals' => function ($query) {
                    $query->orderBy('step_order')->orderBy('id');
                },
            ])->findOrFail($id);

            /*
            | Draft dan dokumen yang masih berjalan belum boleh dicetak:
            | tanda tangan penyetujunya belum lengkap, sehingga hasil cetak
            | bisa disalahpahami sebagai dokumen sah.
            */
            $status = strtoupper(trim((string) $realization->status));

            if (
                !in_array(
                    $status,
                    [
                        /* Tahap Finance punya kolomnya sendiri; APPROVED mencakup semuanya. */
                        CashAdvanceRealization::STATUS_APPROVED,
                    ],
                    true,
                )
            ) {
                return response()->json([
                    'success' => false,
                    'message' => __('cash_advance_realization_messages.print.not_printable'),
                ], 422);
            }

            /*
            | Lampiran hanya diambil kalau memang diminta. Halaman cetak
            | tanpa lampiran tidak perlu membayar pembacaan berkasnya.
            */
            $attachmentPages = [];
            $attachmentOthers = [];

            if ($request->boolean('with_attachments')) {
                $realization->loadMissing('attachments');

                $terpilah = app(PrintAttachmentCollector::class)->collect(
                    $realization->attachments,
                    [
                        'REQUEST' => 'Lampiran Pengajuan',
                        'RECEIPT' => 'Lampiran Penerimaan',
                        'SETTLEMENT' => 'Bukti Penyelesaian',
                    ],
                );

                $attachmentPages = app(PrintAttachmentCollector::class)
                    ->paginate($terpilah['images']);

                $attachmentOthers = $terpilah['others'];
            }

            /*
            | Rincian perjalanan dinas dicetak berkelompok menurut
            | kategorinya, mengikuti FPU yang direalisasikan. Null di luar
            | perdin -- di sana rinciannya memang satu daftar bertanggal.
            */
            $rincianPerdin = $realization->cashAdvance?->business_trip_id !== null
                ? app(BusinessTripExpenseBreakdownService::class)->groupedForPrint(
                    FundRequestArrangedCategory::DOC_REALIZATION,
                    (int) $realization->id,
                    $realization->items,
                    'realization_amount',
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

                $penahan = $penyusun->tripBlocker($realization);

                if ($penahan) {
                    return response()->json([
                        'success' => false,
                        'message' => $penahan,
                    ], 422);
                }

                $trip = $penyusun->tripFor($realization);

                $lampiranTrip = $request->boolean('with_attachments')
                    ? $penyusun->tripAttachments($trip)
                    : ['pages' => [], 'others' => []];

                $pdf = Pdf::loadView('pdf.combined', array_merge(
                    app(BusinessTripController::class)->tripViewData($trip),
                    [
                        'judul' => $realization->realization_number . ' + ' . $trip->trip_number,
                        'gayaDokumen' => 'cash-advance-realization-styles',
                        'badanDokumen' => 'cash-advance-realization-body',
                        'realization' => $realization,
                        'rincianPerdin' => $rincianPerdin,
                        'terbilang' => RupiahWords::of(
                            (float) $realization->total_realization_amount,
                        ),
                        'requester' => $this->buildRequesterSigner($realization),
                        'approvers' => $this->buildApproverSigners($realization),

                        'attachmentPages' => $attachmentPages,
                        'attachmentOthers' => $attachmentOthers,

                        /* Lampiran perdinnya, dipisah dari lampiran dokumen ini. */
                        'tripAttachmentPages' => $lampiranTrip['pages'],
                        'tripAttachmentOthers' => $lampiranTrip['others'],
                    ],
                ))->setPaper('a4', 'portrait');

                return $this->pdfResponse(
                    $pdf->output(),
                    '' . $this->safeFileName(
                        (string) $realization->realization_number . '-' . $trip->trip_number,
                        (string) $realization->id,
                    ),
                );
            }

            $pdf = Pdf::loadView('pdf.cash-advance-realization', [
                'realization' => $realization,
                'rincianPerdin' => $rincianPerdin,
                'terbilang' => RupiahWords::of(
                    (float) $realization->total_realization_amount,
                ),
                'requester' => $this->buildRequesterSigner($realization),
                'approvers' => $this->buildApproverSigners($realization),

                'attachmentPages' => $attachmentPages,
                'attachmentOthers' => $attachmentOthers,
            ])->setPaper('a4', 'portrait');

            /*
            | Nomor realisasi sudah diawali RLS, jadi tidak perlu diberi
            | awalan lagi -- kalau tidak, namanya menjadi RLS-RLS-...
            */
            return $this->pdfResponse(
                $pdf->output(),
                $this->safeFileName(
                    (string) $realization->realization_number,
                    'RLS-' . $realization->id,
                ),
            );
        } catch (DecryptException | ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.print.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[Realisasi FPU] Print error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('cash_advance_realization_messages.print.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Blok tanda tangan "Dibuat Oleh".
     */
    private function buildRequesterSigner(CashAdvanceRealization $realization): object
    {
        return (object) [
            'name' => $realization->submitter?->name ?? $realization->creator?->name ?? '-',
            'signature_file' => $this->signatureFile($realization->requester_signature_path),
            'signed_at' => $realization->requester_signed_at ?? $realization->submitted_at,
        ];
    }

    /**
     * Blok tanda tangan "Disetujui Oleh".
     *
     * Hanya baris yang benar-benar APPROVED yang ikut dicetak; baris SKIPPED
     * pada mode ANY tidak pernah ditandatangani siapa pun.
     */
    private function buildApproverSigners(CashAdvanceRealization $realization)
    {
        return $realization->approvals
            ->filter(
                fn(CashAdvanceRealizationApproval $approval) => strtoupper(
                    trim((string) $approval->status),
                ) === CashAdvanceRealizationApproval::STATUS_APPROVED,
            )
            ->sortBy(
                fn(CashAdvanceRealizationApproval $approval) => sprintf(
                    '%010d-%010d',
                    (int) $approval->step_order,
                    (int) $approval->id,
                ),
            )
            ->map(fn(CashAdvanceRealizationApproval $approval) => (object) [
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

        // inline supaya PDF terbuka langsung di tab, bukan terunduh.
        $response->headers->set(
            'Content-Disposition',
            'inline; filename="' . $fileName . '.pdf"',
        );

        return $response;
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: FPU induk
    |--------------------------------------------------------------------------
    */
    private function resolveRealizableCashAdvance(string $publicId): CashAdvance
    {
        try {
            $id = Crypt::decryptString($publicId);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'cash_advance_public_id' => [
                    __('cash_advance_realization_messages.source.not_found'),
                ],
            ]);
        }

        $cashAdvance = CashAdvance::with('items')->find($id);

        if (!$cashAdvance) {
            throw ValidationException::withMessages([
                'cash_advance_public_id' => [
                    __('cash_advance_realization_messages.source.not_found'),
                ],
            ]);
        }

        if (
            strtoupper((string) $cashAdvance->status)
            !== CashAdvance::STATUS_DISBURSED
        ) {
            throw ValidationException::withMessages([
                'cash_advance_public_id' => [
                    __('cash_advance_realization_messages.source.not_disbursed'),
                ],
            ]);
        }

        /*
        | Dijaga juga oleh unique index parsial pada tabel, tapi diperiksa di
        | sini supaya pesannya jelas alih-alih error constraint.
        |
        | Aturannya harus SAMA PERSIS dengan indeksnya: yang menahan hanya
        | realisasi yang masih hidup. Kalau yang di sini lebih ketat, pemohon
        | ditolak di layar atas sesuatu yang sebenarnya diizinkan basis data.
        */
        $alreadyRealized = CashAdvanceRealization::query()
            ->where('cash_advance_id', $cashAdvance->id)
            ->whereNotIn('status', CashAdvanceRealization::RELEASED_STATUSES)
            ->exists();

        if ($alreadyRealized) {
            throw ValidationException::withMessages([
                'cash_advance_public_id' => [
                    __('cash_advance_realization_messages.source.already_realized'),
                ],
            ]);
        }

        return $cashAdvance;
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: baris realisasi
    |--------------------------------------------------------------------------
    */
    /**
     * Bentuk rinciannya ditentukan FPU induknya.
     *
     * FPU yang bertaut perdin berbentuk berkategori dan berkuantitas; yang
     * lain tetap seperti semula. Dibaca dari business_trip_id FPU-nya,
     * bukan dari kiriman layar -- dokumen yang sudah tersimpan sudah
     * memutuskan perkaranya.
     */
    /**
     * Himpunan keterangan transaksi FPU sumbernya.
     *
     * Dibaca dari FPU-nya setiap kali, bukan disalin ke realisasi: realisasi
     * memang tidak boleh mengubahnya, dan menyimpannya dua kali hanya
     * menciptakan dua kebenaran yang bisa berbeda.
     *
     * @return int[]
     */
    private function transactionCategoryIdsOf(CashAdvance $cashAdvance): array
    {
        return app(TransactionCategorySetService::class)->idsFor($cashAdvance);
    }

    private function decodeItems(mixed $rawItems, CashAdvance $cashAdvance): array
    {
        $rincianPerdin = $cashAdvance->business_trip_id !== null;

        $items = json_decode((string) $rawItems, true);

        if (!is_array($items) || count($items) === 0) {
            throw ValidationException::withMessages([
                'items' => [__('cash_advance_realization_messages.items.required')],
            ]);
        }

        /*
        | Baris FPU yang sah, dipakai memverifikasi cash_advance_item_id dan
        | mengambil nominal pengajuannya. Nilai advance_amount tidak diambil
        | dari payload supaya tidak bisa dimanipulasi dari frontend.
        */
        $advanceItems = $cashAdvance->items->keyBy('id');

        $normalized = [];
        $usedAdvanceItemIds = [];

        foreach ($items as $index => $item) {
            $description = $this->clean($item['description'] ?? '');

            if ($description === '') {
                throw ValidationException::withMessages([
                    'items' => [
                        __('cash_advance_realization_messages.items.description_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            $realizationAmount = round((float) ($item['realization_amount'] ?? 0), 2);

            if ($realizationAmount < 0) {
                throw ValidationException::withMessages([
                    'items' => [
                        __('cash_advance_realization_messages.items.amount_invalid', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            $advanceItemId = isset($item['cash_advance_item_id'])
                && $item['cash_advance_item_id'] !== null
                && $item['cash_advance_item_id'] !== ''
                ? (int) $item['cash_advance_item_id']
                : null;

            $advanceAmount = 0.0;

            if ($advanceItemId !== null) {
                if (!$advanceItems->has($advanceItemId)) {
                    throw ValidationException::withMessages([
                        'items' => [
                            __('cash_advance_realization_messages.items.unknown_source', [
                                'row' => $index + 1,
                            ]),
                        ],
                    ]);
                }

                if (isset($usedAdvanceItemIds[$advanceItemId])) {
                    throw ValidationException::withMessages([
                        'items' => [
                            __('cash_advance_realization_messages.items.duplicate_source', [
                                'row' => $index + 1,
                            ]),
                        ],
                    ]);
                }

                $usedAdvanceItemIds[$advanceItemId] = true;

                $advanceAmount = round(
                    (float) $advanceItems->get($advanceItemId)->amount,
                    2,
                );
            }

            $date = trim((string) ($item['date'] ?? ''));

            /*
            | Rincian perdin tidak bertanggal, mengikuti FPU-nya -- formulir
            | kertasnya memang tidak berkolom tanggal.
            */
            if (!$rincianPerdin && $date === '') {
                throw ValidationException::withMessages([
                    'items' => [
                        __('cash_advance_realization_messages.items.date_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }

            $catatan = $this->clean($item['notes'] ?? '') ?: null;

            /*
            | Baris asal FPU yang dinolkan wajib berketerangan.
            |
            | Rincian perdin diperiksa BusinessTripExpenseBreakdownService;
            | baris non-perdin tidak melewatinya, jadi aturan yang sama
            | ditegakkan di sini -- kalau hanya ada di layar, ia bukan aturan.
            |
            | Baris di luar rencana tidak terkena: yang itu memang boleh
            | dihapus, jadi tidak perlu dinolkan.
            */
            if (
                !$rincianPerdin
                && $advanceItemId !== null
                && $realizationAmount === 0.0
                && $catatan === null
            ) {
                throw ValidationException::withMessages([
                    'items' => [
                        __('cash_advance_realization_messages.items.cancelled_reason_required', [
                            'row' => $index + 1,
                        ]),
                    ],
                ]);
            }
            /*
            | Id baris realisasi lama dibawa formulir supaya barisnya bisa
            | diperbarui di tempat, bukan dihapus lalu dibuat ulang -- id itu
            | dipakai baris lampiran dan nama folder di server.
            */
            $rowId = (int) ($item['id'] ?? 0);

            $normalized[] = [
                'id' => $rowId > 0 ? $rowId : null,
                'cash_advance_item_id' => $advanceItemId,
                'date' => $date !== '' ? $date : null,
                'description' => $description,
                'advance_amount' => $advanceAmount,
                'realization_amount' => $realizationAmount,
                'notes' => $catatan,

                /*
                | Dibawa apa adanya; yang memeriksanya dan menghitung
                | nominalnya adalah BusinessTripExpenseBreakdownService.
                | Kosong pada baris non-perdin.
                */
                /*
                | Keterangan transaksi barisnya, dibawa apa adanya. Yang
                | memeriksa keanggotaannya pada himpunan FPU sumbernya adalah
                | TransactionCategorySetService.
                |
                | Berlaku pada baris perdin maupun bukan -- keterangan
                | transaksi bukan bagian dari bentuk rinciannya.
                */
                'transaction_category_id' => $item['transaction_category_id'] ?? null,

                'expense_category_id' => $rincianPerdin
                    ? ($item['expense_category_id'] ?? null)
                    : null,
                'qty' => $rincianPerdin ? ($item['qty'] ?? null) : null,
                'unit_price' => $rincianPerdin ? ($item['unit_price'] ?? null) : null,
            ];
        }

        return $normalized;
    }

    /**
     * Menulis baris rincian pada dokumen baru.
     *
     * @return array<int, int>  nomor urut baris pada formulir -> id baris
     */
    private function writeItems(CashAdvanceRealization $realization, array $items): array
    {
        $itemIdsByIndex = [];

        foreach ($items as $index => $item) {
            unset($item['id']);

            $row = CashAdvanceRealizationItem::create(
                $item + ['cash_advance_realization_id' => $realization->id],
            );

            $itemIdsByIndex[(int) $index] = (int) $row->id;
        }

        return $itemIdsByIndex;
    }

    /**
     * Menyelaraskan baris rincian dengan isi formulir.
     *
     * Baris lama diperbarui di tempat sehingga id-nya -- yang dipakai baris
     * lampiran dan nama folder di server -- tetap sama. Baris yang hilang dari
     * formulir dihapus beserta lampiran dan berkas fisiknya.
     *
     * @return array<int, int>  nomor urut baris pada formulir -> id baris
     */
    private function syncItems(CashAdvanceRealization $realization, array $items): array
    {
        $existingIds = CashAdvanceRealizationItem::query()
            ->where('cash_advance_realization_id', $realization->id)
            ->pluck('id')
            ->all();

        $itemIdsByIndex = [];
        $keptIds = [];

        foreach ($items as $index => $item) {
            $id = $item['id'];

            unset($item['id']);

            /*
            | Id yang tidak dikenal diperlakukan sebagai baris baru, bukan
            | ditolak: kiriman formulir tidak boleh bisa menyentuh baris milik
            | dokumen lain hanya dengan menebak angka.
            */
            $row = $id !== null && in_array($id, $existingIds, true)
                ? CashAdvanceRealizationItem::query()->find($id)
                : null;

            if ($row) {
                $row->update($item);
            } else {
                $row = CashAdvanceRealizationItem::create(
                    $item + ['cash_advance_realization_id' => $realization->id],
                );
            }

            $itemIdsByIndex[(int) $index] = (int) $row->id;
            $keptIds[] = (int) $row->id;
        }

        $removedIds = array_values(array_diff($existingIds, $keptIds));

        if ($removedIds !== []) {
            $this->purgeItemAttachments($realization, $removedIds);

            CashAdvanceRealizationItem::query()->whereIn('id', $removedIds)->delete();
        }

        return $itemIdsByIndex;
    }

    /**
     * Membuang lampiran dan berkas fisik milik baris yang dihapus.
     *
     * Baris lampirannya dihapus di sini, tidak diserahkan pada cascade foreign
     * key: baris rincian memakai soft delete, sehingga barisnya sebenarnya
     * masih ada di tabel dan cascade tidak pernah terpicu.
     *
     * @param  array<int, int>  $itemIds
     */
    private function purgeItemAttachments(CashAdvanceRealization $realization, array $itemIds): void
    {
        $attachments = CashAdvanceRealizationAttachment::query()
            ->whereIn('cash_advance_realization_item_id', $itemIds)
            ->get();

        foreach ($attachments as $attachment) {
            if ($attachment->filepath && Storage::disk('public')->exists($attachment->filepath)) {
                Storage::disk('public')->delete($attachment->filepath);
            }

            $attachment->delete();
        }

        foreach ($itemIds as $itemId) {
            $folder = "syopv4/uploads/cash_advance_realizations/attachments/{$realization->id}/{$itemId}";

            if (Storage::disk('public')->exists($folder)) {
                Storage::disk('public')->deleteDirectory($folder);
            }
        }
    }

    /**
     * Menghitung total dan selisih.
     *
     * total_advance_amount diambil dari nilai FPU yang dicairkan, bukan dari
     * penjumlahan baris -- baris tambahan di luar rencana tidak boleh
     * menambah nilai yang dianggap sudah diterima pemohon.
     *
     * @return array{advance: float, realization: float, difference: float, difference_type: string}
     */
    private function calculateTotals(CashAdvance $cashAdvance, array $items): array
    {
        $advance = round((float) $cashAdvance->total_amount, 2);

        $realization = round(
            array_sum(array_map(
                fn(array $item) => (float) $item['realization_amount'],
                $items,
            )),
            2,
        );

        $difference = round($advance - $realization, 2);

        return [
            'advance' => $advance,
            'realization' => $realization,
            'difference' => $difference,
            'difference_type' => CashAdvanceRealization::resolveDifferenceType($difference),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Helper: visibilitas
    |--------------------------------------------------------------------------
    */
    private function resolveViewContext($user, string $permission = 'cash_advance_realization.view'): array
    {
        $scope = strtoupper(
            trim((string) ($user->getPermissionScope($permission) ?? 'NONE')),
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
                DB::table('user_roles')->where('user_id', $user->id)->pluck('role_id'),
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

    /**
     * Pembatasan data Realisasi. Approver selalu bisa melihat dokumen yang
     * masuk ke flow-nya, meskipun di luar cabang atau department-nya.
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
                        ? $scopeQuery->where('cash_advance_realizations.created_by', $user->id)
                        : $scopeQuery->whereRaw('1 = 0');

                    return;
                }

                if ($scope === 'OWN_DEPARTMENT') {
                    $departmentIds->isEmpty()
                        ? $scopeQuery->whereRaw('1 = 0')
                        : $scopeQuery->whereIn(
                            'cash_advance_realizations.department_id',
                            $departmentIds->all(),
                        );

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
                            'cash_advance_realizations.branch',
                            $branchIds->map(fn($id) => (string) $id)->all(),
                        )
                        ->whereIn('cash_advance_realizations.department_id', $departmentIds->all());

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
                $visibilityQuery->orWhere('cash_advance_realizations.created_by', $user->id);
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
     * Pembatasan data FPU, dipakai daftar FPU yang siap direalisasi.
     */
    private function applyCashAdvanceVisibilityScope(
        $query,
        $user,
        string $scope,
        $branchIds,
        $departmentIds,
    ): void {
        if ($scope === 'ALL') {
            return;
        }

        if ($scope === 'OWN_DATA') {
            $query->where('cash_advances.created_by', $user->id);

            return;
        }

        if ($scope === 'OWN_DEPARTMENT') {
            $departmentIds->isEmpty()
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('cash_advances.department_id', $departmentIds->all());

            return;
        }

        /* OWN_CABANG = cabang sendiri DAN department sendiri. */
        if ($scope === 'OWN_CABANG') {
            if ($branchIds->isEmpty() || $departmentIds->isEmpty()) {
                $query->whereRaw('1 = 0');

                return;
            }

            $query
                ->whereIn(
                    'cash_advances.branch',
                    $branchIds->map(fn($id) => (string) $id)->all(),
                )
                ->whereIn('cash_advances.department_id', $departmentIds->all());

            return;
        }

        $query->whereRaw('1 = 0');
    }

    private function applyApproverMatch($approvalQuery, $user, $userRoleIds): void
    {
        $approvalQuery->where(function ($approverQuery) use ($user, $userRoleIds) {
            $approverQuery->where(function ($userQuery) use ($user) {
                $userQuery
                    ->where(
                        'cash_advance_realization_approvals.approver_type',
                        CashAdvanceRealizationApproval::APPROVER_TYPE_USER,
                    )
                    ->where('cash_advance_realization_approvals.approver_id', $user->id);
            });

            if ($userRoleIds->isNotEmpty()) {
                $approverQuery->orWhere(function ($roleQuery) use ($userRoleIds) {
                    $roleQuery
                        ->where(
                            'cash_advance_realization_approvals.approver_type',
                            CashAdvanceRealizationApproval::APPROVER_TYPE_ROLE,
                        )
                        ->whereIn(
                            'cash_advance_realization_approvals.approver_id',
                            $userRoleIds->all(),
                        );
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
                    $q->where('cash_advance_realizations.realization_number', 'ILIKE', $searchLike)
                        ->orWhere('cash_advance_realizations.notes', 'ILIKE', $searchLike)
                        ->orWhereHas('cashAdvance', function ($advanceQuery) use ($searchLike) {
                            $advanceQuery
                                ->where('advance_number', 'ILIKE', $searchLike)
                                ->orWhere('subject', 'ILIKE', $searchLike);
                        });
                });
            }
        }

        if ($request->filled('start_date')) {
            $query->whereDate('cash_advance_realizations.date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('cash_advance_realizations.date', '<=', $request->input('end_date'));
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
            && $request->user()?->hasPermission('cash_advance_realization.reimburse')
        ) {
            $query->whereDate(
                'cash_advance_realizations.scheduled_payment_date',
                '=',
                $request->input('scheduled_payment_date'),
            );
        }

        if ($request->filled('status')) {
            $status = strtoupper(trim((string) $request->input('status')));

            if ($status !== '' && !in_array($status, ['ALL', 'SEMUA'], true)) {
                $query->where('cash_advance_realizations.status', $status);
            }
        }

        /*
        | Saringan kedua, berdiri sendiri.
        |
        | Dua pertanyaan yang berbeda -- sudah disetujui siapa, dan sudah
        | sampai mana di Finance -- jadi dua kotak yang berbeda pula.
        | Keduanya boleh dipakai bersamaan: "sudah disetujui DAN masih
        | menunggu diterima Finance" adalah pertanyaan yang wajar.
        */
        if ($request->filled('finance_status')) {
            $financeStatus = strtoupper(trim((string) $request->input('finance_status')));

            if ($financeStatus !== '' && !in_array($financeStatus, ['ALL', 'SEMUA'], true)) {
                $query->where('cash_advance_realizations.finance_status', $financeStatus);
            }
        }

        if ($request->filled('difference_type')) {
            $type = strtoupper(trim((string) $request->input('difference_type')));

            if ($type !== '' && !in_array($type, ['ALL', 'SEMUA'], true)) {
                $query->where('cash_advance_realizations.difference_type', $type);
            }
        }

        if ($request->filled('department_id')) {
            $query->where(
                'cash_advance_realizations.department_id',
                (int) $request->input('department_id'),
            );
        }

        if ($request->filled('branch')) {
            $query->where(
                'cash_advance_realizations.branch',
                (string) $request->input('branch'),
            );
        }

        $this->applyPendingActionFilter($query, $request);
    }

    /*
    |--------------------------------------------------------------------------
    | Filter "butuh aksi"
    |--------------------------------------------------------------------------
    | Selisih baru boleh diselesaikan setelah approval tuntas, jadi penyaringnya
    | selalu memasangkan status APPROVED dengan arah selisihnya. Definisinya
    | disamakan dengan penanda pada daftar supaya baris yang tersaring persis
    | baris yang bertanda.
    |
    | Tidak dijaga permission di sini: penyaringnya hanya mempersempit baris
    | yang memang sudah boleh dilihat user. Yang dijaga permission adalah
    | kemunculan pilihannya di layar.
    |--------------------------------------------------------------------------
    */
    private function applyPendingActionFilter($query, Request $request): void
    {
        if (!$request->filled('pending_action')) {
            return;
        }

        $action = strtoupper(trim((string) $request->input('pending_action')));

        /*
        | Antrean per meja, kini disusun dari STATUS FINANCE.
        |
        | Jenis selisihnya ikut disebutkan pada antrean yang memang hanya
        | ada di satu cabang; yang berlaku untuk ketiganya tidak
        | menyebutnya sama sekali.
        */
        $antrean = match ($action) {
            /* Menunggu berkasnya diterima Finance -- ketiga cabang. */
            'RECEIVE' => [CashAdvanceRealization::FINANCE_WAITING, null],

            /* Pemohon belum menyatakan pengembaliannya. */
            'RETURN' => [
                CashAdvanceRealization::FINANCE_WAITING,
                CashAdvanceRealization::DIFFERENCE_RETURN,
            ],

            /* Di tangan Finance, menunggu disetujui -- ketiga cabang. */
            'APPROVE' => [CashAdvanceRealization::FINANCE_ON_CHECKING, null],

            /* Sudah disetujui, menunggu kekurangannya dibayarkan. */
            'REIMBURSE' => [
                CashAdvanceRealization::FINANCE_APPROVED,
                CashAdvanceRealization::DIFFERENCE_REIMBURSE,
            ],

            default => null,
        };

        if (!$antrean) {
            return;
        }

        [$financeStatus, $differenceType] = $antrean;

        $query->where('cash_advance_realizations.finance_status', $financeStatus);

        /*
        | Jenis selisihnya hanya disaring bila antreannya memang milik satu
        | cabang. Antrean yang berlaku untuk ketiganya mengirim null, dan
        | menyaringnya dengan null akan mengosongkan daftarnya sama sekali.
        */
        if ($differenceType !== null) {
            $query->where('cash_advance_realizations.difference_type', $differenceType);
        }
    }

    private function findVisibleRealization(string $publicId, $user): ?CashAdvanceRealization
    {
        $id = Crypt::decryptString($publicId);

        $context = $this->resolveViewContext($user);

        $query = CashAdvanceRealization::query()->whereKey($id);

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
    | Helper: lampiran
    |--------------------------------------------------------------------------
    */
    /**
     * Menyimpan berkas unggahan menjadi baris lampiran.
     *
     * Dipakai dua jalur: bukti pengeluaran dari pemohon, dan bukti penyelesaian
     * selisih dari Finance. Keduanya berbagi tabel yang sama dan dibedakan lewat
     * $attachmentType, sementara berkas fisiknya dipisah ke subfolder
     * masing-masing agar mudah ditelusuri di server.
     */
    private function storeAttachments(
        Request $request,
        CashAdvanceRealization $realization,
        string $attachmentType = CashAdvanceRealizationAttachment::TYPE_SETTLEMENT,
        string $inputName = 'attachments',
        ?int $itemId = null,
    ): array {
        if (!$request->hasFile($inputName)) {
            return [];
        }

        return $this->persistUploadedFiles(
            $request->file($inputName),
            $realization,
            $attachmentType,
            $itemId,
        );
    }

    /**
     * Menulis berkas unggahan ke disk beserta baris lampirannya.
     *
     * Berkas milik baris rincian masuk ke folder bernomor baris itu:
     *
     *   attachments/{cash_advance_realization_id}/{item_id}/
     *
     * Bukti penyelesaian selisih tidak punya baris induk dan tetap di folder
     * dokumen.
     *
     * @param  array<int, \Illuminate\Http\UploadedFile|null>  $files
     */
    private function persistUploadedFiles(
        array $files,
        CashAdvanceRealization $realization,
        string $attachmentType,
        ?int $itemId,
    ): array {
        $storedPaths = [];

        $subfolder = $attachmentType === CashAdvanceRealizationAttachment::TYPE_SETTLEMENT
            ? 'settlements'
            : 'attachments';

        $folder = "syopv4/uploads/cash_advance_realizations/{$subfolder}/{$realization->id}";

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

            $filename = str_replace('/', '-', (string) $realization->realization_number)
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

            CashAdvanceRealizationAttachment::create([
                'cash_advance_realization_id' => $realization->id,
                'cash_advance_realization_item_id' => $itemId,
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
     * bukan id -- baris baru belum punya id saat berkasnya dipilih.
     *
     * @param  array<int, int>  $itemIdsByIndex
     */
    private function storeLineAttachments(
        Request $request,
        CashAdvanceRealization $realization,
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
                    $realization,
                    CashAdvanceRealizationAttachment::TYPE_REQUEST,
                    $itemId,
                ),
            );
        }

        return $storedPaths;
    }

    /**
     * Memastikan setiap baris rincian punya minimal satu bukti.
     *
     * Dihitung dari gabungan berkas baru dan bukti lama yang tidak dihapus.
     *
     * @param  array<int, int>  $itemIdsByIndex
     * @param  array<int, int>  $deletedIds
     *
     * @throws ValidationException
     */
    private function assertEveryLineHasAttachment(
        Request $request,
        array $itemIdsByIndex,
        array $deletedIds,
        array $items = [],
    ): void {
        $grouped = $request->file('line_attachments');
        $grouped = is_array($grouped) ? $grouped : [];

        $errors = [];

        foreach ($itemIdsByIndex as $index => $itemId) {
            /*
            | BARIS YANG DINOLKAN DIBEBASKAN.
            |
            | Dana sudah cair, lalu pengeluarannya tidak jadi. Barisnya tidak
            | bisa dihapus -- ia berasal dari FPU dan harus tetap terlihat --
            | jadi nominalnya ditulis nol supaya seluruh dananya kembali ke
            | Finance.
            |
            | Menuntut bukti di situ adalah menuntut kuitansi atas belanja
            | yang tidak pernah terjadi. Tidak ada berkas yang bisa diunggah
            | siapa pun, sehingga dokumennya TIDAK BISA DISIMPAN SAMA SEKALI.
            |
            | Layar sudah lama membebaskannya; server belum, sehingga
            | pemohon lolos di layar lalu tertolak di server dengan kalimat
            | yang menyuruhnya melampirkan sesuatu yang tidak ada.
            |
            | Penggantinya bukan ketiadaan, melainkan ALASAN: baris bernilai
            | nol wajib berketerangan, dan itu sudah ditegakkan decodeItems()
            | untuk rincian biasa dan BusinessTripExpenseBreakdownService
            | untuk rincian perdin. Jadi yang dibebaskan di sini tetap
            | membawa penjelasannya sendiri.
            */
            if ($this->barisDinolkan($items[$index] ?? null)) {
                continue;
            }

            $uploaded = collect($grouped[$index] ?? [])
                ->filter(fn($file) => $file && $file->isValid())
                ->count();

            $kept = CashAdvanceRealizationAttachment::query()
                ->where('cash_advance_realization_item_id', $itemId)
                ->where('attachment_type', CashAdvanceRealizationAttachment::TYPE_REQUEST)
                ->when(
                    $deletedIds !== [],
                    fn($query) => $query->whereNotIn('id', $deletedIds),
                )
                ->count();

            if ($uploaded + $kept < 1) {
                $errors["line_attachments.{$index}"] = [
                    __('cash_advance_realization_messages.items.attachment_required', [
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
     * Baris yang pengeluarannya tidak jadi: nominalnya nol, asalnya dari FPU.
     *
     * Dua syarat, bukan satu. Nol saja tidak cukup -- baris di luar rencana
     * yang bernilai nol bukan "tidak jadi", melainkan baris kosong yang
     * seharusnya dihapus. Yang berasal dari FPU memang tidak bisa dihapus,
     * dan justru itu sebabnya ia perlu dinolkan.
     *
     * Aturannya ditiru persis dari barisBatal() di layarnya; keduanya harus
     * tetap sama, sebab yang berbeda pendapat di sini akan meloloskan baris
     * di satu sisi lalu menolaknya di sisi lain.
     *
     * @param  array<string, mixed>|null  $item
     */
    private function barisDinolkan(?array $item): bool
    {
        if ($item === null) {
            return false;
        }

        $asalFpu = ($item['cash_advance_item_id'] ?? null) !== null;

        return $asalFpu && round((float) ($item['realization_amount'] ?? 0), 2) === 0.0;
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

    private function deleteRequestedAttachments(
        Request $request,
        CashAdvanceRealization $realization,
    ): void {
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
        | Dibatasi pada bukti pengeluaran milik pemohon. Bukti penyelesaian
        | dari Finance tidak boleh ikut terhapus lewat form sunting.
        */
        $attachments = CashAdvanceRealizationAttachment::query()
            ->where('cash_advance_realization_id', $realization->id)
            ->where('attachment_type', CashAdvanceRealizationAttachment::TYPE_REQUEST)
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
    | Helper: transform
    |--------------------------------------------------------------------------
    */
    private function transformDetail(
        CashAdvanceRealization $realization,
        ?CashAdvanceRealizationApproval $currentApproval,
        $user = null,
    ): array {
        return [
            'id' => $realization->id,
            'public_id' => $realization->encrypted_id,
            'realization_number' => $realization->realization_number,
            'date' => optional($realization->date)->toDateString(),
            'notes' => $realization->notes,
            'status' => $realization->status,

            'cash_advance_public_id' => $realization->cashAdvance?->encrypted_id,
            'advance_number' => $realization->cashAdvance?->advance_number,
            'subject' => $realization->cashAdvance?->subject,
            'request_type' => $realization->cashAdvance?->request_type,
            'advance_disbursed_at' => $realization->cashAdvance?->disbursed_at,

            'branch' => $realization->branchData?->nama_cabang ?? '-',
            'department' => $realization->departmentData?->kode ?? '-',
            'department_name' => $realization->departmentData?->nama ?? '-',
            'transaction_category' => $realization->transactionCategory?->name,

            'total_advance_amount' => (float) $realization->total_advance_amount,
            'total_realization_amount' => (float) $realization->total_realization_amount,
            'difference_amount' => (float) $realization->difference_amount,
            'difference_type' => $realization->difference_type,

            'can_approve' => $currentApproval !== null,
            'approval_label' => $currentApproval?->label,

            /* Penentu tombol "Kembalikan Sisa Dana" -- lihat daftarnya. */
            'is_requester' => $this->isRequesterOf($realization, $user),

            /*
            | Keduanya dikirim ke modal detail, dan HANYA di sana keduanya
            | tampil berdampingan. Daftarnya cukup menggambar yang Finance --
            | tetapi yang membuka satu dokumen berhak melihat perjalanan
            | lengkapnya, approval maupun Finance.
            */
            'finance_status' => $realization->finance_status,
            'can_finance_approve' => $this->bolehApproveFinance($user, $realization),

            /*
            | Riwayat proses Finance: kapan diterima, kapan ditarik, kapan
            | disetujui, kapan dibayarkan -- beserta pelakunya.
            |
            | Tiga status hanya menjawab "sekarang di mana". Yang menjawab
            | "kapan dan oleh siapa" baris-baris ini.
            */
            'finance_logs' => $this->transformFinanceLogs($realization),

            /*
            | Serah-terima dari pemeriksa ke pembayar, pada cabang kekurangan.
            |
            | Sudah lama direkam ke basis data, tetapi TIDAK PERNAH dikirim ke
            | layar -- sehingga satu-satunya langkah yang memindahkan dokumen
            | antar meja justru tidak terlihat di riwayatnya. Yang membuka
            | detail hanya melihat "diterima" lalu "dibayar", seolah tidak ada
            | pemeriksaan di antaranya.
            */
            'verified_at' => $realization->verified_at,
            'verified_by_name' => $realization->verifier?->name,
            'verification_notes' => $realization->verification_notes,

            /*
            | Jejak pernyataan pengembalian. Dipakai layar Finance untuk
            | menampilkan siapa yang menyatakan dan kapan, berdampingan
            | dengan bukti transfernya -- tanpa itu konfirmasinya dikerjakan
            | tanpa melihat apa pun yang bisa diperiksa.
            */
            'return_declared_at' => $realization->return_declared_at,
            'return_declared_by_name' => $realization->returnDeclarer?->name,
            'return_declaration_notes' => $realization->return_declaration_notes,

            /*
            | Riwayat lengkap tiap percobaan pengembalian, terlama lebih dulu.
            |
            | Inilah yang dibaca pemohon untuk tahu APA yang salah pada
            | percobaannya yang ditolak -- tanpa ini ia hanya tahu bahwa
            | dokumennya kembali, lalu menyatakan ulang hal yang sama.
            */
            'return_declarations' => $this->transformReturnDeclarations($realization),

            /*
            | Riwayat revisinya, terbaru lebih dulu; revision_open hanya
            | terisi selama dokumennya masih di tangan pemohon.
            */
            'revision_count' => (int) ($realization->revision_count ?? 0),
            'revisions' => app(DocumentRevisionService::class)->riwayat($realization),
            'revision_open' => ($terbuka = $realization->openRevision())
                ? app(DocumentRevisionService::class)->sajikan($terbuka)
                : null,

            'created_at' => $realization->created_at,
            'created_by_name' => $realization->creator?->name,

            'submitted_at' => $realization->submitted_at,
            'submitted_by_name' => $realization->submitter?->name,
            'requester_signature_path' => $realization->requester_signature_path,

            'final_approved_at' => $realization->final_approved_at,
            'final_approved_by_name' => $realization->finalApprover?->name,

            'rejected_at' => $realization->rejected_at,
            'rejected_by_name' => $realization->rejecter?->name,
            'rejection_notes' => $realization->rejection_notes,

            'cancelled_at' => $realization->cancelled_at,
            'cancelled_by_name' => $realization->canceller?->name,
            'cancellation_notes' => $realization->cancellation_notes,

            'received_at' => $realization->received_at,
            'scheduled_payment_date' => $realization->scheduled_payment_date,
            'payment_timing' => $this->paymentTiming(
                $realization->scheduled_payment_date,
                $realization->settled_at,
            ),
            'received_by_name' => $realization->receiver?->name,
            'receipt_notes' => $realization->receipt_notes,

            'settled_at' => $realization->settled_at,
            'settled_by_name' => $realization->settler?->name,
            'settlement_notes' => $realization->settlement_notes,
            'settlement_amount' => $realization->settlement_amount !== null
                ? (float) $realization->settlement_amount
                : null,

            /*
            | Asal perdinnya, dibaca dari FPU-nya. Dari sinilah detail tahu
            | rinciannya harus digambar berkelompok.
            */
            'business_trip_id' => $realization->cashAdvance?->business_trip_id,

            /*
            | Kategori yang ditandai diurus GA. Ia tidak punya baris -- itulah
            | yang dijelaskannya -- jadi tanpa dikirim terpisah ia hilang sama
            | sekali dari detail, dan realisasi yang seluruhnya diurus GA
            | terbaca sebagai realisasi yang rinciannya belum diisi.
            */
            'arranged_categories' => $realization->cashAdvance?->business_trip_id !== null
                ? collect(app(BusinessTripExpenseBreakdownService::class)->groupedForPrint(
                    FundRequestArrangedCategory::DOC_REALIZATION,
                    (int) $realization->id,
                    [],
                    'realization_amount',
                ))

                    /* Nama BERIKUT catatannya -- lihat keterangan di FPU. */
                    ->map(fn (array $kelompok): array => [
                        'name' => $kelompok['name'],
                        'notes' => $kelompok['notes'] ?? null,
                    ])
                    ->values()
                    ->all()
                : [],

            /*
            | Himpunan keterangan transaksi FPU sumbernya. Dikirim walau berisi
            | satu: yang membacanya tidak perlu tahu kapan himpunan itu lebih
            | panjang.
            */
            'transaction_categories' => $realization->cashAdvance
                ? $realization->cashAdvance->transactionCategories()
                    ->orderBy('sort_order')
                    ->orderBy('fund_request_transaction_categories.id')
                    ->get(['fund_request_transaction_categories.id', 'name'])
                    ->map(fn ($satu): array => [
                        'id' => (int) $satu->id,
                        'name' => (string) $satu->name,
                    ])
                    ->values()
                    ->all()
                : [],

            'items' => $this->transformItems($realization),
            'attachments' => $this->transformAttachments($realization),

            /*
            | Bukti penyelesaian dari Finance. Dipisah dari 'attachments' supaya
            | form sunting pemohon tidak menganggapnya berkas miliknya.
            */
            'settlement_attachments' => $this->transformSettlementAttachments($realization),

            'approvals' => $realization->approvals
                ->map(fn(CashAdvanceRealizationApproval $approval): array => [
                    'id' => $approval->id,
                    'step_order' => (int) $approval->step_order,
                    'label' => $approval->label,
                    'approver_name' => $approval->approver_name_snapshot,
                    'approval_mode' => $approval->approval_mode,
                    'status' => $approval->status,
                    'approved_at' => $approval->approved_at,
                    'rejected_at' => $approval->rejected_at,
                    'notes' => $approval->notes,
                ])
                ->values(),
        ];
    }

    /**
     * Lampiran FPU, dikelompokkan menurut baris rincian FPU-nya.
     *
     * KENAPA DIBAWA KE REALISASI.
     *
     * Realisasi mempertanggungjawabkan FPU: tiap barisnya menjawab baris
     * pengajuan, dan yang memeriksanya perlu melihat dua-duanya berdampingan.
     * Selama ini bukti FPU hanya ada di dokumen FPU, sehingga pemeriksa harus
     * membuka dua layar untuk satu pertanyaan.
     *
     * KENAPA TIDAK DICAMPUR DENGAN BUKTI REALISASI.
     *
     * Keduanya menjawab hal yang berbeda. Lampiran FPU adalah dasar
     * pengajuan -- penawaran, perkiraan harga, undangan. Lampiran realisasi
     * adalah bukti uangnya benar-benar keluar -- kuitansi, struk, tiket
     * terpakai. Menggabungkannya membuat perkiraan harga terbaca sebagai
     * bukti pengeluaran, dan itu persis kekeliruan yang harus dicegah oleh
     * dokumen realisasi.
     *
     * Karena itu lampiran FPU dikirim pada kunci yang berbeda, dan di layar
     * tidak pernah bisa dihapus maupun ditambah dari sini: ia milik dokumen
     * lain.
     *
     * Hanya lampiran REQUEST yang ikut. Bukti transfer dari Finance dan
     * berkas tanda terima bukan dasar pengeluaran, jadi tidak ada urusannya
     * dengan baris rincian mana pun.
     *
     * @return \Illuminate\Support\Collection<int, array<int, array<string, mixed>>>
     */
    private function sourceAttachmentsByItem(?CashAdvance $cashAdvance)
    {
        if (!$cashAdvance) {
            return collect();
        }

        $cashAdvance->loadMissing('attachments');

        return $cashAdvance->attachments
            ->filter(
                fn(CashAdvanceAttachment $attachment): bool =>
                strtoupper(trim((string) $attachment->attachment_type))
                    === CashAdvanceAttachment::TYPE_REQUEST
                && $attachment->cash_advance_item_id !== null,
            )
            ->groupBy('cash_advance_item_id')
            ->map(
                fn($berkas) => collect($berkas)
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
                    ->values()
                    ->all(),
            );
    }

    private function transformItems(CashAdvanceRealization $realization)
    {
        /*
        | Lampiran dikelompokkan sekali di sini, bukan diambil per baris,
        | supaya jumlah baris rincian tidak berubah menjadi jumlah query.
        */
        $attachmentsByItem = $realization->attachments
            ->filter(
                fn(CashAdvanceRealizationAttachment $attachment): bool =>
                strtoupper(trim((string) $attachment->attachment_type))
                    === CashAdvanceRealizationAttachment::TYPE_REQUEST
                && $attachment->cash_advance_realization_item_id !== null,
            )
            ->groupBy('cash_advance_realization_item_id');

        /*
        | Lampiran FPU-nya, dicocokkan lewat cash_advance_item_id. Baris
        | tambahan -- pengeluaran di luar rencana -- tidak punya pasangan di
        | FPU, jadi memang kosong, dan itu bukan kekurangan data.
        */
        $sourceByAdvanceItem = $this->sourceAttachmentsByItem(
            $realization->cashAdvance,
        );

        return $realization->items
            ->map(fn(CashAdvanceRealizationItem $item): array => [
                'id' => $item->id,
                'cash_advance_item_id' => $item->cash_advance_item_id,

                /*
                | Keterangan transaksi barisnya. Bukan expense_category:
                | yang ini Telpon atau Listrik, yang itu Tiket atau Penginapan.
                |
                | null berarti baris lama yang ikut FPU sumbernya, bukan belum
                | diisi -- yang menampilkannya memang harus jatuh ke sana.
                */
                'transaction_category_id' => $item->transaction_category_id,
                'transaction_category_name' => $item->relationLoaded('transactionCategory')
                    ? optional($item->transactionCategory)->name
                    : null,

                'date' => optional($item->date)->toDateString(),
                'description' => $item->description,
                'advance_amount' => (float) $item->advance_amount,
                'realization_amount' => (float) $item->realization_amount,
                'difference_amount' => $item->difference_amount,
                'notes' => $item->notes,

                /*
                | Rincian berkategori, hanya pada dokumen perjalanan dinas.
                | Null di tempat lain -- di sana rinciannya memang tidak
                | dikelompokkan dan tidak berkuantitas.
                */
                'expense_category_id' => $item->expense_category_id,
                'expense_category_name' => $item->relationLoaded('expenseCategory')
                    ? optional($item->expenseCategory)->name
                    : null,
                'qty' => $item->qty !== null ? (float) $item->qty : null,
                'unit_price' => $item->unit_price !== null ? (float) $item->unit_price : null,

                /* Bukti pengeluaran milik realisasi ini. */
                'attachments' => collect($attachmentsByItem->get($item->id, []))
                    ->map(fn(CashAdvanceRealizationAttachment $attachment): array => [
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

                /*
                | Lampiran baris FPU-nya. Kunci terpisah dengan sengaja --
                | lihat keterangan di sourceAttachmentsByItem().
                */
                'source_attachments' => $item->cash_advance_item_id !== null
                    ? $sourceByAdvanceItem->get((int) $item->cash_advance_item_id, [])
                    : [],
            ])
            ->values();
    }

    /**
     * Bukti pengeluaran milik pemohon.
     *
     * Bukti penyelesaian dari Finance sengaja tidak ikut supaya form sunting
     * pemohon tidak menampilkannya sebagai berkas yang bisa dihapus.
     */
    private function transformAttachments(CashAdvanceRealization $realization)
    {
        return $this->mapAttachments(
            $realization,
            CashAdvanceRealizationAttachment::TYPE_REQUEST,
            documentLevelOnly: true,
        );
    }

    /** Bukti penyelesaian selisih yang dilampirkan Finance. */
    private function transformSettlementAttachments(CashAdvanceRealization $realization)
    {
        return $this->mapAttachments(
            $realization,
            CashAdvanceRealizationAttachment::TYPE_SETTLEMENT,
        );
    }

    /**
     * Riwayat proses Finance, siap dibaca layar. Terlama lebih dulu.
     *
     * @return array<int, array<string, mixed>>
     */
    private function transformFinanceLogs(CashAdvanceRealization $realization): array
    {
        $realization->loadMissing('financeLogs.actor:id,name');

        return $realization->financeLogs
            ->map(fn(CashAdvanceRealizationFinanceLog $baris): array => [
                'id' => $baris->id,
                'event' => $baris->event,
                'from_status' => $baris->from_status,
                'to_status' => $baris->to_status,
                'actor_name' => $baris->actor?->name,
                'occurred_at' => $baris->occurred_at,
                'notes' => $baris->notes,
            ])
            ->values()
            ->all();
    }

    /**
     * Riwayat percobaan pengembalian sisa dana, siap dibaca layar.
     *
     * Tiap baris membawa buktinya sendiri. Bukti yang ditolak TIDAK
     * disembunyikan: justru itu yang perlu dilihat berdampingan dengan alasan
     * penolakannya, supaya pemohon tahu berkas mana yang keliru.
     *
     * @return array<int, array<string, mixed>>
     */
    private function transformReturnDeclarations(CashAdvanceRealization $realization): array
    {
        $realization->loadMissing([
            'returnDeclarations.declarer:id,name',
            'returnDeclarations.reviewer:id,name',
            'returnDeclarations.attachments',
        ]);

        return $realization->returnDeclarations
            ->map(fn(CashAdvanceRealizationReturnDeclaration $baris): array => [
                'id' => $baris->id,
                'attempt' => (int) $baris->attempt,
                'status' => $baris->status,

                'declared_by_name' => $baris->declarer?->name,
                'declared_at' => $baris->declared_at,
                'declared_amount' => (float) $baris->declared_amount,
                'declaration_notes' => $baris->declaration_notes,

                'reviewed_by_name' => $baris->reviewer?->name,
                'reviewed_at' => $baris->reviewed_at,

                /* Alasan penolakan, atau catatan Finance saat mengonfirmasi. */
                'review_notes' => $baris->review_notes,

                'attachments' => $baris->attachments
                    ->map(fn(CashAdvanceRealizationAttachment $berkas): array => [
                        'id' => $berkas->id,
                        'filename' => $berkas->filename,
                        'original_filename' => $berkas->original_filename,
                        'mime_type' => $berkas->mime_type,
                        'file_size' => $berkas->file_size,
                        'url' => $berkas->filepath
                            ? Storage::disk('public')->url($berkas->filepath)
                            : null,
                    ])
                    ->values(),
            ])
            ->values()
            ->all();
    }

    private function mapAttachments(
        CashAdvanceRealization $realization,
        string $attachmentType,
        bool $documentLevelOnly = false,
    ) {
        return $realization->attachments
            ->filter(
                fn(CashAdvanceRealizationAttachment $attachment): bool =>
                strtoupper(trim((string) $attachment->attachment_type)) === $attachmentType
                && (!$documentLevelOnly || $attachment->cash_advance_realization_item_id === null),
            )
            ->map(fn(CashAdvanceRealizationAttachment $attachment): array => [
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
            'can_finance_return' => false,
            'can_return' => false,
            'can_reimburse' => false,
        ];
    }
}
