<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('stars:reset-monthly')
    ->monthlyOn(31, '23:59')
    ->description('Monthly star leaderboard cycle transition at end of month 23:59');

// Payment reminders run on the business day of Azerbaijan. The admin can
// change the hour from the "Ödənişlər" page; the scheduler re-reads it on
// every schedule:run. The command itself is idempotent and multi-instance safe.
try {
    $paymentReminderTime = \App\Modules\Notification\Models\NotificationSetting::query()
        ->value('payment_notification_time') ?: '10:00';
} catch (\Throwable) {
    $paymentReminderTime = '10:00';
}

Schedule::command('payments:send-reminders')
    ->dailyAt($paymentReminderTime)
    ->timezone('Asia/Baku')
    ->withoutOverlapping()
    ->description('Ödəniş tarixi yaxınlaşan istifadəçilərə avtomatik xatırlatma');
