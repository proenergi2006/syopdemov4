<?php

namespace App\Http\Controllers\Api;

use App\Exports\PettyCashTopupExport;
use App\Http\Controllers\Controller;
use App\Models\FundRequestRevision;
use App\Models\JournalVoucher;
use App\Models\PettyCash;
use App\Models\PettyCashCeiling;
use App\Models\PettyCashTopup;
use App\Models\PettyCashTopupAttachment;
use App\Models\PettyCashTopupItem;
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
use App\Support\DocumentChainGuard;
use App\Support\PettyCashVisibility;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/*
|--------------------------------------------------------------------------
| Pengisian kembali kas kecil
|--------------------------------------------------------------------------
| Nominalnya TIDAK diisi pemohon. Ia dihitung saat pengajuan dibuat: plafon
| dikurangi saldo berjalan. Formulirnya hanya menanyakan tanggal dan
| keterangan.
|
| Tidak ada tahap pencairan tersendiri. SEJAK 16 DESEMBER 2026 persetujuan
| penuh pun tidak lagi mengisi saldo: yang mengisinya adalah persetujuan
| terakhir Jurnal Umum atas dokumen ini. Sampai itu terjadi, top up yang
| sudah APPROVED masih memegang jatah satu top up berjalan per plafon.
|--------------------------------------------------------------------------
*/
class PettyCashTopupController extends Controller
{
    private const TABEL = 'petty_cash_topups';
    private const TABEL_APPROVAL = 'petty_cash_topup_approvals';

    /*
    |--------------------------------------------------------------------------
    | Lampiran
    |--------------------------------------------------------------------------
    | Angka dan daftarnya sengaja sama persis dengan Claim dan Petty Cash --
    | tiga modul bersaudara yang buktinya diunggah orang yang sama, dari
    | sumber yang sama, sering pada hari yang sama. Batas yang berbeda-beda
    | antar-modul hanya melatih orang mencoba dulu lalu ditolak.
    |
    | webp SENGAJA tidak ikut meski Goods Receive menerimanya: bukti top up
    | datang dari pindaian dan kamera ponsel, dan satu format tambahan yang
    | tidak pernah dipakai hanya memperlebar yang harus dipercaya.
    */
    private const ATTACHMENT_MIMES = 'jpg,jpeg,png,pdf';

    /* 3 MB, sama dengan yang tertulis di layar. */
    private const ATTACHMENT_MAX_KB = 3000;

    /* Jalur di disk 'public'. Satu folder per modul, bukan per dokumen. */
    private const ATTACHMENT_PATH = 'petty-cash-topup/attachments';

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

        $query = PettyCashTopup::query()
            ->with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,nama,kode',
                'creator:id,name,username',
                'finalApprover:id,name',

                /*
                | Satu kueri tambahan untuk seluruh halaman, bukan satu per
                | baris. Dibutuhkan dua kunci di baris(): penanda "sudah jadi
                | Jurnal Umum" dan syarat tombol Batalkan.
                */
                'jurnalUmumHidup',
            ])

            /*
            | Jumlah lampirannya saja. withCount menghitungnya lewat subquery
            | di kueri yang sama -- berbeda dari with('attachments'), yang
            | akan mengangkut seluruh nama berkas demi satu angka.
            */
            ->withCount('attachments');

        PettyCashVisibility::apply($query, $user, $context, self::TABEL, self::TABEL_APPROVAL);

        $this->terapkanPenyaringDaftar($query, $validated);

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

    /*
    |--------------------------------------------------------------------------
    | Penyaring daftar
    |--------------------------------------------------------------------------
    | Diangkat dari index() supaya export memakai penyaring yang SAMA, bukan
    | salinannya. Dua salinan akan berpisah jalan pada suntingan berikutnya,
    | dan selisihnya muncul sebagai berkas yang isinya tidak sama dengan yang
    | terlihat di layar -- tanpa galat apa pun yang menunjukkannya.
    |
    | Tanpa parameter "menunggu approval saya": modul ini memang belum punya
    | saringannya di layar maupun di daftar.
    |--------------------------------------------------------------------------
    */
    private function terapkanPenyaringDaftar($query, array $validated): void
    {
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
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    | Mengikuti pola FPU, Claim, Other Payment, Jurnal Umum, dan Petty Cash:
    | satu rute GET yang mengirim berkas xlsx, isinya tepat baris yang sedang
    | terlihat di layar.
    |
    | Izin export berdiri sendiri (petty_cash_topup.export) dan TIDAK memakai
    | cakupan. Yang menentukan ISI berkas adalah PettyCashVisibility yang sama
    | persis dengan daftar; izin ini hanya menjawab "boleh menarik data keluar
    | atau tidak", bukan "boleh melihat data siapa".
    |--------------------------------------------------------------------------
    */
    public function exportExcel(Request $request)
    {
        try {
            $user = $request->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_topup_messages.export.forbidden_view'),
                ], 401);
            }

            /*
            | Bahasa judul kolomnya mengikuti layar yang memintanya. Di sini
            | setLocale() memang dipakai -- berbeda dengan cetakan PDF yang
            | memakai trans($kunci, [], $bahasa) -- karena judul kolom dibentuk
            | kelas export yang dipanggil Maatwebsite jauh di luar jangkauan
            | controller.
            */
            $bahasa = strtolower(trim((string) $request->query('lang', 'id')));

            if (! in_array($bahasa, ['id', 'en'], true)) {
                $bahasa = 'id';
            }

            app()->setLocale($bahasa);

            /*
            | DUA GERBANG, dan keduanya wajib. Izin view lebih dulu, syarat
            | yang sama persis dengan index() -- tanpa ia, akun yang memegang
            | izin export tetapi tidak memegang izin view tetap menerima
            | berkasnya lewat kelonggaran penyetuju di PettyCashVisibility.
            */
            if (! $user->hasPermission('petty_cash_topup.view')) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_topup_messages.export.forbidden_view'),
                ], 403);
            }

            if (! $user->hasPermission('petty_cash_topup.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_topup_messages.export.forbidden'),
                ], 403);
            }

            /*
            | Aturannya SAMA PERSIS dengan daftar, tanpa per_page dan page:
            | export tidak berhalaman.
            */
            $validated = $request->validate([
                'search' => ['nullable', 'string', 'max:100'],
                'status' => ['nullable', 'string', 'max:30'],
                'branch' => ['nullable', 'integer'],
                'department' => ['nullable', 'integer'],
                'date_from' => ['nullable', 'date'],
                'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
                'lang' => ['nullable', 'string', 'max:5'],
            ]);

            $context = PettyCashVisibility::context($user, 'petty_cash_topup.view');

            $query = PettyCashTopup::query()->with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'creator:id,name',

                /*
                | items(), bukan itemsAktif(): top up yang ditolak atau
                | dibatalkan sudah melepaskan seluruh dokumen dasarnya, dan
                | justru dokumen itu yang paling sering ditanyakan di laporan.
                */
                'items.pettyCash:id,petty_cash_number',

                /*
                | Dokumen yang menariknya ke pembukuan. Satu kueri untuk
                | seluruh baris, bukan satu per baris.
                */
                'jurnalUmumHidup',
            ]);

            PettyCashVisibility::apply($query, $user, $context, self::TABEL, self::TABEL_APPROVAL);

            $this->terapkanPenyaringDaftar($query, $validated);

            $data = $query
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get();

            $namaBerkas = __('petty_cash_topup_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new PettyCashTopupExport($data),
                $namaBerkas,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[PETTY CASH TOPUP] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('petty_cash_topup_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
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
            'attachments.uploader:id,name',
            'jurnalUmumHidup',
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
                | SALINAN BEKU, sejak 17 Desember 2026. Dokumen petty cash yang
                | ditanggung top up ini direkam di petty_cash_topup_items pada
                | saat ia disimpan, jadi yang dibaca di sini daftar yang
                | benar-benar ia pegang -- bukan hasil hitung ulang yang bisa
                | berubah isinya setiap kali modal detail dibuka.
                |
                | Jatuh kembali ke perhitungan dari rentang hanya untuk dokumen
                | yang terbit SEBELUM tabel itu ada dan tidak ikut terisi
                | mundur: yang sudah ditolak atau dibatalkan. Untuk dokumen
                | seperti itu peringatan lamanya masih berlaku -- daftarnya
                | keterangan, bukan rincian.
                |
                | Rentang yang tidak pernah direkam menghasilkan null, bukan
                | daftar kosong: keduanya berbeda arti, dan layar
                | membedakannya.
                */
                'basis_documents' => $this->dokumenTersimpan($dokumen)
                    ?? (($dokumen->basis_from && $dokumen->basis_to)
                        ? $this->dokumenDasar(
                            (int) $dokumen->branch,
                            Carbon::parse($dokumen->basis_from)->startOfDay(),
                            Carbon::parse($dokumen->basis_to)->endOfDay(),
                            $dokumen->id,
                        )->all()
                        : null),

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

                /*
                |--------------------------------------------------------------
                | Lampiran
                |--------------------------------------------------------------
                | Hanya di sini, tidak di baris(): daftar berisi 100 baris
                | tidak perlu memuat nama berkasnya, dan yang dibutuhkannya --
                | ADA atau TIDAK ADA bukti -- sudah dijawab attachment_count.
                |
                | url disusun model, bukan di sini. Dua tempat yang menyusun
                | alamat yang sama akan berpisah jalan pada hari disk-nya
                | berganti.
                */
                'attachments' => $dokumen->attachments->map(fn (PettyCashTopupAttachment $berkas) => [
                    'id' => $berkas->id,
                    'filename' => $berkas->filename,
                    'original_filename' => $berkas->original_filename,
                    'mime_type' => $berkas->mime_type,
                    'file_size' => (int) $berkas->file_size,
                    'url' => $berkas->url,
                    'uploaded_by_name' => $berkas->uploader?->name,
                    'uploaded_at' => $berkas->created_at,
                ])->values(),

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
            ->berjalan()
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

            /*
            | Dokumen yang sedang DISUNTING, kalau ada.
            |
            | Petty cash yang sudah dipegangnya tidak boleh disembunyikan
            | dari pemiliknya sendiri -- tanpa pengecualian ini, membuka
            | halaman Ubah menghasilkan daftar kosong.
            */
            'exclude' => ['nullable', 'string'],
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

        /*
        | Pengecualian yang tidak terbaca diperlakukan sebagai tidak ada --
        | bukan galat. Pola yang sama dengan ceilingState().
        */
        $kecuali = null;

        if (($validated['exclude'] ?? null) !== null) {
            try {
                $kecuali = (int) Crypt::decryptString($validated['exclude']);
            } catch (DecryptException) {
                $kecuali = null;
            }
        }

        $baris = $this->dokumenDasar($branchId, $dari, $sampai, $kecuali);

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
    private function dokumenDasar(
        int $branchId,
        Carbon $dari,
        Carbon $sampai,
        ?int $kecualiTopupId = null,
    ): Collection {
        return PettyCash::query()
            ->withCount('claims')
            ->whereNull('deleted_at')
            ->where('branch', (string) $branchId)
            ->where('status', PettyCash::STATUS_RECEIVED)
            ->whereNotNull('received_at')
            ->whereBetween('received_at', [$dari, $sampai])

            /*
            | Yang sudah dipegang top up lain tidak ditawarkan lagi.
            |
            | Syaratnya released_at, bukan status top up-nya: status berubah
            | di banyak tempat, sementara nisan itu ditulis di satu tempat
            | saja -- dan ia pula yang dibaca indeks parsial
            | petty_cash_topup_items_document_active_unique. Dua pemeriksaan
            | yang menjawab pertanyaan sama tetapi berbeda bentuk akan
            | berpisah jalan, dan yang kalah adalah yang di PHP.
            |
            | $kecualiTopupId dipakai halaman Ubah: dokumen yang sedang
            | disunting tidak boleh menyembunyikan petty cash-nya sendiri,
            | atau daftarnya mendadak kosong begitu formulirnya dibuka.
            */
            ->whereNotExists(function ($q) use ($kecualiTopupId) {
                $q->selectRaw('1')
                    ->from('petty_cash_topup_items as pcti')
                    ->whereColumn('pcti.petty_cash_id', 'petty_cashes.id')
                    ->whereNull('pcti.released_at');

                if ($kecualiTopupId !== null) {
                    $q->where('pcti.petty_cash_topup_id', '!=', $kecualiTopupId);
                }
            })
            ->with([
                'departmentData:id,nama,kode',
                'claimRequester:id,name',
                'creator:id,name',
                'receiver:id,name',
            ])
            ->orderBy('received_at')
            ->orderBy('id')
            ->get()
            ->map(fn (PettyCash $pc): array => $this->barisPettyCash($pc))
            ->values();
    }

    /**
     * Satu dokumen petty cash dalam bentuk yang dibaca layar.
     *
     * Dipisah karena dipanggil dua jalur yang berbeda asalnya: formulir,
     * yang menghitungnya dari rentang, dan modal detail, yang membacanya
     * dari petty_cash_topup_items. Kedua jalur WAJIB menghasilkan bentuk
     * yang sama -- layar menggambar keduanya dengan satu komponen.
     */
    private function barisPettyCash(PettyCash $pc): array
    {
        return [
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
            | Pemohon claim-nya, bukan pembuat dokumennya. Pada formulir yang
            | diwakilkan keduanya memang berbeda orang -- dan yang uangnya
            | diganti adalah yang pertama.
            */
            'requester' => $pc->claimRequester?->name ?? $pc->creator?->name ?? '-',

            /* Siapa yang menyatakan uangnya sudah ia terima. */
            'received_by_name' => $pc->receiver?->name ?? '-',

            'total_amount' => (float) $pc->total_amount,
            'claim_count' => (int) ($pc->claims_count ?? 0),
        ];
    }

    /**
     * Dokumen petty cash yang BENAR-BENAR ditanggung sebuah top up.
     *
     * Dibaca dari petty_cash_topup_items, termasuk baris yang sudah dilepas
     * -- top up yang ditolak tetap harus bisa menyebut apa saja yang pernah
     * ia tanggung.
     *
     * Mengembalikan null kalau dokumennya belum punya satu baris pun. Itu
     * bukan "kosong": top up yang terbit sebelum tabel ini ada memang tidak
     * pernah merekam daftarnya, dan jawabannya disusun ulang dari rentang
     * seperti sebelumnya.
     */
    private function dokumenTersimpan(PettyCashTopup $dokumen): ?array
    {
        $items = $dokumen->items()
            ->with(['pettyCash' => function ($q) {
                $q->withCount('claims')->with([
                    'departmentData:id,nama,kode',
                    'claimRequester:id,name',
                    'creator:id,name',
                    'receiver:id,name',
                ]);
            }])
            ->get();

        if ($items->isEmpty()) {
            return null;
        }

        return $items
            ->filter(fn ($item) => $item->pettyCash !== null)
            ->map(fn ($item) => $this->barisPettyCash($item->pettyCash))
            ->values()
            ->all();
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
        ] + $this->aturanLampiran(), $this->pesanLampiran(), $this->atributLampiran($request));

        $branchId = (int) $validated['branch'];

        if (!$this->kelayakan->isHolderFor($user, $branchId)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda bukan pemegang kas kecil cabang tersebut.',
            ], 403);
        }

        /*
        | Jalur berkas yang SUDAH tertulis ke disk.
        |
        | Rollback mengembalikan barisnya, bukan berkasnya -- jadi yang
        | terlanjur tertulis harus dibuang sendiri di setiap jalur keluar
        | yang gagal. Tanpa ini, setiap penyimpanan yang tertahan indeks
        | meninggalkan berkas yatim yang tidak ditunjuk baris mana pun.
        */
        $berkasTertulis = [];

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

            /*
            | Dokumen dasarnya dikunci di sini, di dalam transaksi yang sama.
            |
            | Kalau indeks petty_cash_topup_items_document_active_unique
            | menahan -- petty cash yang sama sudah dipegang top up lain
            | pada detik yang sama -- seluruh penyimpanan ini batal. Itu
            | memang yang dikehendaki: top up yang lahir tanpa penguncian
            | akan menawarkan uang yang sama untuk diganti dua kali.
            */
            $this->sinkronItem($dokumen);

            $jumlahLampiran = $this->simpanLampiran($dokumen, $request, $user, $berkasTertulis);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan top up berhasil dibuat.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'topup_number' => $dokumen->topup_number,
                    'amount' => (float) $dokumen->amount,
                    'attachment_count' => $jumlahLampiran,
                ],
            ], 201);
        } catch (ValidationException $e) {
            /*
            | Kegagalan lampiran dari simpanLampiran().
            |
            | Ditangkap SEBELUM \Throwable, dan dijawab 422 beserta kalimat
            | yang sudah disusun di sana. Tanpa cabang ini ia jatuh ke catch
            | terakhir dan terbaca sebagai galat server -- layar menampilkan
            | "terjadi kesalahan" dan menyembunyikan satu-satunya keterangan
            | yang bisa dikerjakan pengunggahnya.
            */
            DB::rollBack();
            $this->buangBerkas($berkasTertulis);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->implode(' '),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Illuminate\Database\QueryException $e) {
            DB::rollBack();
            $this->buangBerkas($berkasTertulis);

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

            if (str_contains($e->getMessage(), 'petty_cash_topup_items_document_active_unique')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ada dokumen petty cash di rentang ini yang baru saja '
                        . 'ditarik top up lain. Muat ulang daftarnya, lalu simpan lagi.',
                ], 422);
            }

            return $this->gagal('store', $e);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->buangBerkas($berkasTertulis);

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
        ] + $this->aturanLampiran(), $this->pesanLampiran(), $this->atributLampiran($request));

        /* Lihat keterangannya di store(). */
        $berkasTertulis = [];

        /*
        | Jalur berkas LAMA yang barisnya dibuang di dalam transaksi.
        |
        | Berkasnya sendiri baru dibuang sesudah commit: rollback bisa
        | mengembalikan barisnya, tidak ada yang bisa mengembalikan berkasnya.
        */
        $berkasMenungguDibuang = [];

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

            /*
            | Dibuang dulu, baru yang baru ditambahkan.
            |
            | Urutan ini penting bagi orang yang mengganti satu bukti dengan
            | bukti lain bernama sama: menambahkan lebih dulu membuat dua
            | baris bernama sama berdiri bersama sesaat, dan yang membaca
            | daftarnya di antara keduanya akan mengira buktinya tergandakan.
            */
            /*
            | Rentangnya bisa berubah di sini, jadi daftar terkuncinya ikut
            | disamakan: yang keluar dilepas, yang masuk dikunci.
            */
            $dokumen->refresh();
            $this->sinkronItem($dokumen);

            $berkasMenungguDibuang = $this->hapusLampiranTerpilih($dokumen, $request);

            $this->simpanLampiran($dokumen, $request, $user, $berkasTertulis);

            DB::commit();

            /* Sesudah commit -- lihat keterangan di buangBerkas(). */
            $this->buangBerkas($berkasMenungguDibuang);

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
            $this->buangBerkas($berkasTertulis);

            return $this->tidakDitemukan();
        } catch (ValidationException $e) {
            /* Kegagalan lampiran -- lihat keterangannya di store(). */
            DB::rollBack();
            $this->buangBerkas($berkasTertulis);

            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->implode(' '),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Illuminate\Database\QueryException $e) {
            DB::rollBack();
            $this->buangBerkas($berkasTertulis);

            /* Lihat keterangannya di store(). */
            if (str_contains($e->getMessage(), 'petty_cash_topup_items_document_active_unique')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ada dokumen petty cash di rentang ini yang baru saja '
                        . 'ditarik top up lain. Muat ulang daftarnya, lalu simpan lagi.',
                ], 422);
            }

            return $this->gagal('update', $e);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->buangBerkas($berkasTertulis);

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

            /*
            | Dilepas sebelum dokumennya pergi.
            |
            | Foreign key-nya memang cascade, tetapi penghapusan di sini soft
            | delete: barisnya tidak ikut hilang, dan tanpa nisan ini petty
            | cash-nya akan terkunci selamanya oleh dokumen yang tidak
            | terlihat siapa pun.
            */
            $this->lepaskanItem($dokumen);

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

                /*
                | Dokumen petty cash-nya bebas lagi. REJECTED terminal: tidak
                | ada jalan kembali dari sini, jadi menahan dokumennya hanya
                | membuat uang yang sudah diterima orang tidak bisa diganti
                | top up mana pun.
                */
                $this->lepaskanItem($dokumen);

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

            /*
            | SALDO TIDAK DIISI DI SINI.
            |
            | Sampai 15 Desember 2026, persetujuan terakhir langsung mencatat
            | baris TOPUP di buku mutasi dan saldo plafon kembali penuh saat
            | itu juga. Sekarang tidak lagi: pengisiannya menunggu Jurnal
            | Umum atas dokumen ini disetujui penuh.
            |
            | Jadi yang terjadi di sini hanyalah dokumennya berubah status
            | menjadi APPROVED. Selama credited_at-nya masih NULL, ia tetap
            | memegang jatah satu top up per plafon -- lihat
            | PettyCashTopup::scopeBerjalan().
            */

            DB::commit();

            $dokumen->refresh();

            $notif = app(PettyCashNotificationService::class);
            $masihAdaTahap = (bool) ($hasil['has_pending_approval'] ?? false);

            $notif->notifyApprovalStep($dokumen, $user, $masihAdaTahap);

            if ($masihAdaTahap) {
                $notif->notifyApprovalRequest($dokumen);
            }

            $selesai = (bool) ($hasil['is_final_approved'] ?? false);

            return response()->json([
                'success' => true,
                'message' => $selesai
                    ? 'Top up disetujui. Saldo kas kecil bertambah setelah Jurnal Umum atas dokumen ini disetujui.'
                    : 'Pengajuan top up berhasil disetujui.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'status' => $dokumen->status,

                    /*
                    | Tetap dikirim supaya bentuk jawabannya tidak berubah bagi
                    | layar yang membacanya. Selalu null sekarang: tidak ada
                    | saldo baru yang bisa dilaporkan dari sini.
                    */
                    'balance_after' => null,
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
            |------------------------------------------------------------------
            | Yang sudah disetujui penuh: BISA, selama belum dijurnal
            |------------------------------------------------------------------
            | Pintu ini dibuka 17 Desember 2026. Sebelumnya tertutup rapat
            | karena persetujuan penuh langsung mengisi saldo, sehingga
            | membatalkan berarti menarik kembali uang yang sudah masuk buku
            | mutasi. Sejak pengisian saldo pindah ke Jurnal Umum, top up yang
            | APPROVED belum menyentuh saldo apa pun.
            |
            | PENJAGANYA: Jurnal Umum yang masih hidup atas dokumen ini.
            |
            | DRAFT pun menutup pintu ini, dan itu bukan kelebihan jaga.
            | Jurnal Umum dikirim ke Accurate SEJAK DRAFT -- jadi begitu
            | seseorang menariknya, dokumennya sudah berdiri di pembukuan
            | dengan nominal dan nomor top up ini. Membatalkan top up-nya
            | dari sini meninggalkan jurnal di Accurate yang menunjuk
            | pengajuan yang sudah tidak berlaku, dan tidak ada satu pun layar
            | di sini yang akan memberi tahu siapa pun tentangnya.
            |
            | Yang ditolak atau dibatalkan TIDAK menahan: keduanya sudah
            | melepaskan dokumen sumbernya, dan top up ini memang bebas lagi.
            | Syaratnya ada di relasi jurnalUmumHidup().
            |
            | Yang saldonya SUDAH terisi juga ditahan, lewat jalan yang sama:
            | credited_at hanya terisi oleh persetujuan terakhir Jurnal Umum,
            | dan jurnal yang menyetujuinya pasti masih hidup.
            */
            if (strtoupper((string) $dokumen->status) === PettyCashTopup::STATUS_APPROVED) {
                $jurnal = $this->jurnalUmumHidup($dokumen);

                if ($jurnal) {
                    DB::rollBack();

                    /*
                    | Kalimatnya pindah ke App\Support\DocumentChainGuard pada
                    | 22 Desember 2026. Sebelumnya ia dirangkai di sini dengan
                    | tangan dan karena itu berbahasa Indonesia saja -- satu-
                    | satunya pesan penolakan di modul ini yang tidak ikut
                    | berganti bahasa.
                    */
                    return response()->json([
                        'success' => false,
                        'message' => DocumentChainGuard::message(
                            __('document_chain.module.petty_cash_topup'),
                            __('document_chain.module.journal_voucher'),
                            $jurnal,
                            'voucher_number',
                        ),
                    ], 422);
                }
            }

            /*
            |------------------------------------------------------------------
            | Dua status saja: yang direvisi dan yang disetujui penuh
            |------------------------------------------------------------------
            | Dua status lain sengaja TIDAK di sini, dan keduanya punya pintu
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
            |
            | APPROVED ikut di sini sejak 17 Desember 2026, dengan penjaganya
            | sendiri -- lihat blok di atas.
            |------------------------------------------------------------------
            */
            if (!in_array(strtoupper((string) $dokumen->status), [
                PettyCashTopup::STATUS_NEED_REVISION,
                PettyCashTopup::STATUS_APPROVED,
            ], true)) {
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

            /*
            | Dokumen petty cash-nya bebas lagi, sama seperti jalur Tolak.
            | CANCELLED juga terminal: dokumen ini tidak akan pernah menjadi
            | pengganti uang siapa pun.
            */
            $this->lepaskanItem($dokumen);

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

        /*
        | Jurnal Umum yang sudah menarik dokumen ini, bila ada.
        |
        | Dibaca SEKALI pula, dan dua kunci bergantung padanya: penanda di
        | layar dan syarat tombol Batalkan. Keduanya harus menjawab hal yang
        | sama -- tombol yang muncul padahal jurnalnya ada hanya mengantar
        | orang ke penolakan yang bisa dicegah sejak di layar.
        */
        $jurnal = $this->jurnalUmumHidup($row);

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
            | Kapan saldo plafon benar-benar diisi dari dokumen ini.
            |
            | NULL pada dokumen yang sudah APPROVED bukan kelalaian: sejak
            | 16 Desember 2026 persetujuan top up tidak lagi mengisi saldo,
            | dan pengisiannya menunggu Jurnal Umum atas dokumen ini. Layar
            | memakainya untuk memilih antara "akan ditambah" dan "sudah
            | ditambahkan" -- dua kalimat yang sebelumnya cukup ditebak dari
            | status, dan sekarang tidak lagi.
            */
            'credited_at' => $row->credited_at,

            /*
            |------------------------------------------------------------------
            | Sudah ditarik ke Jurnal Umum atau belum
            |------------------------------------------------------------------
            | Dikirim sebagai KEADAAN, bukan sebagai kalimat jadi: kalimatnya
            | milik layar dan berbeda menurut bahasanya, sedangkan yang
            | diputuskan server adalah faktanya.
            |
            | Nomor dan statusnya ikut, karena orang yang melihat penanda ini
            | akan langsung bertanya "yang mana" dan "sudah sampai mana".
            */
            'journal_voucher' => $jurnal ? [
                'number' => $jurnal->voucher_number,
                'status' => $jurnal->status,
            ] : null,

            /*
            | Ada atau tidak ada bukti, bukan daftarnya.
            |
            | Daftar namanya ada di show(). Yang dibutuhkan tabel hanya
            | angkanya -- dan withCount di index() menjawabnya dengan satu
            | kueri untuk seluruh halaman, bukan satu per baris.
            */
            'attachment_count' => (int) (
                $row->attachments_count
                    ?? ($row->relationLoaded('attachments')
                        ? $row->attachments->count()
                        : $row->attachments()->count())
            ),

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
            | APPROVED       : BATALKAN, selama belum ditarik ke Jurnal Umum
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

                /*
                |--------------------------------------------------------------
                | Batalkan: DUA pintu, bukan satu
                |--------------------------------------------------------------
                | NEED REVISION -- dokumennya kembali ke tangan pemohon, dan
                | di situlah mengakhirinya menjadi haknya lagi.
                |
                | APPROVED (sejak 17 Des 2026) -- top up yang sudah disetujui
                | penuh ternyata keliru. Dulu pintu ini tertutup rapat karena
                | persetujuan penuh langsung mengisi saldo, jadi membatalkan
                | berarti menarik kembali uang yang sudah masuk buku mutasi.
                | Sejak pengisian saldo pindah ke Jurnal Umum, top up yang
                | APPROVED belum menyentuh saldo apa pun -- dan selama belum,
                | ia masih bisa diakhiri tanpa meninggalkan mutasi yang perlu
                | dibalik.
                |
                | SYARAT KETIGANYA: belum ditarik ke Jurnal Umum. Draft pun
                | menutup pintu ini, dan itu disengaja -- lihat keterangan di
                | cancel().
                |
                | DRAFT dan IN PROGRESS tetap di luar: yang pertama cukup
                | dihapus, yang kedua ada di meja approver dan hanya bisa
                | dihentikan lewat Tolak.
                */
                'cancel' => in_array($status, [
                    PettyCashTopup::STATUS_NEED_REVISION,
                    PettyCashTopup::STATUS_APPROVED,
                ], true)
                    && !($status === PettyCashTopup::STATUS_APPROVED && $jurnal !== null)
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

    /*
    |--------------------------------------------------------------------------
    | Aturan validasi lampiran
    |--------------------------------------------------------------------------
    | Satu badan untuk store() dan update(). Dua tempat yang menuliskan batas
    | yang sama akan berpisah jalan pada suntingan berikutnya, dan yang
    | menemukannya adalah orang yang berkasnya ditolak di satu layar lalu
    | diterima di layar lain tanpa sebab yang bisa diterangkan.
    |
    | 'attachments' => array dan 'attachments.*' => file diperiksa KEDUANYA.
    | Tanpa aturan pada induknya, kiriman berupa teks biasa lolos sebagai
    | "bukan array" tanpa galat apa pun lalu diam-diam diabaikan.
    |
    | @return array<string, array<int, string>>
    */
    private function aturanLampiran(): array
    {
        return [
            'attachments' => ['nullable', 'array'],
            'attachments.*' => [
                'file',
                'mimes:' . self::ATTACHMENT_MIMES,
                'max:' . self::ATTACHMENT_MAX_KB,
            ],

            /*
            | Id lampiran lama yang hendak dibuang, dikirim sebagai JSON --
            | bentuk yang sama dengan Claim, supaya layar yang sudah tahu
            | caranya tidak perlu belajar bentuk kedua.
            */
            'deleted_attachment_ids' => ['nullable', 'string'],
        ];
    }

    /**
     * Kalimat untuk tiap aturan lampiran, menggantikan bawaan Laravel.
     *
     * Bawaannya menyebut "attachments.0" -- yang tidak berarti apa pun bagi
     * orang yang baru saja memilih tiga berkas dan tidak tahu mana yang
     * dihitung nomor nol.
     *
     * @return array<string, string>
     */
    private function pesanLampiran(): array
    {
        return [
            'attachments.array' => 'Daftar lampiran tidak terbaca. Muat ulang halaman, lalu pilih berkasnya lagi.',
            'attachments.*.file' => ':attribute tidak diterima server sebagai berkas yang utuh. Unggah ulang berkasnya.',
            'attachments.*.uploaded' => ':attribute gagal diunggah ke server. Unggah ulang berkasnya.',
            'attachments.*.mimes' => ':attribute bukan gambar maupun PDF.'
                . ' Yang bisa dilampirkan hanya JPG, JPEG, PNG, dan PDF.',
            'attachments.*.max' => ':attribute melebihi batas ' . self::ATTACHMENT_MAX_KB . ' KB per lampiran.'
                . ' Kompres gambarnya, atau pecah PDF-nya, lalu unggah ulang.',
        ];
    }

    /**
     * Nama tiap berkas, supaya pesannya menyebut berkas yang dimaksud.
     *
     * Disusun dari isi request, bukan daftar tetap: nama berkasnya baru
     * diketahui saat kirimannya tiba.
     *
     * @return array<string, string>
     */
    private function atributLampiran(Request $request): array
    {
        $nama = [];

        foreach ((array) $request->file('attachments') as $urut => $berkas) {
            $nama["attachments.{$urut}"] = 'Lampiran "' . (
                $berkas instanceof UploadedFile
                    ? ($berkas->getClientOriginalName() ?: $berkas->getFilename())
                    : '-'
            ) . '"';
        }

        return $nama;
    }

    /**
     * Menuliskan berkas yang diunggah ke disk beserta barisnya.
     *
     * Jalur berkas yang SUDAH tertulis dikumpulkan ke $tertulis supaya
     * pemanggilnya bisa membuangnya lagi bila transaksinya batal. Tanpa itu,
     * penyimpanan yang gagal di tengah meninggalkan berkas yatim di disk --
     * tidak ada baris yang menunjuknya, dan tidak ada yang akan menemukannya.
     *
     * @param  array<int, string>  $tertulis
     * @return int  banyaknya lampiran yang tersimpan
     */
    private function simpanLampiran(
        PettyCashTopup $dokumen,
        Request $request,
        $user,
        array &$tertulis,
    ): int {
        $berkasAll = array_filter(
            (array) $request->file('attachments'),
            fn ($b) => $b instanceof UploadedFile,
        );

        if ($berkasAll === []) {
            return 0;
        }

        $tersimpan = 0;

        foreach ($berkasAll as $berkas) {
            /*
            | Berkas yang lolos validasi tetapi ternyata tidak utuh saat
            | hendak dituliskan. Dulu dilewati begitu saja di modul lain --
            | dokumennya tersimpan, buktinya tidak, dan tidak ada yang
            | menyebutkannya. Di sini ia MENGGAGALKAN penyimpanan.
            */
            if (!$berkas->isValid()) {
                throw ValidationException::withMessages([
                    'attachments' => [
                        'Lampiran "' . $berkas->getClientOriginalName() . '" tidak sampai di server'
                            . ' dalam keadaan utuh. Penyimpanan dibatalkan supaya dokumennya tidak'
                            . ' tersimpan tanpa bukti itu. Unggah ulang berkasnya.',
                    ],
                ]);
            }

            $asli = $berkas->getClientOriginalName() ?: $berkas->getFilename();

            /*
            | Nama di disk disusun sendiri, tidak memakai nama aslinya.
            |
            | Nama asli bisa memuat apa saja -- spasi, tanda kutip, huruf non
            | latin, bahkan '../'. Yang disimpan di disk dibersihkan; nama
            | aslinya tetap utuh di kolom original_filename, dan itulah yang
            | dibaca layar.
            */
            $ekstensi = strtolower($berkas->getClientOriginalExtension() ?: 'bin');
            $bersih = preg_replace('/[^A-Za-z0-9_\-]/', '_', pathinfo($asli, PATHINFO_FILENAME) ?: 'lampiran');
            $namaDisk = now()->format('YmdHis') . '_' . uniqid() . '_' . $bersih . '.' . $ekstensi;

            $jalur = $berkas->storeAs(self::ATTACHMENT_PATH, $namaDisk, 'public');

            if (!$jalur) {
                throw ValidationException::withMessages([
                    'attachments' => [
                        'Server gagal menyimpan lampiran "' . $asli . '" ke disk.'
                            . ' Penyimpanan dibatalkan. Coba lagi, dan hubungi IT bila berulang.',
                    ],
                ]);
            }

            $tertulis[] = $jalur;

            PettyCashTopupAttachment::create([
                'petty_cash_topup_id' => $dokumen->id,
                'filename' => $namaDisk,
                'original_filename' => $asli,
                'mime_type' => $berkas->getClientMimeType(),
                'file_size' => $berkas->getSize(),
                'filepath' => $jalur,
                'uploaded_by' => $user?->id,
            ]);

            $tersimpan++;
        }

        return $tersimpan;
    }

    /**
     * Membuang lampiran lama yang diminta layar.
     *
     * Barisnya dibuang di dalam transaksi; BERKASNYA baru dibuang sesudah
     * commit, lewat jalur yang dikembalikan di sini. Urutan itu disengaja:
     * berkas yang sudah terlanjur terhapus tidak bisa dikembalikan oleh
     * rollback mana pun.
     *
     * @return array<int, string>  jalur berkas yang menunggu dibuang
     */
    private function hapusLampiranTerpilih(PettyCashTopup $dokumen, Request $request): array
    {
        $mentah = $request->input('deleted_attachment_ids');

        if (!is_string($mentah) || trim($mentah) === '') {
            return [];
        }

        $id = json_decode($mentah, true);

        if (!is_array($id)) {
            return [];
        }

        $id = array_values(array_filter(array_map('intval', $id), fn (int $n): bool => $n > 0));

        if ($id === []) {
            return [];
        }

        /*
        | Disaring menurut dokumennya, bukan menurut id saja. Tanpa syarat
        | itu, siapa pun yang boleh mengubah satu top up bisa membuang
        | lampiran milik top up orang lain hanya dengan menebak nomornya.
        */
        $baris = PettyCashTopupAttachment::query()
            ->where('petty_cash_topup_id', $dokumen->id)
            ->whereIn('id', $id)
            ->get();

        $jalur = $baris->pluck('filepath')->filter()->values()->all();

        PettyCashTopupAttachment::query()
            ->where('petty_cash_topup_id', $dokumen->id)
            ->whereIn('id', $baris->pluck('id')->all())
            ->delete();

        return $jalur;
    }

    /**
     * Membuang berkas dari disk, tanpa menggagalkan apa pun bila gagal.
     *
     * Dipanggil SESUDAH commit. Berkas yang tertinggal di disk adalah
     * kerugian yang bisa dibereskan belakangan; galat yang dilemparkan di
     * sini akan membuat tindakan yang sudah sah terbaca sebagai gagal.
     *
     * @param  array<int, string>  $jalur
     */
    private function buangBerkas(array $jalur): void
    {
        foreach ($jalur as $satu) {
            try {
                Storage::disk('public')->delete($satu);
            } catch (\Throwable $e) {
                Log::warning('[Top Up Petty Cash] Berkas lampiran gagal dibuang dari disk', [
                    'filepath' => $satu,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Jurnal Umum YANG MASIH HIDUP atas dokumen ini, bila ada.
     *
     * Syaratnya ada di relasi PettyCashTopup::jurnalUmumHidup() -- satu
     * tempat, dibaca daftar maupun detail. Di sini hanya dipilih yang
     * terbaru.
     *
     * Relasi yang SUDAH dimuat dipakai apa adanya, jadi daftar berisi 100
     * baris tidak menembakkan 100 kueri. Yang belum dimuat mengambilnya
     * sendiri -- supaya pemanggil tunggal seperti cancel() tidak harus
     * ingat memuatnya dulu.
     */
    /**
     * Menyamakan daftar dokumen dasar yang TERSIMPAN dengan rentangnya.
     *
     * Dipanggil setiap kali dokumennya disimpan, selagi ia masih bisa
     * diketik. Sejak itu petty cash di dalamnya terkunci: top up lain tidak
     * akan menawarkannya lagi.
     *
     * Yang keluar dari rentang DIHAPUS, bukan diberi nisan. Nisan dipakai
     * untuk dokumen yang pernah benar-benar ditanggung lalu dilepas karena
     * top up-nya berakhir; petty cash yang keluar karena rentangnya
     * dipersempit tidak pernah sampai ke situ, dan menyisakan barisnya
     * membuat modal detail menyebut dokumen yang sudah tidak ia tanggung.
     */
    private function sinkronItem(PettyCashTopup $dokumen): void
    {
        $target = ($dokumen->basis_from && $dokumen->basis_to)
            ? $this->dokumenDasar(
                (int) $dokumen->branch,
                Carbon::parse($dokumen->basis_from)->startOfDay(),
                Carbon::parse($dokumen->basis_to)->endOfDay(),

                /* Dirinya sendiri tidak menghalangi dirinya sendiri. */
                $dokumen->id,
            )
            : collect();

        $idTarget = $target->pluck('id')->map(fn ($id): int => (int) $id)->all();

        PettyCashTopupItem::query()
            ->where('petty_cash_topup_id', $dokumen->id)
            ->when($idTarget !== [], fn ($q) => $q->whereNotIn('petty_cash_id', $idTarget))
            ->delete();

        $sudahAda = PettyCashTopupItem::query()
            ->where('petty_cash_topup_id', $dokumen->id)
            ->pluck('petty_cash_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach ($target as $baris) {
            $pettyCashId = (int) $baris['id'];

            if (in_array($pettyCashId, $sudahAda, true)) {
                continue;
            }

            PettyCashTopupItem::create([
                'petty_cash_topup_id' => $dokumen->id,
                'petty_cash_id' => $pettyCashId,
                'amount' => (float) ($baris['total_amount'] ?? 0),
                'received_at' => $baris['received_at'] ?? null,
            ]);
        }
    }

    /**
     * Melepaskan dokumen petty cash yang dipegang sebuah top up.
     *
     * Dipanggil ketika top up-nya berakhir tanpa hasil: ditolak, dibatalkan,
     * atau dihapus. Barisnya tidak dibuang -- detail dokumen yang sudah mati
     * tetap harus bisa menyebut apa saja yang pernah ia tanggung.
     *
     * Aman dipanggil dua kali: yang sudah bernisan tidak ikut tersentuh.
     */
    private function lepaskanItem(PettyCashTopup $dokumen): int
    {
        return PettyCashTopupItem::query()
            ->where('petty_cash_topup_id', $dokumen->id)
            ->whereNull('released_at')
            ->update(['released_at' => now()]);
    }

    private function jurnalUmumHidup(PettyCashTopup $dokumen): ?JournalVoucher
    {
        if (!$dokumen->relationLoaded('jurnalUmumHidup')) {
            $dokumen->load('jurnalUmumHidup');
        }

        return $dokumen->jurnalUmumHidup->first();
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
