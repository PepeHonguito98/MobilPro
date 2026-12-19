<?php

namespace App\Support\Avatar;

use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\InventarioMovimiento;
use App\Models\RecuentoStock;
use App\Models\RecuentoStockItem;
use App\Support\Demo\Entorno;
use App\Support\Inventario\Recuentos as RecuentosStock;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * MODO AVATAR sobre los recuentos de stock: deshacer un conteo (el artículo vuelve a estar pendiente) o eliminar un
 * recuento entero. Los ajustes de stock no se borran: se revierten con un movimiento «recuento» de signo contrario.
 * Cada acción queda en el historial de intervenciones con su motivo.
 */
final class Recuentos
{
    public const MODULO = 'recuento';

    public static function deshacerConteo(RecuentoStockItem $item, Intervencion $i): void
    {
        DB::transaction(function () use ($item, $i) {
            $c = RecuentoStockItem::query()->with('recuento')->lockForUpdate()->findOrFail($item->id);
            $nombre = self::revertir($c, $i);
            self::registrar($i, 'conteo_deshacer', $c->recuento, Str::limit($nombre, 190, ''),
                "Contado {$c->cantidad_contada} (sistema {$c->stock_sistema})", 'Deshecho: vuelve a estar sin contar');
        });
    }

    /** @return int conteos deshechos */
    public static function eliminar(RecuentoStock $recuento, Intervencion $i): int
    {
        return DB::transaction(function () use ($recuento, $i) {
            $r = RecuentoStock::query()->lockForUpdate()->findOrFail($recuento->id);
            $items = $r->items()->lockForUpdate()->get();
            foreach ($items as $c) {
                self::revertir($c, $i);
            }
            DB::table('recuentos_stock')->where('id', $r->id)->delete();
            self::registrar($i, 'recuento_eliminar', $r, 'Recuento de '.RecuentosStock::nombre($r->categoria),
                ($r->estado === 'abierto' ? 'Abierto' : 'Cerrado')." con {$items->count()} conteos", 'Eliminado (ajustes de stock revertidos)');

            return $items->count();
        });
    }

    /** Revierte el ajuste del conteo (si lo hubo) y lo borra. Devuelve el nombre del artículo. */
    private static function revertir(RecuentoStockItem $c, Intervencion $i): string
    {
        $articulo = ArticuloInventario::query()->find($c->articulo_inventario_id);
        $nombre = $articulo ? Stock::nombre($articulo) : 'Artículo eliminado';
        if ($articulo && $c->diferencia !== 0 && $c->movimiento_id !== null) {
            Stock::mover($articulo, -$c->diferencia, 'recuento', $c->recuento, $i->usuario, 'MODO AVATAR: se deshace el conteo ('.Str::limit($i->motivo, 150).')', 'recuento',
                deshace: InventarioMovimiento::query()->whereKey($c->movimiento_id)->get());
        }
        DB::table('recuento_stock_items')->where('id', $c->id)->delete();

        return $nombre;
    }

    private static function registrar(Intervencion $i, string $operacion, RecuentoStock $r, string $campo, string $anterior, string $nuevo): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $r->id, 'referencia' => Str::limit('Recuento '.RecuentosStock::nombre($r->categoria), 30, ''), 'operacion' => $operacion,
            'entidad' => self::MODULO, 'registro_id' => $r->id, 'campo' => $campo, 'anterior' => ['texto' => $anterior], 'nuevo' => ['texto' => $nuevo],
            'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
