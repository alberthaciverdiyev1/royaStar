<?php

namespace App\Modules\Payment\Models;

use App\Modules\User\Models\User;
use App\Traits\SerializesDates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAuditLog extends Model
{
    use SerializesDates;

    protected $fillable = ['payment_id', 'user_id', 'actor_id', 'action', 'data'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
