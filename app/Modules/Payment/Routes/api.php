<?php

use App\Modules\Payment\Controllers\AdminPaymentController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware('admin')->group(function () {
    Route::get('payments/stats', [AdminPaymentController::class, 'stats']);
    Route::get('payments/history', [AdminPaymentController::class, 'history']);
    Route::get('payments/notifications', [AdminPaymentController::class, 'notificationHistory']);
    Route::get('payments/notification-settings', [AdminPaymentController::class, 'notificationSettings']);
    Route::put('payments/notification-settings', [AdminPaymentController::class, 'updateNotificationSettings']);
    Route::post('payments/notifications/send', [AdminPaymentController::class, 'sendNotification']);

    Route::get('payments/unconfigured-users', [AdminPaymentController::class, 'unconfiguredUsers']);
    Route::get('payments', [AdminPaymentController::class, 'index']);
    Route::get('payments/{user}', [AdminPaymentController::class, 'show'])->whereNumber('user');
    Route::post('payments/{user}/confirm', [AdminPaymentController::class, 'confirm'])->whereNumber('user');
    Route::post('payments/{user}/remind', [AdminPaymentController::class, 'sendNotification'])->whereNumber('user');
    Route::put('payments/{user}/settings', [AdminPaymentController::class, 'updateSetting'])->whereNumber('user');
    Route::post('payments/{payment}/cancel', [AdminPaymentController::class, 'cancel'])->whereNumber('payment');
});
