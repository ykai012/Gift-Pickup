<?php

declare(strict_types=1);

use App\Http\Controllers\Recipient\RedemptionController;
use App\Http\Controllers\Recipient\PickupStoreController;
use App\Http\Controllers\Recipient\VoucherVerificationController;
use App\Http\Controllers\Recipient\PaymentController;
use App\Http\Controllers\Recipient\NotificationSubscriptionController;
use App\Http\Middleware\LimitVoucherAttempts;
use Illuminate\Support\Facades\Route;

Route::prefix('public/v1')->middleware('throttle:30,1')->group(function (): void {
    Route::post('/vouchers/verify', VoucherVerificationController::class)
        ->middleware(LimitVoucherAttempts::class);

    Route::post('/stores/available-for-pickup', PickupStoreController::class)
        ->middleware(LimitVoucherAttempts::class);
    Route::get('/shipping-regions', [RedemptionController::class, 'shippingRegions']);

    Route::post('/redemptions', [RedemptionController::class, 'store'])
        ->middleware(LimitVoucherAttempts::class);
    Route::get('/redemptions/{orderNo}', [RedemptionController::class, 'show']);
    Route::post('/redemptions/{orderNo}/cancel', [RedemptionController::class, 'cancel']);
    Route::post('/redemptions/{orderNo}/pickup-code', [RedemptionController::class, 'pickupCode'])
        ->middleware('throttle:10,1');
    Route::post('/redemptions/{orderNo}/payment/prepay', [PaymentController::class, 'prepay'])->middleware('throttle:10,1');
    Route::post('/redemptions/{orderNo}/notification-subscription', [NotificationSubscriptionController::class, 'store'])->middleware('throttle:5,1');
    Route::get('/redemptions/{orderNo}/notification-subscription', [NotificationSubscriptionController::class, 'show'])->middleware('throttle:10,1');
    Route::get('/redemptions/{orderNo}/tracking', \App\Http\Controllers\Recipient\LogisticsTrackingController::class)->middleware('throttle:10,1');
});

require __DIR__ . '/api_staff.php';

Route::prefix('printer/v1')
    ->middleware(['throttle:30,1', \App\Http\Middleware\AuthenticatePrinterDevice::class])
    ->group(function (): void {
        Route::post('/jobs', [\App\Http\Controllers\Printer\PrintJobController::class, 'store']);
        Route::get('/jobs/by-request/{idempotencyKey}', [\App\Http\Controllers\Printer\PrintJobController::class, 'status']);
        Route::post('/jobs/{batchNo}/confirm', [\App\Http\Controllers\Printer\PrintJobController::class, 'confirm']);
        Route::post('/jobs/{batchNo}/fail', [\App\Http\Controllers\Printer\PrintJobController::class, 'fail']);
    });

Route::post('/webhooks/payments', \App\Http\Controllers\Webhook\PaymentCallbackController::class)
    ->middleware('throttle:60,1');

Route::post('/webhooks/payments/{provider}', \App\Http\Controllers\Webhook\ProviderPaymentCallbackController::class)
    ->whereIn('provider', ['wechat_pay', 'alipay'])->middleware('throttle:60,1');
