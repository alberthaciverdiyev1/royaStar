<?php

namespace App\Http\Middleware;

use App\Modules\Payment\Services\PaymentStatusService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePaymentAccess
{
    public function __construct(
        private readonly PaymentStatusService $status,
    ) {}

    /**
     * The server-side gate behind the payment modal. Removing the modal in
     * the browser does not bypass this middleware.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->type === 'admin' || $user->hasAnyRole(['super-admin', 'admin'])) {
            return $next($request);
        }

        // Payment status, logout, auth and the payment screen itself stay reachable.
        if ($request->is('payment', 'payment/*', 'api/payment', 'api/payment/*', 'api/auth', 'api/auth/*', 'logout', 'login')) {
            return $next($request);
        }

        $status = $this->status->forUser($user);

        if (! $status['restricted']) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return apiResponse(
                data: $status,
                statusCode: 403,
                message: 'Ödəniş tələb olunur. Xidmətlərdən istifadəyə davam etmək üçün ödənişinizi həyata keçirin.',
            );
        }

        return redirect()->route('payment.required');
    }
}
