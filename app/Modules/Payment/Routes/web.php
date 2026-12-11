<?php

use App\Modules\Payment\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::get('payment/status', [PaymentController::class, 'status'])->name('payment.status');
    Route::get('payment/required', [PaymentController::class, 'required'])->name('payment.required');
});
