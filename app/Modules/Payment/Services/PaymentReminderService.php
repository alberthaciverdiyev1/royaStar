<?php

namespace App\Modules\Payment\Services;

use App\Modules\Notification\Models\NotificationSetting;
use App\Modules\Notification\Services\NotificationService;
use App\Modules\Payment\Models\PaymentNotificationLog;
use App\Modules\Payment\Models\PaymentPeriod;
use App\Modules\Payment\Models\PaymentSetting;
use App\Modules\User\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PaymentReminderService
{
    public function __construct(
        private readonly PaymentStatusService $status,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * One pass over every active payment setting. Safe to run repeatedly and
     * from several app instances: the unique notification log row is the
     * claim, so a reminder for a period is dispatched at most once.
     *
     * @return array{sent: int, skipped: int, failed: int, retried: int}
     */
    public function sendDailyReminders(): array
    {
        $settings = NotificationSetting::current();

        $result = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'retried' => 0];

        if (! $settings->payment_notifications_enabled) {
            return $result;
        }

        $result['retried'] = $this->retryFailed();

        PaymentSetting::query()
            ->where('is_active', true)
            ->whereNotNull('next_payment_date')
            ->with('user')
            ->chunkById(200, function ($chunk) use ($settings, &$result) {
                foreach ($chunk as $setting) {
                    $outcome = $this->handleSetting($setting, $settings);
                    $result[$outcome]++;
                }
            });

        return $result;
    }

    /**
     * @return 'sent'|'skipped'|'failed'
     */
    private function handleSetting(PaymentSetting $setting, NotificationSetting $settings): string
    {
        $user = $setting->user;

        if (! $user) {
            return 'skipped';
        }

        $user->setRelation('paymentSetting', $setting);
        $status = $this->status->forUser($user);
        $days = $status['days_left'];

        if (! $status['is_active'] || $days === null) {
            return 'skipped';
        }

        [$type, $enabled] = match (true) {
            $days === 5 => [PaymentNotificationLog::TYPE_5_DAYS, $settings->payment_notify_5_days],
            $days === 3 => [PaymentNotificationLog::TYPE_3_DAYS, $settings->payment_notify_3_days],
            $days === 1 => [PaymentNotificationLog::TYPE_1_DAY, $settings->payment_notify_1_day],
            $days <= 0 => [PaymentNotificationLog::TYPE_DUE, $settings->payment_notify_due],
            default => [null, false],
        };

        if (! $type || ! $enabled) {
            return 'skipped';
        }

        $dueDate = $setting->next_payment_date;

        if (! $dueDate) {
            return 'skipped';
        }

        $this->payments->syncPeriods($setting);

        $period = $setting->periods()
            ->whereDate('due_date', $dueDate)
            ->where('status', PaymentPeriod::STATUS_PENDING)
            ->first();

        if (! $period) {
            return 'skipped';
        }

        $message = $this->messageFor($type, (float) $setting->amount);

        $log = $this->claim($user, $period, $type, $message);

        if (! $log) {
            return 'skipped';
        }

        return $this->dispatch($log) ? 'sent' : 'failed';
    }

    /**
     * Create the unique "this reminder was already handled" row. A duplicate
     * key means another instance (or an earlier run) already owns it.
     */
    private function claim(
        User $user,
        ?PaymentPeriod $period,
        string $type,
        array $message,
        bool $manual = false,
    ): ?PaymentNotificationLog {
        $now = now();

        // ON CONFLICT DO NOTHING keeps a concurrent duplicate from aborting
        // the surrounding transaction (relevant when the scheduler runs inside
        // one, e.g. in tests); the unique index is the claim.
        $inserted = PaymentNotificationLog::query()->insertOrIgnore([
            'user_id' => $user->id,
            'payment_period_id' => $period?->id,
            'type' => $type,
            'title' => $message['title'],
            'body' => $message['body'],
            'status' => PaymentNotificationLog::STATUS_PENDING,
            'attempts' => 0,
            'is_manual' => $manual,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (! $inserted) {
            return null;
        }

        $query = PaymentNotificationLog::query()
            ->where('user_id', $user->id)
            ->where('type', $type);

        $period
            ? $query->where('payment_period_id', $period->id)
            : $query->whereNull('payment_period_id');

        return $query->latest('id')->first();
    }

    /**
     * Re-check the user's live payment state, then create the in-site
     * notification and hand it to the existing Web Push pipeline.
     */
    private function dispatch(PaymentNotificationLog $log): bool
    {
        $log->increment('attempts');

        try {
            $user = $log->user()->with('paymentSetting')->first();

            if (! $user || ! $this->shouldStillSend($user, $log)) {
                $log->update(['status' => PaymentNotificationLog::STATUS_SKIPPED]);

                return false;
            }

            $notification = $this->notifications->notifyUsers(
                [$user->id],
                'payment_reminder',
                $log->title,
                $log->body,
                route('payment.required'),
                [
                    'payment_period_id' => $log->payment_period_id,
                    'reminder_type' => $log->type,
                ],
            );

            $log->update([
                'status' => PaymentNotificationLog::STATUS_SENT,
                'notification_id' => $notification?->id,
                'sent_at' => now(),
                'error' => null,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Payment reminder could not be sent', [
                'log_id' => $log->id,
                'error' => $e->getMessage(),
            ]);

            $log->update([
                'status' => PaymentNotificationLog::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 1000),
            ]);

            return false;
        }
    }

    private function shouldStillSend(User $user, PaymentNotificationLog $log): bool
    {
        $status = $this->status->forUser($user);

        if (! $status['is_active'] || ! $status['has_setting']) {
            return false;
        }

        if (! $log->payment_period_id) {
            return true;
        }

        $period = PaymentPeriod::query()->find($log->payment_period_id);

        return $period
            && $period->status === PaymentPeriod::STATUS_PENDING
            && $status['days_left'] !== null;
    }

    /**
     * Retry recent failed pushes a bounded number of times.
     */
    private function retryFailed(): int
    {
        $retried = 0;

        PaymentNotificationLog::query()
            ->where('status', PaymentNotificationLog::STATUS_FAILED)
            ->where('attempts', '<', 3)
            ->where('created_at', '>=', now()->subDays(3))
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->each(function (PaymentNotificationLog $log) use (&$retried) {
                if ($this->dispatch($log)) {
                    $retried++;
                }
            });

        return $retried;
    }

    /**
     * Admin-triggered reminder for one user. It is recorded in the same
     * history but, unlike the scheduled ones, is not deduplicated.
     */
    public function sendManualReminder(User $user): PaymentNotificationLog
    {
        $setting = $this->status->settingFor($user);

        if (! $setting || ! $setting->is_active) {
            throw ValidationException::withMessages([
                'user' => 'Bu istifadəçi üçün aktiv ödəniş sistemi təyin edilməyib.',
            ]);
        }

        $this->payments->syncPeriods($setting);

        $user->setRelation('paymentSetting', $setting);
        $status = $this->status->forUser($user);
        $amount = (float) $setting->amount;

        $body = $status['due_date']
            ? sprintf(
                'Növbəti ödəniş tarixiniz: %s. Ödəniş məbləği: %s AZN.',
                $this->formatDate($status['due_date']),
                $this->formatAmount($amount),
            )
            : sprintf('Ödəniş məbləği: %s AZN.', $this->formatAmount($amount));

        $period = $setting->periods()
            ->whereDate('due_date', $setting->next_payment_date)
            ->first();

        $log = $this->claim(
            $user,
            null,
            PaymentNotificationLog::TYPE_MANUAL,
            ['title' => 'Ödəniş xatırlatması', 'body' => $body],
            true,
        );

        if (! $log) {
            throw ValidationException::withMessages([
                'user' => 'Xatırlatma yaradıla bilmədi.',
            ]);
        }

        $log->forceFill(['payment_period_id' => null])->save();

        $this->dispatch($log);

        return $log->refresh();
    }

    /**
     * @return array{title: string, body: string}
     */
    private function messageFor(string $type, float $amount): array
    {
        $formatted = $this->formatAmount($amount);

        return match ($type) {
            PaymentNotificationLog::TYPE_5_DAYS => [
                'title' => 'Ödəniş tarixiniz yaxınlaşır',
                'body' => sprintf('Növbəti ödəniş tarixinizə 5 gün qalıb. Ödəniş məbləği: %s AZN.', $formatted),
            ],
            PaymentNotificationLog::TYPE_3_DAYS => [
                'title' => 'Ödənişinizə 3 gün qalıb',
                'body' => sprintf('Xidmətlərdən fasiləsiz istifadə etmək üçün %s AZN ödənişinizi vaxtında həyata keçirin.', $formatted),
            ],
            PaymentNotificationLog::TYPE_1_DAY => [
                'title' => 'Sabah ödəniş gününüzdür',
                'body' => sprintf('Xidmətlərə girişinizin məhdudlaşdırılmaması üçün %s AZN ödənişinizi həyata keçirin.', $formatted),
            ],
            default => [
                'title' => 'Ödəniş tələb olunur',
                'body' => sprintf('Ödəniş müddətiniz başa çatıb. Xidmətlərdən istifadəyə davam etmək üçün %s AZN ödənişinizi həyata keçirin.', $formatted),
            ],
        };
    }

    private function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private function formatDate(string $date): string
    {
        return CarbonImmutable::parse($date)->format('d.m.Y');
    }
}
