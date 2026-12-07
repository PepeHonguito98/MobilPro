<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Etapa 16A: sin la regla "exists:users,email", que revelaba si un correo tenía cuenta.
 */
class ForgotPasswordRequest extends FormRequest
{
    public function messages(): array
    {
        return [
            'email.required' => 'Ingresá tu email.',
            'email.email' => 'Ingresá un email válido (por ejemplo, nombre@dominio.com).',
        ];
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
        ];
    }
}
