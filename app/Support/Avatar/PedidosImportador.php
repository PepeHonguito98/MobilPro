<?php

namespace App\Support\Avatar;

use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\InventarioMovimiento;
use App\Models\PedidoImportador;
use App\Support\Demo\Entorno;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;

/**
 * MODO AVATAR sobre los pedidos a importadores. «Corregir» deshace lo que llegó y lo cancelado (el stock sale con un
 * movimiento que revierte el ingreso; «En camino» vuelve a sumar lo pendiente) y el pedido vuelve a «Enviado».
 * «Eliminar» deshace lo mismo, resta de «En camino» lo que el pedido había sumado y lo borra. Los movimientos de stock no
 * se borran: se revierten.
 */
final class PedidosImportador
{
    public const MODULO = 'pedido_importador';

    public static function reabrir(PedidoImportador $pedido, Intervencion $i): void
    {
        DB::transaction(function () use ($pedido, $i) {
            $p = PedidoImportador::query()->lockForUpdate()->findOrFail($pedido->id);
            $antes = self::describir($p);
            self::revertirLlegadas($p, $i);
            foreach ($p->items()->get() as $item) {
                // Vuelve a estar todo pendiente: «En camino» recupera lo que se había restado.
                if ($item->articulo_inventario_id !== null) {
                    $suma = $item->cantidad - $item->en_camino;
                    if ($suma > 0) {
                        ArticuloInventario::query()->whereKey($item->articulo_inventario_id)->increment('en_camino', $suma);
                    }
                    $item->en_camino = $item->cantidad;
                }
                $item->recibida = 0;
                $item->cancelada = 0;
                $item->save();
            }
            $p->update(['estado' => 'enviado', 'motivo_cancelacion' => null]);
            self::registrar('pedido_importador_reabrir', $p, $antes, 'Vuelve a «Enviado»: lo que llegó salió del stock', $i);
        });
    }

    public static function eliminar(PedidoImportador $pedido, Intervencion $i): void
    {
        DB::transaction(function () use ($pedido, $i) {
            $p = PedidoImportador::query()->lockForUpdate()->findOrFail($pedido->id);
            $antes = self::describir($p);
            self::revertirLlegadas($p, $i);
            foreach ($p->items()->whereNotNull('articulo_inventario_id')->where('en_camino', '>', 0)->get() as $item) {
                $articulo = ArticuloInventario::query()->lockForUpdate()->findOrFail($item->articulo_inventario_id);
                $resta = min($item->en_camino, (int) $articulo->en_camino);
                if ($resta > 0) {
                    $articulo->decrement('en_camino', $resta);
                }
            }
            $p->delete(); // los renglones, en cascada
            self::registrar('pedido_importador_eliminar', $p, $antes, 'Eliminado', $i);
        });
    }

    /** Saca del stock, por artículo, el saldo que entró con este pedido (descontando lo ya revertido). */
    private static function revertirLlegadas(PedidoImportador $p, Intervencion $i): void
    {
        $movimientos = InventarioMovimiento::query()->where('origen_type', $p->getMorphClass())->where('origen_id', $p->id)->orderBy('id')->get();
        foreach ($movimientos->groupBy('inventariable_id') as $articulo => $suyos) {
            $unidades = (int) $suyos->sum('cantidad');
            if ($unidades !== 0) {
                Stock::mover(ArticuloInventario::query()->findOrFail($articulo), -$unidades, 'ajuste_manual', $p, $i->usuario,
                    mb_substr("Reversión del pedido a importador n.º {$p->id}: {$i->motivo}", 0, 255), 'motivo', deshace: $suyos->where('cantidad', '>', 0));
            }
        }
    }

    private static function describir(PedidoImportador $p): string
    {
        $items = $p->items()->get();

        return (PedidoImportador::ESTADOS[$p->estado] ?? $p->estado)." · {$items->count()} renglones, {$items->sum('cantidad')} pedidas, {$items->sum('recibida')} llegaron";
    }

    private static function registrar(string $operacion, PedidoImportador $p, string $antes, string $nuevo, Intervencion $i): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $p->id, 'referencia' => "Pedido a importador n.º {$p->id}", 'operacion' => $operacion, 'entidad' => self::MODULO,
            'registro_id' => $p->id, 'campo' => 'Pedido a importador', 'anterior' => ['texto' => $antes], 'nuevo' => ['texto' => $nuevo],
            'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
