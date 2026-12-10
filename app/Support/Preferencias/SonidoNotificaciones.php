<?php

namespace App\Support\Preferencias;

use App\Models\User;

/**
 * Sonido de las notificaciones, por usuario (users.preferencias["sonido"]). Solo decide si suena
 * y a qué volumen en los equipos de esa persona: las notificaciones le llegan igual.
 */
final class SonidoNotificaciones
{
    public const VOLUMEN = 70;

    /** @return array{activo: bool, volumen: int} */
    public static function de(?User $usuario): array
    {
        $guardado = (array) ($usuario?->preferencias['sonido'] ?? []);

        return [
            'activo' => (bool) ($guardado['activo'] ?? true),
            'volumen' => max(0, min(100, (int) ($guardado['volumen'] ?? self::VOLUMEN))),
        ];
    }

    public static function guardar(User $usuario, bool $activo, int $volumen): void
    {
        // forceFill: "preferencias" no es asignable en masa desde formularios de perfil.
        $usuario->forceFill(['preferencias' => array_merge((array) $usuario->preferencias, ['sonido' => ['activo' => $activo, 'volumen' => $volumen]])])->save();
    }
}
