<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Access
    |--------------------------------------------------------------------------
    */
    'forbidden_view' => 'You do not have permission to view Journal Vouchers.',

    'forbidden_create' => 'You do not have permission to create Journal Vouchers.',

    'forbidden_update' => 'You do not have permission to update Journal Vouchers.',

    'forbidden_delete' => 'You do not have permission to delete Journal Vouchers.',

    'not_found' => 'That Journal Voucher was not found.',

    /*
    |--------------------------------------------------------------------------
    | Source document
    |--------------------------------------------------------------------------
    */
    'unknown_document_type' => 'That document type is not registered as a Journal Voucher source.',

    'document_not_found' => 'The selected document was not found.',

    /*
    | Deliberately one sentence for three situations at once -- not yet fully
    | approved, already journalised by another voucher, or simply outside this
    | person's access scope. Telling them apart only reveals the existence of
    | documents they are not allowed to see.
    */
    'document_not_available' => 'That document cannot be journalised. It may not be fully approved yet, or it is already used on another Journal Voucher.',

    'document_taken' => 'That document is already journalised on another Journal Voucher.',

    /*
    |--------------------------------------------------------------------------
    | Create, update, delete
    |--------------------------------------------------------------------------
    */
    'created' => 'Journal Voucher saved successfully.',

    'updated' => 'Journal Voucher changes saved successfully.',

    'deleted' => 'Journal Voucher deleted successfully.',

    'not_editable' => 'Only Journal Vouchers in draft or need revision status can be edited.',

    'not_deletable' => 'Only Journal Vouchers in draft status can be deleted.',

    /*
    |--------------------------------------------------------------------------
    | Fields
    |--------------------------------------------------------------------------
    */
    'validation' => [
        'number_required' => 'Journal Voucher number is required.',

        'number_taken' => 'That Journal Voucher number is already used by another document.',

        'date_required' => 'Journal Voucher date is required.',

        'source_required' => 'Select one document to journalise.',

        'debit_required' => 'The debit account is required.',

        'cancel_reason_required' => 'A cancellation reason of at least 3 characters is required.',

        'credit_required' => 'The credit account is required.',

        'accounts_same' => 'The debit and credit accounts cannot be the same.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Accurate Online
    |--------------------------------------------------------------------------
    */
    'saved_accurate_failed' => 'The journal voucher was saved, but it has not reached Accurate Online. :reason',

    'accurate_rejected' => 'Accurate Online rejected this document: :reason',

    'accurate_failed' => 'Accurate Online rejected this document without stating a reason.',

    'accurate_no_id' => 'Accurate Online answered successfully but did not include the document id, '
        . 'so that document can no longer be found from here. Contact an admin.',

    'accurate_sent_not_recorded' => 'The document IS already in Accurate Online (id :id), '
        . 'but recording it here failed. Do not save again -- contact an admin first.',

    'accurate_no_debit' => 'The debit account has not been chosen.',

    'accurate_no_credit' => 'The credit account has not been chosen.',

    'accurate_no_amount' => 'The journal amount is zero, so there is nothing to post.',

    'delete_accurate_failed' => 'The journal voucher was not deleted because the document could not '
        . 'be deleted in Accurate Online. :reason',

    'reject_accurate_failed' => 'The journal voucher was not rejected because its journal could not '
        . 'be removed from Accurate Online. :reason',

    'cancel_accurate_failed' => 'The journal voucher was not cancelled because its journal could not '
        . 'be removed from Accurate Online. :reason',

    'forbidden_cancel' => 'You do not have access to cancel Journal Vouchers.',

    'cancel_not_approved' => 'Only fully approved Journal Vouchers can be cancelled.',

    'cancel_balance_credited' => 'This Journal Voucher cannot be cancelled because the petty cash '
        . 'balance from :number has already been credited. The balance must be reversed first.',

    'cancelled' => 'Journal Voucher cancelled, and its journal has been removed from Accurate Online.',

    /*
    |--------------------------------------------------------------------------
    | Alur approval
    |--------------------------------------------------------------------------
    | Kalimatnya disalin dari other_payment_messages dengan nama modul yang
    | diganti. Kesamaan itu disengaja: dua modul yang gagal karena sebab yang
    | sama tidak boleh menjelaskannya dengan dua cara berbeda.
    |--------------------------------------------------------------------------
    */
    'approval_already_built' => 'The approval chain for this Journal Voucher has already been built.',

    'approval_amount_zero' => 'The Journal Voucher amount must be greater than 0 before it can be submitted.',

    'approval_cancelled_by_reject' => 'Cancelled because the Journal Voucher was rejected.',

    'approval_criteria_amount' => 'amount Rp :value',

    'approval_criteria_area' => 'area :value',
    'approval_criteria_source_type' => 'source document type :value',

    'approval_criteria_department' => 'department :value',

    'approval_criteria_join' => 'and',

    'approval_flow_missing' => 'No Journal Voucher approval flow was found for :criteria. Complete the Journal Voucher approval matrix for that combination.',

    'approval_flow_missing_global' => 'No active Journal Voucher approval flow covers Rp :amount yet. The Journal Voucher module is set to apply globally -- no matrix condition, no transaction category -- so a single active Journal Voucher flow that covers that amount is enough. Create or activate one under Approval Flow.',

    'approval_flow_no_steps' => 'A Journal Voucher approval flow was found, but it has no approvers yet.',

    'approval_no_approver_left' => 'No approver is left on this Journal Voucher approval flow for you. Ask an administrator to check the approval matrix.',

    'approval_no_branch' => 'The Journal Voucher has no branch yet.',

    'approval_no_signature' => 'You do not have a digital signature yet, so you cannot approve.',

    'approval_not_in_progress' => 'This Journal Voucher is not in approval right now.',

    'approval_not_yours' => 'You are not the active approver for this Journal Voucher.',

    'approval_reject_needs_notes' => 'A reason for the rejection is required.',

    'approval_scope_unsupported' => 'Approver scope ":scope" on step ":step" is not supported.',

    'approval_skipped_any' => 'Skipped because approval mode ANY was already satisfied by :name.',

    'approval_step_empty' => 'No approver was found for step ":step" on this Journal Voucher\'s branch.',

    'approval_step_no_approver' => 'The approver on step ":step" has not been configured.',

    'approval_step_no_branches' => 'The branches handled by the approver on step ":step" have not been configured.',

    'approval_step_scope_must_global' => 'Step ":step" uses a department or the peer-approval rule, so its scope must be Global.',

    'approval_type_unsupported' => 'Approver type ":type" on step ":step" is not supported.',

    'approve_source_missing' => 'The source document of this voucher no longer exists, so the approval cannot be completed. Please contact an administrator.',

    'approved' => 'Your approval has been saved.',

    'approved_final' => 'Journal Voucher fully approved.',

    'forbidden_approve' => 'You do not have access to approve Journal Vouchers.',

    'forbidden_submit' => 'You do not have access to submit Journal Vouchers.',

    'rejected' => 'Journal Voucher rejected.',

    'submit_draft_only' => 'Only Journal Vouchers that are a draft or need revision can be submitted.',

    'submit_needs_accurate' => 'This Journal Voucher has not reached Accurate, so it cannot be submitted yet. Open its edit page and press Save to send it again.',

    'submit_needs_resync' => 'The latest changes to this Journal Voucher have not reached Accurate, so the figures here differ from the books. Open its edit page and press Save to send them again before submitting.',

    'submitted' => 'Journal Voucher submitted.',

    /* Lihat keterangan panjangnya di berkas id. */
    'attachment_file_missing' => 'The file is no longer in storage, re-upload it on the top up document',

    'attachment_unreadable' => 'The file could not be read, re-upload it on the top up document',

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


    'print' => [
        'not_printable' => 'A Journal Voucher can only be printed once it is fully approved.',
        'failed' => 'The Journal Voucher could not be printed. Please try again shortly.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Excel export
    |--------------------------------------------------------------------------
    | Column headings are read by JournalVoucherExport through __(), so the key
    | names also decide the column order in the file -- see headings() there.
    |
    | "Basis Document" is the document CARRIED BY the source document, one level
    | deeper: Journal Voucher -> Petty Cash Top Up -> Petty Cash documents.
    |--------------------------------------------------------------------------
    */
    'export' => [
        'forbidden' => 'You do not have access to export Journal Voucher data.',
        'failed' => 'The Journal Voucher export could not be processed.',
        'filename' => 'Journal_Voucher',
        'sheet_title' => 'Journal Voucher',
        'no_basis' => '(no basis documents)',

        'columns' => [
            'no' => 'No',
            'voucher_number' => 'Voucher No.',
            'date' => 'Date',
            'branch' => 'Branch',
            'department' => 'Department',
            'document_type' => 'Document Type',
            'source_number' => 'Source Document No.',
            'source_amount' => 'Source Document Amount',
            'basis_period' => 'Basis Period',
            'debit_account' => 'Debit Account',
            'credit_account' => 'Credit Account',
            'basis_number' => 'Basis Document No.',
            'basis_date' => 'Received Date',
            'basis_amount' => 'Basis Document Amount',
            'total_amount' => 'Journal Amount',
            'status' => 'Status',
            'accurate_number' => 'Accurate No.',
            'notes' => 'Notes',
            'created_by' => 'Created By',
        ],
    ],
];
