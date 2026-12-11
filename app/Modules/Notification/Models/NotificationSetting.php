<?php

namespace App\Modules\Notification\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationSetting extends Model
{
    protected $fillable = [
        'notify_lesson_video',
        'notify_quiz',
        'notify_exam',
        'payment_notifications_enabled',
        'payment_notification_time',
        'payment_notify_5_days',
        'payment_notify_3_days',
        'payment_notify_1_day',
        'payment_notify_due',
    ];

    protected function casts(): array
    {
        return [
            'notify_lesson_video' => 'boolean',
            'notify_quiz' => 'boolean',
            'notify_exam' => 'boolean',
            'payment_notifications_enabled' => 'boolean',
            'payment_notify_5_days' => 'boolean',
            'payment_notify_3_days' => 'boolean',
            'payment_notify_1_day' => 'boolean',
            'payment_notify_due' => 'boolean',
        ];
    }

    /**
     * The settings live in a single row; it is created on first use.
     */
    public static function current(): self
    {
        return static::query()->firstOrCreate([], [
            'notify_lesson_video' => true,
            'notify_quiz' => true,
            'notify_exam' => true,
            'payment_notifications_enabled' => true,
            'payment_notification_time' => '10:00',
            'payment_notify_5_days' => true,
            'payment_notify_3_days' => true,
            'payment_notify_1_day' => true,
            'payment_notify_due' => true,
        ]);
    }

    /**
     * Payment reminder rules managed from the "Ödənişlər" admin page.
     *
     * @return array<string, mixed>
     */
    public function paymentPayload(): array
    {
        return [
            'payment_notifications_enabled' => (bool) $this->payment_notifications_enabled,
            'payment_notification_time' => $this->payment_notification_time ?: '10:00',
            'payment_notify_5_days' => (bool) $this->payment_notify_5_days,
            'payment_notify_3_days' => (bool) $this->payment_notify_3_days,
            'payment_notify_1_day' => (bool) $this->payment_notify_1_day,
            'payment_notify_due' => (bool) $this->payment_notify_due,
        ];
    }
}
