<?php

namespace App\Http\Requests;

use App\Support\Permisos\ReglasContrasena;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Cambiar la contraseña desde "Cambiar contraseña". Etapa 16A: mismas reglas que el
 * restablecimiento y la invitación (antes alcanzaba con 8 caracteres).
 */
class UpdatePasswordRequest extends FormRequest
{
    public function messages(): array
    {
        return [
            'current_password.required' => 'Ingresá tu contraseña actual.',
            'current_password.current_password' => 'La contraseña actual es incorrecta.',
        ] + ReglasContrasena::mensajes();
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'current_password'],
            'password' => ReglasContrasena::reglas(),
        ];
    }
}
