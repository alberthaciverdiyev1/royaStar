<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAdminUserRequest extends FormRequest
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
        $userId = $this->route('user')?->id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'surname' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', Rule::unique('users', 'phone')->ignore($userId)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'password' => ['nullable', 'string', 'min:6'],
            'type' => ['required', 'in:student,admin'],
            'is_approved' => ['sometimes', 'boolean'],

            'payment' => ['nullable', 'array'],
            'payment.is_active' => ['required_with:payment', 'boolean'],
            'payment.period_days' => ['required_with:payment', 'integer', 'min:1', 'max:366'],
            'payment.amount' => ['required_with:payment', 'numeric', 'min:0.01', 'max:999999999.99'],
            'payment.first_payment_date' => ['nullable', 'date'],
            'payment.next_payment_date' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.unique' => 'Bu telefon nömrəsi artıq qeydiyyatdadır.',
            'email.unique' => 'Bu e-poçt ünvanı artıq qeydiyyatdadır.',
            'password.min' => 'Şifrə ən azı 6 simvol olmalıdır.',
            'payment.period_days.required_with' => 'Ödəniş üçün gün sayı mütləqdir.',
            'payment.amount.required_with' => 'Ödəniş məbləği mütləqdir.',
        ];
    }
}
