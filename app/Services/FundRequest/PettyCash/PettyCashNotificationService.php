<?php

namespace App\Services\FundRequest\PettyCash;

use App\Models\Notification;
use App\Models\PettyCash;
use App\Models\PettyCashApproval;
use App\Models\PettyCashCeiling;
use App\Models\PettyCashTopup;
use App\Models\PettyCashTopupApproval;
use App\Models\User;
use App\Services\Permission\PermissionRecipientService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| Notifikasi aplikasi untuk Petty Cash dan Top Up
|--------------------------------------------------------------------------
| Penerima diambil dari baris approval hasil generator, bukan dari
| approval_flow_steps -- sehingga penggantian approver apa pun otomatis ikut
| terbawa, sama seperti keempat modul lain.
|
| SELURUH METHOD DI SINI TIDAK BOLEH MENGGAGALKAN APA PUN. Notifikasi adalah
| kabar tentang sesuatu yang sudah terjadi; kegagalan mengirimnya tidak boleh
| membatalkan uang yang sudah berpindah. Karena itu setiap method dibungkus
| try/catch yang hanya mencatat ke log.
|--------------------------------------------------------------------------
*/
class PettyCashNotificationService
{
    private const MODULE = 'petty_cash';
    private const MODULE_TOPUP = 'petty_cash_topup';

    private const URL = '/fund_request/petty_cash';
    private const URL_TOPUP = '/fund_request/petty_cash_topup';

    public function __construct(
        private readonly PermissionRecipientService $penerimaIzin,
        private readonly PettyCashLedgerService $ledger,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Petty Cash
    |--------------------------------------------------------------------------
    */

    /**
     * Giliran penyetuju: dikirim setelah diajukan, dan setiap kali tingkat
     * berikutnya menjadi aktif.
     */
    public function notifyApprovalRequest(Model $dokumen): void
    {
        $this->aman(function () use ($dokumen): void {
            $topup = $dokumen instanceof PettyCashTopup;

            foreach ($this->penyetujuAktif($dokumen) as $penyetuju) {
                $params = [
                    'number' => $topup ? $dokumen->topup_number : $dokumen->petty_cash_number,
                    'amount' => $this->rupiah((float) ($topup ? $dokumen->amount : $dokumen->total_amount)),
                    'branch' => $dokumen->branchData?->nama_cabang ?? '-',
                ];

                $this->catat(
                    $penyetuju->id,
                    $topup ? 'petty_cash_topup_approval' : 'petty_cash_approval',
                    'notification_messages.petty_cash.' . ($topup ? 'topup_approval_request' : 'approval_request'),
                    $params,
                    $dokumen,
                );
            }
        }, 'notifyApprovalRequest');
    }

    /**
     * Dikirim ke pemohon setelah satu tingkat disetujui.
     */
    public function notifyApprovalStep(Model $dokumen, User $penyetuju, bool $masihAdaTahap): void
    {
        $this->aman(function () use ($dokumen, $penyetuju, $masihAdaTahap): void {
            /*
            | Pemilik uangnya ikut HANYA pada persetujuan terakhir: di situlah
            | uangnya jadi bisa diambil, dan di situlah tombol "Terima Uang"
            | muncul di barisnya.
            */
            $penerima = $this->penerimaKabar($dokumen, !$masihAdaTahap);

            if ($penerima->isEmpty()) {
                return;
            }

            $topup = $dokumen instanceof PettyCashTopup;

            $kunci = $masihAdaTahap
                ? 'notification_messages.petty_cash.step_approved'
                : ($topup
                    ? 'notification_messages.petty_cash.topup_approved'
                    : 'notification_messages.petty_cash.approved');

            foreach ($penerima as $userId) {
                $this->catat(
                    $userId,
                    $masihAdaTahap ? 'petty_cash_step_approved' : 'petty_cash_approved',
                    $kunci,
                    [
                        'number' => $topup ? $dokumen->topup_number : $dokumen->petty_cash_number,
                        'approver' => $penyetuju->name ?? '-',
                        'amount' => $this->rupiah((float) ($topup ? $dokumen->amount : $dokumen->total_amount)),
                    ],
                    $dokumen,
                );
            }
        }, 'notifyApprovalStep');
    }

    public function notifyRejected(Model $dokumen, User $penolak, ?string $alasan): void
    {
        $this->aman(function () use ($dokumen, $penolak, $alasan): void {
            /*
            | Pemilik uangnya ikut dikabari.
            |
            | Tanpa ini, pemohon yang formulirnya diwakilkan akan menunggui
            | uang yang tidak akan pernah datang -- ia dikabari saat dokumennya
            | disetujui, tetapi tidak saat dokumennya ditolak, dan diam adalah
            | kabar yang paling mudah disalahartikan sebagai "masih diproses".
            */
            $penerima = $this->penerimaKabar($dokumen, true);

            if ($penerima->isEmpty()) {
                return;
            }

            $topup = $dokumen instanceof PettyCashTopup;

            foreach ($penerima as $userId) {
                $this->catat(
                    $userId,
                    'petty_cash_rejected',
                    'notification_messages.petty_cash.rejected',
                    [
                        'number' => $topup ? $dokumen->topup_number : $dokumen->petty_cash_number,
                        'approver' => $penolak->name ?? '-',
                        'reason' => $alasan ?: '-',
                    ],
                    $dokumen,
                );
            }
        }, 'notifyRejected');
    }

    /**
     * Uang diterima pemohonnya: yang dikabari PEMEGANG KAS KECILNYA.
     *
     * Arahnya terbalik dari sebelumnya, dan itu akibat langsung dari
     * berubahnya siapa yang menekan tombolnya.
     *
     * Dahulu pemegang kas kecil yang mencairkan, jadi yang dikabari pemohon
     * formulirnya dan para pemohon claim di dalamnya. Sekarang pemohon itu
     * sendiri yang menyatakan uangnya diterima -- dan seluruh claim di dalam
     * formulir memang miliknya sendiri. Mengabari mereka berarti mengabari
     * orang yang baru saja menekan tombolnya tentang tindakannya sendiri.
     *
     * Yang tidak tahu apa-apa justru pemegang kasnya: uang keluar dari kas
     * yang ia pertanggungjawabkan, lewat tombol yang bukan ia tekan.
     *
     * DAN pemohon claim-nya, bila formulirnya diwakilkan. Dialah pemilik
     * uangnya, dan satu-satunya cara ia tahu uangnya sudah bisa diambil --
     * kalau tidak dikabari -- adalah menanyakannya.
     */
    public function notifyReceived(PettyCash $pettyCash, User $penerima): void
    {
        $this->aman(function () use ($pettyCash, $penerima): void {
            $pemegang = $this->pemegangKasKecil((int) $pettyCash->branch)
                ->reject(fn (User $u): bool => (int) $u->id === (int) $penerima->id);

            foreach ($pemegang as $orang) {
                $this->catat(
                    (int) $orang->id,
                    'petty_cash_received',
                    'notification_messages.petty_cash.received',
                    [
                        'number' => $pettyCash->petty_cash_number,
                        'amount' => $this->rupiah((float) $pettyCash->total_amount),
                        'receiver' => $penerima->name ?? '-',
                    ],
                    $pettyCash,
                );
            }

            /*
            | Pemohonnya, bila bukan dia sendiri yang menekan tombolnya.
            |
            | Kalimatnya berbeda dari yang di atas, dan memang harus berbeda:
            | yang dikabari di sini bukan diberi tahu kasnya berkurang,
            | melainkan diberi tahu UANGNYA SUDAH BISA DIAMBIL -- ke siapa,
            | dan atas claim yang mana.
            */
            $pemohon = (int) ($pettyCash->claim_requester_id ?? 0);

            if ($pemohon <= 0 || $pemohon === (int) $penerima->id) {
                return;
            }

            $this->catat(
                $pemohon,
                'petty_cash_ready_for_pickup',
                'notification_messages.petty_cash.ready_for_pickup',
                [
                    'number' => $pettyCash->petty_cash_number,
                    'amount' => $this->rupiah((float) $pettyCash->total_amount),
                    'pic' => $penerima->name ?? '-',
                ],
                $pettyCash,
            );
        }, 'notifyReceived');
    }

    /*
    |--------------------------------------------------------------------------
    | Peringatan saldo menipis
    |--------------------------------------------------------------------------
    */

    /**
     * Memperingatkan pemegang kas kecil bahwa saldonya di bawah ambang.
     *
     * Dikirim ke pemegang permission petty_cash.holder yang cabangnya cocok
     * -- bukan ke role tertentu. Pemegang kas kecil ditentukan permission,
     * jadi penerima peringatannya pun harus ditentukan hal yang sama; kalau
     * tidak, cabang yang pemegangnya bukan ADH tidak akan pernah
     * diperingatkan.
     *
     * BUKAN petty_cash.create. Sejak pemohon yang mengajukan petty cash,
     * izin itu dipegang hampir semua orang di cabang -- dan peringatan saldo
     * menipis yang dikirim ke semua orang berhenti dibaca siapa pun.
     *
     * TIDAK MENGIRIM DUA KALI DALAM SEHARI untuk plafon yang sama. Peringatan
     * yang muncul berulang setiap jam akan berhenti dibaca dalam dua hari, dan
     * sesudah itu ia tidak lagi memperingatkan apa pun.
     *
     * @return int banyaknya notifikasi yang dibuat
     */
    public function notifyLowBalance(PettyCashCeiling $plafon): int
    {
        $dibuat = 0;

        $this->aman(function () use ($plafon, &$dibuat): void {
            $saldo = $this->ledger->balance($plafon->id);
            $ambang = $plafon->warningThreshold();

            if ($saldo >= $ambang) {
                return;
            }

            $params = [
                'branch' => $plafon->branchData?->nama_cabang ?? '-',
                'balance' => $this->rupiah($saldo),
                'ceiling' => $this->rupiah((float) $plafon->ceiling_amount),
                'percentage' => (int) $plafon->warning_percentage,
                'topup' => $this->rupiah(max(0.0, (float) $plafon->ceiling_amount - $saldo)),
            ];

            foreach ($this->pemegangKasKecil((int) $plafon->branch_id) as $pemegang) {
                $sudah = Notification::query()
                    ->where('user_id', $pemegang->id)
                    ->where('type', 'petty_cash_low_balance')
                    ->where('reference_type', PettyCashCeiling::class)
                    ->where('reference_id', $plafon->id)
                    ->whereDate('created_at', now()->toDateString())
                    ->exists();

                if ($sudah) {
                    continue;
                }

                Notification::create([
                    'user_id' => $pemegang->id,
                    'type' => 'petty_cash_low_balance',
                    'title' => __('notification_messages.petty_cash.low_balance.title'),
                    'title_key' => 'notification_messages.petty_cash.low_balance.title',
                    'message' => __('notification_messages.petty_cash.low_balance.message', $params),
                    'message_key' => 'notification_messages.petty_cash.low_balance.message',
                    'message_params' => $params,
                    'module' => self::MODULE_TOPUP,
                    'reference_type' => PettyCashCeiling::class,
                    'reference_id' => $plafon->id,
                    'reference_public_id' => $plafon->encrypted_id,
                    'url' => self::URL_TOPUP,
                ]);

                $dibuat++;
            }
        }, 'notifyLowBalance');

        return $dibuat;
    }

    /**
     * Pemegang kas kecil sebuah cabang.
     *
     * @return Collection<int, User>
     */
    public function pemegangKasKecil(int $branchId): Collection
    {
        return $this->penerimaIzin
            ->usersWithPermission(PettyCashEligibilityService::PERMISSION_PEMEGANG)
            ->filter(fn (User $u): bool => $u->accessibleBranchIds()->contains($branchId))
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Dalam
    |--------------------------------------------------------------------------
    */

    /**
     * Penyetuju pada tingkat yang sedang aktif.
     *
     * @return Collection<int, User>
     */
    private function penyetujuAktif(Model $dokumen): Collection
    {
        $topup = $dokumen instanceof PettyCashTopup;

        /** @var class-string<Model> $kelas */
        $kelas = $topup ? PettyCashTopupApproval::class : PettyCashApproval::class;
        $fk = $topup ? 'petty_cash_topup_id' : 'petty_cash_id';

        $step = $kelas::query()
            ->where($fk, $dokumen->id)
            ->where('status', PettyCashApproval::STATUS_WAITING)
            ->min('step_order');

        if ($step === null) {
            return collect();
        }

        $baris = $kelas::query()
            ->where($fk, $dokumen->id)
            ->where('step_order', (int) $step)
            ->where('status', PettyCashApproval::STATUS_WAITING)
            ->get();

        /*
        | unique('id') mencegah notifikasi ganda bila satu akun tercatat
        | langsung sebagai USER sekaligus terjangkau lewat ROLE.
        */
        return $baris
            ->flatMap(fn ($approval): Collection => $this->resolveApproverUsers($approval))
            ->unique('id')
            ->values();
    }

    /**
     * Satu baris approval -> daftar orang yang boleh menandatanganinya.
     *
     * Publik karena RevisionNotifier memintanya sebagai callable: servis itu
     * sengaja tidak tahu sedang mengurus modul yang mana, jadi pengetahuan
     * "bagaimana satu baris approval menjadi daftar orang" harus tetap
     * tinggal di modulnya -- dan hanya di satu tempat di dalamnya.
     *
     * @return Collection<int, User>
     */
    public function resolveApproverUsers(mixed $approval): Collection
    {
        if (strtoupper((string) $approval->approver_type) === PettyCashApproval::APPROVER_TYPE_USER) {
            $user = User::query()->where('is_active', true)->find($approval->approver_id);

            return $user ? collect([$user]) : collect();
        }

        /*
        | Role bisa menempel pada akun lewat DUA jalan: kolom id_role di
        | users, dan baris di user_roles. Keduanya harus dibaca -- yang
        | membaca satu saja akan melewatkan sebagian approver yang sah.
        */
        $dariPivot = DB::table('user_roles')
            ->where('role_id', $approval->approver_id)
            ->pluck('user_id');

        return User::query()
            ->where('is_active', true)
            ->where(function ($q) use ($approval, $dariPivot): void {
                $q->where('id_role', $approval->approver_id)
                    ->orWhereIn('id', $dariPivot);
            })
            ->get();
    }

    /**
     * Siapa yang harus dikabari tentang nasib dokumennya.
     *
     * Pengaju dokumennya selalu ikut: dialah yang menekan tombol Ajukan, dan
     * dialah yang menunggui jawabannya.
     *
     * PEMILIK UANGNYA ikut hanya pada kabar yang menentukan uangnya -- sudah
     * disetujui penuh, atau ditolak. Pada dokumen yang diwakilkan keduanya
     * orang yang berbeda: PIC mengetik formulirnya, pemohon claim di dalamnya
     * yang menerima uangnya. Tanpa ini, orang yang harus menekan "Terima
     * Uang" tidak pernah diberi tahu bahwa gilirannya sudah tiba -- dan
     * satu-satunya cara ia tahu adalah menanyakannya.
     *
     * Kabar antar-tahap sengaja TIDAK dikirim kepadanya. Yang ia tunggu
     * jawabannya, bukan perjalanannya; langkah demi langkah yang bukan
     * pekerjaannya hanya menumpuk lonceng yang berhenti dibaca.
     *
     * Terduplikasi mustahil: dokumen yang tidak diwakilkan punya pengaju dan
     * pemilik uang yang sama orangnya, dan unique() menyatukannya.
     *
     * @return Collection<int, int>
     */
    private function penerimaKabar(Model $dokumen, bool $sertakanPemilikUang): Collection
    {
        $daftar = collect([
            (int) ($dokumen->submitted_by ?? $dokumen->created_by ?? 0),
        ]);

        if ($sertakanPemilikUang && $dokumen instanceof PettyCash) {
            $daftar->push((int) ($dokumen->claim_requester_id ?? 0));
        }

        return $daftar
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();
    }

    private function catat(
        int $userId,
        string $type,
        string $kunciPesan,
        array $params,
        Model $dokumen,
    ): void {
        $topup = $dokumen instanceof PettyCashTopup;

        Notification::create([
            'user_id' => $userId,
            'type' => $type,
            'title' => __($kunciPesan . '.title'),
            'title_key' => $kunciPesan . '.title',
            'message' => __($kunciPesan . '.message', $params),
            'message_key' => $kunciPesan . '.message',
            'message_params' => $params,
            'module' => $topup ? self::MODULE_TOPUP : self::MODULE,
            'reference_type' => $dokumen::class,
            'reference_id' => $dokumen->id,
            'reference_public_id' => $dokumen->encrypted_id,
            'url' => $topup ? self::URL_TOPUP : self::URL,
        ]);
    }

    private function rupiah(float $nominal): string
    {
        return angka($nominal, 0);
    }

    /**
     * Menjalankan pengiriman tanpa pernah menggagalkan pemanggilnya.
     */
    private function aman(callable $aksi, string $nama): void
    {
        try {
            $aksi();
        } catch (\Throwable $e) {
            Log::error('[Petty Cash Notification] ' . $nama . ' gagal', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }
    }
}
