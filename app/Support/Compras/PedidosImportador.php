<?php

namespace App\Support\Compras;

use App\Models\ArticuloInventario;
use App\Models\PedidoImportador;
use App\Models\PedidoImportadorItem;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\StockProveedores;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pedidos a importadores. Distintos de las órdenes de compra (salir a comprar): el pedido se manda a un proveedor y la
 * mercadería llega días después, a veces en partes.
 *
 * Decisiones del propietario:
 * - No toca la deuda: la compra y los pagos se cargan en Proveedores. El costo del renglón es solo informativo.
 * - «En camino» se lleva solo: al pedir se suma a cada artículo; al llegar o cancelar se resta lo mismo que se sumó
 *   (lo cargado a mano en la ficha se respeta).
 * - Un renglón puede pedirse como texto: al llegar se elige el artículo o se crea con el alta rápida.
 *
 * Al llegar, el stock entra con Stock::mover («Ingreso de mercadería», en el renglón de ese proveedor). Todo en
 * transacción y con el pedido bloqueado.
 */
final class PedidosImportador
{
    /**
     * @param  array{proveedor_id: int, fecha?: ?string, nota?: ?string, items: list<array{articulo_id?: ?int, descripcion?: ?string, cantidad: int, costo?: ?string}>}  $d
     */
    public static function crear(array $d, User $u): PedidoImportador
    {
        return DB::transaction(function () use ($d, $u) {
            $proveedor = Proveedor::query()->findOrFail($d['proveedor_id']);
            $pedido = PedidoImportador::create(['proveedor_id' => $proveedor->id, 'user_id' => $u->id, 'estado' => 'enviado',
                'fecha' => $d['fecha'] ?? now(CuentaCorriente::ZONA)->format('Y-m-d'), 'nota' => self::texto($d['nota'] ?? null)]);
            foreach ($d['items'] as $i) {
                $articulo = empty($i['articulo_id']) ? null : ArticuloInventario::query()->lockForUpdate()->find($i['articulo_id']);
                $descripcion = self::texto($i['descripcion'] ?? null) ?? ($articulo ? Stock::nombre($articulo) : null);
                if ($descripcion === null) {
                    throw ValidationException::withMessages(['items' => 'Cada renglón necesita un artículo o una descripción.']);
                }
                $cantidad = (int) $i['cantidad'];
                $pedido->items()->create(['articulo_inventario_id' => $articulo?->id, 'descripcion' => mb_substr($descripcion, 0, 255), 'cantidad' => $cantidad,
                    'costo' => self::costo($i['costo'] ?? null), 'en_camino' => $articulo ? $cantidad : 0]);
                $articulo?->increment('en_camino', $cantidad);
            }
            RegistroActividad::registrar('compras', 'pedido_importador', 'info', "Pedido a importador n.º {$pedido->id} a {$proveedor->nombre}",
                ['usuario' => $u, 'sujeto' => $pedido, 'descripcion' => $pedido->items()->count().' renglones']);

            return $pedido;
        });
    }

    /**
     * Carga lo que llegó: por renglón, cuántas unidades y (si se pidió como texto) el artículo.
     *
     * @param  array<int, array{cantidad: int, articulo_id?: ?int}>  $llegadas  id del renglón => lo que llegó
     */
    public static function recibir(PedidoImportador $pedido, array $llegadas, User $u): PedidoImportador
    {
        return DB::transaction(function () use ($pedido, $llegadas, $u) {
            $p = self::bloquear($pedido);
            $total = 0;
            foreach ($p->items as $item) {
                $cantidad = (int) ($llegadas[$item->id]['cantidad'] ?? 0);
                if ($cantidad <= 0) {
                    continue;
                }
                if ($cantidad > $item->pendiente()) {
                    throw ValidationException::withMessages(["llegadas.{$item->id}.cantidad" => "«{$item->descripcion}»: faltaban {$item->pendiente()} y se cargaron {$cantidad}."]);
                }
                if ($item->articulo_inventario_id === null) {
                    $elegido = (int) ($llegadas[$item->id]['articulo_id'] ?? 0);
                    if ($elegido === 0 || ! ArticuloInventario::query()->whereKey($elegido)->exists()) {
                        throw ValidationException::withMessages(["llegadas.{$item->id}.articulo_id" => "«{$item->descripcion}»: elegí el artículo del inventario o crealo."]);
                    }
                    $item->articulo_inventario_id = $elegido;
                }
                $articulo = ArticuloInventario::query()->lockForUpdate()->findOrFail($item->articulo_inventario_id);
                if (StockProveedores::migrada()) {
                    $articulo->proveedores()->syncWithoutDetaching([$p->proveedor_id]);
                }
                Stock::mover($articulo, $cantidad, 'ingreso_mercaderia', $p, $u, "Pedido a importador n.º {$p->id}", "llegadas.{$item->id}.cantidad",
                    StockProveedores::migrada() ? $p->proveedor_id : Stock::AUTOMATICO);
                self::restarEnCamino($item, $articulo, $cantidad);
                $item->recibida += $cantidad;
                $item->save();
                $total += $cantidad;
            }
            if ($total === 0) {
                throw ValidationException::withMessages(['llegadas' => 'Marcá cuántas unidades llegaron de algún renglón.']);
            }
            self::actualizarEstado($p);
            RegistroActividad::registrar('compras', 'pedido_importador_llegada', 'info', "Llegaron {$total} unidades del pedido a importador n.º {$p->id}",
                ['usuario' => $u, 'sujeto' => $p]);

            return $p->fresh('items');
        });
    }

    /** Lo que no llegó ya no va a llegar: se cancela lo pendiente (y se resta de «En camino»). */
    public static function cancelarPendiente(PedidoImportador $pedido, string $motivo, User $u): PedidoImportador
    {
        return DB::transaction(function () use ($pedido, $motivo, $u) {
            $p = self::bloquear($pedido);
            $total = 0;
            foreach ($p->items as $item) {
                $pendiente = $item->pendiente();
                if ($pendiente === 0) {
                    continue;
                }
                if ($item->articulo_inventario_id !== null) {
                    self::restarEnCamino($item, ArticuloInventario::query()->lockForUpdate()->findOrFail($item->articulo_inventario_id), $pendiente);
                }
                $item->cancelada += $pendiente;
                $item->save();
                $total += $pendiente;
            }
            $p->motivo_cancelacion = trim($motivo);
            self::actualizarEstado($p);
            RegistroActividad::registrar('compras', 'pedido_importador_cancelado', 'advertencia', "Pedido a importador n.º {$p->id}: se cancelaron {$total} unidades que no llegaron",
                ['usuario' => $u, 'sujeto' => $p, 'descripcion' => $motivo]);

            return $p->fresh('items');
        });
    }

    private static function bloquear(PedidoImportador $pedido): PedidoImportador
    {
        $p = PedidoImportador::query()->lockForUpdate()->findOrFail($pedido->id);
        if (! in_array($p->estado, PedidoImportador::ABIERTOS, true)) {
            throw ValidationException::withMessages(['pedido' => 'Este pedido ya está '.mb_strtolower(PedidoImportador::ESTADOS[$p->estado]).'.']);
        }
        $p->load('items');

        return $p;
    }

    /** Resta de «En camino» lo que este renglón había sumado, sin bajar de cero. */
    private static function restarEnCamino(PedidoImportadorItem $item, ArticuloInventario $articulo, int $cantidad): void
    {
        $resta = min($cantidad, $item->en_camino, (int) $articulo->en_camino);
        if ($resta > 0) {
            $articulo->decrement('en_camino', $resta);
        }
        $item->en_camino = max(0, $item->en_camino - min($cantidad, $item->en_camino));
    }

    private static function actualizarEstado(PedidoImportador $p): void
    {
        $items = $p->items;
        $pendiente = $items->sum(fn (PedidoImportadorItem $i) => $i->pendiente());
        $recibida = $items->sum('recibida');
        $p->estado = $pendiente > 0 ? ($recibida > 0 ? 'parcial' : 'enviado') : ($recibida > 0 ? 'recibido' : 'cancelado');
        $p->save();
    }

    private static function texto(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    private static function costo(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : Dinero::desdeEntrada($v);
    }
}
