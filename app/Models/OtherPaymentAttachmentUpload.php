<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu bukti yang sudah benar-benar diterima Accurate untuk satu voucher.
 *
 * Catatannya dibuat SESUDAH Accurate menjawab berhasil -- lihat keterangan
 * panjang pada migrasi 2026_11_25_090000.
 */
class OtherPaymentAttachmentUpload extends Model
{
    protected $table = 'other_payment_attachment_uploads';

    protected $fillable = [
        'other_payment_id',
        'document_type',
        'attachment_id',
        'accurate_id',
        'filename',
        'uploaded_at',
    ];

    protected $casts = [
        'other_payment_id' => 'integer',
        'attachment_id' => 'integer',
        'uploaded_at' => 'datetime',
    ];

    public function other_payment(): BelongsTo
    {
        return $this->belongsTo(OtherPayment::class, 'other_payment_id');
    }
}
