<?php

namespace App\Support\Preferencias;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Base de las preferencias "vista compacta / extendida + columnas de la tabla" de una
 * pantalla, por usuario. Cada pantalla define CLAVE, COLUMNAS y OBLIGATORIA.
 *
 * Se guardan en users.preferencias["vistas"][CLAVE] y users.preferencias["columnas"][CLAVE].
 * Solo cambian la vista: nunca tocan datos de la pantalla.
 */
abstract class PreferenciasVista
{
    public const CLAVE = '';

    public const VISTAS = ['compacta', 'extendida'];

    public const VISTA_PREDETERMINADA = 'compacta';

    /** Clave => título, en el orden de la tabla extendida. */
    public const COLUMNAS = [];

    public const OBLIGATORIA = '';

    /** Visibles si el usuario todavía no eligió (null = todas). */
    public const PREDETERMINADAS = null;

    public static function vista(?User $usuario): string
    {
        $vista = $usuario?->preferencias['vistas'][static::CLAVE] ?? null;

        return in_array($vista, static::VISTAS, true) ? $vista : static::VISTA_PREDETERMINADA;
    }

    /** @return list<string> */
    public static function columnas(?User $usuario): array
    {
        $guardadas = $usuario?->preferencias['columnas'][static::CLAVE] ?? null;

        return is_array($guardadas) ? static::limpiar($guardadas) : (static::PREDETERMINADAS ?? array_keys(static::COLUMNAS));
    }

    /** Guarda lo que llegue (vista, columnas o ambas). */
    public static function guardar(User $usuario, ?string $vista, ?array $columnas): void
    {
        $preferencias = $usuario->preferencias ?? [];
        if ($vista !== null && in_array($vista, static::VISTAS, true)) {
            $preferencias['vistas'][static::CLAVE] = $vista;
        }
        if ($columnas !== null) {
            $preferencias['columnas'][static::CLAVE] = static::limpiar($columnas);
        }

        // forceFill: "preferencias" no es asignable en masa desde formularios de perfil.
        $usuario->forceFill(['preferencias' => $preferencias])->save();
    }

    /** Valida el pedido del menú del engranaje y lo guarda. */
    public static function desdePedido(Request $request): void
    {
        $datos = $request->validate([
            'vista' => ['sometimes', 'string', Rule::in(static::VISTAS)],
            'columnas' => ['sometimes', 'array'],
            'columnas.*' => ['string', Rule::in(array_keys(static::COLUMNAS))],
        ]);

        static::guardar($request->user(), $datos['vista'] ?? null, $datos['columnas'] ?? null);
    }

    /** Lo que recibe la página: vista y columnas (disponibles, obligatoria, visibles). */
    public static function paraPagina(?User $usuario): array
    {
        return [
            'vista' => static::vista($usuario),
            'columnas' => [
                'disponibles' => collect(static::COLUMNAS)->map(fn ($titulo, $clave) => ['clave' => $clave, 'titulo' => $titulo])->values(),
                'obligatoria' => static::OBLIGATORIA,
                'visibles' => static::columnas($usuario),
            ],
        ];
    }

    /**
     * Solo claves conocidas, sin repetir, en el orden de la tabla y con la obligatoria.
     *
     * @return list<string>
     */
    public static function limpiar(array $columnas): array
    {
        $columnas = [...$columnas, static::OBLIGATORIA];

        return array_values(array_filter(array_keys(static::COLUMNAS), fn ($c) => in_array($c, $columnas, true)));
    }
}
