<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris approval Journal Voucher.
 *
 * Bentuknya sama persis dengan other_payment_approvals: satu baris satu
 * penyetuju, bukan satu baris satu tingkat. Tingkat dengan banyak penyetuju
 * menjadi beberapa baris ber-step_order sama.
 *
 * Tabelnya sudah ada sejak modulnya lahir walau alur approval-nya belum
 * dibangun. Itu disengaja -- menambahkannya kemudian berarti satu migrasi
 * lagi di atas data yang sudah berjalan.
 */
class JournalVoucherApproval extends Model
{
    use HasFactory;

    /*
    | Nama konstantanya sengaja sama persis dengan OtherPaymentApproval dan
    | approval modul lain. Kode yang membaca beberapa jenis approval
    | sekaligus -- penghitung badge, misalnya -- tidak perlu mengingat
    | perbedaan nama yang tidak ada gunanya.
    */
    public const APPROVER_TYPE_USER = 'USER';
    public const APPROVER_TYPE_ROLE = 'ROLE';

    public const APPROVAL_MODE_ANY = 'ANY';
    public const APPROVAL_MODE_ALL = 'ALL';

    /*
    | Enam keadaan, dan dua di antaranya mudah tertukar.
    |
    | PENDING: tahapnya ada di rantai, tetapi belum gilirannya -- approvernya
    | belum boleh berbuat apa pun dan tidak dikabari.
    | WAITING: inilah tahap yang BERJALAN; yang menunggu keputusan sekarang.
    |
    | Pembedaan ini yang dipakai seluruh modul ber-approval di aplikasi ini,
    | dan yang dibaca kueri "menunggu approval saya": ia mencari tahap WAITING
    | ber-step_order terkecil, bukan sekadar tahap yang belum selesai.
    */
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_WAITING = 'WAITING';

    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';

    /** Tahap mode ANY yang sudah dipenuhi orang lain. */
    public const STATUS_SKIPPED = 'SKIPPED';

    /** Ikut gugur karena dokumennya ditolak di tahap lain. */
    public const STATUS_CANCELLED = 'CANCELLED';

    protected $table = 'journal_voucher_approvals';

    protected $fillable = [
        'journal_voucher_id',
        'approval_flow_id',
        'approval_flow_step_id',
        'step_order',
        'label',
        'approver_type',
        'approver_id',
        'approver_name_snapshot',
        'approval_mode',
        'status',
        'signature_path',
        'signed_at',
        'approved_at',
        'rejected_at',
        'notes',
    ];

    protected $casts = [
        'journal_voucher_id' => 'integer',
        'approval_flow_id' => 'integer',
        'approval_flow_step_id' => 'integer',
        'step_order' => 'integer',
        'approver_id' => 'integer',
        'signed_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    public function journalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'journal_voucher_id');
    }

    public function approverUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }
}
