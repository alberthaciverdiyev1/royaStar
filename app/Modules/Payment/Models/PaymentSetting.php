<?php

namespace App\Modules\Payment\Models;

use App\Modules\User\Models\User;
use App\Traits\SerializesDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentSetting extends Model
{
    use SerializesDates;

    protected $fillable = [
        'user_id', 'is_active', 'period_days', 'period_unit', 'period_anchor_day', 'amount',
        'first_payment_date', 'next_payment_date', 'last_payment_date',
        'created_by_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'period_days' => 'integer',
            'period_anchor_day' => 'integer',
            'amount' => 'decimal:2',
            'first_payment_date' => 'date',
            'next_payment_date' => 'date',
            'last_payment_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function periods(): HasMany
    {
        return $this->hasMany(PaymentPeriod::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
