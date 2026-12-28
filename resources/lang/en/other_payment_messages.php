<?php

return [
    'forbidden_view' => 'You do not have access to view Other Payments.',

    'forbidden_create' => 'You do not have access to create Other Payments.',

    'not_found' => 'That Other Payment was not found.',

    'unknown_document_type' => 'That document type is not registered as a Other Payment source.',

    'document_not_found' => 'The selected document was not found.',

    'document_not_available' => 'That document cannot be raised into a Other Payment. Its paperwork may not have been received yet, it may already be disbursed, or it may already be used on another Other Payment.',

    'forbidden_update' => 'You do not have access to edit Other Payments.',

    'not_draft' => 'Only draft Other Payments can be edited.',
    'not_editable' => 'Only Other Payments that are draft or need revision can be edited.',

    'number_taken' => 'That Other Payment number is already used by another document.',

    'duplicate_source' => 'That document has already been raised into another Other Payment.',

    'item_line_unknown' => 'Detail line :line does not exist on the source document.',

    'sources_required' => 'Choose at least one document to disburse.',

    'duplicate_document_in_voucher' => 'One document was chosen twice on this voucher.',

    'mixed_document_type' => 'One Other Payment may only disburse a single document type. The chosen ones mix :types.',

    'mixed_department' => 'Every document on one Other Payment must come from the same department. Chosen: :documents.',

    'mixed_branch' => 'Every document on one Other Payment must come from the same branch. Chosen: :documents.',

    'item_line_unknown_on' => 'Detail line :line does not exist on document :document.',

    'items_required' => 'A Other Payment cannot be saved without details.',

    'created' => 'Other Payment saved.',

    'updated' => 'Other Payment changes saved.',

    'save_failed' => 'The Other Payment could not be saved.',

    /*
    |--------------------------------------------------------------------------
    | Deleting
    |--------------------------------------------------------------------------
    */
    'forbidden_delete' => 'You do not have access to delete Other Payments.',

    'delete_draft_only' => 'Only draft Other Payments can be deleted.',

    'delete_accurate_failed' => 'This document could not be deleted in Accurate, so the deletion was cancelled. The Other Payment is still intact. Accurate said: :reason',

    'reject_accurate_failed' => 'This document could not be removed from Accurate, so the rejection was cancelled. The Other Payment is still running. Accurate said: :reason',

    'cancel_accurate_failed' => 'This document could not be removed from Accurate, so the cancellation was cancelled. The Other Payment is still valid. Accurate said: :reason',

    'forbidden_cancel' => 'You do not have access to cancel Other Payments.',

    'cancel_not_approved' => 'Only fully approved Other Payments can be cancelled.',

    'cancel_reason_required' => 'A cancellation reason of at least 3 characters is required.',

    'cancelled' => 'Other Payment cancelled, and its document has been removed from Accurate. The documents inside it can be used by another voucher.',

    'delete_local_failed' => 'The document was deleted in Accurate, but the Other Payment could not be deleted here. Do not press Save on this voucher -- that would raise a new document in Accurate. Try deleting it once more, and report it if it fails again.',

    'deleted' => 'Other Payment deleted.',

    'accurate_no_cash_bank' => 'No cash/bank account was chosen, so there is no source of funds to record in Accurate.',

    'accurate_no_payee' => 'The payee has not been filled in. Accurate requires it on every Other Payment.',

    'accurate_no_items' => 'A Other Payment without details cannot be sent to Accurate.',

    'accurate_item_no_account' => 'The Accurate account on line :lines has not been chosen.',

    'accurate_rejected' => 'Accurate rejected this document: :reason',

    'accurate_failed' => 'Sending to Accurate failed, and Accurate gave no reason.',

    'accurate_no_id' => 'Accurate reported success but returned no document id. Check Accurate directly before retrying.',

    'accurate_sent_not_recorded' => 'The document reached Accurate with id :id, but could not be recorded here. Do not save again before it is checked -- contact IT and quote that id.',

    'saved_accurate_failed' => 'The Other Payment was saved as a draft, but it has not reached Accurate. :reason',

    /*
    |--------------------------------------------------------------------------
    | Sending evidence files to Accurate
    |--------------------------------------------------------------------------
    */
    'attachment_file_missing' => 'The file is no longer in storage, re-upload it on the source document',

    'attachment_unreadable' => 'The file could not be read, re-upload it on the source document',

    'attachment_bad_type' => 'Accurate does not accept :type files, only :allowed',

    'attachment_too_big' => 'It is :size, over Accurate\'s :max limit per file',

    'attachment_too_many' => 'The Accurate document is full, its limit is :max files',

    'attachment_no_answer' => 'Accurate gave no readable answer',

    'attachment_rejected_unknown' => 'Accurate rejected it without giving a reason',



    'attachment_delete_failed' => 'Could not be deleted in Accurate: :reason',



    'attachment_no_remote_id' => 'Its attachment id was never recorded, it has to be removed by hand in Accurate',

    'attachment_partial' => ':failed of :total evidence files have not reached Accurate. :detail',

    'attachment_leftover' => 'Old evidence is still attached in Accurate although this voucher no longer uses it (:count). :detail',



    'attachment_detail' => ':reason (:names)',

    'attachment_and_more' => 'and :count more',

    /* Lihat keterangan di berkas id-nya. */
    'attachment_retry' => 'Save once more after fixing them.',

    /*
    |--------------------------------------------------------------------------
    | Submitting and approval
    |--------------------------------------------------------------------------
    */
    'forbidden_submit' => 'You do not have access to submit Other Payments.',

    'forbidden_approve' => 'You do not have access to approve Other Payments.',

    'submit_draft_only' => 'Only Other Payments that are a draft or need revision can be submitted.',

    'submitted' => 'Other Payment submitted.',

    'submit_needs_resync' => 'The latest changes to this Other Payment have not reached Accurate, so the figures here differ from the books. Open its edit page and press Save to send them again before submitting.',

    'submit_needs_accurate' => 'This Other Payment has not reached Accurate, so it cannot be submitted yet. Open its edit page and press Save to send it again.',

    'approved' => 'Your approval has been saved.',

    'approved_final' => 'Other Payment fully approved.',

    'rejected' => 'Other Payment rejected.',

    'approval_not_in_progress' => 'This Other Payment is not in approval right now.',

    'approval_not_yours' => 'You are not the active approver for this Other Payment.',

    'approval_no_signature' => 'You do not have a digital signature yet, so you cannot approve.',

    'approval_reject_needs_notes' => 'A reason for the rejection is required.',

    'approval_requester_needs_single_source' => 'Step ":step" is approved by the source document\'s requester, so this voucher must hold exactly one document -- it currently holds :count. One approval must not release money belonging to more than one person.',
    'approval_requester_unknown_source' => 'Step ":step" does not recognise source document type ":type", so its requester cannot be determined.',
    'approval_requester_source_missing' => 'Step ":step" could not find this voucher\'s source document, so its requester cannot be determined.',
    'approval_requester_not_found' => 'Step ":step" found no requester on the source document. Check the requester on that document, then submit again.',
    'approval_already_built' => 'The approval chain for this Other Payment has already been built.',

    'approval_amount_zero' => 'The Other Payment amount must be greater than 0 before it can be submitted.',

    'approval_no_department' => 'The Other Payment has no department, so no approval flow can be found.',

    'approval_no_branch' => 'The Other Payment has no branch yet.',

    /*
    | The criteria are assembled in OtherPaymentApprovalGeneratorService from the
    | module switches: only the ones actually used are named.
    */
    'approval_flow_missing' => 'No Other Payment approval flow was found for :criteria. Complete the Other Payment approval matrix for that combination.',

    /*
    | The Other Payment module is set to global: telling the admin to complete "the
    | matrix" here would be misleading, since the matrix is not consulted.
    */
    'approval_flow_missing_global' => 'No active Other Payment approval flow covers Rp :amount yet. The Other Payment module is set to apply globally -- no matrix condition, no transaction category -- so a single active Other Payment flow that covers that amount is enough. Create or activate one under Approval Flow.',

    'approval_criteria_area' => 'area :value',
    'approval_criteria_department' => 'department :value',
    'approval_criteria_category' => 'transaction category :value',
    'sources_single_type' => 'One Other Payment may only cover a single source document type. Currently selected: :types.',
    'approval_criteria_source_type' => 'source document type :value',
    'approval_criteria_amount' => 'amount Rp :value',
    'approval_criteria_join' => 'and',

    'approval_flow_no_steps' => 'A Other Payment approval flow was found, but it has no approvers yet.',

    'approval_no_approver_left' => 'No approver is left on this Other Payment approval flow for you. Ask an administrator to check the approval matrix.',

    'approval_step_empty' => 'No approver was found for step ":step" on this Other Payment\'s branch.',

    'approval_step_no_approver' => 'The approver on step ":step" has not been configured.',

    'approval_step_no_branches' => 'The branches handled by the approver on step ":step" have not been configured.',

    'approval_step_scope_must_global' => 'Step ":step" uses a department or the peer-approval rule, so its scope must be Global.',

    'approval_scope_unsupported' => 'Approver scope ":scope" on step ":step" is not supported.',

    'approval_type_unsupported' => 'Approver type ":type" on step ":step" is not supported.',

    'approval_skipped_any' => 'Skipped because approval mode ANY was already satisfied by :name.',

    'approval_cancelled_by_reject' => 'Cancelled because the Other Payment was rejected.',
    /*
    |--------------------------------------------------------------------------
    | Excel export
    |--------------------------------------------------------------------------
    | Column headings are read by OtherPaymentExport through __(), so the key
    | names also decide the column order in the file -- see headings() there.
    |--------------------------------------------------------------------------
    */
    'export' => [
        'forbidden' => 'You do not have access to export Other Payment data.',
        'failed' => 'The Other Payment export could not be processed.',
        'filename' => 'Other_Payment',
        'sheet_title' => 'Other Payment',
        'no_item' => '(no line items)',

        'columns' => [
            'no' => 'No',
            'other_payment_number' => 'Other Payment No.',
            'date' => 'Date',
            'branch' => 'Branch',
            'department' => 'Department',
            'document_type' => 'Document Type',
            'source_documents' => 'Source Documents',
            'notes' => 'Notes',
            'item_date' => 'Line Date',
            'item_description' => 'Line Description',
            'item_category' => 'Line Category',
            'item_qty' => 'Qty',
            'item_unit_price' => 'Unit Price',
            'item_amount' => 'Line Amount',
            'item_source_document' => 'Line Source Document',
            'total_amount' => 'Voucher Total',
            'status' => 'Status',
            'accurate_number' => 'Accurate No.',
            'created_by' => 'Created By',
        ],
    ],
];
