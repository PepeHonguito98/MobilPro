<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\StockProveedores;
use Illuminate\Support\Facades\DB;

/**
 * Stock por proveedor desde la ficha del artículo (decisión del propietario, enero de 2027): en la ficha se escribe cuántas
 * unidades hay de cada proveedor y el total es la suma; fuera de la ficha el total se sigue cambiando como siempre.
 *
 * Cada renglón que cambia es un «Ajuste manual» de ese proveedor (Stock::mover con el proveedor elegido): queda en el
 * historial con su reparto. Primero las bajas y después las altas. Los renglones que no llegan no se tocan.
 */
final class StockPorProveedorFicha
{
    /**
     * Renglones para mostrar en la ficha: cada proveedor del artículo (aunque tenga 0), los demás que todavía tengan
     * unidades y «Sin proveedor». null sin la migración (la ficha edita solo el total).
     *
     * @return list<array{proveedor_id: ?int, nombre: string, cantidad: int}>|null
     */
    public static function renglones(ArticuloInventario $articulo): ?array
    {
        if (! StockProveedores::migrada()) {
            return null;
        }
        $stock = Stock::porProveedor($articulo->id, (int) $articulo->stock);
        $filas = [];
        foreach ($articulo->proveedores as $p) {
            $filas['p'.$p->id] = ['proveedor_id' => (int) $p->id, 'nombre' => $p->nombre, 'cantidad' => $stock['p'.$p->id] ?? 0];
        }
        $otros = collect($stock)->filter(fn (int $n, string $clave) => $n > 0 && ! isset($filas[$clave]) && $clave !== 'sin')
            ->keys()->map(fn (string $clave) => Stock::proveedorDeClave($clave));
        $nombres = $otros->isEmpty() ? collect() : DB::table('proveedores')->whereIn('id', $otros)->pluck('nombre', 'id');
        foreach ($otros as $id) {
            $filas['p'.$id] = ['proveedor_id' => $id, 'nombre' => (string) ($nombres[$id] ?? 'Proveedor borrado'), 'cantidad' => $stock['p'.$id]];
        }
        $filas['sin'] = ['proveedor_id' => null, 'nombre' => 'Sin proveedor', 'cantidad' => $stock['sin'] ?? 0];

        return array_values($filas);
    }

    /**
     * Deja cada renglón con la cantidad escrita. Devuelve si cambió algo.
     *
     * @param  list<array{proveedor_id: ?int, cantidad: int}>  $renglones
     */
    public static function ajustar(ArticuloInventario $articulo, array $renglones, User $usuario): bool
    {
        if (! StockProveedores::migrada()) {
            return false;
        }

        return DB::transaction(function () use ($articulo, $renglones, $usuario) {
            $art = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            $actual = Stock::porProveedor($art->id, (int) $art->stock);
            $cambios = [];
            foreach ($renglones as $i => $r) {
                $id = isset($r['proveedor_id']) ? (int) $r['proveedor_id'] : null;
                $diferencia = (int) $r['cantidad'] - ($actual[$id === null ? 'sin' : 'p'.$id] ?? 0);
                if ($diferencia !== 0) {
                    $cambios[] = [$i, $id, $diferencia];
                }
            }
            if ($cambios === []) {
                return false;
            }
            // Bajas primero: así el total nunca queda por debajo de cero a mitad de camino.
            usort($cambios, fn (array $a, array $b) => $a[2] <=> $b[2]);
            $nombre = NombreArticulo::para($art)['texto'];
            foreach ($cambios as [$i, $id, $diferencia]) {
                $deQuien = $id === null ? 'sin proveedor' : 'de '.(DB::table('proveedores')->where('id', $id)->value('nombre') ?? 'un proveedor');
                Stock::mover($art, $diferencia, 'ajuste_manual', null, $usuario, "Stock {$deQuien} desde la ficha", "stock_proveedores.{$i}.cantidad", $id);
            }
            RegistroActividad::registrar('inventario', 'stock_por_proveedor', 'info', "Stock por proveedor de {$nombre} cambiado desde la ficha",
                ['usuario' => $usuario, 'sujeto' => $art]);

            return true;
        });
    }
}
