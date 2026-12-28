<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Lampiran Top Up Petty Cash
|--------------------------------------------------------------------------
| Bukti pendukung pengajuan top up: rekap, bukti setor, atau apa pun yang
| diminta approver. Berbeda dari lampiran Petty Cash, di sini tidak ada
| attachment_type -- Top Up hanya punya satu peristiwa yang melampirkan.
|--------------------------------------------------------------------------
*/
class PettyCashTopupAttachment extends Model
{
    use HasFactory;

    protected $table = 'petty_cash_topup_attachments';

    protected $fillable = [
        'petty_cash_topup_id',
        'filename',
        'original_filename',
        'mime_type',
        'file_size',
        'filepath',
        'uploaded_by',
    ];

    protected $casts = [
        'petty_cash_topup_id' => 'integer',
        'file_size' => 'integer',
        'uploaded_by' => 'integer',
    ];

    public function topup()
    {
        return $this->belongsTo(PettyCashTopup::class, 'petty_cash_topup_id');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /*
    | Alamat yang bisa dibuka layar.
    |
    | Dihitung di sini, bukan di controller: dua tempat yang menyusun URL
    | yang sama akan berpisah jalan pada hari disk-nya berganti.
    */
    public function getUrlAttribute(): ?string
    {
        if (!$this->filepath) {
            return null;
        }

        return Storage::disk('public')->url($this->filepath);
    }
}
