<?php

namespace App\Services\JournalVoucher;

use App\Models\JournalVoucher;
use App\Models\JournalVoucherApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| Mesin approval Jurnal Umum
|--------------------------------------------------------------------------
| Bekerja di atas baris journal_voucher_approvals hasil generator, mengikuti perilaku
| yang sama dengan FPU, Claim, Realisasi, dan Petty Cash:
|
|   mode ANY   cukup satu approver pada satu tingkat
|   mode ALL   menunggu seluruh approver pada tingkat itu
|
| Satu penolakan menghentikan seluruh rantai. Tidak ada "ditolak sebagian".
|--------------------------------------------------------------------------
*/
class JournalVoucherApprovalService
{
    /**
     * Nomor tingkat yang sedang ditunggu, atau null bila tidak ada lagi.
     */
    public function stepBerjalan(JournalVoucher $voucher): ?int
    {
        $stepOrder = JournalVoucherApproval::query()
            ->where('journal_voucher_id', $voucher->id)
            ->where('status', JournalVoucherApproval::STATUS_WAITING)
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
        JournalVoucher $voucher,
        bool $kunci = false,
    ): Collection {
        $step = $this->stepBerjalan($voucher);

        if ($step === null) {
            return new Collection();
        }

        $query = JournalVoucherApproval::query()
            ->where('journal_voucher_id', $voucher->id)
            ->where('step_order', $step)
            ->where('status', JournalVoucherApproval::STATUS_WAITING)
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
        JournalVoucher $voucher,
        User $user,
        bool $kunci = false,
    ): ?JournalVoucherApproval {
        /*
        | Pemohon tidak pernah menjadi approver dokumennya sendiri.
        |
        | Generator sudah membuang step-nya saat dokumen diajukan; penjaga ini
        | untuk yang tidak terlihat saat itu -- baris bertipe ROLE disimpan
        | sebagai role, dan seseorang bisa DIBERI role itu sesudah dokumennya
        | diajukan. Tanpa penjaga ini, ia lalu bisa menyetujui vouchernya
        | sendiri tanpa seorang pun menyadarinya.
        */
        if ($this->pemohon($voucher, $user)) {
            return null;
        }

        return $this
            ->barisMenunggu($voucher, $kunci)
            ->first(fn (JournalVoucherApproval $baris): bool => $this->bolehMenindak($baris, $user));
    }

    /**
     * Orang ini yang mengajukan vouchernya.
     *
     * submitted_by lebih dipercaya daripada created_by: yang menekan tombol
     * Ajukan-lah yang mengajukan, sekalipun vouchernya diketik orang lain.
     */
    public function pemohon(JournalVoucher $voucher, User $user): bool
    {
        $pemohon = (int) ($voucher->submitted_by ?? $voucher->created_by ?? 0);

        return $pemohon > 0 && $pemohon === (int) $user->id;
    }

    public function bolehMenindak(JournalVoucherApproval $baris, User $user): bool
    {
        if (strtoupper((string) $baris->status) !== JournalVoucherApproval::STATUS_WAITING) {
            return false;
        }

        $tipe = strtoupper(trim((string) $baris->approver_type));

        if ($tipe === JournalVoucherApproval::APPROVER_TYPE_USER) {
            return (int) $baris->approver_id === (int) $user->id;
        }

        if ($tipe === JournalVoucherApproval::APPROVER_TYPE_ROLE) {
            return $this->punyaRole($user, (int) $baris->approver_id);
        }

        return false;
    }

    /**
     * Menyetujui tingkat yang sedang ditunggu.
     *
     * @return array{
     *     approval: JournalVoucherApproval,
     *     step_completed: bool,
     *     has_pending_approval: bool,
     *     is_final_approved: bool,
     *     next_step_order: int|null
     * }
     *
     * @throws ValidationException
     */
    public function setujui(
        JournalVoucher $voucher,
        User $user,
        ?string $catatan = null,
    ): array {
        $baris = $this->barisMilikUser($voucher, $user, true);

        if (!$baris) {
            throw ValidationException::withMessages([
                'approval' => [__('journal_voucher_messages.approval_not_yours')],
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
                'signature' => [__('journal_voucher_messages.approval_no_signature')],
            ]);
        }

        $catatan = $this->bersihkanCatatan($catatan);

        $mode = strtoupper(trim(
            (string) ($baris->approval_mode ?: JournalVoucherApproval::APPROVAL_MODE_ANY),
        ));

        $baris->update([
            'status' => JournalVoucherApproval::STATUS_APPROVED,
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
        if ($mode === JournalVoucherApproval::APPROVAL_MODE_ANY) {
            JournalVoucherApproval::query()
                ->where('journal_voucher_id', $voucher->id)
                ->where('step_order', $baris->step_order)
                ->whereKeyNot($baris->id)
                ->where('status', JournalVoucherApproval::STATUS_WAITING)
                ->update([
                    'status' => JournalVoucherApproval::STATUS_SKIPPED,
                    'notes' => __('journal_voucher_messages.approval_skipped_any', [
                        'name' => $user->name ?? 'approver',
                    ]),
                    'updated_at' => now(),
                ]);
        }

        $masihMenunggu = JournalVoucherApproval::query()
            ->where('journal_voucher_id', $voucher->id)
            ->where('step_order', $baris->step_order)
            ->where('status', JournalVoucherApproval::STATUS_WAITING)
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

        $berikutnya = JournalVoucherApproval::query()
            ->where('journal_voucher_id', $voucher->id)
            ->where('status', JournalVoucherApproval::STATUS_PENDING)
            ->where('step_order', '>', $baris->step_order)
            ->min('step_order');

        if ($berikutnya !== null) {
            JournalVoucherApproval::query()
                ->where('journal_voucher_id', $voucher->id)
                ->where('step_order', (int) $berikutnya)
                ->where('status', JournalVoucherApproval::STATUS_PENDING)
                ->update([
                    'status' => JournalVoucherApproval::STATUS_WAITING,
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

        $this->tandaiDisetujui($voucher, $user);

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
        JournalVoucher $voucher,
        User $user,
        ?string $catatan = null,
    ): JournalVoucherApproval {
        $baris = $this->barisMilikUser($voucher, $user, true);

        if (!$baris) {
            throw ValidationException::withMessages([
                'approval' => [__('journal_voucher_messages.approval_not_yours')],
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
                'notes' => [__('journal_voucher_messages.approval_reject_needs_notes')],
            ]);
        }

        $baris->update([
            'status' => JournalVoucherApproval::STATUS_REJECTED,
            'approver_name_snapshot' => $user->name,
            'signature_path' => $user->signature_path,
            'signed_at' => !empty($user->signature_path) ? now() : null,
            'approved_at' => null,
            'rejected_at' => now(),
            'notes' => $catatan,
        ]);

        JournalVoucherApproval::query()
            ->where('journal_voucher_id', $voucher->id)
            ->whereKeyNot($baris->id)
            ->whereIn('status', [JournalVoucherApproval::STATUS_WAITING, JournalVoucherApproval::STATUS_PENDING])
            ->update([
                'status' => JournalVoucherApproval::STATUS_CANCELLED,
                'notes' => __('journal_voucher_messages.approval_cancelled_by_reject'),
                'updated_at' => now(),
            ]);

        $this->tandaiDitolak($voucher, $user, $catatan);

        return $baris->fresh();
    }

    public function masihBerjalan(JournalVoucher $voucher): bool
    {
        return JournalVoucherApproval::query()
            ->where('journal_voucher_id', $voucher->id)
            ->whereIn('status', [JournalVoucherApproval::STATUS_WAITING, JournalVoucherApproval::STATUS_PENDING])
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
    | pembukuan untuk voucher yang sama. Lihat
    | JournalVoucherAccuratePostingService.
    |
    | Yang MENYUSUL di titik ini adalah pengisian saldo plafon kas kecil --
    | dijalankan pemanggilnya (controller) di transaksi yang sama, bukan di
    | sini: servis ini tidak tahu apa-apa tentang dokumen sumbernya.
    |--------------------------------------------------------------------------
    */
    public function tandaiDisetujui(JournalVoucher $voucher, User $user): void
    {
        $voucher->update([
            'status' => JournalVoucher::STATUS_APPROVED,
            'final_approved_by' => $user->id,
            'final_approved_at' => now(),
        ]);
    }

    public function tandaiDitolak(
        JournalVoucher $voucher,
        User $user,
        ?string $catatan = null,
    ): void {
        $voucher->update([
            'status' => JournalVoucher::STATUS_REJECTED,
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
    | approval Jurnal Umum tidak berperilaku berbeda dari FPU pada basis data yang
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
