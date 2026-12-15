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

    'not_deletable' => 'Only Journal Vouchers in draft or need revision status can be deleted.',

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
    ],
];
