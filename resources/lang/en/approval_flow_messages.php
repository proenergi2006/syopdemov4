<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pesan layar Alur Persetujuan
    |--------------------------------------------------------------------------
    | Berkas ini baru memuat satu kelompok pesan. Sebagian besar penolakan di
    | ApprovalFlowController masih ditulis langsung di kodenya -- memindahkan
    | seluruhnya adalah pekerjaan tersendiri, dan menambahkannya sambil lalu
    | akan membuat satu layar berbicara dua gaya.
    |--------------------------------------------------------------------------
    */

    'requester_approver_unsupported' => 'The "Requester" approver does not apply to :document_type. This type is only for documents that bundle other documents, because the requester it refers to is the requester of the source document.',

];
