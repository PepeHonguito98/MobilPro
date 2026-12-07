<?php

namespace App\Support\Preferencias;

use App\Models\User;

/**
 * Etapa 20: modo simple o avanzado, por usuario (users.preferencias["modo"]).
 *
 * - Simple: cada pantalla muestra lo esencial para el trabajo diario.
 * - Avanzado: además, filtros finos, libros contables completos, historiales y gráficos.
 *
 * Es solo una preferencia de presentación: NUNCA cambia permisos. Lo que una persona puede
 * hacer lo decide su rol (Laravel controla cada ruta igual en los dos modos), y en modo simple
 * nada queda inaccesible por URL. Predeterminado: avanzado (como se veía todo antes).
 */
final class ModoVista
{
    public const MODOS = ['simple' => 'Simple', 'avanzado' => 'Avanzado'];

    public const PREDETERMINADO = 'avanzado';

    public static function de(?User $usuario): string
    {
        $modo = $usuario?->preferencias['modo'] ?? null;

        return is_string($modo) && array_key_exists($modo, self::MODOS) ? $modo : self::PREDETERMINADO;
    }

    public static function guardar(User $usuario, string $modo): void
    {
        if (! array_key_exists($modo, self::MODOS)) {
            throw new \InvalidArgumentException("Modo desconocido: {$modo}");
        }
        // forceFill: "preferencias" no es asignable en masa desde formularios de perfil.
        $usuario->forceFill(['preferencias' => array_merge((array) $usuario->preferencias, ['modo' => $modo])])->save();
    }
}
