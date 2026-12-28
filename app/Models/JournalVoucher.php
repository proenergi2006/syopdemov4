<?php

namespace App\Models;

use App\Models\Concerns\HasRevisions;
use App\Support\DocumentChainGuard;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/**
 * Journal Voucher (Jurnal Umum) -- modul General Ledger.
 *
 * Mengangkat SATU dokumen sumber yang sudah disetujui penuh. Untuk sekarang
 * jenisnya baru satu, Top Up Petty Cash; lihat config/journal_voucher.php.
 *
 * Dokumen sumbernya ditunjuk pasangan (document_type, source_id) dan menempel
 * di kepala, bukan di tabel anak seperti Other Payment -- di sana satu voucher
 * boleh memegang belasan dokumen, di sini hanya satu. Yang tahu cara
 * membacanya adalah JournalVoucherSourceRegistry.
 */
class JournalVoucher extends Model
{
    /*
    | HasRevisions: relasi revisions/openRevision beserta pemotret isinya.
    |
    | Wajib ada sebelum DocumentRevisionService menyentuh dokumen ini --
    | tutup() dan kembalikan() memanggil openRevision() apa adanya. Tanpa
    | trait ini, mengajukan Jurnal Umum gagal dengan BadMethodCallException,
    | bukan dengan pesan yang bisa dibaca siapa pun.
    */
    use HasFactory, HasRevisions, SoftDeletes;

    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_IN_PROGRESS = 'IN PROGRESS';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';
    public const STATUS_NEED_REVISION = 'NEED REVISION';

    /** Urutan untuk pilihan penyaring di daftar. */
    public const SEMUA_STATUS = [
        self::STATUS_DRAFT,
        self::STATUS_IN_PROGRESS,
        self::STATUS_NEED_REVISION,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Status yang MELEPASKAN dokumen sumber dan nomor vouchernya.
     *
     * Daftarnya harus sama persis dengan syarat indeks parsial
     * journal_vouchers_voucher_number_unique dan journal_vouchers_source_unique
     * -- lihat migrasi 2026_12_15_160000.
     */
    /**
     * Status yang melepaskan dokumen sumbernya.
     *
     * Sejak 22 Desember 2026 nilainya diambil dari DocumentChainGuard, bukan
     * dieja ulang di sini: "voucher ini sudah tidak menahan apa-apa" dan
     * "dokumen ini tidak lagi menahan dokumen bawahnya" adalah pertanyaan
     * yang sama, dan dua salinan akan berpisah jalan begitu status baru
     * ditambahkan di salah satunya.
     *
     * Namanya TIDAK diubah: ia dibaca tiga tempat, dan di sana yang dimaksud
     * memang "melepaskan sumbernya", bukan "sudah mati".
     */
    public const STATUS_MELEPAS = DocumentChainGuard::DEAD_STATUSES;

    protected $table = 'journal_vouchers';

    protected $fillable = [
        'voucher_number',
        'date',
        'branch',

        /*
        | Nama cabang yang dikirim ke Accurate (branchName pada
        | journal-voucher/save.do). Diketik sendiri dan tidak diturunkan dari
        | kolom branch -- lihat migrasi 2026_12_16_110000.
        */
        'branch_name',

        /* id baris jurnal di Accurate -- lihat migrasi 2026_12_16_120000. */
        'accurate_debit_detail_id',
        'accurate_credit_detail_id',

        'department_id',

        'document_type',
        'source_id',
        'source_number',
        'source_amount',

        'debit_account_no',
        'debit_account_name',
        'credit_account_no',
        'credit_account_name',

        'total_amount',
        'notes',
        'status',

        'created_by',
        'updated_by',

        'submitted_by',
        'submitted_at',

        'final_approved_by',
        'final_approved_at',

        'rejected_by',
        'rejected_at',
        'rejection_notes',

        'cancelled_by',
        'cancelled_at',
        'cancellation_notes',

        'accurate_id',
        'accurate_number',
        'accurate_sent_at',
        'accurate_in_sync',

        'revision_count',
    ];

    protected $casts = [
        'date' => 'date',
        'department_id' => 'integer',
        'source_id' => 'integer',
        'source_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'revision_count' => 'integer',
        'submitted_at' => 'datetime',
        'final_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'accurate_sent_at' => 'datetime',
        'accurate_in_sync' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | Relasi
    |--------------------------------------------------------------------------
    | Namanya sengaja disamakan dengan Other Payment dan modul pengajuan dana
    | -- branchData, creator, submitter -- supaya kode yang menampilkan
    | beberapa jenis dokumen sekaligus tidak perlu mengingat perbedaan nama.
    |--------------------------------------------------------------------------
    */
    public function branchData(): BelongsTo
    {
        return $this->belongsTo(Cabang::class, 'branch', 'id');
    }

    public function departmentData(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function finalApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'final_approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(JournalVoucherApproval::class, 'journal_voucher_id')
            ->orderBy('step_order');
    }

    /*
    |--------------------------------------------------------------------------
    | Area untuk pencocokan matriks approval
    |--------------------------------------------------------------------------
    | Bentuknya disamakan dengan modul lain supaya satu matriks yang sama bisa
    | dibaca semuanya. Untuk sekarang module JOURNAL_VOUCHER disetel TIDAK
    | memakai kondisi matriks, jadi nilai ini belum pernah dibandingkan --
    | tetapi ia harus sudah benar pada hari sakelarnya dinyalakan.
    |--------------------------------------------------------------------------
    */
    public const HO_BRANCH_ID = 1;

    public function getApprovalAreaType(): string
    {
        return (string) $this->branch === (string) self::HO_BRANCH_ID
            ? 'HO'
            : 'CABANG';
    }

    /*
    |--------------------------------------------------------------------------
    | Id yang aman ditampilkan di URL
    |--------------------------------------------------------------------------
    | Sama seperti modul lain: id asli tidak pernah muncul di alamat halaman.
    |--------------------------------------------------------------------------
    */
    public function getEncryptedIdAttribute(): string
    {
        return Crypt::encryptString((string) $this->id);
    }
}
