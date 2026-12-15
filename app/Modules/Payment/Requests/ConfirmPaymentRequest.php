<?php

namespace App\Modules\Payment\Requests;

use App\Modules\Payment\Services\PaymentStatusService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmPaymentRequest extends FormRequest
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
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
            'paid_at' => [
                'required',
                'date',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    try {
                        $date = CarbonImmutable::parse($value, PaymentStatusService::TIMEZONE)->startOfDay();
                    } catch (\Throwable) {
                        return; // The built-in date rule reports malformed values.
                    }

                    if ($date->greaterThan(app(PaymentStatusService::class)->today())) {
                        $fail('Ödəniş tarixi gələcək tarix ola bilməz.');
                    }
                },
            ],
            'method' => ['nullable', 'in:cash'],
            'note' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.required' => 'Tahsil edilən məbləğ mütləqdir.',
            'amount.min' => 'Tahsil edilən məbləğ 0-dan böyük olmalıdır.',
            'paid_at.required' => 'Ödəniş tarixi mütləqdir.',
            'paid_at.before_or_equal' => 'Ödəniş tarixi gələcək tarix ola bilməz.',
            'method.in' => 'Ödəniş yöntemi yalnız nağd ola bilər.',
            'idempotency_key.required' => 'Ödəniş açarı mütləqdir.',
            'idempotency_key.max' => 'Ödəniş açarı çox uzundur.',
        ];
    }
}
