<?php

namespace App\Support\Permisos;

use Illuminate\Validation\Rules\Password;

/**
 * Reglas de contraseña de MobilPro (etapa 16A). Son las que usaba el registro y ahora
 * valen igual para restablecer la contraseña, elegirla desde una invitación y cambiarla
 * en "Cambiar contraseña": ninguna vía acepta una contraseña más débil.
 *
 * Al menos 8 caracteres, mayúscula y minúscula, número, símbolo, y que no figure en
 * filtraciones conocidas (consulta anónima por prefijo del hash a Have I Been Pwned).
 */
final class ReglasContrasena
{
    /** @return array<int, mixed> */
    public static function reglas(): array
    {
        return ['required', 'string', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()->uncompromised()];
    }

    /** @return array<string, string> mensajes para el campo $campo */
    public static function mensajes(string $campo = 'password'): array
    {
        return [
            "{$campo}.required" => 'Ingresá una contraseña.',
            "{$campo}.min" => 'La contraseña debe tener al menos :min caracteres.',
            "{$campo}.confirmed" => 'Las contraseñas no coinciden.',
            "{$campo}.mixed" => 'La contraseña debe tener al menos una mayúscula y una minúscula.',
            "{$campo}.numbers" => 'La contraseña debe tener al menos un número.',
            "{$campo}.symbols" => 'La contraseña debe tener al menos un símbolo.',
            "{$campo}.uncompromised" => 'Esa contraseña apareció en una filtración de datos conocida. Elegí otra.',
        ];
    }
}
