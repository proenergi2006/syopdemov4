<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu bukti yang sudah benar-benar diterima Accurate untuk satu Jurnal Umum.
 *
 * Catatannya dibuat SESUDAH Accurate menjawab berhasil -- lihat keterangan
 * panjang pada migrasi 2026_12_17_170000.
 */
class JournalVoucherAttachmentUpload extends Model
{
    protected $table = 'journal_voucher_attachment_uploads';

    protected $fillable = [
        'journal_voucher_id',
        'document_type',
        'attachment_id',
        'accurate_id',
        'filename',
        'uploaded_at',
    ];

    protected $casts = [
        'journal_voucher_id' => 'integer',
        'attachment_id' => 'integer',
        'uploaded_at' => 'datetime',
    ];

    public function journalVoucher(): BelongsTo
    {
        return $this->belongsTo(JournalVoucher::class, 'journal_voucher_id');
    }
}
