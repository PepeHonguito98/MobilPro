<?php

namespace App\Support\Inventario;

use App\Models\ArticuloFoto;
use App\Models\ArticuloInventario;
use App\Models\CostoHistorial;
use App\Models\InventarioMovimiento;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\RetiroCaja;
use App\Models\User;
use App\Models\VentaDetalle;
use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\ArticuloFotos;
use App\Support\Esquema\Pedidos as EsquemaPedidos;
use App\Support\Esquema\PedidosImportador;
use App\Support\Esquema\RecuentosStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Eliminar un artículo del inventario (por ejemplo, uno cargado dos veces).
 *
 * - Sin ningún uso: se borra de verdad, con sus fotos, proveedores y compatibilidades.
 * - Con uso (stock, movimientos, ventas, órdenes, costos, retiros o recuentos): no se borra nada. Queda inactivo, deja
 *   de aparecer y, si tenía stock, sale con un movimiento de ajuste. Se recupera desde el filtro «Inactivos».
 */
final class EliminarArticulo
{
    private const ORDENES_TERMINADAS = ['entregado', 'cancelado'];

    /**
     * Qué pasaría al eliminarlo, sin cambiar nada.
     *
     * @return array{nombre: string, se_borra: bool, stock: int, usos: list<string>, impedimento: ?string}
     */
    public static function simular(ArticuloInventario $articulo): array
    {
        $usos = self::usos($articulo);

        return [
            'nombre' => Stock::nombre($articulo),
            'se_borra' => $usos === [],
            'stock' => (int) $articulo->stock,
            'usos' => $usos,
            'impedimento' => self::impedimento($articulo, $usos),
        ];
    }

    /** @return string qué se hizo, para mostrar */
    public static function eliminar(ArticuloInventario $articulo, User $usuario): string
    {
        [$mensaje, $rutas] = DB::transaction(function () use ($articulo, $usuario) {
            $a = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            $plan = self::simular($a);
            if ($plan['impedimento'] !== null) {
                throw ValidationException::withMessages(['articulo' => $plan['impedimento']]);
            }

            return $plan['se_borra'] ? self::borrar($a, $plan['nombre'], $usuario) : self::darDeBaja($a, $plan, $usuario);
        });
        // Los archivos, recién con el cambio confirmado.
        Storage::disk('local')->delete($rutas);

        return $mensaje;
    }

    /** @return array{0: string, 1: list<string>} */
    private static function borrar(ArticuloInventario $a, string $nombre, User $usuario): array
    {
        $rutas = ArticuloFotos::migrada() ? ArticuloFoto::query()->where('articulo_inventario_id', $a->id)->pluck('ruta')->all() : [];
        $a->guardarCompatibilidades(null, []); // mantiene la regla de dispositivos activos
        $a->delete(); // proveedores y fotos, en cascada
        RegistroActividad::registrar('inventario', 'articulo_eliminado', 'advertencia', "Artículo eliminado: {$nombre}", [
            'usuario' => $usuario, 'descripcion' => "N.º {$a->id}. No tenía uso: se borró.",
        ]);

        return ["«{$nombre}» eliminado.", $rutas];
    }

    /**
     * @param  array{nombre: string, stock: int, usos: list<string>}  $plan
     * @return array{0: string, 1: list<string>}
     */
    private static function darDeBaja(ArticuloInventario $a, array $plan, User $usuario): array
    {
        if ($plan['stock'] !== 0) {
            Stock::mover($a, -$plan['stock'], 'ajuste_manual', null, $usuario, 'Artículo eliminado del inventario');
        }
        $a->update(['activo' => false, 'en_camino' => 0]);
        RegistroActividad::registrar('inventario', 'articulo_eliminado', 'advertencia', "Artículo dado de baja: {$plan['nombre']}", [
            'usuario' => $usuario, 'sujeto' => $a, 'descripcion' => "N.º {$a->id}. Stock retirado: {$plan['stock']}. Tiene: ".implode(', ', $plan['usos']).'.',
        ]);

        return ["«{$plan['nombre']}» eliminado del inventario. Se conserva su historial: lo encontrás en el filtro «Inactivos».", []];
    }

    /** @return list<string> dónde se usó (vacío = en ningún lado) */
    private static function usos(ArticuloInventario $a): array
    {
        return array_keys(array_filter([
            'stock cargado' => (int) $a->stock !== 0,
            'movimientos de stock' => InventarioMovimiento::query()->where('inventariable_type', 'articulo')->where('inventariable_id', $a->id)->exists(),
            'órdenes de reparación' => OrdenRepuesto::query()->where('articulo_inventario_id', $a->id)->exists(),
            'ventas' => VentaDetalle::query()->where('producto_tipo', 'articulo')->where('producto_id', $a->id)->exists(),
            'costos o compras' => CostoHistorial::query()->where('item_type', 'articulo')->where('item_id', $a->id)->exists(),
            'retiros de caja' => Schema::hasColumn('retiros_caja', 'articulo_inventario_id') && RetiroCaja::query()->where('articulo_inventario_id', $a->id)->exists(),
            'recuentos de stock' => RecuentosStock::migrada() && DB::table('recuento_stock_items')->where('articulo_inventario_id', $a->id)->exists(),
            'pedidos de clientes' => EsquemaPedidos::migrada() && DB::table('pedido_items')->where('articulo_inventario_id', $a->id)->exists(),
            'pedidos a importadores' => PedidosImportador::migrada() && DB::table('pedido_importador_items')->where('articulo_inventario_id', $a->id)->exists(),
        ]));
    }

    /** @param  list<string>  $usos */
    private static function impedimento(ArticuloInventario $a, array $usos): ?string
    {
        if (! $a->activo && $usos !== []) {
            return 'Ya está dado de baja y tiene historial: no se puede borrar.';
        }
        $pedido = EsquemaPedidos::migrada() ? DB::table('pedido_items')->join('pedidos', 'pedidos.id', '=', 'pedido_items.pedido_id')
            ->where('pedidos.estado', 'abierto')->where('pedido_items.articulo_inventario_id', $a->id)->value('pedidos.numero') : null;
        if ($pedido !== null) {
            return "Está en el pedido {$pedido}, que sigue abierto: entregalo o cancelalo antes de eliminarlo.";
        }
        $orden = OrdenReparacion::query()->whereNotIn('estado', self::ORDENES_TERMINADAS)
            ->whereHas('repuestos', fn ($r) => $r->where('articulo_inventario_id', $a->id)->whereIn('estado', ['usado', 'prueba']))->value('numero');

        return $orden === null ? null : "Está en la orden {$orden}, que sigue sin entregar: devolvé ese repuesto o entregá la orden antes de eliminarlo.";
    }
}
