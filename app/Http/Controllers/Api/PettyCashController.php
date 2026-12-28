<?php

namespace App\Http\Controllers\Api;

use App\Exports\PettyCashCeilingLedgerExport;
use App\Exports\PettyCashExport;
use App\Http\Controllers\Controller;
use App\Models\Claim;
use App\Models\ClaimAttachment;
use App\Models\FundRequestRevision;
use App\Models\PettyCash;
use App\Models\PettyCashCeiling;
use App\Services\FundRequest\DocumentRevisionService;
use App\Services\FundRequest\PettyCash\PettyCashApprovalGeneratorService;
use App\Services\FundRequest\PettyCash\PettyCashApprovalService;
use App\Services\FundRequest\PettyCash\PettyCashEligibilityService;
use App\Services\FundRequest\PettyCash\PettyCashLedgerService;
use App\Services\FundRequest\PettyCash\PettyCashNotificationService;
use App\Services\FundRequest\PettyCash\PettyCashNumberService;
use App\Services\FundRequest\PettyCash\PettyCashPrintComposer;
use App\Services\FundRequest\PrintAttachmentCollector;
use App\Services\FundRequest\RevisionNotifier;
use App\Services\FundRequest\RupiahWords;
use App\Services\FundRequest\PettyCash\PettyCashService;
use App\Support\DocumentActionScope;
use App\Support\ModuleApproverCheck;
use App\Services\OtherPayment\OtherPaymentSourceRegistry;
use App\Support\DocumentChainGuard;
use App\Support\OtherPaymentDisbursementGuard;
use App\Support\PettyCashVisibility;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/*
|--------------------------------------------------------------------------
| Petty Cash
|--------------------------------------------------------------------------
| Formulir yang dibuat PEMOHON untuk mengambil uang claim-claim miliknya
| sendiri dari kas kecil cabang.
|
| Tiga wewenang yang berbeda bertemu di satu layar ini, dan masing-masing
| punya permissionnya sendiri:
|
|   petty_cash.create        mengajukan, atas claim sendiri saja
|   petty_cash.view_balance  melihat plafon dan saldo kas kecilnya
|   (tanpa permission)       MENERIMA UANG dokumen milik sendiri
|
| Yang ketiga memang tanpa permission, dan itu disengaja: yang dinyatakan
| bukan wewenang melainkan kenyataan -- uangnya sudah ia pegang. Gerbangnya
| kepemilikan dokumen, bukan izin.
|
| Yang menyentuh uang TIDAK ada di sini -- penerimaan uang, pembatalan, dan
| penautan claim dikerjakan PettyCashService, karena ketiganya mengubah dua
| tabel sekaligus dan harus berhasil atau gagal bersama. Controller ini
| mengurus validasi, cakupan akses, dan jawaban HTTP-nya.
|--------------------------------------------------------------------------
*/
class PettyCashController extends Controller
{
    private const TABEL = 'petty_cashes';
    private const TABEL_APPROVAL = 'petty_cash_approvals';

    public function __construct(
        private readonly PettyCashService $pettyCash,
        private readonly PettyCashEligibilityService $kelayakan,
        private readonly PettyCashLedgerService $ledger,
        private readonly PettyCashApprovalService $mesin,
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

        if (!$user || !$user->hasPermission('petty_cash.view')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk melihat Petty Cash.',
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
            'waiting_my_approval' => ['nullable', 'boolean'],
            'waiting_my_receipt' => ['nullable', 'boolean'],
            'without_other_payment' => ['nullable', 'boolean'],
        ]);

        $context = PettyCashVisibility::context($user, 'petty_cash.view');

        $query = $this->kueriDaftar();

        PettyCashVisibility::apply(
            $query,
            $user,
            $context,
            self::TABEL,
            self::TABEL_APPROVAL,
        );

        $this->terapkanPenyaringDaftar($query, $validated, $request, $user, $context);

        $halaman = $query
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'success' => true,
            'data' => $halaman->through(fn (PettyCash $row) => $this->baris($row, $user)),
            'meta' => [
                'scope' => $context['scope'],

                /*
                | Cabang tempat akun ini boleh MENGAJUKAN petty cash. Dipakai
                | frontend untuk memutuskan tombol "Buat" perlu ditampilkan
                | atau tidak -- memegang permission saja tidak cukup,
                | cabangnya harus punya plafon hidup.
                */
                'create_branch_ids' => $this->kelayakan->createBranchIds($user)->all(),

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

                'abilities' => [
                    /*
                    | Penentu perlu-tidaknya saringan "hanya yang menunggu
                    | approval saya" ditampilkan.
                    |
                    | Bagi yang tidak pernah menyetujui apa pun di modul ini
                    | -- pemohon, Finance, GA -- saringan itu hanya tombol
                    | yang selalu mengosongkan daftar. Yang menyalakannya
                    | akan mengira datanya hilang, bukan mengira dirinya
                    | memang bukan penyetuju.
                    */
                    'is_approver' => ModuleApproverCheck::isApprover(
                        $user,
                        self::TABEL_APPROVAL,
                    ),

                    /*
                    | Penentu tampilnya saringan "menunggu saya ambil
                    | uangnya".
                    |
                    | Bukan izin -- mengambil uang petty cash memang tidak
                    | punya izin tersendiri. Pertanyaannya "apakah orang ini
                    | pernah berdiri sebagai pemilik uang di modul ini", dan
                    | jawabannya diambil dari dokumen yang sudah ada, bukan
                    | dari matriks. Bagi yang belum pernah, saringan itu
                    | hanya tombol yang selalu mengosongkan daftar.
                    |
                    | Statusnya TIDAK disaring di sini, dan itu disengaja.
                    | Dokumen yang sudah diterima pun membuktikan orangnya
                    | memang pemilik uang di modul ini; menuntut APPROVED
                    | akan membuat saringannya muncul lalu hilang lagi begitu
                    | uangnya diambil -- tepat ketika orangnya baru belajar
                    | memakainya, dan ia akan mengira layarnya rusak.
                    |
                    | Yang dijawab "berhak atau tidak", bukan "ada kerjaan
                    | atau tidak". Saringan yang kosong hari ini tetap
                    | saringan yang benar bagi orang ini; saringan yang tidak
                    | pernah ada baginya yang keliru.
                    */
                    'is_money_receiver' => PettyCash::query()
                        ->where(function ($q) use ($user): void {
                            $q->where('claim_requester_id', $user->id)
                                ->orWhere('created_by', $user->id);
                        })
                        ->exists(),

                    /*
                    | Penentu tampilnya saringan "belum dijadikan Other
                    | Payment".
                    |
                    | Ini JUSTRU izin, bukan jejak dokumen: yang memakainya
                    | PIC yang akan menerbitkan vouchernya, dan pada hari
                    | pertama ia belum pernah membuat satu pun. Gerbang
                    | berbasis jejak akan menyembunyikan saringan justru dari
                    | orang yang paling membutuhkannya.
                    |
                    | Tetapi izin saja TIDAK cukup, dan jawabannya tidak
                    | disimpulkan di sini: OtherPaymentSourceRegistry::
                    | bolehMengangkat() memakai tersediaUntuk() yang SAMA
                    | dengan pengisi pilihan jenis dokumen di formulir Other
                    | Payment. Akun yang jenis PETTY_CASH-nya tidak tersedia
                    | akan membuka formulir itu dan tidak menemukan
                    | pilihannya -- saringan yang menawarkan pekerjaan
                    | semacam itu lebih buruk daripada saringan yang tidak
                    | ada.
                    */
                    'can_create_other_payment' => app(OtherPaymentSourceRegistry::class)
                        ->bolehMengangkat('PETTY_CASH', $user),
                ],
            ],
        ], 200);
    }

    /**
     * Kueri daftar beserta seluruh hitungan yang menempel padanya.
     *
     * Dipakai DUA KALI: memuat daftarnya, dan menyegarkan satu baris sesudah
     * tindakan. Keduanya wajib menghasilkan bentuk yang sama persis --
     * baris hasil tindakan yang kehilangan claim_attachment_count akan
     * membuat tombol Cetak di baris itu berhenti menanyakan lampirannya,
     * dan kejanggalan seperti itu hanya muncul pada satu baris di antara
     * dua puluh lima.
     */
    /*
    |--------------------------------------------------------------------------
    | Penyaring daftar
    |--------------------------------------------------------------------------
    | Diangkat dari index() supaya export memakai penyaring yang SAMA, bukan
    | salinannya. Dua salinan akan berpisah jalan pada suntingan berikutnya,
    | dan selisihnya muncul sebagai berkas yang isinya tidak sama dengan yang
    | terlihat di layar -- tanpa galat apa pun yang menunjukkannya.
    |
    | $context dibutuhkan "menunggu approval saya": ia memeriksa role apa saja
    | yang dipegang orangnya, dan cakupan itu sudah dihitung pemanggilnya.
    |--------------------------------------------------------------------------
    */
    private function terapkanPenyaringDaftar(
        $query,
        array $validated,
        Request $request,
        $user,
        array $context,
    ): void {
        if (!empty($validated['search'])) {
            $cari = '%' . $validated['search'] . '%';

            $query->where(function ($q) use ($cari): void {
                $q->where('petty_cash_number', 'ilike', $cari)
                    ->orWhere('subject', 'ilike', $cari);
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
            $query->where(self::TABEL . '.department_id', (int) $validated['department']);
        }

        if (!empty($validated['date_from'])) {
            $query->whereDate('date', '>=', $validated['date_from']);
        }

        if (!empty($validated['date_to'])) {
            $query->whereDate('date', '<=', $validated['date_to']);
        }

        /*
        | "Hanya yang menunggu approval saya."
        |
        | Diterapkan pada KUERI, bukan menyaring hasil halaman yang sudah
        | terambil: menyaring sesudah paginate menghasilkan halaman yang
        | isinya lebih sedikit daripada yang dijanjikan nomor halamannya,
        | dan jumlah total yang tidak pernah cocok dengan yang terlihat.
        */
        if ($request->boolean('waiting_my_approval')) {
            $query->where(self::TABEL . '.status', PettyCash::STATUS_IN_PROGRESS);

            PettyCashVisibility::waitingForMe(
                $query,
                $user,
                $context['roleIds'],
                self::TABEL,
                self::TABEL_APPROVAL,
            );
        }

        /*
        | "Hanya yang menunggu saya mengambil uangnya."
        |
        | Syaratnya SAMA PERSIS dengan can.receive: sudah disetujui penuh,
        | uangnya milik orang ini (pemohon claim-nya atau perwakilannya), dan
        | vouchernya sudah terbit. Saringan yang lebih longgar daripada
        | tombolnya akan menampilkan baris tanpa tombol apa pun -- dan yang
        | menyalakannya justru sedang mencari pekerjaan yang bisa ia kerjakan.
        |
        | Penahan vouchernya dibaca lewat sakelar yang sama dengan
        | menungguVoucher(): kalau penahannya dimatikan, saringan ini harus
        | ikut melonggar, bukan tetap menyembunyikan dokumen yang tombolnya
        | justru sudah hidup.
        */
        if ($request->boolean('waiting_my_receipt')) {
            $query->where(self::TABEL . '.status', PettyCash::STATUS_APPROVED)
                ->where(function ($q) use ($user): void {
                    $q->where(self::TABEL . '.claim_requester_id', $user->id)
                        ->orWhere(self::TABEL . '.created_by', $user->id);
                });

            if (config('other_payment.require_voucher_before_petty_cash_receive', true)) {
                /*
                | Syaratnya dibaca dari penjaganya, bukan ditulis ulang di
                | sini. Ia menuntut vouchernya APPROVED, dan saringan yang
                | lebih longgar akan menampilkan baris tanpa tombol apa pun.
                */
                $query->whereIn(
                    self::TABEL . '.id',
                    OtherPaymentDisbursementGuard::liveVoucherSourceIds('PETTY_CASH'),
                );
            }
        }

        /*
        | "Belum dijadikan Other Payment."
        |
        | Dipakai PIC yang menerbitkan vouchernya: dari daftar petty cash, mana
        | saja yang masih menunggu dibuatkan.
        |
        | Syaratnya DISETUJUI PENUH dan belum dipegang voucher yang hidup --
        | sama persis dengan OtherPaymentSourceRegistry::eligibleQuery(), sebab
        | inilah daftar yang akan ditawarkan formulir Other Payment. Saringan
        | yang lebih longgar menampilkan dokumen yang tidak akan ia temukan di
        | formulirnya, dan yang lebih ketat menyembunyikan pekerjaan.
        |
        | DRAFT dan IN PROGRESS sengaja tidak ikut walau "belum ada
        | vouchernya" juga benar bagi mereka: keduanya memang belum waktunya,
        | dan menampilkannya di saringan ini membuat PIC menunggu dokumen yang
        | approval-nya belum selesai.
        |
        | SENGAJA TIDAK MEMAKAI liveVoucherSourceIds(). Penjaga itu kini
        | menuntut vouchernya APPROVED, dan saringan ini justru harus
        | menganggap voucher DRAFT pun sudah "dijadikan Other Payment" --
        | petty cash yang vouchernya masih diproses tidak boleh ditawarkan
        | lagi kepada PIC, sebab formulirnya juga tidak akan menawarkannya.
        | Syarat di sini milik eligibleQuery(), bukan milik penahan uang.
        */
        if ($request->boolean('without_other_payment')) {
            $query->where(self::TABEL . '.status', PettyCash::STATUS_APPROVED)
                ->whereNotIn(self::TABEL . '.id', function ($sub): void {
                    $sub->select('source_id')
                        ->from('other_payment_sources')
                        ->where('document_type', 'PETTY_CASH')
                        ->whereNull('released_at');
                });
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    | Mengikuti pola FPU, Claim, Other Payment, dan Jurnal Umum: satu rute GET
    | yang mengirim berkas xlsx, isinya tepat baris yang sedang terlihat di
    | layar.
    |
    | Izin export berdiri sendiri (petty_cash.export) dan TIDAK memakai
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
                    'message' => __('petty_cash_messages.export.forbidden_view'),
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
            | izin view tetap menerima berkasnya: PettyCashVisibility
            | meloloskan dokumen yang namanya tercantum pada rantai
            | approval-nya bahkan ketika cakupannya sempit -- kelonggaran yang
            | memang disengaja, supaya penyetuju bisa membuka dokumen yang
            | harus ia putuskan.
            |
            | Di daftar kelonggaran itu tidak pernah terpakai karena index()
            | menolaknya lebih dulu di gerbang view.
            */
            if (! $user->hasPermission('petty_cash.view')) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_messages.export.forbidden_view'),
                ], 403);
            }

            if (! $user->hasPermission('petty_cash.export')) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_messages.export.forbidden'),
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
                'search' => ['nullable', 'string', 'max:100'],
                'status' => ['nullable', 'string', 'max:30'],
                'branch' => ['nullable', 'integer'],
                'department' => ['nullable', 'integer'],
                'date_from' => ['nullable', 'date'],
                'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
                'waiting_my_approval' => ['nullable', 'boolean'],
                'waiting_my_receipt' => ['nullable', 'boolean'],
                'without_other_payment' => ['nullable', 'boolean'],
                'lang' => ['nullable', 'string', 'max:5'],
            ]);

            $context = PettyCashVisibility::context($user, 'petty_cash.view');

            $query = PettyCash::query()->with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'creator:id,name',
                'claimRequester:id,name',

                /*
                | displayClaimLinks, bukan activeClaimLinks: dokumen yang
                | ditolak atau dibatalkan sudah melepaskan claim-claimnya, dan
                | justru dokumen itu yang paling sering ditanyakan di laporan.
                | Alasannya sama persis dengan sourcesRiwayat di Other Payment.
                */
                'displayClaimLinks.claim:id,claim_number,date,subject',
            ]);

            PettyCashVisibility::apply(
                $query,
                $user,
                $context,
                self::TABEL,
                self::TABEL_APPROVAL,
            );

            $this->terapkanPenyaringDaftar($query, $validated, $request, $user, $context);

            $data = $query
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get();

            $namaBerkas = __('petty_cash_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new PettyCashExport($data, $this->petaDokumenTerhubung($data)),
                $namaBerkas,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[PETTY CASH] Export excel error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('petty_cash_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Dokumen yang MENARIK petty cash ini
    |--------------------------------------------------------------------------
    | Petty Cash berdiri di tengah: ke belakang ia memegang claim-claim, ke
    | depan ia ditarik dokumen lain. Arah ke depan TIDAK punya relasi di
    | modelnya, jadi dipetakan di sini.
    |
    | Dua kueri untuk SELURUH halaman, bukan dua kueri per baris. Tanpa ini
    | export 200 dokumen menembakkan 400 kueri -- berkasnya tetap benar, tapi
    | permintaannya berhenti di batas waktu sebelum berkasnya jadi.
    |
    | Yang sudah dilepas (released_at terisi) sengaja diabaikan: voucher atau
    | top up yang ditolak sudah melepaskan dokumen ini, dan menyebutnya di
    | kolom "Nomor Other Payment" akan terbaca seolah-olah uangnya sudah
    | keluar lewat voucher itu.
    |--------------------------------------------------------------------------
    */
    private function petaDokumenTerhubung($data): array
    {
        $ids = collect($data)->pluck('id')->filter()->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        $peta = [];

        $voucher = DB::table('other_payment_sources as ops')
            ->join('other_payments as op', 'op.id', '=', 'ops.other_payment_id')
            ->whereIn('ops.source_id', $ids)
            ->where('ops.document_type', 'PETTY_CASH')
            ->whereNull('ops.released_at')
            ->whereNull('op.deleted_at')
            ->get(['ops.source_id', 'op.other_payment_number']);

        foreach ($voucher as $satu) {
            $peta[(int) $satu->source_id]['other_payment'][] = $satu->other_payment_number;
        }

        $topup = DB::table('petty_cash_topup_items as item')
            ->join('petty_cash_topups as topup', 'topup.id', '=', 'item.petty_cash_topup_id')
            ->whereIn('item.petty_cash_id', $ids)
            ->whereNull('item.released_at')
            ->whereNull('topup.deleted_at')
            ->get(['item.petty_cash_id', 'topup.topup_number']);

        foreach ($topup as $satu) {
            $peta[(int) $satu->petty_cash_id]['topup'][] = $satu->topup_number;
        }

        return $peta;
    }

    private function kueriDaftar(): \Illuminate\Database\Eloquent\Builder
    {
        return PettyCash::query()
            ->with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,nama,kode',
                'creator:id,name,username',
                'claimRequester:id,name',
                'receiver:id,name',
            ])
            ->withCount(['claimLinks as claim_count' => function ($q): void {
                $q->where(function ($w): void {
                    $w->whereNull('petty_cash_claims.released_at')
                        ->orWhereRaw(
                            'petty_cash_claims.released_at >= '
                            . 'coalesce(petty_cashes.rejected_at, petty_cashes.cancelled_at)',
                        );
                });
            }])

            /*
            | Jumlah bukti pengeluaran pada CLAIM-CLAIMNYA, bukan pada
            | dokumen ini.
            |
            | Dipakai satu hal saja: memutuskan apakah pertanyaan "gabungkan
            | lampiran?" perlu diajukan saat mencetak. Nol berarti tidak perlu
            | -- pertanyaan yang jawabannya cuma satu bukan pilihan, ia
            | hambatan, dan mencetak adalah aksi yang paling sering diulang
            | orang.
            |
            | Subkueri, bukan withCount: yang dihitung berada DUA tabel di
            | bawah dokumen ini (petty_cash_claims lalu claim_attachments),
            | dan withCount tidak menjangkau sejauh itu.
            |
            | Syarat released_at-nya sama persis dengan claim_count di atas.
            | Dua angka pada baris yang sama yang dihitung dengan aturan
            | berbeda akan berselisih, dan yang membacanya tidak punya cara
            | menebak mana yang benar.
            */
            ->addSelect([
                'claim_attachment_count' => ClaimAttachment::query()
                    ->selectRaw('count(*)')
                    ->join(
                        'petty_cash_claims',
                        'petty_cash_claims.claim_id',
                        '=',
                        'claim_attachments.claim_id',
                    )
                    ->whereColumn('petty_cash_claims.petty_cash_id', 'petty_cashes.id')
                    ->where(function ($w): void {
                        $w->whereNull('petty_cash_claims.released_at')
                            ->orWhereRaw(
                                'petty_cash_claims.released_at >= '
                                . 'coalesce(petty_cashes.rejected_at, petty_cashes.cancelled_at)',
                            );
                    }),
            ]);
    }

    /**
     * Baris daftar yang sudah diperbarui, untuk ditempelkan layar tanpa
     * memuat ulang seluruh daftarnya.
     *
     * Inilah yang membuat menyetujui beberapa dokumen berturut-turut tidak
     * lagi terputus. Memuat ulang seluruh halaman sesudah setiap tindakan
     * menggambar ulang tabelnya, memunculkan bilah pemuatan, dan
     * mengembalikan gulungan -- tepat ketika tangan orangnya sudah bergerak
     * ke baris berikutnya.
     *
     * Null bila barisnya tidak lagi terbaca -- layar menjawabnya dengan
     * memuat ulang daftar seperti dahulu.
     *
     * @return array<string, mixed>|null
     */
    private function barisTerbaru(PettyCash $dokumen, $user): ?array
    {
        $segar = $this->kueriDaftar()->whereKey($dokumen->id)->first();

        return $segar ? $this->baris($segar, $user) : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Detail
    |--------------------------------------------------------------------------
    */
    public function show(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash.view')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk melihat Petty Cash.',
            ], 403);
        }

        try {
            $dokumen = $this->findVisible($publicId, $request);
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
            'claimRequester:id,name',
            'submitter:id,name',
            'finalApprover:id,name',
            'receiver:id,name',
            'canceller:id,name',
            'rejecter:id,name',
            'approvals',
            'attachments',
            /*
            | displayClaimLinks, bukan activeClaimLinks: dokumen yang ditolak
            | atau dibatalkan sudah melepas seluruh claim-nya, dan dibaca
            | lewat yang aktif ia akan tampil memuat nol claim -- menghapus
            | satu-satunya jawaban atas pertanyaan "apa yang ditolak".
            */
            'displayClaimLinks.claim.creator:id,name,username',
            'displayClaimLinks.claim.departmentData:id,nama,kode',
            'displayClaimLinks.claim.items:id,claim_id,date,description,amount,transaction_category_id',
            'displayClaimLinks.claim.items.transactionCategory:id,name',
            'displayClaimLinks.claim.transactionCategory:id,name',
        ]);

        /*
        | Plafon hanya diambil bila memang boleh dilihat. Pemohon melihat
        | dokumennya sendiri di sini, dan isi kas kecil cabangnya bukan
        | bagian dari dokumen itu.
        */
        $plafon = $this->kelayakan->canViewBalance($user)
            ? $this->kelayakan->ceilingForBranch((int) $dokumen->branch)
            : null;

        return response()->json([
            'success' => true,
            'data' => $this->baris($dokumen, $user) + [
                'notes' => $dokumen->notes,
                'receipt_notes' => $dokumen->receipt_notes,
                'cancellation_notes' => $dokumen->cancellation_notes,
                'rejection_notes' => $dokumen->rejection_notes,

                'claims' => $dokumen->displayClaimLinks->map(fn ($link) => [
                    'claim_id' => $link->claim_id,

                    /*
                    | Sudah dilepas: claim ini bebas dipakai formulir lain.
                    | Dikirim supaya layarnya bisa mengatakannya, bukan
                    | membiarkan orang menyangka claim-nya ikut mati bersama
                    | dokumen yang ditolak.
                    */
                    'released' => $link->released_at !== null,
                    'public_id' => $link->claim?->encrypted_id,
                    'claim_number' => $link->claim?->claim_number,
                    'date' => $link->claim?->date?->toDateString(),
                    'subject' => $link->claim?->subject,
                    /* KODE department, bukan nama lengkapnya -- lihat eligibleClaims(). */
                    'department' => $link->claim?->departmentData?->kode
                        ?: $link->claim?->departmentData?->nama,
                    'requester' => $link->claim?->creator?->name,

                    /*
                    | Dua angka, sengaja ditampilkan berdampingan: nominal yang
                    | dibekukan formulir ini, dan nominal claim-nya sekarang.
                    | Keduanya harus sama -- kalau berbeda, itu tanda ada yang
                    | perlu diperiksa, dan menyembunyikannya tidak membantu.
                    */
                    'amount' => (float) $link->amount,
                    'claim_amount_now' => (float) ($link->claim?->total_amount ?? 0),

                    'status' => $link->claim?->status,

                    /*
                    | Rincian itemnya, bentuknya sama persis dengan yang
                    | dikirim eligibleClaims() -- lihat keterangan di sana.
                    |
                    | Claim yang tertaut sudah terhapus mengembalikan daftar
                    | kosong, bukan menggagalkan seluruh detailnya: satu
                    | tautan yang menggantung tidak boleh menutup dokumen
                    | yang isinya masih bisa dibaca.
                    */
                    'items' => ($link->claim?->items ?? collect())
                        ->sortBy([['date', 'asc'], ['id', 'asc']])
                        ->map(fn ($item) => [
                            'id' => (int) $item->id,
                            'date' => $item->date?->toDateString(),
                            'description' => $item->description,
                            'amount' => (float) $item->amount,
                            'category' => $item->transactionCategory?->name
                                ?: $link->claim?->transactionCategory?->name,
                        ])
                        ->values(),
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

                'ceiling' => $plafon ? [
                    'ceiling_amount' => (float) $plafon->ceiling_amount,
                    'claim_threshold' => (float) $plafon->claim_threshold,
                    'balance' => $this->ledger->balance($plafon->id),
                ] : null,

                'revision_count' => (int) $dokumen->revision_count,
                'revisions' => app(DocumentRevisionService::class)->riwayat($dokumen),
                'revision_open' => ($terbuka = $dokumen->openRevision())
                    ? app(DocumentRevisionService::class)->sajikan($terbuka)
                    : null,
            ],
        ], 200);
    }

    /*
    |--------------------------------------------------------------------------
    | Kas kecil yang saya pegang
    |--------------------------------------------------------------------------
    | Dipakai panel di dashboard, dan inilah yang memunculkan peringatan saldo
    | menipis di hadapan ADH.
    |
    | Peringatannya juga dikirim sebagai notifikasi harian, tetapi notifikasi
    | bisa terlewat begitu ada yang lain menumpuk di atasnya. Panel ini tidak
    | bisa terlewat: ia ada di halaman yang dibuka ADH setiap pagi, dan ia
    | hilang sendiri begitu saldonya sudah di atas ambang.
    |
    | GERBANGNYA petty_cash.view_balance, bukan izin membuat formulir. Sejak
    | pemohon yang mengajukan petty cash, izin membuat dipegang hampir semua
    | orang di cabang -- dan isi kas kecil cabang bukan angka yang boleh
    | dibaca hampir semua orang.
    |
    | Yang tidak boleh melihatnya dijawab daftar kosong, bukan 403. Panel ini
    | bagian halaman yang BOLEH tidak ada, bukan halaman tersendiri: 403 di
    | sini akan memunculkan pesan galat merah di atas daftar petty cash yang
    | sebenarnya berhasil dimuat.
    |--------------------------------------------------------------------------
    */
    public function myCeilings(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$this->kelayakan->canViewBalance($user)) {
            return response()->json([
                'success' => true,
                'data' => [],
                'meta' => ['can_view_balance' => false],
            ], 200);
        }

        $branchIds = $this->kelayakan->balanceBranchIds($user);

        if ($branchIds->isEmpty()) {
            return response()->json([
                'success' => true,
                'data' => [],
                'meta' => ['can_view_balance' => true],
            ], 200);
        }

        $plafon = PettyCashCeiling::query()
            ->with('branchData:id,nama_cabang,inisial_cabang')
            ->whereIn('branch_id', $branchIds->all())
            ->where('is_active', true)
            ->orderBy('branch_id')
            ->get();

        $saldo = $this->ledger->balances(
            $plafon->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );

        /*
        | Top up yang sedang berjalan ikut dikirim. Tanpa itu, ADH yang sudah
        | mengajukan top up kemarin akan melihat peringatan yang sama hari ini
        | dan mengira pengajuannya tidak tercatat.
        */
        $topupBerjalan = \App\Models\PettyCashTopup::query()
            ->whereIn('petty_cash_ceiling_id', $plafon->pluck('id')->all())
            ->whereIn('status', ['DRAFT', 'IN PROGRESS'])
            ->get()
            ->keyBy('petty_cash_ceiling_id');

        return response()->json([
            'success' => true,
            'data' => $plafon->map(function (PettyCashCeiling $row) use ($saldo, $topupBerjalan) {
                $s = $saldo[$row->id] ?? 0.0;
                $berjalan = $topupBerjalan->get($row->id);

                /*
                | Dihitung SEKALI di sini, lalu dipakai dua kali: sebagai
                | angka tersedia dan sebagai rinciannya. Memanggil
                | saldoTersedia() di samping danaTertahan() berarti dua
                | pembacaan basis data yang bisa menjawab berbeda bila ada
                | dokumen yang berubah status di antara keduanya -- dan
                | selisih yang tidak bisa dijelaskan itu persis yang membuat
                | orang berhenti percaya pada ketiga angkanya.
                */
                $tertahan = $this->pettyCash->danaTertahan($row);

                return [
                    'public_id' => $row->encrypted_id,
                    'branch_id' => (int) $row->branch_id,
                    'branch' => $row->branchData?->nama_cabang,
                    'ceiling_amount' => (float) $row->ceiling_amount,
                    'balance' => $s,
                    'claim_threshold' => (float) $row->claim_threshold,
                    'warning_percentage' => (int) $row->warning_percentage,
                    'warning_threshold' => $row->warningThreshold(),
                    'below_warning' => $s < $row->warningThreshold(),
                    'topup_amount' => max(0.0, (float) $row->ceiling_amount - $s),

                    'running_topup' => $berjalan ? [
                        'topup_number' => $berjalan->topup_number,
                        'status' => $berjalan->status,
                        'amount' => (float) $berjalan->amount,
                    ] : null,

                    /*
                    | Saldo yang benar-benar bisa dipakai pengajuan baru:
                    | saldo buku dikurangi dokumen yang sedang berjalan.
                    | Itulah angka yang menentukan pengajuan berikutnya
                    | lolos atau tertahan, dan karena itu angka yang
                    | sebenarnya dicari pemegang kas kecil.
                    */
                    'available' => $s - $tertahan['amount'],

                    /*
                    | Rinciannya ikut, bukan hanya jumlahnya. "Rp 250.000
                    | tertahan" menimbulkan pertanyaan "oleh dokumen mana",
                    | dan jawabannya sudah ada di tangan.
                    */
                    'held' => $tertahan['amount'],
                    'held_count' => $tertahan['count'],
                    'held_documents' => $tertahan['documents'],

                    /* Berapa claim kecil yang sudah menunggu dibayar di cabang itu. */
                    'pending_claims' => $this->kelayakan
                        ->eligibleClaims((int) $row->branch_id)
                        ->count(),
                ];
            })->values(),
            'meta' => ['can_view_balance' => true],
        ], 200);
    }

    /**
     * Riwayat mutasi sebuah kas kecil, untuk yang memegangnya.
     *
     * BUKUNYA SUDAH ADA SEJAK AWAL, tapi selama ini hanya bisa dibuka dari
     * Master Plafon Petty Cash -- di balik izin master_petty_cash_ceiling.view
     * yang justru TIDAK dipegang ADH cabang. Akibatnya orang yang memegang
     * uangnya adalah satu-satunya orang yang tidak bisa melihat ke mana
     * uangnya pergi: ia melihat saldo berubah, tanpa satu baris penjelasan.
     *
     * Izinnya petty_cash.view_balance -- izin yang sama dengan panel saldo di
     * atasnya. Siapa yang boleh melihat angkanya, boleh melihat asal angka
     * itu; saldo tanpa riwayat hanya bisa dipercaya atau tidak dipercaya,
     * tidak bisa diperiksa.
     *
     * Cabangnya dibatasi balanceBranchIds(), jadi memasukkan public_id plafon
     * cabang lain tetap menjawab "tidak ditemukan".
     */
    public function ceilingLedger(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$this->kelayakan->canViewBalance($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk melihat saldo kas kecil.',
            ], 403);
        }

        $validated = $request->validate($this->aturanPenyaringMutasi([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]));

        try {
            $plafon = $this->plafonSaldoTerlihat($publicId, $user);
        } catch (DecryptException) {
            return $this->tidakDitemukan();
        }

        if (!$plafon) {
            return $this->tidakDitemukan();
        }

        $kueri = $plafon->ledgers()->with('creator:id,name');

        $this->terapkanPenyaringMutasi($kueri, $validated);

        $halaman = $kueri
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 5);

        /*
        | Nomor dokumennya dikumpulkan sekali untuk seluruh halaman. Lihat
        | PettyCashLedgerService::referenceNumbers().
        */
        $nomor = $this->ledger->referenceNumbers($halaman->getCollection());

        return response()->json([
            'success' => true,
            'data' => $halaman->through(fn ($m) => [
                'id' => (int) $m->id,
                'entry_type' => $m->entry_type,
                'amount' => (float) $m->amount,
                'balance_after' => (float) $m->balance_after,
                'reference_type' => $m->reference_type,
                'reference_id' => $m->reference_id,
                'reference_number' => $nomor[$m->reference_type . '#' . $m->reference_id] ?? null,
                'notes' => $m->notes,
                'created_by' => $m->creator?->name,
                'created_at' => $m->created_at,
            ]),
            'meta' => [
                'branch' => $plafon->branchData?->nama_cabang,
                'ceiling_amount' => (float) $plafon->ceiling_amount,
                'balance' => $this->ledger->balance($plafon->id),
                'from' => $halaman->firstItem() ?? 0,
            ],
        ], 200);
    }

    /**
     * Plafon yang saldonya boleh dilihat akun ini, atau null.
     *
     * Dipakai bersama ceilingLedger() dan exportCeilingLedger() supaya
     * keduanya menjawab "tidak ditemukan" pada plafon yang sama persis.
     * Disalin ke keduanya, batas cabangnya akan berpisah jalan pada
     * suntingan berikutnya -- dan yang berpisah di sini adalah batas siapa
     * boleh melihat uang cabang mana.
     *
     * @throws DecryptException
     */
    private function plafonSaldoTerlihat(string $publicId, $user): ?PettyCashCeiling
    {
        $plafon = PettyCashCeiling::query()
            ->with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
            ])
            ->whereKey(Crypt::decryptString($publicId))
            ->first();

        if (!$plafon) {
            return null;
        }

        $cabangBoleh = $this->kelayakan->balanceBranchIds($user);

        return $cabangBoleh->contains((int) $plafon->branch_id) ? $plafon : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Aturan dan penerapan saringan buku mutasi
    |--------------------------------------------------------------------------
    | Kembar dengan yang ada di PettyCashCeilingController: dua endpoint
    | membaca satu buku yang sama, dan keduanya harus menyaringnya dengan
    | cara yang sama. Dipakai bersama ceilingLedger() dan
    | exportCeilingLedger(), bukan disalin ke keduanya.
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<string, mixed>  $tambahan
     * @return array<string, mixed>
     */
    private function aturanPenyaringMutasi(array $tambahan = []): array
    {
        return array_merge([
            'entry_type' => ['nullable', 'string', 'max:30'],
        ], $tambahan);
    }

    /**
     * Jenisnya diterima APA ADANYA, tidak dicocokkan ke daftar yang dikenal.
     *
     * Jenis yang kelak dicabut dari kode tetap punya barisnya di buku mutasi,
     * dan menolak kodenya di saringan berarti baris itu tidak bisa dicari
     * siapa pun lagi.
     *
     * @param  array<string, mixed>  $validated
     */
    private function terapkanPenyaringMutasi($kueri, array $validated): void
    {
        if (! empty($validated['entry_type'])) {
            $kueri->where('entry_type', strtoupper(trim((string) $validated['entry_type'])));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel buku mutasi, dari panel saldo
    |--------------------------------------------------------------------------
    | Berkasnya sama persis dengan yang diterbitkan layar Master Plafon --
    | kelas export dan berkas lang yang sama. Yang berbeda hanya pintunya:
    | di sini gerbangnya petty_cash.view_balance + petty_cash.export_balance
    | dan batas cabangnya balanceBranchIds(), di sana izin master.
    |
    | Sengaja TIDAK menumpang izin master. Panel saldo ada justru karena ADH
    | cabang tidak memegang izin master mana pun; menuntutnya di sini berarti
    | orang yang memegang uangnya tidak bisa membawa keluar bukunya sendiri.
    |
    | TIDAK BERHALAMAN: berkasnya memuat seluruh mutasi yang lolos saringan.
    |--------------------------------------------------------------------------
    */
    public function exportCeilingLedger(string $publicId, Request $request)
    {
        try {
            $user = $request->user();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_ceiling_messages.export.forbidden_view'),
                ], 401);
            }

            /*
            | Bahasa judul kolomnya mengikuti layar yang memintanya. setLocale()
            | memang dipakai di sini -- judul kolom dibentuk kelas export yang
            | dipanggil Maatwebsite jauh di luar jangkauan controller.
            */
            $bahasa = strtolower(trim((string) $request->query('lang', 'id')));

            if (! in_array($bahasa, ['id', 'en'], true)) {
                $bahasa = 'id';
            }

            app()->setLocale($bahasa);

            /*
            | DUA GERBANG, dan keduanya wajib. Izin melihat saldo lebih dulu,
            | syarat yang sama persis dengan ceilingLedger(): tanpa ia, akun
            | yang memegang izin export tetapi tidak boleh melihat saldo tetap
            | menerima berkasnya.
            */
            if (! $this->kelayakan->canViewBalance($user)) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_ceiling_messages.export.forbidden_view'),
                ], 403);
            }

            if (! $user->hasPermission('petty_cash.export_balance')) {
                return response()->json([
                    'success' => false,
                    'message' => __('petty_cash_ceiling_messages.export.forbidden'),
                ], 403);
            }

            /* Aturannya SAMA PERSIS dengan ceilingLedger(), tanpa per_page dan page. */
            $validated = $request->validate($this->aturanPenyaringMutasi([
                'lang' => ['nullable', 'string', 'max:5'],
            ]));

            try {
                $plafon = $this->plafonSaldoTerlihat($publicId, $user);
            } catch (DecryptException) {
                return $this->tidakDitemukan();
            }

            if (!$plafon) {
                return $this->tidakDitemukan();
            }

            $kueri = $plafon->ledgers()->with('creator:id,name');

            $this->terapkanPenyaringMutasi($kueri, $validated);

            $mutasi = $kueri->orderByDesc('id')->get();

            /*
            | Nomor dokumen di balik tiap baris, satu kueri untuk seluruhnya.
            | Lihat PettyCashLedgerService::referenceNumbers().
            */
            $nomor = $this->ledger->referenceNumbers($mutasi);

            $baris = $mutasi->map(fn ($m) => (object) [
                'entry_type' => $m->entry_type,
                'amount' => (float) $m->amount,
                'balance_after' => (float) $m->balance_after,
                'reference_type' => $m->reference_type,
                'reference_id' => $m->reference_id,
                'notes' => $m->notes,
                'created_by' => $m->creator?->name,
                'created_at' => $m->created_at,
            ]);

            $namaBerkas = __('petty_cash_ceiling_messages.export.filename')
                . '_' . now()->format('Ymd_His')
                . '.xlsx';

            return Excel::download(
                new PettyCashCeilingLedgerExport($plafon, $baris, $nomor),
                $namaBerkas,
            );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[PETTY CASH] Export buku mutasi error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request' => $request->all(),
                'user_id' => $request->user()?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => __('petty_cash_ceiling_messages.export.failed'),
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Cabang tempat saya boleh mengajukan
    |--------------------------------------------------------------------------
    | Dipakai formulir untuk mengisi pilihan cabangnya.
    |
    | TERPISAH dari my-ceilings, dan itu bukan pengulangan. Keduanya menjawab
    | pertanyaan yang berbeda untuk orang yang berbeda: my-ceilings membawa
    | saldo untuk pemegang kas kecil, yang ini hanya membawa nama cabang dan
    | ambang nominalnya untuk pemohon. Digabung, satu endpoint akan membawa
    | saldo kepada orang yang tidak boleh melihatnya -- dan kebocoran seperti
    | itu tidak terlihat di layar, hanya di jawaban JSON-nya.
    |--------------------------------------------------------------------------
    */
    public function myBranches(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash.create')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk membuat Petty Cash.',
            ], 403);
        }

        $plafon = PettyCashCeiling::query()
            ->with('branchData:id,nama_cabang,inisial_cabang')
            ->whereIn('branch_id', $this->kelayakan->createBranchIds($user)->all())
            ->where('is_active', true)
            ->orderBy('branch_id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $plafon->map(fn (PettyCashCeiling $row) => [
                'branch_id' => (int) $row->branch_id,
                'branch' => $row->branchData?->nama_cabang,

                /*
                | Ambang nominal per claim ikut, saldonya TIDAK.
                |
                | Ambang itu aturan yang berlaku pada claim-nya sendiri --
                | pemohon memang perlu tahu claim sebesar apa yang lewat kas
                | kecil. Saldo kas cabang bukan urusannya.
                */
                'claim_threshold' => (float) $row->claim_threshold,
            ])->values(),
        ], 200);
    }

    /*
    |--------------------------------------------------------------------------
    | Claim yang siap dibayar
    |--------------------------------------------------------------------------
    | Dipakai formulir saat memilih claim. Terpisah dari index claim biasa
    | karena syaratnya berbeda -- bukan sekadar "claim yang terlihat".
    |
    | YANG DITAWARKAN DIBATASI SCOPE petty_cash.create. Claim sendiri selalu;
    | claim orang lain hanya bila scope-nya mencakup department atau cabang,
    | DAN pemohonnya bukan role level 1 atau 2 -- jajaran staf sampai supervisor
    | wajib mengajukan sendiri karena uangnya nanti ia sendiri yang menyatakan
    | sudah diterima.
    |
    | Bukan penyaring kenyamanan: penerimaan uang tidak menuntut permission
    | apa pun, hanya kepemilikan dokumennya. Jadi apa pun yang muncul di
    | daftar ini adalah uang yang boleh ditarik lewat dokumen pemintanya.
    |
    | Penyaringnya ADA JUGA di PettyCashService::assertClaimLayak(), dan
    | memang harus ada di dua tempat: yang ini menentukan apa yang terlihat,
    | yang di sana menolak apa yang terkirim.
    |--------------------------------------------------------------------------
    */
    public function eligibleClaims(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash.create')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk membuat Petty Cash.',
            ], 403);
        }

        $validated = $request->validate([
            /*
            | Cabangnya BOLEH tidak disebut.
            |
            | Tanpa cabang, yang dikembalikan claim dari SELURUH cabang
            | tempat akun ini boleh mengajukan. Itu yang membuat PIC lintas
            | cabang bisa memilih PEMOHONNYA lebih dulu, lalu cabangnya
            | mengikuti orang yang ia pilih -- bukan sebaliknya.
            |
            | Dokumennya tetap satu cabang. Yang menentukan pemohon yang
            | dipilih, dan syncClaims() tetap menolak campuran cabang,
            | pemohon, maupun department. Keluasan di sini hanya soal APA
            | YANG DITAWARKAN, bukan apa yang boleh tersimpan.
            */
            'branch' => ['nullable', 'integer'],
            'petty_cash_id' => ['nullable', 'string'],
        ]);

        $diminta = ($validated['branch'] ?? null) !== null
            ? (int) $validated['branch']
            : null;

        if ($diminta !== null && !$this->kelayakan->canCreateIn($user, $diminta)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak bisa mengajukan Petty Cash di cabang tersebut.',
            ], 403);
        }

        /*
        | Cabang yang diminta dihormati apa adanya. Kalau tidak diminta,
        | yang dipakai seluruh cabang tempat akun ini boleh mengajukan --
        | daftar yang sama dengan yang dipakai myBranches().
        */
        $branchIds = $diminta !== null
            ? [$diminta]
            : $this->kelayakan->createBranchIds($user)
                ->map(fn ($x): int => (int) $x)
                ->values()
                ->all();

        /*
        | Claim yang sudah ada di formulir yang sedang disunting tetap
        | ditawarkan -- kalau tidak, membuka formulir untuk diubah akan
        | memperlihatkan isinya sendiri sebagai tidak tersedia.
        */
        $kecuali = [];

        if (!empty($validated['petty_cash_id'])) {
            try {
                $id = (int) Crypt::decryptString($validated['petty_cash_id']);

                $kecuali = DB::table('petty_cash_claims')
                    ->where('petty_cash_id', $id)
                    ->whereNull('released_at')
                    ->pluck('claim_id')
                    ->map(fn ($x): int => (int) $x)
                    ->all();
            } catch (DecryptException) {
                $kecuali = [];
            }
        }

        $bolehLihatSaldo = $this->kelayakan->canViewBalance($user);

        $daftar = collect();
        $perCabang = [];

        foreach ($branchIds as $branchId) {
            $plafon = $this->kelayakan->ceilingForBranch($branchId);

            /*
            | Cabang tanpa plafon hidup DILEWATI, tidak dilaporkan kosong.
            | Menawarkannya hanya menghasilkan penolakan server sesudah
            | formulirnya terlanjur terisi.
            */
            if (!$plafon) {
                continue;
            }

            $namaCabang = $plafon->branchData?->nama_cabang;

            /*
            | Dihitung sekali per cabang, bukan di dalam susunan meta: di
            | sana ia berdiri di tiga baris dan akan berjalan tiga kali.
            */
            $tertahan = $bolehLihatSaldo
                ? $this->pettyCash->danaTertahan($plafon)
                : [];

            /*
            | Keadaan kas kecilnya PER CABANG.
            |
            | Ambang per claim, saldo, dan dana tertahan berbeda di tiap
            | cabang. Mengirim satu angka saja untuk daftar yang memuat dua
            | cabang berarti layar menahan pilihan memakai ambang cabang
            | yang salah -- dan ia tidak punya cara mengetahuinya.
            |
            | Saldo HANYA bagi yang boleh melihatnya, dan tidak dikirim
            | sebagai nol bagi yang tidak: nol akan terbaca formulirnya
            | sebagai "kas kecilnya kosong" dan menahan setiap pilihan.
            */
            $perCabang[] = [
                'branch_id' => $branchId,
                'branch' => $namaCabang,
                'claim_threshold' => (float) $plafon->claim_threshold,
                'can_view_balance' => $bolehLihatSaldo,
                'balance' => $bolehLihatSaldo ? $this->ledger->balance($plafon->id) : null,
                'available' => $bolehLihatSaldo ? $this->pettyCash->saldoTersedia($plafon) : null,
                'held' => $tertahan['amount'] ?? null,
                'held_count' => $tertahan['count'] ?? null,
                'held_documents' => $tertahan['documents'] ?? null,
                'ceiling_amount' => $bolehLihatSaldo ? (float) $plafon->ceiling_amount : null,
            ];

            $daftar = $daftar->concat(
                $this->kelayakan
                    ->eligibleClaims($branchId, $kecuali, $user)
                    ->map(fn (Claim $c): array => $this->barisClaimLayak($c, $branchId, $namaCabang)),
            );
        }

        /*
        | Meta satu cabang DIPERTAHANKAN di puncak jawaban.
        |
        | Pemanggil lama -- formulir yang memang sudah menyebut cabangnya,
        | dan mode ubah yang cabangnya terkunci -- membaca
        | meta.claim_threshold dan meta.available dari sana. Memindahkannya
        | ke dalam branches saja akan mematikan keduanya tanpa satu pun
        | galat yang terlihat.
        |
        | Diisi hanya bila cabangnya memang tunggal. Pada daftar lintas
        | cabang ia null dengan sengaja: satu angka di sana akan terbaca
        | sebagai berlaku untuk seluruh daftar, dan itu tidak benar.
        */
        $tunggal = count($perCabang) === 1 ? $perCabang[0] : null;

        return response()->json([
            'success' => true,
            'data' => $daftar->values(),
            'meta' => [
                'claim_threshold' => $tunggal['claim_threshold'] ?? null,

                /*
                | Batas total satu dokumen. Dikirim untuk SEMUA ORANG,
                | tidak dibatasi can_view_balance seperti angka saldo:
                | ini aturan, bukan isi kas. Pemohon yang tidak boleh
                | melihat saldo tetap harus tahu kenapa claim berikutnya
                | tidak bisa ia centang.
                |
                | Juga tidak per cabang: angkanya satu untuk semuanya.
                */
                'max_document_total' => (float) config('petty_cash.max_document_total'),

                /*
                | Cakupan claim yang berlaku bagi pemintanya: OWN,
                | DEPARTMENT, atau BRANCH. Dipakai layar untuk memilih
                | kalimat keterangannya -- "hanya claim milik Anda" keliru
                | bagi PIC yang memang boleh mewakilkan, dan keterangan
                | yang keliru lebih buruk daripada tidak ada keterangan.
                */
                'claim_scope' => $this->kelayakan->claimScope($user),

                'can_view_balance' => $bolehLihatSaldo,
                'balance' => $tunggal['balance'] ?? null,
                'available' => $tunggal['available'] ?? null,
                'held' => $tunggal['held'] ?? null,
                'held_count' => $tunggal['held_count'] ?? null,
                'held_documents' => $tunggal['held_documents'] ?? null,
                'ceiling_amount' => $tunggal['ceiling_amount'] ?? null,

                /*
                | Keadaan tiap cabang, supaya layar bisa memakai angka
                | cabang yang benar begitu pemohonnya dipilih.
                */
                'branches' => $perCabang,
            ],
        ], 200);
    }

    /**
     * Satu baris claim yang layak dibayar kas kecil.
     *
     * Dipisahkan dari eligibleClaims() sejak daftarnya bisa memuat lebih
     * dari satu cabang: susunannya harus sama persis untuk setiap cabang,
     * dan menuliskannya dua kali adalah cara paling mudah membuatnya beda.
     *
     * @return array<string, mixed>
     */
    private function barisClaimLayak(Claim $c, int $branchId, ?string $namaCabang): array
    {
        return [
            /*
            | Cabangnya IKUT di tiap baris.
            |
            | Layar memakainya untuk menurunkan cabang dokumen dari pemohon
            | yang dipilih, dan untuk membedakan dua orang bernama sama di
            | cabang berbeda. Idnya yang menentukan, namanya untuk dibaca.
            */
            'branch_id' => $branchId,
            'branch' => $namaCabang,

            'id' => $c->id,
            'public_id' => $c->encrypted_id,
            'claim_number' => $c->claim_number,
            'date' => $c->date?->toDateString(),
            'subject' => $c->subject,
            /*
            | KODE department, bukan nama lengkapnya.
            |
            | Kolom ini duduk di dalam tabel pilihan claim yang sudah
            | berkolom tujuh. Nama selengkap "Human Resource Development"
            | membungkus menjadi tiga baris dan menaikkan tinggi seluruh
            | barisnya, sehingga yang memilih puluhan claim menggulung
            | jauh lebih panjang demi keterangan yang sudah ia kenali
            | dari tiga huruf.
            |
            | Jatuh ke namanya bila kodenya kosong: kolom kosong tidak
            | menjawab apa pun, sedangkan nama panjang setidaknya
            | menjawab.
            */
            'department' => $c->departmentData?->kode ?: $c->departmentData?->nama,

            /*
            | Id-nya ikut, bukan hanya kodenya: layar memakai ini untuk
            | menahan pencampuran department sebelum orangnya menekan
            | Simpan. Menyaring dengan kode berarti menyamakan dua
            | department berkode sama -- dan kode department tidak
            | dijamin unik oleh apa pun.
            */
            'department_id' => (int) $c->department_id,
            'requester' => $c->creator?->name,
            'requester_id' => (int) $c->created_by,
            'amount' => (float) $c->total_amount,

            /*
            | Rincian itemnya, supaya yang sedang memilih nomor claim bisa
            | langsung membaca isinya tanpa membuka dokumen lain.
            |
            | Diurutkan tanggal lalu id -- urutan yang sama dengan layar
            | Claim, supaya baris ketiga di sini adalah baris ketiga di
            | sana juga.
            */
            'items' => $c->items
                ->sortBy([['date', 'asc'], ['id', 'asc']])
                ->map(fn ($item) => [
                    'id' => (int) $item->id,
                    'date' => $item->date?->toDateString(),
                    'description' => $item->description,
                    'amount' => (float) $item->amount,

                    /*
                    | Jatuh ke keterangan header bila barisnya tidak
                    | punya sendiri -- lihat ClaimItem::transactionCategory().
                    */
                    'category' => $item->transactionCategory?->name
                        ?: $c->transactionCategory?->name,
                ])
                ->values(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Simpan
    |--------------------------------------------------------------------------
    */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash.create')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk membuat Petty Cash.',
            ], 403);
        }

        $validated = $request->validate($this->aturan());

        $branchId = (int) $validated['branch'];

        if (!$this->kelayakan->canCreateIn($user, $branchId)) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak bisa mengajukan Petty Cash di cabang tersebut.',
            ], 403);
        }

        $plafon = $this->kelayakan->ceilingForBranch($branchId);

        if (!$plafon) {
            return response()->json([
                'success' => false,
                'message' => 'Cabang tersebut belum punya plafon petty cash yang aktif.',
            ], 422);
        }

        DB::beginTransaction();

        try {
            $dokumen = PettyCash::create([
                'petty_cash_number' => app(PettyCashNumberService::class)
                    ->generateDraftNumber(PettyCash::class),
                'date' => $validated['date'],
                'subject' => $this->bersihkan($validated['subject']),
                'branch' => (string) $branchId,

                /*
                | department_id SENGAJA TIDAK DIISI DI SINI.
                |
                | Pemiliknya syncClaims(), yang berjalan beberapa baris di
                | bawah dalam transaksi yang sama, dan yang mengambilnya dari
                | claim-claim yang dipilih. Mengisinya lebih dulu di sini --
                | dahulu dari plafon, yang selalu Finance -- berarti satu
                | kolom punya dua penulis, dan yang kedua menimpa yang pertama
                | pada setiap penyimpanan. Dua penulis adalah dua tempat yang
                | bisa menjauh diam-diam.
                |
                | Kolomnya nullable, dan jeda kosongnya tidak pernah terlihat
                | siapa pun: bila syncClaims gagal, seluruh transaksinya batal.
                */

                'petty_cash_ceiling_id' => $plafon->id,
                'total_amount' => 0,
                'notes' => $this->bersihkan($validated['notes'] ?? null),
                'status' => PettyCash::STATUS_DRAFT,
                'created_by' => $user->id,
            ]);

            $this->pettyCash->syncClaims($dokumen, $validated['claim_ids'], $user);

            DB::commit();

            $dokumen->refresh();

            return response()->json([
                'success' => true,
                'message' => 'Petty Cash berhasil dibuat.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'petty_cash_number' => $dokumen->petty_cash_number,
                    'total_amount' => (float) $dokumen->total_amount,
                ],
            ], 201);
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('store', $e);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ubah
    |--------------------------------------------------------------------------
    */
    public function update(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash.update')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengubah Petty Cash.',
            ], 403);
        }

        $validated = $request->validate($this->aturan(ubah: true));

        DB::beginTransaction();

        try {
            $dokumen = PettyCash::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash.update')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            $statusSaatIni = strtoupper((string) $dokumen->status);

            /*
            | Dua status yang boleh diubah: draft, dan dokumen yang
            | dikembalikan approver. Yang kedua justru HARUS bisa -- itulah
            | gunanya dikembalikan.
            */
            if (!in_array($statusSaatIni, [
                PettyCash::STATUS_DRAFT,
                PettyCash::STATUS_NEED_REVISION,
            ], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Hanya Petty Cash berstatus draft atau yang dikembalikan untuk revisi yang dapat diubah.',
                ], 422);
            }

            $dokumen->update([
                'date' => $validated['date'],
                'subject' => $this->bersihkan($validated['subject']),
                'notes' => $this->bersihkan($validated['notes'] ?? null),
                'updated_by' => $user->id,
            ]);

            $this->pettyCash->syncClaims($dokumen, $validated['claim_ids'], $user);

            /*
            | Yang mengembalikan dikabari bahwa dokumennya SEDANG dikerjakan,
            | dan hanya sekali -- tandaiDirevisi() menjawab true cuma pada
            | penyimpanan pertama. Tanpa pembatasan itu, approver yang
            | menunggu akan dikabari setiap kali pemohon menekan Simpan.
            */
            $barusanDitandai = $statusSaatIni === PettyCash::STATUS_NEED_REVISION
                && app(DocumentRevisionService::class)->tandaiDirevisi($dokumen);

            $revisiDikerjakan = $barusanDitandai ? $dokumen->openRevision() : null;

            DB::commit();

            $dokumen->refresh();

            if ($revisiDikerjakan) {
                try {
                    app(RevisionNotifier::class)->sedangDirevisi($dokumen, $revisiDikerjakan);
                } catch (\Throwable $notifyError) {
                    Log::error('[Petty Cash] Notifikasi revisi dikerjakan gagal', [
                        'petty_cash_id' => $dokumen->id,
                        'message' => $notifyError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Petty Cash berhasil diperbarui.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'total_amount' => (float) $dokumen->total_amount,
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

            return $this->gagal('update', $e);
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

        if (!$user || !$user->hasPermission('petty_cash.delete')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk menghapus Petty Cash.',
            ], 403);
        }

        DB::beginTransaction();

        try {
            $dokumen = PettyCash::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash.delete')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            if (strtoupper((string) $dokumen->status) !== PettyCash::STATUS_DRAFT) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Hanya Petty Cash berstatus draft yang dapat dihapus.',
                ], 422);
            }

            /*
            | Pasangan claimnya dilepas lebih dulu. Tanpa ini, claim-claimnya
            | akan tetap terikat formulir yang sudah tidak ada dan tidak bisa
            | dipakai formulir mana pun -- terkunci tanpa sebab yang terlihat.
            */
            $this->pettyCash->releaseClaims($dokumen);

            $dokumen->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Petty Cash berhasil dihapus.',
            ], 200);
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('destroy', $e);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ajukan
    |--------------------------------------------------------------------------
    */
    public function submit(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash.submit')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengajukan Petty Cash.',
            ], 403);
        }

        DB::beginTransaction();

        try {
            $dokumen = PettyCash::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash.submit')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            $statusSaatIni = strtoupper((string) $dokumen->status);
            $pengajuanUlang = $statusSaatIni === PettyCash::STATUS_NEED_REVISION;

            if (!in_array($statusSaatIni, [
                PettyCash::STATUS_DRAFT,
                PettyCash::STATUS_NEED_REVISION,
            ], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Hanya Petty Cash berstatus draft atau yang dikembalikan untuk revisi yang dapat diajukan.',
                ], 422);
            }

            /*
            | Isinya diperiksa ulang saat diajukan, bukan hanya saat disimpan.
            |
            | Di antara disimpan dan diajukan, claim di dalamnya bisa berubah
            | -- dibatalkan, ditarik penerimaannya, atau nominalnya dibetulkan.
            | Memeriksa ulang di sini memastikan yang diajukan adalah keadaan
            | sekarang, bukan keadaan saat draft dibuat.
            */
            $this->pettyCash->syncClaims(
                $dokumen,
                $dokumen->activeClaimLinks()->pluck('claim_id')->all(),
                $user,
            );

            $dokumen->refresh();

            /*
            | PENAHAN SALDO, dan tempatnya memang di sini.
            |
            | Diperiksa SESUDAH isinya disegarkan, karena totalnya baru pasti
            | setelah itu. Dan diperiksa saat mengajukan, bukan saat
            | menyimpan: draft yang saldonya belum cukup masih sah disiapkan
            | hari ini dan diajukan besok sesudah kas kecilnya diisi kembali.
            |
            | Angka saldonya tidak ikut di pesan penolakan bagi pemohon --
            | lihat PettyCashService::pesanSaldoKurang().
            */
            $cukup = $this->pettyCash->cukupUntukPengajuan($dokumen, $user);

            if (!$cukup['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $cukup['message'],
                ], 422);
            }

            /*
            | Revisinya ditutup: potret sesudahnya dan daftar perubahannya
            | dihitung SEKARANG -- sesudah claim-nya final dan sebelum
            | statusnya berpindah. Dipanggil lebih awal, potretnya belum
            | lengkap; lebih lambat, statusnya sudah ikut terekam sebagai
            | "perubahan" yang bukan perbuatan pemohon.
            */
            $revisiDitutup = $pengajuanUlang
                ? app(DocumentRevisionService::class)->tutup($dokumen, $user)
                : null;

            $dokumen->update([
                'status' => PettyCash::STATUS_IN_PROGRESS,
                'submitted_by' => $user->id,

                /*
                | Tanggal pengajuan PERTAMA dipertahankan: umur dokumen
                | dihitung sejak ia masuk antrean, dan revisi tidak membuatnya
                | muda kembali. Kapan diajukan ulang tercatat di riwayat
                | revisinya sendiri.
                */
                'submitted_at' => $pengajuanUlang && $dokumen->submitted_at !== null
                    ? $dokumen->submitted_at
                    : now(),

                'requester_signed_by' => $user->id,
                'requester_signature_path' => $user->signature_path,
                'requester_signed_at' => $user->signature_path ? now() : null,
            ]);

            if (str_starts_with((string) $dokumen->petty_cash_number, 'DRAFT/')) {
                $dokumen->petty_cash_number = app(PettyCashNumberService::class)
                    ->generateFinalNumber($dokumen);
                $dokumen->save();
            }

            app(PettyCashApprovalGeneratorService::class)->generate($dokumen);

            DB::commit();

            $dokumen->refresh();

            /*
            | Notifikasi dikirim SESUDAH commit, bukan di dalamnya. Kabar
            | tentang dokumen yang ternyata gagal tersimpan lebih buruk
            | daripada kabar yang terlambat.
            */
            /*
            | Dokumen revisian dikabarkan dengan kalimatnya sendiri. Approver
            | yang menerima permintaan biasa akan membacanya sebagai dokumen
            | baru, lalu menyetujui perubahan yang justru menjadi sebab
            | pengembaliannya tanpa pernah melihatnya.
            */
            if ($revisiDitutup) {
                app(RevisionNotifier::class)->diajukanUlang(
                    $dokumen,
                    $revisiDitutup,
                    fn ($approval) => app(PettyCashNotificationService::class)
                        ->resolveApproverUsers($approval),
                );
            } else {
                app(PettyCashNotificationService::class)->notifyApprovalRequest($dokumen);
            }

            return response()->json([
                'success' => true,
                'message' => $revisiDitutup
                    ? 'Petty Cash revisi ke-' . $revisiDitutup->revision_number
                        . ' berhasil diajukan ulang.'
                    : 'Petty Cash berhasil diajukan.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'petty_cash_number' => $dokumen->petty_cash_number,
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

    /*
    |--------------------------------------------------------------------------
    | Setujui / tolak
    |--------------------------------------------------------------------------
    | Tidak memakai permission tersendiri, mengikuti keempat modul lain: yang
    | boleh menyetujui adalah orang yang namanya tercatat pada baris approval
    | dokumen ini.
    |--------------------------------------------------------------------------
    */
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
            $dokumen = PettyCash::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (strtoupper((string) $dokumen->status) !== PettyCash::STATUS_IN_PROGRESS) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Petty Cash ini sudah tidak dalam proses approval.',
                ], 422);
            }

            $hasil = $setuju
                ? $this->mesin->approveCurrentStep($dokumen, $user, $validated['notes'] ?? null)
                : $this->mesin->rejectCurrentStep($dokumen, $user, $validated['notes']);

            /*
            | Formulir yang DITOLAK melepas claim-claimnya, supaya tidak
            | terkunci di dokumen yang tidak akan pernah dicairkan.
            */
            if (!$setuju) {
                /*
                | Distempel jam penolakannya, yang baru saja ditulis
                | markRejected(). Dokumen yang ditolak harus tetap bisa
                | menyebutkan claim apa yang ditolak -- dan itu hanya mungkin
                | bila pelepasannya bisa dibedakan dari pencoretan biasa.
                */
                $this->pettyCash->releaseClaims($dokumen, $dokumen->rejected_at);
            }

            DB::commit();

            $dokumen->refresh();

            $notif = app(PettyCashNotificationService::class);

            if ($setuju) {
                $masihAdaTahap = (bool) ($hasil['has_pending_approval'] ?? false);

                $notif->notifyApprovalStep($dokumen, $user, $masihAdaTahap);

                /* Tingkat berikutnya baru aktif -- penyetujunya perlu dikabari. */
                if ($masihAdaTahap) {
                    $notif->notifyApprovalRequest($dokumen);
                }
            } else {
                $notif->notifyRejected($dokumen, $user, $validated['notes']);
            }

            return response()->json([
                'success' => true,
                'message' => $setuju
                    ? (($hasil['is_final_approved'] ?? false)
                        ? 'Petty Cash disetujui penuh dan siap dicairkan.'
                        : 'Petty Cash berhasil disetujui.')
                    : 'Petty Cash berhasil ditolak.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'status' => $dokumen->status,

                    /* Lihat barisTerbaru(): penghapus pemuatan ulang daftar. */
                    'row' => $this->barisTerbaru($dokumen, $user),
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
    | admin memberinya izin atas pekerjaan yang sudah jadi tugasnya.
    |
    | Yang memastikan ia memang approver AKTIF -- dan bukan pemohonnya
    | sendiri -- adalah getUserCurrentApproval(), jalan yang sama persis
    | dengan tombol Setujui.
    |
    | Bedanya dengan Tolak: menolak menutup dokumennya, mengembalikan
    | menyerahkannya kembali ke pemohon untuk diperbaiki lalu diajukan ulang
    | dari tahap pertama. Rantai approval putaran lama diarsipkan utuh ke
    | approvals_before lalu dibongkar -- tanda tangan tahap satu atas angka
    | yang sudah tidak ada lagi bukan persetujuan atas apa pun.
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
            $dokumen = PettyCash::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (strtoupper((string) $dokumen->status) !== PettyCash::STATUS_IN_PROGRESS) {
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
                Log::error('[Petty Cash] Notifikasi pengembalian gagal', [
                    'petty_cash_id' => $dokumen->id,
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
                    'row' => $this->barisTerbaru($dokumen, $user),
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
    | Terima uang
    |--------------------------------------------------------------------------
    | Aksi terakhir, dan pemohonnya sendiri yang menekannya: uang tunai sudah
    | ia terima dari pemegang kas kecil, dan dengan menekan ini ia
    | menyatakannya. Di saat itu pula saldo kas kecil terpotong dan claim-claim
    | di dalamnya menjadi PAID.
    |
    | TANPA PERMISSION, dan itu keputusan yang disengaja. Yang dinyatakan
    | bukan wewenang melainkan kenyataan -- uangnya sudah ada di tangannya,
    | dan tidak ada orang lain yang bisa menyatakannya untuk dia.
    |
    | Gerbangnya kepemilikan, dan pemiliknya ada dua: pemohon claim-nya, serta
    | pembuat formulirnya yang boleh mewakilkannya saat pemohon tidak masuk --
    | tanpa pintu kedua itu, dokumennya menggantung dan saldo kas kecil cabang
    | ikut tertahan di dalamnya. Lihat bolehTerimaUang().
    |
    | SATU SYARAT LAGI SEJAK 22 DESEMBER 2026: vouchernya harus sudah terbit.
    |
    | PIC menerbitkan Other Payment atas dokumen petty cash ini lebih dulu --
    | itulah dokumen yang dicatat ke Accurate dan yang menjadi dasar pemegang
    | kas mengeluarkan uang tunainya. Tombol ini yang hidup lebih dulu
    | mengundang pemohon menyatakan menerima uang yang belum ada di tangannya,
    | dan begitu dokumennya RECEIVED ia keluar dari daftar yang layak diangkat
    | sehingga vouchernya tidak akan pernah bisa dibuat.
    |
    | Lihat OtherPaymentDisbursementGuard -- aturan dan sakelarnya di sana,
    | satu rumah bersama penahan FPU dan Claim.
    |--------------------------------------------------------------------------
    */
    public function receive(string $publicId, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak terautentikasi.',
            ], 401);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $dokumen = PettyCash::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            /*
            | SATU-SATUNYA GERBANGNYA: pemohon claim-nya, atau pembuat
            | formulirnya yang mewakilkannya.
            |
            | Dijawab 404, bukan 403. Dokumen orang lain tidak perlu
            | diakui ada hanya untuk ditolak -- dan 403 di sini akan
            | memberi tahu bahwa nomor yang dicoba memang ada.
            */
            if (!$this->bolehTerimaUang($dokumen, $user)) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            /*
            | Vouchernya harus sudah terbit.
            |
            | Dijawab 422 dengan alasannya, bukan 404: orangnya memang pemilik
            | dokumen ini dan berhak tahu mengapa tombolnya belum bisa
            | dipakai. Yang ditahan urutan kerjanya, bukan haknya.
            |
            | Dipasang walau can.receive sudah menyaring hal yang sama: bendera
            | tombol hanya menutup layar, sedangkan pintu ini terbuka bagi
            | siapa pun yang memanggil endpoint-nya langsung -- termasuk layar
            | yang barisnya sudah basi karena vouchernya baru saja dibatalkan
            | orang lain.
            */
            $penahanVoucher = OtherPaymentDisbursementGuard::blocking(
                'PETTY_CASH',
                (int) $dokumen->id,
                'petty_cash_messages.receive.needs_other_payment',
                'other_payment.require_voucher_before_petty_cash_receive',
            );

            if ($penahanVoucher) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $penahanVoucher,
                ], 422);
            }

            $hasil = $this->pettyCash->receive($dokumen, $user, $this->bersihkan($validated['notes'] ?? null));

            if (!$hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $hasil['message'],
                ], 422);
            }

            DB::commit();

            $dokumen->refresh();

            /*
            | Yang dikabari PEMEGANG KAS KECILNYA, bukan pemohonnya.
            |
            | Pemohon baru saja menekan tombolnya sendiri -- mengabarinya
            | tentang tindakannya sendiri hanya menambah satu lonceng yang
            | tidak membawa kabar. Yang perlu tahu adalah orang yang kasnya
            | berkurang.
            */
            app(PettyCashNotificationService::class)->notifyReceived($dokumen, $user);

            return response()->json([
                'success' => true,
                'message' => 'Penerimaan uang tercatat. Claim di dalamnya ditandai sudah dibayar.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'status' => $dokumen->status,
                    'balance_after' => $hasil['balance_after'],
                    'row' => $this->barisTerbaru($dokumen, $user),
                ],
            ], 200);
        } catch (ModelNotFoundException|DecryptException) {
            DB::rollBack();

            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->gagal('receive', $e);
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

        if (!$user || !$user->hasPermission('petty_cash.cancel')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk membatalkan Petty Cash.',
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        DB::beginTransaction();

        try {
            $dokumen = PettyCash::query()->lockForUpdate()->findOrFail(
                Crypt::decryptString($publicId),
            );

            if (!$this->bolehBeraksi($user, $dokumen, 'petty_cash.cancel')) {
                DB::rollBack();

                return $this->tidakDitemukan();
            }

            $hasil = $this->pettyCash->cancel($dokumen, $user, $this->bersihkan($validated['notes']));

            if (!$hasil['ok']) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => $hasil['message'],
                ], 422);
            }

            DB::commit();

            $dokumen->refresh();

            return response()->json([
                'success' => true,
                'message' => 'Petty Cash berhasil dibatalkan. Claim di dalamnya bisa dipakai formulir lain.',
                'data' => [
                    'public_id' => $dokumen->encrypted_id,
                    'status' => $dokumen->status,
                    'row' => $this->barisTerbaru($dokumen, $user),
                ],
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
    | Dalam
    |--------------------------------------------------------------------------
    */

    /**
     * @return array<string, mixed>
     */
    private function aturan(bool $ubah = false): array
    {
        $aturan = [
            'date' => ['required', 'date'],
            'subject' => ['required', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'claim_ids' => ['required', 'array', 'min:1'],
            'claim_ids.*' => ['required', 'integer', 'min:1'],
        ];

        if (!$ubah) {
            $aturan['branch'] = ['required', 'integer', 'min:1'];
        }

        return $aturan;
    }

    private function findVisible(string $publicId, Request $request): ?PettyCash
    {
        $user = $request->user();

        $context = PettyCashVisibility::context($user, 'petty_cash.view');

        $query = PettyCash::query()->whereKey(Crypt::decryptString($publicId));

        PettyCashVisibility::apply(
            $query,
            $user,
            $context,
            self::TABEL,
            self::TABEL_APPROVAL,
        );

        return $query->first();
    }

    /**
     * Scope permission AKSI, bukan scope view.
     *
     * Dipakai di setiap aksi yang mengubah dokumen, memakai penjaga yang sama
     * dengan keempat modul lain -- supaya "view: ALL, cancel: OWN_DATA"
     * berbunyi sebagaimana mestinya di sini juga.
     */
    private function bolehBeraksi($user, PettyCash $dokumen, string $permission): bool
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
    private function baris(PettyCash $row, $user): array
    {
        return [
            'public_id' => $row->encrypted_id,
            'petty_cash_number' => $row->petty_cash_number,
            'date' => $row->date?->toDateString(),
            'subject' => $row->subject,
            'branch' => $row->branchData?->nama_cabang,
            'branch_id' => (int) $row->branch,
            'department' => $row->departmentData?->nama,
            'total_amount' => (float) $row->total_amount,
            'claim_count' => (int) ($row->claim_count ?? $row->displayClaimLinks()->count()),

            /* Lihat subkuerinya di index(): penentu perlu-tidaknya dialog cetak. */
            'claim_attachment_count' => (int) ($row->claim_attachment_count ?? 0),
            'status' => $row->status,

            /*
            | Berapa kali dokumennya pernah dikembalikan.
            |
            | Tetap dikirim walau dokumennya sudah berjalan lagi, dan justru
            | itu gunanya: inilah yang memberi tahu approver berikutnya bahwa
            | yang akan ia setujui pernah dikembalikan dan isinya sudah
            | berubah. Notifikasi bisa terlewat; lencana di barisnya tidak.
            */
            'revision_count' => (int) $row->revision_count,

            /*
            | Pemohonnya pemilik claim-nya, BUKAN yang mengetikkan formulirnya.
            |
            | Sejak PIC boleh mewakilkan, keduanya bisa orang yang berbeda --
            | dan yang dicari orang di kolom "Pemohon" selalu pemilik uangnya.
            | Jatuh ke pembuatnya hanya untuk dokumen lama yang kolomnya belum
            | terisi.
            */
            'requester' => $row->claimRequester?->name ?? $row->creator?->name,

            /*
            | Diisi HANYA bila memang diwakilkan. Null berarti pemohonnya
            | mengetikkan sendiri -- dan baris "diwakilkan oleh dirinya
            | sendiri" tidak menjelaskan apa pun.
            */
            'prepared_by' => $row->claim_requester_id
                && (int) $row->claim_requester_id !== (int) $row->created_by
                    ? $row->creator?->name
                    : null,
            'submitted_at' => $row->submitted_at,
            'final_approved_at' => $row->final_approved_at,
            'received_at' => $row->received_at,
            'received_by' => $row->receiver?->name,
            'cancelled_at' => $row->cancelled_at,

            /*
            | Keputusan tombol diambil di server, bukan di layar.
            |
            | Frontend yang memutuskan sendiri akan selalu menjawab berbeda
            | dari server pada keadaan pinggir -- dan yang terlihat pengguna
            | adalah tombol yang ada tetapi menolak saat ditekan.
            */
            'can' => [
                'update' => in_array(strtoupper((string) $row->status), [
                    PettyCash::STATUS_DRAFT,
                    PettyCash::STATUS_NEED_REVISION,
                ], true)
                    && $user->hasPermission('petty_cash.update')
                    && $this->bolehBeraksi($user, $row, 'petty_cash.update'),

                /*
                | Hapus tetap HANYA draft. Dokumen yang pernah masuk approval
                | sudah bernomor resmi dan sudah dibaca orang lain; yang tidak
                | jadi dilanjutkan dibatalkan, bukan dihapus -- supaya nomornya
                | tidak menguap dari deret tanpa keterangan.
                */
                'delete' => strtoupper((string) $row->status) === PettyCash::STATUS_DRAFT
                    && $user->hasPermission('petty_cash.delete')
                    && $this->bolehBeraksi($user, $row, 'petty_cash.delete'),

                'submit' => in_array(strtoupper((string) $row->status), [
                    PettyCash::STATUS_DRAFT,
                    PettyCash::STATUS_NEED_REVISION,
                ], true)
                    && $user->hasPermission('petty_cash.submit')
                    && $this->bolehBeraksi($user, $row, 'petty_cash.submit'),

                /*
                | Terima uang: tanpa permission, hanya pemohon claim-nya atau
                | pembuat formulirnya, DAN vouchernya sudah terbit. Lihat
                | receive() dan bolehTerimaUang().
                |
                | Penahan vouchernya ikut di sini, bukan hanya di receive():
                | selama tombolnya hidup, barisnya ikut berlatar dan
                | berlencana "siap diambil", dan badge sidebar menghitungnya
                | sebagai uang yang menunggu diambil. Ketiganya menjanjikan
                | uang yang belum ada. Alasan hilangnya tidak dibiarkan senyap
                | -- lihat receive_waiting_voucher di bawah.
                */
                'receive' => strtoupper((string) $row->status) === PettyCash::STATUS_APPROVED
                    && $this->bolehTerimaUang($row, $user)
                    && !$this->menungguVoucher($row),

                /*
                | Penahan rantai ikut di sini, bukan hanya di endpoint-nya.
                |
                | Tombol yang ada tetapi menolak saat ditekan adalah bentuk
                | kegagalan yang paling membingungkan: kalimatnya tiba setelah
                | orangnya mengetik alasan pembatalan, dan yang ia simpulkan
                | bukan "ada dokumen di atasnya" melainkan "sistemnya rusak".
                |
                | Syaratnya SAMA PERSIS dengan yang dipakai cancel() --
                | DocumentChainGuard yang sama, kueri yang sama.
                */
                'cancel' => strtoupper((string) $row->status) === PettyCash::STATUS_APPROVED
                    && $user->hasPermission('petty_cash.cancel')
                    && $this->bolehBeraksi($user, $row, 'petty_cash.cancel')
                    && !$this->ditahanVoucher($row),

                'approve' => strtoupper((string) $row->status) === PettyCash::STATUS_IN_PROGRESS
                    && $this->mesin->getUserCurrentApproval($row, $user) !== null,

                /*
                | Pilihan kedua di meja yang sama, jadi syaratnya pun sama.
                |
                | Disebutkan tersendiri, bukan dibiarkan menumpang 'approve',
                | supaya setiap tombol punya satu kunci yang menamai dirinya.
                | Yang menumpang akan terlupa: tombolnya hilang tanpa galat
                | apa pun, dan yang kehilangan pilihan adalah approver yang
                | sedang memegang dokumennya.
                */
                'reject' => strtoupper((string) $row->status) === PettyCash::STATUS_IN_PROGRESS
                    && $this->mesin->getUserCurrentApproval($row, $user) !== null,

                /*
                | Pilihan ketiga di meja yang sama, jadi syaratnya pun sama.
                | Batas jumlah revisinya tidak diperiksa di sini: ia dijawab
                | servisnya saat tombolnya ditekan, lengkap dengan angkanya --
                | tombol yang hilang diam-diam tidak memberi tahu approver
                | mengapa ia kehilangan pilihan yang kemarin masih ada.
                */
                'return' => strtoupper((string) $row->status) === PettyCash::STATUS_IN_PROGRESS
                    && $this->mesin->getUserCurrentApproval($row, $user) !== null,
            ],

            /*
            | KENAPA tombol Terima Uang belum ada.
            |
            | Hanya true bagi orang yang memang akan memegang uangnya --
            | pemohon claim-nya atau perwakilannya -- pada dokumen yang sudah
            | disetujui penuh tetapi vouchernya belum terbit. Bagi orang lain
            | selalu false: mereka tidak pernah punya tombol itu, jadi tidak
            | ada yang perlu dijelaskan.
            |
            | Tanpa penanda ini tombolnya lenyap tanpa sebab yang terlihat,
            | dan yang kehilangannya justru orang yang sedang menunggu
            | uangnya. Layar memakainya untuk menukar lencana "Siap Diambil"
            | dengan "Menunggu Voucher", bukan untuk memutuskan apa pun.
            */
            'receive_waiting_voucher' => strtoupper((string) $row->status) === PettyCash::STATUS_APPROVED
                && $this->bolehTerimaUang($row, $user)
                && $this->menungguVoucher($row),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Siapa yang boleh menyatakan uangnya sudah diterima
    |--------------------------------------------------------------------------
    | DUA ORANG, dan urutannya menjelaskan kenapa.
    |
    | 1. PEMOHON CLAIM-NYA (claim_requester_id). Dialah pemilik uangnya, dan
    |    dialah yang dituju tombol ini. Pada dokumen yang diwakilkan ia bukan
    |    pembuat formulirnya -- PIC atau ADH yang mengetiknya, tetapi claim di
    |    dalamnya, dan karena itu uangnya, miliknya.
    |
    | 2. PEMBUAT FORMULIRNYA (created_by), sebagai perwakilan. Ini kelonggaran
    |    yang disengaja, bukan sisa aturan lama: pemohon bisa tidak masuk atau
    |    cuti, dan tanpa pintu kedua dokumennya menggantung APPROVED tanpa
    |    batas. Yang menggantung bukan hanya dokumennya -- saldo kas kecil
    |    cabang itu ikut tertahan di dalamnya, sebab saldo tersedia
    |    memperhitungkan dokumen APPROVED yang belum diterima, dan kas yang
    |    tertahan tidak bisa di-top up.
    |
    | PINTU KEDUA ITU TIDAK PERLU MEMERIKSA LEVEL SENDIRI, dan itu disengaja.
    |
    | Sejak 21 Desember 2026 perwakilan dibatasi level 3 ke atas: claim milik
    | role level 1 dan 2 tidak bisa dibundel siapa pun selain pemiliknya --
    | dijaga PettyCashEligibilityService::bolehBundelClaim(), yang dipanggil
    | ulang di PettyCashService::syncClaims() atas setiap claim yang masuk.
    | Akibatnya pada dokumen milik staf atau supervisor created_by PASTI sama
    | dengan claim_requester_id, jadi pintu kedua tidak pernah membuka orang
    | baru di sana. Yang menentukan batas levelnya satu tempat, bukan dua yang
    | bisa berpisah jalan pada suntingan berikutnya.
    |
    | TETAP TANPA PERMISSION. Gerbangnya kepemilikan, bukan wewenang: hanya
    | dua orang ini, dan keduanya memang sudah terlibat pada dokumennya.
    |
    | Siapa yang menekannya tetap tercatat -- received_by diisi penekannya,
    | dan bila yang menekan PIC maka pemohonnya dikabari lewat notifikasi
    | petty_cash_ready_for_pickup bahwa uangnya sudah bisa diambil, ke siapa.
    | Jadi perwakilan tidak menghapus jejaknya.
    |--------------------------------------------------------------------------
    */
    private function bolehTerimaUang(PettyCash $row, $user): bool
    {
        $pengguna = (int) ($user->id ?? 0);

        if ($pengguna <= 0) {
            return false;
        }

        return $pengguna === (int) $row->claim_requester_id
            || $pengguna === (int) $row->created_by;
    }

    /*
    |--------------------------------------------------------------------------
    | Apakah dokumen ini masih menunggu vouchernya
    |--------------------------------------------------------------------------
    | Satu pertanyaan, dua pemakai: bendera tombol dan penanda alasannya.
    | Keduanya harus menjawab sama persis, dan dua salinan akan berpisah jalan
    | pada suntingan berikutnya -- yang terlihat pengguna adalah lencana
    | "Menunggu Voucher" yang bertengger di sebelah tombol yang justru sudah
    | hidup.
    |
    | Sakelarnya ikut dibaca lewat blocking(), bukan diperiksa sendiri: kalau
    | penahannya dimatikan, pertanyaan ini harus menjawab "tidak menunggu" --
    | bukan menjawab apa adanya lalu tetap menyembunyikan tombolnya.
    |--------------------------------------------------------------------------
    */
    /**
     * Ada Other Payment yang masih berdiri di atas petty cash ini.
     *
     * BEDA dari menungguVoucher(), dan bedanya bukan sepele: yang itu
     * menuntut voucher APPROVED (uang baru boleh keluar setelah
     * pengeluarannya ditandatangani), yang ini menerima voucher APA PUN
     * statusnya (draft pun sudah memegang dokumen ini).
     *
     * Akibatnya satu dokumen bisa sekaligus "menunggu Finance" dan "tidak
     * bisa dibatalkan": vouchernya ada, tetapi belum disetujui.
     */
    private function ditahanVoucher(PettyCash $row): bool
    {
        return DocumentChainGuard::hasLive(
            OtherPaymentDisbursementGuard::vouchersHolding('PETTY_CASH', (int) $row->id),
        );
    }

    private function menungguVoucher(PettyCash $row): bool
    {
        return OtherPaymentDisbursementGuard::blocking(
            'PETTY_CASH',
            (int) $row->id,
            'petty_cash_messages.receive.needs_other_payment',
            'other_payment.require_voucher_before_petty_cash_receive',
        ) !== null;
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
            'message' => 'Petty Cash tidak ditemukan.',
        ], 404);
    }

    private function gagal(string $aksi, \Throwable $e): JsonResponse
    {
        Log::error('[Petty Cash] ' . $aksi . ' error', [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Proses Petty Cash gagal.',
            'debug' => app()->environment('local') ? $e->getMessage() : null,
        ], 500);
    }

    /*
    |--------------------------------------------------------------------------
    | Cetakan PDF
    |--------------------------------------------------------------------------
    | Polanya sama dengan FPU: layar meminta URL bertanda tangan berumur
    | sepuluh menit, lalu membukanya di tab baru supaya peramban sendiri yang
    | merender PDF-nya -- bukan menunggu unduhan selesai di sisi Axios.
    |
    | SATU BAHASA SAJA, INDONESIA. Tanpa dialog pilihan bahasa, sama seperti
    | cetakan FPU: dokumen ini dibaca di dalam kantor.
    |
    | DUA PILIHAN, DAN KEDUANYA TENTANG CLAIM-CLAIMNYA.
    |
    | with_attachments  menggabungkan BUKTI claim-claimnya -- nota, kuitansi.
    | with_claims       menggabungkan DOKUMEN claim-claimnya itu sendiri,
    |                   satu per lembar berikutnya.
    |
    | Keduanya mengambil dari CLAIM, bukan dari petty cash-nya. Petty cash
    | adalah dokumen rangkuman: ia tidak punya bukti pengeluaran sendiri, dan
    | tidak menerangkan satu pun pengeluaran. Nota dan keterangannya menempel
    | pada claim masing-masing, karena di sanalah uangnya dibelanjakan. Yang
    | memeriksa cetakan ini mencari keduanya di sana, bukan di lembar
    | rangkumannya.
    |
    | BILA KEDUANYA DIPILIH, buktinya menempel pada claim-nya masing-masing,
    | BUKAN juga dikumpulkan di belakang rangkumannya. Aturan yang sama
    | dengan cetakan gabungan Other Payment: mengumpulkannya di dua tempat
    | berarti kuitansi yang sama tercetak dua kali, dan yang memeriksanya
    | akan mengira ada dua pengeluaran.
    |--------------------------------------------------------------------------
    */
    public function generatePrintUrl(Request $request, string $publicId): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->hasPermission('petty_cash.view')) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk melihat Petty Cash.',
            ], 403);
        }

        try {
            $dokumen = $this->findVisible($publicId, $request);
        } catch (DecryptException) {
            return $this->tidakDitemukan();
        }

        if (!$dokumen) {
            return $this->tidakDitemukan();
        }

        $penahan = $this->penahanCetak($dokumen);

        if ($penahan !== null) {
            return response()->json([
                'success' => false,
                'message' => $penahan,
            ], 422);
        }

        try {
            /*
            | Pilihan cetaknya IKUT DITANDATANGANI, bukan ditempelkan sesudahnya.
            |
            | Parameter yang tidak ikut tanda tangan hilang di jalan: layarnya
            | mengirim, server menerimanya, lalu URL yang dibentuk tidak
            | membawanya -- dan cetakannya keluar tanpa lampiran tanpa ada yang
            | bersuara. Itu sudah pernah terjadi pada gabungan perdin di FPU.
            */
            $pilihan = ['publicId' => $publicId];

            if ($request->boolean('with_attachments')) {
                $pilihan['with_attachments'] = 1;
            }

            if ($request->boolean('with_claims')) {
                $pilihan['with_claims'] = 1;
            }

            $relativeUrl = URL::temporarySignedRoute(
                'fund-request.petty-cash.print-signed',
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
            return $this->gagal('Generate print URL', $e);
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

            $dokumen = PettyCash::with([
                'branchData:id,nama_cabang,inisial_cabang',
                'departmentData:id,kode,nama',
                'creator:id,name',
                'submitter:id,name',
                'claimRequester:id,name',
                'receiver:id,name',
                'approvals' => function ($query): void {
                    $query->orderBy('step_order')->orderBy('id');
                },
                /*
                | displayClaimLinks, bukan activeClaimLinks -- lihat
                | PettyCash::displayClaimLinks(). Dokumen yang boleh dicetak
                | memang belum melepas claim-nya, jadi keduanya seharusnya
                | sama; yang dipakai tetap yang sama dengan layar detailnya,
                | supaya kertas dan layar tidak bisa berselisih.
                */
                'displayClaimLinks.claim:id,claim_number,subject,date,transaction_category_id',
                'displayClaimLinks.claim.transactionCategory:id,name',
                'displayClaimLinks.claim.transactionCategories:id,name',
            ])->findOrFail($id);

            /*
            | Draft dan dokumen yang masih berjalan belum boleh dicetak: tanda
            | tangan penyetujunya belum lengkap, sehingga hasil cetaknya bisa
            | disalahpahami sebagai dokumen sah.
            |
            | Ditegakkan DI SINI, bukan hanya di layar. URL cetak bertanda
            | tangan membawa parameternya secara terbuka; syarat yang hanya
            | dijaga layar bukan dijaga sama sekali.
            */
            $penahan = $this->penahanCetak($dokumen);

            if ($penahan !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $penahan,
                ], 422);
            }

            $rincian = $this->rincianCetak($dokumen);

            $totalAmount = (float) (
                $dokumen->total_amount
                ?: array_sum(array_column($rincian, 'amount'))
            );

            $denganLampiran = $request->boolean('with_attachments');
            $denganClaim = $request->boolean('with_claims');

            $blok = $denganClaim
                ? app(PettyCashPrintComposer::class)->blokClaim($dokumen, $denganLampiran)
                : [];

            /*
            | TIDAK ADA SATU PUN CLAIM YANG BISA DISUSUN.
            |
            | Terjadi bila claim-claimnya sudah terlepas atau terhapus.
            | Jalurnya dikembalikan ke cetakan biasa: kerangka gabungan tanpa
            | satu pun blok hanya menambah judul berkas "+ " yang menggantung
            | dan akhiran -GABUNG pada berkas yang tidak menggabung apa pun.
            |
            | Buktinya memang ikut hilang di sini, dan itu bukan kelalaian:
            | bukti petty cash SELURUHNYA milik claim-claimnya, dibaca dari
            | daftar pasangan yang sama. Kalau tidak ada claim yang tersisa,
            | tidak ada bukti yang bisa dikumpulkan dari mana pun.
            */
            if ($denganClaim && $blok === []) {
                $denganClaim = false;
            }

            /*
            | Lampiran hanya dibaca kalau memang diminta, DAN hanya bila
            | claim-nya tidak ikut dicetak. Halaman cetak tanpa lampiran tidak
            | perlu membayar pembacaan berkasnya di disk, dan bila claimnya
            | ikut, buktinya sudah menempel di sana masing-masing.
            */
            $lampiran = ($denganLampiran && !$denganClaim)
                ? $this->lampiranClaimCetak($dokumen)
                : ['pages' => [], 'others' => []];

            $dasar = [
                'pettyCash' => $dokumen,
                'rincian' => $rincian,
                'totalAmount' => $totalAmount,
                'terbilang' => RupiahWords::of($totalAmount),
                'requester' => $this->penandatanganPemohon($dokumen),
                'approvers' => $this->penandatanganPenyetuju($dokumen),

                'attachmentPages' => $lampiran['pages'],
                'attachmentOthers' => $lampiran['others'],
            ];

            /*
            | Tanpa awalan tambahan: nomornya sendiri sudah berawalan "PC/",
            | jadi "PC-" di depannya menghasilkan PC-PC-HO-26-XII-002.pdf.
            | Awalan dipakai hanya sebagai cadangan, kalau nomornya kosong.
            */
            $nama = $this->safeFileName(
                (string) $dokumen->petty_cash_number,
                'PC-' . $dokumen->id,
            );

            if ($denganClaim) {
                $pdf = Pdf::loadView('pdf.petty-cash-combined', array_merge($dasar, [
                    'judul' => trim(
                        (string) $dokumen->petty_cash_number . ' + '
                        . collect($blok)->pluck('number')->filter()->implode(' + '),
                        ' +',
                    ),
                    'blokClaim' => $blok,
                ]))->setPaper('a4', 'portrait');

                return $this->pdfResponse($pdf->output(), $nama . '-GABUNG');
            }

            $pdf = Pdf::loadView('pdf.petty-cash', $dasar)->setPaper('a4', 'portrait');

            return $this->pdfResponse($pdf->output(), $nama);
        } catch (DecryptException | ModelNotFoundException) {
            return $this->tidakDitemukan();
        } catch (\Throwable $e) {
            return $this->gagal('Print', $e);
        }
    }

    /**
     * Alasan dokumen ini belum boleh dicetak, atau null bila boleh.
     *
     * APPROVED dan RECEIVED, keduanya. RECEIVED ada SESUDAH disetujui penuh
     * -- uangnya sudah diambil -- dan justru di sanalah kertasnya paling
     * sering dibutuhkan: untuk ditandatangani basah lalu disimpan sebagai
     * bukti serah terima. Dokumen yang berhenti bisa dicetak tepat setelah
     * selesai akan membuat orang mencetaknya lebih dahulu, sebelum waktunya.
     */
    private function penahanCetak(PettyCash $dokumen): ?string
    {
        $status = strtoupper(trim((string) $dokumen->status));

        $boleh = [
            PettyCash::STATUS_APPROVED,
            PettyCash::STATUS_RECEIVED,
        ];

        if (in_array($status, $boleh, true)) {
            return null;
        }

        return 'Petty Cash hanya bisa dicetak setelah disetujui penuh.';
    }

    /**
     * Baris rincian cetakannya: satu baris satu claim.
     *
     * @return array<int, array{date: mixed, number: string, subject: string, category: ?string, amount: float}>
     */
    private function rincianCetak(PettyCash $dokumen): array
    {
        return $dokumen->displayClaimLinks
            ->sortBy('id')
            ->values()
            ->map(function ($pasangan): array {
                $claim = $pasangan->claim;

                return [
                    'date' => $claim->date ?? null,
                    'number' => trim((string) ($claim->claim_number ?? '')) ?: '-',
                    'subject' => trim((string) ($claim->subject ?? '')),

                    'category' => $claim && method_exists($claim, 'transactionCategoryLabel')
                        ? $claim->transactionCategoryLabel()
                        : ($claim->transactionCategory->name ?? null),

                    /*
                    | Nominal PASANGANNYA, bukan total claimnya. Keduanya sama
                    | hari ini, tetapi yang dibayarkan dokumen ini adalah yang
                    | tercatat pada pasangannya -- itulah angka yang ikut
                    | memotong saldo kas kecil.
                    */
                    'amount' => (float) $pasangan->amount,
                ];
            })
            ->all();
    }

    /**
     * Bukti pengeluaran seluruh claim di dalam dokumen ini, siap disisipkan.
     *
     * Labelnya memuat NOMOR CLAIM-nya, bukan hanya jenis lampirannya. Sebuah
     * petty cash bisa merangkum sepuluh claim; tumpukan foto nota tanpa
     * keterangan claim mana membuat yang memeriksa harus menebak, dan
     * menebak di atas bukti pengeluaran adalah hal yang justru ingin
     * dihindari dengan mencetaknya.
     *
     * @return array{pages: array<int, array<int, array<string, string>>>, others: array<int, array<string, string>>}
     */
    private function lampiranClaimCetak(PettyCash $dokumen): array
    {
        $dokumen->loadMissing('displayClaimLinks.claim.attachments');

        $pengumpul = app(PrintAttachmentCollector::class);

        $gambar = [];
        $lainnya = [];

        foreach ($dokumen->displayClaimLinks->sortBy('id') as $pasangan) {
            $claim = $pasangan->claim;

            if (!$claim) {
                continue;
            }

            $nomor = trim((string) ($claim->claim_number ?? '')) ?: ('Claim #' . $claim->id);

            /*
            | Jenis lampiran claim ada tiga, dan ketiganya diberi nama
            | manusiawi berikut nomor claimnya. Jenis di luar ketiganya ikut
            | dinamai lewat baris terakhir, supaya lampiran berjenis baru
            | tidak muncul sebagai kode mentah di tengah dokumen resmi.
            */
            $label = [];

            foreach (['REQUEST' => 'Lampiran Pengajuan', 'RECEIPT' => 'Lampiran Penerimaan', 'PAYMENT' => 'Bukti Pembayaran'] as $jenis => $sebutan) {
                $label[$jenis] = $nomor . ' - ' . $sebutan;
            }

            foreach ($claim->attachments as $berkas) {
                $jenis = strtoupper(trim((string) $berkas->attachment_type));

                if (!array_key_exists($jenis, $label)) {
                    $label[$jenis] = $nomor . ' - Lampiran';
                }
            }

            $terpilah = $pengumpul->collect($claim->attachments, $label);

            $gambar = array_merge($gambar, $terpilah['images']);
            $lainnya = array_merge($lainnya, $terpilah['others']);
        }

        return [
            'pages' => $pengumpul->paginate($gambar),
            'others' => $lainnya,
        ];
    }

    /**
     * Blok tanda tangan "Dibuat Oleh".
     */
    private function penandatanganPemohon(PettyCash $dokumen): object
    {
        return (object) [
            'name' => $dokumen->submitter?->name ?? $dokumen->creator?->name ?? '-',
            'signature_file' => $this->signatureFile($dokumen->requester_signature_path),
            'signed_at' => $dokumen->requester_signed_at ?? $dokumen->submitted_at,
        ];
    }

    /**
     * Blok tanda tangan "Disetujui Oleh".
     *
     * Hanya baris yang benar-benar APPROVED yang ikut dicetak; baris SKIPPED
     * pada mode ANY tidak pernah ditandatangani siapa pun.
     */
    private function penandatanganPenyetuju(PettyCash $dokumen)
    {
        return $dokumen->approvals
            ->filter(
                fn ($approval) => strtoupper(trim((string) $approval->status)) === 'APPROVED',
            )
            ->sortBy(
                fn ($approval) => sprintf(
                    '%010d-%010d',
                    (int) $approval->step_order,
                    (int) $approval->id,
                ),
            )
            ->map(fn ($approval) => (object) [
                'label' => $approval->label ?: 'Penyetuju',
                'name' => $approval->approver_name_snapshot ?? '-',
                'signature_file' => $this->signatureFile($approval->signature_path),
                'signed_at' => $approval->approved_at ?? $approval->signed_at,
            ])
            ->values();
    }

    /**
     * Path tanda tangan menjadi path absolut yang bisa dibaca DomPDF.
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

        /* inline supaya PDF terbuka langsung di tab, bukan terunduh. */
        $response->headers->set(
            'Content-Disposition',
            'inline; filename="' . $fileName . '.pdf"',
        );

        return $response;
    }
}
