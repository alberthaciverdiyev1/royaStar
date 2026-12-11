<?php

namespace App\Modules\Payment\Requests;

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
            'paid_at' => ['required', 'date', 'before_or_equal:today'],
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
