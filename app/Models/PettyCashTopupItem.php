<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu dokumen petty cash yang menjadi dasar sebuah top up.
 *
 * Barisnya tidak pernah dihapus ketika top up-nya berakhir, hanya diberi
 * nisan released_at -- lihat keterangannya di migrasi
 * 2026_12_17_160000_create_petty_cash_topup_items_table.
 */
class PettyCashTopupItem extends Model
{
    use HasFactory;

    protected $table = 'petty_cash_topup_items';

    protected $fillable = [
        'petty_cash_topup_id',
        'petty_cash_id',
        'amount',
        'received_at',
        'released_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'received_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function topup()
    {
        return $this->belongsTo(PettyCashTopup::class, 'petty_cash_topup_id');
    }

    public function pettyCash()
    {
        return $this->belongsTo(PettyCash::class, 'petty_cash_id');
    }
}
