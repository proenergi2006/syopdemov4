<?php

namespace App\Http\Controllers\Api;

use App\Exports\BusinessTripExport;
use App\Support\ModuleApproverCheck;
use App\Http\Controllers\Controller;
use App\Services\FundRequest\CombinedPrintComposer;
use App\Models\BusinessTrip;
use App\Support\DocumentActionScope;
use App\Models\BusinessTripItinerary;
use App\Models\BusinessTripParticipant;
use App\Models\User;
use App\Models\CashAdvance;
use App\Models\Claim;
use App\Models\BusinessTripApproval;
use App\Services\BusinessTrip\BusinessTripApprovalGeneratorService;
use App\Services\BusinessTrip\BusinessTripApprovalService;
use App\Services\FundRequest\CashAdvance\CashAdvanceNotificationService;
use App\Services\FundRequest\Claim\ClaimNotificationService;
use App\Services\BusinessTrip\BusinessTripDependentDocumentService;
use App\Services\BusinessTrip\BusinessTripMailService;
use App\Services\BusinessTrip\BusinessTripNotificationService;
use App\Services\BusinessTrip\BusinessTripNumberService;
use App\Services\BusinessTrip\BusinessTripPresenter;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\RevisionNotifier;
use App\Models\FundRequestRevision;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/*
|--------------------------------------------------------------------------
| Perjalanan Dinas (Perdin)
|--------------------------------------------------------------------------
| Dokumen berpersetujuan: draft -> diajukan -> disetujui berjenjang, dengan
| matriks penyetuju yang diatur di master Approval Flow.
|
| ITINERARY TIDAK PUNYA PERSETUJUAN SENDIRI. Ia bagian dari formulirnya,
| disetujui bersama induknya.
|
| Perdin yang sudah APPROVED menjadi syarat FPU berketerangan transaksi
| perdin -- tautannya dibuat dari sisi FPU, bukan dari sini.
|
| Tiga hal diisi sendiri oleh sistem dari akun pemohon: nama, department, dan
| jabatan. Ketiganya TIDAK diterima dari kiriman layar. Kalau layar boleh
| mengirimnya, siapa pun yang bisa menyusun permintaan sendiri bisa
| mengatasnamakan orang lain -- dan formulir ini adalah dokumen yang
| ditandatangani.
|--------------------------------------------------------------------------
*/
class BusinessTripController extends Controller
{
    private const ALLOWED_SCOPES = [
        'NONE',
        'OWN_DATA',
        'OWN_DEPARTMENT',
        'OWN_CABANG',
        'ALL',
    ];

    /*
    |--------------------------------------------------------------------------
    | Daftar
    |--------------------------------------------------------------------------
    */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $perPage = (int) $request->input('per_page', 10);
        $perPage = $perPage > 0 ? $perPage : 10;

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.user_not_authenticated'),
                'data' => [],
                'meta' => $this->emptyMeta($perPage),
                'abilities' => $this->emptyAbilities(),
            ], 401);
        }

        try {
            $context = $this->resolveViewContext($user);

            $abilities = [
                /*
                | Berdiri di rantai approval modul ini.
                |
                | Penentu tampil tidaknya saringan "hanya yang menunggu approval
                | saya". Bagi yang tidak pernah menyetujui apa pun di sini,
                | saringan itu hanya tombol yang selalu mengosongkan daftar --
                | dan yang menyalakannya akan mengira datanya hilang.
                */
                'is_approver' => ModuleApproverCheck::isApprover($user, 'business_trip_approvals'),

                'can_view' => $user->hasPermission('business_trip.view'),
                'view_scope' => $context['scope'],
                'can_create' => $user->hasPermission('business_trip.create'),
                'can_update' => $user->hasPermission('business_trip.update'),
                'can_delete' => $user->hasPermission('business_trip.delete'),
                'can_submit' => $user->hasPermission('business_trip.submit'),
                'can_cancel' => $user->hasPermission('business_trip.cancel'),
                'can_print' => $user->hasPermission('business_trip.print'),

                /*
                | Berdiri sendiri, seperti pada FPU: menarik data keluar
                | pertanyaannya lain dari sekadar membukanya di layar.
                */
                'can_export' => $user->hasPermission('business_trip.export'),

                /*
                | Mengurus pemesanan hotel dan tiket. Bukan wewenang atas
                | dokumennya sama sekali -- pemegangnya biasanya GA, yang
                | tidak ikut menyetujui dan tidak ikut mengajukan apa pun.
                */
                'can_arrange' => $user->hasPermission('business_trip.arrange'),
            ];

            if (!$abilities['can_view']) {
                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.forbidden_view'),
                    'data' => [],
                    'meta' => $this->emptyMeta($perPage),
                    'abilities' => $abilities,
                ], 403);
            }

            /*
            | Riwayat approval ikut dimuat: modal rincian dibuka dari baris daftar
            | ini, jadi apa pun yang tidak dimuat di sini tidak akan pernah sampai
            | ke sana. Beberapa langkah per dokumen -- ringan, dan menghindarkan
            | satu permintaan tambahan setiap kali rincian dibuka.
            */
            $query = BusinessTrip::query()->with(['itineraries', 'participants', 'approvals']);

            $this->applyVisibilityScope($query, $user, $context);

            $this->applyListFilters($query, $request);

            $sortBy = in_array($request->input('sort_by'), [
                'trip_number',
                'date',
                'depart_date',
                'return_date',
                'employee_name',
                'destination',
            ], true)
                ? $request->input('sort_by')
                : 'depart_date';

            $sortDir = strtolower((string) $request->input('sort_dir')) === 'asc' ? 'asc' : 'desc';

            $paginator = $query
                ->orderBy($sortBy, $sortDir)
                ->orderByDesc('id')
                ->paginate($perPage);

            $menungguSaya = $this->tripIdsWaitingFor(
                $user,
                collect($paginator->items())->pluck('id')->all(),
            );

            /*
            | Perdin mana saja yang punya dokumen keuangan tertaut dan sudah
            | boleh dicetak -- penentu hidup matinya pilihan cetak gabungan.
            |
            | Dijawab sekaligus untuk seluruh halaman, bukan per baris.
            */
            $punyaDokumen = app(CombinedPrintComposer::class)->printableByTrip(
                collect($paginator->items())->pluck('id')->all(),
            );

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.list_loaded'),

                'data' => collect($paginator->items())
                    ->map(fn (BusinessTrip $trip): array => array_merge(
                        $this->transform($trip, in_array($trip->id, $menungguSaya, true)),
                        [
                            /* Penentu hidup matinya pilihan cetak gabungan. */
                            'has_printable_document' => $punyaDokumen[(int) $trip->id] ?? false,
                        ],
                    ))
                    ->all(),

                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],

                'abilities' => $abilities,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Perdin] Index error', [
                'message' => $e->getMessage(),
                'user_id' => $user->id ?? null,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.list_failed'),
                'data' => [],
                'meta' => $this->emptyMeta($perPage),
                'abilities' => $this->emptyAbilities(),
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Bekal formulir
    |--------------------------------------------------------------------------
    | Identitas pemohon dikirim dari sini supaya layar bisa MENAMPILKANNYA,
    | bukan supaya layar mengirimkannya kembali. Saat menyimpan, identitasnya
    | dibaca ulang dari akun -- lihat catatan di kepala berkas.
    |--------------------------------------------------------------------------
    */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.user_not_authenticated'),
                'data' => null,
            ], 401);
        }

        $identitas = $this->resolveEmployeeIdentity($user);

        return response()->json([
            'success' => true,
            'message' => __('business_trip_messages.options_loaded'),

            'data' => [
                'employee' => [
                    'user_id' => (int) $user->id,
                    'employee_name' => $identitas['employee_name'],
                    'department_id' => $identitas['department_id'],
                    'department_name' => $identitas['department_name'],
                    'position_name' => $identitas['position_name'],
                    'branch' => $identitas['branch'],
                    'branch_name' => $identitas['branch_name'],
                ],

                'timezones' => BusinessTripItinerary::TIMEZONES,

                /*
                | Kandidat peserta: akun aktif selain pemohonnya sendiri.
                |
                | Dititipkan di endpoint options yang sudah ada, bukan di
                | endpoint daftar akun tersendiri. Formnya memang sudah
                | memanggil yang satu ini, dan daftar yang dipakai memilih
                | peserta perdin berbeda kebutuhannya dari daftar akun untuk
                | layar master: di sini department dan jabatannya ikut,
                | karena itulah yang membedakan dua orang bernama mirip.
                |
                | Pemohonnya dikeluarkan dari pilihan. Ia bukan "peserta
                | lain"; dokumennya sudah menyebut dirinya di bagian
                | identitas, dan menawarkan namanya hanya akan melahirkan
                | dokumen yang menyebutnya dua kali.
                */
                'participant_candidates' => $this->participantCandidates((int) $user->id),
            ],
        ], 200);
    }

    /**
     * Akun aktif yang bisa dipilih sebagai peserta, selain satu akun.
     *
     * Jabatannya diambil dengan aturan yang sama seperti
     * resolvePositionName() -- user_roles lebih dulu, users.id_role sebagai
     * cadangan -- tetapi untuk SELURUH kandidat dalam satu kueri. Memanggil
     * penolong itu per orang berarti satu kueri per baris; untuk daftar yang
     * dimuat setiap kali form dibuka, itu puluhan kueri yang tidak perlu.
     *
     * @return array<int, array<string, mixed>>
     */
    private function participantCandidates(int $kecualiUserId): array
    {
        $baris = DB::table('users as u')
            ->leftJoin('departments as d', 'd.id', '=', 'u.departemen_id')
            ->where('u.id', '!=', $kecualiUserId)
            ->when(
                Schema::hasColumn('users', 'is_active'),
                fn ($query) => $query->where('u.is_active', true),
            )
            ->orderBy('u.name')
            ->get([
                'u.id',
                'u.name',
                'u.departemen_id',
                'u.id_role',
                'd.nama as department_name',
            ]);

        if ($baris->isEmpty()) {
            return [];
        }

        $ids = $baris->pluck('id')->all();

        /*
        | Satu akun bisa memegang lebih dari satu role; yang pertama dipakai,
        | sama seperti getActiveRoleId() milik User dan
        | resolvePositionName() di atas.
        */
        $rolePertama = DB::table('user_roles')
            ->whereIn('user_id', $ids)
            ->orderBy('id')
            ->get(['user_id', 'role_id'])
            ->groupBy('user_id')
            ->map(fn ($g) => (int) $g->first()->role_id);

        $namaRole = DB::table('roles')
            ->whereIn('id', $rolePertama->values()->merge($baris->pluck('id_role')->filter())->unique()->all())
            ->pluck('nama', 'id');

        return $baris
            ->map(function ($b) use ($rolePertama, $namaRole): array {
                $roleId = $rolePertama[$b->id] ?? $b->id_role ?? null;

                return [
                    'user_id' => (int) $b->id,
                    'name' => (string) $b->name,
                    'department_id' => $b->departemen_id ? (int) $b->departemen_id : null,
                    'department_name' => $b->department_name,
                    'position_name' => $roleId ? ($namaRole[$roleId] ?? null) : null,
                ];
            })
            ->values()
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Perdin yang boleh dipakai FPU
    |--------------------------------------------------------------------------
    | Dipanggil layar FPU saat keterangan transaksinya mewajibkan perdin.
    |
    | Daftarnya milik SATU ORANG: perdin atas nama orang lain tidak pernah
    | ditawarkan, sekalipun akun ini boleh melihatnya. Perjalanan itu miliknya,
    | dan uang mukanya diajukan olehnya sendiri.
    |--------------------------------------------------------------------------
    */
    public function eligible(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.user_not_authenticated'),
                'data' => [],
            ], 401);
        }

        /*
        | Perdin yang sedang dipakai dokumen ini sendiri tetap ditawarkan saat
        | menyunting -- kalau tidak, membuka FPU lama lalu menyimpannya kembali
        | akan kehilangan tautannya.
        */
        $bacaId = function (string $kunci) use ($request): ?int {
            if (!$request->filled($kunci)) {
                return null;
            }

            try {
                return (int) Crypt::decryptString((string) $request->input($kunci));
            } catch (\Throwable $e) {
                /* Id yang tidak terbaca diperlakukan seolah tidak dikirim. */
                return null;
            }
        };

        $kecualikan = $bacaId('cash_advance_public_id');

        /* Layar Claim mengirim penandanya sendiri. */
        $kecualikanClaim = $bacaId('claim_public_id');

        /*
        | Dua kumpulan, dan bedanya penting:
        |
        |   calon  -- seluruh perdin miliknya yang sudah diajukan, untuk DITAMPILKAN
        |   layak  -- yang benar-benar boleh DIPILIH
        |
        | Yang layak dibaca dari eligibleQuery, sumber yang sama yang dipakai
        | memeriksa kiriman nanti. Daftarnya melebar, izinnya tidak.
        */
        $rows = $this->candidateQuery($user->id, $kecualikan, $kecualikanClaim)
            ->orderByDesc('depart_date')
            ->limit(100)
            ->get();

        $layak = $this->eligibleQuery($user->id, $kecualikan, $kecualikanClaim)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $menunggu = $this->waitingStepLabels($rows->pluck('id')->all());

        return response()->json([
            'success' => true,
            'message' => __('business_trip_messages.list_loaded'),

            'data' => $rows
                ->map(fn (BusinessTrip $trip): array => [
                    'id' => $trip->id,
                    'public_id' => Crypt::encryptString((string) $trip->id),
                    'trip_number' => $trip->trip_number,
                    'destination' => $trip->destination,
                    'depart_date' => optional($trip->depart_date)->toDateString(),
                    'return_date' => optional($trip->return_date)->toDateString(),
                    'duration_days' => $trip->duration_days,
                    'purpose' => $trip->purpose,

                    'status' => $trip->status,
                    'is_on_time' => $trip->is_on_time,

                    /*
                    | Yang terkunci tetap tampil, supaya pemohon tahu perdinnya
                    | ADA dan sedang menunggu -- bukan menghadapi daftar kosong
                    | yang tidak menjelaskan apa pun.
                    */
                    'selectable' => in_array((int) $trip->id, $layak, true),
                    'waiting_step' => $menunggu[$trip->id] ?? null,
                ])
                ->all(),
        ], 200);
    }

    /**
     * Seluruh perdin milik seseorang yang PANTAS DITAMPILKAN pada pemilih FPU.
     *
     * Lebih luas dari eligibleQuery: yang masih menunggu persetujuan ikut,
     * termasuk yang terlambat diajukan dan karena itu belum boleh dipakai.
     * Keduanya tetap disaring dari perdin yang sudah dipegang FPU lain yang
     * masih hidup -- yang sudah terpakai tidak perlu ditawarkan sama sekali.
     *
     * DRAFT tidak ikut: selama belum diajukan, tidak ada yang bisa ditunggu,
     * dan yang perlu dilakukan pemohon adalah mengajukannya lebih dulu.
     */
    public function candidateQuery(
        int $userId,
        ?int $kecualikanCashAdvanceId = null,
        ?int $kecualikanClaimId = null,
    ) {
        return BusinessTrip::query()
            ->where('user_id', $userId)
            ->whereIn('status', [
                BusinessTrip::STATUS_APPROVED,
                BusinessTrip::STATUS_IN_PROGRESS,
            ])
            ->whereNotExists(fn ($q) => $this->dipegangFpuHidup($q, $kecualikanCashAdvanceId))
            ->whereNotExists(fn ($q) => $this->dipegangClaimHidup($q, $kecualikanClaimId));
    }

    /**
     * Perdin ini sedang dipegang FPU yang masih hidup.
     *
     * "Masih hidup" berarti belum ditolak dan belum dibatalkan. FPU yang
     * gugur melepaskan perdinnya kembali -- kalau tidak, satu penolakan
     * memaksa pemohon mengulang seluruh izin perjalanannya.
     *
     * @param  int|null  $kecualikan  FPU yang sedang disunting sendiri.
     */
    private function dipegangFpuHidup($q, ?int $kecualikan)
    {
        $q->select(DB::raw(1))
            ->from('cash_advances as ca')
            ->whereColumn('ca.business_trip_id', 'business_trips.id')
            ->whereNull('ca.deleted_at')
            ->whereNotIn('ca.status', [
                CashAdvance::STATUS_REJECTED,
                CashAdvance::STATUS_CANCELLED,
            ]);

        if ($kecualikan) {
            $q->where('ca.id', '!=', $kecualikan);
        }

        return $q;
    }

    /**
     * Perdin ini sedang dipegang Claim yang masih hidup.
     *
     * Kembaran aturan FPU di atas, dan sengaja dipisah sebagai method
     * tersendiri: keduanya menyebut tabel dan tetapan status yang berbeda,
     * dan menyatukannya lewat parameter hanya akan menyembunyikan itu.
     *
     * Perjalanan yang sudah ditagihkan lewat Claim tidak boleh muncul lagi
     * pada pemilih FPU, dan sebaliknya. Tanpa penyaring ini, satu perjalanan
     * bisa dibayar dua kali lewat dua pintu yang berbeda.
     */
    private function dipegangClaimHidup($q, ?int $kecualikan)
    {
        $q->select(DB::raw(1))
            ->from('claims as cl')
            ->whereColumn('cl.business_trip_id', 'business_trips.id')
            ->whereNull('cl.deleted_at')
            ->whereNotIn('cl.status', [
                Claim::STATUS_REJECTED,
                Claim::STATUS_CANCELLED,
            ]);

        if ($kecualikan) {
            $q->where('cl.id', '!=', $kecualikan);
        }

        return $q;
    }

    /**
     * Sedang menunggu siapa, pada tahap keberapa -- untuk tiap perdin.
     *
     * Satu kueri untuk seluruh daftar. Menanyakannya per baris berarti kueri
     * yang berlipat mengikuti jumlah pilihan, dan daftar pilihan adalah tempat
     * paling buruk untuk itu: ia dibuka berulang kali.
     *
     * @param  int[]  $tripIds
     * @return array<int, array{step_order: int, label: string|null, approver: string|null}>
     */
    private function waitingStepLabels(array $tripIds): array
    {
        if ($tripIds === []) {
            return [];
        }

        $baris = BusinessTripApproval::query()
            ->whereIn('business_trip_id', $tripIds)
            ->where('status', BusinessTripApproval::STATUS_WAITING)
            ->orderBy('business_trip_id')
            ->orderBy('step_order')
            ->get(['business_trip_id', 'step_order', 'label', 'approver_name_snapshot']);

        $hasil = [];

        foreach ($baris as $row) {
            /* Yang pertama pada tiap dokumen adalah tahap yang sedang aktif. */
            if (isset($hasil[$row->business_trip_id])) {
                continue;
            }

            $hasil[$row->business_trip_id] = [
                'step_order' => (int) $row->step_order,
                'label' => $row->label,
                'approver' => $row->approver_name_snapshot,
            ];
        }

        return $hasil;
    }
    /**
     * Perdin milik seseorang yang boleh dijadikan dasar FPU baru.
     *
     * Tiga syarat, dan semuanya harus dipenuhi bersamaan:
     *
     *   1. sudah APPROVED     -- perjalanannya memang sudah diizinkan
     *   2. miliknya sendiri   -- bukan perjalanan orang lain
     *   3. belum dipegang FPU yang masih hidup
     *
     * Syarat ketiga sengaja memakai "masih hidup", bukan "pernah dipakai": FPU
     * yang ditolak atau dibatalkan melepaskan perdin-nya kembali. Kalau tidak,
     * satu penolakan memaksa pemohon mengulang seluruh izin perjalanannya --
     * hukuman yang tidak sebanding dengan kesalahan mengisi formulir.
     *
     * @param  int|null  $kecualikanCashAdvanceId  FPU yang sedang disunting.
     */
    public function eligibleQuery(
        int $userId,
        ?int $kecualikanCashAdvanceId = null,
        ?int $kecualikanClaimId = null,
    ) {
        return BusinessTrip::query()
            ->where('user_id', $userId)
            /*
            | Yang sudah disetujui selalu boleh. Yang masih menunggu hanya
            | boleh bila diajukan tepat waktu -- tujuh hari kalender atau lebih
            | sebelum berangkat.
            |
            | Selisihnya dihitung di basis data supaya penyaringannya terjadi
            | dalam satu kueri, bukan dengan memuat seluruh perdin lalu
            | menyaringnya di PHP.
            */
            ->where(function ($boleh): void {
                $boleh
                    ->where('status', BusinessTrip::STATUS_APPROVED)
                    ->orWhere(function ($paralel): void {
                        $paralel
                            ->where('status', BusinessTrip::STATUS_IN_PROGRESS)
                            ->whereNotNull('submitted_at')
                            ->whereRaw(
                                'depart_date - submitted_at::date >= ?',
                                [BusinessTrip::PARALLEL_DAYS],
                            );
                    });
            })
            ->whereNotExists(fn ($q) => $this->dipegangFpuHidup($q, $kecualikanCashAdvanceId))
            ->whereNotExists(fn ($q) => $this->dipegangClaimHidup($q, $kecualikanClaimId));
    }
    /*
    |--------------------------------------------------------------------------
    | Simpan
    |--------------------------------------------------------------------------
    */
    public function store(
        Request $request,
        BusinessTripNumberService $numberService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('business_trip.create')) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.forbidden_create'),
                'data' => null,
            ], 403);
        }

        $validated = $request->validate($this->rules());

        try {
            $trip = DB::transaction(function () use ($validated, $user, $numberService): BusinessTrip {
                $identitas = $this->resolveEmployeeIdentity($user);

                $trip = BusinessTrip::create([
                    /*
                    | Nomor sementara. Nomor resmi baru dibentuk saat diajukan,
                    | supaya deret nomor resmi tidak terpakai oleh draft yang
                    | batal diajukan.
                    */
                    'trip_number' => $numberService->generateDraftNumber(),
                    'date' => now()->toDateString(),
                    'status' => BusinessTrip::STATUS_DRAFT,

                    'user_id' => $user->id,
                    'employee_name' => $identitas['employee_name'],
                    'department_id' => $identitas['department_id'],
                    'department_name' => $identitas['department_name'],
                    'position_name' => $identitas['position_name'],
                    'branch' => $identitas['branch'],

                    'destination' => trim((string) $validated['destination']),
                    'depart_date' => $validated['depart_date'],
                    'depart_time' => $validated['depart_time'],
                    'return_date' => $validated['return_date'],
                    'return_time' => $validated['return_time'],
                    'purpose' => trim((string) $validated['purpose']),
                    'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) : null,

                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ]);

                $this->syncItineraries($trip, $validated['itineraries'] ?? []);
                $this->syncParticipants($trip, $validated['participants'] ?? []);

                return $trip;
            });

            $trip->load(['itineraries', 'participants', 'approvals']);

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.created'),
                'data' => $this->transform($trip),
            ], 201);
        } catch (\Throwable $e) {
            Log::error('[Perdin] Store error', [
                'message' => $e->getMessage(),
                'user_id' => $user->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.create_failed'),
                'data' => null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Rincian
    |--------------------------------------------------------------------------
    */
    public function show(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('business_trip.view')) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.forbidden_view'),
                'data' => null,
            ], 403);
        }

        $trip = $this->findVisible($publicId, $user);

        if (!$trip) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.not_found'),
                'data' => null,
            ], 404);
        }

        $trip->load(['itineraries', 'participants', 'approvals']);

        return response()->json([
            'success' => true,
            'message' => __('business_trip_messages.detail_loaded'),
            'data' => $this->transform($trip),
        ], 200);
    }

    /*
    |--------------------------------------------------------------------------
    | Ubah
    |--------------------------------------------------------------------------
    */
    public function update(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('business_trip.update')) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.forbidden_update'),
                'data' => null,
            ], 403);
        }

        $trip = $this->findForAction($publicId, $user, 'business_trip.update');

        if (!$trip) {
            [$kode, $pesan] = $this->tolakanAksi($publicId, $user);

            return response()->json([
                'success' => false,
                'message' => $pesan,
                'data' => null,
            ], $kode);
        }

        if (!$trip->is_editable) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.not_editable'),
                'data' => null,
            ], 422);
        }

        $validated = $request->validate($this->rules());

        try {
            DB::transaction(function () use ($trip, $validated, $user): void {
                /*
                | Identitas TIDAK ikut diperbarui. Salinannya adalah keadaan
                | saat dokumen dibuat; memperbaruinya saat penyuntingan membuat
                | dokumen lama berubah sendiri mengikuti mutasi jabatan.
                */
                $trip->update([
                    'destination' => trim((string) $validated['destination']),
                    'depart_date' => $validated['depart_date'],
                    'depart_time' => $validated['depart_time'],
                    'return_date' => $validated['return_date'],
                    'return_time' => $validated['return_time'],
                    'purpose' => trim((string) $validated['purpose']),
                    'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) : null,
                    'updated_by' => $user->id,
                ]);

                $this->syncItineraries($trip, $validated['itineraries'] ?? []);
                $this->syncParticipants($trip, $validated['participants'] ?? []);
            });

            /*
            | Revisinya ditandai sudah mulai dikerjakan -- sekali saja, pada
            | penyimpanan pertama. Approver yang mengembalikannya dikabari di
            | situ, supaya ia tahu dokumennya sedang ditangani dan tidak
            | terdiam di tangan pemohon.
            */
            if (
                strtoupper((string) $trip->status) === BusinessTrip::STATUS_NEED_REVISION
                && app(DocumentRevisionService::class)->tandaiDirevisi($trip)
            ) {
                try {
                    app(RevisionNotifier::class)->sedangDirevisi($trip, $trip->openRevision());
                } catch (\Throwable $notifyError) {
                    Log::error('[Perdin] Notifikasi revisi dikerjakan gagal', [
                        'business_trip_id' => $trip->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            }

            $trip->refresh()->load(['itineraries', 'participants', 'approvals']);

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.updated'),
                'data' => $this->transform($trip),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Perdin] Update error', [
                'message' => $e->getMessage(),
                'trip_id' => $trip->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.update_failed'),
                'data' => null,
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

        if (!$user || !$user->hasPermission('business_trip.delete')) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.forbidden_delete'),
                'data' => null,
            ], 403);
        }

        $trip = $this->findForAction($publicId, $user, 'business_trip.delete');

        if (!$trip) {
            [$kode, $pesan] = $this->tolakanAksi($publicId, $user);

            return response()->json([
                'success' => false,
                'message' => $pesan,
                'data' => null,
            ], $kode);
        }

        /*
        | Hanya draft yang boleh dihapus. Dokumen yang pernah diajukan
        | meninggalkan jejak pada orang lain -- approver melihatnya di
        | daftarnya, notifikasi sudah terkirim -- dan jejak itu tidak ikut
        | hilang saat barisnya dihapus.
        */
        if (strtoupper((string) $trip->status) !== BusinessTrip::STATUS_DRAFT) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.delete_only_draft'),
                'data' => null,
            ], 422);
        }

        try {
            DB::transaction(function () use ($trip): void {
                /* Rundown-nya ikut dihapus; ia tidak punya arti tanpa induknya. */
                $trip->itineraries()->delete();
                $trip->delete();
            });

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.deleted'),
                'data' => null,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('[Perdin] Destroy error', [
                'message' => $e->getMessage(),
                'trip_id' => $trip->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.delete_failed'),
                'data' => null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ajukan
    |--------------------------------------------------------------------------
    | Di sinilah dokumen berhenti menjadi milik pemohon sendiri: nomor resmi
    | dibentuk, susunan penyetuju dibekukan, dan orang lain mulai diberi tahu.
    |--------------------------------------------------------------------------
    */
    public function submit(
        string $publicId,
        Request $request,
        BusinessTripNumberService $numberService,
        BusinessTripApprovalGeneratorService $approvalGenerator,
        BusinessTripNotificationService $notificationService,
        BusinessTripMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('business_trip.submit')) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.forbidden_submit'),
            ], 403);
        }

        DB::beginTransaction();

        try {
            $trip = $this->lockForAction($publicId, $user, 'business_trip.submit');

            if (!$trip) {
                DB::rollBack();

                /* Dihitung SESUDAH rollback -- supaya tidak menahan kunci. */
                [$kode, $pesan] = $this->tolakanAksi($publicId, $user);

                return response()->json([
                    'success' => false,
                    'message' => $pesan,
                ], $kode);
            }

            /*
            | Draft, yang pernah ditolak, dan yang sedang butuh revisi.
            |
            | Ketiganya masuk lewat pintu yang sama karena yang terjadi
            | setelahnya memang sama: rantai approval dibuat ulang, statusnya
            | menjadi berjalan, approver tahap pertama dikabari.
            */
            $pengajuanUlang = strtoupper((string) $trip->status)
                === BusinessTrip::STATUS_NEED_REVISION;

            if (!in_array(
                strtoupper((string) $trip->status),
                BusinessTrip::SUBMITTABLE_STATUSES,
                true,
            )) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.submit_only_draft'),
                ], 422);
            }

            if ($trip->itineraries()->count() === 0) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.submit_itinerary_missing'),
                ], 422);
            }

            /*
            | Perjalanan yang sudah dimulai tidak lagi bisa dimintakan izin.
            |
            | Formulirnya memang menolak tanggal mundur saat diisi, tetapi
            | draft yang dibiarkan menggantung akan melewati tanggalnya
            | sendiri. Yang salah bukan datanya melainkan waktunya -- jadi
            | diperiksa di sini, saat mengajukan, bukan saat menyimpan.
            |
            | Yang dilihat tanggal berangkat, bukan tanggal kembali, dan
            | dibandingkan per HARI: perjalanan yang berangkat sore ini masih
            | boleh diajukan pagi ini.
            */
            if ($trip->depart_date && $trip->depart_date->startOfDay()->lt(now()->startOfDay())) {
                DB::rollBack();

                return response()->json([
                    'success' => false,

                    'message' => __('business_trip_messages.submit_departure_passed', [
                        'date' => $trip->depart_date->format('d/m/Y'),
                    ]),
                ], 422);
            }

            /*
            | Tanda tangan pemohon disyaratkan di sini, bukan saat menyimpan
            | draft: draft memang belum menyatakan apa-apa.
            */
            if (blank($user->signature_path)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.submit_signature_missing'),
                ], 422);
            }

            /*
            | Pengajuan ulang setelah ditolak memakai nomor yang sama: dokumen
            | yang sama, bukan dokumen baru.
            */
            if (str_starts_with((string) $trip->trip_number, 'DRAFT/')) {
                $trip->trip_number = $numberService->generateFinalNumber($trip->branch);
            }

            /*
            | Baris approval lama dibersihkan sebelum digenerate ulang --
            | tanpa ini, pengajuan ulang ditolak generatornya karena dianggap
            | sudah pernah dibuat.
            */
            BusinessTripApproval::where('business_trip_id', $trip->id)->delete();

            $approvalGenerator->generate($trip);

            $submittedAt = now();

            /*
            | Revisinya ditutup: potret sesudahnya, daftar perubahannya, dan
            | siapa yang mengajukan ulang, sekaligus. Dipanggil setelah
            | itinerary-nya final dan sebelum statusnya berpindah.
            */
            $revisiDitutup = $pengajuanUlang
                ? app(DocumentRevisionService::class)->tutup($trip, $user)
                : null;

            $trip->status = BusinessTrip::STATUS_IN_PROGRESS;
            $trip->submitted_by = $user->id;
            $trip->submitted_at = $submittedAt;

            $trip->requester_signed_by = $user->id;
            $trip->requester_signature_path = $user->signature_path;
            $trip->requester_signed_at = $submittedAt;

            /* Penolakan sebelumnya dihapus jejaknya; dokumennya berjalan lagi. */
            $trip->rejected_by = null;
            $trip->rejected_at = null;
            $trip->rejection_notes = null;

            $trip->save();

            DB::commit();

            $trip->refresh();

            /*
            | Notifikasi dan email dipisah supaya kegagalan salah satu tidak
            | ikut membatalkan yang lain -- dan keduanya di luar transaksi,
            | supaya kegagalannya tidak membatalkan pengajuannya.
            */
            try {
                /*
                | Dokumen revisian dikabarkan dengan kalimatnya sendiri:
                | approver yang menerima permintaan biasa akan membacanya
                | sebagai dokumen baru, lalu menyetujui perubahan yang justru
                | menjadi sebab pengembaliannya tanpa melihatnya.
                */
                if ($revisiDitutup) {
                    app(RevisionNotifier::class)->diajukanUlang(
                        $trip,
                        $revisiDitutup,
                        fn($approval) => $notificationService->resolveApproverUsers($approval),
                    );
                } else {
                    $notificationService->notifyApprovalRequest($trip);
                }
            } catch (\Throwable $e) {
                Log::error('[Perdin] Notifikasi approver gagal dibuat', [
                    'business_trip_id' => $trip->id,
                    'message' => $e->getMessage(),
                ]);
            }

            try {
                $mailService->sendApprovalRequest($trip);
            } catch (\Throwable $e) {
                Log::error('[Perdin] Email approver gagal dikirim', [
                    'business_trip_id' => $trip->id,
                    'message' => $e->getMessage(),
                ]);
            }

            $trip->load(['itineraries', 'participants', 'approvals']);

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.submitted'),
                'data' => $this->transform($trip),
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('business_trip_messages.submit_failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Perdin] Submit error', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.submit_failed'),
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Setujui
    |--------------------------------------------------------------------------
    | Wewenangnya TIDAK datang dari permission, melainkan dari baris approval:
    | yang boleh menyetujui hanyalah orang yang memang tercantum pada langkah
    | yang sedang aktif. Permission approve akan memberi hak menyetujui apa
    | saja kepada siapa saja yang memilikinya -- justru kebalikan dari gunanya
    | approval flow.
    |--------------------------------------------------------------------------
    */
    public function approve(
        string $publicId,
        Request $request,
        BusinessTripApprovalService $approvalService,
        BusinessTripNotificationService $notificationService,
        BusinessTripMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.user_not_authenticated'),
            ], 401);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::beginTransaction();

        try {
            $trip = $this->lockVisible($publicId, $user);

            if (!$trip) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.not_found'),
                ], 404);
            }

            if (strtoupper((string) $trip->status) !== BusinessTrip::STATUS_IN_PROGRESS) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.approve_not_in_progress'),
                ], 422);
            }

            $hasil = $approvalService->approveCurrentStep(
                $trip,
                $user,
                $validated['notes'] ?? null,
            );

            if ($hasil['is_final_approved'] ?? false) {
                $approvalService->markTripApproved($trip, $user);
            }

            DB::commit();

            $trip->refresh();

            $adaLagi = (bool) ($hasil['has_pending_approval'] ?? false);

            try {
                $notificationService->notifyApprovalStep($trip, $user, $hasil['approval'], $adaLagi);

                /* Langkah berikutnya perlu diberi tahu giliran sudah sampai padanya. */
                if ($adaLagi) {
                    $notificationService->notifyApprovalRequest($trip);
                }

                /*
                | Perjalanan yang tuntas disetujui menimbulkan pekerjaan di tempat
                | lain -- pemesanan hotel dan tiket. Yang mengerjakannya tidak
                | pernah tersentuh alur approval, jadi ia dikabari di sini.
                */
                if (!$adaLagi) {
                    $notificationService->notifyFinalApprovedSubscribers($trip);
                }
            } catch (\Throwable $e) {
                Log::error('[Perdin] Notifikasi approval gagal dibuat', [
                    'business_trip_id' => $trip->id,
                    'message' => $e->getMessage(),
                ]);
            }

            try {
                $mailService->sendApprovalStep($trip, $user, $adaLagi);

                if ($adaLagi) {
                    $mailService->sendApprovalRequest($trip);
                }

                if (!$adaLagi) {
                    $mailService->sendFinalApprovedSubscribers($trip);
                }
            } catch (\Throwable $e) {
                Log::error('[Perdin] Email approval gagal dikirim', [
                    'business_trip_id' => $trip->id,
                    'message' => $e->getMessage(),
                ]);
            }

            $trip->load(['itineraries', 'participants', 'approvals']);

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.approved'),
                'data' => $this->transform($trip),
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('business_trip_messages.approve_failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Perdin] Approve error', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.approve_failed'),
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Tolak
    |--------------------------------------------------------------------------
    | Dokumen yang ditolak kembali bisa disunting dan diajukan ulang, dengan
    | nomor yang sama. Ia dokumen yang sama, bukan dokumen baru.
    |--------------------------------------------------------------------------
    */
    public function reject(
        string $publicId,
        Request $request,
        BusinessTripApprovalService $approvalService,
        BusinessTripNotificationService $notificationService,
        BusinessTripMailService $mailService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.user_not_authenticated'),
            ], 401);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'max:1000'],
        ]);

        DB::beginTransaction();

        try {
            $trip = $this->lockVisible($publicId, $user);

            if (!$trip) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.not_found'),
                ], 404);
            }

            if (strtoupper((string) $trip->status) !== BusinessTrip::STATUS_IN_PROGRESS) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.approve_not_in_progress'),
                ], 422);
            }

            /*
            | Diperiksa sebelum apa pun berubah -- aturan yang sama dengan
            | pembatalan, dan sebabnya pun sama: dokumen yang sudah di tangan
            | Finance tidak ditarik diam-diam.
            */
            $menahan = $this->dokumenMenahan($trip, 'reject');

            if ($menahan) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $menahan,
                ], 422);
            }

            $approvalService->rejectCurrentStep($trip, $user, $validated['notes']);
            $approvalService->markTripRejected($trip, $user, $validated['notes']);

            /*
            | FPU dan Claim yang bergantung padanya ikut gugur. Perjalanannya
            | tidak jadi ada, jadi tidak ada yang perlu dibiayai.
            */
            $gugur = $this->gugurkanTurunan($trip, $user, 'reject', $validated['notes']);

            DB::commit();

            $this->kabarkanTurunanGugur($gugur, $trip, 'rejected');

            $trip->refresh();

            try {
                $notificationService->notifyRejected($trip, $user, $validated['notes']);
            } catch (\Throwable $e) {
                Log::error('[Perdin] Notifikasi penolakan gagal dibuat', [
                    'business_trip_id' => $trip->id,
                    'message' => $e->getMessage(),
                ]);
            }

            try {
                $mailService->sendRejected($trip, $user, $validated['notes']);
            } catch (\Throwable $e) {
                Log::error('[Perdin] Email penolakan gagal dikirim', [
                    'business_trip_id' => $trip->id,
                    'message' => $e->getMessage(),
                ]);
            }

            $trip->load(['itineraries', 'participants', 'approvals']);

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.rejected'),
                'data' => $this->transform($trip),
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first()
                    ?? __('business_trip_messages.reject_failed'),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Perdin] Reject error', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.reject_failed'),
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Batalkan
    |--------------------------------------------------------------------------
    | Dipakai pemohon yang perjalanannya urung. Berbeda dari hapus: dokumennya
    | tetap ada, hanya berhenti berjalan -- karena approver sudah terlanjur
    | melihatnya.
    |--------------------------------------------------------------------------
    */
    /**
     * Pesan penolakan bila ada dokumen yang sudah di tangan Finance.
     *
     * Mengembalikan null bila tidak ada yang menahan. Pesannya menyebut nomor
     * dokumennya, penerimanya, dan jalan keluarnya -- penolakan yang tidak
     * mengatakan apa yang harus dilakukan hanya memindahkan kebingungan.
     */
    private function dokumenMenahan(BusinessTrip $trip, string $aksi): ?string
    {
        $penahan = app(BusinessTripDependentDocumentService::class)->blocking($trip);

        if (!$penahan) {
            return null;
        }

        $dokumen = __(
            'business_trip_messages.document_label_' . $penahan['kind'],
            ['number' => $penahan['number']],
        );

        /*
        | Yang baru diterima masih bisa dilepas Finance lewat batal terima.
        | Yang uangnya sudah keluar tidak -- dan menyuruh orang mencoba jalan
        | yang tidak ada lebih buruk daripada mengatakan tidak bisa.
        */
        return $penahan['reversible']
            ? __("business_trip_messages.{$aksi}_blocked_received", [
                'document' => $dokumen,
                'receiver' => $penahan['receiver'],
            ])
            : __("business_trip_messages.{$aksi}_blocked_paid", [
                'document' => $dokumen,
            ]);
    }

    /**
     * Menggugurkan dokumen turunannya, lalu mengabari yang berkepentingan.
     *
     * Pengguguran berada di dalam transaksi pemanggilnya; pengabaran tidak --
     * ia dipanggil terpisah sesudah commit. Keduanya sengaja tidak disatukan
     * supaya batas itu terlihat di tempat pemakaiannya.
     *
     * @return array<int, array{kind: string, model: mixed, approvals: \Illuminate\Support\Collection}>
     */
    private function gugurkanTurunan(
        BusinessTrip $trip,
        $user,
        string $aksi,
        string $alasan,
    ): array {
        $catatan = __(
            "business_trip_messages.dependent_cancelled_by_{$aksi}",
            [
                'trip' => (string) $trip->trip_number,
                'reason' => trim($alasan),
            ],
        );

        return app(BusinessTripDependentDocumentService::class)
            ->cascadeCancel($trip, $user, $catatan);
    }

    /**
     * Mengabari pemohon dan penyetuju dokumen yang gugur.
     *
     * Kegagalan di sini tidak boleh menggagalkan pembatalan perdinnya: yang
     * sudah tersimpan tetap benar, dan kabar yang gagal terkirim adalah
     * kerugian yang jauh lebih kecil daripada perdin yang batal separuh.
     */
    private function kabarkanTurunanGugur(array $gugur, BusinessTrip $trip, string $aksi): void
    {
        foreach ($gugur as $satu) {
            try {
                $layanan = $satu['kind'] === 'claim'
                    ? app(ClaimNotificationService::class)
                    : app(CashAdvanceNotificationService::class);

                $layanan->notifyLapsedByBusinessTrip(
                    $satu['model'],
                    (string) $trip->trip_number,
                    $aksi,
                    $satu['approvals'],
                );
            } catch (\Throwable $e) {
                Log::error('[Perdin] Kabar dokumen gugur gagal dibuat', [
                    'business_trip_id' => $trip->id,
                    'kind' => $satu['kind'],
                    'document_id' => $satu['model']->id ?? null,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Kembalikan Perdin ke pemohon untuk direvisi
    |--------------------------------------------------------------------------
    | SATU PINTU SAJA: approver yang sedang memegang dokumennya.
    |
    | Perdin tidak punya tahap penerimaan berkas dan tidak pernah menjadi
    | uang pada dirinya sendiri, jadi tidak ada meja Finance yang bisa
    | mengembalikannya -- biaya perjalanannya diajukan lewat FPU atau Claim,
    | dan di sanalah pintu Finance berada.
    |
    | Penjaganya sama dengan tombol Setujui: getUserCurrentApproval sekaligus
    | menolak pemohon atas dokumennya sendiri.
    |
    | Perdin yang sudah dirujuk FPU TIDAK dikunci. Dokumen yang menumpangnya
    | memang akan ikut terpengaruh, dan itu memang maksudnya: yang keliru
    | pada perjalanannya harus diperbaiki di perjalanannya, bukan ditambal
    | di dokumen yang menumpang.
    |--------------------------------------------------------------------------
    */
    public function returnForRevision(
        string $publicId,
        Request $request,
        BusinessTripApprovalService $approvalService,
        BusinessTripMailService $mailService,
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
                    'message' => __('business_trip_messages.forbidden_approve'),
                ], 401);
            }

            $trip = $this->lockVisible($publicId, $user);

            if (!$trip) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.not_found'),
                ], 404);
            }

            if (strtoupper((string) $trip->status) !== BusinessTrip::STATUS_IN_PROGRESS) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.only_in_progress'),
                ], 422);
            }

            $approval = $approvalService->getUserCurrentApproval($trip, $user, true);

            if (!$approval) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.not_active_approver'),
                ], 403);
            }

            $hasil = $revisionService->kembalikan(
                document: $trip,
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

            $trip->refresh();

            try {
                app(RevisionNotifier::class)->dikembalikan($trip, $revisi);

                $mailService->sendReturnedForRevision(
                    $trip,
                    $user,
                    $validated['reason'],
                    (int) $revisi->revision_number,
                );
            } catch (\Throwable $notifyError) {
                Log::error('[Perdin] Notifikasi pengembalian gagal', [
                    'business_trip_id' => $trip->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('fund_request_messages.return_for_revision.success'),
                'data' => [
                    'public_id' => $trip->encrypted_id,
                    'trip_number' => $trip->trip_number,
                    'status' => $trip->status,
                    'revision_count' => (int) $trip->revision_count,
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

            Log::error('[Perdin] Kembalikan untuk revisi error', [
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

    public function cancel(
        string $publicId,
        Request $request,
        BusinessTripApprovalService $approvalService,
    ): JsonResponse {
        $user = $request->user();

        if (!$user || !$user->hasPermission('business_trip.cancel')) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.forbidden_cancel'),
            ], 403);
        }

        /*
        | Alasannya wajib, bukan sekadar boleh diisi.
        |
        | Penyetuju yang kehilangan dokumen dari daftar tugasnya berhak tahu
        | kenapa. Tanpa alasan, yang tersisa hanya dokumen yang lenyap begitu
        | saja -- dan yang menyetujui akan mengira sistemnya yang keliru.
        */
        $validated = $request->validate([
            'notes' => ['required', 'string', 'min:3', 'max:1000'],
        ], [],  [
            'notes' => __('business_trip_messages.cancel_notes_label'),
        ]);

        DB::beginTransaction();

        try {
            $trip = $this->lockForAction($publicId, $user, 'business_trip.cancel');

            if (!$trip) {
                DB::rollBack();

                /* Dihitung SESUDAH rollback -- supaya tidak menahan kunci. */
                [$kode, $pesan] = $this->tolakanAksi($publicId, $user);

                return response()->json([
                    'success' => false,
                    'message' => $pesan,
                ], $kode);
            }

            /*
            | Daftarnya ada di modelnya -- lihat CANCELLABLE_STATUSES.
            |
            | Draft tidak ikut: belum pernah dilihat siapa pun, jadi tidak ada
            | yang perlu diberi tahu dan tidak ada jejak yang perlu
            | ditinggalkan; untuk draft yang tersedia Hapus.
            |
            | Yang sedang butuh revisi IKUT, justru karena alasan yang sama
            | dibalik: dokumennya sudah pernah diajukan dan sudah dilihat
            | approver. Tanpa pintu ini, perjalanan yang dikembalikan lalu
            | memang tidak jadi menggantung selamanya di meja pemohon.
            */
            if (!in_array(
                strtoupper((string) $trip->status),
                BusinessTrip::CANCELLABLE_STATUSES,
                true,
            )) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.cancel_not_allowed'),
                ], 422);
            }

            /*
            | Diperiksa sebelum apa pun berubah.
            |
            | Dokumen yang sudah di tangan Finance menahan pembatalan ini:
            | berkasnya sudah di meja orang, mungkin uangnya sudah disiapkan.
            | Yang dilakukan bukan menariknya diam-diam, melainkan mengatakan
            | siapa yang memegangnya dan apa jalan keluarnya.
            */
            $menahan = $this->dokumenMenahan($trip, 'cancel');

            if ($menahan) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $menahan,
                ], 422);
            }

            /* Langkah yang belum terpakai ikut dimatikan supaya tidak menggantung. */
            BusinessTripApproval::where('business_trip_id', $trip->id)
                ->whereIn('status', [
                    BusinessTripApproval::STATUS_WAITING,
                    BusinessTripApproval::STATUS_PENDING,
                ])
                ->update([
                    'status' => BusinessTripApproval::STATUS_CANCELLED,

                    /*
                    | Alasannya ikut ke langkah persetujuannya. Penyetuju
                    | membaca riwayat ini, dan kalimat tetap seperti
                    | "dibatalkan" tidak menjawab pertanyaan kenapa.
                    */
                    'notes' => __('business_trip_messages.cancel_step_note', [
                        'reason' => trim($validated['notes']),
                    ]),

                    'updated_at' => now(),
                ]);

            $trip->update([
                'status' => BusinessTrip::STATUS_CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_notes' => trim($validated['notes']),
            ]);

            /*
            | FPU dan Claim yang bergantung padanya ikut gugur, di dalam
            | transaksi yang sama. Perjalanannya tidak jadi ada, jadi tidak ada
            | yang perlu dibiayai -- dan dokumen yang ditinggalkan hidup akan
            | membeku tanpa ada yang tahu ia perlu dibereskan.
            */
            $gugur = $this->gugurkanTurunan($trip, $user, 'cancel', $validated['notes']);

            DB::commit();

            $this->kabarkanTurunanGugur($gugur, $trip, 'cancelled');

            $trip->refresh()->load(['itineraries', 'participants', 'approvals']);

            return response()->json([
                'success' => true,
                'message' => __('business_trip_messages.cancelled'),
                'data' => $this->transform($trip),
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('[Perdin] Cancel error', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.cancel_failed'),
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Cetak
    |--------------------------------------------------------------------------
    */

    /**
     * Tautan cetak berumur sepuluh menit.
     *
     * Dua syarat diperiksa DI SINI, bukan hanya saat PDF-nya dibuat: tautan
     * yang terlanjur diberikan akan disimpan orang, dan syarat yang hanya
     * diperiksa di ujung berarti tautan lama tetap bisa dipakai setelah
     * keadaannya berubah.
     */
    public function generatePrintUrl(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('business_trip.print')) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.forbidden_print'),
            ], 403);
        }

        try {
            $trip = $this->findVisible($publicId, $user);

            if (!$trip) {
                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.not_found'),
                ], 404);
            }

            if (strtoupper((string) $trip->status) !== BusinessTrip::STATUS_APPROVED) {
                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.print_not_approved'),
                ], 422);
            }

            /*
            | Pilihannya ikut ke dalam tanda tangan URL-nya, bukan ditempelkan
            | sesudahnya: parameter di luar tanda tangan bisa diubah siapa pun
            | yang memegang tautannya.
            */
            $pilihan = ['publicId' => $publicId];

            if ($request->boolean('with_attachments')) {
                $pilihan['with_attachments'] = 1;
            }

            if ($request->boolean('with_linked_document')) {
                $pilihan['with_linked_document'] = 1;
            }

            $relativeUrl = URL::temporarySignedRoute(
                'business-trip.perdin.print-signed',
                now()->addMinutes(10),
                $pilihan,
                false,
            );

            return response()->json([
                'success' => true,
                'url' => rtrim(config('app.url'), '/') . $relativeUrl,
            ])->header('Content-Type', 'application/json; charset=UTF-8');
        } catch (DecryptException | ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[Perdin] Generate print URL error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.print_failed'),
            ], 500);
        }
    }

    /**
     * PDF-nya sendiri, dilayani lewat tautan bertanda tangan.
     *
     * Syaratnya diperiksa ulang di sini. Tautan bertanda tangan membuktikan
     * tautannya sah dan belum kedaluwarsa -- ia tidak membuktikan dokumennya
     * masih layak dicetak.
     */
    public function printSigned(string $publicId, Request $request)
    {
        try {
            $id = (int) Crypt::decryptString($publicId);

            $trip = BusinessTrip::with(['itineraries', 'participants', 'approvals', 'branchData'])
                ->findOrFail($id);

            if (strtoupper((string) $trip->status) !== BusinessTrip::STATUS_APPROVED) {
                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.print_not_approved'),
                ], 422);
            }

            $penyusun = app(CombinedPrintComposer::class);

            /*
            | Dokumen keuangannya, bila diminta digabung.
            |
            | Susunannya tetap dokumen keuangan di atas lalu perdin di bawahnya,
            | walau yang menekan tombol cetak halaman perdin -- satu berkas
            | gabungan harus tersusun sama dari pintu mana pun.
            */
            if ($request->boolean('with_linked_document')) {
                $penahan = $penyusun->documentBlocker($trip);

                if ($penahan) {
                    return response()->json([
                        'success' => false,
                        'message' => $penahan,
                    ], 422);
                }

                return $this->cetakGabungan($trip, $penyusun->documentFor($trip), $request);
            }

            /* Berkas pemesanan GA, bila diminta digabung. */
            $lampiran = $request->boolean('with_attachments')
                ? $penyusun->tripAttachments($trip)
                : ['pages' => [], 'others' => []];

            $pdf = Pdf::loadView('pdf.business-trip', array_merge(
                $this->tripViewData($trip),
                [
                    'attachmentPages' => $lampiran['pages'],
                    'attachmentOthers' => $lampiran['others'],
                ],
            ))->setPaper('a4', 'portrait');

            $nama = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $trip->trip_number), '-');

            $response = response()->make($pdf->output(), 200);

            $response->headers->set('Content-Type', 'application/pdf');

            /* inline supaya PDF terbuka langsung di tab, bukan terunduh. */
            $response->headers->set(
                'Content-Disposition',
                'inline; filename="' . ($nama !== '' ? $nama : 'PERDIN-' . $trip->id) . '.pdf"',
            );

            return $response;
        } catch (DecryptException | ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[Perdin] Print error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.print_failed'),
            ], 500);
        }
    }

    /**
     * Data tampilan cetakan perdin.
     *
     * Publik karena dipakai juga oleh cetakan gabungan yang dirender dari
     * modul lain. Dibagikan, bukan disalin: dua salinan yang ditulis
     * terpisah selalu berakhir berbeda, dan yang berbeda di sini isi
     * dokumen resmi.
     *
     * @return array<string, mixed>
     */
    public function tripViewData(BusinessTrip $trip): array
    {
        $trip->loadMissing(['itineraries', 'participants', 'approvals', 'branchData']);

        return [
            'trip' => $trip,
            'requester' => $this->buildRequesterSigner($trip),
            'approvers' => $this->buildApproverSigners($trip),
        ];
    }

    /**
     * Cetakan gabungan, diminta dari halaman perdin.
     *
     * TIDAK MEMBANGUN PDF-NYA SENDIRI. Ia menyerahkannya ke controller
     * dokumen keuangannya, yang sudah tahu cara menyusunnya -- jalur yang
     * sama persis dengan yang dipakai ketika orang mencetak dari halaman
     * FPU, Claim, atau Realisasi.
     *
     * Dua jalur yang membangun berkas yang sama cepat atau lambat
     * menghasilkan berkas yang berbeda, dan bedanya tidak akan terlihat
     * sampai ada yang membandingkan dua cetakan berdampingan.
     */
    private function cetakGabungan(BusinessTrip $trip, object $dokumen, Request $request)
    {
        $controller = match ($dokumen::class) {
            CashAdvance::class => CashAdvanceController::class,
            Claim::class => ClaimController::class,
            CashAdvanceRealization::class => CashAdvanceRealizationController::class,
        };

        /*
        | Permintaan baru, bukan yang ini. Yang ini membawa tanda tangan URL
        | milik rute perdin; meneruskannya apa adanya akan membuat pemeriksaan
        | di seberang membaca tanda tangan untuk rute yang salah.
        */
        $permintaan = Request::create('/', 'GET', [
            'with_business_trip' => 1,
            'with_attachments' => $request->boolean('with_attachments') ? 1 : 0,
        ]);

        $permintaan->setUserResolver($request->getUserResolver());

        return app($controller)->print($permintaan, $dokumen->encrypted_id);
    }

    /**
     * Penanda tangan pemohon, dibekukan saat mengajukan.
     */
    private function buildRequesterSigner(BusinessTrip $trip): object
    {
        return (object) [
            'name' => $trip->employee_name ?: '-',
            'signature_file' => $this->signatureFile($trip->requester_signature_path),
            'signed_at' => $trip->requester_signed_at ?? $trip->submitted_at,
        ];
    }

    /**
     * Penyetuju yang benar-benar sudah menyetujui, berurutan menurut langkahnya.
     *
     * Yang belum menyetujui tidak dicetak: kolom tanda tangan kosong pada
     * dokumen yang sudah sah justru menimbulkan pertanyaan yang tidak perlu.
     */
    private function buildApproverSigners(BusinessTrip $trip)
    {
        return $trip->approvals
            ->filter(
                fn (BusinessTripApproval $a): bool => strtoupper(trim((string) $a->status))
                    === BusinessTripApproval::STATUS_APPROVED,
            )
            ->sortBy(
                fn (BusinessTripApproval $a): string => sprintf(
                    '%010d-%010d',
                    (int) $a->step_order,
                    (int) $a->id,
                ),
            )
            ->map(fn (BusinessTripApproval $a): object => (object) [
                'label' => $a->label ?: 'Penyetuju',
                'name' => $a->approver_name_snapshot ?? '-',
                'signature_file' => $this->signatureFile($a->signature_path),
                'signed_at' => $a->approved_at ?? $a->signed_at,
            ])
            ->values();
    }

    private function signatureFile(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        return storage_path('app/public/' . ltrim($path, '/'));
    }
    /*
    |==========================================================================
    | Bagian dalam
    |==========================================================================
    */

    /**
     * Dokumen yang boleh dilihat akun ini, dikunci untuk diubah.
     *
     * Dikunci karena dua orang bisa menekan Setujui bersamaan pada langkah
     * yang sama.
     */
    private function lockVisible(string $publicId, $user): ?BusinessTrip
    {
        try {
            $id = (int) Crypt::decryptString($publicId);
        } catch (\Throwable $e) {
            return null;
        }

        $query = BusinessTrip::query()->whereKey($id)->lockForUpdate();

        $this->applyVisibilityScope($query, $user, $this->resolveViewContext($user));

        return $query->first();
    }

    /**
     * Aturan yang sama dipakai saat menyimpan dan mengubah.
     *
     * Identitas pemohon sengaja TIDAK ada di sini -- ia tidak diterima dari
     * layar sama sekali.
     */
    private function rules(): array
    {
        return [
            'destination' => ['required', 'string', 'max:255'],

            /*
            | Tidak boleh mundur ke belakang. Izin perjalanan mendahului
            | perjalanannya, bukan menyusul -- dan perdin yang berangkatnya
            | sudah lewat tidak ada lagi yang bisa diizinkan.
            |
            | Ditegakkan di sini juga, bukan hanya di kalender: batas yang hanya
            | ada di layar bukan batas.
            */
            'depart_date' => ['required', 'date', 'after_or_equal:today'],
            'depart_time' => ['required', 'date_format:H:i'],

            /* Pulang tidak boleh mendahului berangkat. */
            'return_date' => ['required', 'date', 'after_or_equal:depart_date'],
            'return_time' => ['required', 'date_format:H:i'],

            'purpose' => ['required', 'string'],
            'notes' => ['nullable', 'string'],

            'itineraries' => ['required', 'array', 'min:1'],
            /*
            | Tanggal rundown harus berada DI DALAM periode perjalanannya.
            |
            | Aturannya menunjuk ke medan lain pada kiriman yang sama, jadi ia
            | ikut berpindah kalau periodenya diubah -- tidak ada angka tetap
            | yang bisa tertinggal.
            |
            | Ditegakkan DI SINI, bukan hanya di layar: batas yang hanya ada di
            | browser bukan batas -- siapa pun yang bisa menyusun permintaan
            | sendiri melewatinya tanpa usaha.
            */
            'itineraries.*.date' => [
                'required',
                'date',
                'after_or_equal:depart_date',
                'before_or_equal:return_date',
            ],
            'itineraries.*.time_start' => ['required', 'date_format:H:i'],
            'itineraries.*.time_end' => ['nullable', 'date_format:H:i'],
            'itineraries.*.timezone' => ['required', Rule::in(BusinessTripItinerary::TIMEZONES)],
            'itineraries.*.description' => ['required', 'string'],

            /*
            | Peserta lain yang ikut. Boleh kosong: perjalanan yang dijalani
            | sendiri adalah keadaan yang paling biasa, dan perdin yang sudah
            | ada semuanya begitu.
            |
            | Batas 50 bukan aturan kantor, hanya penjaga terhadap kiriman
            | yang rusak atau disusun sendiri -- jumlah akun aktifnya pun
            | masih di bawah itu.
            */
            'participants' => ['nullable', 'array', 'max:50'],
            'participants.*' => ['integer', 'exists:users,id'],
        ];
    }

    /**
     * Menulis ulang seluruh rundown.
     *
     * Dihapus lalu ditulis ulang, bukan dicocokkan baris per baris: barisnya
     * tidak punya identitas yang berarti bagi pengguna -- ia hanya urutan --
     * sehingga mencocokkan id justru memperumit tanpa menambah apa pun.
     */
    /**
     * Menulis ulang daftar peserta, seluruhnya.
     *
     * Ditulis ulang, bukan ditambal: daftar peserta datang dari layar sebagai
     * satu himpunan utuh, dan menyelaraskan baris demi baris hanya menambah
     * jalan untuk salah tanpa menambah satu pun keterangan.
     *
     * IDENTITASNYA DISALIN DI SINI, bukan dibaca saat ditampilkan. Aturannya
     * sama dengan identitas pemohon: dokumen yang sudah disetujui tidak boleh
     * berubah sendiri mengikuti mutasi jabatan orangnya.
     *
     * @param  array<int, mixed>  $userIds
     */
    private function syncParticipants(BusinessTrip $trip, array $userIds): void
    {
        $trip->participants()->delete();

        /*
        | Pemohonnya dibuang dari daftar, bukan ditolak dengan pesan
        | kesalahan.
        |
        | Ia memang ikut -- dokumennya atas namanya -- dan bagian identitas
        | sudah menyebutnya. Menolak kiriman yang menyertakan namanya berarti
        | menghukum pemohon atas hal yang tidak salah; cukup tidak dicatat
        | dua kali.
        */
        $pemohonId = (int) ($trip->user_id ?: ($trip->submitted_by ?? $trip->created_by));

        $bersih = collect($userIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0 && $id !== $pemohonId)
            ->unique()
            ->values();

        if ($bersih->isEmpty()) {
            return;
        }

        $urut = 1;

        foreach ($bersih as $userId) {
            $akun = User::find($userId);

            if (!$akun) {
                continue;
            }

            $identitas = $this->resolveEmployeeIdentity($akun);

            BusinessTripParticipant::create([
                'business_trip_id' => $trip->id,
                'user_id' => $userId,
                'employee_name' => $identitas['employee_name'],
                'department_id' => $identitas['department_id'],
                'department_name' => $identitas['department_name'],
                'position_name' => $identitas['position_name'],
                'sort_no' => $urut++,
            ]);
        }
    }

    private function syncItineraries(BusinessTrip $trip, array $baris): void
    {
        $trip->itineraries()->forceDelete();

        $urut = 1;

        foreach ($baris as $b) {
            BusinessTripItinerary::create([
                'business_trip_id' => $trip->id,
                'sort_no' => $urut++,
                'date' => $b['date'],
                'time_start' => $b['time_start'],
                'time_end' => $b['time_end'] ?? null,
                'timezone' => $b['timezone'],
                'description' => trim((string) $b['description']),
            ]);
        }
    }

    /**
     * Nama, department, jabatan, dan cabang milik akun yang sedang login.
     *
     * Jabatan diambil dari nama role -- di aplikasi ini role memang berisi
     * jabatan ("Supervisor Procurement", "Finance Spv"), bukan peran teknis.
     */
    private function resolveEmployeeIdentity($user): array
    {
        $baris = DB::table('users as u')
            ->leftJoin('departments as d', 'd.id', '=', 'u.departemen_id')
            ->leftJoin('cabang as c', 'c.id', '=', 'u.cabang_id')
            ->where('u.id', $user->id)
            ->first([
                'u.name',
                'u.departemen_id',
                'u.cabang_id',
                'u.id_role',
                'd.nama as department_name',
                'c.nama_cabang as branch_name',
            ]);

        return [
            'employee_name' => (string) ($baris->name ?? $user->name),
            'department_id' => $baris && $baris->departemen_id ? (int) $baris->departemen_id : null,
            'department_name' => $baris->department_name ?? null,
            'position_name' => $this->resolvePositionName($user->id, $baris->id_role ?? null),
            'branch' => $baris && $baris->cabang_id ? (string) $baris->cabang_id : null,
            'branch_name' => $baris->branch_name ?? null,
        ];
    }

    /**
     * Nama jabatan seseorang, dibaca dari tempat yang benar-benar dipakai.
     *
     * user_roles LEBIH DULU, users.id_role sebagai cadangan.
     *
     * Urutannya penting. Kolom users.id_role adalah peninggalan struktur lama:
     * sebagian besar akun mengisinya NULL, dan peran yang sesungguhnya ada di
     * user_roles. Membaca kolom lamanya lebih dulu membuat kolom Jabatan kosong
     * untuk hampir semua orang -- termasuk akun yang jelas menampilkan
     * jabatannya di menu profil.
     *
     * Satu akun bisa memegang lebih dari satu role; yang pertama dipakai,
     * sama seperti getActiveRoleId() milik User.
     */
    private function resolvePositionName(int $userId, $legacyRoleId): ?string
    {
        $roleId = DB::table('user_roles')
            ->where('user_id', $userId)
            ->value('role_id')
            ?? $legacyRoleId;

        if (!$roleId) {
            return null;
        }

        return DB::table('roles')->where('id', (int) $roleId)->value('nama');
    }

    /**
     * Perdin yang boleh dilihat akun ini, dicari dari publicId-nya.
     *
     * Terbuka karena layar pemesanan memakainya juga. Aturan siapa boleh
     * melihat perdin mana hanya boleh ditulis di satu tempat -- menyalinnya
     * ke controller sebelah berarti dua aturan yang cepat atau lambat
     * berbeda jawabannya, dan yang berbeda itu soal siapa boleh membaca
     * dokumen siapa.
     */
    /**
     * Dokumen yang boleh DILIHAT akun ini.
     *
     * Termasuk dokumen yang masuk ke alur approval-nya walau di luar
     * cakupannya -- penyetuju memang harus bisa melihat apa yang ia putuskan.
     *
     * UNTUK AKSI YANG MENGUBAH, pakai findForAction(): melihat dan mengubah
     * bukan hal yang sama, dan scope permission aksinya yang berlaku di sana.
     */
    public function findVisible(string $publicId, $user): ?BusinessTrip
    {
        try {
            $id = (int) Crypt::decryptString($publicId);
        } catch (\Throwable $e) {
            return null;
        }

        $query = BusinessTrip::query()->whereKey($id);

        $this->applyVisibilityScope($query, $user, $this->resolveViewContext($user));

        return $query->first();
    }

    /**
     * Dokumen yang boleh DIUBAH akun ini lewat aksi tertentu.
     *
     * Dicari dengan aturan lihat, lalu disaring ulang dengan scope permission
     * AKSINYA. Dua langkah, dan keduanya perlu: yang pertama menjaga dokumen
     * di luar jangkauannya tidak bocor lewat pesan galat, yang kedua menjaga
     * scope aksinya benar-benar berlaku.
     *
     * Mengembalikan null bila tidak boleh -- pemanggilnya menjawab 404, sama
     * seperti dokumen yang memang tidak ada. Membedakan "tidak ada" dari "ada
     * tapi bukan milikmu" memberi tahu keberadaan dokumen orang lain kepada
     * yang tidak berhak mengetahuinya.
     */
    /**
     * Jawaban penolakan yang membedakan "tidak ada" dari "di luar cakupan".
     *
     * KENAPA PERLU DIBEDAKAN.
     *
     * findForAction() menolak karena dua sebab yang sangat berbeda:
     * dokumennya memang tidak terlihat oleh akun ini, atau dokumennya
     * terlihat tetapi cakupan izin AKSI-nya tidak mencakupnya. Keduanya
     * dahulu dijawab kalimat yang sama -- "Perjalanan Dinas tidak
     * ditemukan" -- dan kalimat itu menyesatkan pada sebab yang kedua:
     * pemohon sedang menatap dokumennya sendiri di layar lalu diberi tahu
     * bahwa dokumen itu tidak ada. Yang ia cari berikutnya adalah bug
     * pengambilan id, bukan pengaturan izinnya.
     *
     * Menjawab 404 pada dokumen yang TIDAK terlihat tetap dipertahankan:
     * membedakannya di sana sama saja memberitahukan keberadaan dokumen
     * orang lain kepada yang tidak berhak mengetahuinya. Yang sudah
     * terlihat tidak menyembunyikan apa pun lagi.
     *
     * @return array{0: int, 1: string} [kode HTTP, pesan]
     */
    private function tolakanAksi(string $publicId, $user): array
    {
        return $this->findVisible($publicId, $user)
            ? [403, __('business_trip_messages.action_out_of_scope')]
            : [404, __('business_trip_messages.not_found')];
    }

    private function findForAction(string $publicId, $user, string $permission): ?BusinessTrip
    {
        $trip = $this->findVisible($publicId, $user);

        return $trip && DocumentActionScope::allows($user, $permission, $trip, [
            'branch' => 'branch',
            'department' => 'department_id',
            'owner' => 'created_by',
        ]) ? $trip : null;
    }

    /** Sama dengan findForAction, tetapi mengunci barisnya. */
    private function lockForAction(string $publicId, $user, string $permission): ?BusinessTrip
    {
        $trip = $this->lockVisible($publicId, $user);

        return $trip && DocumentActionScope::allows($user, $permission, $trip, [
            'branch' => 'branch',
            'department' => 'department_id',
            'owner' => 'created_by',
        ]) ? $trip : null;
    }

    /**
     * Cakupan data yang boleh dilihat akun ini.
     *
     * Bentuknya ditiru dari modul pengajuan dana, dikurangi jalur approver --
     * perdin belum punya persetujuan, jadi belum ada orang yang perlu melihat
     * dokumen di luar cakupannya.
     */
    private function resolveViewContext($user): array
    {
        $scope = strtoupper(
            trim((string) ($user->getPermissionScope('business_trip.view') ?? 'NONE')),
        );

        if (!in_array($scope, self::ALLOWED_SCOPES, true)) {
            $scope = 'NONE';
        }

        $penugasan = DB::table('user_access_assignments')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get(['branch_id', 'department_id']);

        $branchIds = collect([(int) ($user->cabang_id ?? 0)])
            ->merge($penugasan->pluck('branch_id')->map(fn ($id): int => (int) $id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $departmentIds = collect([(int) ($user->departemen_id ?? 0)])
            ->merge($penugasan->pluck('department_id')->map(fn ($id): int => (int) $id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        /*
        | Role dipakai menjawab "apakah saya penyetujunya" -- sebuah langkah
        | boleh menunjuk jabatan, bukan hanya orang.
        */
        $roleIds = collect([$user->id_role ?? null])
            ->merge(
                DB::table('user_roles')->where('user_id', $user->id)->pluck('role_id'),
            )
            ->filter(fn ($id): bool => $id !== null && (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        return [
            'scope' => $scope,
            'branchIds' => $branchIds,
            'departmentIds' => $departmentIds,
            'roleIds' => $roleIds,
        ];
    }

    private function applyVisibilityScope($query, $user, array $context): void
    {
        $scope = $context['scope'];

        if ($scope === 'ALL') {
            return;
        }

        /*
        | Cakupan biasa, ATAU tercantum sebagai penyetuju.
        |
        | Penyetuju sering berada di luar cabang dan department pemohon --
        | itulah gunanya matriks approval. Tanpa jalur kedua ini, dokumennya
        | tidak terlihat oleh orang yang justru diminta menandatanganinya, dan
        | ia berhenti di tengah tanpa penjelasan: yang menekan Setujui hanya
        | melihat "tidak ditemukan".
        |
        | Bentuknya sama dengan FPU dan Claim.
        */
        $query->where(function ($boleh) use ($scope, $user, $context): void {
            $boleh->where(function ($cakupan) use ($scope, $user, $context): void {
                if ($scope === 'OWN_DATA') {
                    $cakupan->where('business_trips.user_id', $user->id);

                    return;
                }

                if ($scope === 'OWN_DEPARTMENT') {
                    $context['departmentIds']->isEmpty()
                        ? $cakupan->whereRaw('1 = 0')
                        : $cakupan->whereIn(
                            'business_trips.department_id',
                            $context['departmentIds']->all(),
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
                    if ($context['branchIds']->isEmpty() || $context['departmentIds']->isEmpty()) {
                        $cakupan->whereRaw('1 = 0');

                        return;
                    }

                    $cakupan
                        ->whereIn(
                            'business_trips.branch',
                            $context['branchIds']->map(fn (int $id): string => (string) $id)->all(),
                        )
                        ->whereIn('business_trips.department_id', $context['departmentIds']->all());

                    return;
                }

                /* NONE atau cakupan yang tidak dikenal: tidak melihat apa pun. */
                $cakupan->whereRaw('1 = 0');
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
                $boleh->orWhere('business_trips.created_by', $user->id);
            }

            $boleh->orWhereHas('approvals', function ($approval) use ($user, $context): void {
                $approval->where(function ($penyetuju) use ($user, $context): void {
                    $penyetuju->where(function ($perOrang) use ($user): void {
                        $perOrang
                            ->where('approver_type', BusinessTripApproval::APPROVER_TYPE_USER)
                            ->where('approver_id', $user->id);
                    });

                    if ($context['roleIds']->isNotEmpty()) {
                        $penyetuju->orWhere(function ($perRole) use ($context): void {
                            $perRole
                                ->where('approver_type', BusinessTripApproval::APPROVER_TYPE_ROLE)
                                ->whereIn('approver_id', $context['roleIds']->all());
                        });
                    }
                });
            });
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    | Isinya persis daftar yang sedang tampil, termasuk saringannya -- lengkap
    | dengan rundown tiap perjalanan, yang di layar hanya terlihat setelah
    | rinciannya dibuka satu per satu.
    |--------------------------------------------------------------------------
    */
    public function exportExcel(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.user_not_authenticated'),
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
            if (!$user->hasPermission('business_trip.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.export.forbidden'),
                ], 403);
            }

            $context = $this->resolveViewContext($user);

            /*
            | Scope NONE berarti tidak ada satu pun perdin yang terlihat olehnya,
            | sehingga export pun tidak akan ada isinya.
            */
            if ($context['scope'] === 'NONE') {
                return response()->json([
                    'success' => false,
                    'message' => __('business_trip_messages.export.forbidden'),
                ], 403);
            }

            $query = BusinessTrip::query()
                ->with([
                    'branchData',

                    /*
                    | FPU yang menumpang perdin ini -- satu baris file untuk
                    | masing-masing. Diurutkan dari yang terlama supaya riwayat
                    | pengajuannya terbaca berurutan bila sempat ditolak.
                    |
                    | Rundown tidak dimuat: ia tidak ikut ke dalam file.
                    */
                    'cashAdvances' => function ($fpu): void {
                        $fpu->orderBy('id');
                    },
                ]);

            $this->applyVisibilityScope($query, $user, $context);
            $this->applyListFilters($query, $request);

            $data = $query
                ->orderByDesc('business_trips.id')
                ->get();

            $fileName = __('business_trip_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new BusinessTripExport($data),
                $fileName,
            );
        } catch (\Throwable $e) {
            Log::error('[Perdin] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('business_trip_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Saringan daftar, dipakai layar maupun export.
     *
     * Satu tempat untuk keduanya, bukan dua salinan: file yang isinya
     * berbeda dengan daftar yang sedang tampil membuat orang mengira salah
     * satunya bohong.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     */
    private function applyListFilters($query, Request $request): void
    {
        /* Pencarian bebas: nomor, nama, tujuan, keperluan. */
        if ($request->filled('search')) {
            $kata = trim((string) $request->input('search'));

            $query->where(function ($cari) use ($kata): void {
                foreach (['trip_number', 'employee_name', 'destination', 'purpose'] as $kolom) {
                    $cari->orWhere($kolom, 'ILIKE', '%' . $kata . '%');
                }
            });
        }

        if ($request->filled('status')) {
            $query->where('status', strtoupper(trim((string) $request->input('status'))));
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', (int) $request->input('department_id'));
        }

        if ($request->filled('branch')) {
            $query->where('branch', (string) $request->input('branch'));
        }

        /*
        | Saringan tanggal memakai periode perjalanannya, bukan tanggal
        | dokumen -- yang dicari orang adalah "siapa yang sedang di luar kota
        | minggu ini", bukan "dokumen mana yang diketik minggu ini".
        */
        if ($request->filled('depart_date_from')) {
            $query->whereDate('depart_date', '>=', $request->input('depart_date_from'));
        }

        if ($request->filled('depart_date_to')) {
            $query->whereDate('depart_date', '<=', $request->input('depart_date_to'));
        }
    }

    /**
     * Bentuk baris perdin untuk layar.
     *
     * Isinya tinggal di BusinessTripPresenter, karena detail FPU memakai
     * bentuk yang sama persis untuk modal rincian yang sama persis.
     *
     * @return array<string, mixed>
     */
    private function transform(BusinessTrip $trip, bool $canApprove = false): array
    {
        return BusinessTripPresenter::row($trip, $canApprove);
    }

    /**
     * Dokumen mana saja pada halaman ini yang menunggu tanda tangan akun ini.
     *
     * Satu kueri untuk seluruh halaman. Role ikut dihitung: sebuah langkah
     * boleh menunjuk jabatan, bukan hanya orang.
     *
     * @param  int[]  $tripIds
     * @return int[]
     */
    private function tripIdsWaitingFor($user, array $tripIds): array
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

        return BusinessTripApproval::query()
            ->whereIn('business_trip_id', $tripIds)
            ->where('status', BusinessTripApproval::STATUS_WAITING)
            ->where(function ($q) use ($user, $roleIds): void {
                $q->where(function ($byUser) use ($user): void {
                    $byUser
                        ->where('approver_type', BusinessTripApproval::APPROVER_TYPE_USER)
                        ->where('approver_id', $user->id);
                });

                if ($roleIds !== []) {
                    $q->orWhere(function ($byRole) use ($roleIds): void {
                        $byRole
                            ->where('approver_type', BusinessTripApproval::APPROVER_TYPE_ROLE)
                            ->whereIn('approver_id', $roleIds);
                    });
                }
            })
            ->pluck('business_trip_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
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
            'can_delete' => false,
            'can_submit' => false,
            'can_cancel' => false,
            'can_print' => false,
            'can_export' => false,
            'can_arrange' => false,
        ];
    }
}
