<?php

/*
|--------------------------------------------------------------------------
| Document cancellation order
|--------------------------------------------------------------------------
| Used by App\Support\DocumentChainGuard across every module.
|--------------------------------------------------------------------------
*/

return [
    'blocked' => 'This :child has been pulled into :parent :number (:status), so the cancellation has to start there. '
        . 'Cancel or reject that document first, then this :child can be cancelled.',

    'blocked_no_number' => 'This :child has been pulled into a :parent that is still :status, so the cancellation has to start there. '
        . 'Cancel or reject that document first, then this :child can be cancelled.',

    'blocked_reject' => 'This :child has been pulled into :parent :number (:status), so the rejection has to start there. '
        . 'Cancel or reject that document first, then this :child can be rejected.',

    'blocked_reject_no_number' => 'This :child has been pulled into a :parent that is still :status, so the rejection has to start there. '
        . 'Cancel or reject that document first, then this :child can be rejected.',

    'status' => [
        'DRAFT' => 'Draft',
        'IN PROGRESS' => 'In Progress',
        'NEED REVISION' => 'Needs Revision',
        'APPROVED' => 'Approved',
        'POSTED' => 'Posted',
        'RECEIVED' => 'Received',
        'REJECTED' => 'Rejected',
        'CANCELLED' => 'Cancelled',
    ],

    'module' => [
        'petty_cash' => 'Petty Cash',
        'petty_cash_topup' => 'Petty Cash Top Up',
        'other_payment' => 'Other Payment',
        'journal_voucher' => 'Journal Voucher',
        'claim' => 'Claim',
        'cash_advance' => 'Cash Advance',
        'cash_advance_realization' => 'Cash Advance Realization',
        'purchase_request' => 'Purchase Requisition',
        'purchase_order' => 'Purchase Order',
        'goods_receive' => 'Goods Receipt',
        'goods_return' => 'Goods Return',
    ],
];
