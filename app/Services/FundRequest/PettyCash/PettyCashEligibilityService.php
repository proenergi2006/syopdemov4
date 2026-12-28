<?php

namespace App\Services\FundRequest\PettyCash;

use App\Models\Cabang;
use App\Models\Claim;
use App\Models\PettyCashCeiling;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Penghubung antara Claim dan kas kecil
|--------------------------------------------------------------------------
| Satu tempat untuk menjawab empat pertanyaan yang muncul di banyak layar:
|
|   1. Claim ini wajib lewat petty cash?
|   2. Siapa yang MEMEGANG kas kecil sebuah cabang?
|   3. Siapa yang boleh MENGAJUKAN petty cash di cabang itu?
|   4. Siapa yang boleh MELIHAT plafon dan saldonya?
|
| Ketiga pertanyaan terakhir dahulu satu pertanyaan, dan jawabannya satu
| permission: petty_cash.create. Itu benar selama yang membuat formulir memang
| pemegang kas kecilnya sendiri. Sekarang tidak lagi -- yang membuat formulir
| adalah PEMOHON atas claim-claim miliknya sendiri, dan pemohon itu bisa siapa
| saja di cabang itu.
|
| Karena itu ketiganya kini tiga permission yang berbeda, dan memang harus
| berbeda:
|
|   petty_cash.create       boleh mengajukan petty cash. SCOPE-nya yang
|                           menentukan claim SIAPA: OWN_DATA/NONE hanya
|                           claim sendiri, OWN_DEPARTMENT menambah claim
|                           department yang bisa ia akses, OWN_CABANG/ALL
|                           seluruh claim di cabang itu. Diberikan luas --
|                           ke semua pemohon, kebanyakan dengan OWN_DATA.
|
|   petty_cash.holder       pemegang kas kecil. Dialah yang boleh MENERIMA
|                           claim kecil di cabangnya, dan yang dikabari saat
|                           saldonya menipis. Tetap sempit.
|
|   petty_cash.view_balance boleh melihat plafon dan saldo kas kecil. Pemohon
|                           TIDAK boleh: yang ia perlu tahu hanya cukup atau
|                           tidak, bukan berapa isi kas cabangnya.
|
| Kalau ketiganya dibiarkan menumpang satu permission, memberikan izin
| mengajukan kepada seluruh pemohon berarti sekaligus memberi mereka hak
| menerima claim kecil milik orang lain dan membaca isi kas cabang. Dua hal
| yang tidak pernah diminta siapa pun.
|
| PERWAKILAN DIBATASI LEVEL ROLE PEMOHONNYA, bukan hanya scope PIC-nya.
| Role level 1 dan 2 -- jajaran staf sampai supervisor -- wajib mengajukan
| petty cash-nya sendiri, jadi claim mereka TIDAK PERNAH muncul di daftar PIC
| perwakilan. Level 3 ke atas boleh diwakilkan, dan tetap boleh mengajukan
| sendiri.
|
| Sebabnya bukan kerahasiaan melainkan pertanggungjawaban: yang menerima uang
| tunainya nanti adalah yang menekan tombolnya, dan sampai tingkat supervisor
| pernyataan itu harus datang dari dirinya sendiri. Bagi branch head dan
| manager ke atas, pekerjaan administrasinya memang dikerjakan ADH -- dan
| uangnya pun diambil ADH untuk dibagikan.
|
| Ambangnya semula level 1. Dinaikkan ke level 2 pada 21 Desember 2026 atas
| hasil rapat dengan Finance: supervisor pun harus mengambil uangnya sendiri.
|
| Yang TIDAK berubah: ambang dan ada-tidaknya kas kecil tetap DITURUNKAN dari
| plafon cabangnya, bukan disetel di tabel pemetaan. Cabang tanpa plafon hidup
| -- atau yang plafonnya dinonaktifkan -- tidak punya claim yang wajib lewat
| petty cash sama sekali; claim kecilnya kembali ke jalur Finance seperti
| sebelum fitur ini ada.
|--------------------------------------------------------------------------
*/
class PettyCashEligibilityService
{
    /**
     * Pemegang kas kecil: yang boleh menerima claim kecil di cabangnya.
     */
    public const PERMISSION_PEMEGANG = 'petty_cash.holder';

    /**
     * Pemohon: boleh mengajukan petty cash atas claim miliknya sendiri.
     */
    public const PERMISSION_BUAT = 'petty_cash.create';

    /**
     * Boleh melihat plafon dan saldo kas kecil.
     */
    public const PERMISSION_SALDO = 'petty_cash.view_balance';

    /**
     * Cakupan claim yang boleh dibundel sebuah akun.
     */
    public const CLAIM_SENDIRI = 'OWN';
    public const CLAIM_DEPARTMENT = 'DEPARTMENT';
    public const CLAIM_CABANG = 'BRANCH';

    /**
     * Level role TERTINGGI yang wajib mengajukan petty cash-nya sendiri.
     *
     * Level 1 dan 2 -- staf sampai supervisor -- wajib sendiri. Level 3 ke
     * atas, yaitu branch head dan manager ke atas, boleh diwakilkan.
     */
    public const LEVEL_WAJIB_SENDIRI = 2;

    /**
     * Plafon hidup sebuah cabang, bila ada.
     */
    public function ceilingForBranch(?int $branchId): ?PettyCashCeiling
    {
        if (!$branchId || $branchId <= 0) {
            return null;
        }

        return PettyCashCeiling::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Claim ini wajib dibayar lewat petty cash.
     *
     * Dibaca dari plafon cabang claim itu, bukan dari pengaturan global:
     * ambangnya menempel pada kas kecilnya. Lihat keterangan di kepala kelas.
     */
    public function requiresPettyCash(Claim $claim): bool
    {
        $plafon = $this->ceilingForBranch((int) $claim->branch);

        if (!$plafon) {
            return false;
        }

        return (float) $claim->total_amount <= (float) $plafon->claim_threshold;
    }

    /**
     * Ambang claim yang berlaku di sebuah cabang, bila kas kecilnya ada.
     */
    public function thresholdForBranch(?int $branchId): ?float
    {
        $plafon = $this->ceilingForBranch($branchId);

        return $plafon ? (float) $plafon->claim_threshold : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Pemegang kas kecil
    |--------------------------------------------------------------------------
    */

    /**
     * Akun ini pemegang kas kecil cabang tersebut.
     *
     * Dua syarat, dan keduanya harus terpenuhi:
     *
     *   1. memegang permission petty_cash.holder;
     *   2. cabangnya termasuk cabang yang bisa ia akses.
     *
     * Syarat kedua perlu disebut terpisah karena permission itu tidak memakai
     * scope -- ia menjawab "boleh memegang kas kecil", bukan "kas kecil yang
     * mana". Tanpa pemeriksaan cabang, ADH Sulawesi akan bisa menerima claim
     * kecil Palembang atas kas kecil yang bukan pegangannya.
     */
    public function isHolderFor(?User $user, ?int $branchId): bool
    {
        return $this->punyaIzinDiCabang($user, $branchId, self::PERMISSION_PEMEGANG);
    }

    /**
     * Cabang yang kas kecilnya dipegang akun ini.
     *
     * @return Collection<int, int>
     */
    public function holderBranchIds(?User $user): Collection
    {
        return $this->cabangBerplafon($user, self::PERMISSION_PEMEGANG);
    }

    /**
     * Cabang pegangan akun ini, BESERTA ada tidaknya plafon di masing-masing.
     *
     * holderBranchIds() hanya memulangkan cabang yang plafonnya sudah hidup,
     * dan untuk menjaga penerimaan claim itu memang benar: cabang tanpa plafon
     * tidak punya kas kecil untuk menerima apa pun.
     *
     * Tetapi sebagai ISIAN PILIHAN CABANG pada formulir top up, penyaringan
     * itu menghilangkan cabangnya tanpa sepatah kata. Pemegang kas kecil tiga
     * cabang yang satu di antaranya belum diatur plafonnya hanya melihat dua --
     * dan tidak punya cara membedakan "plafonnya belum diatur" dari "cabang itu
     * memang bukan pegangan saya". Yang pertama bisa ia urus sendiri ke Master
     * Plafon Petty Cash; yang kedua tidak.
     *
     * Karena itu di sini cabangnya DIPULANGKAN SEMUA, dan ada tidaknya plafon
     * menjadi keterangan, bukan penyaring. Yang menolak penyimpanan tetap
     * server -- lihat ceilingState() dan store() di PettyCashTopupController.
     *
     * @return Collection<int, array{id: int, name: string, has_ceiling: bool}>
     */
    public function holderBranchesWithCeilingFlag(?User $user): Collection
    {
        if (!$user || !$user->hasPermission(self::PERMISSION_PEMEGANG)) {
            return collect();
        }

        $cabangId = $user->accessibleBranchIds()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($cabangId->isEmpty()) {
            return collect();
        }

        $nama = Cabang::query()
            ->whereIn('id', $cabangId->all())
            ->pluck('nama_cabang', 'id');

        $berplafon = PettyCashCeiling::query()
            ->where('is_active', true)
            ->whereIn('branch_id', $cabangId->all())
            ->pluck('branch_id')
            ->map(fn ($id): int => (int) $id);

        return $cabangId
            ->map(fn (int $id): array => [
                'id' => $id,
                'name' => (string) ($nama[$id] ?? $id),
                'has_ceiling' => $berplafon->contains($id),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Pemohon
    |--------------------------------------------------------------------------
    */

    /**
     * Akun ini boleh mengajukan petty cash di cabang tersebut.
     */
    public function canCreateIn(?User $user, ?int $branchId): bool
    {
        return $this->punyaIzinDiCabang($user, $branchId, self::PERMISSION_BUAT);
    }

    /**
     * Cabang tempat akun ini boleh mengajukan petty cash.
     *
     * Hanya cabang yang benar-benar punya plafon hidup -- dipakai mengisi
     * pilihan cabang pada formulir dan memutuskan tombol "Buat" perlu
     * ditampilkan atau tidak.
     *
     * @return Collection<int, int>
     */
    public function createBranchIds(?User $user): Collection
    {
        return $this->cabangBerplafon($user, self::PERMISSION_BUAT);
    }

    /*
    |--------------------------------------------------------------------------
    | Saldo
    |--------------------------------------------------------------------------
    */

    /**
     * Akun ini boleh melihat plafon dan saldo kas kecil.
     *
     * Satu jawaban untuk seluruh cabang, bukan per cabang: yang dijaga di
     * sini apakah angkanya boleh ia lihat sama sekali. Cabang MANA yang ia
     * lihat tetap disaring cabang yang bisa ia akses -- lihat
     * balanceBranchIds().
     */
    public function canViewBalance(?User $user): bool
    {
        return (bool) $user?->hasPermission(self::PERMISSION_SALDO);
    }

    /**
     * Cabang yang plafon dan saldonya boleh dilihat akun ini.
     *
     * @return Collection<int, int>
     */
    public function balanceBranchIds(?User $user): Collection
    {
        return $this->cabangBerplafon($user, self::PERMISSION_SALDO);
    }

    /*
    |--------------------------------------------------------------------------
    | Claim yang siap diajukan
    |--------------------------------------------------------------------------
    */

    /**
     * Claim yang siap dimasukkan ke formulir petty cash.
     *
     * Syaratnya:
     *
     *   - BOLEH DIBUNDEL AKUN ITU, bila $user diberikan -- claim sendiri
     *     selalu, claim orang lain sejauh scope permissionnya dan selama
     *     pemohonnya bukan role level 1 atau 2;
     *   - sudah DITERIMA (RECEIVED) -- bukan sekadar disetujui, karena di
     *     tahap penerimaanlah nominalnya terakhir bisa berubah;
     *   - nominalnya tidak melebihi ambang cabang itu;
     *   - cabangnya sama;
     *   - belum terikat formulir petty cash yang masih hidup.
     *
     * Syarat terakhir itulah yang membuat claim yang sudah masuk DRAFT orang
     * lain tidak bisa dipilih lagi: pasangannya tercatat sejak formulirnya
     * disimpan, bukan sejak diajukan. Dibaca dari petty_cash_claims.released_at,
     * bukan dari status formulirnya -- itulah kolom yang dijaga indeks unik,
     * jadi daftar ini dan penolakan database tidak pernah berbeda pendapat.
     *
     * @param  array<int>  $kecuali  claim yang tetap ditawarkan walau terikat
     * @param  User|null   $user     yang akan membundelnya; null = tanpa saringan
     *                               kepemilikan sama sekali (dipakai menghitung
     *                               antrean claim sebuah cabang)
     * @return Collection<int, Claim>
     */
    public function eligibleClaims(
        int $branchId,
        array $kecuali = [],
        ?User $user = null,
    ): Collection {
        $plafon = $this->ceilingForBranch($branchId);

        if (!$plafon) {
            return collect();
        }

        $cakupan = $user ? $this->claimScope($user) : null;

        $hasil = Claim::query()
            ->whereNull('deleted_at')
            ->where('branch', (string) $branchId)
            /*
            | APPROVED, bukan hanya RECEIVED.
            |
            | Claim kecil tidak lewat meja penerimaan Finance -- lihat
            | pettyCashBlockingReceipt(). Kalau syaratnya tetap RECEIVED,
            | tidak akan ada satu pun claim yang bisa dibundel, dan kas
            | kecilnya tidak akan pernah terpakai.
            |
            | RECEIVED tetap ikut: claim yang sudah terlanjur diterima
            | sebelum aturan ini berlaku harus tetap bisa dibundel.
            */
            ->whereIn('status', [Claim::STATUS_APPROVED, Claim::STATUS_RECEIVED])
            ->where('total_amount', '<=', (float) $plafon->claim_threshold)
            ->where('total_amount', '>', 0)
            ->when(
                $cakupan === self::CLAIM_SENDIRI,

                /*
                | created_by, bukan submitted_by: yang disebut "pemohon" di
                | seluruh layar claim adalah pembuatnya, dan kolom itulah yang
                | dibaca creator() pada baris daftarnya. Memakai submitted_by
                | akan membuat claim yang diajukan atasan atas nama seseorang
                | hilang dari daftar orang itu tanpa sebab yang terlihat.
                */
                fn ($query) => $query->where('claims.created_by', $user->id),
            )
            ->when(
                $cakupan === self::CLAIM_DEPARTMENT,

                /*
                | Claim sendiri tetap ikut walau department-nya di luar
                | jangkauan: tanggung jawab sendiri tidak pernah bergantung
                | pada penugasan department.
                */
                fn ($query) => $query->where(function ($dalam) use ($user) {
                    $dalam
                        ->where('claims.created_by', $user->id)
                        ->orWhereIn(
                            'claims.department_id',
                            $user->accessibleDepartmentIds()->all(),
                        );
                }),
            )
            ->where(function ($query) use ($kecuali) {
                $query->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('petty_cash_claims')
                        ->whereColumn('petty_cash_claims.claim_id', 'claims.id')
                        ->whereNull('petty_cash_claims.released_at');
                });

                /*
                | Claim yang sudah ada di formulir yang sedang DIUBAH tetap
                | ditawarkan -- kalau tidak, membuka formulir untuk disunting
                | akan memperlihatkan isinya sendiri sebagai tidak tersedia.
                */
                if ($kecuali !== []) {
                    $query->orWhereIn('claims.id', $kecuali);
                }
            })
            ->with([
                'creator:id,name,username',
                'departmentData:id,nama,kode',

                /*
                | claim_id wajib ikut terpilih: tanpa kolom itu Eloquent tidak
                | punya cara memasangkan barisnya kembali ke claimnya, dan
                | seluruh rincian pulang kosong tanpa satu pun galat.
                |
                | Baris yang sudah dihapus tidak ikut dengan sendirinya --
                | ClaimItem memakai SoftDeletes.
                */
                'items:id,claim_id,date,description,amount,transaction_category_id',

                /*
                | Keterangan transaksi tiap baris, beserta keterangan
                | HEADERNYA sebagai cadangan.
                |
                | Keduanya perlu. claim_items.transaction_category_id yang
                | kosong bukan berarti belum diisi, melainkan IKUT HEADERNYA
                | -- begitulah baris yang dibuat sebelum keterangan transaksi
                | pindah ke tingkat baris. Memuat yang per baris saja membuat
                | seluruh claim lama tampil tanpa keterangan sama sekali.
                */
                'items.transactionCategory:id,name',
                'transactionCategory:id,name',
            ])
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        if ($cakupan === null || $cakupan === self::CLAIM_SENDIRI) {
            return $hasil;
        }

        /*
        | Saringan terakhir: claim milik role level 1 dan 2 dibuang.
        |
        | Dikerjakan di PHP, bukan di SQL, dan itu bukan kemalasan. "Level
        | sebuah akun" bukan satu kolom: ia gabungan users.id_role dan seluruh
        | baris user_roles, dan aturannya -- wajib sendiri hanya bila SELURUH
        | rolenya level 1 atau 2 -- tidak punya bentuk SQL yang masih bisa
        | dibaca orang. Daftarnya pun pendek, dibatasi cabang dan ambang
        | nominal.
        |
        | Claim sendiri tidak pernah ikut terbuang, berapa pun levelnya.
        */
        $wajibSendiri = $this->wajibBuatSendiri(
            $hasil->pluck('created_by')->all(),
        );

        return $hasil
            ->filter(fn (Claim $c): bool => (int) $c->created_by === (int) $user->id
                || !($wajibSendiri[(int) $c->created_by] ?? false))
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Perwakilan
    |--------------------------------------------------------------------------
    */

    /**
     * Cakupan claim yang boleh dibundel akun ini.
     *
     * Dibaca dari SCOPE permission petty_cash.create, bukan dari permission
     * tersendiri. Dengan begitu "siapa boleh mewakilkan siapa" diatur di layar
     * yang sama dengan seluruh wewenang lain, dan tidak ada tabel pemetaan
     * kedua yang harus dijaga sependapat.
     *
     * OWN_CABANG di sini berarti CABANG saja, tanpa department -- berbeda dari
     * artinya pada penyaring daftar dokumen. Disengaja: satu formulir petty
     * cash memang memuat claim dari banyak department sekaligus, dan ADH yang
     * duduk di Finance tidak akan pernah bisa membundel claim IT kalau
     * department ikut menyaring. Yang butuh batas department punya pilihannya
     * sendiri, yaitu OWN_DEPARTMENT.
     */
    public function claimScope(?User $user): string
    {
        if (!$user) {
            return self::CLAIM_SENDIRI;
        }

        $scope = strtoupper(trim((string) $user->getPermissionScope(self::PERMISSION_BUAT)));

        return match ($scope) {
            'ALL', 'OWN_CABANG' => self::CLAIM_CABANG,
            'OWN_DEPARTMENT', 'ASSIGNED_DEPARTMENTS' => self::CLAIM_DEPARTMENT,
            default => self::CLAIM_SENDIRI,
        };
    }

    /**
     * Akun ini boleh membundel claim tersebut.
     *
     * Dipakai PettyCashService saat menyimpan -- penyaring daftar menentukan
     * apa yang TERLIHAT, yang ini menolak apa yang TERKIRIM. Keduanya harus
     * ada: claim_ids datang dari layar, dan apa pun yang datang dari layar
     * bisa diganti sebelum sampai.
     *
     * Cabangnya TIDAK diperiksa di sini -- itu syarat tersendiri dengan
     * pesannya sendiri di PettyCashService::assertClaimLayak().
     */
    public function bolehBundelClaim(?User $user, Claim $claim): bool
    {
        if (!$user) {
            return false;
        }

        if ((int) $claim->created_by === (int) $user->id) {
            return true;
        }

        $cakupan = $this->claimScope($user);

        if ($cakupan === self::CLAIM_SENDIRI) {
            return false;
        }

        if ($cakupan === self::CLAIM_DEPARTMENT
            && !$user->accessibleDepartmentIds()->contains((int) $claim->department_id)) {
            return false;
        }

        $wajibSendiri = $this->wajibBuatSendiri([(int) $claim->created_by]);

        return !($wajibSendiri[(int) $claim->created_by] ?? false);
    }

    /**
     * Akun-akun yang wajib mengajukan petty cash-nya sendiri.
     *
     * Wajib sendiri bila SELURUH rolenya berlevel 1 atau 2 -- staf sampai
     * supervisor. Satu saja role yang levelnya lebih tinggi -- atau belum
     * diisi levelnya -- sudah membuatnya boleh diwakilkan.
     *
     * Arahnya sengaja begitu: yang tidak diketahui levelnya TIDAK ditahan.
     * Ditahan, claimnya akan menghilang dari daftar PIC tanpa sebab yang
     * terlihat, dan kalau akun itu sendiri tidak memegang izin mengajukan,
     * claimnya tidak akan pernah bisa dibayar dari kas kecil oleh siapa pun.
     *
     * @param  array<int|string|null>  $userIds
     * @return array<int, bool>  user_id => wajib sendiri
     */
    public function wajibBuatSendiri(array $userIds): array
    {
        $userIds = collect($userIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($userIds->isEmpty()) {
            return [];
        }

        /* Dua kueri, dan tetap dua berapa pun panjang daftarnya. */
        $levelRole = DB::table('roles')->pluck('level', 'id');

        $baris = DB::table('users')
            ->leftJoin('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->whereIn('users.id', $userIds->all())
            ->get(['users.id as user_id', 'users.id_role', 'user_roles.role_id']);

        $levelPerAkun = [];

        foreach ($baris as $b) {
            foreach ([$b->id_role, $b->role_id] as $roleId) {
                if (!$roleId) {
                    continue;
                }

                $levelPerAkun[(int) $b->user_id][] = $levelRole[$roleId] ?? null;
            }
        }

        $hasil = [];

        foreach ($userIds as $id) {
            $level = $levelPerAkun[$id] ?? [];

            $hasil[$id] = $level !== []
                && !collect($level)->contains(
                    fn ($l): bool => $l === null || (int) $l > self::LEVEL_WAJIB_SENDIRI,
                );
        }

        return $hasil;
    }

    /**
     * Formulir petty cash hidup yang sudah memakai claim ini, bila ada.
     *
     * Dipakai menyusun pesan penolakan: "sudah dipakai PTC/SLW/FIN/26/XI/003"
     * jauh lebih berguna daripada "claim tidak tersedia".
     */
    public function livePettyCashNumberFor(int $claimId): ?string
    {
        return DB::table('petty_cash_claims as pcc')
            ->join('petty_cashes as pc', 'pc.id', '=', 'pcc.petty_cash_id')
            ->where('pcc.claim_id', $claimId)
            ->whereNull('pcc.released_at')
            ->value('pc.petty_cash_number');
    }

    /*
    |--------------------------------------------------------------------------
    | Dalam
    |--------------------------------------------------------------------------
    */

    /**
     * Memegang permission itu DAN cabangnya bisa ia akses.
     *
     * Dua syarat yang selalu berjalan bersama untuk ketiga permission kas
     * kecil, karena tidak satu pun dari ketiganya memakai scope.
     */
    private function punyaIzinDiCabang(?User $user, ?int $branchId, string $permission): bool
    {
        if (!$user || !$branchId || $branchId <= 0) {
            return false;
        }

        if (!$user->hasPermission($permission)) {
            return false;
        }

        return $user->accessibleBranchIds()->contains((int) $branchId);
    }

    /**
     * Cabang yang bisa diakses akun ini DAN plafonnya hidup.
     *
     * Plafonnya harus hidup, bukan hanya ada: cabang yang kas kecilnya
     * dinonaktifkan tidak boleh muncul sebagai pilihan mana pun, kalau tidak
     * formulirnya akan ditolak server sesudah terlanjur terisi.
     *
     * @return Collection<int, int>
     */
    private function cabangBerplafon(?User $user, string $permission): Collection
    {
        if (!$user || !$user->hasPermission($permission)) {
            return collect();
        }

        $punyaPlafon = PettyCashCeiling::query()
            ->where('is_active', true)
            ->pluck('branch_id')
            ->map(fn ($id): int => (int) $id);

        return $user->accessibleBranchIds()
            ->filter(fn (int $id): bool => $punyaPlafon->contains($id))
            ->values();
    }
}
