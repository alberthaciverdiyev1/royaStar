<?php

namespace App\Modules\Payment\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notification\Models\NotificationSetting;
use App\Modules\Payment\Models\Payment;
use App\Modules\Payment\Models\PaymentNotificationLog;
use App\Modules\Payment\Models\PaymentPeriod;
use App\Modules\Payment\Models\PaymentSetting;
use App\Modules\Payment\Requests\CancelPaymentRequest;
use App\Modules\Payment\Requests\ConfirmPaymentRequest;
use App\Modules\Payment\Requests\SavePaymentSettingsRequest;
use App\Modules\Payment\Requests\UpdatePaymentNotificationSettingsRequest;
use App\Modules\Payment\Services\PaymentReminderService;
use App\Modules\Payment\Services\PaymentService;
use App\Modules\Payment\Services\PaymentStatusService;
use App\Modules\User\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminPaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly PaymentStatusService $status,
        private readonly PaymentReminderService $reminders,
    ) {}

    public function stats(): JsonResponse
    {
        $today = $this->status->today();
        $monthStart = $today->startOfMonth()->toDateString();
        $monthEnd = $today->endOfMonth()->toDateString();

        $totalCollected = Payment::query()->where('status', Payment::STATUS_CONFIRMED)->sum('amount');
        $monthCollected = Payment::query()
            ->where('status', Payment::STATUS_CONFIRMED)
            ->whereBetween('paid_at', [$monthStart, $monthEnd])
            ->sum('amount');

        $expectedCents = 0;
        $overdueCents = 0;
        $upcoming = 0;
        $overdue = 0;
        $restricted = 0;

        PaymentSetting::query()
            ->where('is_active', true)
            ->with('user')
            ->chunkById(200, function ($settings) use (&$expectedCents, &$overdueCents, &$upcoming, &$overdue, &$restricted) {
                foreach ($settings as $setting) {
                    if (! $setting->user) {
                        continue;
                    }

                    $setting->user->setRelation('paymentSetting', $setting);
                    $status = $this->status->forUser($setting->user);

                    $expectedCents += $this->payments->cents($setting->amount);

                    if ($status['state'] === 'warning') {
                        $upcoming++;
                    }

                    if ($status['state'] === 'overdue') {
                        $overdue++;
                        $overdueCents += $this->payments->cents($status['total_debt']);
                    }

                    if ($status['restricted']) {
                        $restricted++;
                    }
                }
            });

        return apiResponse(data: [
            'total_collected' => $this->payments->money($totalCollected),
            'month_collected' => $this->payments->money($monthCollected),
            'expected_total' => $this->payments->moneyFromCents($expectedCents),
            'overdue_total' => $this->payments->moneyFromCents($overdueCents),
            'upcoming_users' => $upcoming,
            'overdue_users' => $overdue,
            'restricted_users' => $restricted,
        ]);
    }

    /**
     * Users with a payment configuration, with their live payment status.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $today = $this->status->today();
        $todayDate = $today->toDateString();
        $warnEnd = $today->addDays(5)->toDateString();

        $query = PaymentSetting::query()
            ->with('user')
            ->withSum(['payments as total_paid' => fn ($q) => $q->where('status', Payment::STATUS_CONFIRMED)], 'amount');

        $search = trim((string) $request->query('search'));

        if ($search !== '') {
            $query->whereHas('user', function (Builder $q) use ($search) {
                $q->where(function (Builder $sub) use ($search) {
                    $sub->where('name', 'ilike', "%{$search}%")
                        ->orWhere('surname', 'ilike', "%{$search}%")
                        ->orWhere('email', 'ilike', "%{$search}%")
                        ->orWhere('phone', 'ilike', "%{$search}%");
                });
            });
        }

        match ($request->query('status')) {
            'ok', 'paid' => $query->where('is_active', true)->whereDate('next_payment_date', '>', $warnEnd),
            'warning' => $query->where('is_active', true)
                ->whereDate('next_payment_date', '>', $todayDate)
                ->whereDate('next_payment_date', '<=', $warnEnd),
            'due' => $query->where('is_active', true)
                ->whereDate('next_payment_date', '<=', $todayDate),
            'overdue' => $query->where('is_active', true)
                ->whereDate('next_payment_date', '<', $todayDate),
            'restricted' => $query->where('is_active', true)
                ->whereDate('next_payment_date', '<=', $todayDate),
            'disabled' => $query->where('is_active', false),
            default => null,
        };

        if ($request->filled('from')) {
            $query->whereDate('next_payment_date', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('next_payment_date', '<=', $request->query('to'));
        }

        $sort = (string) $request->query('sort', 'next_payment_date');
        $direction = strtolower((string) $request->query('direction', 'asc')) === 'desc' ? 'desc' : 'asc';

        if ($sort === 'name') {
            $query->orderBy(
                User::query()->select('name')->whereColumn('users.id', 'payment_settings.user_id'),
                $direction
            );
        } elseif (in_array($sort, ['next_payment_date', 'amount', 'period_days', 'created_at', 'last_payment_date'], true)) {
            $query->orderBy($sort, $direction);
        } else {
            $query->orderBy('next_payment_date');
        }

        $paginator = $query->paginate($perPage)->withQueryString();

        return apiPaginated($paginator, transform: function (PaymentSetting $setting) use ($today) {
            $user = $setting->user;

            if ($user) {
                $user->setRelation('paymentSetting', $setting);
            }

            return [
                'id' => $setting->id,
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'surname' => $user->surname,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'avatar' => $user->avatar,
                ] : null,
                'setting' => $this->payments->settingPayload($setting),
                'status' => $this->status->forUser($user),
                'total_paid' => $this->payments->money($setting->total_paid ?? 0),
            ];
        });
    }

    /** Students who can be assigned a payment schedule from the payments page. */
    public function unconfiguredUsers(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $search = trim((string) $request->query('search'));

        $query = User::query()
            ->where('type', 'student')
            ->whereDoesntHave('paymentSetting')
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $sub) use ($search) {
                    $sub->whereLike('name', "%{$search}%")
                        ->orWhereLike('surname', "%{$search}%")
                        ->orWhereLike('email', "%{$search}%")
                        ->orWhereLike('phone', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->orderBy('surname');

        return apiPaginated($query->paginate($perPage)->withQueryString(), transform: fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'surname' => $user->surname,
            'email' => $user->email,
            'phone' => $user->phone,
        ]);
    }

    public function show(User $user): JsonResponse
    {
        $detail = $this->payments->userDetail($user);

        return apiResponse(data: [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'surname' => $user->surname,
                'email' => $user->email,
                'phone' => $user->phone,
            ],
            ...$detail,
        ]);
    }

    public function confirm(ConfirmPaymentRequest $request, User $user): JsonResponse
    {
        $payment = $this->payments->confirm($user->refresh(), $request->validated(), $request->user());

        return apiResponse(
            data: $this->payments->paymentPayload($payment),
            statusCode: 201,
            message: 'Ödəniş uğurla təsdiqləndi.',
        );
    }

    public function cancel(CancelPaymentRequest $request, Payment $payment): JsonResponse
    {
        $payment = $this->payments->cancel($payment, $request->validated('reason'), $request->user());

        return apiResponse(
            data: $this->payments->paymentPayload($payment),
            message: 'Ödəniş ləğv edildi.',
        );
    }

    /**
     * All confirmed/cancelled payments for the history tab.
     */
    public function history(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $query = Payment::query()
            ->with(['user', 'confirmedBy:id,name,surname', 'cancelledBy:id,name,surname'])
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        if (in_array($request->query('status'), ['confirmed', 'cancelled'], true)) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('from')) {
            $query->whereDate('paid_at', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('paid_at', '<=', $request->query('to'));
        }

        $search = trim((string) $request->query('search'));

        if ($search !== '') {
            $query->whereHas('user', function (Builder $q) use ($search) {
                $q->where(function (Builder $sub) use ($search) {
                    $sub->where('name', 'ilike', "%{$search}%")
                        ->orWhere('surname', 'ilike', "%{$search}%")
                        ->orWhere('email', 'ilike', "%{$search}%");
                });
            });
        }

        $paginator = $query->paginate($perPage)->withQueryString();

        return apiPaginated($paginator, transform: fn (Payment $payment) => [
            ...$this->payments->paymentPayload($payment),
            'user' => $payment->user ? [
                'id' => $payment->user->id,
                'name' => $payment->user->name,
                'surname' => $payment->user->surname,
                'email' => $payment->user->email,
            ] : null,
        ]);
    }

    public function notificationHistory(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $query = PaymentNotificationLog::query()
            ->with(['user', 'period'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (in_array($request->query('status'), ['pending', 'sent', 'failed', 'skipped'], true)) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->query('type'));
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->query('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->query('to'));
        }

        $search = trim((string) $request->query('search'));

        if ($search !== '') {
            $query->whereHas('user', function (Builder $q) use ($search) {
                $q->where(function (Builder $sub) use ($search) {
                    $sub->where('name', 'ilike', "%{$search}%")
                        ->orWhere('surname', 'ilike', "%{$search}%")
                        ->orWhere('email', 'ilike', "%{$search}%");
                });
            });
        }

        $paginator = $query->paginate($perPage)->withQueryString();

        return apiPaginated($paginator, transform: fn (PaymentNotificationLog $log) => $this->logPayload($log));
    }

    public function notificationSettings(): JsonResponse
    {
        return apiResponse(data: NotificationSetting::current()->paymentPayload());
    }

    public function updateNotificationSettings(UpdatePaymentNotificationSettingsRequest $request): JsonResponse
    {
        $settings = NotificationSetting::current();
        $settings->fill($request->validated())->save();

        return apiResponse(
            data: $settings->paymentPayload(),
            message: 'Bildiriş ayarları yeniləndi.',
        );
    }

    public function sendNotification(User $user): JsonResponse
    {
        $log = $this->reminders->sendManualReminder($user);

        return apiResponse(
            data: $this->logPayload($log->load('user', 'period')),
            message: $log->status === PaymentNotificationLog::STATUS_SENT
                ? 'Xatırlatma göndərildi.'
                : 'Xatırlatma göndərilə bilmədi.',
        );
    }

    /**
     * Payment settings live in the user form, so they are saved through the
     * user endpoints as well as this dedicated one.
     */
    public function updateSetting(SavePaymentSettingsRequest $request, User $user): JsonResponse
    {
        $setting = $this->payments->saveSettings($user, $request->validated(), $request->user());

        $user->setRelation('paymentSetting', $setting);

        return apiResponse(
            data: [
                'setting' => $this->payments->settingPayload($setting),
                'status' => $this->status->forUser($user),
            ],
            message: 'Ödəniş ayarları yeniləndi.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function logPayload(PaymentNotificationLog $log): array
    {
        return [
            'id' => $log->id,
            'type' => $log->type,
            'title' => $log->title,
            'body' => $log->body,
            'status' => $log->status,
            'is_manual' => (bool) $log->is_manual,
            'attempts' => (int) $log->attempts,
            'error' => $log->error,
            'sent_at' => $log->sent_at?->toIso8601String(),
            'created_at' => $log->created_at?->toIso8601String(),
            'period' => $log->period ? [
                'id' => $log->period->id,
                'due_date' => $log->period->due_date?->toDateString(),
                'amount' => $this->payments->money($log->period->amount),
            ] : null,
            'user' => $log->user ? [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'surname' => $log->user->surname,
                'email' => $log->user->email,
            ] : null,
        ];
    }
}
