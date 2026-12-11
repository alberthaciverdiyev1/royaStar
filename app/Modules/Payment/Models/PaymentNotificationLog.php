<?php

namespace App\Modules\Payment\Models;

use App\Modules\Notification\Models\Notification;
use App\Modules\User\Models\User;
use App\Traits\SerializesDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentNotificationLog extends Model
{
    use SerializesDates;

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public const TYPE_5_DAYS = 'payment_5_days';
    public const TYPE_3_DAYS = 'payment_3_days';
    public const TYPE_1_DAY = 'payment_1_day';
    public const TYPE_DUE = 'payment_due';
    public const TYPE_MANUAL = 'payment_manual';

    protected $fillable = [
        'user_id', 'payment_period_id', 'notification_id', 'type',
        'title', 'body', 'status', 'attempts', 'is_manual', 'error', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'is_manual' => 'boolean',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PaymentPeriod::class, 'payment_period_id');
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class);
    }
}
