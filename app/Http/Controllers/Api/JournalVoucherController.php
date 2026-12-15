<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cabang;
use App\Models\Department;
use App\Models\JournalVoucher;
use App\Models\PettyCash;
use App\Services\JournalVoucher\JournalVoucherSourceRegistry;
use App\Support\DocumentActionScope;
use App\Support\ModuleApproverCheck;
use App\Support\UserHomeAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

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
| Tahap ini mencakup membaca, menyimpan, mengubah, dan menghapus. Alur
| approval BELUM dibangun -- tabel journal_voucher_approvals sudah ada dan
| izin submit/approve sudah terdaftar, supaya penambahannya kelak tidak
| menuntut migrasi di atas data yang sudah berjalan.
|
| AKUN DEBIT DAN KREDIT MASIH KETIKAN BEBAS. Daftar akunnya akan datang dari
| Accurate Online dan endpoint-nya belum ditentukan; keduanya sengaja belum
| diwajibkan supaya voucher tetap bisa disimpan sebagai draft sementara itu.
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
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Daftar
    |--------------------------------------------------------------------------
    */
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
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = JournalVoucher::query()->with([
            'branchData:id,nama_cabang,inisial_cabang',
            'departmentData:id,kode,nama',
            'creator:id,name',
        ]);

        $this->terapkanBatasAkses($query, $user);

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
        | Disaring apa adanya, TANPA diperiksa ke registry lebih dulu.
        |
        | Jenis yang sudah dicabut dari config tetap punya voucher lamanya di
        | basis data; menolak kodenya di sini berarti voucher itu tidak bisa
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

        $halaman = $query
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 25));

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

                /*
                | Alur approval belum ada, jadi untuk sekarang jawabannya
                | selalu false. Dikirim sejak sekarang supaya layar tidak
                | perlu diubah ketika alurnya menyusul.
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

        return response()->json([
            'success' => true,
            'message' => __('journal_voucher_messages.created'),
            'data' => $this->bentukBaris($voucher->fresh(), $user),
        ], 201);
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

        return response()->json([
            'success' => true,
            'message' => __('journal_voucher_messages.updated'),
            'data' => $this->bentukBaris($voucher->fresh(), $user),
        ]);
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

        if (! $this->masihBisaDiketik($voucher)) {
            return response()->json([
                'success' => false,
                'message' => __('journal_voucher_messages.not_deletable'),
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
    | Isian
    |--------------------------------------------------------------------------
    */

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
            | Akun debit dan kredit BELUM DIWAJIBKAN.
            |
            | Daftar akunnya akan datang dari Accurate Online dan endpoint-nya
            | belum ditentukan; mewajibkannya sekarang berarti voucher tidak
            | bisa disimpan sama sekali sampai pemilih akunnya terpasang.
            | Begitu daftarnya ada, kedua baris ini yang berubah.
            */
            'debit_account_no' => ['nullable', 'string', 'max:50'],
            'debit_account_name' => ['nullable', 'string', 'max:255'],
            'credit_account_no' => ['nullable', 'string', 'max:50'],
            'credit_account_name' => ['nullable', 'string', 'max:255'],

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
    private function bentukBaris(JournalVoucher $voucher, ?object $user = null): array
    {
        $bisaDiketik = $this->masihBisaDiketik($voucher);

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

            'debit_account_no' => $voucher->debit_account_no,
            'debit_account_name' => $voucher->debit_account_name,
            'credit_account_no' => $voucher->credit_account_no,
            'credit_account_name' => $voucher->credit_account_name,

            'total_amount' => (float) $voucher->total_amount,
            'notes' => $voucher->notes,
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
                'delete' => $bisaDiketik
                    && $this->bolehAksi($user, 'journal_voucher.delete', $voucher),
            ],
        ];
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
