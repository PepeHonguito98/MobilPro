<?php

namespace App\Support\Inventario;

use App\Models\User;
use App\Support\Demo\BarreraReal;

/**
 * Cantidad de artículos por página del listado de inventario (/panel/inventario).
 *
 * - Predeterminado: 50.
 * - Si el usuario elige otra cantidad en el selector "Mostrar", se guarda en
 *   users.preferencias["inventario"]["por_pagina"] y se respeta en próximas visitas.
 * - Solo cambia la preferencia del usuario: nunca toca artículos ni otros datos.
 */
class PaginacionInventario
{
    public const OPCIONES = [10, 25, 50, 100];

    public const PREDETERMINADA = 50;

    /**
     * Cantidad a usar: la de la URL si es válida (y se guarda si cambió),
     * si no la guardada por el usuario, y si no hay ninguna, 50.
     */
    public static function resolver(?User $usuario, mixed $pedida): int
    {
        $guardada = self::guardada($usuario);

        if (in_array((int) $pedida, self::OPCIONES, true)) {
            $pedida = (int) $pedida;
            // Solo se guarda si cambia lo que el usuario ve (pedir 50 sin preferencia no guarda nada).
            if ($usuario && $pedida !== ($guardada ?? self::PREDETERMINADA)) {
                self::guardar($usuario, $pedida);
            }

            return $pedida;
        }

        return $guardada ?? self::PREDETERMINADA;
    }

    public static function guardada(?User $usuario): ?int
    {
        $valor = $usuario?->preferencias['inventario']['por_pagina'] ?? null;

        return in_array($valor, self::OPCIONES, true) ? $valor : null;
    }

    private static function guardar(User $usuario, int $porPagina): void
    {
        $preferencias = $usuario->preferencias ?? [];
        $preferencias['inventario']['por_pagina'] = $porPagina;

        // forceFill: "preferencias" no es asignable en masa desde formularios de perfil.
        // Se guarda al abrir el listado, que en DEMO corre con la barrera puesta.
        BarreraReal::salvo(fn () => $usuario->forceFill(['preferencias' => $preferencias])->save());
    }
}
