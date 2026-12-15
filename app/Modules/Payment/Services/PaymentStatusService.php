<?php

namespace App\Modules\Payment\Services;

use App\Modules\Payment\Models\PaymentSetting;
use App\Modules\User\Models\User;
use Carbon\CarbonImmutable;

class PaymentStatusService
{
    public const TIMEZONE = 'Asia/Baku';

    /**
     * The project stores dates as calendar days. All due/overdue calculations
     * use the Azerbaijan business day so a payment is never considered late
     * (or early) because of the server's UTC clock.
     */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public function settingFor(User $user): ?PaymentSetting
    {
        return $user->relationLoaded('paymentSetting')
            ? $user->paymentSetting
            : PaymentSetting::query()->where('user_id', $user->id)->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function forUser(?User $user): array
    {
        $base = [
            'has_setting' => false,
            'is_active' => false,
            'state' => 'none',
            'restricted' => false,
            'days_left' => null,
            'overdue_days' => 0,
            'overdue_periods' => 0,
            'due_date' => null,
            'last_payment_date' => null,
            'period_days' => null,
            'period_unit' => 'days',
            'amount' => '0.00',
            'total_debt' => '0.00',
        ];

        if (! $user || $user->type === 'admin') {
            return $base;
        }

        $setting = $this->settingFor($user);

        if (! $setting) {
            return $base;
        }

        $base['has_setting'] = true;
        $base['is_active'] = (bool) $setting->is_active;
        $base['period_days'] = (int) $setting->period_days;
        $base['period_unit'] = $setting->period_unit ?: 'days';
        $base['amount'] = $this->money($setting->amount);
        $base['last_payment_date'] = $setting->last_payment_date?->toDateString();

        if (! $setting->is_active) {
            $base['state'] = 'disabled';

            return $base;
        }

        if (! $setting->next_payment_date) {
            return $base;
        }

        $today = $this->today();
        $due = CarbonImmutable::parse($setting->next_payment_date->toDateString(), self::TIMEZONE)->startOfDay();
        $daysLeft = $this->signedDaysBetween($today, $due);

        $base['due_date'] = $due->toDateString();
        $base['days_left'] = $daysLeft;

        if ($daysLeft > 5) {
            $state = 'ok';
        } elseif ($daysLeft > 0) {
            $state = 'warning';
        } elseif ($daysLeft === 0) {
            $state = 'due';
        } else {
            $state = 'overdue';
        }

        $overduePeriods = 0;
        if ($daysLeft < 0) {
            if (($setting->period_unit ?: 'days') === 'months') {
                $cursor = $due;
                $anchorDay = max(1, (int) ($setting->period_anchor_day ?: $due->day));

                while ($cursor->lessThanOrEqualTo($today)) {
                    $overduePeriods++;
                    $cursor = $cursor->addMonthsNoOverflow(max(1, (int) $setting->period_days));
                    $anchor = min($anchorDay, $cursor->daysInMonth);
                    $cursor = $cursor->startOfMonth()->addDays($anchor - 1);
                }
            } else {
                $overduePeriods = intdiv(abs($daysLeft), max(1, (int) $setting->period_days)) + 1;
            }
        }

        $base['state'] = $state;
        $base['restricted'] = $daysLeft <= 0;
        $base['overdue_days'] = max(0, -$daysLeft);
        $base['overdue_periods'] = $overduePeriods;
        $base['total_debt'] = $this->money(
            (float) $setting->amount * max(1, $daysLeft <= 0 ? $overduePeriods : 1)
        );

        return $base;
    }

    public function isRestricted(?User $user): bool
    {
        return (bool) $this->forUser($user)['restricted'];
    }

    /**
     * Whole days from $from to $to (positive when $to is later).
     */
    private function signedDaysBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $seconds = $to->getTimestamp() - $from->getTimestamp();

        return (int) round($seconds / 86400);
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
