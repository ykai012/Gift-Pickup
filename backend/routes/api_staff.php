<?php

declare(strict_types=1);

use App\Http\Controllers\Staff\AuthController;
use App\Http\Controllers\Staff\InventoryController;
use App\Http\Controllers\Staff\IntegrationConfigController;
use App\Http\Controllers\Staff\ProductController;
use App\Http\Controllers\Staff\PrinterDeviceController;
use App\Http\Controllers\Staff\ReportController;
use App\Http\Controllers\Staff\RedemptionController;
use App\Http\Controllers\Staff\SaleController;
use App\Http\Controllers\Staff\BrowserPrintController;
use App\Http\Controllers\Staff\StaffController;
use App\Http\Controllers\Staff\StoreController;
use App\Http\Middleware\RequireStaffRole;
use App\Http\Middleware\RequireStaffPermission as Permission;
use App\Http\Middleware\AuthenticateLocalPrintBridge;
use App\Http\Controllers\Staff\PermissionController;
use App\Http\Controllers\Staff\ExportController;
use Illuminate\Support\Facades\Route;

Route::prefix('staff/v1')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', RequireStaffRole::class . ':admin,operations,store_manager,clerk', 'throttle:120,1'])->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/stores', [StoreController::class, 'index'])->middleware(Permission::class . ':stores.view');
        Route::post('/stores', [StoreController::class, 'store'])->middleware(Permission::class . ':stores.manage');
        Route::patch('/stores/{storeId}', [StoreController::class, 'update'])->middleware(Permission::class . ':stores.manage');
        Route::get('/staff', [StaffController::class, 'index'])->middleware(RequireStaffRole::class . ':admin');
        Route::post('/staff', [StaffController::class, 'store'])->middleware(RequireStaffRole::class . ':admin');
        Route::patch('/staff/{staffId}', [StaffController::class, 'update'])->middleware(RequireStaffRole::class . ':admin');
        Route::get('/permissions', [PermissionController::class, 'index'])->middleware(Permission::class . ':permissions.manage');
        Route::put('/permissions/roles/{role}', [PermissionController::class, 'updateRole'])->middleware(Permission::class . ':permissions.manage');
        Route::put('/staff/{staffId}/permissions', [PermissionController::class, 'updateStaff'])->middleware(Permission::class . ':permissions.manage');
        Route::get('/printer-devices', [PrinterDeviceController::class, 'index'])->middleware(RequireStaffRole::class . ':admin');
        Route::post('/printer-devices', [PrinterDeviceController::class, 'store'])->middleware(RequireStaffRole::class . ':admin');
        Route::patch('/printer-devices/{deviceId}', [PrinterDeviceController::class, 'update'])->middleware(RequireStaffRole::class . ':admin');
        Route::post('/printer-devices/{deviceId}/rotate-secret', [PrinterDeviceController::class, 'rotate'])->middleware(RequireStaffRole::class . ':admin');
        Route::post('/print-batches/{batchNo}/resolve-unknown', [PrinterDeviceController::class, 'resolveBatch'])
            ->middleware(Permission::class . ':printing.resolve');
        Route::get('/integrations', [IntegrationConfigController::class, 'index'])->middleware(RequireStaffRole::class . ':admin');
        Route::put('/integrations/{integrationKey}', [IntegrationConfigController::class, 'update'])->middleware(RequireStaffRole::class . ':admin');

        Route::get('/products', [ProductController::class, 'index'])->middleware(Permission::class . ':products.view');
        Route::get('/inventory', [InventoryController::class, 'index'])->middleware(Permission::class . ':inventory.view');
        Route::get('/redemptions', [RedemptionController::class, 'index'])->middleware(Permission::class . ':orders.view');
        Route::get('/reports/summary', [ReportController::class, 'index'])
            ->middleware(Permission::class . ':reports.view');
        Route::get('/exports', [ExportController::class, 'history']);
        foreach (['summary', 'sales', 'orders', 'inventory', 'vouchers', 'payments', 'refunds'] as $dataset) {
            Route::post('/exports/' . $dataset, [ExportController::class, 'store'])->defaults('dataset', $dataset)
                ->middleware([Permission::class . ':exports.' . $dataset, 'throttle:staff-exports']);
        }
        Route::get('/redemptions/{orderNo}', [RedemptionController::class, 'show'])->middleware(Permission::class . ':orders.view');
        Route::post('/redemptions/{orderNo}/prepare', [RedemptionController::class, 'prepare'])->middleware(Permission::class . ':orders.view,orders.prepare');
        Route::post('/redemptions/{orderNo}/shipping-quote', [RedemptionController::class, 'quote'])->middleware(Permission::class . ':orders.view,orders.quote');
        Route::post('/redemptions/{orderNo}/pickup/verify', [RedemptionController::class, 'verifyPickup'])->middleware([Permission::class . ':orders.view,orders.pickup', 'throttle:10,1']);
        Route::post('/redemptions/{orderNo}/shipment', [RedemptionController::class, 'ship'])->middleware(Permission::class . ':orders.view,orders.ship');
        Route::post('/redemptions/{orderNo}/complete', [RedemptionController::class, 'complete'])->middleware(Permission::class . ':orders.view,orders.complete');
        Route::post('/sales', [SaleController::class, 'store'])
            ->middleware(Permission::class . ':sales.create');
        Route::get('/sales/settings', [SaleController::class, 'settings'])
            ->middleware(Permission::class . ':sales.create');
        Route::put('/sales/settings', [SaleController::class, 'updateSettings'])
            ->middleware(RequireStaffRole::class . ':admin');
        Route::post('/sales/{saleId}/reverse', [SaleController::class, 'reverse'])
            ->middleware(Permission::class . ':sales.reverse');
        Route::get('/sales', [BrowserPrintController::class, 'index'])
            ->middleware(Permission::class . ':sales.create');
        Route::get('/preprinted-cards', [\App\Http\Controllers\Staff\PreprintedCardController::class, 'index'])->middleware(Permission::class . ':cards.view');
        Route::get('/preprinted-card-batches', [\App\Http\Controllers\Staff\PreprintedCardController::class, 'batches'])->middleware(Permission::class . ':cards.view');
        Route::post('/preprinted-card-batches', [\App\Http\Controllers\Staff\PreprintedCardController::class, 'generate'])->middleware([Permission::class . ':cards.manage', 'throttle:card-factory']);
        Route::post('/preprinted-card-batches/{batchId}/retire', [\App\Http\Controllers\Staff\PreprintedCardController::class, 'retireBatch'])->middleware(Permission::class . ':cards.manage');
        Route::post('/preprinted-cards/receive', [\App\Http\Controllers\Staff\PreprintedCardController::class, 'receive'])->middleware(Permission::class . ':cards.receive');
        Route::post('/preprinted-cards/receive-batch', [\App\Http\Controllers\Staff\PreprintedCardController::class, 'receiveBatch'])->middleware(Permission::class . ':cards.receive');
        Route::post('/preprinted-cards/retire', [\App\Http\Controllers\Staff\PreprintedCardController::class, 'retire'])->middleware(Permission::class . ':cards.manage');
        Route::post('/sales/{saleId}/print-batches', [BrowserPrintController::class, 'prepare'])
            ->middleware(Permission::class . ':sales.create');
        Route::post('/print-batches/{batchNo}/bridge-content', [BrowserPrintController::class, 'payload'])
            ->middleware([Permission::class . ':sales.create', AuthenticateLocalPrintBridge::class]);
        Route::post('/print-batches/{batchNo}/browser-confirm', [BrowserPrintController::class, 'confirm'])
            ->middleware(Permission::class . ':sales.create');
        Route::post('/print-batches/{batchNo}/browser-fail', [BrowserPrintController::class, 'fail'])
            ->middleware(Permission::class . ':sales.create');
        Route::post('/inventory/receipts', [InventoryController::class, 'receive'])
            ->middleware(Permission::class . ':inventory.receive');
        Route::post('/products', [ProductController::class, 'store'])
            ->middleware(Permission::class . ':products.manage');
        Route::patch('/products/{productId}', [ProductController::class, 'update'])
            ->middleware(Permission::class . ':products.manage');
    });
});
