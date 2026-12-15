<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FundRequestRevision;
use App\Models\PettyCash;
use App\Models\PettyCashCeiling;
use App\Models\PettyCashTopup;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\PettyCash\PettyCashApprovalGeneratorService;
use App\Services\FundRequest\PettyCash\PettyCashApprovalService;
use App\Services\FundRequest\PettyCash\PettyCashEligibilityService;
use App\Services\FundRequest\PettyCash\PettyCashLedgerService;
use App\Services\FundRequest\PettyCash\PettyCashNotificationService;
use App\Services\FundRequest\PettyCash\PettyCashNumberService;
use App\Services\FundRequest\PettyCash\PettyCashService;
use App\Services\FundRequest\RevisionNotifier;
use App\Support\DocumentActionScope;
use App\Support\PettyCashVisibility;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| Pengisian kembali kas kecil
|--------------------------------------------------------------------------
| Nominalnya TIDAK diisi pemohon. Ia dihitung saat pengajuan dibuat: plafon
| dikurangi saldo berjalan. Formulirnya hanya menanyakan tanggal dan
| keterangan.
|
| Tidak ada tahap pencairan tersendiri. Begitu disetujui penuh, saldo langsung
| bertambah -- karena yang menyetujui terakhir adalah Finance yang juga
| mengirim uangnya, jadi persetujuannya dan keluarnya uang satu tindakan.
|--------------------------------------------------------------------------
*/
class PettyCashTopupController extends Controller
{
    private const TABEL = 'petty_cash_topups';
    private const TABEL_APPROVAL = 'petty_cash_topup_approvals';

    public function __construct(
        private readonly PettyCashService $pettyCash,
        private readonly PettyCashEligibilityService $kelayakan,
        private readonly PettyCashLedgerService $ledger,
        private readonly PettyCashApprovalService $mesin,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.view')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk melihat Top Up Petty Cash.',
            ], 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:30'],
            'branch' => ['nullable', 'integer'],
            'department' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $context = PettyCashVisibility::context($user, 'petty_cash_topup.view');

        $query = PettyCashTopup::query()->with([
            'branchData:id,nama_cabang,inisial_cabang',
            'departmentData:id,nama,kode',
            'creator:id,name,username',
            'finalApprover:id,name',
        ]);

        PettyCashVisibility::apply($query, $user, $context, self::TABEL, self::TABEL_APPROVAL);

        if (!empty($validated['search'])) {
            $cari = '%' . $validated['search'] . '%';

            $query->where(function ($q) use ($cari): void {
                $q->where('topup_number', 'ilike', $cari)->orWhere('subject', 'ilike', $cari);
            });
        }

        if (!empty($validated['status'])) {
            $query->where('status', strtoupper($validated['status']));
        }

        if (!empty($validated['branch'])) {
            $query->where('branch', (string) $validated['branch']);
        }

        /*
        | Saringan department. Ia TIDAK memperluas apa pun: cakupan sudah
        | dipasang di atas, dan saringan hanya mempersempit yang sudah boleh
        | dilihat. Layar menyembunyikan isiannya pada cakupan yang memang
        | hanya punya satu department -- tetapi penyembunyian di layar bukan
        | penjagaan, jadi urutan ini yang menjaganya.
        */
        if (!empty($validated['department'])) {
            $query->where('department_id', (int) $validated['department']);
        }

        if (!empty($validated['date_from'])) {
            $query->whereDate('date', '>=', $validated['date_from']);
        }

        if (!empty($validated['date_to'])) {
            $query->whereDate('date', '<=', $validated['date_to']);
        }

        $halaman = $query
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'success' => true,
            'data' => $halaman->through(fn (PettyCashTopup $row) => $this->baris($row, $user)),
            'meta' => [
                'scope' => $context['scope'],

                /*
                | Nomor baris pertama di halaman ini, supaya layar tidak
                | perlu menghitung ulang dari currentPage x rowPerPage --
                | dua angka yang bisa menjauh dari halaman yang sungguh
                | dikirim server begitu salah satunya dijepit di sini.
                */
                'from' => $halaman->firstItem() ?? 0,

                'holder_branch_ids' => $this->kelayakan->holderBranchIds($user)->all(),

                /*
                | Pilihan cabang pada formulir, termasuk yang plafonnya BELUM
                | diatur -- ditandai has_ceiling: false.
                |
                | Dikirim utuh supaya layar bisa menerangkan cabang yang belum
                | bisa dipakai, alih-alih menghilangkannya dari pilihan. Lihat
                | keterangan di holderBranchesWithCeilingFlag().
                */
                'holder_branches' => $this->kelayakan
                    ->holderBranchesWithCeilingFlag($user)
                    ->all(),

                /*
                | Cabang yang kas kecilnya sudah hidup. Dikirim supaya layar
                | bisa menjelaskan sendiri kenapa tombol "Buat" tidak ada:
                | memegang permission saja tidak cukup, dan pengguna tidak
                | punya cara lain mengetahui cabang mana yang sudah bisa.
                */
                'ceiling_branches' => PettyCashCeiling::query()
                    ->where('is_active', true)
                    ->with('branchData:id,nama_cabang')
                    ->get()
                    ->map(fn ($plafon) => $plafon->branchData?->nama_cabang)
                    ->filter()
                    ->values()
                    ->all(),
            ],
        ], 200);
    }

    public function show(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.view')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk melihat Top Up Petty Cash.',
            ], 403);
        }

        try {
            $dokumen = $this->findVisible($publicId, $user);
        } catch (DecryptException) {
            return $this->tidakDitemukan();
        }

        if (!$dokumen) {
            return $this->tidakDitemukan();
        }

        $dokumen->load([
            'branchData:id,nama_cabang,inisial_cabang',
            'departmentData:id,nama,kode',
            'creator:id,name,username',
            'submitter:id,name',
            'finalApprover:id,name',
            'canceller:id,name',
            'rejecter:id,name',
            'approvals',
            'ceiling',
            'revisions.returnedBy:id,name',
            'revisions.resubmittedBy:id,name',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->baris($dokumen, $user) + [
                'notes' => $dokumen->notes,
                'rejection_notes' => $dokumen->rejection_notes,
                'cancellation_notes' => $dokumen->cancellation_notes,

                /*
                |--------------------------------------------------------------
                | Nama-nama di balik setiap peristiwa
                |--------------------------------------------------------------
                | Hanya di sini, tidak ikut di baris(), karena keempatnya
                | relasi. Daftar berisi 100 baris hanya memuat empat relasi --
                | cabang, department, pembuat, penyetuju akhir -- dan
                | menambahkan tiga lagi demi kolom yang tidak ditampilkan di
                | tabel berarti membayar kueri untuk sesuatu yang tak terlihat.
                |
                | Tanggal penolakan dan pembatalan ikut dikirim di sini, bukan
                | di baris(), dengan alasan yang sama persis: keduanya hanya
                | berguna berdampingan dengan namanya.
                */
                'submitted_by_name' => $dokumen->submitter?->name,

                'rejected_at' => $dokumen->rejected_at,
                'rejected_by_name' => $dokumen->rejecter?->name,

                'cancelled_at' => $dokumen->cancelled_at,
                'cancelled_by_name' => $dokumen->canceller?->name,

                /*
                |--------------------------------------------------------------
                | Dokumen yang jadi dasarnya
                |--------------------------------------------------------------
                | DISUSUN ULANG, bukan salinan beku. Yang tersimpan di dokumen
                | hanya rentangnya; daftar petty cash-nya dihitung lagi dari
                | rentang itu setiap kali modal detail dibuka.
                |
                | Akibatnya harus disebut apa adanya di layar: pada rentang
                | yang ujungnya belum lewat, dokumen yang diterima sesudah
                | pengajuannya akan ikut muncul di sini -- padahal uangnya
                | tidak termasuk yang diganti. Selama nominalnya masih
                | dihitung dari plafon dikurangi saldo, daftar ini keterangan,
                | bukan rincian.
                |
                | Rentang yang tidak pernah direkam menghasilkan null, bukan
                | daftar kosong: keduanya berbeda arti, dan layar
                | membedakannya.
                */
                'basis_documents' => ($dokumen->basis_from && $dokumen->basis_to)
                    ? $this->dokumenDasar(
                        (int) $dokumen->branch,
                        Carbon::parse($dokumen->basis_from)->startOfDay(),
                        Carbon::parse($dokumen->basis_to)->endOfDay(),
                    )->all()
                    : null,

                /*
                | Riwayat revisinya: putaran pertama apa, kedua apa, dan apa
                | yang berubah di antaranya.
                |
                | revision_open adalah putaran yang BELUM ditutup -- itulah
                | yang dibaca layar pemohon untuk menampilkan alasan
                | pengembaliannya. Kosong berarti dokumennya tidak sedang
                | menunggu direvisi.
                */
                'revisions' => app(DocumentRevisionService::class)->riwayat($dokumen),
                'revision_open' => ($terbuka = $dokumen->openRevision())
                    ? app(DocumentRevisionService::class)->sajikan($terbuka)
                    : null,

                /*
                | Saldo sekarang ikut dikirim, berdampingan dengan saldo saat
                | diajukan. Kalau keduanya berbeda, berarti ada pencairan di
                | antaranya -- dan uang yang dikirim nanti tidak akan
                | mengembalikan saldo tepat ke plafon. Itu harus terlihat
                | penyetujunya, bukan ditemukan belakangan.
                */
                'balance_now' => $dokumen->ceiling
                    ? $this->ledger->balance($dokumen->ceiling->id)
                    : null,

                'approvals' => $dokumen->approvals
                    ->sortBy([['step_order', 'asc'], ['id', 'asc']])
                    ->map(fn ($a) => [
                        'step_order' => (int) $a->step_order,
                        'label' => $a->label,
                        'approver_type' => $a->approver_type,
                        'approver_name' => $a->approver_name_snapshot,
                        'approval_mode' => $a->approval_mode,
                        'status' => $a->status,
                        'approved_at' => $a->approved_at,
                        'rejected_at' => $a->rejected_at,
                        'notes' => $a->notes,
                    ])->values(),
            ],
        ], 200);
    }

    /**
     * Keadaan kas kecil sebuah cabang, untuk formulir pengajuan.
     *
     * Dipakai layar untuk memperlihatkan nominal yang akan diajukan SEBELUM
     * tombolnya ditekan -- angka yang muncul tiba-tiba sesudah menyimpan
     * adalah angka yang tidak pernah disetujui siapa pun dengan sadar.
     */
    public function ceilingState(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.create')) {
            return response()->json(['success' => false, 'message' => 'Tidak memiliki akses.'], 403);
        }

        $validated = $request->validate([
            'branch' => ['required', 'integer', 'min:1'],
            'exclude' => ['nullable', 'string'],
        ]);

        $branchId = (int) $validated['branch'];

        if (!$this->kelayakan->isHolderFor($user, $branchId)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda bukan pemegang kas kecil cabang tersebut.',
            ], 403);
        }

        $plafon = $this->kelayakan->ceilingForBranch($branchId);

        if (!$plafon) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang tersebut belum punya plafon petty cash yang aktif.',
            ], 422);
        }

        $saldo = $this->ledger->balance($plafon->id);

        /*
        | Dokumen yang SEDANG DIUBAH tidak dihitung sebagai "top up berjalan".
        |
        | Tanpa penyaring ini, membuka layar ubah pada sebuah draft membuat
        | peringatan "masih ada pengajuan top up yang berjalan untuk cabang
        | ini" menunjuk dokumen itu sendiri -- yang membacanya diminta
        | membatalkan dulu apa yang justru sedang ia kerjakan.
        |
        | Yang dikirim layar adalah public_id, bukan id. Gagal dibuka berarti
        | penandanya bukan milik sistem ini, dan diperlakukan sebagai tidak
        | ada pengecualian -- bukan sebagai galat, karena pengecualian yang
        | tidak terbaca hanya membuat peringatannya tampil, tidak hilang.
        */
        $kecuali = null;

        if (($validated['exclude'] ?? null) !== null) {
            try {
                $kecuali = (int) Crypt::decryptString($validated['exclude']);
            } catch (DecryptException) {
                $kecuali = null;
            }
        }

        $berjalan = PettyCashTopup::query()
            ->where('petty_cash_ceiling_id', $plafon->id)
            ->whereIn('status', PettyCashTopup::statusBerjalan())
            ->when($kecuali !== null, fn ($q) => $q->whereKeyNot($kecuali))
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'ceiling_amount' => (float) $plafon->ceiling_amount,
                'balance' => $saldo,
                'amount' => $this->pettyCash->hitungNominalTopup($plafon),
                'warning_percentage' => (int) $plafon->warning_percentage,
                'warning_threshold' => $plafon->warningThreshold(),
                'below_warning' => $saldo < $plafon->warningThreshold(),

                /*
                | Satu top up berjalan per plafon. Diberitahukan di sini supaya
                | layar bisa menjelaskannya lebih dulu, alih-alih membiarkan
                | penyimpanan ditolak database dengan pesan yang tidak bisa
                | dibaca siapa pun.
                */
                'running_topup' => $berjalan ? [
                    'public_id' => $berjalan->encrypted_id,
                    'topup_number' => $berjalan->topup_number,
                    'status' => $berjalan->status,
                ] : null,
            ],
        ], 200);
    }

    /*
    |--------------------------------------------------------------------------
    | Petty cash yang menjadi dasar sebuah top up
    |--------------------------------------------------------------------------
    | Top up bukan angka yang muncul begitu saja dari selisih plafon dan saldo.
    | Ia adalah penggantian atas uang yang BENAR-BENAR SUDAH KELUAR dari laci:
    | formulir-formulir petty cash yang uangnya sudah diambil pemohonnya.
    |
    | Karena itu yang ditanyakan layar adalah rentang tanggal, dan yang dijawab
    | di sini adalah daftar dokumennya beserta jumlahnya. Angka top up-nya
    | adalah jumlah itu -- bukan taksiran, dan setiap rupiahnya bisa ditunjuk
    | dokumennya.
    |
    | RENTANGNYA DIUKUR DARI received_at, BUKAN date.
    |
    | date adalah tanggal dokumen dibuat; received_at adalah saat uangnya
    | benar-benar berpindah tangan. Yang mengosongkan laci adalah yang kedua.
    | Formulir bertanggal akhir Oktober yang baru diambil uangnya awal Desember
    | mengurangi kas bulan Desember, dan di situlah ia harus muncul.
    |--------------------------------------------------------------------------
    */
    public function eligiblePettyCash(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.create')) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak memiliki akses.',
                'data' => [],
            ], 403);
        }

        $validated = $request->validate([
            'branch' => ['required', 'integer', 'min:1'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        $branchId = (int) $validated['branch'];

        if (!$this->kelayakan->isHolderFor($user, $branchId)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda bukan pemegang kas kecil cabang tersebut.',
                'data' => [],
            ], 403);
        }

        $plafon = $this->kelayakan->ceilingForBranch($branchId);

        if (!$plafon) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang tersebut belum punya plafon petty cash yang aktif.',
                'data' => [],
            ], 422);
        }

        /*
        | Seharian penuh, kedua ujungnya.
        |
        | received_at bertipe timestamp sedangkan yang dikirim layar tanggal
        | saja. Membandingkannya apa adanya membuat seluruh dokumen yang
        | diterima pada hari TERAKHIR rentang jatuh di luar -- jam berapa pun
        | lebih besar daripada tengah malam hari itu.
        */
        $dari = Carbon::parse($validated['from'])->startOfDay();
        $sampai = Carbon::parse($validated['to'])->endOfDay();

        $baris = $this->dokumenDasar($branchId, $dari, $sampai);

        return response()->json([
            'success' => true,
            'message' => null,
            'data' => $baris->all(),
            'meta' => [
                'branch' => $branchId,
                'from' => $dari->toDateString(),
                'to' => $sampai->toDateString(),
                'count' => $baris->count(),

                /* Inilah angka yang akan diajukan. */
                'total_amount' => (float) $baris->sum('total_amount'),

                'ceiling_amount' => (float) $plafon->ceiling_amount,
                'balance' => $this->ledger->balance($plafon->id),
            ],
        ], 200);
    }

    /**
     * Petty cash yang uangnya DITERIMA di dalam sebuah rentang.
     *
     * Dipakai dua tempat: formulir, yang memanggilnya lewat
     * eligible-petty-cash sebelum dokumennya ada, dan modal detail, yang
     * menyusunnya ulang dari rentang yang tersimpan di dokumen.
     *
     * Satu badan untuk keduanya, dan itu bukan sekadar hemat baris: dua
     * kueri yang menjawab pertanyaan yang sama akan berpisah jalan pada
     * suntingan berikutnya, dan yang membacanya nanti akan melihat formulir
     * menyebut lima dokumen sementara detailnya menyebut empat -- tanpa satu
     * pun galat yang memberi tahu mana yang benar.
     */
    private function dokumenDasar(int $branchId, Carbon $dari, Carbon $sampai): Collection
    {
        return PettyCash::query()
            ->withCount('claims')
            ->whereNull('deleted_at')
            ->where('branch', (string) $branchId)
            ->where('status', PettyCash::STATUS_RECEIVED)
            ->whereNotNull('received_at')
            ->whereBetween('received_at', [$dari, $sampai])
            ->with([
                'departmentData:id,nama,kode',
                'claimRequester:id,name',
                'creator:id,name',
                'receiver:id,name',
            ])
            ->orderBy('received_at')
            ->orderBy('id')
            ->get()
            ->map(fn (PettyCash $pc): array => [
                'id' => $pc->id,
                'public_id' => $pc->encrypted_id,
                'petty_cash_number' => $pc->petty_cash_number,

                /* Tanggal dokumennya, dipakai layar sebagai keterangan. */
                'date' => optional($pc->date)->toDateString(),

                /* Yang menentukan masuk tidaknya ia ke dalam rentang. */
                'received_at' => optional($pc->received_at)->toDateTimeString(),

                'department' => $pc->departmentData?->kode ?? '-',
                'department_name' => $pc->departmentData?->nama ?? '-',
                'department_id' => $pc->department_id,

                /*
                | Pemohon claim-nya, bukan pembuat dokumennya. Pada formulir
                | yang diwakilkan keduanya memang berbeda orang -- dan yang
                | uangnya diganti adalah yang pertama.
                */
                'requester' => $pc->claimRequester?->name ?? $pc->creator?->name ?? '-',

                /* Siapa yang menyatakan uangnya sudah ia terima. */
                'received_by_name' => $pc->receiver?->name ?? '-',

                'total_amount' => (float) $pc->total_amount,
                'claim_count' => (int) ($pc->claims_count ?? 0),
            ])
            ->values();
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.create')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengajukan Top Up Petty Cash.',
            ], 403);
        }

        $validated = $request->validate([
            'branch' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date'],
            'subject' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],

            /*
            | Rentang dasarnya. Keduanya nullable supaya dokumen lama yang
            | tidak pernah merekamnya tetap bisa disimpan ulang, tetapi
            | SALING MENUNTUT: menyimpan "dari" tanpa "sampai" menghasilkan
            | rentang yang tidak bisa dibaca siapa pun, dan layar memang
            | selalu mengirim keduanya sekaligus.
            */
            'basis_from' => ['nullable', 'date', 'required_with:basis_to'],
            'basis_to' => ['nullable', 'date', 'required_with:basis_from', 'after_or_equal:basis_from'],
        ]);

        $branchId = (int) $validated['branch'];

        if (!$this->kelayakan->isHolderFor($user, $branchId)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda bukan pemegang kas kecil cabang tersebut.',
            ], 403);
        }

        DB::beginTransaction();

        try {
            $plafon = $this->kelayakan->ceilingForBranch($branchId);

            if (!$plafon) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Cabang tersebut belum punya plafon petty cash yang aktif.',
                ], 422);
            }

            /*
            | Plafon dikunci sebelum saldonya dibaca. Tanpa ini, sebuah
            | pencairan yang terjadi pada detik yang sama membuat nominal top
            | up dihitung dari saldo yang sudah kedaluwarsa.
            */
            DB::table('petty_cash_ceilings')->where('id', $plafon->id)->lockForUpdate()->value('id');

            $saldo = $this->ledger->balance($plafon->id);
            $nominal = $this->pettyCash->hitungNominalTopup($plafon);

            if ($nominal === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Saldo kas kecil sudah penuh. Tidak ada yang perlu diisi.',
                ], 422);
            }

            $dokumen = PettyCashTopup::create([
                'topup_number' => app(PettyCashNumberService::class)
                    ->generateDraftNumber(PettyCashTopup::class),
                'date' => $validated['date'],
                'basis_from' => $validated['basis_from'] ?? null,
                'basis_to' => $validated['basis_to'] ?? null,
                'subject' => $this->bersihkan($validated['subject'] ?? null)
                    ?: 'Pengisian kembali kas kecil',
                'branch' => (string) $branchId,
                'department_id' => $plafon->department_id,
                'petty_cash_ceiling_id' => $plafon->id,
                'ceiling_amount' => (float) $plafon->ceiling_amount,
                'balance_before' => $saldo,
                'amount' => $nominal,
                'notes' => $this->bersihkan($validated['notes'] ?? null),
                'status' => PettyCashTopup::STATUS_DRAFT,
                'created_by' => $user->id,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan top up berhasil dibuat.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'topup_number' => $dokumen->topup_number,
                    'amount' => (float) $dokumen->amount,
                ],
            ], 201);
        } catch (\Illuminate\Database\QueryException $e) {
            DB::rollBack();

            /*
            | Indeks "satu top up berjalan per plafon" yang menahan. Dijawab
            | dengan keterangan, bukan galat database -- yang menekan tombol
            | tidak perlu tahu nama indeksnya.
            */
            if (str_contains($e->getMessage(), 'petty_cash_topups_running_unique')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Masih ada pengajuan top up yang berjalan untuk cabang ini. '
                        . 'Selesaikan atau batalkan dulu yang itu.',
                ], 422);
            }

            return $this->gagal('store', $e);
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('store', $e);
        }
    }

    public function update(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.update')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengubah Top Up Petty Cash.',
            ], 403);
        }

        $validated = $request->validate([
            'date' => ['required', 'date'],
            'subject' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],

            /*
            | Rentang dasarnya. Keduanya nullable supaya dokumen lama yang
            | tidak pernah merekamnya tetap bisa disimpan ulang, tetapi
            | SALING MENUNTUT: menyimpan "dari" tanpa "sampai" menghasilkan
            | rentang yang tidak bisa dibaca siapa pun, dan layar memang
            | selalu mengirim keduanya sekaligus.
            */
            'basis_from' => ['nullable', 'date', 'required_with:basis_to'],
            'basis_to' => ['nullable', 'date', 'required_with:basis_from', 'after_or_equal:basis_from'],
        ]);

        DB::beginTransaction();

        try {
            $dokumen = PettyCashTopup::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash_topup.update')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            /*
            | Draft DAN dokumen yang sedang direvisi sama-sama bisa diubah.
            |
            | Tanpa yang kedua, pengembalian untuk revisi tidak berarti apa
            | pun: pemohon menerima dokumennya kembali beserta alasannya,
            | lalu tidak punya satu pun cara memperbaikinya.
            */
            $statusSaatIni = strtoupper((string) $dokumen->status);
            $sedangDirevisi = $statusSaatIni === PettyCashTopup::STATUS_NEED_REVISION;

            if (!in_array($statusSaatIni, [
                PettyCashTopup::STATUS_DRAFT,
                PettyCashTopup::STATUS_NEED_REVISION,
            ], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Hanya pengajuan berstatus draft atau yang sedang direvisi yang dapat diubah.',
                ], 422);
            }

            /*
            | Nominalnya ikut dihitung ulang, karena saldo bisa bergerak selama
            | dokumen masih draft. Yang tidak dihitung ulang adalah nominal
            | dokumen yang sudah DIAJUKAN -- lihat keterangan di migrasinya.
            */
            $plafon = $dokumen->ceiling;
            $saldo = $this->ledger->balance($plafon->id);

            $dokumen->update([
                'date' => $validated['date'],

                /*
                | Rentangnya ikut diperbarui. Tanpa ini, dokumen yang
                | dikembalikan untuk revisi karena periodenya salah tidak
                | punya satu pun cara dibetulkan.
                */
                'basis_from' => $validated['basis_from'] ?? null,
                'basis_to' => $validated['basis_to'] ?? null,

                'subject' => $this->bersihkan($validated['subject'] ?? null) ?: $dokumen->subject,
                'notes' => $this->bersihkan($validated['notes'] ?? null),
                'ceiling_amount' => (float) $plafon->ceiling_amount,
                'balance_before' => $saldo,
                'amount' => $this->pettyCash->hitungNominalTopup($plafon) ?? 0,
                'updated_by' => $user->id,
            ]);

            /*
            | Penanda "pemohon sudah mulai mengerjakan revisinya".
            |
            | Hanya tertulis sekali, pada penyimpanan pertama -- itu urusan
            | DocumentRevisionService::tandaiDirevisi. Approver yang menunggu
            | dikabari sekali, bukan setiap kali tombol Simpan ditekan.
            */
            $revisiBerjalan = null;

            if ($sedangDirevisi && app(DocumentRevisionService::class)->tandaiDirevisi($dokumen)) {
                $revisiBerjalan = $dokumen->openRevision();
            }

            DB::commit();

            $dokumen->refresh();

            /*
            | Kabarnya dikirim SESUDAH commit: notifikasi yang gagal tidak
            | boleh menggagalkan penyimpanan yang sudah sah.
            */
            if ($revisiBerjalan) {
                try {
                    app(RevisionNotifier::class)->sedangDirevisi($dokumen, $revisiBerjalan);
                } catch (Throwable $notifyError) {
                    Log::error('[Top Up Petty Cash] Notifikasi revisi dikerjakan gagal', [
                        'petty_cash_topup_id' => $dokumen->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan top up berhasil diperbarui.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'amount' => (float) $dokumen->amount,
                ],
            ], 200);
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('update', $e);
        }
    }

    public function destroy(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.delete')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk menghapus Top Up Petty Cash.',
            ], 403);
        }

        DB::beginTransaction();

        try {
            $dokumen = PettyCashTopup::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash_topup.delete')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            if (strtoupper((string) $dokumen->status) !== PettyCashTopup::STATUS_DRAFT) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Hanya pengajuan berstatus draft yang dapat dihapus.',
                ], 422);
            }

            $dokumen->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan top up berhasil dihapus.',
            ], 200);
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('destroy', $e);
        }
    }

    public function submit(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.submit')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengajukan Top Up Petty Cash.',
            ], 403);
        }

        DB::beginTransaction();

        try {
            $dokumen = PettyCashTopup::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash_topup.submit')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            /*
            | Draft, dan dokumen revisian yang sudah diperbaiki.
            |
            | Keduanya berangkat dari tahap pertama: rantai approval putaran
            | lama sudah diarsipkan dan dibongkar saat dikembalikan, jadi
            | yang dibuat di bawah memang rantai yang benar-benar baru.
            */
            $statusSaatIni = strtoupper((string) $dokumen->status);
            $pengajuanUlang = $statusSaatIni === PettyCashTopup::STATUS_NEED_REVISION;

            if (!in_array($statusSaatIni, [
                PettyCashTopup::STATUS_DRAFT,
                PettyCashTopup::STATUS_NEED_REVISION,
            ], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Hanya pengajuan berstatus draft atau yang sedang direvisi yang dapat diajukan.',
                ], 422);
            }

            /*
            | Angkanya dibekukan DI SINI, pada keadaan saldo saat diajukan --
            | dan tidak dihitung ulang lagi sesudahnya, termasuk saat
            | disetujui. Alasannya dan akibatnya ditulis panjang di kepala
            | migrasi 2026_11_04_100200.
            */
            $plafon = $dokumen->ceiling;

            DB::table('petty_cash_ceilings')->where('id', $plafon->id)->lockForUpdate()->value('id');

            $saldo = $this->ledger->balance($plafon->id);
            $nominal = $this->pettyCash->hitungNominalTopup($plafon);

            if ($nominal === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Saldo kas kecil sudah penuh. Pengajuan ini tidak perlu dilanjutkan.',
                ], 422);
            }

            $dokumen->update([
                'ceiling_amount' => (float) $plafon->ceiling_amount,
                'balance_before' => $saldo,
                'amount' => $nominal,
                'status' => PettyCashTopup::STATUS_IN_PROGRESS,
                'submitted_by' => $user->id,
                'submitted_at' => now(),
                'requester_signed_by' => $user->id,
                'requester_signature_path' => $user->signature_path,
                'requester_signed_at' => $user->signature_path ? now() : null,
            ]);

            if (str_starts_with((string) $dokumen->topup_number, 'DRAFT/')) {
                $dokumen->topup_number = app(PettyCashNumberService::class)
                    ->generateFinalNumber($dokumen);
                $dokumen->save();
            }

            app(PettyCashApprovalGeneratorService::class)->generate($dokumen);

            /*
            | Putaran revisinya ditutup DI DALAM transaksi yang sama.
            |
            | Di situlah potret sesudah diambil dan daftar perubahannya
            | dihitung sekali untuk selamanya. Menutupnya sesudah commit
            | berarti ada jeda ketika dokumennya sudah IN PROGRESS tetapi
            | revisinya masih terbaca terbuka -- dan layar yang membaca pada
            | jeda itu akan menawarkan tombol yang salah.
            */
            $revisiDitutup = $pengajuanUlang
                ? app(DocumentRevisionService::class)->tutup($dokumen, $user)
                : null;

            DB::commit();

            $dokumen->refresh();

            /*
            | Dokumen revisian dikabarkan dengan kalimatnya sendiri.
            |
            | Approver yang menerimanya harus tahu bahwa yang ada di mejanya
            | pernah dikembalikan dan sudah berubah -- kalau tidak, ia akan
            | menyetujuinya sebagai dokumen baru, dan perubahan yang justru
            | jadi sebab pengembaliannya lewat tanpa dilihat siapa pun.
            */
            if ($revisiDitutup) {
                try {
                    app(RevisionNotifier::class)->diajukanUlang(
                        $dokumen,
                        $revisiDitutup,
                        fn ($approval) => app(PettyCashNotificationService::class)
                            ->resolveApproverUsers($approval),
                    );
                } catch (Throwable $notifyError) {
                    Log::error('[Top Up Petty Cash] Notifikasi pengajuan ulang gagal', [
                        'petty_cash_topup_id' => $dokumen->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            } else {
                app(PettyCashNotificationService::class)->notifyApprovalRequest($dokumen);
            }

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan top up berhasil diajukan.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'topup_number' => $dokumen->topup_number,
                    'amount' => (float) $dokumen->amount,
                    'status' => $dokumen->status,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('submit', $e);
        }
    }

    public function approve(string $publicId, Request $request): JsonResponse
    {
        return $this->putuskan($publicId, $request, setuju: true);
    }

    public function reject(string $publicId, Request $request): JsonResponse
    {
        return $this->putuskan($publicId, $request, setuju: false);
    }

    private function putuskan(string $publicId, Request $request, bool $setuju): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Tidak terautentikasi.'], 401);
        }

        $validated = $request->validate([
            'notes' => $setuju
                ? ['nullable', 'string', 'max:2000']
                : ['required', 'string', 'min:3', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $dokumen = PettyCashTopup::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (strtoupper((string) $dokumen->status) !== PettyCashTopup::STATUS_IN_PROGRESS) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Pengajuan ini sudah tidak dalam proses approval.',
                ], 422);
            }

            if (!$setuju) {
                $this->mesin->rejectCurrentStep($dokumen, $user, $validated['notes']);

                DB::commit();

                app(PettyCashNotificationService::class)
                    ->notifyRejected($dokumen->fresh(), $user, $validated['notes']);

                return response()->json([
                    'success' => true,
                    'message' => 'Pengajuan top up ditolak.',
                    'data' => ['public_id' => $dokumen->encrypted_id, 'status' => $dokumen->fresh()->status],
                ], 200);
            }

            $hasil = $this->mesin->approveCurrentStep($dokumen, $user, $validated['notes'] ?? null);

            $saldoSesudah = null;

            /*
            | Disetujui penuh berarti uangnya dilepas. Saldo bertambah di sini,
            | dalam transaksi yang sama dengan persetujuannya -- tidak ada
            | keadaan di mana dokumen tercatat disetujui tetapi saldonya tidak
            | bertambah.
            */
            if ($hasil['is_final_approved'] ?? false) {
                $saldoSesudah = $this->pettyCash->applyApprovedTopup($dokumen->fresh(), $user);
            }

            DB::commit();

            $dokumen->refresh();

            $notif = app(PettyCashNotificationService::class);
            $masihAdaTahap = (bool) ($hasil['has_pending_approval'] ?? false);

            $notif->notifyApprovalStep($dokumen, $user, $masihAdaTahap);

            if ($masihAdaTahap) {
                $notif->notifyApprovalRequest($dokumen);
            }

            return response()->json([
                'success' => true,
                'message' => $saldoSesudah !== null
                    ? 'Top up disetujui. Saldo kas kecil sudah bertambah.'
                    : 'Pengajuan top up berhasil disetujui.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'status' => $dokumen->status,
                    'balance_after' => $saldoSesudah,
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal($setuju ? 'approve' : 'reject', $e);
        }
    }

    public function cancel(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash_topup.cancel')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk membatalkan Top Up Petty Cash.',
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $dokumen = PettyCashTopup::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash_topup.cancel')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            /*
            | Yang sudah disetujui penuh tidak bisa dibatalkan: saldonya sudah
            | bertambah dan uangnya sudah dikirim. Yang tersedia untuk keadaan
            | itu adalah penyesuaian saldo yang tercatat alasannya.
            */
            if (strtoupper((string) $dokumen->status) === PettyCashTopup::STATUS_APPROVED) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Top up yang sudah disetujui penuh tidak dapat dibatalkan. '
                        . 'Saldonya sudah bertambah; yang tersedia adalah penyesuaian saldo kas kecil.',
                ], 422);
            }

            /*
            |------------------------------------------------------------------
            | HANYA dokumen yang dikembalikan untuk direvisi
            |------------------------------------------------------------------
            | Dua status sengaja TIDAK di sini, dan keduanya punya pintu
            | keluarnya masing-masing.
            |
            | DRAFT -- pakai HAPUS. Draft belum pernah diajukan ke siapa pun
            | dan nomornya pun belum resmi, jadi tidak ada apa pun yang perlu
            | disisakan sebagai jejak. Membatalkannya hanya akan meninggalkan
            | baris berstatus "Dibatalkan" yang tidak pernah berarti apa-apa
            | bagi siapa pun, dan menyodorkan dua tombol untuk satu maksud
            | yang sama.
            |
            | IN PROGRESS -- pakai TOLAK, dan itu milik approver. Dokumen yang
            | sedang berjalan ada di mejanya, bukan di meja pemohon.
            | Menariknya dari bawah approver yang sedang membacanya membuat
            | keputusan yang sudah diketik hilang tanpa jejak.
            |
            | Yang sudah dikembalikan untuk revisi justru kembali ke tangan
            | pemohon, dan di situlah membatalkan menjadi miliknya lagi --
            | pemohon yang menyadari pengajuannya memang tidak perlu
            | dilanjutkan tidak harus memperbaikinya dulu supaya bisa
            | mengakhirinya. Menghapusnya TIDAK boleh di situ, dan itu diatur
            | di destroy(): nomornya sudah resmi terbit.
            |------------------------------------------------------------------
            */
            if (strtoupper((string) $dokumen->status) !== PettyCashTopup::STATUS_NEED_REVISION) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Pengajuan ini tidak dapat dibatalkan. '
                        . 'Draft cukup dihapus, dan pengajuan yang sedang berjalan '
                        . 'hanya dapat dihentikan approver lewat Tolak.',
                ], 422);
            }

            $dokumen->update([
                'status' => PettyCashTopup::STATUS_CANCELLED,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_notes' => $this->bersihkan($validated['notes']),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan top up berhasil dibatalkan.',
                'data' => ['public_id' => $dokumen->encrypted_id, 'status' => $dokumen->fresh()->status],
            ], 200);
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('cancel', $e);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Kembalikan untuk revisi
    |--------------------------------------------------------------------------
    | Pilihan KETIGA di meja approver, di samping menyetujui dan menolak.
    |
    | Karena itu TANPA IZIN TERSENDIRI: yang menentukan siapa boleh berdiri
    | di meja itu adalah rantai approval, bukan matriks permission. Modul ini
    | memang tidak punya izin "menyetujui" -- membuat izin baru khusus untuk
    | mengembalikan justru akan membuat approver yang sah terdiam menunggu
    | admin memberinya izin atas pekerjaan yang sudah jadi tugasnya. Sama
    | persis dengan Petty Cash dan Other Payment.
    |
    | Yang memastikan ia memang approver AKTIF -- dan bukan pemohonnya
    | sendiri -- adalah getUserCurrentApproval(), jalan yang sama persis
    | dengan tombol Setujui.
    |
    | BEDANYA DENGAN TOLAK. Menolak menutup dokumennya untuk selamanya;
    | mengembalikan menyerahkannya kembali ke pemohon untuk diperbaiki lalu
    | diajukan ulang dari tahap pertama. Rantai approval putaran lama
    | diarsipkan utuh ke approvals_before lalu dibongkar -- tanda tangan
    | tahap satu atas angka yang sudah tidak ada lagi bukan persetujuan atas
    | apa pun.
    |
    | NOMORNYA TIDAK BERUBAH. Ia sudah terbit resmi saat diajukan pertama
    | kali, dan submit() hanya menerbitkan nomor bagi dokumen yang nomornya
    | masih berawalan DRAFT/. Satu dokumen tetap satu nomor, berapa kali pun
    | ia berputar.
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

        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak terautentikasi.',
            ], 401);
        }

        DB::beginTransaction();

        try {
            $dokumen = PettyCashTopup::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (strtoupper((string) $dokumen->status) !== PettyCashTopup::STATUS_IN_PROGRESS) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.only_in_progress'),
                ], 422);
            }

            $approval = $this->mesin->getUserCurrentApproval($dokumen, $user, true);

            if (!$approval) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.not_active_approver'),
                ], 403);
            }

            $hasil = $revisionService->kembalikan(
                document: $dokumen,
                user: $user,
                reason: $validated['reason'],

                /*
                | null = pintu approver. Lihat keterangan izin di atas, dan
                | di DocumentRevisionService::kembalikan().
                */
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

            $dokumen->refresh();

            try {
                app(RevisionNotifier::class)->dikembalikan($dokumen, $hasil['revision']);
            } catch (\Throwable $notifyError) {
                Log::error('[Top Up Petty Cash] Notifikasi pengembalian gagal', [
                    'petty_cash_topup_id' => $dokumen->id,
                    'message' => $notifyError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => __('fund_request_messages.return_for_revision.success'),
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'status' => $dokumen->status,
                    'revision_count' => (int) $dokumen->revision_count,

                    /*
                    | Pilihan ketiga di meja yang sama dengan Setujui dan
                    | Tolak, jadi perlakuannya pun sama: barisnya ikut
                    | dikirim supaya daftar tidak perlu dimuat ulang.
                    */
                    'row' => $this->baris($dokumen->fresh(['branchData', 'departmentData', 'creator', 'finalApprover']), $user),
                ],
            ], 200);
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('returnForRevision', $e);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Dalam
    |--------------------------------------------------------------------------
    */

    private function findVisible(string $publicId, $user): ?PettyCashTopup
    {
        $context = PettyCashVisibility::context($user, 'petty_cash_topup.view');

        $query = PettyCashTopup::query()->whereKey(Crypt::decryptString($publicId));

        PettyCashVisibility::apply($query, $user, $context, self::TABEL, self::TABEL_APPROVAL);

        return $query->first();
    }

    private function bolehBeraksi($user, PettyCashTopup $dokumen, string $permission): bool
    {
        return DocumentActionScope::allows($user, $permission, $dokumen, [
            'branch' => 'branch',
            'department' => 'department_id',
            'owner' => 'created_by',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function baris(PettyCashTopup $row, $user): array
    {
        $status = strtoupper((string) $row->status);

        /*
        | Dicari SEKALI.
        |
        | Dua kunci membacanya -- approve dan return -- dan keduanya berdiri
        | di meja yang sama. Memanggilnya dua kali berarti satu halaman berisi
        | 100 baris menembakkan 200 kueri yang jawabannya persis sama.
        */
        $approverAktif = $status === PettyCashTopup::STATUS_IN_PROGRESS
            && $this->mesin->getUserCurrentApproval($row, $user) !== null;

        return [
            'public_id' => $row->encrypted_id,
            'topup_number' => $row->topup_number,
            'date' => $row->date?->toDateString(),

            /*
            | Rentang dasarnya, ikut di daftar DAN di detail.
            |
            | Keduanya kolom biasa, bukan relasi -- jadi menyebutkannya di
            | sini tidak menambah satu kueri pun pada daftar yang berisi 100
            | baris. Yang butuh relasi -- nama penolak, pembatal, penyaji --
            | sengaja ditaruh di show() saja; lihat keterangannya di sana.
            */
            'basis_from' => $row->basis_from?->toDateString(),
            'basis_to' => $row->basis_to?->toDateString(),

            /*
            | Kapan dokumennya dibuat, bukan kapan diajukan. Pada dokumen
            | yang lama mengendap sebagai draft keduanya berjauhan, dan
            | selama ini yang pertama tidak pernah terlihat di mana pun.
            */
            'created_at' => $row->created_at,

            'subject' => $row->subject,
            'branch' => $row->branchData?->nama_cabang,
            'branch_id' => (int) $row->branch,
            'department' => $row->departmentData?->nama,
            'ceiling_amount' => (float) $row->ceiling_amount,
            'balance_before' => (float) $row->balance_before,
            'amount' => (float) $row->amount,
            'status' => $row->status,
            'revision_count' => (int) ($row->revision_count ?? 0),
            'requester' => $row->creator?->name,
            'submitted_at' => $row->submitted_at,
            'final_approved_at' => $row->final_approved_at,
            'final_approved_by' => $row->finalApprover?->name,

            /*
            |------------------------------------------------------------------
            | Siapa boleh apa, menurut STATUS
            |------------------------------------------------------------------
            | Dibaca apa adanya oleh layar -- tidak ada satu pun syarat yang
            | dihitung ulang di sana. Dua tempat yang menghitung syarat yang
            | sama adalah dua tempat yang bisa menjauh.
            |
            | DRAFT          : ubah, HAPUS, ajukan -- tanpa batalkan
            | IN PROGRESS    : setujui, tolak, kembalikan (approver aktif saja)
            | NEED REVISION  : ubah, ajukan ulang, BATALKAN -- tanpa hapus
            | selain itu     : tidak ada
            |
            | Hapus dan Batalkan tidak pernah muncul bersama, dan itu bukan
            | kebetulan: keduanya sama-sama mengakhiri dokumen, dan yang
            | membedakan hanya apakah NOMORNYA SUDAH RESMI TERBIT.
            |
            | Draft belum: nomornya masih berawalan DRAFT/ dan belum pernah
            | sampai ke meja siapa pun, jadi ia tinggal dihapus. Dokumen
            | revisian sudah: nomornya pernah beredar di notifikasi, di meja
            | approver, di catatan siapa pun yang sempat membacanya -- dan
            | nomor yang pernah beredar tidak boleh hilang tanpa jejak, jadi
            | ia dibatalkan, bukan dihapus.
            */
            'can' => [
                'update' => in_array($status, [
                    PettyCashTopup::STATUS_DRAFT,
                    PettyCashTopup::STATUS_NEED_REVISION,
                ], true)
                    && $user->hasPermission('petty_cash_topup.update')
                    && $this->bolehBeraksi($user, $row, 'petty_cash_topup.update'),

                'delete' => $status === PettyCashTopup::STATUS_DRAFT
                    && $user->hasPermission('petty_cash_topup.delete')
                    && $this->bolehBeraksi($user, $row, 'petty_cash_topup.delete'),

                'submit' => in_array($status, [
                    PettyCashTopup::STATUS_DRAFT,
                    PettyCashTopup::STATUS_NEED_REVISION,
                ], true)
                    && $user->hasPermission('petty_cash_topup.submit')
                    && $this->bolehBeraksi($user, $row, 'petty_cash_topup.submit'),

                'cancel' => $status === PettyCashTopup::STATUS_NEED_REVISION
                    && $user->hasPermission('petty_cash_topup.cancel')
                    && $this->bolehBeraksi($user, $row, 'petty_cash_topup.cancel'),

                'approve' => $approverAktif,

                /*
                | Menolak dan mengembalikan berdiri di MEJA YANG SAMA dengan
                | menyetujui, jadi syarat ketiganya pun sama persis -- lihat
                | keterangan di returnForRevision().
                |
                | Disebutkan tersendiri, bukan dibiarkan menumpang 'approve',
                | supaya setiap tombol punya satu kunci yang menamai dirinya.
                | Yang menumpang akan terlupa pada hari syaratnya berubah:
                | tombolnya hilang tanpa galat apa pun, dan yang kehilangan
                | pilihan adalah approver yang sedang memegang dokumennya.
                */
                'reject' => $approverAktif,

                'return' => $approverAktif,
            ],
        ];
    }

    private function bersihkan(?string $teks): ?string
    {
        $teks = trim((string) $teks);

        if ($teks === '') {
            return null;
        }

        return htmlspecialchars(strip_tags($teks), ENT_QUOTES, 'UTF-8');
    }

    private function tidakDitemukan(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Pengajuan top up tidak ditemukan.',
        ], 404);
    }

    private function gagal(string $aksi, \Throwable $e): JsonResponse
    {
        Log::error('[Petty Cash Topup] ' . $aksi . ' error', [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Proses top up petty cash gagal.',
            'debug' => app()->environment('local') ? $e->getMessage() : null,
        ], 500);
    }
}
