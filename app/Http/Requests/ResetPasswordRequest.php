<?php

namespace App\Http\Requests;

use App\Support\Permisos\ReglasContrasena;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Restablecer contraseña (o elegirla desde una invitación). Etapa 16A:
 * - mismas reglas que tenía el registro (ReglasContrasena), nunca más débiles;
 * - el email ya no se valida contra la tabla users: si no existe, el broker responde
 *   "enlace inválido" igual que con un token vencido, sin revelar qué cuentas existen.
 */
class ResetPasswordRequest extends FormRequest
{
    public function messages(): array
    {
        return [
            'token.required' => 'El enlace no es válido. Pedí uno nuevo.',
            'email.required' => 'El enlace no es válido. Pedí uno nuevo.',
            'email.email' => 'El enlace no es válido. Pedí uno nuevo.',
        ] + ReglasContrasena::mensajes();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ReglasContrasena::reglas(),
        ];
    }
}
