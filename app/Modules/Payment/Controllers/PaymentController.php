<?php

namespace App\Modules\Payment\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payment\Services\PaymentStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentStatusService $status,
    ) {}

    /**
     * Polled by the web modal's "Ödəniş statusunu yoxla" button. This route
     * stays reachable while access is restricted.
     */
    public function status(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->status->forUser($request->user()),
        ]);
    }

    public function required(Request $request): View|RedirectResponse
    {
        $status = $this->status->forUser($request->user());

        if (! $status['restricted']) {
            return redirect()->route('topics');
        }

        return view('pages.payment-required', [
            'paymentStatus' => $status,
        ]);
    }
}
