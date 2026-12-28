<?php

return [
    'purchase_order' => [
        'approval_request' => [
            'title' => 'Purchase Order Approval',
            'message' => 'Purchase Order :nomor_po is awaiting your approval.',
        ],
        'approval_step_pending' => [
            'title' => 'PO Approval Step Approved',
            'message' => 'Purchase Order :nomor_po has been approved by :approver_name and is still awaiting further approval.',
        ],
        'approval_step_final' => [
            'title' => 'Purchase Order Approved',
            'message' => 'Purchase Order :nomor_po has been fully approved by :approver_name.',
        ],
        'rejected' => [
            'title' => 'Purchase Order Rejected',
            'message' => 'Purchase Order :nomor_po has been rejected by :rejecter_name.',
        ],
    ],

    'purchase_request' => [
        'approval_request' => [
            'title' => 'Purchase Requisition Approval',
            'message_with_label' => 'Purchase Requisition :nomor_pr is awaiting your approval at step :step_order (:step_label).',
            'message_without_label' => 'Purchase Requisition :nomor_pr is awaiting your approval at step :step_order.',
        ],
        'approval_step_pending' => [
            'title' => 'PR Approval Step Approved',
            'message' => 'Purchase Requisition :nomor_pr has been approved by :approver_name at step :step_order and is still awaiting further approval.',
        ],
        'approval_step_final' => [
            'title' => 'Purchase Requisition Approved',
            'message' => 'Purchase Requisition :nomor_pr has been fully approved by :approver_name.',
        ],
        'rejected' => [
            'title' => 'Purchase Requisition Rejected',
            'message' => 'Purchase Requisition :nomor_pr has been rejected by :rejecter_name.',
        ],
    ],

    /*
    | FPU -- Cash Advance, part of the Fund Request module.
    */
    /*
    |--------------------------------------------------------------------------
    | Claim
    |--------------------------------------------------------------------------
    */
    'claim' => [
        /*
        | Gugur karena perdinnya, bukan karena ada yang menolaknya.
        |
        | Dipisah dari 'rejected' justru karena itu: tidak ada penolak,
        | dan pesan yang menyebut penolak akan mengarang orang.
        |
        | Satu kalimat utuh per sebab, bukan satu kalimat bertambal kata
        | kerja. Notifikasi diterjemahkan ulang saat DIBACA, memakai kunci
        | dan parameter yang tersimpan -- dan parameternya tidak ikut
        | diterjemahkan. Kata kerja yang dikirim sebagai parameter akan
        | membeku dalam bahasa penulisnya, dan pembaca bahasa lain
        | menerima kalimat yang separuh benar.
        */
        'lapsed_by_trip' => [
            'requester' => [
                'cancelled' => [
                    'title' => 'Claim Lapsed',
                    'message' => 'Claim :claim_number has lapsed because business trip :trip_number was cancelled.',
                ],
                'rejected' => [
                    'title' => 'Claim Lapsed',
                    'message' => 'Claim :claim_number has lapsed because business trip :trip_number was rejected.',
                ],
            ],
            'approver' => [
                'cancelled' => [
                    'title' => 'Claim Approval Stopped',
                    'message' => 'The approval of claim :claim_number was stopped because business trip :trip_number was cancelled.',
                ],
                'rejected' => [
                    'title' => 'Claim Approval Stopped',
                    'message' => 'The approval of claim :claim_number was stopped because business trip :trip_number was rejected.',
                ],
            ],
        ],

        'receipt_request' => [
            'title' => 'Claim Awaiting Receipt',
            'message' => 'Claim :claim_number worth Rp :total_amount is waiting for you to receive it.',
        ],

        'received' => [
            'title' => 'Claim Received',
            'message' => 'Your claim :claim_number was received by :receiver_name and is awaiting payment.',
            'message_scheduled' => 'Your claim :claim_number was received by :receiver_name and is scheduled for payment on :payment_date.',
        ],

        /*
        | Outside the approval flow: recipients are the pay permission holders.
        */
        'payment_request' => [
            'title' => 'Claim Awaiting Reimbursement',
            'message' => 'Claim :claim_number has been approved and is awaiting reimbursement of Rp :total_amount.',
        ],

        'paid' => [
            'title' => 'Claim Reimbursed',
            'message' => 'Your claim :claim_number has been reimbursed by :payer_name.',
        ],
        'approval_request' => [
            'title' => 'Claim Approval Request',
            'message_with_label' => 'Claim :claim_number is waiting for your approval on step :step_order (:step_label).',
            'message_without_label' => 'Claim :claim_number is waiting for your approval on step :step_order.',
        ],

        'approval_step_pending' => [
            'title' => 'Claim Approval Step Completed',
            'message' => 'Claim :claim_number was approved by :approver_name on step :step_order and is waiting for the next step.',
        ],

        'approval_step_final' => [
            'title' => 'Claim Approved',
            'message' => 'Claim :claim_number has been fully approved by :approver_name.',
        ],

        'rejected' => [
            'title' => 'Claim Rejected',
            'message' => 'Claim :claim_number was rejected by :rejecter_name.',
        ],

        /*
        | Angka yang ditulis pemohon sendiri berubah di tangan orang
        | lain. Kedua angkanya disebut terang-terangan, beserta
        | alasannya -- kembaran kalimat yang sama di FPU.
        */
        'amount_revised' => [
            'title' => 'Claim Amount Revised',
            'message' => 'The amount of claim :claim_number was changed by :reviser_name from :old_total to :new_total. Reason: :reason',
        ],

        /*
        | Tanggal pembayaran yang sudah dijanjikan ikut batal. Disebut
        | terang-terangan karena itulah yang sudah dicatat pemohon dari
        | email sebelumnya -- dan tanpa menyebutnya, kabar ini hanya
        | memberi tahu bahwa ada sesuatu yang berubah.
        |
        | Dua kalimat karena dokumen lama bisa saja tidak pernah punya
        | tanggal pembayaran.
        */
        'receipt_reverted' => [
            'title' => 'Claim Receipt Undone',
            'with_date' => 'The receipt of claim :claim_number was undone by :actor_name. The :scheduled_date payment date is cancelled with it, and the document is back to approved. Reason: :reason',
            'without_date' => 'The receipt of claim :claim_number was undone by :actor_name. The document is back to approved. Reason: :reason',
        ],
    ],

    'cash_advance' => [
        /*
        | Gugur karena perdinnya, bukan karena ada yang menolaknya.
        |
        | Dipisah dari 'rejected' justru karena itu: tidak ada penolak,
        | dan pesan yang menyebut penolak akan mengarang orang.
        |
        | Satu kalimat utuh per sebab, bukan satu kalimat bertambal kata
        | kerja. Notifikasi diterjemahkan ulang saat DIBACA, memakai kunci
        | dan parameter yang tersimpan -- dan parameternya tidak ikut
        | diterjemahkan. Kata kerja yang dikirim sebagai parameter akan
        | membeku dalam bahasa penulisnya, dan pembaca bahasa lain
        | menerima kalimat yang separuh benar.
        */
        'lapsed_by_trip' => [
            'requester' => [
                'cancelled' => [
                    'title' => 'Cash Advance Lapsed',
                    'message' => 'Cash Advance :advance_number has lapsed because business trip :trip_number was cancelled.',
                ],
                'rejected' => [
                    'title' => 'Cash Advance Lapsed',
                    'message' => 'Cash Advance :advance_number has lapsed because business trip :trip_number was rejected.',
                ],
            ],
            'approver' => [
                'cancelled' => [
                    'title' => 'Cash Advance Approval Stopped',
                    'message' => 'The approval of cash advance :advance_number was stopped because business trip :trip_number was cancelled.',
                ],
                'rejected' => [
                    'title' => 'Cash Advance Approval Stopped',
                    'message' => 'The approval of cash advance :advance_number was stopped because business trip :trip_number was rejected.',
                ],
            ],
        ],

        /*
        | Outside the approval flow: recipients are the disburse permission
        | holders, not this document's approvers.
        */
        'receipt_request' => [
            'title' => 'Cash Advance Awaiting Receipt',
            'message' => 'Cash advance :advance_number worth Rp :total_amount is awaiting your receipt.',
        ],

        'received' => [
            'title' => 'Cash Advance Received',
            'message' => 'Cash advance :advance_number was received by :receiver_name and is awaiting disbursement.',
            'message_scheduled' => 'Cash advance :advance_number was received by :receiver_name and is scheduled for payment on :payment_date.',
        ],

        'disbursement_request' => [
            'title' => 'Cash Advance Awaiting Disbursement',
            'message' => 'Cash advance :advance_number worth Rp :total_amount has been received and is awaiting your payment.',
        ],
        'approval_request' => [
            'title' => 'Cash Advance Approval',
            'message_with_label' => 'Cash Advance :advance_number is awaiting your approval at step :step_order (:step_label).',
            'message_without_label' => 'Cash Advance :advance_number is awaiting your approval at step :step_order.',
        ],
        'approval_step_pending' => [
            'title' => 'Cash Advance Approval Step Approved',
            'message' => 'Cash Advance :advance_number has been approved by :approver_name at step :step_order and is still awaiting further approval.',
        ],
        'approval_step_final' => [
            'title' => 'Cash Advance Approved',
            'message' => 'Cash Advance :advance_number has been fully approved by :approver_name.',
        ],
        'rejected' => [
            'title' => 'Cash Advance Rejected',
            'message' => 'Cash Advance :advance_number has been rejected by :rejecter_name.',
        ],
        'disbursed' => [
            'title' => 'Cash Advance Disbursed',
            'message' => 'Cash Advance :advance_number has been disbursed by :disburser_name.',


            /*
            | LATE payments are reported as they are, with the finance note when
            | there is one. Someone promised Wednesday who receives the money the
            | following Monday deserves to know without opening the document.
            |
            | EARLY PAYMENTS ARE NO LONGER REPORTED. Being paid before schedule
            | costs the requester nothing, so the notice only adds something to
            | read without adding anything to do.
            |
            | The '_early' sentences are LEFT IN PLACE on purpose. Stored
            | notifications keep their key and are re-translated when read;
            | removing the key would print the key name on someone screen.
            */
            'message_early' => 'Cash advance :advance_number was paid by :disburser_name, ahead of the :scheduled_date schedule.',
            'message_early_reason' => 'Cash advance :advance_number was paid by :disburser_name, ahead of the :scheduled_date schedule. Finance notes: :reason',
            'message_late' => 'Cash advance :advance_number was paid by :disburser_name, past the :scheduled_date schedule.',
            'message_late_reason' => 'Cash advance :advance_number was paid by :disburser_name, past the :scheduled_date schedule. Finance notes: :reason',
        ],

        /*
        | Angka yang ditulis pemohon sendiri berubah di tangan orang
        | lain. Kedua angkanya disebut terang-terangan, beserta
        | alasannya -- yang membacanya tidak semestinya perlu membuka
        | aplikasi hanya untuk tahu berapa selisihnya.
        */
        'amount_revised' => [
            'title' => 'Cash Advance Amount Revised',
            'message' => 'The amount of cash advance :advance_number was changed by :reviser_name from :old_total to :new_total. Reason: :reason',
        ],

        /*
        | Tanggal pembayaran yang sudah dijanjikan ikut batal. Disebut
        | terang-terangan karena itulah yang sudah dicatat pemohon dari
        | email sebelumnya -- dan tanpa menyebutnya, kabar ini hanya
        | memberi tahu bahwa ada sesuatu yang berubah.
        |
        | Dua kalimat karena dokumen lama bisa saja tidak pernah punya
        | tanggal pembayaran.
        */
        'receipt_reverted' => [
            'title' => 'Cash Advance Receipt Undone',
            'with_date' => 'The receipt of cash advance :advance_number was undone by :actor_name. The :scheduled_date payment date is cancelled with it, and the document is back to approved. Reason: :reason',
            'without_date' => 'The receipt of cash advance :advance_number was undone by :actor_name. The document is back to approved. Reason: :reason',
        ],
    ],

    /*
    | Cash Advance Realization -- accountability for money already disbursed.
    */
    'cash_advance_realization' => [
        'receipt_request' => [
            'title' => 'Realization Awaiting Receipt',
            'message' => 'Realization :realization_number worth Rp :total_amount is waiting for you to receive it.',
        ],

        'received' => [
            'title' => 'Realization Received',
            'message' => 'Your realization :realization_number was received by :receiver_name.',
            'message_scheduled' => 'Your realization :realization_number was received by :receiver_name and its shortfall is scheduled for payment on :payment_date.',
        ],

        /*
        | Outside the approval flow: recipients are the settlement permission
        | holders, picked according to which way the money moves.
        */
        'return_request' => [
            'title' => 'Surplus You Need to Return',
            'message' => 'Finance has received realization :realization_number, which leaves Rp :difference_amount for you to return. Mark the return once you have transferred it, with the transfer receipt attached.',
        ],

        'return_declared' => [
            'title' => 'Returned Surplus Awaiting Confirmation',
            'message' => ':requester_name states that the Rp :difference_amount surplus on realization :realization_number has been returned. Please check and confirm it.',
        ],

        'finalized' => [
            'title' => 'Realization Completed',
            'message' => 'Realization :realization_number has been checked and approved by :actor_name. Its value matches the request exactly, so nothing needs to be paid or returned.',
        ],

        'finance_approved_return' => [
            'title' => 'Fund Return Confirmed',
            'message' => 'Finance states that the Rp :difference_amount surplus on realization :realization_number has been received. The process is complete.',
        ],

        'finance_approved_reimburse' => [
            'title' => 'Realization Approved by Finance',
            'message' => 'Realization :realization_number has been checked and approved by :actor_name. The Rp :difference_amount shortfall will be paid to you.',
        ],

        'return_rejected' => [
            'title' => 'Return Declaration Rejected',
            'message' => 'Your return declaration for realization :realization_number was rejected by :actor_name. Reason: :reason',
        ],

        'reimburse_request' => [
            'title' => 'Realization Shortfall Awaiting Payment',
            'message' => 'Realization :realization_number has been approved and its shortfall of Rp :difference_amount must be paid to the requester.',
        ],
        'approval_request' => [
            'title' => 'Realization Approval',
            'message_with_label' => 'Realization :realization_number is awaiting your approval at step :step_order (:step_label).',
            'message_without_label' => 'Realization :realization_number is awaiting your approval at step :step_order.',
        ],
        'approval_step_pending' => [
            'title' => 'Realization Approval Step Approved',
            'message' => 'Realization :realization_number has been approved by :approver_name at step :step_order and is still awaiting further approval.',
        ],
        'approval_step_final' => [
            'title' => 'Realization Approved',
            'message' => 'Realization :realization_number has been fully approved by :approver_name.',
        ],
        'rejected' => [
            'title' => 'Realization Rejected',
            'message' => 'Realization :realization_number has been rejected by :rejecter_name.',
        ],
        'settled' => [
            'title' => 'Realization Difference Settled',
            'message' => 'The difference on realization :realization_number has been settled by :settler_name.',
        ],

        /*
        | Tanggal pembayaran yang sudah dijanjikan ikut batal. Disebut
        | terang-terangan karena itulah yang sudah dicatat pemohon dari
        | email sebelumnya -- dan tanpa menyebutnya, kabar ini hanya
        | memberi tahu bahwa ada sesuatu yang berubah.
        |
        | Dua kalimat karena dokumen lama bisa saja tidak pernah punya
        | tanggal pembayaran.
        */
        'receipt_reverted' => [
            'title' => 'Cash Advance Realization Receipt Undone',
            'with_date' => 'The receipt of cash advance realization :realization_number was undone by :actor_name. The :scheduled_date payment date is cancelled with it, and the document is back to approved. Reason: :reason',
            'without_date' => 'The receipt of cash advance realization :realization_number was undone by :actor_name. The document is back to approved. Reason: :reason',
        ],
    ],
    'business_trip' => [
        'approval_request' => [
            'title' => 'Business Trip Awaiting Approval',
            'message_with_label' => 'Business trip :trip_number is waiting for your approval at step :step_order (:step_label).',
            'message_without_label' => 'Business trip :trip_number is waiting for your approval at step :step_order.',
        ],

        'approval_step_pending' => [
            'title' => 'One Business Trip Step Approved',
            'message' => 'Business trip :trip_number was approved by :approver_name at step :step_order. Waiting for the next step.',
        ],

        'approval_step_final' => [
            'title' => 'Business Trip Approved',
            'message' => 'Business trip :trip_number has been fully approved by :approver_name. You may now submit the cash advance.',
        ],

        'rejected' => [
            'title' => 'Business Trip Rejected',
            'message' => 'Business trip :trip_number was rejected by :approver_name. Notes: :notes',
        ],

        /*
        | Untuk pihak yang mengurus pemesanan, bukan untuk pemohon.
        | Nada dan isinya berbeda: yang dibutuhkan pembacanya adalah
        | siapa yang berangkat, ke mana, dan kapan.
        */
        'travel_arrangement' => [
            'title' => 'Business trip ready for arrangements',
            'message' => 'Business trip :trip_number for :employee_name is fully approved. Destination :destination, departing :depart_date.',
        ],
        /*
        | One notice per arrangement, for whoever is travelling.
        |
        | Three sentences rather than one: booked, replaced and cancelled have
        | different consequences for the reader. A uniform "an arrangement
        | changed" forces them to open the app just to find out whether they
        | need to do anything.
        */
        'arrangement' => [
            'created' => [
                'title' => 'Travel Arrangement Booked',
                'message' => 'For business trip :trip_number, :type has been booked (:vendor). The details are on the trip page.',
            ],

            'replaced' => [
                'title' => 'Replacement Arrangement Booked',
                'message' => 'For business trip :trip_number, :type has been rebooked (:vendor), replacing the cancelled one. Please use this latest booking.',
            ],

            'cancelled' => [
                'title' => 'Travel Arrangement Cancelled',
                'message' => 'For business trip :trip_number, :type (:vendor) has been cancelled. The reason is on the trip page.',
            ],

            'type_penginapan' => 'accommodation',
            'type_tiket' => 'flight ticket',
            'type_transport' => 'local transport',
            'type_lainnya' => 'other arrangement',

            'vendor_unset' => 'provider not stated',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Revisi dokumen
    |--------------------------------------------------------------------------
    | Satu kelompok kalimat untuk empat modul. Nama modulnya datang sebagai
    | parameter :module -- bukan karena hemat, melainkan karena kalimatnya
    | memang sama: yang berbeda hanya dokumen apa yang dimaksud.
    |--------------------------------------------------------------------------
    */
    'fund_request_revision' => [
        'returned' => [
            'title' => 'Document Returned for Revision',
            'message' => ':number was returned by :by for revision. Reason: :reason',
        ],

        'being_revised' => [
            'title' => 'Revision in Progress',
            'message' => ':number, which you returned, is being revised by its requester.',
        ],

        'resubmitted' => [
            'title' => 'Revised Document Awaiting Approval',
            'message' => ':number was resubmitted as revision :revision and is awaiting your approval. Its contents have changed since the previous submission.',
        ],

        'resubmitted_returner' => [
            'title' => 'Revision Resubmitted',
            'message' => ':number, which you returned, has been corrected and resubmitted as revision :revision.',
        ],
    ],

    'petty_cash' => [
        'approval_request' => [
            'title' => 'Petty Cash Awaiting Approval',
            'message' => ':number for Rp :amount from branch :branch is awaiting your approval.',
        ],

        'topup_approval_request' => [
            'title' => 'Petty Cash Top Up Awaiting Approval',
            'message' => ':number for Rp :amount for the branch :branch petty cash is awaiting your approval.',
        ],

        'step_approved' => [
            'title' => 'One Step Approved',
            'message' => ':number was approved by :approver and moved to the next step.',
        ],

        'approved' => [
            'title' => 'Petty Cash Fully Approved',
            'message' => ':number for Rp :amount was fully approved by :approver. '
                . 'You can collect the cash from your branch petty cash holder.',
        ],

        'topup_approved' => [
            'title' => 'Top Up Approved',
            'message' => ':number for Rp :amount was approved by :approver. '
                . 'The petty cash balance increases once the journal voucher on this document is approved.',
        ],

        'rejected' => [
            'title' => 'Request Rejected',
            'message' => ':number was rejected by :approver. Reason: :reason',
        ],

        /*
        | Goes to the PETTY CASH HOLDER, not the requester: the requester just
        | pressed the button themselves. The person who needs to know is the
        | one whose cash went down.
        */
        'received' => [
            'title' => 'Petty Cash Collected',
            'message' => ':receiver confirmed receiving Rp :amount for :number. '
                . 'Your branch petty cash balance has been reduced by that much.',
        ],

        'ready_for_pickup' => [
            'title' => 'Your Claim Cash Is Ready',
            'message' => ':pic has collected Rp :amount for :number from the branch petty cash. '
                . 'You can pick it up from them.',
        ],

        'low_balance' => [
            'title' => 'Petty Cash Balance Running Low',
            'message' => 'The branch :branch petty cash balance is down to Rp :balance of its Rp :ceiling ceiling, below the :percentage% mark. Request a top up of Rp :topup so the next small claims can still be paid.',
        ],
    ],

    'other_payment' => [
        'approval_request' => [
            'title' => 'Other Payment Approval',
            'message_with_label' => ':other_payment_number is waiting for your approval at step :step_order (:step_label).',
            'message_without_label' => ':other_payment_number is waiting for your approval at step :step_order.',
        ],

        'approval_step_pending' => [
            'title' => 'Other Payment Approval Step Approved',
            'message' => ':other_payment_number was approved by :approver_name at step :step_order and is still waiting for the next approval.',
        ],

        'approval_step_final' => [
            'title' => 'Other Payment Approved',
            'message' => ':other_payment_number has been fully approved by :approver_name.',
        ],

        'rejected' => [
            'title' => 'Other Payment Rejected',
            'message' => ':other_payment_number was rejected by :rejecter_name.',
        ],

        'cancelled' => [
            'title' => 'Other Payment Cancelled',
            'message' => ':other_payment_number was cancelled by :canceller_name, and its document has been removed from Accurate.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Journal Voucher
    |--------------------------------------------------------------------------
    */
    'journal_voucher' => [
        'approval_request' => [
            'title' => 'Journal Voucher Approval',
            'message_with_label' => ':voucher_number is waiting for your approval at step :step_order (:step_label).',
            'message_without_label' => ':voucher_number is waiting for your approval at step :step_order.',
        ],

        'approval_step_pending' => [
            'title' => 'Journal Voucher Approval Step Approved',
            'message' => ':voucher_number was approved by :approver_name at step :step_order and is still waiting for the next approval.',
        ],

        'approval_step_final' => [
            'title' => 'Journal Voucher Approved',
            'message' => ':voucher_number has been fully approved by :approver_name.',
        ],

        'rejected' => [
            'title' => 'Journal Voucher Rejected',
            'message' => ':voucher_number was rejected by :rejecter_name.',
        ],

        'cancelled' => [
            'title' => 'Journal Voucher Cancelled',
            'message' => ':voucher_number was cancelled by :canceller_name, and its journal has been removed from Accurate.',
        ],
    ],

];
