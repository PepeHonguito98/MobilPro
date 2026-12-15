<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Support\Esquema\P01Complemento;

/**
 * Navegación del inventario por clasificación comercial:
 * Repuestos · Equipos · Insumos · Accesorios · Otros.
 *
 * - Repuestos, Insumos, Accesorios y Otros son categorías de articulos_inventario
 *   (ArticuloInventario::CLASIFICACIONES); Repuestos agrupa módulos, glass, baterías,
 *   subplacas y tapas.
 * - Equipos son los equipos a la venta (equipos_venta), en su propia página.
 * Los artículos inactivos no se cuentan (el listado tampoco los muestra).
 * Solo lee: cuenta registros, no cambia ninguno.
 */
class ClasificacionInventario
{
    /** Orden de la barra (Equipos va segundo, después de Repuestos). */
    public const ORDEN = ['repuestos', 'equipos', 'insumos', 'accesorios', 'otros'];

    /**
     * @return list<array{clave: string, texto: string, cantidad: int}>
     */
    public static function resumen(): array
    {
        // Sin la migración del complemento P01 todos los artículos son módulos (repuestos).
        $porCategoria = P01Complemento::migrada()
            ? ArticuloInventario::query()->where('activo', true)->selectRaw('categoria, COUNT(*) AS total')->groupBy('categoria')->pluck('total', 'categoria')->all()
            : ['modulo' => ArticuloInventario::query()->where('activo', true)->count()];

        $cantidades = ['equipos' => EquipoVenta::query()->count()];
        foreach (array_keys(ArticuloInventario::CLASIFICACIONES) as $clave) {
            $cantidades[$clave] = 0;
        }
        foreach ($porCategoria as $categoria => $total) {
            $cantidades[ArticuloInventario::clasificacionDe((string) $categoria)] += (int) $total;
        }

        return array_map(fn (string $clave) => [
            'clave' => $clave,
            'texto' => $clave === 'equipos' ? 'Equipos' : ArticuloInventario::CLASIFICACIONES[$clave]['texto'],
            'cantidad' => $cantidades[$clave],
        ], self::ORDEN);
    }

    /** Clasificación pedida en la URL (las de articulos_inventario; «repuestos» por defecto). */
    public static function resolver(?string $pedida, string $categoria = ''): string
    {
        if ($categoria !== '') {
            return ArticuloInventario::clasificacionDe($categoria);
        }

        return array_key_exists((string) $pedida, ArticuloInventario::CLASIFICACIONES) ? (string) $pedida : 'repuestos';
    }
}
