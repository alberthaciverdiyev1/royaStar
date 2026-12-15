<?php

namespace App\Modules\Payment\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SavePaymentSettingsRequest extends FormRequest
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
            'is_active' => ['required', 'boolean'],
            'period_days' => ['required', 'integer', 'min:1', 'max:366'],
            'period_unit' => ['nullable', 'in:days,months'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
            'first_payment_date' => ['nullable', 'date'],
            'next_payment_date' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'period_days.required' => 'Ödəniş üçün gün sayı mütləqdir.',
            'period_days.min' => 'Ödəniş üçün gün sayı ən azı 1 olmalıdır.',
            'amount.required' => 'Ödəniş məbləği mütləqdir.',
            'amount.min' => 'Ödəniş məbləği 0-dan böyük olmalıdır.',
            'first_payment_date.date' => 'İlk ödəniş tarixi düzgün deyil.',
            'next_payment_date.date' => 'Növbəti ödəniş tarixi düzgün deyil.',
        ];
    }
}
