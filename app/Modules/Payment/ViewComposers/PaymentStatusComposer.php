<?php

namespace App\Modules\Payment\ViewComposers;

use App\Modules\Payment\Services\PaymentStatusService;
use Illuminate\View\View;

class PaymentStatusComposer
{
    public function __construct(
        private readonly PaymentStatusService $status,
    ) {}

    public function compose(View $view): void
    {
        $user = auth()->user();

        $view->with(
            'paymentStatus',
            $user && $user->type !== 'admin' ? $this->status->forUser($user) : null
        );
    }
}
