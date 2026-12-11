<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_settings', function (Blueprint $table) {
            $table->boolean('payment_notifications_enabled')->default(true);
            $table->string('payment_notification_time', 5)->default('10:00');
            $table->boolean('payment_notify_5_days')->default(true);
            $table->boolean('payment_notify_3_days')->default(true);
            $table->boolean('payment_notify_1_day')->default(true);
            $table->boolean('payment_notify_due')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('notification_settings', function (Blueprint $table) {
            $table->dropColumn([
                'payment_notifications_enabled',
                'payment_notification_time',
                'payment_notify_5_days',
                'payment_notify_3_days',
                'payment_notify_1_day',
                'payment_notify_due',
            ]);
        });
    }
};
