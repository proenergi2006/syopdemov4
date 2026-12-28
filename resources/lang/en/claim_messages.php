<?php

/*
|--------------------------------------------------------------------------
| Claim API messages
|--------------------------------------------------------------------------
| Covers the CRUD stage only. Keys for submit, approval, payment, export and
| printing follow along with those stages.
|--------------------------------------------------------------------------
*/

return [
    'user_not_authenticated' => 'Your session has expired. Please sign in again.',

    'index' => [
        'loaded' => 'Claim data loaded successfully.',
        'load_failed' => 'Failed to load claim data.',
    ],

    'show' => [
        'loaded' => 'Claim detail loaded successfully.',
        'not_found' => 'Claim not found or you do not have access to it.',
        'failed' => 'Failed to load claim detail.',
    ],

    'store' => [
        'forbidden' => 'You do not have permission to create a claim.',
        'success' => 'Claim saved as draft.',
        'invalid' => 'Claim data is not valid.',
        'failed' => 'Failed to save the claim.',
    ],

    'update' => [
        'forbidden' => 'You do not have permission to update a claim.',
        'only_draft' => 'Only draft claims can be updated.',
        'success' => 'Claim updated successfully.',
        'failed' => 'Failed to update the claim.',
    ],

    'destroy' => [
        'forbidden' => 'You do not have permission to delete a claim.',
        'only_draft' => 'Only draft claims can be deleted.',
        'success' => 'Claim deleted successfully.',
        'failed' => 'Failed to delete the claim.',
    ],

    'submit' => [
        'forbidden' => 'You do not have permission to submit a claim.',
        'only_draft' => 'Only draft claims can be submitted.',
        'items_unavailable' => 'The claim has no expense lines yet.',
        'signature_missing' => 'You do not have a digital signature yet.',
        'success' => 'Claim submitted successfully.',
        'failed' => 'Failed to submit the claim.',
    ],

    'approve' => [
        'not_in_progress' => 'The claim is not currently in the approval process.',
        'final_success' => 'Claim has been fully approved.',
        'step_success' => 'Approval step completed successfully.',
        'waiting_others' => 'Your approval was saved and is still waiting for other approvers on the same step.',
        'failed' => 'The approval could not be processed.',
    ],

    'reject' => [
        'not_in_progress' => 'The claim is not currently in the approval process.',
        'success' => 'Claim rejected successfully.',
        'failed' => 'The rejection could not be processed.',
    ],

    'finance_reject' => [
        'forbidden' => 'You do not have access to reject claims at the finance stage.',
        'wrong_status' => 'Only approved claims that have not been paid can be rejected at the finance stage.',
        'success' => 'Claim rejected successfully.',
        'failed' => 'The rejection could not be processed.',
    ],

    'receive' => [
        'forbidden' => 'You do not have access to receive claims.',
        'only_approved' => 'Only approved claims can be marked as received.',
        'success' => 'The claim was marked as received.',
        'failed' => 'Failed to receive the claim.',
    ],

    'petty_cash' => [
        'receive_via_petty_cash' => 'This claim is Rp :amount, within the petty cash threshold for branch :branch (Rp :threshold), '
            . 'so it does not need to be received here. The money comes out of petty cash: the branch petty cash holder '
            . 'bundles it into a Petty Cash form, and this claim becomes paid when that form is disbursed.',
        'pay_via_petty_cash' => 'This claim is paid through a Petty Cash form, not from here. '
            . 'The petty cash holder of branch :branch creates the form, and this claim becomes paid when that form is disbursed.',
        'unreceive_locked' => 'This claim receipt cannot be reverted because it is already part of Petty Cash form :number. '
            . 'Cancel that petty cash form first.',
        'no_ceiling' => 'Branch :branch has no active petty cash ceiling.',
    ],

    'pay' => [
        'only_received' => 'Only received claims can be reimbursed.',


        'needs_other_payment' => 'This claim has no Other Payment yet, so it cannot be reimbursed. Raise a Other Payment for it first -- the Other Payment is the payment document. Marking it paid now would close that door: a paid claim can no longer be raised into a Other Payment.',
        'forbidden' => 'You do not have permission to mark a claim as reimbursed.',
        'only_approved' => 'Only approved claims can be reimbursed.',
        'success' => 'Claim marked as reimbursed.',
        'failed' => 'Failed to process the reimbursement.',
    ],
    'cancel' => [
        'forbidden' => 'You do not have permission to cancel a claim.',
        'only_approved' => 'Only approved claims can be cancelled.',
        'success' => 'Claim cancelled successfully.',
        'failed' => 'Failed to cancel the claim.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Excel export
    |--------------------------------------------------------------------------
    */
    'export' => [
        'forbidden' => 'You do not have permission to export claim data.',
        'failed' => 'Failed to export the claim data.',
        'filename' => 'Claim',
        'sheet_title' => 'Claim',
        'no_item' => '(no lines)',

        'columns' => [
            'no' => 'No',
            'claim_number' => 'Claim No.',
            'date' => 'Date',
            'branch' => 'Branch',
            'department' => 'Department',
            'transaction_category' => 'Transaction Category',
            'subject' => 'Subject',
            'item_date' => 'Line Date',
            'item_description' => 'Line Description',
            'item_amount' => 'Line Amount',
            'total_amount' => 'Claim Total',
            'status' => 'Status',
            'created_by' => 'Created By',
        ],
    ],

    'print' => [
        'not_found' => 'Claim not found.',
        'not_printable' => 'A claim can only be printed after it is approved.',
        'url_failed' => 'Failed to create the print URL.',
        'failed' => 'Failed to generate the printout.',
    ],
    'items' => [
        'required' => 'Expense lines are required.',
        'description_required' => 'Description on row :row is required.',
        'date_required' => 'Date on row :row is required.',
        'amount_required' => 'Amount on row :row is required and must be greater than 0.',
        'attachment_required' => 'Row :row requires at least one attachment.',
    ],

    'access_assignment' => [
        'branch_department_required' => 'Branch and department are required.',
        'no_access_branch_department' => 'You do not have access to that branch and department.',
        'no_access_create' => 'You do not have access to create a claim for that branch and department.',
    ],

    /*
    | Claim yang menagihkan perjalanan dinas.
    |
    | Satu perdin hanya boleh dipegang satu dokumen yang masih hidup --
    | FPU atau Claim, tidak keduanya. Tanpa itu, satu perjalanan bisa
    | dibayar dua kali lewat dua pintu yang berbeda.
    */
    'business_trip' => [
        'required' => 'A claim with a business trip transaction category must reference an approved Business Trip document.',
        'not_eligible' => 'The selected Business Trip cannot be used: make sure it is yours, already approved, and not already taken by another live cash advance or claim.',
        'trip_not_approved' => 'This claim cannot be paid yet: business trip :number is still awaiting management approval.',
        'trip_not_valid' => 'This claim cannot be paid: business trip :number has been cancelled or rejected.',
        'item_date_outside_trip' => 'Row :row: the date falls outside Business Trip :number (:from to :to). Travel costs cannot be dated outside the trip itself.',
    ],
    /*
    | Himpunan keterangan transaksi sebuah Claim.
    |
    | Headernya menyatakan himpunan yang boleh dipakai baris rinciannya;
    | barisnya memilih dari himpunan itu, bukan dari seluruh master.
    |
    | single_for_non_routine dan request_type_mismatch tidak pernah terpakai
    | di Claim -- ia tidak punya sifat pengajuan. Tetap disediakan karena
    | layanannya dipakai bersama FPU, dan kunci yang hilang akan tampil
    | sebagai nama kuncinya sendiri di layar orang.
    */
    'transaction_category_set' => [
        'required' => 'At least one transaction category must be selected.',
        'single_for_non_routine' => 'Only one transaction category is allowed.',
        'unknown' => 'One of the transaction categories is not recognised. Reload the page and select again.',
        'request_type_mismatch' => 'Transaction category :categories does not apply to :request_type requests.',
        'item_required' => 'Row :row: the transaction category has not been selected.',
        'item_not_in_set' => 'Row :row: its transaction category is not among those selected at the top of the claim.',
        'category_without_item' => 'Transaction category :categories has no detail lines at all. Add a line for it, or remove that transaction category at the top of the claim.',
    ],

];
