<?php

namespace App\Support\Permisos;

use App\Models\User;

/**
 * Vista previa de roles (panel flotante del programador).
 *
 * Solo el superadministrador (Permisos::esSuperadmin) puede activarla. Se guarda en la sesión,
 * así que termina al cerrar sesión, y no toca roles, permisos ni otros registros.
 *
 * Mientras está activa, el programador conserva su identidad, pero sus capacidades quedan
 * RESTRINGIDAS a las del rol elegido: la interfaz muestra lo que vería ese rol y Laravel rechaza
 * lo que ese rol no puede hacer. Nunca agrega permisos (un usuario común no puede activarla).
 */
class VistaPreviaRol
{
    public const CLAVE = 'vista_previa_rol';

    /** Rol en vista previa para este usuario, o null (sin vista previa, sin sesión o no es el programador). */
    public static function de(?User $usuario): ?string
    {
        if ($usuario === null || ! request()->hasSession() || ! Permisos::esSuperadmin($usuario)) {
            return null;
        }
        $rol = request()->session()->get(self::CLAVE);

        return is_string($rol) && isset(Permisos::ROLES[$rol]) ? $rol : null;
    }

    /** @return list<string> capacidades del rol (sin permisos individuales de nadie) */
    public static function capacidadesDe(string $rol): array
    {
        $delRol = Permisos::ROLES[$rol][2];

        return $delRol === '*' ? array_keys(Permisos::CAPACIDADES) : array_values($delRol);
    }

    public static function permite(string $rol, string $capacidad): bool
    {
        return in_array($capacidad, self::capacidadesDe($rol), true);
    }

    /** @return list<array{valor: string, texto: string, descripcion: string}> roles configurados en el sistema */
    public static function opciones(): array
    {
        return collect(Permisos::ROLES)->map(fn ($r, $clave) => ['valor' => $clave, 'texto' => $r[0], 'descripcion' => $r[1]])->values()->all();
    }
}
