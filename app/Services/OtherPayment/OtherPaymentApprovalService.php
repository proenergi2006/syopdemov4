<?php

namespace App\Services\OtherPayment;

use App\Models\OtherPayment;
use App\Models\OtherPaymentApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| Mesin approval Other Payment
|--------------------------------------------------------------------------
| Bekerja di atas baris other_payment_approvals hasil generator, mengikuti perilaku
| yang sama dengan FPU, Claim, Realisasi, dan Petty Cash:
|
|   mode ANY   cukup satu approver pada satu tingkat
|   mode ALL   menunggu seluruh approver pada tingkat itu
|
| Satu penolakan menghentikan seluruh rantai. Tidak ada "ditolak sebagian".
|--------------------------------------------------------------------------
*/
class OtherPaymentApprovalService
{
    /**
     * Nomor tingkat yang sedang ditunggu, atau null bila tidak ada lagi.
     */
    public function stepBerjalan(OtherPayment $otherPayment): ?int
    {
        $stepOrder = OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->where('status', OtherPaymentApproval::STATUS_WAITING)
            ->min('step_order');

        return $stepOrder !== null ? (int) $stepOrder : null;
    }

    /**
     * Seluruh baris yang sedang ditunggu pada tingkat berjalan.
     *
     * $kunci mengunci barisnya sampai transaksi selesai. Dipakai saat
     * menyetujui: dua approver pada tingkat ANY yang menekan tombol pada
     * saat yang hampir bersamaan akan sama-sama lolos pemeriksaan kalau
     * barisnya tidak dikunci, dan dokumennya maju dua tingkat sekaligus.
     */
    public function barisMenunggu(
        OtherPayment $otherPayment,
        bool $kunci = false,
    ): Collection {
        $step = $this->stepBerjalan($otherPayment);

        if ($step === null) {
            return new Collection();
        }

        $query = OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->where('step_order', $step)
            ->where('status', OtherPaymentApproval::STATUS_WAITING)
            ->orderBy('id');

        if ($kunci) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /**
     * Baris yang boleh ditindak orang ini sekarang, bila ada.
     */
    public function barisMilikUser(
        OtherPayment $otherPayment,
        User $user,
        bool $kunci = false,
    ): ?OtherPaymentApproval {
        /*
        | Pemohon tidak pernah menjadi approver dokumennya sendiri.
        |
        | Generator sudah membuang step-nya saat dokumen diajukan; penjaga ini
        | untuk yang tidak terlihat saat itu -- baris bertipe ROLE disimpan
        | sebagai role, dan seseorang bisa DIBERI role itu sesudah dokumennya
        | diajukan. Tanpa penjaga ini, ia lalu bisa menyetujui vouchernya
        | sendiri tanpa seorang pun menyadarinya.
        */
        if ($this->pemohon($otherPayment, $user)) {
            return null;
        }

        return $this
            ->barisMenunggu($otherPayment, $kunci)
            ->first(fn (OtherPaymentApproval $baris): bool => $this->bolehMenindak($baris, $user));
    }

    /**
     * Orang ini yang mengajukan vouchernya.
     *
     * submitted_by lebih dipercaya daripada created_by: yang menekan tombol
     * Ajukan-lah yang mengajukan, sekalipun vouchernya diketik orang lain.
     */
    public function pemohon(OtherPayment $otherPayment, User $user): bool
    {
        $pemohon = (int) ($otherPayment->submitted_by ?? $otherPayment->created_by ?? 0);

        return $pemohon > 0 && $pemohon === (int) $user->id;
    }

    public function bolehMenindak(OtherPaymentApproval $baris, User $user): bool
    {
        if (strtoupper((string) $baris->status) !== OtherPaymentApproval::STATUS_WAITING) {
            return false;
        }

        $tipe = strtoupper(trim((string) $baris->approver_type));

        if ($tipe === OtherPaymentApproval::APPROVER_TYPE_USER) {
            return (int) $baris->approver_id === (int) $user->id;
        }

        if ($tipe === OtherPaymentApproval::APPROVER_TYPE_ROLE) {
            return $this->punyaRole($user, (int) $baris->approver_id);
        }

        return false;
    }

    /**
     * Menyetujui tingkat yang sedang ditunggu.
     *
     * @return array{
     *     approval: OtherPaymentApproval,
     *     step_completed: bool,
     *     has_pending_approval: bool,
     *     is_final_approved: bool,
     *     next_step_order: int|null
     * }
     *
     * @throws ValidationException
     */
    public function setujui(
        OtherPayment $otherPayment,
        User $user,
        ?string $catatan = null,
    ): array {
        $baris = $this->barisMilikUser($otherPayment, $user, true);

        if (!$baris) {
            throw ValidationException::withMessages([
                'approval' => [__('other_payment_messages.approval_not_yours')],
            ]);
        }

        /*
        | Tanda tangan digital wajib ada SEBELUM menyetujui, bukan sesudah.
        |
        | Cetakan voucher memuat tanda tangan tiap penyetuju. Approval tanpa
        | tanda tangan menghasilkan cetakan dengan kolom kosong yang tidak
        | bisa diisi lagi -- dan dokumen itu sudah telanjur berjalan.
        */
        if (empty($user->signature_path)) {
            throw ValidationException::withMessages([
                'signature' => [__('other_payment_messages.approval_no_signature')],
            ]);
        }

        $catatan = $this->bersihkanCatatan($catatan);

        $mode = strtoupper(trim(
            (string) ($baris->approval_mode ?: OtherPaymentApproval::APPROVAL_MODE_ANY),
        ));

        $baris->update([
            'status' => OtherPaymentApproval::STATUS_APPROVED,
            'approver_name_snapshot' => $user->name,
            'signature_path' => $user->signature_path,
            'signed_at' => now(),
            'approved_at' => now(),
            'rejected_at' => null,
            'notes' => $catatan,
        ]);

        /*
        | Mode ANY: satu approver cukup. Sisanya pada tingkat yang sama
        | ditandai SKIPPED -- bukan dihapus, supaya riwayatnya tetap memuat
        | siapa saja yang sebenarnya berhak dan tidak jadi menindak.
        */
        if ($mode === OtherPaymentApproval::APPROVAL_MODE_ANY) {
            OtherPaymentApproval::query()
                ->where('other_payment_id', $otherPayment->id)
                ->where('step_order', $baris->step_order)
                ->whereKeyNot($baris->id)
                ->where('status', OtherPaymentApproval::STATUS_WAITING)
                ->update([
                    'status' => OtherPaymentApproval::STATUS_SKIPPED,
                    'notes' => __('other_payment_messages.approval_skipped_any', [
                        'name' => $user->name ?? 'approver',
                    ]),
                    'updated_at' => now(),
                ]);
        }

        $masihMenunggu = OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->where('step_order', $baris->step_order)
            ->where('status', OtherPaymentApproval::STATUS_WAITING)
            ->exists();

        /* Mode ALL: masih ada approver lain pada tingkat ini. */
        if ($masihMenunggu) {
            return [
                'approval' => $baris->fresh(),
                'step_completed' => false,
                'has_pending_approval' => true,
                'is_final_approved' => false,
                'next_step_order' => null,
            ];
        }

        $berikutnya = OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->where('status', OtherPaymentApproval::STATUS_PENDING)
            ->where('step_order', '>', $baris->step_order)
            ->min('step_order');

        if ($berikutnya !== null) {
            OtherPaymentApproval::query()
                ->where('other_payment_id', $otherPayment->id)
                ->where('step_order', (int) $berikutnya)
                ->where('status', OtherPaymentApproval::STATUS_PENDING)
                ->update([
                    'status' => OtherPaymentApproval::STATUS_WAITING,
                    'updated_at' => now(),
                ]);

            return [
                'approval' => $baris->fresh(),
                'step_completed' => true,
                'has_pending_approval' => true,
                'is_final_approved' => false,
                'next_step_order' => (int) $berikutnya,
            ];
        }

        $this->tandaiDisetujui($otherPayment, $user);

        return [
            'approval' => $baris->fresh(),
            'step_completed' => true,
            'has_pending_approval' => false,
            'is_final_approved' => true,
            'next_step_order' => null,
        ];
    }

    /**
     * Menolak. Satu penolakan menghentikan seluruh rantai.
     *
     * @throws ValidationException
     */
    public function tolak(
        OtherPayment $otherPayment,
        User $user,
        ?string $catatan = null,
    ): OtherPaymentApproval {
        $baris = $this->barisMilikUser($otherPayment, $user, true);

        if (!$baris) {
            throw ValidationException::withMessages([
                'approval' => [__('other_payment_messages.approval_not_yours')],
            ]);
        }

        $catatan = $this->bersihkanCatatan($catatan);

        /*
        | Alasan WAJIB saat menolak, tidak saat menyetujui.
        |
        | Dokumen yang ditolak kembali ke pembuatnya, dan ia harus tahu apa
        | yang perlu diperbaiki. Penolakan tanpa alasan hanya memutar dokumen
        | itu berkeliling sampai seseorang menyerah dan bertanya langsung.
        */
        if ($catatan === null) {
            throw ValidationException::withMessages([
                'notes' => [__('other_payment_messages.approval_reject_needs_notes')],
            ]);
        }

        $baris->update([
            'status' => OtherPaymentApproval::STATUS_REJECTED,
            'approver_name_snapshot' => $user->name,
            'signature_path' => $user->signature_path,
            'signed_at' => !empty($user->signature_path) ? now() : null,
            'approved_at' => null,
            'rejected_at' => now(),
            'notes' => $catatan,
        ]);

        OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->whereKeyNot($baris->id)
            ->whereIn('status', [OtherPaymentApproval::STATUS_WAITING, OtherPaymentApproval::STATUS_PENDING])
            ->update([
                'status' => OtherPaymentApproval::STATUS_CANCELLED,
                'notes' => __('other_payment_messages.approval_cancelled_by_reject'),
                'updated_at' => now(),
            ]);

        $this->tandaiDitolak($otherPayment, $user, $catatan);

        return $baris->fresh();
    }

    public function masihBerjalan(OtherPayment $otherPayment): bool
    {
        return OtherPaymentApproval::query()
            ->where('other_payment_id', $otherPayment->id)
            ->whereIn('status', [OtherPaymentApproval::STATUS_WAITING, OtherPaymentApproval::STATUS_PENDING])
            ->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | Disetujui penuh
    |--------------------------------------------------------------------------
    | Berhenti di APPROVED. TIDAK ada pengiriman ke Accurate di sini --
    | vouchernya sudah ditulis ke sana sejak draft pertama disimpan, dan
    | approval di aplikasi ini memang tidak mengirim apa pun lagi.
    |
    | Menambahkan pengiriman di titik ini akan menerbitkan dokumen KEDUA di
    | pembukuan untuk voucher yang sama. Lihat OtherPaymentAccuratePostingService.
    |--------------------------------------------------------------------------
    */
    public function tandaiDisetujui(OtherPayment $otherPayment, User $user): void
    {
        $otherPayment->update([
            'status' => OtherPayment::STATUS_APPROVED,
            'final_approved_by' => $user->id,
            'final_approved_at' => now(),
        ]);
    }

    public function tandaiDitolak(
        OtherPayment $otherPayment,
        User $user,
        ?string $catatan = null,
    ): void {
        $otherPayment->update([
            'status' => OtherPayment::STATUS_REJECTED,
            'rejected_by' => $user->id,
            'rejected_at' => now(),
            'rejection_notes' => $catatan,
        ]);
    }

    /**
     * Catatan dibersihkan dari tag HTML sebelum disimpan.
     *
     * Isinya ditampilkan kembali di layar dan di cetakan PDF. Tanpa
     * pembersihan ini, satu catatan berisi tag bisa mengubah tampilan
     * dokumen orang lain -- atau lebih buruk, ikut tercetak sebagai markup.
     */
    public function bersihkanCatatan(?string $catatan): ?string
    {
        $catatan = trim((string) $catatan);

        if ($catatan === '') {
            return null;
        }

        return htmlspecialchars(strip_tags($catatan), ENT_QUOTES, 'UTF-8');
    }

    /*
    |--------------------------------------------------------------------------
    | Apakah user memegang sebuah role
    |--------------------------------------------------------------------------
    | Tiga struktur diperiksa berurutan, sama seperti modul lain: user_roles
    | (yang dipakai sekarang), role_user (struktur lama), dan kolom role_id
    | pada users (lebih lama lagi). Dipertahankan apa adanya supaya mesin
    | approval Other Payment tidak berperilaku berbeda dari FPU pada basis data yang
    | sama.
    |--------------------------------------------------------------------------
    */
    private function punyaRole(User $user, int $roleId): bool
    {
        if ($roleId <= 0) {
            return false;
        }

        if (
            Schema::hasTable('user_roles')
            && DB::table('user_roles')
                ->where('user_id', $user->id)
                ->where('role_id', $roleId)
                ->exists()
        ) {
            return true;
        }

        if (
            Schema::hasTable('role_user')
            && DB::table('role_user')
                ->where('user_id', $user->id)
                ->where('role_id', $roleId)
                ->exists()
        ) {
            return true;
        }

        if (
            Schema::hasColumn('users', 'role_id')
            && $user->getAttribute('role_id') !== null
            && (int) $user->getAttribute('role_id') === $roleId
        ) {
            return true;
        }

        return false;
    }
}
