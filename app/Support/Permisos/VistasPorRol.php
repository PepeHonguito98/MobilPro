<?php

namespace App\Support\Permisos;

use App\Models\Ajuste;

/**
 * Qué vistas de trabajo puede elegir cada rol (Administración → Usuarios → Configuración de roles).
 *
 * Solo quita opciones del selector: cada rol conserva siempre la suya, nunca se ofrece una de
 * nivel superior (Jerarquia::NIVELES) y el programador tiene todas. No interviene en ningún permiso.
 *
 * Se guarda en Ajuste «vistas_roles» (base real, sin migración): rol => vistas habilitadas.
 * Un rol que no está guardado tiene habilitadas todas las que su nivel permite.
 */
final class VistasPorRol
{
    public const AJUSTE = 'vistas_roles';

    /** @return list<string> vistas que el nivel del rol permite, además de la propia */
    public static function inferiores(string $rol): array
    {
        $nivel = Jerarquia::nivelDeRol($rol);

        return array_values(array_filter(array_keys(Permisos::ROLES), fn (string $r) => $r !== $rol && Jerarquia::nivelDeRol($r) <= $nivel));
    }

    /** @return list<string> roles con algo para configurar (todos menos el programador y los que solo tienen su vista) */
    public static function configurables(): array
    {
        return array_values(array_filter(array_keys(Permisos::ROLES), fn (string $r) => $r !== 'admin_programador' && self::inferiores($r) !== []));
    }

    /** @return array<string, list<string>> */
    public static function configuracion(): array
    {
        $guardado = self::guardado();

        return collect(self::configurables())->mapWithKeys(fn (string $r) => [$r => self::filtrar($r, $guardado)])->all();
    }

    /** @return list<string> vistas que ese rol puede elegir, incluida la propia */
    public static function de(string $rol): array
    {
        $vistas = in_array($rol, self::configurables(), true) ? self::filtrar($rol, self::guardado()) : self::inferiores($rol);

        return array_values(array_filter(array_keys(Permisos::ROLES), fn (string $r) => $r === $rol || in_array($r, $vistas, true)));
    }

    /**
     * @param  array<string, mixed>  $guardado
     * @return list<string>
     */
    private static function filtrar(string $rol, array $guardado): array
    {
        $posibles = self::inferiores($rol);

        return is_array($guardado[$rol] ?? null) ? array_values(array_intersect($posibles, $guardado[$rol])) : $posibles;
    }

    /** @return array<string, mixed> */
    private static function guardado(): array
    {
        return (array) Ajuste::leer(self::AJUSTE, []);
    }
}
