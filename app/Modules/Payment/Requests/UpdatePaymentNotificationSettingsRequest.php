<?php

namespace App\Modules\Payment\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePaymentNotificationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment_notifications_enabled' => ['required', 'boolean'],
            'payment_notification_time' => ['required', 'date_format:H:i'],
            'payment_notify_5_days' => ['required', 'boolean'],
            'payment_notify_3_days' => ['required', 'boolean'],
            'payment_notify_1_day' => ['required', 'boolean'],
            'payment_notify_due' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payment_notification_time.required' => 'Bildiriş göndərim saatı mütləqdir.',
            'payment_notification_time.date_format' => 'Saat SS:DD formatında olmalıdır.',
        ];
    }
}
