<?php

namespace App\Services\NonTrade\PurchaseRequest;

use App\Models\PurchaseRequest;
use App\Models\User;
use App\Support\DocumentChainGuard;
use Exception;
use Illuminate\Support\Facades\DB;

class PurchaseRequestRollbackService
{
    /**
     * Batalkan Purchase Requisition yang sudah APPROVED selama tidak ada
     * Purchase Order aktif yang masih terkait dengannya. Purchase Order
     * dengan status REJECTED atau CANCELLED tidak dianggap aktif karena
     * qty alokasinya sudah dikembalikan ke PR (lihat
     * PurchaseOrderRollbackService::rollbackPurchaseRequestItems()).
     */
    public function cancel(PurchaseRequest $pr, User $user, string $notes): void
    {
        DB::transaction(function () use ($pr, $user, $notes) {
            $pr = PurchaseRequest::query()
                ->lockForUpdate()
                ->findOrFail($pr->id);

            if (strtoupper((string) $pr->status) !== PurchaseRequest::STATUS_APPROVED) {
                throw new Exception(
                    'Purchase Requisition hanya dapat dibatalkan jika status APPROVED.',
                );
            }

            /*
            | DOKUMEN TERATAS DULU -- lihat App\Support\DocumentChainGuard.
            |
            | Syaratnya tidak berubah sejak sebelum 22 Desember 2026: PO yang
            | ditolak atau dibatalkan tidak menahan, selebihnya menahan. Yang
            | berubah hanya tempat aturan itu tinggal, dan kalimatnya -- kini
            | menyebut PO mana yang menahan, bukan sekadar "masih ada Purchase
            | Order yang aktif" yang memaksa orangnya membuka daftar PO dan
            | mencocokkan satu per satu.
            */
            $po = DocumentChainGuard::firstLive(
                $pr->purchaseOrders(),
                'purchase_orders.status',
            );

            if ($po) {
                throw new Exception(
                    DocumentChainGuard::message(
                        __('document_chain.module.purchase_request'),
                        __('document_chain.module.purchase_order'),
                        $po,
                        'nomor_po',
                    ),
                );
            }

            $pr->status = PurchaseRequest::STATUS_CANCELLED;
            $pr->cancelled_by = $user->id;
            $pr->cancelled_at = now();
            $pr->cancel_notes = $notes;
            $pr->save();
        });
    }
}
