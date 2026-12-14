<?php

namespace App\Support\Permisos;

use App\Models\User;

/**
 * Vista de trabajo por rol (selector flotante, para todos los usuarios con rol).
 *
 * Cada uno elige entre su rol y los de nivel igual o inferior que tenga habilitados (ver
 * VistasPorRol; cuenta el rol guardado, no los ajustes individuales de nivel). Se guarda en la sesión: se mantiene
 * al navegar y recargar, termina al cerrar sesión, y no toca roles ni permisos.
 *
 * Es SOLO visual: decide qué se muestra (menú, tarjetas, botones, importes) para trabajar con la
 * pantalla de ese rol, y nunca más de lo que la persona puede. Los permisos son siempre los reales: las rutas, los Gates y los servicios
 * que guardan datos no la consultan. Para autorizar se usa $usuario->can(); muestra() es
 * únicamente para armar pantallas.
 */
class VistaPreviaRol
{
    public const CLAVE = 'vista_previa_rol';

    /**
     * Rol cuya vista está usando, o null (la de su propio rol). Vale solo para la persona de esta
     * sesión, y se controla la jerarquía en cada pedido: si le bajaron el rol, deja de valer.
     */
    public static function de(?User $usuario): ?string
    {
        if ($usuario === null || ! request()->hasSession() || auth()->id() !== $usuario->id) {
            return null;
        }
        $rol = request()->session()->get(self::CLAVE);

        if (! is_string($rol) || $rol === Permisos::rol($usuario)) {
            return null;
        }
        // Se consulta muchas veces por pantalla: las opciones se leen una sola vez por pedido.
        $datos = request()->attributes;
        if (! $datos->has(self::CLAVE)) {
            $datos->set(self::CLAVE, self::elegibles($usuario));
        }

        return in_array($rol, $datos->get(self::CLAVE), true) ? $rol : null;
    }

    /** @return list<string> roles que puede elegir: el suyo y los inferiores habilitados (vacío sin rol) */
    public static function elegibles(User $usuario): array
    {
        $propio = Permisos::rol($usuario);

        return $propio === null ? [] : VistasPorRol::de($propio);
    }

    /**
     * Qué controles flotantes se muestran. Es solo de interfaz: ocultarlos no cambia permisos ni funciones.
     *
     * @return array{programador: bool, selector: bool}
     */
    public static function botones(User $usuario): array
    {
        $preferencias = (array) $usuario->preferencias;

        return [
            'programador' => Permisos::rol($usuario) === 'admin_programador' && (bool) ($preferencias['boton_programador'] ?? false),
            'selector' => (bool) ($preferencias['selector_roles'] ?? false),
        ];
    }

    /**
     * @param  list<string>  $elegibles
     */
    private static function estandar(string $propio, array $elegibles): ?string
    {
        $otras = array_values(array_filter($elegibles, fn (string $r) => $r !== $propio));
        usort($otras, fn (string $a, string $b) => Jerarquia::nivelDeRol($b) <=> Jerarquia::nivelDeRol($a));

        return $otras[0] ?? null;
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

    /** ¿Se muestra en pantalla? La capacidad real y, con una vista elegida, que ese rol también la tenga. */
    public static function muestra(?User $usuario, string $capacidad): bool
    {
        if ($usuario === null || ! $usuario->can($capacidad)) {
            return false;
        }
        $vista = self::de($usuario);

        return $vista === null || self::permite($vista, $capacidad);
    }

    /** @return list<string> capacidades que se muestran: las reales y, con una vista elegida, solo las que ese rol también tiene */
    public static function visibles(User $usuario): array
    {
        $reales = $usuario->esSuperadmin() ? array_keys(Permisos::CAPACIDADES) : Permisos::capacidades($usuario);
        $vista = self::de($usuario);

        return $vista === null ? $reales : array_values(array_intersect($reales, self::capacidadesDe($vista)));
    }

    /**
     * Datos del selector para la interfaz, o null si la persona no tiene rol.
     *
     * «estandar» es la vista de nivel más alto distinta de la propia (a la que lleva el botón de Programador al apagarse), o null.
     *
     * «botones»: cuáles de los dos controles flotantes eligió ver la persona (Preferencias; ambos ocultos por defecto).
     *
     * @return array{propio: string, activa: string, estandar: ?string, botones: array{programador: bool, selector: bool}, roles: list<array{valor: string, texto: string, descripcion: string}>}|null
     */
    public static function paraFrontend(User $usuario): ?array
    {
        $propio = Permisos::rol($usuario);

        return $propio === null ? null : [
            'propio' => $propio,
            'activa' => self::de($usuario) ?? $propio,
            'botones' => self::botones($usuario),
            'estandar' => self::estandar($propio, self::elegibles($usuario)),
            'roles' => array_map(fn (string $r) => ['valor' => $r, 'texto' => Permisos::ROLES[$r][0], 'descripcion' => Permisos::ROLES[$r][1]], self::elegibles($usuario)),
        ];
    }
}
