<?php

// use App\Http\Api\Master\Controllers\ProdukController as ControllersProdukController;

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AccountSignatureController;
use App\Http\Controllers\Api\ImpersonationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\OtherPaymentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AccurateController;
use App\Http\Controllers\Api\GainLossInventoryController;
use App\Http\Controllers\Api\GoodsReceiptInventoryController;
use App\Http\Controllers\Api\GoodsReceiveController;
use App\Http\Controllers\Api\JournalVoucherController;
use App\Http\Controllers\Api\Master\ApprovalFlowController;
use App\Http\Controllers\Api\Master\WilayahController;
use App\Http\Controllers\Api\Master\CabangController;
use App\Http\Controllers\Api\Master\DepartmentController;
use App\Http\Controllers\Api\Master\ProvinsiController;
use App\Http\Controllers\Api\Master\KabupatenController;
use App\Http\Controllers\Api\Master\VendorController;
use App\Http\Controllers\Api\Master\AreaController;
use App\Http\Controllers\Api\Master\HargaJualController;
use App\Http\Controllers\Api\Master\HargaPertaminaController;
use App\Http\Controllers\Api\Master\PbbkbController;
use App\Http\Controllers\Api\Master\TerminalController;
use App\Http\Controllers\Api\Master\UserController;
use App\Http\Controllers\Api\Master\RoleController;
use App\Http\Controllers\Api\Master\ProdukController;
use App\Http\Controllers\Api\Master\RoleMenuController;
use App\Http\Controllers\Api\Master\TransportirController;
use App\Http\Controllers\Api\Master\TransportirSopirController;
use App\Http\Controllers\Api\Master\UserPermissionController;

use App\Http\Controllers\Api\Master\VolumeController;
use App\Http\Controllers\Api\Master\WilayahAngkutController;

use App\Http\Controllers\Api\Master\TransportirMobilController;

use App\Http\Controllers\Api\Master\OngkosAngkutController;
use App\Http\Controllers\Api\Master\CustomerController;
use App\Http\Controllers\Api\Master\GroupCabangController;
use App\Http\Controllers\Api\Master\MasterDokumenPendukungController;
use App\Http\Controllers\Api\Master\MasterKeteranganTransaksiController;
use App\Http\Controllers\Api\Master\MasterMaterialGroupController;
use App\Http\Controllers\Api\Master\SpecialDocumentTypeController;
use App\Http\Controllers\Api\Master\MasterVendorController;
use App\Http\Controllers\Api\OngkosAngkutKapalController;
use App\Http\Controllers\Api\Master\PermissionController;
use App\Http\Controllers\Api\Master\PermissionModuleController;
use App\Http\Controllers\Api\Master\RolePermissionController;
use App\Http\Controllers\Api\PurchaseOrderInventoryController;
use App\Http\Controllers\Api\Master\UnitController as MasterUnitController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\CashAdvanceController;
use App\Http\Controllers\Api\CashAdvanceRealizationController;
use App\Http\Controllers\Api\BusinessTripArrangementController;
use App\Http\Controllers\Api\BusinessTripController;
use App\Http\Controllers\Api\ClaimController;
use App\Http\Controllers\Api\PettyCashController;
use App\Http\Controllers\Api\PettyCashTopupController;
use App\Http\Controllers\Api\Master\PettyCashCeilingController;
use App\Http\Controllers\Api\Master\BusinessTripExpenseCategoryController;
use App\Http\Controllers\Api\Master\FundRequestTransactionCategoryController;
use App\Http\Controllers\Api\Master\FundRequestLimitController;
use App\Http\Controllers\Api\Master\PaymentScheduleController;
use App\Http\Controllers\Api\PurchaseRequestController;
use App\Http\Controllers\Api\ShippingInstructionController;
use App\Http\Controllers\MasterBankController;
use App\Http\Controllers\UnitController;
use Illuminate\Support\Facades\Mail;
use App\Http\Controllers\Api\GoodsReturnController;
use App\Http\Controllers\Api\Dashboard\BusinessTripDashboardController;
use App\Http\Controllers\Api\Dashboard\CashAdvanceDashboardController;
use App\Http\Controllers\Api\Dashboard\CashAdvanceRealizationDashboardController;
use App\Http\Controllers\Api\Dashboard\ClaimDashboardController;
use App\Http\Controllers\Api\Dashboard\DashboardModuleController;
use App\Http\Controllers\Api\Dashboard\PurchaseOrderDashboardController;
use App\Http\Controllers\Api\Dashboard\GoodsReceiptDashboardController;
use App\Http\Controllers\Api\Dashboard\GoodsReturnDashboardController;
use App\Http\Controllers\Api\Dashboard\PurchaseRequestDashboardController;
use App\Http\Controllers\Api\Monitoring\QueueHealthController;
use App\Http\Controllers\Monitoring\LogViewerController;
use App\Http\Controllers\Api\Master\UserAccessAssignmentController;
use App\Http\Controllers\Api\Master\MenuController as MasterMenuController;
use App\Http\Controllers\Api\Master\MenuSectionController as MasterMenuSectionController;
use App\Http\Controllers\Api\Master\DashboardModuleController as MasterDashboardModuleController;
use App\Http\Controllers\Api\Master\ActivityLogController as MasterActivityLogController;

Route::post('/auth/login', [AuthController::class, 'login']);
// routes/api.php

Route::post('/auth/sso', [AuthController::class, 'sso']);

Route::post(
    '/auth/forgot-password',
    [AuthController::class, 'forgotPassword'],
)->middleware('throttle:forgot-password');

Route::get('/auth/reset-password/verify', [AuthController::class, 'verifyResetToken']);
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
/*
|--------------------------------------------------------------------------
| Cetakan Other Payment
|--------------------------------------------------------------------------
| DIDAFTARKAN SEBELUM GROUP AUTH DI BAWAH, dan urutan itu bukan selera.
|
| Laravel mencocokkan rute menurut urutan pendaftarannya. Di dalam group
| itu ada 'cash-bank/other-payment/{publicId}' bersegmen bebas (.*) -- ia ditulis
| begitu karena id terenkripsinya memuat garis miring. Didaftarkan
| sesudahnya, rute ini tidak akan pernah tercapai: yang di atas lebih dulu
| mencocoki 'other-payment/<id>/print-signed' dengan publicId = '<id>/print-signed',
| lalu middleware auth-nya menjawab "Unauthenticated." pada tautan yang
| justru sengaja dibuat tanpa token.
|
| Yang menjaganya bukan token melainkan tanda tangan URL yang berlaku
| sepuluh menit -- sama seperti cetakan PR, PO, FPU, Claim, dan Perdin.
| Bedanya hanya satu: yang lain aman di bawah karena publicId-nya tidak
| bersegmen bebas.
|
| where('publicId', '.*') tetap perlu di sini juga, kalau tidak Laravel
| memotong id-nya pada garis miring pertama dan menjawab 404.
|--------------------------------------------------------------------------
*/
Route::get(
    '/cash-bank/other-payment/{publicId}/print-signed',
    [OtherPaymentController::class, 'printSigned']
)->name('cash-bank.other-payment.print-signed')
    ->where('publicId', '.*')
    ->middleware('signed:relative');

/*
|--------------------------------------------------------------------------
| Cetakan Jurnal Umum
|--------------------------------------------------------------------------
| DI SINI, bukan di blok cetakan bawah bersama FPU dan Perdin, dan alasannya
| sama persis dengan Other Payment di atas: 'journal-voucher/{publicId}'
| di dalam group auth bersegmen bebas (.*) karena id terenkripsinya memuat
| garis miring. Didaftarkan sesudahnya, rute ini tidak pernah tercapai --
| yang di atas lebih dulu mencocoki publicId = '<id>/print-signed', lalu
| middleware auth-nya menjawab "Unauthenticated." pada tautan yang justru
| sengaja dibuat tanpa token.
|
| where('publicId', '.*') tetap perlu di sini juga, kalau tidak Laravel
| memotong id-nya pada garis miring pertama dan menjawab 404.
|--------------------------------------------------------------------------
*/
Route::get(
    '/general-ledger/journal-voucher/{publicId}/print-signed',
    [JournalVoucherController::class, 'printSigned']
)->name('general-ledger.journal-voucher.print-signed')
    ->where('publicId', '.*')
    ->middleware('signed:relative');

Route::middleware(['auth:sanctum', 'auth.token.idle', 'set.locale', 'log.activity'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/auth/me/permissions', [AuthController::class, 'permissions']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    /*
    | Ubah password ditutup saat menyamar: ini mengubah kredensial permanen
    | milik orang lain, dan akibatnya tidak hilang saat penyamaran berakhir.
    */
    Route::put('/account/change-password', [AccountController::class, 'changePassword'])
        ->middleware('block.impersonation');
    Route::put('/account/locale', [AccountController::class, 'updateLocale']);
    Route::get('/account/access-assignments', [AccountController::class, 'accessAssignments']);

    /*
    | Tanda tangan digital milik user sendiri -- tidak memakai permission,
    | sebagaimana ubah password: ini akunnya sendiri.
    */
    Route::prefix('account/signatures')->group(function () {
        /* Melihat tetap boleh saat menyamar -- tidak ada yang berubah. */
        Route::get('/', [AccountSignatureController::class, 'index']);

        /*
        | Yang mengubah ditutup saat menyamar. Tanda tangan digital dipakai
        | sebagai bukti persetujuan pada dokumen keuangan, dan perubahannya
        | tetap berlaku sesudah penyamaran berakhir -- user bisa mendapati
        | tanda tangannya berubah tanpa pernah menyentuhnya.
        */
        Route::middleware('block.impersonation')->group(function () {
            Route::post('/', [AccountSignatureController::class, 'store']);
            Route::post('/preview', [AccountSignatureController::class, 'preview']);
            Route::put('/{id}/activate', [AccountSignatureController::class, 'activate'])
                ->whereNumber('id');
            Route::patch('/{id}', [AccountSignatureController::class, 'update'])
                ->whereNumber('id');
            Route::delete('/{id}', [AccountSignatureController::class, 'destroy'])
                ->whereNumber('id');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | Masuk sebagai user lain
    |--------------------------------------------------------------------------
    | status, candidates, dan history dijaga permission di controller.
    |
    | stop SENGAJA tanpa permission: yang sedang login adalah user yang
    | disamari, yang tentu tidak punya izin menyamar. Yang memberi izin adalah
    | baris sesi yang terikat pada id token -- lihat ImpersonationService::stop().
    |--------------------------------------------------------------------------
    */
    Route::prefix('auth/impersonate')->group(function () {
        Route::get('/status', [ImpersonationController::class, 'status']);
        Route::get('/candidates', [ImpersonationController::class, 'candidates']);
        Route::get('/history', [ImpersonationController::class, 'history']);
        Route::get('/history/{id}', [ImpersonationController::class, 'show'])
            ->whereNumber('id');
        Route::post('/stop', [ImpersonationController::class, 'stop']);
        Route::post('/{userId}', [ImpersonationController::class, 'start'])
            ->whereNumber('userId');
    });
    Route::get(
        'master/cabang/options',
        [CabangController::class, 'dropdownSelect']
    );

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'read']);
    Route::delete('/notifications/read', [NotificationController::class, 'deleteRead']);

    Route::apiResource('master/wilayah', WilayahController::class);
    Route::apiResource('master/provinsi', ProvinsiController::class);
    Route::apiResource('master/kabupaten', KabupatenController::class);
    // Route::apiResource('master/vendor', VendorController::class);
    Route::apiResource('master/area', AreaController::class);
    Route::apiResource('master/terminal', TerminalController::class);
    Route::get('master/roles', [RoleController::class, 'index']);
    Route::prefix('master/user')->middleware('auth:sanctum')->group(function () {
        Route::get('/check-signature', [UserController::class, 'checkUserSignature']);
        /*
        | Ditutup saat menyamar, sama alasannya dengan account/signatures:
        | endpoint ini membuat tanda tangan untuk user yang sedang login.
        */
        Route::post('/store-signature', [UserController::class, 'storeUserSignature'])
            ->middleware('block.impersonation');
    });

    Route::get('master/dropdown/users', [UserController::class, 'dropdown']);
    Route::get('master/dropdown/roles', [RoleController::class, 'dropdown']);

    Route::apiResource('master/produk', ProdukController::class);
    Route::apiResource('master/pbbkb', PbbkbController::class);

    Route::get('/master/role-menus', [RoleMenuController::class, 'index']);
    Route::post('/master/role-menus', [RoleMenuController::class, 'store']);
    Route::apiResource('master/transportir', TransportirController::class);

    Route::apiResource('master/sopir', TransportirSopirController::class);
    Route::apiResource('master/volume', VolumeController::class);
    Route::apiResource('master/wilayah-angkut', WilayahAngkutController::class);
    Route::apiResource('master/harga-jual', HargaJualController::class);
    Route::apiResource('master/harga-pertamina', HargaPertaminaController::class);
    Route::apiResource('master/oa-kapal', OngkosAngkutKapalController::class);

    //get API
    Route::get('/provinsi', [WilayahAngkutController::class, 'provinsi']);
    Route::get('/kabupaten/{provinsi}', [WilayahAngkutController::class, 'kabupaten']);
    Route::get('/area', [HargaPertaminaController::class, 'area']);
    Route::get('/produk', [HargaPertaminaController::class, 'produk']);
    Route::get('/terminal', [TerminalController::class, 'terminal']);
    Route::get('/transportir', [TransportirController::class, 'transportir']);
    Route::get('/oa-kapal', [OngkosAngkutKapalController::class, 'oaKapal']);
    Route::get('/pbbkb', [PbbkbController::class, 'pbbkb']);

    Route::get('master/transportir-mobil', [TransportirMobilController::class, 'index']);
    Route::post('master/transportir-mobil', [TransportirMobilController::class, 'store']);
    Route::get('master/transportir-mobil/{id}', [TransportirMobilController::class, 'show']);
    Route::post('master/transportir-mobil/{id}', [TransportirMobilController::class, 'update']);
    Route::delete('master/transportir-mobil/{id}', [TransportirMobilController::class, 'destroy']);

    Route::apiResource('master/ongkos-angkut', OngkosAngkutController::class);
    Route::apiResource('master/customers', CustomerController::class);

    Route::apiResource('master/banks', MasterBankController::class);
    Route::patch('master/banks/{id}/status', [MasterBankController::class, 'toggleStatus']);

    Route::get('master/keterangan-transaksi', [MasterKeteranganTransaksiController::class, 'index']);
    Route::get('master/dokumen-pendukung', [MasterDokumenPendukungController::class, 'index']);

    Route::get('/units/dropdown-select', [UnitController::class, 'dropdownSelect']);
    Route::apiResource('/units', UnitController::class);

    Route::get(
        '/material-groups/dropdown-select',
        [MasterMaterialGroupController::class, 'dropdownSelect']
    );

    Route::get(
        '/special-document-types/dropdown-select',
        [SpecialDocumentTypeController::class, 'dropdownSelect']
    );

    /*
    |--------------------------------------------------------------------------
    | Menu Navigation / Sidebar
    |--------------------------------------------------------------------------
    | Endpoint ini dipakai semua user login.
    | Jangan diproteksi dengan auth_menu.view.
    |--------------------------------------------------------------------------
    */
    Route::get('/master/menus/navigation', [MasterMenuController::class, 'navigation']);

    /*
    | Section menu.
    |
    | Didaftarkan SEBELUM master/menus/{menu} supaya "menu-sections" tidak
    | tertangkap sebagai parameter {menu} pada grup di bawahnya.
    */
    Route::prefix('master/menu-sections')->group(function () {
        Route::get('/', [MasterMenuSectionController::class, 'index']);
        Route::post('/', [MasterMenuSectionController::class, 'store']);
        Route::put('/{menuSection}', [MasterMenuSectionController::class, 'update']);
        Route::delete('/{menuSection}', [MasterMenuSectionController::class, 'destroy']);
    });

    // Menu Management
    Route::prefix('master/menus')->group(function () {
        Route::get('/', [MasterMenuController::class, 'index']);
        Route::post('/', [MasterMenuController::class, 'store']);
        Route::get('/{menu}', [MasterMenuController::class, 'show']);
        Route::put('/{menu}', [MasterMenuController::class, 'update']);
        Route::patch('/{menu}/toggle-active', [MasterMenuController::class, 'toggleActive']);
        Route::delete('/{menu}', [MasterMenuController::class, 'destroy']);
    });

    // Dashboard Module Management
    Route::prefix('master/dashboard-modules')->group(function () {
        Route::get('/', [MasterDashboardModuleController::class, 'index']);
        Route::post('/', [MasterDashboardModuleController::class, 'store']);
        Route::get('/groups', [MasterDashboardModuleController::class, 'groups']);
        Route::post('/groups', [MasterDashboardModuleController::class, 'storeGroup']);
        Route::put('/groups/{group}', [MasterDashboardModuleController::class, 'updateGroup']);
        Route::patch('/groups/{group}/toggle-active', [MasterDashboardModuleController::class, 'toggleGroupActive']);
        Route::delete('/groups/{group}', [MasterDashboardModuleController::class, 'destroyGroup']);
        Route::get('/permission-options', [MasterDashboardModuleController::class, 'permissionOptions']);
        Route::get('/{dashboardModule}', [MasterDashboardModuleController::class, 'show']);
        Route::put('/{dashboardModule}', [MasterDashboardModuleController::class, 'update']);
        Route::patch('/{dashboardModule}/toggle-active', [MasterDashboardModuleController::class, 'toggleActive']);
        Route::patch('/{dashboardModule}/toggle-available', [MasterDashboardModuleController::class, 'toggleAvailable']);
        Route::delete('/{dashboardModule}', [MasterDashboardModuleController::class, 'destroy']);
    });

    // Activity Log
    Route::prefix('master/activity-log')->group(function () {
        Route::get('/', [MasterActivityLogController::class, 'index']);
        Route::get('/filter-options', [MasterActivityLogController::class, 'filterOptions']);
        Route::get('/{id}', [MasterActivityLogController::class, 'show']);
    });

    Route::prefix('monitoring')
        ->group(function () {
            Route::get(
                '/logs',
                [LogViewerController::class, 'index'],
            );

            /*
            | Pemantauan antrean job. Jalur ketiga pelaporan kesehatan
            | antrean, di samping log dan email peringatan.
            */
            Route::get(
                '/queue-health',
                [QueueHealthController::class, 'index'],
            );

            Route::post(
                '/queue-health/retry',
                [QueueHealthController::class, 'retry'],
            );

            Route::delete(
                '/queue-health/failed',
                [QueueHealthController::class, 'destroy'],
            );
        });

    // ===================== USER ACCESS ASSIGNMENT =====================

    Route::get('/master/users/{userId}/access-assignments', [UserAccessAssignmentController::class, 'index']);
    Route::post('/master/users/{userId}/access-assignments', [UserAccessAssignmentController::class, 'store']);
    Route::put('/master/users/{userId}/access-assignments/{assignmentId}', [UserAccessAssignmentController::class, 'update']);


    // ===================== DATA DASHBOARD =====================
    Route::prefix('dashboard')
        ->name('dashboard.')
        ->group(function () {
            Route::get(
                '/module-groups',
                [DashboardModuleController::class, 'groups'],
            )->name('module-groups');

            Route::get(
                '/modules',
                [DashboardModuleController::class, 'index'],
            )->name('modules');

            Route::get(
                '/approval-notifications',
                [DashboardModuleController::class, 'approvalNotifications'],
            )->name('approval-notifications');

            Route::get(
                '/purchase-order',
                [PurchaseOrderDashboardController::class, 'index'],
            )->name('purchase-order');

            Route::get(
                '/purchase-order/pending-approvals',
                [PurchaseOrderDashboardController::class, 'pendingApprovals'],
            )->name('purchase-order.pending-approvals');

            Route::get(
                '/purchase-request',
                [PurchaseRequestDashboardController::class, 'index'],
            )->name('purchase-request');

            Route::get(
                '/goods-receipt',
                [GoodsReceiptDashboardController::class, 'index'],
            )->name('goods-receipt');

            Route::get(
                '/goods-return',
                [GoodsReturnDashboardController::class, 'index'],
            )->name('goods-return');

            Route::get(
                '/cash-advance',
                [CashAdvanceDashboardController::class, 'index'],
            )->name('cash-advance');

            Route::get(
                '/cash-advance-realization',
                [CashAdvanceRealizationDashboardController::class, 'index'],
            )->name('cash-advance-realization');

            Route::get(
                '/claim',
                [ClaimDashboardController::class, 'index'],
            )->name('claim');

            Route::get(
                '/business-trip',
                [BusinessTripDashboardController::class, 'index'],
            )->name('business-trip');
        });

    // ===================== DATA MASTER =====================
    Route::prefix('master')->group(function () {

        // Module Permission
        Route::get(
            'permission-modules',
            [PermissionModuleController::class, 'index'],
        );

        Route::post(
            'permission-modules',
            [
                PermissionModuleController::class,
                'store',
            ],
        );

        Route::post(
            'permission-modules/{id}/permissions',
            [
                PermissionModuleController::class,
                'storePermission',
            ],
        )->whereNumber('id');

        Route::get(
            'permission-modules/{id}',
            [
                PermissionModuleController::class,
                'show',
            ],
        )->whereNumber('id');

        Route::put(
            'permission-modules/{id}',
            [
                PermissionModuleController::class,
                'update',
            ],
        )->whereNumber('id');

        Route::put(
            'permission-modules/{moduleId}/permissions/{permissionId}',
            [
                PermissionModuleController::class,
                'updatePermission',
            ],
        )
            ->whereNumber('moduleId')
            ->whereNumber('permissionId');

        Route::delete(
            'permission-modules/{moduleId}/permissions/{permissionId}',
            [
                PermissionModuleController::class,
                'destroyPermission',
            ],
        )
            ->whereNumber('moduleId')
            ->whereNumber('permissionId');

        Route::delete(
            'permission-modules/{id}',
            [
                PermissionModuleController::class,
                'destroy',
            ],
        )->whereNumber('id');

        // Permissions
        Route::get('permissions', [PermissionController::class, 'index']);
        Route::get('permissions/{permission}', [PermissionController::class, 'show']);

        Route::get('role-permissions', [RolePermissionController::class, 'index']);
        Route::put('role-permissions/bulk', [RolePermissionController::class, 'bulkUpdate']);

        Route::get(
            'user-permissions',
            [UserPermissionController::class, 'index'],
        );

        Route::put(
            'user-permissions/bulk',
            [UserPermissionController::class, 'bulkUpdate'],
        );

        // Users
        Route::apiResource('users', UserController::class);
        // Role
        Route::apiResource('roles', RoleController::class);

        // Vendor
        Route::get('vendor/dropdown-select', [MasterVendorController::class, 'dropdownSelect']);
        Route::get('vendor/dropdown-pr', [MasterVendorController::class, 'dropdownSelectForPurchaseRequest']);
        Route::get('vendor/dropdown-po', [MasterVendorController::class, 'dropdownSelectForPurchaseOrder']);
        Route::patch('vendor/{id}/status', [MasterVendorController::class, 'updateStatus']);
        Route::patch('vendor/{publicId}/submit', [MasterVendorController::class, 'submit']);
        Route::patch('vendor/{publicId}/approve', [MasterVendorController::class, 'approve']);
        Route::patch('vendor/{publicId}/reject', [MasterVendorController::class, 'reject']);
        Route::apiResource('vendor', MasterVendorController::class)
            ->parameters([
                'vendor' => 'publicId',
            ]);

        // Group Cabang
        Route::apiResource('group-cabang', GroupCabangController::class);

        // Cabang
        Route::get('cabang/dropdown-select', [CabangController::class, 'dropdownSelect']);
        Route::apiResource('cabang', CabangController::class);

        // Department
        Route::get(
            'department/dropdown-select',
            [DepartmentController::class, 'dropdownSelect']
        );

        Route::apiResource(
            'department',
            DepartmentController::class
        );

        // Approval Flow
        /*
        | Harus didaftarkan sebelum '/approval-flows/{publicId}', kalau tidak
        | "document-types" akan tertangkap sebagai publicId.
        */
        Route::get(
            '/approval-flows/document-types',
            [ApprovalFlowController::class, 'documentTypeOptions'],
        );

        Route::post('/approval-flows', [ApprovalFlowController::class, 'store']);
        Route::get('/approval-flows/{publicId}', [ApprovalFlowController::class, 'show']);
        Route::put('/approval-flows/{publicId}', [ApprovalFlowController::class, 'update']);
        Route::get('/approval-flows', [ApprovalFlowController::class, 'index']);
        Route::patch('/approval-flows/{publicId}/toggle-status', [ApprovalFlowController::class, 'toggleStatus']);
        Route::delete('/approval-flows/{publicId}', [ApprovalFlowController::class, 'destroy']);
    });

    Route::prefix('transaction')
        ->name('transaction.')
        ->group(function () {
            /*
            |--------------------------------------------------------------------------
            | PURCHASE REQUEST
            |--------------------------------------------------------------------------
            | Semua URL di dalam group ini otomatis diawali /transaction.
            |--------------------------------------------------------------------------
            */

            Route::post(
                'purchase-request/{publicId}/print-url',
                [PurchaseRequestController::class, 'generatePrintUrl']
            );

            Route::get(
                'purchase-request/dropdown-approved',
                [PurchaseRequestController::class, 'dropdownApproved'],
            );

            /*
            | Harus didaftarkan sebelum route 'purchase-request/{publicId}',
            | kalau tidak "export-excel" akan tertangkap sebagai publicId.
            */
            Route::get(
                'purchase-request/export-excel',
                [PurchaseRequestController::class, 'exportExcel'],
            );

            Route::get(
                'purchase-request/{publicId}/edit',
                [PurchaseRequestController::class, 'edit'],
            );

            Route::get(
                'purchase-request/{publicId}/print',
                [PurchaseRequestController::class, 'print'],
            );

            Route::patch(
                'purchase-request/{publicId}/submit',
                [PurchaseRequestController::class, 'submit'],
            );

            Route::patch(
                'purchase-request/{publicId}/approve',
                [PurchaseRequestController::class, 'approve'],
            );

            Route::patch(
                'purchase-request/{publicId}/reject',
                [PurchaseRequestController::class, 'reject'],
            );

            Route::patch(
                'purchase-request/{publicId}/cancel',
                [PurchaseRequestController::class, 'cancel'],
            );

            /*
            | Kembalikan ke pemohon untuk direvisi.
            |
            | Satu pintu: approver yang sedang memegangnya. Tidak ada
            | pintu Finance di sini -- kedua dokumen ini tidak melalui
            | meja penerimaan berkas.
            */
            Route::patch(
                'purchase-request/{publicId}/return-for-revision',
                [PurchaseRequestController::class, 'returnForRevision'],
            );

            Route::apiResource(
                'purchase-request',
                PurchaseRequestController::class,
            )->parameters([
                'purchase-request' => 'publicId',
            ]);

            /*
            |--------------------------------------------------------------------------
            | PURCHASE ORDER
            |--------------------------------------------------------------------------
            */

            Route::post(
                'purchase-order/{publicId}/print-url',
                [PurchaseOrderController::class, 'generatePrintUrl']
            );

            Route::get(
                'purchase-order/dropdown-receivable',
                [PurchaseOrderController::class, 'dropdownReceivable'],
            );

            /*
            | Harus didaftarkan sebelum route 'purchase-order/{publicId}',
            | kalau tidak "export-excel" akan tertangkap sebagai publicId.
            */
            Route::get(
                'purchase-order/export-excel',
                [PurchaseOrderController::class, 'exportExcel'],
            );

            Route::get(
                'purchase-order/{publicId}/receivable-items',
                [PurchaseOrderController::class, 'receivableItems'],
            );

            Route::get(
                'purchase-order/{publicId}/edit',
                [PurchaseOrderController::class, 'edit'],
            );

            Route::get(
                'purchase-order/{publicId}/print',
                [PurchaseOrderController::class, 'print'],
            );

            Route::patch(
                'purchase-order/{publicId}/submit',
                [PurchaseOrderController::class, 'submit'],
            );

            Route::patch(
                'purchase-order/{publicId}/approve',
                [PurchaseOrderController::class, 'approve'],
            );

            Route::patch(
                'purchase-order/{publicId}/reject',
                [PurchaseOrderController::class, 'reject'],
            );

            Route::patch(
                'purchase-order/{publicId}/cancel',
                [PurchaseOrderController::class, 'cancel'],
            );

            /*
            | Kembalikan ke pemohon untuk direvisi.
            |
            | Satu pintu: approver yang sedang memegangnya. Tidak ada
            | pintu Finance di sini -- kedua dokumen ini tidak melalui
            | meja penerimaan berkas.
            */
            Route::patch(
                'purchase-order/{publicId}/return-for-revision',
                [PurchaseOrderController::class, 'returnForRevision'],
            );

            Route::apiResource(
                'purchase-order',
                PurchaseOrderController::class,
            )->parameters([
                'purchase-order' => 'publicId',
            ]);

            /*
            |--------------------------------------------------------------------------
            | GOODS RECEIVE
            |--------------------------------------------------------------------------
            */

            Route::patch(
                'goods-receive/{publicId}/post',
                [GoodsReceiveController::class, 'post'],
            );

            Route::patch(
                'goods-receive/{publicId}/cancel',
                [GoodsReceiveController::class, 'cancel'],
            );

            Route::get(
                'goods-receive/{publicId}/edit',
                [GoodsReceiveController::class, 'edit'],
            );

            Route::get(
                'goods-receive/{publicId}/return-history',
                [
                    GoodsReceiveController::class,
                    'returnHistory',
                ],
            );

            Route::apiResource(
                'goods-receive',
                GoodsReceiveController::class,
            )->parameters([
                'goods-receive' => 'publicId',
            ]);

            /*
            |--------------------------------------------------------------------------
            | GOODS RETURN
            |--------------------------------------------------------------------------
            */

            Route::get(
                'goods-return/reasons',
                [GoodsReturnController::class, 'reasons'],
            );

            Route::get(
                'goods-return/create-data',
                [GoodsReturnController::class, 'createData'],
            );

            Route::patch(
                'goods-return/{publicId}/post',
                [GoodsReturnController::class, 'post'],
            );

            Route::get(
                'goods-return/replacement-receivable',
                [GoodsReturnController::class, 'replacementReceivable'],
            );

            Route::patch(
                'goods-return/{publicId}/cancel',
                [GoodsReturnController::class, 'cancel'],
            );

            Route::get(
                'goods-return/{publicId}/edit',
                [GoodsReturnController::class, 'edit'],
            );

            Route::apiResource(
                'goods-return',
                GoodsReturnController::class,
            )->parameters([
                'goods-return' => 'publicId',
            ]);
        });

    /*
    |--------------------------------------------------------------------------
    | PENGAJUAN DANA
    |--------------------------------------------------------------------------
    | FPU (Form Pengajuan Uang) dan turunannya. URL memakai bahasa Inggris
    | mengikuti frontend /fund_request.
    |--------------------------------------------------------------------------
    */
    Route::prefix('fund-request')
        ->name('fund-request.')
        ->group(function () {
            /*
            |------------------------------------------------------------------
            | Master batas pengajuan FPU
            |------------------------------------------------------------------
            | preview didaftarkan sebelum apiResource, kalau tidak segmen
            | "preview" akan tertangkap sebagai {id}.
            |------------------------------------------------------------------
            */
            Route::get(
                'fund-request-limits/preview',
                [FundRequestLimitController::class, 'preview'],
            );

            Route::apiResource(
                'fund-request-limits',
                FundRequestLimitController::class,
            )
                ->only(['index', 'store', 'update', 'destroy'])
                ->parameters(['fund-request-limits' => 'id']);

            /*
            |------------------------------------------------------------------
            | Master jadwal pembayaran Finance
            |------------------------------------------------------------------
            | preview didaftarkan sebelum apiResource, kalau tidak segmen
            | "preview" akan tertangkap sebagai {id}.
            |------------------------------------------------------------------
            */
            Route::get(
                'payment-schedules/preview',
                [PaymentScheduleController::class, 'preview'],
            );

            Route::apiResource(
                'payment-schedules',
                PaymentScheduleController::class,
            )
                ->only(['index', 'store', 'update', 'destroy'])
                ->parameters(['payment-schedules' => 'id']);

            /*
            |------------------------------------------------------------------
            | Master keterangan transaksi
            |------------------------------------------------------------------
            | dropdown-select harus didaftarkan sebelum apiResource, kalau tidak
            | "dropdown-select" akan tertangkap sebagai {id}.
            |------------------------------------------------------------------
            */
            Route::get(
                'transaction-categories/dropdown-select',
                [FundRequestTransactionCategoryController::class, 'dropdownSelect'],
            );

            Route::patch(
                'transaction-categories/{id}/toggle-status',
                [FundRequestTransactionCategoryController::class, 'toggleStatus'],
            );

            Route::apiResource(
                'transaction-categories',
                FundRequestTransactionCategoryController::class,
            )
                ->only(['index', 'store', 'update', 'destroy'])
                ->parameters(['transaction-categories' => 'id']);

            /*
            |------------------------------------------------------------------
            | Master kategori biaya perjalanan dinas
            |------------------------------------------------------------------
            | Transportasi, Penginapan, Uang Saku -- pengelompokan rincian FPU
            | dan Realisasi berketerangan perdin.
            |
            | dropdown-select didaftarkan sebelum apiResource, kalau tidak
            | "dropdown-select" akan tertangkap sebagai {id}.
            |------------------------------------------------------------------
            */
            Route::get(
                'business-trip-expense-categories/dropdown-select',
                [BusinessTripExpenseCategoryController::class, 'dropdownSelect'],
            );

            Route::patch(
                'business-trip-expense-categories/{id}/toggle-status',
                [BusinessTripExpenseCategoryController::class, 'toggleStatus'],
            );

            Route::apiResource(
                'business-trip-expense-categories',
                BusinessTripExpenseCategoryController::class,
            )
                ->only(['index', 'store', 'update', 'destroy'])
                ->parameters(['business-trip-expense-categories' => 'id']);

            /*
            | Didaftarkan sebelum apiResource, kalau tidak segmen "export-excel"
            | akan tertangkap sebagai publicId.
            */
            Route::get(
                'cash-advance/export-excel',
                [CashAdvanceController::class, 'exportExcel'],
            );

            Route::post(
                'cash-advance/{publicId}/print-url',
                [CashAdvanceController::class, 'generatePrintUrl'],
            );

            Route::get(
                'cash-advance/{publicId}/edit',
                [CashAdvanceController::class, 'edit'],
            );

            Route::patch(
                'cash-advance/{publicId}/submit',
                [CashAdvanceController::class, 'submit'],
            );

            Route::patch(
                'cash-advance/{publicId}/approve',
                [CashAdvanceController::class, 'approve'],
            );

            Route::patch(
                'cash-advance/{publicId}/reject',
                [CashAdvanceController::class, 'reject'],
            );

            Route::patch(
                'cash-advance/{publicId}/cancel',
                [CashAdvanceController::class, 'cancel'],
            );

            /*
            | Penolakan di meja Finance, bukan di tahap approval.
            |
            | Pintunya terpisah dari 'reject' karena jendelanya berbeda:
            | yang itu hanya saat IN PROGRESS, yang ini justru SETELAH
            | approval tuntas. Satu endpoint untuk keduanya akan menuntut
            | penjaga yang bercabang dua di dalamnya, dan cabang yang salah
            | berarti dokumen bisa ditolak oleh orang yang tidak berwenang.
            */
            Route::patch(
                'cash-advance/{publicId}/finance-reject',
                [CashAdvanceController::class, 'financeReject'],
            );

            /*
            | Kembalikan ke pemohon untuk direvisi.
            |
            | Satu rute untuk dua pintu -- approver yang sedang memegangnya,
            | dan Finance yang berkasnya baru diterima. Statusnya yang
            | memilih pintunya; bagi yang memakainya ini satu tindakan yang
            | sama.
            */
            Route::patch(
                'cash-advance/{publicId}/return-for-revision',
                [CashAdvanceController::class, 'returnForRevision'],
            );

            Route::post(
                'cash-advance/bulk-receive',
                [CashAdvanceController::class, 'bulkReceive'],
            );

            Route::post(
                'cash-advance/bulk-disburse',
                [CashAdvanceController::class, 'bulkDisburse'],
            );

            Route::patch(
                'cash-advance/{publicId}/receive',
                [CashAdvanceController::class, 'receive'],
            );

            /*
            | Jalan mundur dari meja penerimaan: dokumennya kembali ke
            | status disetujui, dan tanggal pembayarannya dibatalkan.
            */
            Route::patch(
                'cash-advance/{publicId}/unreceive',
                [CashAdvanceController::class, 'unreceive'],
            );

            Route::patch(
                'cash-advance/{publicId}/disburse',
                [CashAdvanceController::class, 'disburse'],
            );

            Route::apiResource(
                'cash-advance',
                CashAdvanceController::class,
            )->parameters([
                'cash-advance' => 'publicId',
            ]);

            /*
            |------------------------------------------------------------------
            | REALISASI FPU
            |------------------------------------------------------------------
            | Route statis didaftarkan sebelum apiResource, kalau tidak
            | segmennya akan tertangkap sebagai publicId.
            |------------------------------------------------------------------
            */
            Route::get(
                'cash-advance-realization/export-excel',
                [CashAdvanceRealizationController::class, 'exportExcel'],
            );

            Route::get(
                'cash-advance-realization/realizable',
                [CashAdvanceRealizationController::class, 'realizableCashAdvances'],
            );

            Route::post(
                'cash-advance-realization/{publicId}/print-url',
                [CashAdvanceRealizationController::class, 'generatePrintUrl'],
            );

            Route::get(
                'cash-advance-realization/{publicId}/edit',
                [CashAdvanceRealizationController::class, 'edit'],
            );

            Route::patch(
                'cash-advance-realization/{publicId}/submit',
                [CashAdvanceRealizationController::class, 'submit'],
            );

            Route::patch(
                'cash-advance-realization/{publicId}/approve',
                [CashAdvanceRealizationController::class, 'approve'],
            );

            Route::patch(
                'cash-advance-realization/{publicId}/reject',
                [CashAdvanceRealizationController::class, 'reject'],
            );

            Route::patch(
                'cash-advance-realization/{publicId}/cancel',
                [CashAdvanceRealizationController::class, 'cancel'],
            );

            /* Kembalikan ke pemohon untuk direvisi -- lihat FPU di atas. */
            Route::patch(
                'cash-advance-realization/{publicId}/return-for-revision',
                [CashAdvanceRealizationController::class, 'returnForRevision'],
            );

            /*
            | Pintu yang sama dari MEJA FINANCE, bukan dari tahap approval.
            |
            | Rute sendiri, bukan parameter pada rute di atas: keduanya hidup
            | di jendela status yang berbeda, dijaga izin yang berbeda, dan
            | yang satu mempertahankan rantai approval sementara yang lain
            | membongkarnya. Satu rute dengan sakelar akan membuat izin yang
            | lebih longgar membuka pintu yang lebih berat.
            */
            Route::patch(
                'cash-advance-realization/{publicId}/finance-return',
                [CashAdvanceRealizationController::class, 'financeReturn'],
            );

            /*
            | Penerimaan mendahului penyelesaian selisih: berkasnya dinyatakan
            | sudah di tangan, baru setelah itu uangnya berpindah.
            */
            Route::post(
                'cash-advance-realization/bulk-receive',
                [CashAdvanceRealizationController::class, 'bulkReceive'],
            );

            Route::patch(
                'cash-advance-realization/{publicId}/receive',
                [CashAdvanceRealizationController::class, 'receive'],
            );

            /*
            | Jalan mundur dari meja penerimaan: dokumennya kembali ke
            | status disetujui, dan tanggal pembayarannya dibatalkan.
            */
            Route::patch(
                'cash-advance-realization/{publicId}/unreceive',
                [CashAdvanceRealizationController::class, 'unreceive'],
            );

            /*
            | Dua peristiwa berbeda, bukan satu aksi generik: sisa dikembalikan
            | pemohon, atau kekurangan dibayarkan Finance.
            */
            Route::post(
                'cash-advance-realization/bulk-reimburse-difference',
                [CashAdvanceRealizationController::class, 'bulkReimburseDifference'],
            );

            /*
            | Pengembalian sisa dana = DUA peristiwa di dua meja.
            |
            | Pemohon menyatakan sudah mengembalikan beserta bukti transfernya,
            | lalu Finance mengonfirmasi uangnya benar-benar masuk. Dokumennya
            | baru tertutup pada langkah kedua -- pengakuan pihak yang
            | berkepentingan tidak menutup apa pun.
            */
            Route::patch(
                'cash-advance-realization/{publicId}/return-difference',
                [CashAdvanceRealizationController::class, 'returnDifference'],
            );

            /*
            | Pintu keluar bila uangnya ternyata tidak pernah masuk. Tanpa ini
            | Finance hanya punya dua pilihan: mengakui yang tidak diterimanya,
            | atau membiarkan dokumennya menggantung selamanya.
            */
            Route::patch(
                'cash-advance-realization/{publicId}/reject-return-declaration',
                [CashAdvanceRealizationController::class, 'rejectReturnDeclaration'],
            );

            /*
            | Cabang ketiga: realisasi yang nilainya PAS. Tidak ada uang yang
            | berpindah, jadi yang tersisa hanya memeriksa angkanya lalu
            | menutupnya -- dan sesudah itu tidak bisa ditarik lagi.
            */
            /*
            | SATU tombol Approve untuk ketiga cabang.
            |
            | Menggantikan verify, confirm-return-difference, dan
            | finalize-no-difference. Bagi yang mengerjakannya ketiganya satu
            | pekerjaan yang sama -- memeriksa lalu menyatakan beres -- dan
            | yang berbeda hanya apa yang terjadi sesudahnya. Izinnya tetap
            | terpisah menurut cabang; lihat financeApprove().
            */
            /*
            | Meneruskan ke meja pembayar. Langkah SESUDAH disetujui, hanya
            | pada cabang kekurangan.
            */
            Route::patch(
                'cash-advance-realization/{publicId}/verify',
                [CashAdvanceRealizationController::class, 'verify'],
            );

            Route::patch(
                'cash-advance-realization/{publicId}/finance-approve',
                [CashAdvanceRealizationController::class, 'financeApprove'],
            );

            Route::patch(
                'cash-advance-realization/{publicId}/reimburse-difference',
                [CashAdvanceRealizationController::class, 'reimburseDifference'],
            );

            Route::apiResource(
                'cash-advance-realization',
                CashAdvanceRealizationController::class,
            )->parameters([
                'cash-advance-realization' => 'publicId',
            ]);

            /*
            |------------------------------------------------------------------
            | CLAIM
            |------------------------------------------------------------------
            | Route pembayaran oleh Finance, pembatalan, export, dan cetak
            | menyusul bersama tahapnya.
            |
            | Route statis didaftarkan sebelum apiResource, kalau tidak
            | segmennya akan tertangkap sebagai publicId.
            |------------------------------------------------------------------
            */
            Route::get(
                'claim/export-excel',
                [ClaimController::class, 'exportExcel'],
            );

            Route::post(
                'claim/{publicId}/print-url',
                [ClaimController::class, 'generatePrintUrl'],
            );

            Route::get(
                'claim/{publicId}/edit',
                [ClaimController::class, 'edit'],
            );

            Route::patch(
                'claim/{publicId}/submit',
                [ClaimController::class, 'submit'],
            );

            Route::patch(
                'claim/{publicId}/approve',
                [ClaimController::class, 'approve'],
            );

            Route::patch(
                'claim/{publicId}/reject',
                [ClaimController::class, 'reject'],
            );

            Route::patch(
                'claim/{publicId}/cancel',
                [ClaimController::class, 'cancel'],
            );

            /*
            | Penolakan di meja Finance, bukan di tahap approval.
            |
            | Pintunya terpisah dari 'reject' karena jendelanya berbeda:
            | yang itu hanya saat IN PROGRESS, yang ini justru SETELAH
            | approval tuntas. Satu endpoint untuk keduanya akan menuntut
            | penjaga yang bercabang dua di dalamnya, dan cabang yang salah
            | berarti dokumen bisa ditolak oleh orang yang tidak berwenang.
            */
            Route::patch(
                'claim/{publicId}/finance-reject',
                [ClaimController::class, 'financeReject'],
            );

            /* Kembalikan ke pemohon untuk direvisi -- lihat FPU di atas. */
            Route::patch(
                'claim/{publicId}/return-for-revision',
                [ClaimController::class, 'returnForRevision'],
            );

            /*
            | Penerimaan mendahului pembayaran: berkasnya dinyatakan sudah di
            | tangan, baru setelah itu Finance membayarkan.
            */
            Route::post(
                'claim/bulk-receive',
                [ClaimController::class, 'bulkReceive'],
            );

            Route::patch(
                'claim/{publicId}/receive',
                [ClaimController::class, 'receive'],
            );

            /*
            | Jalan mundur dari meja penerimaan: dokumennya kembali ke
            | status disetujui, dan tanggal pembayarannya dibatalkan.
            */
            Route::patch(
                'claim/{publicId}/unreceive',
                [ClaimController::class, 'unreceive'],
            );

            Route::post(
                'claim/bulk-pay',
                [ClaimController::class, 'bulkPay'],
            );

            Route::patch(
                'claim/{publicId}/pay',
                [ClaimController::class, 'pay'],
            );

            Route::apiResource(
                'claim',
                ClaimController::class,
            )->parameters([
                'claim' => 'publicId',
            ]);

            /*
            |------------------------------------------------------------------
            | PETTY CASH
            |------------------------------------------------------------------
            | Pembayaran beberapa claim kecil sekaligus dari kas kecil cabang.
            |
            | Route statis didaftarkan SEBELUM apiResource, kalau tidak
            | segmennya akan tertangkap sebagai publicId -- dan karena
            | web.php:16 punya catch-all SPA, jawaban yang muncul bukan 404
            | melainkan 405 "Supported methods: GET", yang menyesatkan siapa
            | pun yang mencari sebabnya.
            |------------------------------------------------------------------
            */
            Route::get(
                'petty-cash/eligible-claims',
                [PettyCashController::class, 'eligibleClaims'],
            );

            /*
            | Panel dashboard pemegang kas kecil: saldonya dan peringatannya.
            | Butuh petty_cash.view_balance -- pemohon tidak melihat panel ini.
            */
            Route::get(
                'petty-cash/my-ceilings',
                [PettyCashController::class, 'myCeilings'],
            );

            /*
            | Riwayat mutasi kas kecil, untuk yang memegangnya.
            |
            | Didaftarkan sebelum apiResource petty-cash, kalau tidak segmen
            | "my-ceilings" tertangkap sebagai publicId dokumen.
            */
            Route::get(
                'petty-cash/my-ceilings/{publicId}/ledger',
                [PettyCashController::class, 'ceilingLedger'],
            );

            /*
            | Export buku mutasi dari panel saldo. Berkasnya sama dengan yang
            | diterbitkan layar Master Plafon; pintunya yang berbeda -- lihat
            | keterangan di PettyCashController::exportCeilingLedger().
            */
            Route::get(
                'petty-cash/my-ceilings/{publicId}/ledger-export',
                [PettyCashController::class, 'exportCeilingLedger'],
            );

            /*
            | Export Excel. Didaftarkan di antara rute statis yang lain,
            | SEBELUM apiResource di bawah: tanpa itu 'export-excel'
            | tertangkap sebagai {publicId} dokumen.
            */
            Route::get(
                'petty-cash/export-excel',
                [PettyCashController::class, 'exportExcel'],
            );

            /*
            | Pilihan cabang pada formulir, TANPA saldo. Dipakai pemohon.
            | Sengaja tidak menumpang my-ceilings: lihat myBranches().
            */
            Route::get(
                'petty-cash/my-branches',
                [PettyCashController::class, 'myBranches'],
            );

            /*
            | Cetakan PDF: layar meminta URL bertanda tangan, lalu membukanya
            | di tab baru. Didaftarkan sebelum apiResource, kalau tidak
            | segmennya tertangkap sebagai publicId.
            */
            Route::post(
                'petty-cash/{publicId}/print-url',
                [PettyCashController::class, 'generatePrintUrl'],
            );

            Route::patch(
                'petty-cash/{publicId}/submit',
                [PettyCashController::class, 'submit'],
            );

            Route::patch(
                'petty-cash/{publicId}/approve',
                [PettyCashController::class, 'approve'],
            );

            Route::patch(
                'petty-cash/{publicId}/reject',
                [PettyCashController::class, 'reject'],
            );

            /*
            | Pilihan ketiga di meja approver, di samping setujui dan tolak.
            |
            | TANPA permission tersendiri: yang menentukan siapa berdiri di
            | meja itu adalah rantai approval, bukan matriks izin. Lihat
            | PettyCashController::returnForRevision().
            */
            Route::patch(
                'petty-cash/{publicId}/return-for-revision',
                [PettyCashController::class, 'returnForRevision'],
            );

            /*
            | Penerimaan uang oleh pemohonnya: di sini saldo kas kecil
            | terpotong dan claim-claimnya menjadi PAID. Tanpa permission --
            | gerbangnya kepemilikan dokumen.
            */
            Route::patch(
                'petty-cash/{publicId}/receive',
                [PettyCashController::class, 'receive'],
            );

            Route::patch(
                'petty-cash/{publicId}/cancel',
                [PettyCashController::class, 'cancel'],
            );

            Route::apiResource(
                'petty-cash',
                PettyCashController::class,
            )->parameters([
                'petty-cash' => 'publicId',
            ]);

            /*
            |------------------------------------------------------------------
            | TOP UP PETTY CASH
            |------------------------------------------------------------------
            | Tidak ada route pencairan: begitu disetujui penuh, saldo langsung
            | bertambah -- yang menyetujui terakhir adalah Finance yang juga
            | mengirim uangnya.
            |------------------------------------------------------------------
            */
            Route::get(
                'petty-cash-topup/ceiling-state',
                [PettyCashTopupController::class, 'ceilingState'],
            );

            /*
            | Petty cash yang uangnya sudah keluar dalam sebuah rentang
            | tanggal -- dasar perhitungan nominal top up.
            |
            | Didaftarkan SEBELUM apiResource di bawah: 'eligible-petty-cash'
            | akan ikut tercocoki sebagai {publicId} kalau urutannya terbalik.
            */
            Route::get(
                'petty-cash-topup/eligible-petty-cash',
                [PettyCashTopupController::class, 'eligiblePettyCash'],
            );

            /*
            | Export Excel. Sama seperti petty-cash: wajib berdiri sebelum
            | apiResource di bawah, kalau tidak 'export-excel' tertangkap
            | sebagai {publicId}.
            */
            Route::get(
                'petty-cash-topup/export-excel',
                [PettyCashTopupController::class, 'exportExcel'],
            );

            Route::patch(
                'petty-cash-topup/{publicId}/submit',
                [PettyCashTopupController::class, 'submit'],
            );

            Route::patch(
                'petty-cash-topup/{publicId}/approve',
                [PettyCashTopupController::class, 'approve'],
            );

            Route::patch(
                'petty-cash-topup/{publicId}/reject',
                [PettyCashTopupController::class, 'reject'],
            );

            Route::patch(
                'petty-cash-topup/{publicId}/cancel',
                [PettyCashTopupController::class, 'cancel'],
            );

            /*
            | Pilihan ketiga di meja approver, di samping setujui dan tolak.
            |
            | TANPA permission tersendiri: yang menentukan siapa berdiri di
            | meja itu adalah rantai approval, bukan matriks izin. Lihat
            | PettyCashTopupController::returnForRevision().
            */
            Route::patch(
                'petty-cash-topup/{publicId}/return-for-revision',
                [PettyCashTopupController::class, 'returnForRevision'],
            );

            Route::apiResource(
                'petty-cash-topup',
                PettyCashTopupController::class,
            )->parameters([
                'petty-cash-topup' => 'publicId',
            ]);

            /*
            |------------------------------------------------------------------
            | Master plafon petty cash
            |------------------------------------------------------------------
            | Ditempatkan di sini, bukan di grup master, supaya seluruh yang
            | berhubungan dengan kas kecil terbaca berdekatan -- sama seperti
            | master batas pengajuan FPU yang juga tinggal di grup ini.
            |------------------------------------------------------------------
            */
            Route::get(
                'petty-cash-ceilings/{publicId}/ledger',
                [PettyCashCeilingController::class, 'ledger'],
            );

            /*
            | Export buku mutasi satu plafon. Didaftarkan sebelum apiResource
            | di bawah, kalau tidak 'ledger-export' tertangkap sebagai bagian
            | dari rute sumber dayanya.
            */
            Route::get(
                'petty-cash-ceilings/{publicId}/ledger-export',
                [PettyCashCeilingController::class, 'exportLedger'],
            );

            Route::patch(
                'petty-cash-ceilings/{publicId}/adjust',
                [PettyCashCeilingController::class, 'adjust'],
            );

            Route::apiResource(
                'petty-cash-ceilings',
                PettyCashCeilingController::class,
            )->only(['index', 'store', 'update', 'destroy'])
                ->parameters(['petty-cash-ceilings' => 'publicId']);
        });

    /*
    |--------------------------------------------------------------------------
    | CASH & BANK
    |--------------------------------------------------------------------------
    | Pencairan dan penerimaan uang perusahaan. Berdiri sebagai modul sendiri,
    | terpisah dari Pengajuan Dana: yang di sana adalah permintaan uang, yang
    | di sini adalah pengeluarannya.
    |
    | Isinya sekarang baru Other Payment -- voucher pencairan lewat bank atas dokumen
    | yang sudah disetujui dan berkasnya sudah diterima, untuk sekarang FPU
    | dan Claim.
    |
    | Tahap ini BARU BAGIAN YANG MEMBACA. Menyimpan, mengajukan, dan approval
    | flow menyusul, jadi belum ada apiResource di sini.
    |--------------------------------------------------------------------------
    */
    Route::prefix('cash-bank')
        ->name('cash-bank.')
        ->group(function () {
            /*
            | Seluruhnya route statis, jadi tidak ada {publicId} yang bisa
            | menelan segmen seperti 'options' -- jebakan yang disebut pada
            | blok Petty Cash di grup Pengajuan Dana.
            */
            Route::get(
                'other-payment/options',
                [OtherPaymentController::class, 'options'],
            );

            Route::get(
                'other-payment/available-documents',
                [OtherPaymentController::class, 'availableDocuments'],
            );

            Route::get(
                'other-payment/document-detail',
                [OtherPaymentController::class, 'documentDetail'],
            );

            /*
            | Export Excel. Ikut di antara route statis dengan alasan yang
            | sama: di bawah 'other-payment/{publicId}' yang bersegmen bebas,
            | segmen 'export-excel' akan tertangkap sebagai publicId dan
            | permintaannya berakhir di show() dengan galat dekripsi.
            */
            Route::get(
                'other-payment/export-excel',
                [OtherPaymentController::class, 'exportExcel'],
            );

            Route::get(
                'other-payment',
                [OtherPaymentController::class, 'index'],
            );

            /*
            | Menyimpan. Selalu lahir sebagai DRAFT -- mengajukan, membatalkan,
            | dan approval flow-nya menyusul sebagai pintu tersendiri.
            */
            Route::post(
                'other-payment',
                [OtherPaymentController::class, 'store'],
            );

            Route::put(
                'other-payment/{publicId}',
                [OtherPaymentController::class, 'update'],
            )->where('publicId', '.*');

            /*
            | Menghapus. Hanya draft, dan dokumennya ikut dihapus di Accurate
            | lebih dulu -- lihat keterangan panjang pada OtherPaymentController::destroy.
            */
            Route::delete(
                'other-payment/{publicId}',
                [OtherPaymentController::class, 'destroy'],
            )->where('publicId', '.*');

            /*
            | Mengajukan dan memutuskan.
            |
            | Ketiganya didaftarkan SEBELUM 'other-payment/{publicId}' yang bersegmen
            | bebas, dan itu bukan kerapian belaka: publicId berupa hasil
            | enkripsi yang bisa memuat '/', sehingga pola bebas di bawah akan
            | menelan 'submit', 'approve', dan 'reject' sebagai bagian dari id
            | bila urutannya dibalik.
            |
            | Memakai POST, bukan PATCH: ketiganya bukan penyuntingan sebagian
            | atas dokumennya, melainkan tindakan yang melahirkan baris
            | approval dan memindahkan statusnya.
            */
            Route::post(
                'other-payment/{publicId}/submit',
                [OtherPaymentController::class, 'submit'],
            )->where('publicId', '.*');

            Route::post(
                'other-payment/{publicId}/approve',
                [OtherPaymentController::class, 'approve'],
            )->where('publicId', '.*');

            Route::post(
                'other-payment/{publicId}/reject',
                [OtherPaymentController::class, 'reject'],
            )->where('publicId', '.*');

            /*
            | Kembalikan ke pemohon untuk direvisi.
            |
            | Pintu KETIGA di meja yang sama dengan Setujui dan Tolak, bukan
            | pintu Finance seperti pada FPU dan Claim. Other Payment tidak punya meja
            | penerimaan berkas: begitu disetujui penuh ia langsung menjadi
            | dasar pencairan, jadi satu-satunya yang pernah berhak menyuruh
            | memperbaikinya adalah approver yang sedang memegangnya.
            |
            | POST, bukan PATCH, supaya seragam dengan submit/approve/reject
            | di atasnya -- di modul ini ketiganya POST. Dan didaftarkan
            | sebelum 'other-payment/{publicId}' yang bersegmen bebas, dengan alasan
            | yang sama seperti ketiganya.
            */
            Route::post(
                'other-payment/{publicId}/return-for-revision',
                [OtherPaymentController::class, 'returnForRevision'],
            )->where('publicId', '.*');

            /*
            | Membatalkan voucher yang sudah disetujui penuh.
            |
            | POST, mengikuti empat rute di atasnya -- di modul ini seluruh
            | aksi memang POST, berbeda dari Jurnal Umum yang PATCH. Yang
            | seragam di sini bukan antar-modul, melainkan di dalam modulnya
            | sendiri: layarnya memanggil kelimanya dengan cara yang sama.
            */
            Route::post(
                'other-payment/{publicId}/cancel',
                [OtherPaymentController::class, 'cancel'],
            )->where('publicId', '.*');

            /*
            | Pembuat tautan cetak. Yang mengembalikan PDF-nya bukan ini,
            | melainkan rute bertanda tangan di luar group auth -- lihat di
            | bawah berkas ini. Yang di sini hanya menandatangani tautannya,
            | jadi ia tetap butuh token seperti pintu lainnya.
            */
            Route::post(
                'other-payment/{publicId}/print-url',
                [OtherPaymentController::class, 'generatePrintUrl'],
            )->where('publicId', '.*');

            /*
            | Didaftarkan PALING AKHIR. Ia satu-satunya yang punya segmen
            | bebas, jadi bila ditaruh lebih dulu ia akan menelan 'options',
            | 'available-documents', dan 'document-detail' sebagai publicId --
            | jebakan yang sama seperti pada blok Petty Cash.
            |
            | publicId berupa hasil enkripsi yang bisa memuat '/', jadi
            | pemanggilnya membungkusnya dengan encodeURIComponent, seperti
            | modul pengajuan dana.
            */
            Route::get(
                'other-payment/{publicId}',
                [OtherPaymentController::class, 'show'],
            )->where('publicId', '.*');
        });

    /*
    |--------------------------------------------------------------------------
    | GENERAL LEDGER
    |--------------------------------------------------------------------------
    | Buku besar. Isinya sekarang baru Journal Voucher (Jurnal Umum) -- jurnal
    | atas dokumen yang sudah disetujui, dan untuk sekarang jenisnya baru satu:
    | Top Up Petty Cash.
    |
    | Tahap ini mencakup membaca, menyimpan, mengubah, dan menghapus. Alur
    | approval BELUM ada, jadi belum ada submit/approve/reject di sini --
    | penambahannya kelak mengikuti urutan pendaftaran yang sama dengan Other
    | Payment di atas.
    |--------------------------------------------------------------------------
    */
    Route::prefix('general-ledger')
        ->name('general-ledger.')
        ->group(function () {
            /*
            | Rute statis didaftarkan LEBIH DULU, dengan alasan yang sama
            | seperti pada blok Other Payment: publicId di bawah bersegmen
            | bebas (.*) karena hasil enkripsinya bisa memuat garis miring,
            | dan ditaruh di atas ia akan menelan 'options',
            | 'available-documents', dan 'document-detail' sebagai id.
            */
            Route::get(
                'journal-voucher/options',
                [JournalVoucherController::class, 'options'],
            );

            Route::get(
                'journal-voucher/available-documents',
                [JournalVoucherController::class, 'availableDocuments'],
            );

            Route::get(
                'journal-voucher/document-detail',
                [JournalVoucherController::class, 'documentDetail'],
            );

            /*
            | Export Excel. Ikut di antara route statis dengan alasan yang
            | sama: di bawah 'journal-voucher/{publicId}' yang bersegmen bebas,
            | segmen 'export-excel' akan tertangkap sebagai publicId dan
            | permintaannya berakhir di show() dengan galat dekripsi.
            */
            Route::get(
                'journal-voucher/export-excel',
                [JournalVoucherController::class, 'exportExcel'],
            );

            Route::get(
                'journal-voucher',
                [JournalVoucherController::class, 'index'],
            );

            /* Selalu lahir sebagai DRAFT. */
            Route::post(
                'journal-voucher',
                [JournalVoucherController::class, 'store'],
            );

            Route::put(
                'journal-voucher/{publicId}',
                [JournalVoucherController::class, 'update'],
            )->where('publicId', '.*');

            Route::delete(
                'journal-voucher/{publicId}',
                [JournalVoucherController::class, 'destroy'],
            )->where('publicId', '.*');

            /*
            | Keputusan. Bersegmen tetap di belakang publicId, jadi aman
            | didaftarkan sebelum rute show yang menelan apa saja.
            |
            | PATCH, bukan POST: ketiganya mengubah sebagian keadaan dokumen
            | yang sudah ada, bukan menciptakan sumber daya baru.
            */
            Route::patch(
                'journal-voucher/{publicId}/submit',
                [JournalVoucherController::class, 'submit'],
            )->where('publicId', '.*');

            Route::patch(
                'journal-voucher/{publicId}/approve',
                [JournalVoucherController::class, 'approve'],
            )->where('publicId', '.*');

            Route::patch(
                'journal-voucher/{publicId}/reject',
                [JournalVoucherController::class, 'reject'],
            )->where('publicId', '.*');

            Route::patch(
                'journal-voucher/{publicId}/return-for-revision',
                [JournalVoucherController::class, 'returnForRevision'],
            )->where('publicId', '.*');

            Route::patch(
                'journal-voucher/{publicId}/cancel',
                [JournalVoucherController::class, 'cancel'],
            )->where('publicId', '.*');

            /*
            | Tautan cetak bertanda tangan. Yang membuka PDF-nya tab baru,
            | dan tab tidak bisa membawa header Authorization -- karena itu
            | layar meminta tautannya lebih dulu lewat rute bertoken ini,
            | lalu membuka tautan yang dijawabnya.
            */
            Route::post(
                'journal-voucher/{publicId}/print-url',
                [JournalVoucherController::class, 'generatePrintUrl'],
            )->where('publicId', '.*');

            /* Didaftarkan PALING AKHIR -- lihat keterangan di atas. */
            Route::get(
                'journal-voucher/{publicId}',
                [JournalVoucherController::class, 'show'],
            )->where('publicId', '.*');
        });

    /*
    |--------------------------------------------------------------------------
    | PERJALANAN DINAS
    |--------------------------------------------------------------------------
    | Perdin berdiri sendiri, terpisah dari pengajuan dana. Yang menautkannya
    | ke FPU nanti adalah keterangan transaksi, bukan rute ini.
    |--------------------------------------------------------------------------
    */
    Route::prefix('business-trip')
        ->name('business-trip.')
        ->group(function () {
            /*
            | Rute statis didaftarkan sebelum apiResource, kalau tidak segmen
            | "options" akan tertangkap sebagai publicId.
            */
            Route::get(
                'perdin/export-excel',
                [BusinessTripController::class, 'exportExcel'],
            );

            Route::get(
                'perdin/options',
                [BusinessTripController::class, 'options'],
            );

            /*
            | Dipanggil layar FPU: perdin milik pemohon yang sudah disetujui
            | dan belum dipegang FPU lain yang masih hidup.
            */
            Route::get(
                'perdin/eligible',
                [BusinessTripController::class, 'eligible'],
            );

            /*
            | Alur dokumennya. Semua memakai publicId, dan semua didaftarkan
            | sebelum apiResource supaya segmennya tidak tertangkap sebagai id.
            */
            Route::patch(
                'perdin/{publicId}/submit',
                [BusinessTripController::class, 'submit'],
            );

            Route::patch(
                'perdin/{publicId}/approve',
                [BusinessTripController::class, 'approve'],
            );

            Route::patch(
                'perdin/{publicId}/reject',
                [BusinessTripController::class, 'reject'],
            );

            Route::patch(
                'perdin/{publicId}/cancel',
                [BusinessTripController::class, 'cancel'],
            );

            /*
            | Kembalikan ke pemohon untuk direvisi.
            |
            | Satu pintu saja -- approver yang sedang memegangnya. Perdin
            | tidak punya meja Finance; lihat keterangan di controllernya.
            */
            Route::patch(
                'perdin/{publicId}/return-for-revision',
                [BusinessTripController::class, 'returnForRevision'],
            );

            /*
            | Pemesanan hotel, tiket, dan transport.
            |
            | Hanya melihat, mencatat, dan membatalkan. Tidak ada PUT dan
            | tidak ada DELETE, dan ketiadaannya disengaja -- sebuah
            | pemesanan yang sudah dikabarkan ke yang berangkat tidak boleh
            | berubah diam-diam. Lihat BusinessTripArrangementController.
            */
            Route::get(
                'perdin/{publicId}/arrangements',
                [BusinessTripArrangementController::class, 'index'],
            );

            Route::post(
                'perdin/{publicId}/arrangements',
                [BusinessTripArrangementController::class, 'store'],
            );

            Route::patch(
                'perdin/{publicId}/arrangements/{arrangementId}/cancel',
                [BusinessTripArrangementController::class, 'cancel'],
            );

            /*
            | Tautan cetak berumur pendek. PDF-nya sendiri dilayani di luar
            | grup ini, lewat tautan bertanda tangan -- lihat di bawah.
            */
            Route::get(
                'perdin/{publicId}/print-url',
                [BusinessTripController::class, 'generatePrintUrl'],
            );

            Route::apiResource(
                'perdin',
                BusinessTripController::class,
            )
                ->only(['index', 'store', 'show', 'update', 'destroy'])
                ->parameters([
                    'perdin' => 'publicId',
                ]);
        });

    //API ACCURATE
    Route::get('accurate/products', [AccurateController::class, 'products']);
    Route::get('accurate/accounts', [AccurateController::class, 'accounts']);
    Route::get('accurate/detail-po', [AccurateController::class, 'getDetailPO']);

    // ===================== PURCHASE ORDER INVENTORY =========================
    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::get('purchase-order/export', [PurchaseOrderInventoryController::class, 'export']);
        Route::apiResource('purchase-order', PurchaseOrderInventoryController::class);
        Route::post('purchase-order/{id}/approve-cfo', [PurchaseOrderInventoryController::class, 'approveCFO']);
        Route::post('purchase-order/{id}/approve-ceo', [PurchaseOrderInventoryController::class, 'approveCEO']);
        Route::get('purchase-order/print/{id}', [PurchaseOrderInventoryController::class, 'print']);
        Route::get('purchase-order/print-gain-loss/{id}', [PurchaseOrderInventoryController::class, 'printGainLoss']);
        Route::get('purchase-order/{id}/history', [PurchaseOrderInventoryController::class, 'history']);
        Route::post('purchase-order/{id}/cancel', [PurchaseOrderInventoryController::class, 'cancel']);
        Route::post('purchase-order/{id}/close', [PurchaseOrderInventoryController::class, 'close']);
        Route::post('purchase-order/{id}/changePrice', [PurchaseOrderInventoryController::class, 'changePrice']);

        //Goods Receipt
        Route::apiResource('goods-receipt', GoodsReceiptInventoryController::class);
        Route::get('goods-receipt/history/{id}', [GoodsReceiptInventoryController::class, 'grHistory']);

        //Gain Loss
        Route::apiResource('gain-loss', GainLossInventoryController::class);
        Route::post('gain-loss/approval', [GainLossInventoryController::class, 'approval']);

        //Shipping Instruction
        Route::apiResource('shipping-instruction', ShippingInstructionController::class);
        Route::get('shipping-instruction/by-po/{id}', [ShippingInstructionController::class, 'byPo']);
        Route::post('shipping-instruction/{id}/cancel', [ShippingInstructionController::class, 'cancel']);
        Route::post('shipping-instruction/{id}/approve', [ShippingInstructionController::class, 'approve']);
        Route::get('shipping-instruction/print/{id}', [ShippingInstructionController::class, 'print']);
    });
});
Route::get(
    '/transaction/purchase-request/{publicId}/print-signed',
    [PurchaseRequestController::class, 'printSigned']
)->name('transaction.purchase-request.print-signed')->middleware('signed:relative');

Route::get(
    '/transaction/purchase-order/{publicId}/print-signed',
    [PurchaseOrderController::class, 'printSigned']
)->name('transaction.purchase-order.print-signed')->middleware('signed:relative');

/*
|--------------------------------------------------------------------------
| Cetakan Pengajuan Dana
|--------------------------------------------------------------------------
| Di luar group auth, sama seperti cetakan PR dan PO: yang menjaga bukan
| token, melainkan tanda tangan URL yang hanya berlaku sepuluh menit.
|--------------------------------------------------------------------------
*/
Route::get(
    '/fund-request/cash-advance/{publicId}/print-signed',
    [CashAdvanceController::class, 'printSigned']
)->name('fund-request.cash-advance.print-signed')->middleware('signed:relative');

Route::get(
    '/fund-request/cash-advance-realization/{publicId}/print-signed',
    [CashAdvanceRealizationController::class, 'printSigned']
)->name('fund-request.cash-advance-realization.print-signed')->middleware('signed:relative');

Route::get(
    '/fund-request/claim/{publicId}/print-signed',
    [ClaimController::class, 'printSigned']
)->name('fund-request.claim.print-signed')->middleware('signed:relative');

Route::get(
    '/fund-request/petty-cash/{publicId}/print-signed',
    [PettyCashController::class, 'printSigned']
)->name('fund-request.petty-cash.print-signed')->middleware('signed:relative');

Route::get(
    '/business-trip/perdin/{publicId}/print-signed',
    [BusinessTripController::class, 'printSigned']
)->name('business-trip.perdin.print-signed')->middleware('signed:relative');
