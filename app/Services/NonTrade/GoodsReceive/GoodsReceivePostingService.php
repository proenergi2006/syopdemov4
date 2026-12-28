<?php

namespace App\Services\NonTrade\GoodsReceive;

use App\Models\GoodsReceive;
use App\Models\GoodsReturn;
use App\Models\GoodsReturnItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Support\DocumentChainGuard;
use Exception;
use Illuminate\Support\Facades\DB;

class GoodsReceivePostingService
{
    public function __construct(
        protected GoodsReceiveRollbackService $rollbackService,
    ) {}

    public function post(
        GoodsReceive $goodsReceive,
        User $user,
    ): void {
        DB::transaction(function () use (
            $goodsReceive,
            $user,
        ) {
        /*
        |--------------------------------------------------------------------------
        | Lock Goods Receipt
        |--------------------------------------------------------------------------
        */
            /** @var GoodsReceive $gr */
            $gr = GoodsReceive::query()
                ->whereKey($goodsReceive->id)
                ->lockForUpdate()
                ->firstOrFail();

            $gr->load([
                'items',
            ]);

            /*
        |--------------------------------------------------------------------------
        | Validasi status Goods Receipt
        |--------------------------------------------------------------------------
        */
            if (
                strtoupper(
                    trim((string) $gr->status),
                ) !== 'DRAFT'
            ) {
                throw new Exception(
                    'Goods Receipt hanya dapat diposting jika status masih DRAFT.',
                );
            }

            if ($gr->items->isEmpty()) {
                throw new Exception(
                    'Goods Receipt tidak memiliki item.',
                );
            }

            /*
        |--------------------------------------------------------------------------
        | Hindari item PO yang sama muncul dua kali
        |--------------------------------------------------------------------------
        */
            $duplicatePurchaseOrderItemIds = $gr
                ->items
                ->pluck('purchase_order_item_id')
                ->duplicates();

            if ($duplicatePurchaseOrderItemIds->isNotEmpty()) {
                throw new Exception(
                    'Terdapat item Purchase Order yang duplikat pada Goods Receipt.',
                );
            }

            /*
        |--------------------------------------------------------------------------
        | Tentukan apakah GR merupakan replacement
        |--------------------------------------------------------------------------
        */
            $isReplacement = (
                $gr->source_goods_return_id !== null
            );

            $sourceGoodsReturn = null;

            /*
        |--------------------------------------------------------------------------
        | Lock Goods Return sumber
        |--------------------------------------------------------------------------
        */
            if ($isReplacement) {
                /** @var GoodsReturn $sourceGoodsReturn */
                $sourceGoodsReturn = GoodsReturn::query()
                    ->whereKey(
                        $gr->source_goods_return_id,
                    )
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    strtoupper(
                        trim(
                            (string) $sourceGoodsReturn->status,
                        ),
                    ) !== GoodsReturn::STATUS_POSTED
                ) {
                    throw new Exception(
                        'Goods Return sumber harus berstatus POSTED.',
                    );
                }

                if (
                    (int) $sourceGoodsReturn->purchase_order_id
                    !== (int) $gr->purchase_order_id
                ) {
                    throw new Exception(
                        'Purchase Order Goods Receipt tidak sesuai dengan Goods Return sumber.',
                    );
                }
            }

        /*
        |--------------------------------------------------------------------------
        | Lock Purchase Order
        |--------------------------------------------------------------------------
        */
            /** @var PurchaseOrder $po */
            $po = PurchaseOrder::query()
                ->whereKey(
                    $gr->purchase_order_id,
                )
                ->lockForUpdate()
                ->firstOrFail();

            if (
                strtoupper(
                    trim((string) $po->status),
                ) !== 'APPROVED'
            ) {
                throw new Exception(
                    'Purchase Order harus berstatus APPROVED.',
                );
            }

            /*
        |--------------------------------------------------------------------------
        | Validasi dan posting setiap item
        |--------------------------------------------------------------------------
        */
            foreach ($gr->items as $grItem) {
                /** @var PurchaseOrderItem|null $poItem */
                $poItem = PurchaseOrderItem::query()
                    ->where(
                        'purchase_order_id',
                        $po->id,
                    )
                    ->whereKey(
                        $grItem->purchase_order_item_id,
                    )
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if (!$poItem) {
                    throw new Exception(
                        'Item Purchase Order tidak ditemukan.',
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | Qty item
            |--------------------------------------------------------------------------
            */
                $qtyReceive = (float) (
                    $grItem->qty_receive
                    ?? 0
                );

                if ($qtyReceive <= 0) {
                    throw new Exception(
                        'Qty receive item '
                            . ($poItem->nama_item ?? '-')
                            . ' harus lebih besar dari 0.',
                    );
                }

                $qtyPo = (float) (
                    $poItem->qty
                    ?? 0
                );

                /*
            |--------------------------------------------------------------------------
            | Validasi khusus GR replacement
            |--------------------------------------------------------------------------
            | Replacement tidak boleh melebihi qty Return sumber yang belum
            | direalisasikan melalui GR replacement lain.
            |--------------------------------------------------------------------------
            */
                if ($isReplacement) {
                    /*
                |--------------------------------------------------------------------------
                | Qty item pada Goods Return sumber
                |--------------------------------------------------------------------------
                */
                    $qtyReturn = (float) GoodsReturnItem::query()
                        ->where(
                            'goods_return_id',
                            $sourceGoodsReturn->id,
                        )
                        ->where(
                            'purchase_order_item_id',
                            $poItem->id,
                        )
                        ->sum('qty_return');

                    if ($qtyReturn <= 0) {
                        throw new Exception(
                            'Item '
                                . ($poItem->nama_item ?? '-')
                                . ' tidak termasuk dalam Goods Return sumber.',
                        );
                    }

                    /*
                |--------------------------------------------------------------------------
                | Qty Return yang telah digunakan replacement lain
                |--------------------------------------------------------------------------
                | DRAFT dihitung sebagai reservation.
                | POSTED dihitung sebagai replacement yang sudah direalisasikan.
                | GR saat ini dikecualikan.
                |--------------------------------------------------------------------------
                */
                    $qtyReplacementOther = (float) DB::table(
                        'goods_receive_items as gri',
                    )
                        ->join(
                            'goods_receives as replacement_gr',
                            'replacement_gr.id',
                            '=',
                            'gri.goods_receive_id',
                        )
                        ->where(
                            'replacement_gr.source_goods_return_id',
                            $sourceGoodsReturn->id,
                        )
                        ->where(
                            'gri.purchase_order_item_id',
                            $poItem->id,
                        )
                        ->where(
                            'replacement_gr.id',
                            '<>',
                            $gr->id,
                        )
                        ->whereRaw(
                            'UPPER(TRIM(replacement_gr.status)) IN (?, ?)',
                            [
                                'DRAFT',
                                'POSTED',
                            ],
                        )
                        ->whereNull(
                            'replacement_gr.deleted_at',
                        )
                        ->sum(
                            'gri.qty_receive',
                        );

                    $qtyReplacementOutstanding = max(
                        $qtyReturn
                            - $qtyReplacementOther,
                        0,
                    );

                    if (
                        $qtyReceive
                        > (
                            $qtyReplacementOutstanding
                            + 0.0001
                        )
                    ) {
                        throw new Exception(
                            'Qty replacement item '
                                . ($poItem->nama_item ?? '-')
                                . ' melebihi outstanding replacement. Maksimal '
                                . $qtyReplacementOutstanding
                                . '.',
                        );
                    }
                }

                /*
            |--------------------------------------------------------------------------
            | Snapshot qty PO terkini
            |--------------------------------------------------------------------------
            | Jangan menghitung ulang dari histori GR POSTED.
            |
            | Ketika Return diposting:
            | - qty_received dikurangi;
            | - qty_outstanding_receive ditambah kembali.
            |--------------------------------------------------------------------------
            */
                $qtyReceivedBefore = (float) (
                    $poItem->qty_received
                    ?? 0
                );

                $baseOutstanding = max(
                    $qtyPo - $qtyReceivedBefore,
                    0,
                );

                /*
            |--------------------------------------------------------------------------
            | Reservation dari GR DRAFT lain
            |--------------------------------------------------------------------------
            | Current GR dikecualikan karena qty-nya sedang divalidasi.
            |--------------------------------------------------------------------------
            */
                $qtyDraftOther = (float) DB::table(
                    'goods_receive_items as gri',
                )
                    ->join(
                        'goods_receives as draft_gr',
                        'draft_gr.id',
                        '=',
                        'gri.goods_receive_id',
                    )
                    ->where(
                        'gri.purchase_order_item_id',
                        $poItem->id,
                    )
                    ->where(
                        'draft_gr.id',
                        '<>',
                        $gr->id,
                    )
                    ->whereRaw(
                        'UPPER(TRIM(draft_gr.status)) = ?',
                        ['DRAFT'],
                    )
                    ->whereNull(
                        'draft_gr.deleted_at',
                    )
                    ->sum(
                        'gri.qty_receive',
                    );

                $qtyOutstandingBefore = max(
                    $baseOutstanding
                        - $qtyDraftOther,
                    0,
                );

                /*
            |--------------------------------------------------------------------------
            | Validasi outstanding PO
            |--------------------------------------------------------------------------
            */
                if (
                    $qtyReceive
                    > (
                        $qtyOutstandingBefore
                        + 0.0001
                    )
                ) {
                    throw new Exception(
                        'Qty receive item '
                            . ($poItem->nama_item ?? '-')
                            . ' melebihi outstanding Purchase Order. Maksimal '
                            . $qtyOutstandingBefore
                            . '.',
                    );
                }

                /*
            |--------------------------------------------------------------------------
            | Update snapshot qty item PO
            |--------------------------------------------------------------------------
            */
                $qtyReceivedAfter = (
                    $qtyReceivedBefore
                    + $qtyReceive
                );

                $qtyOutstandingAfter = max(
                    $qtyPo
                        - $qtyReceivedAfter,
                    0,
                );

                $poItem->qty_received
                    = $qtyReceivedAfter;

                $poItem->qty_outstanding_receive
                    = $qtyOutstandingAfter;

                $poItem->save();

                /*
            |--------------------------------------------------------------------------
            | Simpan snapshot pada item Goods Receipt
            |--------------------------------------------------------------------------
            */
                $grItem->qty_received_before
                    = $qtyReceivedBefore;

                $grItem->qty_received_after
                    = $qtyReceivedAfter;

                $grItem->qty_outstanding
                    = $qtyOutstandingAfter;

                $grItem->save();
            }

            /*
        |--------------------------------------------------------------------------
        | Generate nomor final
        |--------------------------------------------------------------------------
        */
            if (
                str_starts_with(
                    (string) $gr->nomor_gr,
                    'DRAFT/',
                )
            ) {
                $gr->nomor_gr = generateGRNumber(
                    $gr,
                );
            }

            /*
        |--------------------------------------------------------------------------
        | Posting Goods Receipt
        |--------------------------------------------------------------------------
        */
            $gr->status = 'POSTED';
            $gr->posted_by = $user->id;
            $gr->posted_at = now();
            $gr->save();

            /*
        |--------------------------------------------------------------------------
        | Sinkronisasi status penerimaan PO
        |--------------------------------------------------------------------------
        */
            $this->syncPurchaseOrderReceiveStatus(
                $po,
            );
        });
    }

    public function cancel(GoodsReceive $gr, User $user, ?string $notes = null): void
    {
        DB::transaction(function () use ($gr, $user, $notes) {
            $gr->loadMissing(['items', 'purchaseOrder.items']);

            if ($gr->status !== 'POSTED') {
                throw new Exception('Goods Receipt hanya dapat dibatalkan jika status sudah POSTED.');
            }

            /*
            | DOKUMEN TERATAS DULU -- lihat App\Support\DocumentChainGuard.
            |
            | Goods Receipt yang sudah punya Goods Return di atasnya tidak boleh
            | dibatalkan dari sini, dan di modul ini akibatnya bukan sekadar
            | jejak yang menggantung melainkan angka yang salah.
            |
            | Posting retur SUDAH mengurangi qty_received PO sebesar qty yang
            | dikembalikan. rollback() di bawah menguranginya lagi sebesar
            | SELURUH qty penerimaan ini. Dua pengurangan untuk satu barang
            | yang sama, dan selisihnya tidak muncul di layar mana pun --
            | qty_received PO tinggal lebih kecil daripada yang sebenarnya, atau
            | minus, dan PO-nya terbaca masih bisa menerima barang yang sudah
            | habis.
            |
            | Draft retur pun menahan: ia sudah memegang item penerimaan ini,
            | dan membatalkan penerimaannya meninggalkan retur yang menunjuk
            | barang yang tidak pernah jadi masuk.
            */
            $retur = DocumentChainGuard::firstLive(
                $gr->goodsReturns(),
                'goods_returns.status',
            );

            if ($retur) {
                throw new Exception(
                    DocumentChainGuard::message(
                        __('document_chain.module.goods_receive'),
                        __('document_chain.module.goods_return'),
                        $retur,
                        'nomor_return',
                    ),
                );
            }

            $this->rollbackService->rollback($gr);

            $gr->status = 'CANCELLED';
            $gr->cancelled_by = $user->id;
            $gr->cancelled_at = now();
            $gr->cancel_notes = $notes;
            $gr->save();

            $this->syncPurchaseOrderReceiveStatus($gr->purchaseOrder);
        });
    }

    public function syncPurchaseOrderReceiveStatus(PurchaseOrder $po): void
    {
        $po->load('items');

        $items = $po->items;

        if ($items->isEmpty()) {
            $po->status_receive = 'OPEN';
            $po->save();

            return;
        }

        $totalQtyPo = $items->sum(function ($item) {
            return (float) ($item->qty ?? 0);
        });

        $totalQtyReceived = $items->sum(function ($item) {
            return (float) ($item->qty_received ?? 0);
        });

        if ($totalQtyReceived <= 0) {
            $statusReceive = 'OPEN';
        } elseif ($totalQtyReceived < $totalQtyPo) {
            $statusReceive = 'PARTIAL RECEIVED';
        } else {
            $statusReceive = 'FULL RECEIVED';
        }

        $po->status_receive = $statusReceive;
        $po->save();
    }
}
