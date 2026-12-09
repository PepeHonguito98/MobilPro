<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Único lugar donde las operaciones (ventas, reparaciones, devoluciones) cambian stock.
 *
 * Cada cambio: bloquea la fila del artículo o equipo (SELECT … FOR UPDATE), controla que
 * el stock no quede negativo, actualiza el stock y registra el movimiento en
 * inventario_movimientos con stock anterior y posterior, usuario y operación de origen.
 * Debe llamarse dentro de una transacción: si algo falla después, se deshace todo.
 *
 * Módulos (articulos_inventario) y equipos (equipos_venta) se descuentan de su propia
 * tabla: nunca de otra. Un equipo con stock "sin cargar" (NULL) no se puede vender.
 */
final class Stock
{
    /**
     * @param  int  $cantidad  con signo: negativo descuenta, positivo reintegra
     *
     * @throws ValidationException si no hay stock suficiente o no está cargado
     */
    public static function mover(Model $item, int $cantidad, string $tipo, ?Model $origen, ?User $usuario, ?string $observaciones = null, string $campoError = 'stock'): InventarioMovimiento
    {
        if (! $item instanceof ArticuloInventario && ! $item instanceof EquipoVenta) {
            throw new InvalidArgumentException('Solo se mueve stock de módulos o equipos.');
        }
        if ($cantidad === 0 || ! array_key_exists($tipo, InventarioMovimiento::TIPOS)) {
            throw new InvalidArgumentException('Movimiento de stock no válido.');
        }

        return DB::transaction(function () use ($item, $cantidad, $tipo, $origen, $usuario, $observaciones, $campoError) {
            $fila = DB::table($item->getTable())->where('id', $item->getKey())->lockForUpdate()->first(['id', 'stock']);
            if ($fila === null) {
                throw ValidationException::withMessages([$campoError => 'El producto ya no existe.']);
            }
            $nombre = self::nombre($item);
            if ($fila->stock === null) {
                throw ValidationException::withMessages([$campoError => "«{$nombre}» tiene el stock sin cargar: cargalo antes de usarlo."]);
            }
            $antes = (int) $fila->stock;
            $despues = $antes + $cantidad;
            if ($despues < 0) {
                throw ValidationException::withMessages([$campoError => "Stock insuficiente de «{$nombre}»: hay {$antes} y se necesitan ".(-$cantidad).'.']);
            }

            DB::table($item->getTable())->where('id', $item->getKey())->update(['stock' => $despues, 'updated_at' => now()]);
            $item->setRawAttributes(array_merge($item->getAttributes(), ['stock' => $despues]), true);

            return InventarioMovimiento::create([
                'inventariable_type' => $item->getMorphClass(),
                'inventariable_id' => $item->getKey(),
                'tipo' => $tipo,
                'cantidad' => $cantidad,
                'stock_anterior' => $antes,
                'stock_posterior' => $despues,
                'origen_type' => $origen?->getMorphClass(),
                'origen_id' => $origen?->getKey(),
                'user_id' => $usuario?->id,
                'observaciones' => $observaciones,
            ]);
        });
    }

    /** Nombre legible del módulo o equipo (para mensajes y descripciones históricas). */
    public static function nombre(Model $item): string
    {
        if ($item instanceof ArticuloInventario) {
            // Complemento P01: glass, baterías, subplacas y tapas llevan la categoría delante
            // («Batería SAMSUNG Galaxy A13»); los módulos conservan su nombre de siempre.
            $categoria = $item->getAttribute('categoria');
            $prefijo = $categoria && $categoria !== 'modulo' ? (ArticuloInventario::CATEGORIA_SINGULAR[$categoria] ?? null) : null;

            return ($prefijo ? "{$prefijo} " : '').NombreArticulo::para($item)['texto'];
        }
        $item->loadMissing('dispositivo.marca');
        $marca = $item->dispositivo->marca->nombre;
        $modelo = $item->dispositivo->modelo;
        $nombre = NombreArticulo::empiezaCon($modelo, $marca) ? $modelo : "{$marca} {$modelo}";
        $variante = array_filter([
            $item->almacenamiento_gb ? ($item->almacenamiento_gb >= 1024 && $item->almacenamiento_gb % 1024 === 0 ? ($item->almacenamiento_gb / 1024).' TB' : "{$item->almacenamiento_gb} GB") : null,
            $item->ram_gb ? "{$item->ram_gb} GB RAM" : null,
            $item->condicion ? ucfirst($item->condicion) : null,
        ]);

        return trim($nombre.($variante ? ' '.implode(' · ', $variante) : ''));
    }

    /**
     * Control de integridad: para cada producto con movimientos, el último movimiento
     * debe terminar en el stock actual. Devuelve las diferencias (vacío = todo cuadra).
     */
    public static function diferencias(): array
    {
        $diferencias = [];
        $ultimos = DB::table('inventario_movimientos')
            ->select('inventariable_type', 'inventariable_id', DB::raw('MAX(id) AS ultimo'))
            ->groupBy('inventariable_type', 'inventariable_id')->get();
        foreach ($ultimos as $u) {
            $mov = DB::table('inventario_movimientos')->where('id', $u->ultimo)->first();
            $tabla = $u->inventariable_type === 'equipo' ? 'equipos_venta' : 'articulos_inventario';
            $actual = DB::table($tabla)->where('id', $u->inventariable_id)->value('stock');
            if ((int) $actual !== (int) $mov->stock_posterior) {
                $diferencias[] = ['tipo' => $u->inventariable_type, 'id' => $u->inventariable_id, 'stock' => $actual, 'segun_movimientos' => $mov->stock_posterior];
            }
        }

        return $diferencias;
    }
}
