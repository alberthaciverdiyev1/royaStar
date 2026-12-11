<?php

namespace App\Modules\Payment\Services;

use App\Modules\Payment\Models\Payment;
use App\Modules\Payment\Models\PaymentAuditLog;
use App\Modules\Payment\Models\PaymentPeriod;
use App\Modules\Payment\Models\PaymentSetting;
use App\Modules\User\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly PaymentStatusService $status,
    ) {}

    /**
     * Create/update a user's payment configuration.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveSettings(User $user, array $data, ?User $actor = null): PaymentSetting
    {
        return DB::transaction(function () use ($user, $data, $actor) {
            $setting = PaymentSetting::query()->firstOrNew(['user_id' => $user->id]);
            $isNew = ! $setting->exists;

            $periodDays = max(1, (int) $data['period_days']);
            $amount = $this->money(max(0, (float) $data['amount']));
            $first = $data['first_payment_date'] ?? null;
            $next = $data['next_payment_date'] ?? $first;

            if ($data['is_active'] && ! $next) {
                $next = $this->status->today()->toDateString();
            }

            if ($first && ! $next) {
                $next = $first;
            }

            $oldNext = $setting->next_payment_date?->toDateString();

            $setting->fill([
                'is_active' => (bool) $data['is_active'],
                'period_days' => $periodDays,
                'amount' => $amount,
                'first_payment_date' => $first,
                'next_payment_date' => $next,
            ]);

            if ($isNew && $actor) {
                $setting->created_by_id = $actor->id;
            }

            $setting->save();

            // Keep unpaid debts at the current amount, but never delete overdue
            // periods: they are the user's actual outstanding debt.
            PaymentPeriod::query()
                ->where('payment_setting_id', $setting->id)
                ->where('status', PaymentPeriod::STATUS_PENDING)
                ->update(['amount' => $amount]);

            if ($oldNext && $next && $next < $oldNext) {
                PaymentPeriod::query()
                    ->where('payment_setting_id', $setting->id)
                    ->where('status', PaymentPeriod::STATUS_PENDING)
                    ->whereDate('due_date', '>', $next)
                    ->delete();
            }

            $this->syncPeriods($setting);

            return $setting->refresh();
        });
    }

    /**
     * Materialise the debt row for the next payment date and every missed
     * billing date since then. Idempotent thanks to the unique index.
     */
    public function syncPeriods(PaymentSetting $setting): void
    {
        if (! $setting->is_active || ! $setting->next_payment_date) {
            return;
        }

        $periodDays = max(1, (int) $setting->period_days);
        $cursor = CarbonImmutable::parse($setting->next_payment_date)->startOfDay();
        $today = $this->status->today();

        $this->ensurePeriod($setting, $cursor);

        if ($cursor->lessThanOrEqualTo($today)) {
            // Guard against absurd configurations (e.g. daily billing backdated years).
            for ($i = 0; $i < 366; $i++) {
                $cursor = $cursor->addDays($periodDays);

                if ($cursor->greaterThan($today)) {
                    break;
                }

                $this->ensurePeriod($setting, $cursor);
            }
        }
    }

    private function ensurePeriod(PaymentSetting $setting, CarbonImmutable $due): PaymentPeriod
    {
        return PaymentPeriod::query()->firstOrCreate(
            [
                'payment_setting_id' => $setting->id,
                'due_date' => $due->toDateString(),
            ],
            [
                'user_id' => $setting->user_id,
                'amount' => $setting->amount,
                'status' => PaymentPeriod::STATUS_PENDING,
            ]
        );
    }

    /**
     * Record a cash payment and close the debts it covers, oldest first.
     *
     * @param  array<string, mixed>  $data
     */
    public function confirm(User $user, array $data, User $admin): Payment
    {
        return DB::transaction(function () use ($user, $data, $admin) {
            /** @var PaymentSetting|null $setting */
            $setting = PaymentSetting::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (! $setting || ! $setting->is_active) {
                throw ValidationException::withMessages([
                    'amount' => 'Bu istifadəçi üçün aktiv ödəniş sistemi təyin edilməyib.',
                ]);
            }

            $key = $data['idempotency_key'] ?? null;

            if ($key && Payment::query()->where('idempotency_key', $key)->exists()) {
                throw ValidationException::withMessages([
                    'idempotency_key' => 'Bu ödəniş artıq təsdiqlənib. Səhifəni yeniləyin.',
                ]);
            }

            $this->syncPeriods($setting);

            $today = $this->status->today();
            $periodDays = max(1, (int) $setting->period_days);

            $pending = PaymentPeriod::query()
                ->where('payment_setting_id', $setting->id)
                ->where('status', PaymentPeriod::STATUS_PENDING)
                ->orderBy('due_date')
                ->lockForUpdate()
                ->get();

            $dueCents = $pending
                ->filter(fn (PaymentPeriod $period) => CarbonImmutable::parse($period->due_date)->lessThanOrEqualTo($today))
                ->sum(fn (PaymentPeriod $period) => $this->cents($period->amount));

            $expectedCents = $dueCents > 0
                ? $dueCents
                : (int) $this->cents($setting->amount);

            $remaining = $this->cents($data['amount']);
            $covered = collect();

            foreach ($pending as $period) {
                $periodCents = $this->cents($period->amount);

                if ($periodCents <= 0 || $remaining < $periodCents) {
                    break;
                }

                $remaining -= $periodCents;
                $covered->push($period);
            }

            if ($covered->isEmpty()) {
                throw ValidationException::withMessages([
                    'amount' => 'Tahsil edilən məbləğ ən azı bir ödəniş dövrünün borcunu qarşılamalıdır.',
                ]);
            }

            $paidAt = CarbonImmutable::parse($data['paid_at'])->toDateString();

            $payment = Payment::query()->create([
                'user_id' => $user->id,
                'payment_setting_id' => $setting->id,
                'amount' => $this->money($data['amount']),
                'expected_amount' => $this->moneyFromCents($expectedCents),
                'paid_at' => $paidAt,
                'method' => $data['method'] ?? 'cash',
                'note' => $data['note'] ?? null,
                'status' => Payment::STATUS_CONFIRMED,
                'idempotency_key' => $key,
                'confirmed_by_id' => $admin->id,
            ]);

            $coveredIds = $covered->pluck('id')->all();

            PaymentPeriod::query()
                ->whereIn('id', $coveredIds)
                ->update([
                    'status' => PaymentPeriod::STATUS_PAID,
                    'paid_at' => now(),
                    'payment_id' => $payment->id,
                ]);

            $firstUnpaid = $pending->first(fn (PaymentPeriod $period) => ! in_array($period->id, $coveredIds, true));

            $next = $firstUnpaid
                ? CarbonImmutable::parse($firstUnpaid->due_date)
                : CarbonImmutable::parse($covered->last()->due_date)->addDays($periodDays);

            $setting->update([
                'last_payment_date' => $paidAt,
                'next_payment_date' => $next->toDateString(),
            ]);

            $this->ensurePeriod($setting, $next);

            PaymentAuditLog::query()->create([
                'payment_id' => $payment->id,
                'user_id' => $user->id,
                'actor_id' => $admin->id,
                'action' => 'confirmed',
                'data' => [
                    'amount' => $payment->amount,
                    'expected_amount' => $payment->expected_amount,
                    'period_ids' => $coveredIds,
                    'next_payment_date' => $next->toDateString(),
                ],
            ]);

            return $payment->load(['confirmedBy', 'periods']);
        });
    }

    /**
     * Cancel a mistakenly confirmed payment. The debts it closed become
     * outstanding again; nothing is deleted, the audit log keeps the trail.
     */
    public function cancel(Payment $payment, string $reason, User $admin): Payment
    {
        return DB::transaction(function () use ($payment, $reason, $admin) {
            /** @var Payment $payment */
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status === Payment::STATUS_CANCELLED) {
                throw ValidationException::withMessages([
                    'payment' => 'Bu ödəniş artıq ləğv edilib.',
                ]);
            }

            $payment->update([
                'status' => Payment::STATUS_CANCELLED,
                'cancelled_by_id' => $admin->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ]);

            PaymentPeriod::query()
                ->where('payment_id', $payment->id)
                ->update([
                    'status' => PaymentPeriod::STATUS_PENDING,
                    'paid_at' => null,
                    'payment_id' => null,
                ]);

            $setting = $payment->setting;

            if ($setting) {
                $earliest = PaymentPeriod::query()
                    ->where('payment_setting_id', $setting->id)
                    ->where('status', PaymentPeriod::STATUS_PENDING)
                    ->min('due_date');

                if (! $earliest) {
                    $earliest = CarbonImmutable::parse($payment->paid_at)
                        ->addDays(max(1, (int) $setting->period_days))
                        ->toDateString();
                }

                $setting->update(['next_payment_date' => $earliest]);
            }

            PaymentAuditLog::query()->create([
                'payment_id' => $payment->id,
                'user_id' => $payment->user_id,
                'actor_id' => $admin->id,
                'action' => 'cancelled',
                'data' => [
                    'amount' => $payment->amount,
                    'reason' => $reason,
                ],
            ]);

            return $payment->refresh()->load(['cancelledBy', 'periods']);
        });
    }

    /**
     * Settings, debts, payments and audit trail for the user detail screen.
     *
     * @return array<string, mixed>
     */
    public function userDetail(User $user): array
    {
        $setting = $this->status->settingFor($user);

        if (! $setting) {
            return [
                'setting' => null,
                'status' => $this->status->forUser($user),
                'periods' => [],
                'payments' => [],
                'total_paid' => '0.00',
            ];
        }

        $this->syncPeriods($setting);

        $periods = $setting->periods()
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentPeriod $period) => $this->periodPayload($period));

        $payments = $setting->payments()
            ->with(['confirmedBy:id,name,surname', 'cancelledBy:id,name,surname'])
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Payment $payment) => $this->paymentPayload($payment));

        $totalPaid = $setting->payments()
            ->where('status', Payment::STATUS_CONFIRMED)
            ->sum('amount');

        return [
            'setting' => $this->settingPayload($setting),
            'status' => $this->status->forUser($user),
            'periods' => $periods,
            'payments' => $payments,
            'total_paid' => $this->money($totalPaid),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function settingPayload(PaymentSetting $setting): array
    {
        return [
            'id' => $setting->id,
            'user_id' => $setting->user_id,
            'is_active' => (bool) $setting->is_active,
            'period_days' => (int) $setting->period_days,
            'amount' => $this->money($setting->amount),
            'first_payment_date' => $setting->first_payment_date?->toDateString(),
            'next_payment_date' => $setting->next_payment_date?->toDateString(),
            'last_payment_date' => $setting->last_payment_date?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function periodPayload(PaymentPeriod $period): array
    {
        $today = $this->status->today();
        $due = CarbonImmutable::parse($period->due_date)->startOfDay();

        return [
            'id' => $period->id,
            'due_date' => $due->toDateString(),
            'amount' => $this->money($period->amount),
            'status' => $period->status,
            'is_overdue' => $period->status === PaymentPeriod::STATUS_PENDING && $due->lessThan($today),
            'paid_at' => $period->paid_at?->toIso8601String(),
            'payment_id' => $period->payment_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function paymentPayload(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'amount' => $this->money($payment->amount),
            'expected_amount' => $this->money($payment->expected_amount),
            'paid_at' => $payment->paid_at?->toDateString(),
            'method' => $payment->method,
            'status' => $payment->status,
            'note' => $payment->note,
            'confirmed_by' => $payment->confirmedBy
                ? trim($payment->confirmedBy->name . ' ' . $payment->confirmedBy->surname)
                : null,
            'cancelled_by' => $payment->cancelledBy
                ? trim($payment->cancelledBy->name . ' ' . $payment->cancelledBy->surname)
                : null,
            'cancelled_at' => $payment->cancelled_at?->toIso8601String(),
            'cancel_reason' => $payment->cancel_reason,
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }

    public function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    public function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    public function moneyFromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
