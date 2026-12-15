<?php

use App\Modules\Notification\Models\Notification;
use App\Modules\Notification\Models\NotificationSetting;
use App\Modules\Payment\Models\Payment;
use App\Modules\Payment\Models\PaymentAuditLog;
use App\Modules\Payment\Models\PaymentNotificationLog;
use App\Modules\Payment\Models\PaymentPeriod;
use App\Modules\Payment\Models\PaymentSetting;
use App\Modules\Payment\Services\PaymentService;
use App\Modules\Payment\Services\PaymentStatusService;
use App\Modules\User\Models\User;
use Carbon\CarbonImmutable;
use Spatie\Permission\Models\Role;

/**
 * Freeze "today" for every payment calculation. All business dates are
 * computed in Asia/Baku, so the tests pin the same clock.
 */
function paymentNow(string $date = '2026-06-10'): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse($date.' 10:00:00', PaymentStatusService::TIMEZONE));
}

beforeEach(function () {
    Role::findOrCreate('admin', 'api');
    Role::findOrCreate('student', 'api');
    paymentNow();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function paymentStudent(array $attributes = []): User
{
    return User::factory()->create(array_merge(['type' => 'student'], $attributes));
}

function paymentAdmin(): User
{
    $admin = User::factory()->create(['type' => 'admin', 'is_approved' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'api'));

    return $admin;
}

function paymentSettingFor(User $user, array $attributes = []): PaymentSetting
{
    return PaymentSetting::create(array_merge([
        'user_id' => $user->id,
        'is_active' => true,
        'period_days' => 30,
        'amount' => '100.00',
        'first_payment_date' => '2026-06-10',
        'next_payment_date' => '2026-06-10',
    ], $attributes));
}

function paymentStatus(User $user): array
{
    return app(PaymentStatusService::class)->forUser($user->refresh());
}

// ─── Access rules ───────────────────────────────────────────────

it('does not restrict a user without payment settings', function () {
    $user = paymentStudent();

    expect(paymentStatus($user))
        ->has_setting->toBeFalse()
        ->restricted->toBeFalse()
        ->state->toBe('none');

    $this->actingAs($user)->getJson('/api/topics')->assertOk();
});

it('does not restrict a user whose payment system is inactive', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['is_active' => false]);

    expect(paymentStatus($user))
        ->state->toBe('disabled')
        ->restricted->toBeFalse();

    $this->actingAs($user)->getJson('/api/topics')->assertOk();
});

it('treats 6 days left as unrestricted', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-16']);

    expect(paymentStatus($user))
        ->state->toBe('ok')
        ->days_left->toBe(6)
        ->restricted->toBeFalse();
});

it('warns without restricting between 1 and 5 days', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-15']);

    $status = paymentStatus($user);

    expect($status)->state->toBe('warning')->days_left->toBe(5)->restricted->toBeFalse();

    $this->actingAs($user)->getJson('/api/topics')->assertOk();
});

it('restricts access on the due day and blocks module APIs', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-10']);

    expect(paymentStatus($user))->state->toBe('due')->restricted->toBeTrue();

    $this->actingAs($user)
        ->getJson('/api/topics')
        ->assertStatus(403)
        ->assertJson(['success' => false, 'status_code' => 403]);
});

it('counts overdue days and debt for several missed periods', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-05-01']);

    $status = paymentStatus($user);

    expect($status)
        ->state->toBe('overdue')
        ->overdue_days->toBe(40)
        ->overdue_periods->toBe(2)
        ->total_debt->toBe('200.00')
        ->restricted->toBeTrue();
});

it('keeps payment, status, auth and logout endpoints reachable while restricted', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-05-01']);

    $this->actingAs($user)->get('/payment/required')->assertOk();
    $this->actingAs($user)->get('/payment/status')->assertOk();
});

it('redirects restricted browser navigation to the payment screen', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-05-01']);

    $this->actingAs($user)->get('/profile')->assertRedirect('/payment/required');
});

it('protects module web routes such as the notification centre', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-05-01']);

    $this->actingAs($user)->get('/notifications')->assertRedirect('/payment/required');
});

// ─── Manual cash confirmation ───────────────────────────────────

it('confirms a cash payment and restores access until the next period', function () {
    $user = paymentStudent();
    $setting = paymentSettingFor($user, ['next_payment_date' => '2026-06-10']);
    $admin = paymentAdmin();

    $response = $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", [
        'amount' => 100,
        'paid_at' => '2026-06-10',
        'method' => 'cash',
        'note' => 'Nağd qəbz',
        'idempotency_key' => 'test-confirm-1',
    ]);

    $response->assertCreated()->assertJson(['success' => true]);

    $payment = Payment::query()->firstOrFail();
    expect($payment->status)->toBe(Payment::STATUS_CONFIRMED)
        ->and($payment->confirmed_by_id)->toBe($admin->id)
        ->and($payment->amount)->toBe('100.00');

    $setting->refresh();
    expect($setting->next_payment_date->toDateString())->toBe('2026-07-10')
        ->and($setting->last_payment_date->toDateString())->toBe('2026-06-10');

    expect(paymentStatus($user))
        ->state->toBe('ok')
        ->restricted->toBeFalse();

    expect(PaymentPeriod::query()->where('status', PaymentPeriod::STATUS_PAID)->count())->toBe(1);
    expect(PaymentAuditLog::query()->where('action', 'confirmed')->count())->toBe(1);

    $this->actingAs($user)->getJson('/api/topics')->assertOk();
});

it('rejects a duplicate confirmation with the same idempotency key', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-10']);
    $admin = paymentAdmin();

    $payload = [
        'amount' => 100,
        'paid_at' => '2026-06-10',
        'method' => 'cash',
        'idempotency_key' => 'duplicate-key',
    ];

    $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", $payload)->assertCreated();
    $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", $payload)->assertStatus(422);

    expect(Payment::query()->count())->toBe(1);
});

it('requires the collected amount to cover at least one period', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-10']);
    $admin = paymentAdmin();

    $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", [
        'amount' => 50,
        'paid_at' => '2026-06-10',
        'method' => 'cash',
        'idempotency_key' => 'too-little',
    ])->assertStatus(422);

    expect(Payment::query()->count())->toBe(0);
});

it('rejects payment amounts that exceed all recorded period debt', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-10']);
    $admin = paymentAdmin();

    $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", [
        'amount' => 150,
        'paid_at' => '2026-06-10',
        'idempotency_key' => 'overpayment-unallocated',
    ])->assertStatus(422)->assertJsonValidationErrors('amount');

    expect(Payment::query()->count())->toBe(0)
        ->and(PaymentPeriod::query()->where('status', PaymentPeriod::STATUS_PENDING)->count())->toBe(0);
});

it('validates payment dates against the Baku business day rather than UTC', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-09 22:30:00', 'UTC'));
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-10']);
    $admin = paymentAdmin();

    $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", [
        'amount' => 100,
        'paid_at' => '2026-06-10',
        'idempotency_key' => 'baku-day-boundary',
    ])->assertCreated();
});

it('materialises every overdue period beyond the former one-year cap', function () {
    $user = paymentStudent();
    $setting = paymentSettingFor($user, [
        'period_days' => 1,
        'next_payment_date' => '2025-01-01',
    ]);

    app(PaymentService::class)->syncPeriods($setting);

    expect($setting->periods()->where('status', PaymentPeriod::STATUS_PENDING)->count())->toBe(526);
});

it('keeps monthly billing anchored across short months', function () {
    paymentNow('2026-01-31');
    $user = paymentStudent();
    $setting = paymentSettingFor($user, [
        'period_days' => 1,
        'period_unit' => 'months',
        'period_anchor_day' => 31,
        'first_payment_date' => '2026-01-31',
        'next_payment_date' => '2026-01-31',
    ]);
    $admin = paymentAdmin();

    app(PaymentService::class)->confirm($user, [
        'amount' => 100,
        'paid_at' => '2026-01-31',
        'idempotency_key' => 'monthly-jan',
    ], $admin);
    expect($setting->refresh()->next_payment_date->toDateString())->toBe('2026-02-28');

    paymentNow('2026-02-28');
    app(PaymentService::class)->confirm($user, [
        'amount' => 100,
        'paid_at' => '2026-02-28',
        'idempotency_key' => 'monthly-feb',
    ], $admin);

    expect($setting->refresh()->next_payment_date->toDateString())->toBe('2026-03-31');
});

it('does not let admins confirm payments for users without an active setting', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['is_active' => false]);
    $admin = paymentAdmin();

    $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", [
        'amount' => 100,
        'paid_at' => '2026-06-10',
        'method' => 'cash',
        'idempotency_key' => 'inactive',
    ])->assertStatus(422);
});

it('cancels a payment, reopens the debt and keeps an audit trail', function () {
    $user = paymentStudent();
    $setting = paymentSettingFor($user, ['next_payment_date' => '2026-06-10']);
    $admin = paymentAdmin();

    $this->actingAs($admin)->postJson("/api/admin/payments/{$user->id}/confirm", [
        'amount' => 100,
        'paid_at' => '2026-06-10',
        'method' => 'cash',
        'idempotency_key' => 'to-cancel',
    ])->assertCreated();

    $payment = Payment::query()->firstOrFail();

    $this->actingAs($admin)
        ->postJson("/api/admin/payments/{$payment->id}/cancel", ['reason' => 'Səhvən təsdiqlənib'])
        ->assertOk();

    $payment->refresh();
    expect($payment->status)->toBe(Payment::STATUS_CANCELLED)
        ->and($payment->cancelled_by_id)->toBe($admin->id)
        ->and($payment->cancel_reason)->toBe('Səhvən təsdiqlənib');

    expect(PaymentPeriod::query()->where('status', PaymentPeriod::STATUS_PENDING)->count())->toBeGreaterThan(0);
    expect(paymentStatus($user)['restricted'])->toBeTrue();
    expect(PaymentAuditLog::query()->where('action', 'cancelled')->count())->toBe(1);

    $this->actingAs($admin)
        ->postJson("/api/admin/payments/{$payment->id}/cancel", ['reason' => 'Təkrar'])
        ->assertStatus(422);
});

// ─── Admin settings ─────────────────────────────────────────────

it('creates users without payment settings and configures them from the payments endpoint', function () {
    $admin = paymentAdmin();

    $response = $this->actingAs($admin)->postJson('/api/admin/users', [
        'name' => 'Yeni',
        'surname' => 'Şagird',
        'phone' => '+994500000001',
        'email' => 'yeni@example.com',
        'password' => 'secret123',
        'type' => 'student',
        'is_approved' => true,
    ]);

    $response->assertCreated();

    $user = User::query()->where('email', 'yeni@example.com')->firstOrFail();
    expect(PaymentSetting::query()->where('user_id', $user->id)->exists())->toBeFalse();

    $this->actingAs($admin)->getJson('/api/admin/payments/unconfigured-users')
        ->assertOk()
        ->assertJsonFragment(['id' => $user->id, 'email' => 'yeni@example.com']);

    $this->actingAs($admin)->putJson("/api/admin/payments/{$user->id}/settings", [
        'is_active' => true,
        'period_days' => 15,
        'period_unit' => 'months',
        'amount' => 75.50,
        'first_payment_date' => '2026-06-10',
        'next_payment_date' => '2026-06-10',
    ])->assertOk();

    $setting = PaymentSetting::query()->where('user_id', $user->id)->firstOrFail();

    expect((int) $setting->period_days)->toBe(15)
        ->and($setting->period_unit)->toBe('months')
        ->and($setting->amount)->toBe('75.50');

    $this->actingAs($admin)->putJson("/api/admin/payments/{$user->id}/settings", [
        'is_active' => true,
        'period_days' => 20,
        'amount' => 90,
        'first_payment_date' => '2026-06-10',
        'next_payment_date' => '2026-06-12',
    ])->assertOk();

    expect($setting->refresh()->amount)->toBe('90.00')
        ->and((int) $setting->period_days)->toBe(20)
        ->and($setting->period_unit)->toBe('days');
});

it('rebuilds unpaid periods when an admin changes the payment schedule', function () {
    $user = paymentStudent();
    $setting = paymentSettingFor($user, ['next_payment_date' => '2026-05-01']);
    app(PaymentService::class)->syncPeriods($setting);

    $paidPeriod = $setting->periods()->whereDate('due_date', '2026-05-01')->firstOrFail();
    $paidPeriod->update([
        'status' => PaymentPeriod::STATUS_PAID,
        'paid_at' => now(),
    ]);

    app(PaymentService::class)->saveSettings($user, [
        'is_active' => true,
        'period_days' => 30,
        'amount' => 100,
        'first_payment_date' => '2026-05-01',
        'next_payment_date' => '2026-06-20',
    ]);

    $pending = $setting->periods()->where('status', PaymentPeriod::STATUS_PENDING)->get();
    expect($pending)->toHaveCount(1)
        ->and($pending->first()->due_date->toDateString())->toBe('2026-06-20')
        ->and($paidPeriod->refresh()->status)->toBe(PaymentPeriod::STATUS_PAID);
});

it('returns the updated status to a student after an admin moves an overdue date forward', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-05-01']);
    $admin = paymentAdmin();

    $this->actingAs($admin)->putJson("/api/admin/payments/{$user->id}/settings", [
        'is_active' => true,
        'period_days' => 30,
        'period_unit' => 'days',
        'amount' => 100,
        'first_payment_date' => '2026-06-20',
        'next_payment_date' => '2026-06-20',
    ])->assertOk();

    $this->actingAs($user)->getJson('/payment/status')
        ->assertOk()
        ->assertJsonPath('data.state', 'ok')
        ->assertJsonPath('data.restricted', false)
        ->assertJsonPath('data.due_date', '2026-06-20');
});

it('reports payment statistics for the admin page', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-05-01']);
    $admin = paymentAdmin();

    $this->actingAs($admin)->getJson('/api/admin/payments/stats')
        ->assertOk()
        ->assertJsonPath('data.expected_total', '100.00')
        ->assertJsonPath('data.overdue_total', '200.00')
        ->assertJsonPath('data.overdue_users', 1)
        ->assertJsonPath('data.restricted_users', 1);
});

// ─── Automated reminders ────────────────────────────────────────

it('sends the 5-day reminder once and never duplicates it', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-15']);

    $this->artisan('payments:send-reminders')->assertSuccessful();

    $log = PaymentNotificationLog::query()->firstOrFail();
    expect($log->type)->toBe(PaymentNotificationLog::TYPE_5_DAYS)
        ->and($log->status)->toBe(PaymentNotificationLog::STATUS_SENT)
        ->and($log->title)->toBe('Ödəniş tarixiniz yaxınlaşır');

    expect(Notification::query()->where('type', 'payment_reminder')->count())->toBe(1);

    // A second scheduler run (or a second instance) must not send again.
    $this->artisan('payments:send-reminders')->assertSuccessful();

    expect(PaymentNotificationLog::query()->count())->toBe(1)
        ->and(Notification::query()->where('type', 'payment_reminder')->count())->toBe(1);
});

it('sends due-day reminders and skips them for inactive settings', function () {
    $active = paymentStudent();
    paymentSettingFor($active, ['next_payment_date' => '2026-06-10']);

    $inactive = paymentStudent();
    paymentSettingFor($inactive, ['next_payment_date' => '2026-06-10', 'is_active' => false]);

    $this->artisan('payments:send-reminders')->assertSuccessful();

    expect(PaymentNotificationLog::query()->where('user_id', $active->id)->count())->toBe(1)
        ->and(PaymentNotificationLog::query()->where('user_id', $inactive->id)->count())->toBe(0);
});

it('respects the reminder toggles and the global switch', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-15']);

    NotificationSetting::current()->update(['payment_notify_5_days' => false]);
    $this->artisan('payments:send-reminders')->assertSuccessful();
    expect(PaymentNotificationLog::query()->count())->toBe(0);

    NotificationSetting::current()->update([
        'payment_notify_5_days' => true,
        'payment_notifications_enabled' => false,
    ]);
    $this->artisan('payments:send-reminders')->assertSuccessful();
    expect(PaymentNotificationLog::query()->count())->toBe(0);

    NotificationSetting::current()->update(['payment_notifications_enabled' => true]);
    $this->artisan('payments:send-reminders')->assertSuccessful();
    expect(PaymentNotificationLog::query()->count())->toBe(1);
});

it('does not retry failed reminders when the global switch is off', function () {
    $user = paymentStudent();
    $setting = paymentSettingFor($user, ['next_payment_date' => '2026-06-15']);
    $period = app(PaymentService::class)->userDetail($user)['periods'][0];
    $periodModel = PaymentPeriod::query()->findOrFail($period['id']);

    PaymentNotificationLog::query()->forceCreate([
        'user_id' => $user->id,
        'payment_period_id' => $periodModel->id,
        'type' => PaymentNotificationLog::TYPE_5_DAYS,
        'title' => 'Retry',
        'body' => 'Retry',
        'status' => PaymentNotificationLog::STATUS_FAILED,
        'attempts' => 1,
    ]);
    NotificationSetting::current()->update(['payment_notifications_enabled' => false]);

    $this->artisan('payments:send-reminders')->assertSuccessful();

    expect(PaymentNotificationLog::query()->firstOrFail()->attempts)->toBe(1);
});

it('does not remind a user who already paid for the period', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-15']);
    $admin = paymentAdmin();

    // Pay one period early; the next due date moves out of the 5-day window.
    app(PaymentService::class)->confirm($user, [
        'amount' => 100,
        'paid_at' => '2026-06-10',
        'method' => 'cash',
        'idempotency_key' => 'early-payment',
    ], $admin);

    $this->artisan('payments:send-reminders')->assertSuccessful();

    expect(PaymentNotificationLog::query()->count())->toBe(0);
});

it('lets an admin send a manual reminder from the payments page', function () {
    $user = paymentStudent();
    paymentSettingFor($user, ['next_payment_date' => '2026-06-25']);
    $admin = paymentAdmin();

    $this->actingAs($admin)
        ->postJson("/api/admin/payments/{$user->id}/remind")
        ->assertOk()
        ->assertJsonPath('data.type', PaymentNotificationLog::TYPE_MANUAL);

    expect(PaymentNotificationLog::query()->count())->toBe(1)
        ->and(Notification::query()->where('type', 'payment_reminder')->count())->toBe(1);
});

it('exposes the notification history and settings to admins', function () {
    $admin = paymentAdmin();

    $this->actingAs($admin)->getJson('/api/admin/payments/notification-settings')
        ->assertOk()
        ->assertJsonPath('data.payment_notification_time', '10:00');

    $this->actingAs($admin)->putJson('/api/admin/payments/notification-settings', [
        'payment_notifications_enabled' => true,
        'payment_notification_time' => '09:30',
        'payment_notify_5_days' => true,
        'payment_notify_3_days' => false,
        'payment_notify_1_day' => true,
        'payment_notify_due' => true,
    ])->assertOk()->assertJsonPath('data.payment_notification_time', '09:30');

    $this->actingAs($admin)->getJson('/api/admin/payments/notifications')->assertOk();
    $this->actingAs($admin)->getJson('/api/admin/payments/history')->assertOk();
});
