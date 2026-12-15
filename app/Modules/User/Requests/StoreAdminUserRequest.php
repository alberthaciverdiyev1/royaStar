<?php

namespace App\Modules\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAdminUserRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'surname' => ['nullable', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', 'unique:users,phone'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'type' => ['required', 'in:student,admin'],
            'is_approved' => ['sometimes', 'boolean'],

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
        ];
    }
}
