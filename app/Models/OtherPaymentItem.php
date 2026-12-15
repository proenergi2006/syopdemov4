<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris rincian Other Payment.
 *
 * Isinya dua hal yang berbeda sifatnya, dan perbedaan itu penting:
 *
 *   SALINAN  item_date, description, category, qty, unit_price, amount
 *            Diambil dari dokumen sumber pada saat voucher dibuat, lalu
 *            dibekukan. Nilai dokumen sumber masih bisa direvisi sesudahnya;
 *            voucher yang sudah disetujui tidak boleh ikut berubah diam-diam.
 *
 *   ISIAN    accurate_account_no, accurate_account_name
 *            Satu-satunya yang benar-benar diputuskan manusia di sini.
 *
 * Yang disimpan pada accurate_account_no adalah NOMOR akun Accurate, bukan id
 * internalnya -- lihat keterangan pada migrasi 2026_11_23_090000. Namanya ikut
 * disalin karena akunnya hidup di sistem lain yang bisa berganti nama atau
 * sedang tidak bisa dihubungi saat voucher ini dicetak.
 */
class OtherPaymentItem extends Model
{
    use HasFactory;

    protected $table = 'other_payment_items';

    protected $fillable = [
        'other_payment_id',

        /*
        | Dokumen sumber mana yang menurunkan baris ini. Nomor barisnya
        | berulang antar dokumen -- FPU A punya baris 1, Claim B juga --
        | jadi inilah yang membedakannya.
        */
        'other_payment_source_id',

        'line_no',
        'item_date',
        'description',
        'category',
        'qty',
        'unit_price',
        'amount',
        'accurate_account_no',
        'accurate_account_name',

        /*
        | Id baris ini di sisi Accurate. Wajib disertakan saat memperbarui,
        | kalau tidak Accurate memperlakukannya sebagai baris baru.
        */
        'accurate_detail_id',

        /*
        | Terisi berarti barisnya sudah hilang dari dokumen sumber, tetapi
        | penghapusannya di Accurate belum dikonfirmasi. Lihat migrasi
        | 2026_11_23_120000.
        */
        'removed_at',
    ];

    protected $casts = [
        'other_payment_id' => 'integer',
        'other_payment_source_id' => 'integer',
        'line_no' => 'integer',
        'item_date' => 'date',
        'qty' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'amount' => 'decimal:2',
        'removed_at' => 'datetime',
    ];

    public function other_payment(): BelongsTo
    {
        return $this->belongsTo(OtherPayment::class, 'other_payment_id');
    }
}
