<?php

namespace App\Services\OtherPayment;

use App\Models\OtherPayment;
use App\Models\OtherPaymentApproval;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Lonceng aplikasi untuk Other Payment
|--------------------------------------------------------------------------
| LONCENG SAJA, TANPA EMAIL.
|
| FPU, Claim, dan Realisasi masing-masing punya sepasang servis -- satu
| notifikasi, satu email. Other Payment sengaja hanya punya yang pertama: ia dokumen
| internal Finance yang penggarapnya duduk di aplikasi ini sepanjang hari,
| dan email kedua untuk tiap langkahnya hanya menambah kotak masuk tanpa
| mempercepat satu pun keputusan. Kalau kelak dibutuhkan, yang ditambahkan
| adalah OtherPaymentMailService di sebelahnya -- bukan pengiriman email dari dalam
| servis ini.
|
| SUMBER PENERIMA ADALAH BARIS other_payment_approvals, BUKAN MATRIKSNYA.
|
| Rantai approval dibekukan saat voucher diajukan. Membaca matriks berarti
| mengabari orang menurut keadaan matriks HARI INI, sedangkan yang berhak
| memutuskan adalah orang yang tercatat pada rantai saat itu. Keduanya
| berbeda setiap kali admin menyunting matriksnya, dan yang kedua yang benar.
|
| KABAR YANG GAGAL TIDAK BOLEH MENGGAGALKAN TINDAKANNYA. Seluruh pemanggil
| membungkusnya dengan try/catch dan hanya mencatat ke log: saat servis ini
| dipanggil, vouchernya sudah berpindah tangan.
|--------------------------------------------------------------------------
*/
class OtherPaymentNotificationService
{
    private const MODULE = 'other_payment';

    private const URL = '/cash_bank/other_payment';

    /*
    |--------------------------------------------------------------------------
    | Ke approver: ada yang menunggu di meja Anda
    |--------------------------------------------------------------------------
    */

    /**
     * Dipanggil sesudah voucher diajukan, dan sesudah satu tahap selesai
     * sehingga tahap berikutnya menjadi giliran.
     */
    public function mintaApproval(OtherPayment $otherPayment): void
    {
        $baris = $this->barisTahapBerjalan($otherPayment);

        if ($baris->isEmpty()) {
            Log::warning('[Other Payment Notifikasi] Tidak ada baris approval WAITING', [
                'other_payment_id' => $otherPayment->id,
                'other_payment_number' => $otherPayment->other_payment_number,
            ]);

            return;
        }

        /*
        | unique('id') mencegah kabar ganda bagi orang yang terpilih dua
        | kali pada tahap yang sama -- sekali sebagai dirinya, sekali lewat
        | rolenya.
        */
        $penerima = $baris
            ->flatMap(fn (OtherPaymentApproval $a): Collection => $this->resolveApproverUsers($a))
            ->filter(fn ($u): bool => $u instanceof User)
            ->unique('id')
            ->values();

        if ($penerima->isEmpty()) {
            Log::warning('[Other Payment Notifikasi] Approver tidak ditemukan', [
                'other_payment_id' => $otherPayment->id,
                'other_payment_number' => $otherPayment->other_payment_number,
                'baris' => $baris
                    ->map(fn (OtherPaymentApproval $a): array => [
                        'approval_id' => $a->id,
                        'approver_type' => $a->approver_type,
                        'approver_id' => $a->approver_id,
                        'label' => $a->label,
                    ])
                    ->values()
                    ->all(),
            ]);

            return;
        }

        $tahap = (int) $baris->first()->step_order;
        $label = $baris->pluck('label')->filter()->first();

        foreach ($penerima as $orang) {
            /*
            | Satu voucher, satu kabar yang belum dibaca.
            |
            | Approver yang sudah punya pemberitahuan belum terbaca untuk
            | voucher ini tidak dikabari lagi. Tanpa penjaga ini, satu
            | voucher yang maju-mundur beberapa kali akan menumpuk di
            | loncengnya dan mendorong voucher lain keluar dari pandangan.
            */
            $sudahAda = Notification::query()
                ->where('user_id', $orang->id)
                ->where('type', 'other_payment_approval')
                ->where('reference_type', OtherPayment::class)
                ->where('reference_id', $otherPayment->id)
                ->whereNull('read_at')
                ->exists();

            if ($sudahAda) {
                continue;
            }

            $params = [
                'other_payment_number' => $this->nomor($otherPayment),
                'step_order' => $tahap,
            ];

            if ($label) {
                $params['step_label'] = $label;
            }

            $kunciPesan = $label
                ? 'notification_messages.other_payment.approval_request.message_with_label'
                : 'notification_messages.other_payment.approval_request.message_without_label';

            $this->simpan(
                $orang->id,
                'other_payment_approval',
                'notification_messages.other_payment.approval_request.title',
                $kunciPesan,
                $params,
                $otherPayment,
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ke pemohon: dokumen Anda bergerak
    |--------------------------------------------------------------------------
    */

    /**
     * Satu tahap disetujui.
     *
     * $masihMenunggu membedakan "maju satu langkah" dari "selesai seluruhnya"
     * -- dua kabar yang sangat berbeda artinya bagi pemohon, dan kalimat yang
     * menyamakan keduanya membuat ia mengira uangnya sudah bisa cair.
     */
    public function tahapDisetujui(
        OtherPayment $otherPayment,
        User $approver,
        OtherPaymentApproval $baris,
        bool $masihMenunggu,
    ): void {
        $pemohon = $this->pemohonId($otherPayment);

        if (!$pemohon) {
            return;
        }

        $kelompok = $masihMenunggu ? 'approval_step_pending' : 'approval_step_final';

        $this->simpan(
            $pemohon,
            $masihMenunggu ? 'other_payment_approval_step_approved' : 'other_payment_approved',
            "notification_messages.other_payment.{$kelompok}.title",
            "notification_messages.other_payment.{$kelompok}.message",
            [
                'other_payment_number' => $this->nomor($otherPayment),
                'approver_name' => $approver->name ?? '-',
                'step_order' => (int) $baris->step_order,
            ],
            $otherPayment,
        );
    }

    /** Vouchernya ditolak. */
    public function ditolak(OtherPayment $otherPayment, User $penolak): void
    {
        $pemohon = $this->pemohonId($otherPayment);

        if (!$pemohon) {
            return;
        }

        $this->simpan(
            $pemohon,
            'other_payment_rejected',
            'notification_messages.other_payment.rejected.title',
            'notification_messages.other_payment.rejected.message',
            [
                'other_payment_number' => $this->nomor($otherPayment),
                'rejecter_name' => $penolak->name ?? '-',
            ],
            $otherPayment,
        );
    }

    /**
     * Vouchernya dibatalkan sesudah disetujui penuh.
     *
     * Kabarnya ke PEMBUATNYA, bukan ke para approver. Yang mereka setujui
     * memang sudah berlalu; yang perlu tahu vouchernya tidak lagi berlaku --
     * dan bahwa dokumennya sudah dicabut dari Accurate -- adalah orang yang
     * membuatnya, karena dialah yang akan ditanyai.
     */
    public function dibatalkan(OtherPayment $otherPayment, User $pembatal): void
    {
        $pemohon = $this->pemohonId($otherPayment);

        if (!$pemohon) {
            return;
        }

        /* Pembatalnya sendiri tidak perlu dikabari tindakannya sendiri. */
        if ((int) $pemohon === (int) $pembatal->id) {
            return;
        }

        $this->simpan(
            $pemohon,
            'other_payment_cancelled',
            'notification_messages.other_payment.cancelled.title',
            'notification_messages.other_payment.cancelled.message',
            [
                'other_payment_number' => $this->nomor($otherPayment),
                'canceller_name' => $pembatal->name ?? '-',
            ],
            $otherPayment,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Baris approval -> daftar pengguna
    |--------------------------------------------------------------------------
    | Publik dengan sengaja: RevisionNotifier meminta pengetahuan ini sebagai
    | callable, supaya ia sendiri tidak perlu tahu sedang mengurus modul yang
    | mana. Lihat keterangan di kepala servis itu.
    |--------------------------------------------------------------------------
    */

    /** @return Collection<int, User> */
    public function resolveApproverUsers(OtherPaymentApproval $baris): Collection
    {
        if (!$baris->approver_id) {
            return collect();
        }

        $tipe = strtoupper(trim((string) $baris->approver_type));

        if ($tipe === OtherPaymentApproval::APPROVER_TYPE_USER) {
            return User::query()->whereKey($baris->approver_id)->get();
        }

        if ($tipe === OtherPaymentApproval::APPROVER_TYPE_ROLE) {
            return $this->penggunaBerrole((int) $baris->approver_id);
        }

        return collect();
    }

    /*
    |--------------------------------------------------------------------------
    | Bagian dalam
    |--------------------------------------------------------------------------
    */

    /**
     * Seluruh baris pada tahap terendah yang masih menunggu.
     *
     * @return Collection<int, OtherPaymentApproval>
     */
    private function barisTahapBerjalan(OtherPayment $otherPayment): Collection
    {
        $tahap = OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->where('status', OtherPaymentApproval::STATUS_WAITING)
            ->min('step_order');

        if ($tahap === null) {
            return collect();
        }

        return OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->where('step_order', (int) $tahap)
            ->where('status', OtherPaymentApproval::STATUS_WAITING)
            ->orderBy('id')
            ->get();
    }

    /**
     * Pengguna aktif yang memegang sebuah role.
     *
     * Dua tabel lama ikut dibaca (`role_user`, kolom `users.role_id`) karena
     * basis data ini pernah memakai keduanya; yang tidak ada dilewati lewat
     * Schema, bukan lewat try/catch.
     *
     * @return Collection<int, User>
     */
    private function penggunaBerrole(int $roleId): Collection
    {
        if ($roleId <= 0) {
            return collect();
        }

        $idPengguna = collect();

        if (Schema::hasTable('user_roles')) {
            $idPengguna = $idPengguna->merge(
                DB::table('user_roles')->where('role_id', $roleId)->pluck('user_id'),
            );
        }

        if (Schema::hasTable('role_user')) {
            $idPengguna = $idPengguna->merge(
                DB::table('role_user')->where('role_id', $roleId)->pluck('user_id'),
            );
        }

        if (Schema::hasColumn('users', 'role_id')) {
            $idPengguna = $idPengguna->merge(
                User::query()->where('role_id', $roleId)->pluck('id'),
            );
        }

        $idPengguna = $idPengguna
            ->filter(fn ($id): bool => $id !== null && (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($idPengguna->isEmpty()) {
            return collect();
        }

        $query = User::query()->whereIn('id', $idPengguna);

        /*
        | Akun nonaktif tidak dikabari. Ia tidak bisa masuk untuk
        | menindaklanjutinya, dan kabar yang tidak akan pernah dibaca hanya
        | membuat angka lonceng tidak pernah turun.
        */
        if (Schema::hasColumn('users', 'is_active')) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    /**
     * Pemohon: yang menekan Ajukan, dengan pembuatnya sebagai cadangan.
     */
    private function pemohonId(OtherPayment $otherPayment): ?int
    {
        $id = $otherPayment->submitted_by ?? $otherPayment->created_by ?? null;

        return $id ? (int) $id : null;
    }

    private function nomor(OtherPayment $otherPayment): string
    {
        return (string) ($otherPayment->other_payment_number ?: '-');
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function simpan(
        int $userId,
        string $jenis,
        string $kunciJudul,
        string $kunciPesan,
        array $params,
        OtherPayment $otherPayment,
    ): void {
        Notification::create([
            'user_id' => $userId,
            'type' => $jenis,

            /*
            | Teks DAN kuncinya sama-sama disimpan.
            |
            | Teksnya supaya pemberitahuan lama tetap terbaca apa adanya;
            | kuncinya supaya layar bisa menerjemahkan ulang ke bahasa yang
            | sedang dipakai pembacanya. Menyimpan salah satu saja berarti
            | memilih antara riwayat yang beku dan riwayat yang hilang.
            */
            'title' => __($kunciJudul, $params),
            'title_key' => $kunciJudul,

            'message' => __($kunciPesan, $params),
            'message_key' => $kunciPesan,
            'message_params' => $params,

            'module' => self::MODULE,
            'reference_type' => OtherPayment::class,
            'reference_id' => $otherPayment->id,
            'reference_public_id' => $otherPayment->encrypted_id,
            'url' => self::URL,
        ]);
    }
}
