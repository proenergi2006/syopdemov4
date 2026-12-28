<?php

namespace App\Http\Controllers\Api;

use App\Exports\JournalVoucherExport;
use App\Http\Controllers\Controller;
use App\Models\Cabang;
use App\Models\Department;
use App\Models\FundRequestRevision;
use App\Models\JournalVoucher;
use App\Models\JournalVoucherApproval;
use App\Models\PettyCash;
use App\Models\PettyCashTopup;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\PrintAttachmentCollector;
use App\Support\AmountWords;
use App\Services\FundRequest\PettyCash\PettyCashService;
use App\Services\FundRequest\RevisionNotifier;
use App\Services\JournalVoucher\JournalVoucherAccuratePostingService;
use App\Services\JournalVoucher\JournalVoucherAttachmentUploadService;
use App\Services\JournalVoucher\JournalVoucherApprovalGeneratorService;
use App\Services\JournalVoucher\JournalVoucherApprovalService;
use App\Services\JournalVoucher\JournalVoucherNotificationService;
use App\Services\JournalVoucher\JournalVoucherSourceRegistry;
use App\Support\DocumentActionScope;
use App\Support\ModuleApproverCheck;
use App\Support\UserHomeAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/*
|--------------------------------------------------------------------------
| Journal Voucher (Jurnal Umum) -- modul General Ledger
|--------------------------------------------------------------------------
| Satu voucher mengangkat SATU dokumen sumber. Untuk sekarang jenisnya baru
| satu, Top Up Petty Cash, dan karena itu layar tidak menanyakan jenisnya --
| yang ditanyakan hanya cabangnya. Jenis kedua kelak cukup ditambahkan di
| config/journal_voucher.php; controller ini sudah membacanya lewat registry,
| bukan menyebut Top Up secara langsung.
|
| Alurnya: draft -> diajukan -> rantai approval -> disetujui penuh. Yang
| membedakannya dari modul lain ada pada ujungnya: persetujuan TERAKHIR
| mengisi saldo plafon kas kecil dari dokumen sumbernya. Itu satu-satunya
| tempat saldo bertambah sejak 16 Des 2026.
|--------------------------------------------------------------------------
*/
class JournalVoucherController extends Controller
{
    private const ALLOWED_SCOPES = [
        'NONE',
        'OWN_DATA',
        'OWN_DEPARTMENT',
        'OWN_CABANG',
        'ALL',
    ];

    /**
     * Nama kolom yang dibaca DocumentActionScope pada baris voucher.
     *
     * Disebutkan di sini, bukan ditebak di sana: kolomnya berbeda antar
     * modul, dan department_id milik voucher ini disalin dari dokumen
     * sumbernya -- lihat JournalVoucherSourceRegistry::kepala().
     */
    private const KOLOM_SCOPE = [
        'branch' => 'branch',
        'department' => 'department_id',
        'owner' => 'created_by',
    ];

    public function __construct(
        private readonly JournalVoucherSourceRegistry $registry,
        private readonly JournalVoucherAccuratePostingService $accurate,
        private readonly JournalVoucherApprovalGeneratorService $generatorApproval,
        private readonly JournalVoucherApprovalService $approvalService,
        private readonly JournalVoucherNotificationService $notifikasi,
        private readonly DocumentRevisionService $revisi,
        private readonly RevisionNotifier $kabarRevisi,
        private readonly PettyCashService $pettyCash,
        private readonly JournalVoucherAttachmentUploadService $lampiranAccurate,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Daftar
    |--------------------------------------------------------------------------
    */
    /**
     * Jumlah lampiran dokumen sumber, berkunci "JENIS#id".
     *
     * Diisi sekali per halaman daftar oleh index(), lalu dibaca bentukBaris()
     * tanpa menyentuh basis data lagi. Menanyakannya per baris berarti satu
     * query tambahan untuk tiap voucher di layar.
     *
     * @var array<string, int>
     */
    private array $petaLampiranSumber = [];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.view')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_view'),
            ], 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'max:30'],
            'document_type' => ['nullable', 'string', 'max:30'],
            'branch' => ['nullable', 'string', 'max:30'],
            'department_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'waiting_my_approval' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = JournalVoucher::query()->with([
            'branchData:id,nama_cabang,inisial_cabang',
            'departmentData:id,kode,nama',
            'creator:id,name',
        ]);

        $this->terapkanBatasAkses($query, $user);

        $this->terapkanPenyaringDaftar($query, $validated, $request, $user);

        /*
        | Voucher yang menunggu orang ini selalu di atas, menyala atau tidak
        | saringannya. Hanya memengaruhi URUTAN: tidak ada baris yang
        | bertambah maupun hilang karenanya.
        */
        $query->withExists([
            'approvals as is_waiting_my_approval' => fn ($approval) => $this->barisMenungguSaya(
                $approval,
                $user,
            ),
        ]);

        $halaman = $query
            ->orderByDesc('is_waiting_my_approval')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 25));

        $this->petaLampiranSumber = $this->petaLampiranSumber($halaman->getCollection());

        return response()->json([
            'success' => true,
            'data' => $halaman->getCollection()
                ->map(fn (JournalVoucher $satu): array => $this->bentukBaris($satu, $user))
                ->values(),

            'meta' => [
                'current_page' => $halaman->currentPage(),
                'last_page' => $halaman->lastPage(),
                'per_page' => $halaman->perPage(),
                'total' => $halaman->total(),

                /*
                | Cakupan izin journal_voucher.view -- dipakai layar untuk
                | memutuskan saringan cabang dan department perlu ditampilkan
                | atau tidak. Ini PENAMPILAN, bukan penjagaan; yang menjaga
                | tetap terapkanBatasAkses().
                */
                'scope' => $this->cakupanLihat($user),
            ],

            'abilities' => [
                'can_view' => true,
                'can_create' => (bool) $user->hasPermission('journal_voucher.create'),
                'can_update' => (bool) $user->hasPermission('journal_voucher.update'),
                'can_delete' => (bool) $user->hasPermission('journal_voucher.delete'),
                'can_submit' => (bool) $user->hasPermission('journal_voucher.submit'),
                'can_cancel' => (bool) $user->hasPermission('journal_voucher.cancel'),

                /*
                | Penentu tampil tidaknya saringan "menunggu approval saya":
                | orang ini pernah muncul sebagai approver Jurnal Umum,
                | langsung atau lewat role. Saringan yang ditawarkan kepada
                | orang yang tidak pernah menjadi approver selalu menjawab
                | nol baris, dan yang membacanya mengira daftarnya rusak.
                */
                'is_approver' => ModuleApproverCheck::isApprover($user, 'journal_voucher_approvals'),
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Isi pilihan untuk penyaring dan formulir
    |--------------------------------------------------------------------------
    */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.view')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_view'),
            ], 403);
        }

        $cabang = Cabang::query()
            ->orderBy('nama_cabang')
            ->get(['id', 'nama_cabang', 'inisial_cabang'])
            ->map(fn (Cabang $c): array => [
                'value' => (string) $c->id,
                'title' => $this->labelCabang($c->inisial_cabang, $c->nama_cabang),
            ]);

        $department = Department::query()
            ->orderBy('nama')
            ->get(['id', 'kode', 'nama'])
            ->map(fn (Department $d): array => [
                'value' => $d->id,
                'title' => $this->labelDepartment($d->kode, $d->nama),
            ]);

        [$idCabang] = $this->cakupanPengguna($user);

        /*
        | Cakupan akun, dipakai formulir mengisi cabang secara otomatis saat
        | pilihannya memang cuma satu. Dikirim sebagai kunci tersendiri, bukan
        | menggantikan `branches`: kunci itu dipakai saringan di daftar, dan
        | mempersempitnya ikut menyembunyikan pilihan milik akun HO yang
        | memang melihat semua cabang.
        */
        $cabangSaya = $this->cakupanLihat($user) === 'ALL'
            ? $cabang
            : $cabang
                ->filter(fn (array $satu): bool => $idCabang->contains((int) $satu['value']))
                ->values();

        return response()->json([
            'success' => true,
            'data' => [
                /*
                | Daftar jenis dokumen tetap dikirim walau isinya baru satu.
                | Layar memakainya sebagai label, bukan sebagai pilihan --
                | dan ketika jenis kedua muncul, kolom pemilihnya tinggal
                | ditampilkan tanpa mengubah jawaban ini.
                */
                'document_types' => $this->registry->pilihan(),
                'default_document_type' => $this->registry->kodeBawaan(),

                'is_ho' => $this->penggunaHo($user),

                'my_branches' => $cabangSaya,

                'statuses' => JournalVoucher::SEMUA_STATUS,
                'branches' => $cabang,
                'departments' => $department,

                /*
                | Jenis akun Accurate untuk kolom Debit/Kredit. Masih null --
                | lihat keterangan di config/journal_voucher.php.
                */
                'account_type' => config('journal_voucher.account_type'),
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Dokumen yang layak dijurnal
    |--------------------------------------------------------------------------
    | Disaring ke CABANG yang dipilih di layar. Tidak ada penyaring
    | department: satu top up memang satu cabang, dan departmentnya mengikuti
    | plafon -- bukan sesuatu yang dipilih orangnya di sini.
    |--------------------------------------------------------------------------
    */
    public function availableDocuments(Request $request): JsonResponse
    {
        $user = $request->user();

        /*
        | Pemegang izin ubah ikut dibolehkan. Halaman ubah memilih dokumen
        | dari daftar yang sama, dan orang yang hanya boleh mengubah voucher
        | tidak harus juga boleh menerbitkannya.
        */
        $boleh = $user
            && ($user->hasPermission('journal_voucher.create') || $user->hasPermission('journal_voucher.update'));

        if (! $boleh) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_create'),
            ], 403);
        }

        $validated = $request->validate([
            'document_type' => ['nullable', 'string', 'max:30'],
            'branch' => ['required', 'string', 'max:50'],
            'search' => ['nullable', 'string', 'max:150'],

            /* Voucher yang sedang diubah -- lihat voucherUntukPilihan(). */
            'journal_voucher' => ['nullable', 'string', 'max:512'],
        ]);

        $kode = $this->kodeJenis($validated['document_type'] ?? null);

        if ($kode === null) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.unknown_document_type'),
            ], 422);
        }

        $kecuali = $this->voucherUntukPilihan($user, $validated['journal_voucher'] ?? null);

        if ($kecuali instanceof JsonResponse) {
            return $kecuali;
        }

        $jenis = $this->registry->get($kode);
        $query = $this->registry->eligibleQuery($kode, $kecuali);

        /* Dokumen yang boleh dilihat user ini saja. */
        $this->batasDokumenSumber($query, $user);

        $query->where($jenis['branch_column'], $validated['branch']);

        $cari = trim((string) ($validated['search'] ?? ''));

        if ($cari !== '') {
            $kolomNomor = $jenis['number_column'];

            $query->where(function ($sub) use ($cari, $kolomNomor) {
                $sub->where($kolomNomor, 'ILIKE', "%{$cari}%")
                    ->orWhere('subject', 'ILIKE', "%{$cari}%");
            });
        }

        $dokumen = $query
            ->orderByDesc('id')
            ->limit((int) config('journal_voucher.search_limit', 30))
            ->get();

        return response()->json([
            'success' => true,
            'data' => $dokumen->map(function ($satu) use ($kode): array {
                $ringkas = $this->registry->ringkasan($kode, $satu);

                /* Id asli tidak pernah keluar, sama seperti modul lain. */
                $ringkas['public_id'] = Crypt::encryptString((string) $satu->getKey());

                unset($ringkas['id']);

                return $ringkas;
            })->values(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Rincian satu dokumen sumber
    |--------------------------------------------------------------------------
    */
    public function documentDetail(Request $request): JsonResponse
    {
        $user = $request->user();

        $boleh = $user
            && ($user->hasPermission('journal_voucher.create') || $user->hasPermission('journal_voucher.update'));

        if (! $boleh) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_create'),
            ], 403);
        }

        $validated = $request->validate([
            'document_type' => ['nullable', 'string', 'max:30'],
            'public_id' => ['required', 'string', 'max:512'],
            'journal_voucher' => ['nullable', 'string', 'max:512'],
        ]);

        $kode = $this->kodeJenis($validated['document_type'] ?? null);

        if ($kode === null) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.unknown_document_type'),
            ], 422);
        }

        try {
            $id = (int) Crypt::decryptString($validated['public_id']);
        } catch (DecryptException $e) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.document_not_found'),
            ], 404);
        }

        $kecuali = $this->voucherUntukPilihan($user, $validated['journal_voucher'] ?? null);

        if ($kecuali instanceof JsonResponse) {
            return $kecuali;
        }

        $query = $this->registry->eligibleQuery($kode, $kecuali);

        $this->batasDokumenSumber($query, $user);

        $dokumen = $query->find($id);

        if (! $dokumen) {
            /*
            | Tidak dibedakan antara "tidak ada", "belum disetujui", dan
            | "sudah dijurnal voucher lain": ketiganya sama-sama berarti nomor
            | itu tidak boleh dipakai sekarang, dan membedakannya hanya
            | membocorkan keberadaan dokumen yang tidak boleh dilihat.
            */
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.document_not_available'),
            ], 404);
        }

        $rincian = $this->registry->rincian($kode, $dokumen);

        $rincian['public_id'] = $validated['public_id'];

        unset($rincian['id']);

        return response()->json([
            'success' => true,
            'data' => $rincian,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Satu voucher
    |--------------------------------------------------------------------------
    | Dipagari journal_voucher.view, bukan .update: yang dikerjakan di sini
    | memang membaca. Boleh tidaknya diubah dijawab terpisah lewat can.update,
    | supaya halaman tetap bisa menampilkan isinya walau tombol simpannya
    | tidak berlaku.
    |--------------------------------------------------------------------------
    */
    /**
     * Penyaring daftar, dipakai BERSAMA oleh index() dan exportExcel().
     *
     * Satu-satunya cara memastikan berkas yang diunduh berisi tepat baris yang
     * sedang terlihat di layar. Sebelumnya blok ini tinggal di dalam index();
     * export yang menyalinnya akan sama hari ini dan berbeda pada penyaring
     * berikutnya yang ditambahkan ke salah satunya saja -- dan selisih itu
     * tidak akan terlihat sampai ada yang mencocokkan laporan dengan layar.
     *
     * Batas akses TIDAK ikut di sini: ia diterapkan terpisah lewat
     * terapkanBatasAkses(), supaya jelas terbaca bahwa penyaring hanya
     * mempersempit apa yang sudah boleh dilihat -- tidak pernah melebarkannya.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  array<string, mixed>  $validated
     */
    private function terapkanPenyaringDaftar($query, array $validated, Request $request, $user): void
    {
        $cari = trim((string) ($validated['search'] ?? ''));

        if ($cari !== '') {
            $query->where(function ($sub) use ($cari) {
                $sub->where('voucher_number', 'ILIKE', "%{$cari}%")
                    ->orWhere('source_number', 'ILIKE', "%{$cari}%")
                    ->orWhere('notes', 'ILIKE', "%{$cari}%");
            });
        }

        if (! empty($validated['status'])) {
            $query->whereRaw('UPPER(status) = ?', [strtoupper($validated['status'])]);
        }

        /*
        | LAYAR BELUM MENGIRIMKANNYA.
        |
        | Kolom penyaringnya dicabut dari daftar karena jenisnya baru satu --
        | kolom yang tidak pernah bisa mempersempit apa pun hanya menjadi
        | kolom mati. Yang di sini sengaja dibiarkan berdiri dan sudah diuji,
        | supaya kolomnya tinggal dipasang kembali di layar saat jenis kedua
        | muncul.
        |
        | Disaring apa adanya, TANPA diperiksa ke registry lebih dulu: jenis
        | yang sudah dicabut dari config tetap punya voucher lamanya di basis
        | data, dan menolak kodenya di sini berarti voucher itu tidak bisa
        | lagi dicari oleh siapa pun. Yang perlu dijaga registry adalah jenis
        | yang DITULIS, bukan yang dibaca.
        */
        if (! empty($validated['document_type'])) {
            $query->where('document_type', strtoupper($validated['document_type']));
        }

        if (! empty($validated['branch'])) {
            $query->where('branch', $validated['branch']);
        }

        if (! empty($validated['department_id'])) {
            $query->where('department_id', (int) $validated['department_id']);
        }

        if (! empty($validated['date_from'])) {
            $query->whereDate('date', '>=', $validated['date_from']);
        }

        if (! empty($validated['date_to'])) {
            $query->whereDate('date', '<=', $validated['date_to']);
        }

        /*
        | Disaring di KUERI, bukan sesudah paginate.
        |
        | Menyaringnya sesudah halaman terbentuk akan membuat jumlah halaman
        | dan angka "menampilkan sekian dari sekian" menghitung baris yang
        | justru dibuang.
        */
        if ($request->boolean('waiting_my_approval')) {
            $query->whereHas(
                'approvals',
                fn ($approval) => $this->barisMenungguSaya($approval, $user),
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    | Mengikuti pola FPU dan Claim: satu rute GET yang mengirim berkas xlsx,
    | isinya tepat baris yang sedang terlihat di layar.
    |
    | Izin export berdiri sendiri (journal_voucher.export) dan TIDAK memakai
    | cakupan. Yang menentukan ISI berkas adalah batas akses view yang sama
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
                    'message' => __('journal_voucher_messages.forbidden_view'),
                ], 401);
            }

            /*
            | Bahasa judul kolomnya mengikuti layar yang memintanya. Di sini
            | setLocale() memang dipakai -- berbeda dengan cetakan PDF yang
            | memakai trans($kunci, [], $bahasa) -- karena judul kolom dibentuk
            | kelas export yang dipanggil Maatwebsite jauh di luar jangkauan
            | controller, dan menitipkan bahasa ke setiap __() di sana berarti
            | melewatkan satu parameter melalui empat lapis.
            |
            | Aman karena permintaan ini tidak membentuk apa pun selain berkas
            | itu: tidak ada notifikasi, tidak ada pesan tersimpan.
            */
            $bahasa = strtolower(trim((string) $request->query('lang', 'id')));

            if (! in_array($bahasa, ['id', 'en'], true)) {
                $bahasa = 'id';
            }

            app()->setLocale($bahasa);

            /*
            | DUA GERBANG, dan keduanya wajib.
            |
            | Izin view lebih dulu, syarat yang sama persis dengan index().
            | Tanpa ia, akun yang memegang izin export tetapi TIDAK memegang
            | izin view tetap menerima berkasnya: terapkanBatasAkses()
            | meloloskan dokumen yang namanya tercantum pada rantai
            | approval-nya, bahkan ketika cakupannya NONE -- kelonggaran yang
            | memang disengaja, supaya penyetuju bisa membuka dokumen yang
            | harus ia putuskan.
            |
            | Di daftar kelonggaran itu tidak pernah terpakai karena index()
            | menolaknya lebih dulu di gerbang view. Export tanpa gerbang yang
            | sama akan menurunkan baris yang di layar pun tidak pernah
            | terlihat orang itu -- selisih yang justru paling tidak boleh ada
            | antara keduanya.
            */
            if (! $user->hasPermission('journal_voucher.view')) {
                return response()->json([
                    'success' => false,
                    'message' => __('journal_voucher_messages.forbidden_view'),
                ], 403);
            }

            if (! $user->hasPermission('journal_voucher.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('journal_voucher_messages.export.forbidden'),
                ], 403);
            }

            /*
            | Penyaringnya divalidasi dengan aturan yang SAMA PERSIS dengan
            | daftar. Tanpa validasi, tanggal berisi teks sembarang akan
            | sampai ke whereDate() dan menggagalkan permintaannya dengan
            | galat basis data, bukan dengan pesan yang bisa dibaca orang.
            |
            | per_page dan page sengaja tidak ada: export tidak berhalaman.
            */
            $validated = $request->validate([
                'search' => ['nullable', 'string', 'max:150'],
                'status' => ['nullable', 'string', 'max:30'],
                'document_type' => ['nullable', 'string', 'max:30'],
                'branch' => ['nullable', 'string', 'max:30'],
                'department_id' => ['nullable', 'integer'],
                'date_from' => ['nullable', 'date'],
                'date_to' => ['nullable', 'date'],
                'waiting_my_approval' => ['nullable', 'boolean'],
                'lang' => ['nullable', 'string', 'max:5'],
            ]);

            $query = JournalVoucher::query()->with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'creator:id,name',
            ]);

            $this->terapkanBatasAkses($query, $user);
            $this->terapkanPenyaringDaftar($query, $validated, $request, $user);

            $data = $query->orderByDesc('id')->get();

            $this->lekatkanDokumenSumber($data);

            $namaBerkas = __('journal_voucher_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new JournalVoucherExport($data, $this->registry),
                $namaBerkas,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[JOURNAL VOUCHER] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Melekatkan dokumen sumber beserta baris dokumen dasarnya ke tiap voucher.
     *
     * Tidak bisa lewat eager load biasa: tautan ke dokumen sumber bukan foreign
     * key tunggal melainkan pasangan (document_type, source_id), dan jenisnya
     * bisa lebih dari satu dalam satu laporan.
     *
     * Dikumpulkan SEKALI PER JENIS, bukan satu kueri per voucher. Laporan ini
     * bisa memuat ratusan baris, dan satu kueri per baris akan terasa persis
     * ketika laporannya paling dibutuhkan -- jebakan yang sama sudah ditutup
     * di petaLampiranSumber().
     *
     * Ditaruh lewat setRelation(), bukan sebagai atribut: atribut bernama sama
     * akan ikut terbawa saat modelnya kebetulan di-toArray() di tempat lain.
     *
     * @param  \Illuminate\Support\Collection  $vouchers
     */
    private function lekatkanDokumenSumber($vouchers): void
    {
        $perJenis = [];

        foreach ($vouchers as $voucher) {
            $kode = (string) $voucher->document_type;

            if ($kode !== '' && $voucher->source_id !== null) {
                $perJenis[$kode][] = (int) $voucher->source_id;
            }
        }

        $peta = [];

        foreach ($perJenis as $kode => $ids) {
            if (! $this->registry->has($kode)) {
                continue;
            }

            $kelas = $this->registry->get($kode)['model'];

            $peta[$kode] = $kelas::query()
                ->whereKey(array_unique($ids))
                ->with($this->registry->relasiBarisExport($kode))
                ->get()
                ->keyBy(fn ($dokumen) => (int) $dokumen->getKey());
        }

        foreach ($vouchers as $voucher) {
            $kode = (string) $voucher->document_type;

            $voucher->setRelation(
                'sumberDokumen',
                $peta[$kode][(int) $voucher->source_id] ?? null,
            );
        }
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.view')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_view'),
            ], 403);
        }

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        $baris = $this->bentukBaris($voucher, $user);

        /* Rincian dokumen sumbernya, dibaca apa adanya tanpa syarat kelayakan. */
        $baris['source'] = $this->rincianSumber($voucher);

        /*
        | Rantai approval dan riwayat revisinya hanya dikirim di sini, bukan
        | ikut tiap baris daftar: keduanya butuh kueri tersendiri per dokumen
        | dan hanya terbaca saat dialog detailnya dibuka.
        */
        $baris['approvals'] = $this->riwayatApproval($voucher);
        $baris['revisions'] = $this->revisi->riwayat($voucher);

        /*
        | Berapa bukti yang dipegang voucher ini dan berapa yang sudah sampai
        | Accurate. Dikatakan terang-terangan di detailnya: toast hanya lewat
        | sekali, dan yang perlu tahu buktinya sudah sampai atau belum
        | biasanya baru bertanya beberapa hari kemudian.
        */
        $baris['attachments'] = $this->lampiranAccurate->ringkasan($voucher);

        return response()->json([
            'success' => true,
            'data' => $baris,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Menyimpan
    |--------------------------------------------------------------------------
    */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.create')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_create'),
            ], 403);
        }

        $validated = $request->validate($this->aturanIsian(), $this->pesanIsian());

        $sumber = $this->ambilSumber($validated, $user, null);

        if ($sumber instanceof JsonResponse) {
            return $sumber;
        }

        try {
            $voucher = DB::transaction(fn (): JournalVoucher => JournalVoucher::create(
                $this->isianVoucher($validated) + $sumber + [
                    'status' => JournalVoucher::STATUS_DRAFT,
                    'created_by' => $user->id,
                ],
            ));
        } catch (QueryException $e) {
            return $this->jawabBentrok($e);
        }

        return $this->jawabSesudahSimpan(
            $voucher->fresh(),
            __('journal_voucher_messages.created'),
            201,
            $user,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Mengubah
    |--------------------------------------------------------------------------
    | Hanya selama masih draft atau sedang direvisi. Begitu diajukan, isinya
    | sudah menjadi dasar orang lain menyetujui.
    |--------------------------------------------------------------------------
    */
    public function update(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.update')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_update'),
            ], 403);
        }

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        if (! DocumentActionScope::allows($user, 'journal_voucher.update', $voucher, self::KOLOM_SCOPE)) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_found'),
            ], 404);
        }

        if (! $this->masihBisaDiketik($voucher)) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_editable'),
            ], 422);
        }

        $validated = $request->validate($this->aturanIsian($voucher->id), $this->pesanIsian());

        $sumber = $this->ambilSumber($validated, $user, $voucher->id);

        if ($sumber instanceof JsonResponse) {
            return $sumber;
        }

        try {
            DB::transaction(function () use ($voucher, $validated, $sumber, $user): void {
                $voucher->fill(
                    $this->isianVoucher($validated) + $sumber + ['updated_by' => $user->id],
                );

                $voucher->save();
            });
        } catch (QueryException $e) {
            return $this->jawabBentrok($e);
        }

        return $this->jawabSesudahSimpan(
            $voucher->fresh(),
            __('journal_voucher_messages.updated'),
            200,
            $user,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Menghapus
    |--------------------------------------------------------------------------
    | Soft delete. Dokumen sumbernya segera bebas dijurnal voucher lain --
    | indeks parsialnya memang hanya memegang baris yang belum terhapus.
    |--------------------------------------------------------------------------
    */
    public function destroy(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.delete')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_delete'),
            ], 403);
        }

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        if (! DocumentActionScope::allows($user, 'journal_voucher.delete', $voucher, self::KOLOM_SCOPE)) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_found'),
            ], 404);
        }

        /*
        | DRAFT SAJA, bukan sekadar "masih bisa diketik".
        |
        | Penjaga ini lebih sempit daripada yang dipakai Ubah, dengan alasan
        | yang sama seperti pada can.delete di bentukBaris(): voucher yang
        | dikembalikan untuk revisi sudah berdiri di Accurate dan sudah pernah
        | dinilai orang. Penjaganya ada DI SINI juga, bukan hanya di layar --
        | tombol yang disembunyikan bukan penjagaan.
        */
        if (strtoupper(trim((string) $voucher->status)) !== JournalVoucher::STATUS_DRAFT) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_deletable'),
            ], 422);
        }

        /*
        | DIHAPUS DI ACCURATE LEBIH DULU, sebelum penghapusan lokal commit.
        |
        | Urutannya kebalikan dari menyimpan, dan itu disengaja: kalau baris
        | lokal hilang duluan lalu Accurate menolak, accurate_id ikut hilang
        | -- satu-satunya cara menemukan dokumen itu lagi di sana. Ia akan
        | tinggal di pembukuan selamanya tanpa ada yang tahu ia milik siapa.
        |
        | Karena itu kegagalannya MEMBATALKAN penghapusan, tidak seperti pada
        | penyimpanan yang hanya memberi peringatan.
        */
        try {
            $this->accurate->hapus($voucher);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.delete_accurate_failed', [
                    'reason' => $e->getMessage(),
                ]),
            ], 422);
        }

        DB::transaction(function () use ($voucher, $user): void {
            $voucher->forceFill(['updated_by' => $user->id])->save();
            $voucher->delete();
        });

        return response()->json([
            'success' => true,
            'message' => __('journal_voucher_messages.deleted'),
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | Mengajukan
    |--------------------------------------------------------------------------
    | Rantai approval DIBEKUKAN di sini, dari matriks yang berlaku saat ini.
    | Sejak detik itu vouchernya berjalan di atas salinan beku tersebut --
    | lihat JournalVoucherApprovalGeneratorService.
    |
    | Dua penahan tambahan sebelum rantainya dibuat: vouchernya WAJIB sudah
    | ada di Accurate dan isinya di sana WAJIB isi yang sekarang. Alasannya
    | sama dengan Other Payment -- yang disetujui orang harus angka yang
    | sama dengan yang ada di pembukuan.
    |--------------------------------------------------------------------------
    */
    public function submit(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.submit')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_submit'),
            ], 403);
        }

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        if (! $this->bolehAksi($user, 'journal_voucher.submit', $voucher)) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_found'),
            ], 404);
        }

        /* Aturannya di masihBisaDiketik() -- jangan ditulis ulang di sini. */
        if (! $this->masihBisaDiketik($voucher)) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.submit_draft_only'),
            ], 422);
        }

        if (! $voucher->accurate_id) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.submit_needs_accurate'),
            ], 422);
        }

        if (! $voucher->accurate_in_sync) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.submit_needs_resync'),
            ], 422);
        }

        $revisiDitutup = null;

        try {
            DB::transaction(function () use ($voucher, $user, &$revisiDitutup): void {
                /*
                | submitted_by diisi LEBIH DULU, sebelum generator jalan:
                | generator memakainya untuk mengeluarkan pemohon dari rantai
                | approval-nya sendiri.
                */
                $voucher->forceFill([
                    'submitted_by' => $user->id,
                    'submitted_at' => now(),
                    'updated_by' => $user->id,
                    'rejected_by' => null,
                    'rejected_at' => null,
                    'rejection_notes' => null,
                ])->save();

                /* Rantai lama dibuang saat pengajuan ulang. */
                JournalVoucherApproval::where('journal_voucher_id', $voucher->id)->delete();

                $this->generatorApproval->generate($voucher);

                $revisiDitutup = $this->revisi->tutup($voucher, $user);

                $voucher->forceFill([
                    'status' => JournalVoucher::STATUS_IN_PROGRESS,
                ])->save();
            });
        } catch (ValidationException $e) {
            /*
            | Kegagalan matriks disampaikan apa adanya: isinya memberi tahu
            | admin bagian mana yang perlu dilengkapi.
            */
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->implode(' '),
                'errors' => $e->errors(),
            ], 422);
        }

        Log::info('[JOURNAL VOUCHER] Diajukan', [
            'journal_voucher_id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'oleh' => $user->id,
        ]);

        try {
            if ($revisiDitutup) {
                $this->kabarRevisi->diajukanUlang(
                    $voucher,
                    $revisiDitutup,
                    fn ($baris) => $this->notifikasi->resolveApproverUsers($baris),
                );
            } else {
                $this->notifikasi->mintaApproval($voucher);
            }
        } catch (\Throwable $e) {
            Log::error('[JOURNAL VOUCHER] Notifikasi pengajuan gagal', [
                'journal_voucher_id' => $voucher->id,
                'message' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => __('journal_voucher_messages.submitted'),
            'data' => $this->bentukBaris($voucher->fresh(), $user),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Menyetujui dan menolak
    |--------------------------------------------------------------------------
    | Siapa yang boleh ditentukan RANTAI APPROVAL-nya, dan HANYA itu. Izin
    | journal_voucher.approve tidak ikut memutuskan sejak 17 Desember 2026 --
    | lihat alasannya di bolehMemutuskan().
    |
    | TIDAK ADA PENGIRIMAN KE ACCURATE DI SINI -- vouchernya sudah di sana
    | sejak draft pertama disimpan.
    |--------------------------------------------------------------------------
    */
    public function approve(Request $request, string $publicId): JsonResponse
    {
        return $this->putuskan($request, $publicId, 'approve');
    }

    public function reject(Request $request, string $publicId): JsonResponse
    {
        return $this->putuskan($request, $publicId, 'reject');
    }

    /*
    |--------------------------------------------------------------------------
    | Kembalikan ke pemohon untuk direvisi
    |--------------------------------------------------------------------------
    | Pilihan ketiga di meja yang sama dengan Setujui dan Tolak, dengan
    | penjaga yang sama persis: baris approval berstatus WAITING atas nama
    | orang ini. Tidak ada izin tersendiri untuk mengembalikan, dan sejak
    | 17 Desember 2026 tidak ada gerbang izin sama sekali -- lihat
    | bolehMemutuskan().
    |
    | ACCURATE TIDAK DISENTUH: vouchernya tetap berdiri di pembukuan dengan
    | isi yang sekarang. Begitu pemohon menyimpan perbaikannya, jalur simpan
    | biasa yang mengirimkan isi barunya ke sana.
    |--------------------------------------------------------------------------
    */
    public function returnForRevision(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => __('fund_request_messages.return_for_revision.forbidden'),
            ], 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        $baris = null;
        $hasil = null;

        DB::beginTransaction();

        try {
            /*
            | Dikunci supaya dua approver yang menekan bersamaan tidak
            | menghasilkan dua baris revisi untuk pengembalian yang sama.
            */
            $voucher = JournalVoucher::query()->lockForUpdate()->find($voucher->id);

            if (! $voucher) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('journal_voucher_messages.not_found'),
                ], 404);
            }

            if (strtoupper(trim((string) $voucher->status)) !== JournalVoucher::STATUS_IN_PROGRESS) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('journal_voucher_messages.approval_not_in_progress'),
                ], 422);
            }

            $baris = $this->approvalService->barisMilikUser($voucher, $user, true);

            if (! $baris) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __('fund_request_messages.return_for_revision.not_active_approver'),
                ], 403);
            }

            $hasil = $this->revisi->kembalikan(
                document: $voucher,
                user: $user,
                reason: $validated['reason'],

                /* Haknya sudah dijawab barisMilikUser() di atas. */
                permission: null,

                from: FundRequestRevision::FROM_APPROVAL,
                stepOrder: (int) $baris->step_order,
                stepLabel: $baris->label,
            );

            if (! $hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => __($hasil['message_key'], $hasil['message_replace']),
                ], $hasil['status']);
            }

            DB::commit();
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

            Log::error('[JOURNAL VOUCHER] Kembalikan untuk revisi gagal', [
                'journal_voucher_id' => $voucher->id ?? null,
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('fund_request_messages.return_for_revision.failed'),
            ], 500);
        }

        $segar = $voucher->fresh();

        try {
            $this->kabarRevisi->dikembalikan($segar, $hasil['revision']);
        } catch (\Throwable $e) {
            Log::error('[JOURNAL VOUCHER] Notifikasi pengembalian gagal', [
                'journal_voucher_id' => $voucher->id,
                'message' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => __('fund_request_messages.return_for_revision.success'),
            'data' => $this->bentukBaris($segar, $user),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Membatalkan voucher yang sudah disetujui penuh
    |--------------------------------------------------------------------------
    | Hanya dari APPROVED, dan hanya dengan izin journal_voucher.cancel.
    |
    | Inilah satu-satunya jalan keluar bagi voucher yang sudah lolos seluruh
    | tahapnya lalu ternyata keliru. Dikembalikan untuk revisi tidak bisa lagi
    | -- rantainya sudah habis; dihapus juga tidak, sebab Hapus memang hanya
    | untuk draft. Tanpa pintu ini, voucher yang salah akan tinggal di sana
    | sebagai APPROVED selamanya, dan dokumen sumbernya ikut terkunci.
    |
    | DICABUT DARI ACCURATE, TETAP ADA DI SYOP. Jurnal yang dibatalkan tidak
    | boleh tinggal di pembukuan, tetapi barisnya di sini harus tetap terbaca
    | beserta alasan pembatalannya -- itulah jejak yang dicari orang ketika
    | bertanya "kenapa jurnal ini tidak ada di Accurate".
    |--------------------------------------------------------------------------
    */
    public function cancel(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.cancel')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_cancel'),
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'min:3', 'max:2000'],
        ], [
            'notes.required' => __('journal_voucher_messages.validation.cancel_reason_required'),
            'notes.min' => __('journal_voucher_messages.validation.cancel_reason_required'),
        ]);

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        if (! $this->bolehAksi($user, 'journal_voucher.cancel', $voucher)) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_found'),
            ], 404);
        }

        if (strtoupper(trim((string) $voucher->status)) !== JournalVoucher::STATUS_APPROVED) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.cancel_not_approved'),
            ], 422);
        }

        /*
        | TOP UP YANG SUDAH MENGISI SALDO TIDAK BISA DIBATALKAN DARI SINI.
        |
        | Membatalkan vouchernya tidak menarik kembali uang yang sudah masuk
        | buku mutasi, dan menariknya di sini berarti menulis mutasi balik
        | tanpa dokumen yang menerangkannya. Keduanya salah dengan cara yang
        | berbeda; yang paling jujur adalah menolak sambil menyebutkan
        | sebabnya, dan membiarkan pembalikan saldo dirancang tersendiri.
        */
        if ((string) $voucher->document_type === 'PETTY_CASH_TOPUP') {
            $topup = PettyCashTopup::query()->find((int) $voucher->source_id);

            if ($topup && $topup->credited_at) {
                return response()->json([
                    'success' => false,
                    'message' => __('journal_voucher_messages.cancel_balance_credited', [
                        'number' => (string) $topup->topup_number,
                    ]),
                ], 422);
            }
        }

        /*
        | DICABUT DARI ACCURATE LEBIH DULU, sebelum perubahan lokal commit --
        | urutan yang sama dengan destroy(). Kegagalan di sana MEMBATALKAN
        | pembatalannya: membiarkan voucher berstatus CANCELLED di sini
        | sementara jurnalnya masih berdiri di pembukuan adalah keadaan yang
        | paling sulit ditemukan siapa pun.
        */
        try {
            $this->accurate->hapus($voucher);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.cancel_accurate_failed', [
                    'reason' => $e->getMessage(),
                ]),
            ], 422);
        }

        DB::transaction(function () use ($voucher, $user, $validated): void {
            $voucher->forceFill(array_merge(
                [
                    'status' => JournalVoucher::STATUS_CANCELLED,
                    'cancelled_by' => $user->id,
                    'cancelled_at' => now(),
                    'cancellation_notes' => trim((string) $validated['notes']),
                    'updated_by' => $user->id,
                ],
                $this->lepaskanJejakAccurate($voucher),
            ))->save();
        });

        Log::info('[JOURNAL VOUCHER] Dibatalkan', [
            'journal_voucher_id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'oleh' => $user->id,
        ]);

        $segar = $voucher->fresh();

        try {
            $this->notifikasi->dibatalkan($segar, $user);
        } catch (\Throwable $e) {
            Log::error('[JOURNAL VOUCHER] Notifikasi pembatalan gagal', [
                'journal_voucher_id' => $voucher->id,
                'message' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => __('journal_voucher_messages.cancelled'),
            'data' => $this->bentukBaris($segar, $user),
        ]);
    }

    /**
     * Kolom penanda Accurate sesudah dokumennya dicabut dari sana.
     *
     * accurate_id DIKOSONGKAN, bukan dibiarkan. Dua sebabnya:
     *
     * 1. hapus() memakai kolom itu sebagai penanda "masih ada di sana". Kalau
     *    ia tinggal, percobaan kedua akan menyuruh Accurate menghapus dokumen
     *    yang sudah tidak ada, dan penolakannya menggagalkan tindakan yang
     *    sebenarnya sudah selesai.
     * 2. accurate_in_sync yang tetap true pada dokumen yang sudah tidak ada
     *    di sana adalah kebohongan yang dibaca layar apa adanya.
     *
     * accurate_number dan accurate_sent_at SENGAJA ditinggal -- keduanya
     * jejak bahwa dokumen ini pernah berdiri di pembukuan, dan satu-satunya
     * keterangan yang tersisa tentang dengan nomor apa.
     *
     * @return array<string, mixed>
     */
    private function lepaskanJejakAccurate(JournalVoucher $voucher): array
    {
        if (! $voucher->accurate_id) {
            return [];
        }

        Log::info('[JOURNAL VOUCHER] Jejak Accurate dilepas', [
            'journal_voucher_id' => $voucher->id,
            'accurate_id_lama' => $voucher->accurate_id,
            'accurate_number' => $voucher->accurate_number,
        ]);

        return [
            'accurate_id' => null,
            'accurate_in_sync' => false,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | Cetak PDF
    |--------------------------------------------------------------------------
    | Dua pintu, seperti modul lain: layar meminta TAUTAN bertanda tangan
    | lebih dulu, lalu tautan itulah yang dibuka di tab baru. Tab tidak bisa
    | dibuka dengan header Authorization, jadi permintaan PDF-nya sendiri
    | tidak bisa membawa token -- yang menggantikannya tanda tangan URL yang
    | berlaku sepuluh menit.
    |
    | DUA BAHASA sejak 21 Des 2026, sama seperti Other Payment: pencetaknya
    | memilih Indonesia atau Inggris di layar, dan pilihan itu ikut
    | ditandatangani bersama tautannya.
    |--------------------------------------------------------------------------
    */
    public function generatePrintUrl(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (! $user || ! $user->hasPermission('journal_voucher.view')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_view'),
            ], 403);
        }

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        $penahan = $this->penahanCetak($voucher);

        if ($penahan !== null) {
            return response()->json([
                'success' => false,
                'message' => $penahan,
            ], 422);
        }

        try {
            /*
            | Pilihan cetaknya IKUT DITANDATANGANI, bukan ditempelkan
            | sesudahnya. Parameter di luar tanda tangan bisa diubah orang
            | setelah tautannya terbit -- dan yang diubah di sini menentukan
            | berkas siapa saja yang ikut tercetak.
            */
            $pilihan = [
                'publicId' => $publicId,
                'lang' => $this->bahasaCetak($request),
            ];

            if ($request->boolean('with_attachments')) {
                $pilihan['with_attachments'] = 1;
            }

            $relativeUrl = URL::temporarySignedRoute(
                'general-ledger.journal-voucher.print-signed',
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
        } catch (\Throwable $e) {
            Log::error('[JOURNAL VOUCHER] Gagal membentuk tautan cetak', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.print.failed'),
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
            $id = (int) Crypt::decryptString($publicId);

            $voucher = JournalVoucher::with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'creator:id,name',
                'submitter:id,name',
                'finalApprover:id,name',
                'approvals' => function ($query): void {
                    $query->orderBy('step_order')->orderBy('id');
                },
            ])->findOrFail($id);

            /*
            | Ditegakkan DI SINI, bukan hanya di layar. URL cetak bertanda
            | tangan membawa parameternya secara terbuka; syarat yang hanya
            | dijaga layar bukan dijaga sama sekali.
            */
            $penahan = $this->penahanCetak($voucher);

            if ($penahan !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $penahan,
                ], 422);
            }

            $kode = (string) $voucher->document_type;

            $sumber = $this->registry->has($kode)
                ? $this->registry->cari($kode, (int) $voucher->source_id)
                : null;

            $rincianSumber = $sumber
                ? $this->registry->rincian($kode, $sumber)
                : null;

            /*
            | Lampiran hanya dibaca kalau memang diminta. Halaman cetak tanpa
            | lampiran tidak perlu membayar pembacaan berkasnya di disk.
            */
            $nilai = (float) ($voucher->total_amount ?? 0);

            $bahasa = $this->bahasaCetak($request);

            $lampiran = $request->boolean('with_attachments')
                ? $this->lampiranSumberCetak($voucher, $sumber)
                : ['pages' => [], 'others' => []];

            $pdf = Pdf::loadView('pdf.journal-voucher', [
                'voucher' => $voucher,
                'sumber' => $rincianSumber,
                'bahasa' => $bahasa,

                /*
                | Terbilangnya IKUT BAHASA cetakannya, bukan selalu rupiah
                | dalam bahasa Indonesia. Nominal yang dieja "six hundred
                | seventy nine thousand" di bawah tabel berbahasa Inggris
                | terbaca sebagai bagian dari kalimat yang sama; "enam ratus
                | tujuh puluh sembilan ribu" di tempat itu terbaca sebagai
                | sisa terjemahan yang terlewat.
                */
                'terbilang' => AmountWords::of($nilai, $bahasa),
                'jenisLabel' => $this->registry->has($kode)
                    ? $this->registry->label($kode)
                    : $kode,
                'requester' => $this->penandatanganPemohon($voucher),
                'approvers' => $this->penandatanganPenyetuju($voucher),

                'attachmentPages' => $lampiran['pages'],
                'attachmentOthers' => $lampiran['others'],
            ])->setPaper('a4', 'portrait');

            /*
            | Tanpa awalan tambahan: nomornya sendiri sudah berawalan "JV/"
            | atau "BDV/", jadi awalan di depannya hanya menghasilkan nama
            | berkas yang mengulang dirinya. Awalan dipakai sebagai cadangan
            | kalau nomornya kosong.
            */
            return $this->pdfResponse(
                $pdf->output(),
                $this->safeFileNameCetak(
                    (string) $voucher->voucher_number,
                    'JV-' . $voucher->id,
                ),
            );
        } catch (DecryptException | ModelNotFoundException) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_found'),
            ], 404);
        } catch (\Throwable $e) {
            Log::error('[JOURNAL VOUCHER] Print error', [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.print.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Alasan voucher ini belum boleh dicetak, atau null bila boleh.
     *
     * APPROVED saja. Draft dan voucher yang masih berjalan belum lengkap
     * tanda tangan penyetujunya, sehingga kertasnya bisa disalahpahami
     * sebagai dokumen sah. Yang ditolak dan dibatalkan tidak pernah berlaku,
     * dan sejak 17 Desember 2026 keduanya bahkan sudah dicabut dari Accurate
     * -- mencetaknya berarti menerbitkan kertas untuk jurnal yang tidak ada.
     */
    /**
     * Bahasa cetakannya: 'id' atau 'en', tidak ada yang lain.
     *
     * Nilai asing jatuh ke Indonesia alih-alih ditolak, sama seperti Other
     * Payment. Tautan cetak bertanda tangan bisa dibuka berhari-hari
     * kemudian dari riwayat peramban, dan gagal mencetak karena satu huruf
     * pada parameter bahasa lebih merepotkan daripada tercetak dalam bahasa
     * bawaan.
     */
    private function bahasaCetak(Request $request): string
    {
        $bahasa = strtolower(trim((string) $request->input('lang', 'id')));

        return in_array($bahasa, ['id', 'en'], true) ? $bahasa : 'id';
    }

    private function penahanCetak(JournalVoucher $voucher): ?string
    {
        $status = strtoupper(trim((string) $voucher->status));

        if ($status === JournalVoucher::STATUS_APPROVED) {
            return null;
        }

        return __('journal_voucher_messages.print.not_printable');
    }

    /**
     * Lampiran dokumen sumbernya, siap disisipkan ke halaman cetak.
     *
     * Berkasnya milik dokumen sumber (untuk sekarang Top Up Petty Cash),
     * bukan milik voucher ini: Jurnal Umum tidak punya kotak unggah sendiri.
     * Berkas yang sama inilah yang ikut terkirim ke Accurate -- lihat
     * JournalVoucherAttachmentUploadService.
     *
     * @return array{pages: array<int, mixed>, others: array<int, mixed>}
     */
    private function lampiranSumberCetak(JournalVoucher $voucher, $sumber): array
    {
        $pengumpul = app(PrintAttachmentCollector::class);

        if (! $sumber) {
            return ['pages' => [], 'others' => []];
        }

        $berkas = $this->registry->lampiran((string) $voucher->document_type, $sumber);

        if ($berkas->isEmpty()) {
            return ['pages' => [], 'others' => []];
        }

        /*
        | Lampiran top up tidak punya kolom attachment_type -- hanya ada satu
        | jenis di sana. Kuncinya karena itu string kosong, nilai yang memang
        | dihasilkan collect() untuk kolom yang tidak ada, dan labelnya diberi
        | nomor dokumen sumbernya supaya pembaca kertas tahu bukti ini milik
        | dokumen mana.
        */
        $nomor = trim((string) $voucher->source_number) ?: ('#' . $voucher->source_id);

        $terpilah = $pengumpul->collect($berkas, [
            '' => $nomor . ' - Lampiran',
        ]);

        return [
            'pages' => $pengumpul->paginate($terpilah['images']),
            'others' => $terpilah['others'],
        ];
    }

    /**
     * Blok tanda tangan "Dibuat Oleh".
     *
     * Jurnal Umum tidak menyimpan tanda tangan pemohon -- yang mengetiknya
     * tidak menandatangani apa pun, ia hanya mengajukan. Kolomnya tetap ada
     * supaya susunan kertasnya sama dengan modul lain, berisi nama dan jam
     * pengajuannya.
     */
    private function penandatanganPemohon(JournalVoucher $voucher): object
    {
        return (object) [
            'name' => $voucher->submitter?->name ?? $voucher->creator?->name ?? '-',
            'signature_file' => null,
            'signed_at' => $voucher->submitted_at,
        ];
    }

    /**
     * Blok tanda tangan "Disetujui Oleh".
     *
     * Hanya baris yang benar-benar APPROVED yang ikut dicetak; baris yang
     * dilewati tidak pernah ditandatangani siapa pun.
     */
    private function penandatanganPenyetuju(JournalVoucher $voucher)
    {
        return $voucher->approvals
            ->filter(
                fn ($approval): bool => strtoupper(trim((string) $approval->status))
                    === JournalVoucherApproval::STATUS_APPROVED,
            )
            ->sortBy(
                fn ($approval): string => sprintf(
                    '%010d-%010d',
                    (int) $approval->step_order,
                    (int) $approval->id,
                ),
            )
            ->map(fn ($approval): object => (object) [
                'label' => $approval->label ?: 'Penyetuju',
                'name' => $approval->approver_name_snapshot ?? '-',
                'signature_file' => $this->signatureFileCetak($approval->signature_path),
                'signed_at' => $approval->approved_at ?? $approval->signed_at,
            ])
            ->values();
    }

    /** Path tanda tangan menjadi path absolut yang bisa dibaca DomPDF. */
    private function signatureFileCetak(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        return storage_path('app/public/' . ltrim($path, '/'));
    }

    private function safeFileNameCetak(string $nomor, string $cadangan): string
    {
        $nama = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $nomor), '-');

        return $nama !== '' ? $nama : $cadangan;
    }

    private function pdfResponse(string $output, string $fileName)
    {
        $response = response()->make($output, 200);

        $response->headers->set('Content-Type', 'application/pdf');

        /* inline supaya PDF terbuka langsung di tab, bukan terunduh. */
        $response->headers->set(
            'Content-Disposition',
            'inline; filename="' . $fileName . '.pdf"',
        );

        return $response;
    }


    /*
    |--------------------------------------------------------------------------
    | Jalur bersama untuk menyetujui dan menolak
    |--------------------------------------------------------------------------
    | Disatukan karena penjagaan di depannya sama persis. Yang berbeda hanya
    | satu panggilan di tengahnya.
    |--------------------------------------------------------------------------
    */
    private function putuskan(Request $request, string $publicId, string $jalur): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.forbidden_approve'),
            ], 403);
        }

        /*
        | Dicari dengan batas akses VIEW, bukan scope aksi: approver bisa saja
        | berada di luar cakupan biasanya -- justru itu gunanya ia ditunjuk
        | pada matriks. Yang menjaga adalah rantai approval itu sendiri.
        */
        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        if (strtoupper(trim((string) $voucher->status)) !== JournalVoucher::STATUS_IN_PROGRESS) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.approval_not_in_progress'),
            ], 422);
        }

        /*
        | PENJAGANYA DI SINI, BUKAN DI TENGAH TRANSAKSI.
        |
        | setujui() dan tolak() sama-sama memeriksa rantai sendiri, tetapi
        | keduanya berjalan SESUDAH jurnalnya dicabut dari Accurate di bawah.
        | Tanpa pemeriksaan di titik ini, orang yang tidak ada di rantai bisa
        | menekan Tolak, dokumennya terhapus di pembukuan, lalu penolakannya
        | sendiri gagal -- dan rollback basis data tidak mengembalikan apa pun
        | yang sudah terjadi di sana.
        |
        | Dulu gerbang izin journal_voucher.approve yang menutupi celah itu
        | sebagian. Sejak izinnya tidak lagi ikut memutuskan, penjaganya harus
        | berdiri sendiri -- lihat bolehMemutuskan().
        */
        if ($this->approvalService->barisMilikUser($voucher, $user) === null) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.approval_not_yours'),
            ], 403);
        }

        $catatan = $request->input('notes');

        /* Terisi hanya bila persetujuan ini yang terakhir DAN saldo terisi. */
        $saldoSesudah = null;

        /*
        | MENOLAK MENCABUT JURNALNYA DARI ACCURATE.
        |
        | Jurnal Umum dikirim ke Accurate sejak draft, jadi yang ditolak
        | approver sudah berdiri di pembukuan. Membiarkannya di sana berarti
        | pembukuan memuat jurnal yang justru ditolak -- kesalahan yang tidak
        | akan ditemukan siapa pun sampai neracanya diperiksa.
        |
        | Dikerjakan SEBELUM transaksinya dibuka, dan kegagalannya
        | membatalkan penolakan seluruhnya. Urutan yang sama dengan destroy()
        | dan cancel(): penolakan yang tercatat di sini sementara jurnalnya
        | masih hidup di sana adalah keadaan yang paling sulit ditemukan.
        |
        | MENGEMBALIKAN UNTUK REVISI TIDAK IKUT. Dokumennya masih hidup dan
        | akan diajukan ulang dengan isi yang diperbaiki; mencabutnya dari
        | sana hanya memaksa pembuatnya mengirim ulang dokumen yang sama, dan
        | nomor Accurate-nya berganti tanpa sebab yang bisa diterangkan.
        */
        if ($jalur !== 'approve') {
            try {
                $this->accurate->hapus($voucher);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => __('journal_voucher_messages.reject_accurate_failed', [
                        'reason' => $e->getMessage(),
                    ]),
                ], 422);
            }
        }

        try {
            $hasil = DB::transaction(function () use ($voucher, $user, $jalur, $catatan, &$saldoSesudah) {
                if ($jalur !== 'approve') {
                    $this->approvalService->tolak($voucher, $user, $catatan);

                    /* Jurnalnya sudah dicabut di atas -- penandanya ikut dilepas. */
                    $jejak = $this->lepaskanJejakAccurate($voucher);

                    if ($jejak !== []) {
                        $voucher->forceFill($jejak)->save();
                    }

                    return null;
                }

                $hasil = $this->approvalService->setujui($voucher, $user, $catatan);

                /*
                |------------------------------------------------------------
                | SATU-SATUNYA tempat saldo plafon kas kecil bertambah
                |------------------------------------------------------------
                | Di dalam transaksi yang sama dengan persetujuannya. Kalau
                | pengisiannya gagal, persetujuannya ikut batal -- voucher
                | yang berstatus APPROVED tetapi saldonya tidak bertambah
                | adalah keadaan yang tidak bisa diperbaiki dari layar mana
                | pun, dan tidak ada satu pun pesan yang memberitahukannya.
                |
                | Pengisiannya sendiri aman dipanggil dua kali: ia berhenti
                | bila credited_at sudah terisi.
                */
                if ($hasil['is_final_approved'] ?? false) {
                    $saldoSesudah = $this->isiSaldoDariSumber($voucher, $user);
                }

                return $hasil;
            });
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->implode(' '),
                'errors' => $e->errors(),
            ], 422);
        }

        $segar = $voucher->fresh();

        if ($jalur === 'reject') {
            try {
                $this->notifikasi->ditolak($segar, $user);
            } catch (\Throwable $e) {
                Log::error('[JOURNAL VOUCHER] Notifikasi penolakan gagal', [
                    'journal_voucher_id' => $voucher->id,
                    'message' => $e->getMessage(),
                ]);
            }

            Log::info('[JOURNAL VOUCHER] Ditolak', [
                'journal_voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'oleh' => $user->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => __('journal_voucher_messages.rejected'),
                'data' => $this->bentukBaris($segar, $user),
            ]);
        }

        $penuh = (bool) ($hasil['is_final_approved'] ?? false);

        try {
            if (($hasil['approval'] ?? null) instanceof JournalVoucherApproval) {
                $this->notifikasi->tahapDisetujui($segar, $user, $hasil['approval'], ! $penuh);
            }

            if (! $penuh && ($hasil['has_pending_approval'] ?? false)) {
                $this->notifikasi->mintaApproval($segar);
            }
        } catch (\Throwable $e) {
            Log::error('[JOURNAL VOUCHER] Notifikasi persetujuan gagal', [
                'journal_voucher_id' => $voucher->id,
                'message' => $e->getMessage(),
            ]);
        }

        Log::info('[JOURNAL VOUCHER] Disetujui', [
            'journal_voucher_id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'oleh' => $user->id,
            'disetujui_penuh' => $penuh,
            'saldo_sesudah' => $saldoSesudah,
        ]);

        return response()->json([
            'success' => true,
            'message' => $penuh
                ? __('journal_voucher_messages.approved_final')
                : __('journal_voucher_messages.approved'),

            'is_final_approved' => $penuh,

            /* null bila belum tahap terakhir, atau sumbernya bukan top up. */
            'balance_after' => $saldoSesudah,

            'data' => $this->bentukBaris($segar, $user),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Mengisi saldo dari dokumen sumbernya
    |--------------------------------------------------------------------------
    | Hanya Top Up Petty Cash yang menggerakkan saldo. Jenis dokumen lain
    | kelak boleh saja tidak menggerakkan apa pun -- karena itu yang dipakai
    | di sini pemeriksaan jenis, bukan anggapan bahwa setiap voucher pasti
    | mengisi kas kecil.
    |
    | Mengembalikan saldo sesudahnya, atau null bila tidak ada yang diisi.
    |--------------------------------------------------------------------------
    */
    private function isiSaldoDariSumber(JournalVoucher $voucher, object $user): ?float
    {
        if ((string) $voucher->document_type !== 'PETTY_CASH_TOPUP') {
            return null;
        }

        $topup = PettyCashTopup::query()->find((int) $voucher->source_id);

        if (! $topup) {
            /*
            | Dokumen sumbernya hilang sesudah vouchernya terbit. Tidak boleh
            | didiamkan: vouchernya disetujui atas dokumen yang tidak ada
            | lagi, dan saldo yang seharusnya bertambah tidak akan bertambah.
            */
            throw ValidationException::withMessages([
                'source' => [__('journal_voucher_messages.approve_source_missing')],
            ]);
        }

        return $this->pettyCash->isiSaldoDariTopup($topup, $user);
    }

    /*
    |--------------------------------------------------------------------------
    | Jawaban sesudah menyimpan -- berikut pengiriman ke Accurate
    |--------------------------------------------------------------------------
    | Bentuknya mengikuti OtherPaymentController::jawabSesudahSimpan, dan
    | alasannya sama persis -- termasuk penyelarasan buktinya.
    |--------------------------------------------------------------------------
    */
    private function jawabSesudahSimpan(
        JournalVoucher $voucher,
        string $pesan,
        int $status,
        object $user,
    ): JsonResponse {
        $peringatan = null;
        $terkirim = false;

        /*
        | DITANDAI BELUM SINKRON LEBIH DULU, sebelum pengiriman dicoba.
        |
        | Isi vouchernya baru saja berubah, jadi apa pun yang ada di Accurate
        | sekarang sudah tidak mewakilinya. Penandanya baru kembali true bila
        | pengirimannya berhasil.
        |
        | Urutannya menentukan: kalau ditandai false hanya pada jalur gagal,
        | permintaan yang putus di tengah pengiriman meninggalkan voucher
        | bertanda "sinkron" dengan isi yang belum pernah sampai sana.
        */
        $voucher->forceFill(['accurate_in_sync' => false])->save();

        try {
            $this->accurate->kirim($voucher->fresh());

            $terkirim = true;
        } catch (\Throwable $e) {
            $peringatan = __('journal_voucher_messages.saved_accurate_failed', [
                'reason' => $e->getMessage(),
            ]);
        }

        $segar = $voucher->fresh();

        /*
        | BUKTI DISELARASKAN HANYA BILA DOKUMENNYA SAMPAI.
        |
        | Yang diunggah adalah lampiran dokumen sumbernya -- berkas yang
        | diunggah orang pada Top Up Petty Cash. Dua arah: yang belum ada
        | diunggah, yang sudah tidak lagi milik voucher ini dibuang dari
        | sana. Yang kedua itu yang menjawab dokumen sumbernya diganti.
        | Dihitung sebagai selisih, bukan hapus-semua-lalu-unggah-ulang;
        | alasannya ada di JournalVoucherAttachmentUploadService::selaraskan().
        |
        | Keduanya menempel pada sebuah transaksi di Accurate, jadi tanpa
        | dokumen yang baru saja diterima di sana tidak ada yang bisa
        | dikerjakan. Mencobanya hanya menghabiskan jatah permintaan per
        | detik untuk sesuatu yang pasti ditolak.
        |
        | Kegagalannya TIDAK PERNAH membatalkan penyimpanan: di titik ini
        | jurnalnya sudah tercatat di pembukuan, dan menampilkan "gagal"
        | untuk sesuatu yang berhasil hanya membuat orangnya menyimpan
        | berulang kali. Yang terjadi hanya kabar tambahan.
        */
        if ($terkirim) {
            $peringatan = $this->gabungPeringatan(
                $peringatan,
                $this->peringatanLampiran($this->lampiranAccurate->selaraskan($segar)),
            );
        }

        return response()->json([
            'success' => true,
            'message' => $peringatan ?? $pesan,

            /*
            | Dipisahkan dari message supaya layar bisa memilih nada yang
            | tepat -- berhasil, atau berhasil-sebagian. Keduanya bukan
            | kegagalan, dan menampilkan keduanya dengan warna yang sama
            | membuat yang kedua luput dibaca.
            |
            | ARTINYA "PENYIMPANAN INI SAMPAI KE ACCURATE", bukan "dokumen
            | ini ada di Accurate". Dokumen yang pernah terkirim selalu punya
            | accurate_id; memakai nilai itu akan membuat perubahan yang
            | DITOLAK tetap terbaca "terkirim".
            */
            'accurate_sent' => $terkirim,

            'accurate_id' => $segar->accurate_id,

            'warning' => $peringatan,

            'data' => $this->bentukBaris($segar, $user),
        ], $status);
    }

    /*
    |--------------------------------------------------------------------------
    | Isian
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Kabar tentang bukti yang gagal diunggah -- null bila semuanya beres
    |--------------------------------------------------------------------------
    | DIKELOMPOKKAN MENURUT SEBABNYA, bukan satu baris per berkas.
    |
    | Sebabnya memang perlu disebut -- tindakannya berbeda-beda: yang terlalu
    | besar harus dikecilkan, yang salah jenis harus diganti, yang tidak
    | terbaca harus diunggah ulang di dokumen top up-nya. Tetapi mengulang sebab
    | yang sama sekali per berkas membuat toast tumbuh sepanjang daftar
    | berkasnya, dan yang membacanya berhenti membaca jauh sebelum sampai ke
    | tindakan yang diminta.
    |
    | Pengelompokannya memakai teks sebabnya apa adanya, jadi dua berkas yang
    | gagal karena ukuran tetap terpisah bila ukurannya berbeda -- yang
    | bergabung hanya yang sebabnya benar-benar sama kata demi kata.
    |
    | Tiga nama per kelompok supaya toast tetap terbaca; selebihnya disebut
    | jumlahnya, dan seluruhnya selalu ada di log.
    |
    | @param  array{terkirim: int, sudah_ada: int, gagal: array<int, array{nama: string, alasan: string}>, gagal_hapus: array<int, array{nama: string, alasan: string}>}  $laporan
    |--------------------------------------------------------------------------
    */
    private function peringatanLampiran(array $laporan): ?string
    {
        $gagal = $laporan['gagal'] ?? [];
        $gagalHapus = $laporan['gagal_hapus'] ?? [];

        $kalimat = [];

        if ($gagal !== []) {
            $total = ($laporan['terkirim'] ?? 0) + ($laporan['sudah_ada'] ?? 0) + count($gagal);

            $sebabnyaSatu = $this->sebabLampiran($gagal)->unique()->count() === 1;

            $kalimat[] = __('journal_voucher_messages.attachment_partial', [
                'failed' => count($gagal),

                /*
                | Penyebutnya SELURUH bukti voucher ini, termasuk yang sudah
                | terkirim pada penyimpanan sebelumnya. "2 dari 9" menyatakan
                | keadaan; "2 dari 2" -- yang keluar bila hanya yang baru
                | dihitung -- terbaca seolah tidak ada satu pun bukti yang
                | pernah sampai.
                |
                | Yang gagal DIHAPUS tidak ikut: ia bukan bagian dari bukti
                | voucher ini lagi, dan memasukkannya ke penyebut membuat
                | angkanya menghitung dua hal yang berbeda.
                */
                'total' => $total,

                /*
                | Nama berkasnya DILEWATI bila seluruh bukti gagal karena satu
                | sebab yang sama. "3 dari 3" sudah mengatakan semuanya, dan
                | mendaftar nama yang panjang-panjang di belakangnya tidak
                | menambah satu pun tindakan -- orangnya tetap harus memeriksa
                | seluruh buktinya. Namanya tetap lengkap di log.
                */
                'detail' => $this->rincianKegagalanLampiran(
                    $gagal,
                    !($sebabnyaSatu && count($gagal) === $total),
                ),
            ]);
        }

        /*
        | Kalimat terpisah, dan memang harus terpisah: yang satu berarti
        | buktinya BELUM sampai Accurate, yang lain berarti bukti lama MASIH
        | di sana padahal seharusnya sudah pergi. Digabung, kabarnya berbalik
        | arti untuk salah satunya.
        */
        if ($gagalHapus !== []) {
            $kalimat[] = __('journal_voucher_messages.attachment_leftover', [
                'count' => count($gagalHapus),
                'detail' => $this->rincianKegagalanLampiran($gagalHapus),
            ]);
        }

        /*
        | SATU kalimat penutup untuk seluruh kabar di atas, bukan satu per
        | sebab. Setiap perbaikan berakhir di tempat yang sama -- menekan
        | Simpan sekali lagi -- jadi mengulanginya di tiap sebab hanya
        | memanjangkan toast tanpa menambah apa pun.
        */
        if ($kalimat !== []) {
            $kalimat[] = __('journal_voucher_messages.attachment_retry');
        }

        return $kalimat === [] ? null : implode(' ', $kalimat);
    }

    /**
     * Teks sebab tiap kegagalan, dirapikan supaya bisa dibandingkan.
     *
     * @param  array<int, array{nama: string, alasan: string}>  $gagal
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function sebabLampiran(array $gagal)
    {
        return collect($gagal)
            ->map(fn (array $g): string => rtrim(trim((string) $g['alasan']), '.'));
    }

    /**
     * Sebab, lalu nama berkas yang terkena sebab itu.
     *
     * $sebutNama dimatikan bila menyebut namanya tidak menambah tindakan apa
     * pun -- lihat keterangannya di peringatanLampiran().
     *
     * @param  array<int, array{nama: string, alasan: string}>  $gagal
     */
    private function rincianKegagalanLampiran(array $gagal, bool $sebutNama = true): string
    {
        $sebab = $this->sebabLampiran($gagal);

        return collect($gagal)
            ->groupBy(fn (array $g, int $i): string => $sebab[$i])
            ->map(function ($anggota, string $alasan) use ($sebutNama): string {
                if (!$sebutNama) {
                    return $alasan . '.';
                }

                $nama = $anggota->take(3)->pluck('nama')->implode(', ');

                $sisa = $anggota->count() - min($anggota->count(), 3);

                if ($sisa > 0) {
                    $nama .= ', ' . __('journal_voucher_messages.attachment_and_more', ['count' => $sisa]);
                }

                return __('journal_voucher_messages.attachment_detail', [
                    'reason' => $alasan,
                    'names' => $nama,
                ]) . '.';
            })
            ->implode(' ');
    }

    /**
     * Dua kabar menjadi satu kalimat, yang kosong diabaikan.
     */
    private function gabungPeringatan(?string $satu, ?string $dua): ?string
    {
        $bagian = array_filter([$satu, $dua], fn ($v): bool => is_string($v) && trim($v) !== '');

        return $bagian === [] ? null : implode(' ', $bagian);
    }

    /**
     * @return array<string, mixed>
     */
    private function aturanIsian(?int $abaikanId = null): array
    {
        /*
        | Syaratnya HARUS sama persis dengan indeks parsial
        | journal_vouchers_voucher_number_unique -- lihat migrasi
        | 2026_12_15_160000.
        |
        | Dua aturan yang berbeda sedikit saja menghasilkan keadaan yang
        | paling membingungkan: pemeriksaan di sini meloloskan nomornya, lalu
        | basis data menolaknya dengan pesan yang jauh lebih kasar.
        */
        $unik = Rule::unique('journal_vouchers', 'voucher_number')
            ->whereNull('deleted_at')
            ->whereNotIn('status', JournalVoucher::STATUS_MELEPAS);

        if ($abaikanId) {
            $unik->ignore($abaikanId);
        }

        return [
            'voucher_number' => ['required', 'string', 'max:100', $unik],
            'date' => ['required', 'date'],

            'document_type' => ['nullable', 'string', 'max:30'],

            /* SATU dokumen sumber, bukan daftar. */
            'source_public_id' => ['required', 'string', 'max:512'],

            /*
            | Akun debit dan kredit: WAJIB, dan harus berbeda satu sama lain.
            |
            | Keduanya kini dipilih dari bagan akun Accurate, bukan diketik,
            | jadi alasan lama untuk membiarkannya kosong sudah hilang. Jurnal
            | tanpa salah satu sisinya bukan jurnal; mengirimnya ke Accurate
            | pasti ditolak di sana, dan ditolak di sana jauh lebih mahal
            | daripada ditahan di sini.
            |
            | different: satu akun yang didebit dan dikredit sebesar nilai
            | yang sama persis adalah jurnal yang tidak memindahkan apa pun.
            |
            | Nomornya yang dikirim layar (field "no" dari Accurate) dan
            | namanya ikut disimpan sebagai salinan: nama akun di Accurate
            | bisa diubah kapan saja, dan voucher yang sudah terbit harus
            | tetap terbaca seperti saat ia dibuat.
            */
            'debit_account_no' => ['required', 'string', 'max:50', 'different:credit_account_no'],
            'debit_account_name' => ['required', 'string', 'max:255'],
            'credit_account_no' => ['required', 'string', 'max:50'],
            'credit_account_name' => ['required', 'string', 'max:255'],

            /*
            | Catatan pengguna. Inilah yang berangkat sebagai description
            | ke journal-voucher/save.do -- tidak ada kolom keterangan kedua.
            */
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function pesanIsian(): array
    {
        return [
            'voucher_number.required' => __('journal_voucher_messages.validation.number_required'),
            'voucher_number.unique' => __('journal_voucher_messages.validation.number_taken'),
            'date.required' => __('journal_voucher_messages.validation.date_required'),
            'source_public_id.required' => __('journal_voucher_messages.validation.source_required'),
            'debit_account_no.required' => __('journal_voucher_messages.validation.debit_required'),
            'debit_account_name.required' => __('journal_voucher_messages.validation.debit_required'),
            'credit_account_no.required' => __('journal_voucher_messages.validation.credit_required'),
            'credit_account_name.required' => __('journal_voucher_messages.validation.credit_required'),
            'debit_account_no.different' => __('journal_voucher_messages.validation.accounts_same'),
        ];
    }

    /**
     * Isian yang datang dari layar apa adanya.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function isianVoucher(array $validated): array
    {
        return [
            'voucher_number' => trim((string) $validated['voucher_number']),
            'date' => $validated['date'],

            'debit_account_no' => $this->isiAtauNull($validated['debit_account_no'] ?? null),
            'debit_account_name' => $this->isiAtauNull($validated['debit_account_name'] ?? null),
            'credit_account_no' => $this->isiAtauNull($validated['credit_account_no'] ?? null),
            'credit_account_name' => $this->isiAtauNull($validated['credit_account_name'] ?? null),

            'notes' => $this->isiAtauNull($validated['notes'] ?? null),
        ];
    }

    private function isiAtauNull(?string $nilai): ?string
    {
        $bersih = trim((string) $nilai);

        return $bersih === '' ? null : $bersih;
    }

    /**
     * Membaca dokumen sumbernya, lalu menyalin nilainya ke kepala voucher.
     *
     * Kelayakannya diperiksa DI SINI, bukan dipercayakan ke layar: public_id
     * datang dari luar, dan dokumen yang sudah dijurnal voucher lain tidak
     * boleh lolos hanya karena layarnya kebetulan masih menampilkannya.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|JsonResponse
     */
    private function ambilSumber(array $validated, object $user, ?int $voucherId)
    {
        $kode = $this->kodeJenis($validated['document_type'] ?? null);

        if ($kode === null) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.unknown_document_type'),
            ], 422);
        }

        try {
            $id = (int) Crypt::decryptString($validated['source_public_id']);
        } catch (DecryptException $e) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.document_not_found'),
            ], 404);
        }

        $query = $this->registry->eligibleQuery($kode, $voucherId);

        $this->batasDokumenSumber($query, $user);

        $dokumen = $query->find($id);

        if (! $dokumen) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.document_not_available'),
            ], 422);
        }

        $kepala = $this->registry->kepala($kode, $dokumen);

        /*
        | Nilai vouchernya SELALU sama dengan nilai dokumen sumbernya.
        |
        | Tidak diketik orangnya, dan tidak boleh: jurnal yang nilainya
        | berbeda dari top up yang dijurnalnya adalah jurnal yang salah, dan
        | membiarkannya diketik berarti menunggu salah ketik terjadi.
        */
        $kepala['total_amount'] = $kepala['source_amount'];

        return $kepala;
    }

    /**
     * Kode jenis dokumen yang dipakai permintaan ini.
     *
     * Layar belum mengirimkannya -- jenisnya baru satu. Yang dikirim tetap
     * diperiksa, supaya jenis kedua kelak tidak menuntut perubahan di sini.
     */
    private function kodeJenis(?string $dari): ?string
    {
        $kode = strtoupper(trim((string) ($dari ?? '')));

        if ($kode === '') {
            return $this->registry->kodeBawaan();
        }

        return $this->registry->has($kode) ? $kode : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Pencarian voucher
    |--------------------------------------------------------------------------
    */

    /**
     * Voucher yang sedang diubah, supaya dokumennya sendiri tetap terpilih.
     *
     * Tanpa ini, membuka halaman ubah membuat dokumen yang sedang dipegang
     * voucher itu hilang dari daftar -- dan orang yang membukanya lalu
     * berubah pikiran tidak akan menemukannya lagi.
     *
     * @return int|null|JsonResponse
     */
    private function voucherUntukPilihan(object $user, ?string $publicId)
    {
        if (! $publicId) {
            return null;
        }

        $voucher = $this->temukanUntukDilihat($user, $publicId);

        if ($voucher instanceof JsonResponse) {
            return $voucher;
        }

        return (int) $voucher->id;
    }

    /**
     * @return JournalVoucher|JsonResponse
     */
    private function temukanUntukDilihat(object $user, string $publicId)
    {
        try {
            $id = (int) Crypt::decryptString($publicId);
        } catch (DecryptException $e) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_found'),
            ], 404);
        }

        $query = JournalVoucher::query()
            ->with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'creator:id,name',
                'submitter:id,name',
                'finalApprover:id,name',
                'rejecter:id,name',
                'canceller:id,name',
            ])
            ->whereKey($id);

        $this->terapkanBatasAkses($query, $user);

        $voucher = $query->first();

        if (! $voucher) {
            /*
            | 404, bukan 403. Membedakan keduanya sudah cukup untuk memberi
            | tahu bahwa nomor itu ada.
            */
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_found'),
            ], 404);
        }

        return $voucher;
    }

    /*
    |--------------------------------------------------------------------------
    | Bentuk jawaban
    |--------------------------------------------------------------------------
    */

    private function labelCabang(?string $inisial, ?string $nama): string
    {
        return trim(
            trim((string) $inisial) !== ''
                ? trim((string) $inisial).' - '.trim((string) $nama)
                : trim((string) $nama),
        );
    }

    private function labelDepartment(?string $kode, ?string $nama): string
    {
        return trim(
            trim((string) $kode) !== ''
                ? trim((string) $kode).' - '.trim((string) $nama)
                : trim((string) $nama),
        );
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Peta jumlah lampiran untuk satu halaman daftar.
     *
     * Dikelompokkan menurut jenis dokumennya, lalu satu query per jenis --
     * bukan satu per voucher. Jenis kedua kelak ikut tertangani tanpa
     * perubahan di sini.
     *
     * @param  \Illuminate\Support\Collection<int, JournalVoucher>  $vouchers
     * @return array<string, int>
     */
    private function petaLampiranSumber($vouchers): array
    {
        $peta = [];

        foreach ($vouchers->groupBy('document_type') as $kode => $kelompok) {
            $ids = $kelompok
                ->pluck('source_id')
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            foreach ($this->registry->jumlahLampiran((string) $kode, $ids) as $id => $jumlah) {
                $peta[$kode . '#' . $id] = (int) $jumlah;
            }
        }

        return $peta;
    }

    private function bentukBaris(JournalVoucher $voucher, ?object $user = null): array
    {
        $bisaDiketik = $this->masihBisaDiketik($voucher);

        /*
        | Hapus dibatasi DRAFT SAJA -- lebih sempit daripada bisa-diketik.
        |
        | Voucher revisian sudah berdiri di Accurate dan sudah pernah dinilai
        | orang. Membuangnya berarti menghapusnya di sana juga, dan
        | meninggalkan approver yang meminta perbaikan dengan dokumen yang
        | lenyap tanpa kabar. Aturan yang sama dipakai Other Payment.
        */
        $masihDraft = strtoupper(trim((string) $voucher->status)) === JournalVoucher::STATUS_DRAFT;

        /*
        | Dihitung SEKALI, dipakai tiga tombol. bolehMemutuskan() menanyai
        | rantai approval-nya, jadi memanggilnya tiga kali berarti tiga kali
        | kueri yang sama untuk satu baris daftar.
        */
        $bolehMemutuskan = $this->bolehMemutuskan($user, $voucher);

        return [
            'public_id' => $voucher->encrypted_id,
            'voucher_number' => $voucher->voucher_number,
            'date' => optional($voucher->date)->toDateString(),

            'document_type' => $voucher->document_type,
            'document_type_label' => $this->registry->has((string) $voucher->document_type)
                ? $this->registry->label((string) $voucher->document_type)
                : $voucher->document_type,

            'source_number' => $voucher->source_number,
            'source_amount' => (float) $voucher->source_amount,

            'branch' => $voucher->branchData
                ? $this->labelCabang($voucher->branchData->inisial_cabang, $voucher->branchData->nama_cabang)
                : null,

            'department' => $voucher->departmentData
                ? $this->labelDepartment($voucher->departmentData->kode, $voucher->departmentData->nama)
                : null,

            /*
            | Nama cabang versi Accurate, diketik sendiri. Berdampingan
            | dengan 'branch' di atas dan sengaja tidak menggantikannya:
            | yang satu cabang aplikasi ini, yang satu nama di Accurate.
            */
            'branch_name' => $voucher->branch_name,

            'debit_account_no' => $voucher->debit_account_no,
            'debit_account_name' => $voucher->debit_account_name,
            'credit_account_no' => $voucher->credit_account_no,
            'credit_account_name' => $voucher->credit_account_name,

            'total_amount' => (float) $voucher->total_amount,
            'notes' => $voucher->notes,

            /*
            | Banyaknya bukti pada dokumen sumbernya. Layar memakainya untuk
            | satu keputusan saja: menanyakan "gabungkan lampiran?" atau
            | langsung mencetak. Nol berarti tidak ada yang bisa dipilih, dan
            | pertanyaan yang jawabannya cuma satu adalah hambatan.
            |
            | Diisi dari peta yang dibangun sekali per halaman; show() tidak
            | membangunnya, jadi di sana nilainya 0 -- dan memang tidak dipakai.
            */
            'source_attachment_count' => (int) (
                $this->petaLampiranSumber[$voucher->document_type . '#' . $voucher->source_id] ?? 0
            ),
            'status' => $voucher->status,

            'created_by_name' => $voucher->creator?->name,
            'created_at' => optional($voucher->created_at)->toDateTimeString(),

            'submitted_by_name' => $voucher->submitter?->name,
            'submitted_at' => optional($voucher->submitted_at)->toDateTimeString(),

            'final_approved_by_name' => $voucher->finalApprover?->name,
            'final_approved_at' => optional($voucher->final_approved_at)->toDateTimeString(),

            'rejected_by_name' => $voucher->rejecter?->name,
            'rejected_at' => optional($voucher->rejected_at)->toDateTimeString(),
            'rejection_notes' => $voucher->rejection_notes,

            'cancelled_by_name' => $voucher->canceller?->name,
            'cancelled_at' => optional($voucher->cancelled_at)->toDateTimeString(),
            'cancellation_notes' => $voucher->cancellation_notes,

            /*
            | Tombol dihitung PER BARIS, bukan sekali untuk seluruh daftar:
            | scope aksi bisa membolehkan voucher yang satu dan menolak yang
            | lain. Menawarkan tombol yang servernya akan tolak lebih buruk
            | daripada tidak menawarkannya.
            */
            'can' => [
                'update' => $bisaDiketik
                    && $this->bolehAksi($user, 'journal_voucher.update', $voucher),
                'delete' => $masihDraft
                    && $this->bolehAksi($user, 'journal_voucher.delete', $voucher),

                /*
                | Mengajukan dibatasi scope aksi seperti Ubah dan Hapus: yang
                | mengajukan adalah pemilik dokumennya, bukan penilainya.
                */
                'submit' => $bisaDiketik
                    && $this->bolehAksi($user, 'journal_voucher.submit', $voucher),

                /*
                | Menyetujui, menolak, dan mengembalikan: ditentukan RANTAI
                | APPROVAL, dan hanya itu. Izin journal_voucher.approve tidak
                | ikut memutuskan -- lihat bolehMemutuskan().
                |
                | Ketiganya dikirim terpisah meski nilainya kini selalu sama:
                | masing-masing kelak bisa punya syaratnya sendiri, dan layar
                | yang membaca satu kunci untuk tiga tombol akan menyembunyikan
                | perbedaan itu saat tiba waktunya.
                */
                'approve' => $bolehMemutuskan,
                'reject' => $bolehMemutuskan,
                'return' => $bolehMemutuskan,

                /*
                | Membatalkan: IZIN + CAKUPAN + status APPROVED, bukan rantai
                | approval. Yang membatalkan bukan penilai berikutnya --
                | rantainya sudah habis -- melainkan pemegang izin
                | journal_voucher.cancel, dan hanya atas voucher yang sudah
                | lolos seluruh tahapnya.
                */
                'cancel' => strtoupper(trim((string) $voucher->status)) === JournalVoucher::STATUS_APPROVED
                    && $this->bolehAksi($user, 'journal_voucher.cancel', $voucher),

                /*
                | Mencetak: izin VIEW, bukan izin tersendiri, dan hanya atas
                | voucher yang sudah disetujui penuh.
                |
                | Tidak ada journal_voucher.print di matriks dan sengaja tidak
                | dibuat: yang boleh membaca vouchernya boleh pula memegang
                | kertasnya. Izin cetak terpisah hanya menambah satu sakelar
                | yang akan lupa dinyalakan -- dan orang yang sudah melihat
                | seluruh isinya di layar tidak terhalang apa pun untuk
                | menyalinnya.
                */
                'print' => strtoupper(trim((string) $voucher->status)) === JournalVoucher::STATUS_APPROVED
                    && (bool) $user?->hasPermission('journal_voucher.view'),
            ],
        ];
    }

    /**
     * Baris approval yang SEKARANG menunggu orang ini.
     *
     * Dipakai dua kali pada index(): sebagai penyaring, dan sebagai penanda
     * urutan. Keduanya memanggil metode yang sama supaya saringannya tidak
     * pernah berbeda dari urutannya.
     *
     * Dokumen yang DIAJUKAN ORANG INI SENDIRI sengaja tidak ikut: pemohon
     * tidak menyetujui dokumennya sendiri, dan membiarkannya naik ke atas
     * daftar hanya menawarkan tombol yang pasti ditolak server.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<JournalVoucherApproval>  $approval
     */
    private function barisMenungguSaya($approval, $user): void
    {
        $approval
            ->whereRaw(
                'journal_vouchers.status = ?',
                [JournalVoucher::STATUS_IN_PROGRESS],
            )
            ->whereRaw(
                'COALESCE(journal_vouchers.submitted_by, journal_vouchers.created_by, 0) <> ?',
                [(int) $user->id],
            )
            ->where('journal_voucher_approvals.status', JournalVoucherApproval::STATUS_WAITING)
            ->whereRaw(
                'journal_voucher_approvals.step_order = (
                    SELECT MIN(tahap.step_order)
                      FROM journal_voucher_approvals AS tahap
                     WHERE tahap.journal_voucher_id = journal_voucher_approvals.journal_voucher_id
                       AND tahap.status = ?
                )',
                [JournalVoucherApproval::STATUS_WAITING],
            );

        $this->cocokkanApprover($approval, $user);
    }

    /**
     * Baris approval yang ditujukan ke orang ini, langsung atau lewat role.
     *
     * Role ikut diperiksa karena rantai approval menyimpan baris bertipe ROLE
     * apa adanya -- yang dicairkan menjadi orang hanya baris bercakupan
     * cabang atau department. Memeriksa approver_id terhadap user id saja
     * akan melewatkan seluruh approver yang ditunjuk lewat jabatannya.
     */
    private function cocokkanApprover($query, $user): void
    {
        $idRole = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->pluck('role_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values();

        $query->where(function ($cocok) use ($user, $idRole): void {
            $cocok->where(function ($langsung) use ($user): void {
                $langsung
                    ->where('journal_voucher_approvals.approver_type', JournalVoucherApproval::APPROVER_TYPE_USER)
                    ->where('journal_voucher_approvals.approver_id', $user->id);
            });

            if ($idRole->isNotEmpty()) {
                $cocok->orWhere(function ($lewatRole) use ($idRole): void {
                    $lewatRole
                        ->where('journal_voucher_approvals.approver_type', JournalVoucherApproval::APPROVER_TYPE_ROLE)
                        ->whereIn('journal_voucher_approvals.approver_id', $idRole->all());
                });
            }
        });
    }

    /**
     * Orang ini approver tahap yang sedang menunggu pada voucher ini.
     */
    private function bolehMemutuskan(?object $user, JournalVoucher $voucher): bool
    {
        if (! $user) {
            return false;
        }

        if (strtoupper(trim((string) $voucher->status)) !== JournalVoucher::STATUS_IN_PROGRESS) {
            return false;
        }

        /*
        | RANTAI APPROVAL SAJA -- izin journal_voucher.approve TIDAK ikut
        | memutuskan, sejak 17 Desember 2026.
        |
        | Yang menunjuk seseorang sebagai penyetuju adalah matriks alur
        | approval, dan ia sudah tertulis di baris journal_voucher_approvals
        | saat dokumennya diajukan. Menuntut izin tersendiri di atasnya
        | berarti satu orang yang sama harus dicantumkan di DUA tempat, dan
        | yang terlupa di tempat kedua menghasilkan dokumen yang menggantung
        | di mejanya tanpa satu pun tombol -- tanpa galat, tanpa keterangan.
        |
        | Pola ini mengikuti FPU, Claim, Realisasi, Petty Cash, dan Top Up,
        | yang kelimanya memang sudah begitu. Other Payment masih menuntut
        | izinnya; menyamakannya akan MELEBARKAN siapa yang bisa menyetujui
        | di sana, jadi tidak ikut diubah tanpa diminta.
        */
        return $this->approvalService->barisMilikUser($voucher, $user) !== null;
    }

    /**
     * Riwayat approval dalam bentuk yang dibaca layar.
     *
     * @return array<int, array<string, mixed>>
     */
    private function riwayatApproval(JournalVoucher $voucher): array
    {
        return $voucher->approvals()
            ->get()
            ->map(fn (JournalVoucherApproval $baris): array => [
                'step' => (int) $baris->step_order,
                'role' => $baris->label ?: ('Step ' . $baris->step_order),

                /*
                | Nama yang dibekukan saat rantai dibuat, atau nama orang yang
                | benar-benar menindak bila sudah ada. Keduanya kolom yang
                | sama: generator mengisinya dengan nama approver yang
                | ditunjuk, lalu ditimpa nama penandatangan sesungguhnya.
                */
                'approver' => $baris->approver_name_snapshot,

                'status' => $baris->status,
                'acted_at' => $baris->approved_at ?? $baris->rejected_at,
                'notes' => $baris->notes,
            ])
            ->values()
            ->all();
    }

    /**
     * Rincian dokumen sumber sebuah voucher yang sudah tersimpan.
     *
     * Dibaca TANPA syarat kelayakan: dokumennya memang sudah tidak layak
     * dipilih lagi -- ia dipegang voucher ini -- tetapi rinciannya tetap
     * harus bisa dibaca.
     *
     * @return array<string, mixed>|null
     */
    private function rincianSumber(JournalVoucher $voucher): ?array
    {
        $kode = (string) $voucher->document_type;

        if (! $this->registry->has($kode)) {
            return null;
        }

        $dokumen = $this->registry->cari($kode, (int) $voucher->source_id);

        if (! $dokumen) {
            return null;
        }

        $rincian = $this->registry->rincian($kode, $dokumen);

        /*
        | public_id-nya ikut, sama seperti available-documents dan
        | document-detail.
        |
        | Halaman ubah memakai kunci inilah untuk menandai dokumen mana yang
        | sedang dipegang voucher ini -- tanpa dia, dokumennya tidak terpilih
        | saat halaman terbuka dan rinciannya tidak muncul, padahal keduanya
        | sudah ada di jawaban ini. Yang membukanya akan mengira pilihannya
        | hilang, lalu memilih ulang dokumen yang sebetulnya tidak berubah.
        |
        | Dibentuk dari source_id, bukan dari dokumennya: keduanya memang id
        | yang sama, dan membacanya dari voucher membuat kunci ini tetap
        | benar walau registry kelak mengembalikan dokumen lewat jalan lain.
        */
        $rincian['public_id'] = Crypt::encryptString((string) $voucher->source_id);

        unset($rincian['id']);

        return $rincian;
    }

    private function masihBisaDiketik(JournalVoucher $voucher): bool
    {
        return in_array(strtoupper(trim((string) $voucher->status)), [
            JournalVoucher::STATUS_DRAFT,
            JournalVoucher::STATUS_NEED_REVISION,
        ], true);
    }

    private function bolehAksi(?object $user, string $permission, JournalVoucher $voucher): bool
    {
        if (! $user || ! $user->hasPermission($permission)) {
            return false;
        }

        return DocumentActionScope::allows($user, $permission, $voucher, self::KOLOM_SCOPE);
    }

    /**
     * Menerjemahkan pelanggaran indeks unik menjadi kalimat yang berguna.
     *
     * Tanpa ini yang sampai ke layar adalah pesan PostgreSQL mentah, lengkap
     * dengan nama indeksnya -- yang tidak berarti apa-apa bagi Finance.
     */
    private function jawabBentrok(QueryException $e): JsonResponse
    {
        $pesan = (string) $e->getMessage();

        if (str_contains($pesan, 'journal_vouchers_voucher_number_unique')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.validation.number_taken'),
                'errors' => ['voucher_number' => [__('journal_voucher_messages.validation.number_taken')]],
            ], 422);
        }

        if (str_contains($pesan, 'journal_vouchers_source_unique')) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.document_taken'),
                'errors' => ['source_public_id' => [__('journal_voucher_messages.document_taken')]],
            ], 422);
        }

        throw $e;
    }

    /*
    |--------------------------------------------------------------------------
    | Batas akses
    |--------------------------------------------------------------------------
    | Bentuknya sama dengan Other Payment, dan memang harus sama: dua aturan
    | berbeda untuk satu kata yang sama adalah sumber kebingungan yang tidak
    | akan pernah habis.
    |--------------------------------------------------------------------------
    */

    private function cakupanLihat(?object $user): string
    {
        $scope = strtoupper(trim((string) ($user?->getPermissionScope('journal_voucher.view') ?? 'NONE')));

        return in_array($scope, self::ALLOWED_SCOPES, true) ? $scope : 'NONE';
    }

    private function terapkanBatasAkses($query, $user): void
    {
        $scope = $this->cakupanLihat($user);

        if ($scope === 'ALL') {
            return;
        }

        $query->where(function ($terlihat) use ($user, $scope): void {
            $terlihat->where(function ($cakupan) use ($user, $scope): void {
                $this->aturanCakupan($cakupan, $user, $scope);
            });

            /*
            | VOUCHER BUATAN SENDIRI SELALU TERLIHAT.
            |
            | Cakupan membatasi voucher ORANG LAIN. NONE sengaja tidak ikut --
            | aturannya sendiri sudah mempersempit ke created_by.
            */
            if ($scope !== 'NONE' && $user->id) {
                $terlihat->orWhere('journal_vouchers.created_by', $user->id);
            }
        });
    }

    private function aturanCakupan($query, $user, string $scope): void
    {
        if ($scope === 'OWN_DATA') {
            $query->where('created_by', $user->id);

            return;
        }

        [$idCabang, $idDepartment] = $this->cakupanPengguna($user);

        if ($scope === 'OWN_CABANG') {
            $idCabang->isEmpty()
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('branch', $idCabang->map(fn ($id) => (string) $id)->all());

            return;
        }

        if ($scope === 'OWN_DEPARTMENT') {
            $idDepartment->isEmpty()
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('department_id', $idDepartment->all());

            return;
        }

        /* NONE: hanya voucher yang ia buat sendiri. */
        $query->where('created_by', $user->id);
    }

    /**
     * Dokumen sumber yang boleh dipilih akun ini.
     *
     * Dipisahkan dari terapkanBatasAkses(): yang itu menjaga daftar VOUCHER,
     * yang ini menjaga daftar TOP UP yang boleh diangkat ke dalamnya.
     * Melonggarkannya berarti top up cabang lain bisa ikut terjurnal hanya
     * karena kebetulan dibuat orang yang sama.
     */
    private function batasDokumenSumber($query, $user): void
    {
        $scope = $this->cakupanLihat($user);

        if ($scope === 'ALL') {
            return;
        }

        if ($scope === 'OWN_DATA' || $scope === 'NONE') {
            $query->where('created_by', $user->id);

            return;
        }

        [$idCabang, $idDepartment] = $this->cakupanPengguna($user);

        if ($scope === 'OWN_CABANG') {
            $idCabang->isEmpty()
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('branch', $idCabang->map(fn ($id) => (string) $id)->all());

            return;
        }

        /* OWN_DEPARTMENT */
        $idDepartment->isEmpty()
            ? $query->whereRaw('1 = 0')
            : $query->whereIn('department_id', $idDepartment->all());
    }

    /**
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection}
     */
    private function cakupanPengguna($user): array
    {
        $penugasan = $this->penugasanAkses($user);

        $idCabang = collect([(int) ($user->cabang_id ?? 0)])
            ->merge($penugasan->pluck('branch_id')->map(fn ($id) => (int) $id))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->sort()
            ->values();

        $idDepartment = collect([(int) ($user->departemen_id ?? 0)])
            ->merge($penugasan->pluck('department_id')->map(fn ($id) => (int) $id))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->sort()
            ->values();

        return [$idCabang, $idDepartment];
    }

    /**
     * Akun ini mencakup HO atau tidak.
     *
     * Memakai PettyCash::HO_BRANCH_ID, bukan angka yang ditulis ulang di
     * sini: pengertian "HO" sudah dipakai mesin approval modul lain, dan
     * modul yang memakai pengertiannya sendiri adalah modul yang suatu saat
     * tidak sependapat dengan matriks approval.
     */
    private function penggunaHo($user): bool
    {
        if ($this->cakupanLihat($user) === 'ALL') {
            return true;
        }

        [$idCabang] = $this->cakupanPengguna($user);

        return $idCabang->contains(PettyCash::HO_BRANCH_ID);
    }

    private function penugasanAkses($user)
    {
        if (! $user) {
            return collect();
        }

        try {
            $penugasan = DB::table('user_access_assignments')
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->select(['branch_id', 'department_id'])
                ->get()
                ->map(fn ($satu) => [
                    'branch_id' => (int) $satu->branch_id,
                    'department_id' => (int) $satu->department_id,
                ])
                ->filter(fn ($satu) => $satu['branch_id'] > 0 && $satu['department_id'] > 0)
                ->values();

            return collect(UserHomeAccess::gabungkan($user, $penugasan));
        } catch (\Throwable $e) {
            Log::warning('[JOURNAL VOUCHER] Gagal membaca penugasan akses', [
                'user_id' => $user->id ?? null,
                'message' => $e->getMessage(),
            ]);

            return collect();
        }
    }
}
