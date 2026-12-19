<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\StockProveedores;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Renglones por proveedor de los artículos de un listado: stock, precio de venta y costo de cada proveedor, para el
 * desplegable de precios del inventario y el selector de la venta. Sin la migración no hay renglones (lista vacía).
 *
 * - Un renglón por proveedor vinculado al artículo, el preferido (principal) primero.
 * - «Sin proveedor» (id null) solo si tiene stock.
 * - Lo que todavía no está repartido cuenta para el principal (como Stock::porProveedor).
 * - Precio y costo solo para quien puede verlos (null = no se envían).
 */
final class PreciosProveedor
{
    /**
     * @param  Collection<int, ArticuloInventario>  $articulos  con la relación «proveedores» cargada
     * @param  array<int, array<int, array{moneda: string, precio: string, pesos: ?string}>>|null  $costos  CostosProveedor::porProveedor (null = sin «inventario.costos»)
     * @return array<int, list<array{id: ?int, nombre: string, preferido: bool, stock: int, precio?: ?string, costo?: ?array{moneda: string, precio: string, pesos: ?string}}>>
     */
    public static function de(Collection $articulos, bool $verPrecios, ?array $costos): array
    {
        if (! StockProveedores::migrada() || $articulos->isEmpty()) {
            return [];
        }
        $renglones = DB::table('stock_proveedor')->whereIn('articulo_inventario_id', $articulos->pluck('id'))->get(['articulo_inventario_id', 'proveedor_id', 'cantidad'])
            ->groupBy('articulo_inventario_id');

        $resultado = [];
        foreach ($articulos as $a) {
            $stock = [];
            foreach ($renglones->get($a->id, collect()) as $r) {
                $stock[$r->proveedor_id === null ? 0 : (int) $r->proveedor_id] = (int) $r->cantidad;
            }
            $vinculados = $a->proveedores->sortByDesc(fn ($p) => (bool) $p->pivot->preferido)->values();
            $principal = $vinculados->first(fn ($p) => (bool) $p->pivot->preferido) ?? ($vinculados->count() === 1 ? $vinculados->first() : null);
            // Lo no repartido es del principal.
            $falta = (int) $a->stock - array_sum($stock);
            if ($falta > 0) {
                $clave = $principal?->id ?? 0;
                $stock[$clave] = ($stock[$clave] ?? 0) + $falta;
            }

            $filas = [];
            foreach ($vinculados as $p) {
                $filas[] = [
                    'id' => (int) $p->id,
                    'nombre' => $p->nombre,
                    'preferido' => $principal !== null && $principal->id === $p->id,
                    'stock' => $stock[$p->id] ?? 0,
                    ...($verPrecios ? ['precio' => self::precio($a, $p, $principal?->id)] : []),
                    ...($costos !== null ? ['costo' => $costos[$a->id][$p->id] ?? null] : []),
                ];
            }
            if (($stock[0] ?? 0) > 0) {
                $filas[] = ['id' => null, 'nombre' => 'Sin proveedor', 'preferido' => $principal === null, 'stock' => $stock[0],
                    ...($verPrecios ? ['precio' => Dinero::normalizar((string) $a->getRawOriginal('precio_venta'))] : []),
                    ...($costos !== null ? ['costo' => null] : [])];
            }
            $resultado[$a->id] = $filas;
        }

        return $resultado;
    }

    /** Precio con ese proveedor: el suyo; si no tiene y es el principal, el del artículo. */
    private static function precio(ArticuloInventario $a, object $p, ?int $principal): ?string
    {
        $propio = $p->pivot->precio_venta ?? null;
        if ($propio !== null) {
            return Dinero::normalizar((string) $propio);
        }

        return $principal === (int) $p->id ? Dinero::normalizar((string) $a->getRawOriginal('precio_venta')) : null;
    }
}
