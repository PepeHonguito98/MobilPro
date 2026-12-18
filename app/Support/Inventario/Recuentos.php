<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\RecuentoStock;
use App\Models\RecuentoStockItem;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\RecuentosStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recuento de stock por categoría (módulos, baterías…). Mientras está abierto, cada artículo activo de la categoría
 * está pendiente (rojo) hasta que se carga cuántas unidades hay (verde), en el recorrido o al venderlo. Si la
 * cantidad difiere del sistema, el stock se ajusta con un movimiento «recuento» (Stock::mover): nada se edita.
 * Un artículo contado no se vuelve a contar en el mismo recuento (solo el MODO AVATAR deshace un conteo).
 * Cerrar el recuento no toca los pendientes.
 *
 * Diciembre de 2026: el recuento es general (categoria = «todas»): abarca todos los artículos activos y lo cuentan
 * vendedores, socios y Programador («inventario.contar») desde el Modo edición del inventario. Los recuentos viejos por
 * categoría siguen funcionando hasta cerrarlos.
 */
final class Recuentos
{
    /** Recuento de todo el inventario (se guarda en la columna categoria). */
    public const GENERAL = 'todas';

    public static function disponible(): bool
    {
        return RecuentosStock::migrada() && P01Complemento::migrada();
    }

    /** @return array<string, RecuentoStock> categoría => recuento abierto */
    public static function abiertos(): array
    {
        if (! self::disponible()) {
            return [];
        }

        return RecuentoStock::query()->where('estado', 'abierto')->get()->keyBy('categoria')->all();
    }

    /** El recuento que cubre esa categoría: el suyo o, si no hay, el general. */
    public static function abierto(string $categoria): ?RecuentoStock
    {
        $abiertos = self::abiertos();

        return $abiertos[$categoria] ?? $abiertos[self::GENERAL] ?? null;
    }

    public static function abrir(string $categoria, User $u): RecuentoStock
    {
        if (! self::disponible()) {
            throw ValidationException::withMessages(['categoria' => 'Esta base todavía no tiene recuentos de stock.']);
        }
        if ($categoria !== self::GENERAL) {
            throw ValidationException::withMessages(['categoria' => 'El recuento es de todo el inventario.']);
        }

        return DB::transaction(function () use ($categoria, $u) {
            // Un solo recuento abierto (general o uno viejo por categoría): se serializa con un bloqueo sobre los abiertos.
            if (RecuentoStock::query()->where('estado', 'abierto')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['categoria' => 'Ya hay un recuento abierto: cerralo antes de empezar otro.']);
            }
            $r = RecuentoStock::create(['categoria' => $categoria, 'estado' => 'abierto', 'iniciado_por' => $u->id]);
            self::registrar('recuento_abierto', 'Recuento de stock de '.self::nombre($categoria).' abierto', $u);

            return $r;
        });
    }

    /** @return array{contados: int, pendientes: int, con_diferencia: int} */
    public static function cerrar(RecuentoStock $recuento, User $u): array
    {
        return DB::transaction(function () use ($recuento, $u) {
            $r = RecuentoStock::query()->lockForUpdate()->findOrFail($recuento->id);
            if ($r->estado !== 'abierto') {
                throw ValidationException::withMessages(['recuento' => 'Ese recuento ya está cerrado.']);
            }
            $resumen = self::resumen($r);
            $r->update(['estado' => 'cerrado', 'cerrado_por' => $u->id, 'cerrado_at' => now()]);
            self::registrar('recuento_cerrado', 'Recuento de stock de '.self::nombre($r->categoria)." cerrado: {$resumen['contados']} contados, "
                ."{$resumen['pendientes']} sin contar, {$resumen['con_diferencia']} con diferencia", $u);

            return $resumen;
        });
    }

    /** @return array{total: int, contados: int, pendientes: int, con_diferencia: int} */
    public static function resumen(RecuentoStock $r): array
    {
        $total = self::articulos($r->categoria)->count();
        $contados = $r->items()->count();

        return ['total' => max($total, $contados), 'contados' => $contados, 'pendientes' => max(0, $total - $contados),
            'con_diferencia' => $r->items()->where('diferencia', '<>', 0)->count()];
    }

    /** Artículos que entran en el recuento: los activos de la categoría (todos en el general). */
    public static function articulos(string $categoria): Builder
    {
        return ArticuloInventario::query()->where('activo', true)
            ->when($categoria !== self::GENERAL, fn ($q) => $q->where('categoria', $categoria));
    }

    /** @param list<int> $ids @return array<int, bool> id => contado (solo los artículos con recuento abierto) */
    public static function estados(array $ids): array
    {
        $abiertos = self::abiertos();
        if ($abiertos === [] || $ids === []) {
            return [];
        }
        $categorias = ArticuloInventario::query()->whereIn('id', $ids)->pluck('categoria', 'id');
        $recuentos = collect($abiertos)->map->id;
        $contados = RecuentoStockItem::query()->whereIn('recuento_id', $recuentos->values())->whereIn('articulo_inventario_id', $ids)
            ->pluck('articulo_inventario_id')->flip();

        return $categorias->filter(fn ($c) => isset($abiertos[self::GENERAL]) || isset($abiertos[$c ?? 'modulo']))
            ->map(fn ($c, $id) => $contados->has($id))->all();
    }

    /**
     * Quién y cuándo contó cada artículo en los recuentos abiertos (para «✓ 18/12 14:30 · Juan»).
     *
     * @param  list<int>  $ids
     * @return array<int, array{fecha: ?string, usuario: ?string, diferencia: int}>
     */
    public static function info(array $ids): array
    {
        $abiertos = self::abiertos();
        if ($abiertos === [] || $ids === []) {
            return [];
        }

        return RecuentoStockItem::query()->whereIn('recuento_id', collect($abiertos)->map->id->values())->whereIn('articulo_inventario_id', $ids)
            ->with('usuario:id,name')->get()
            ->mapWithKeys(fn (RecuentoStockItem $i) => [$i->articulo_inventario_id => [
                'fecha' => $i->created_at?->format('d/m H:i'), 'usuario' => $i->usuario?->name, 'diferencia' => (int) $i->diferencia,
            ]])->all();
    }

    /** ¿Hay que contar este artículo antes de venderlo? (recuento abierto en su categoría y todavía sin contar) */
    public static function pendiente(ArticuloInventario $a): ?RecuentoStock
    {
        $r = self::abierto($a->categoria ?? 'modulo');
        if ($r === null || $r->items()->where('articulo_inventario_id', $a->id)->exists()) {
            return null;
        }

        return $r;
    }

    /**
     * Carga cuántas unidades hay de un artículo. Si difiere del stock, lo ajusta con un movimiento «recuento».
     * Llamar dentro de una transacción si forma parte de otra operación (venta).
     */
    public static function contar(RecuentoStock $recuento, ArticuloInventario $articulo, int $cantidad, User $u, string $origen = 'recuento',
        ?Venta $venta = null, string $campoError = 'cantidad'): RecuentoStockItem
    {
        if ($cantidad < 0 || $cantidad > 999999) {
            throw ValidationException::withMessages([$campoError => 'La cantidad tiene que ser un número entero desde 0.']);
        }

        return DB::transaction(function () use ($recuento, $articulo, $cantidad, $u, $origen, $venta, $campoError) {
            $r = RecuentoStock::query()->sharedLock()->findOrFail($recuento->id);
            if ($r->estado !== 'abierto') {
                throw ValidationException::withMessages([$campoError => 'El recuento ya está cerrado.']);
            }
            $fila = DB::table('articulos_inventario')->where('id', $articulo->id)->lockForUpdate()->first(['id', 'stock', 'categoria']);
            if ($fila === null || ($r->categoria !== self::GENERAL && ($fila->categoria ?? 'modulo') !== $r->categoria)) {
                throw ValidationException::withMessages([$campoError => 'Ese artículo no es de la categoría del recuento.']);
            }
            if ($r->items()->where('articulo_inventario_id', $articulo->id)->exists()) {
                throw ValidationException::withMessages([$campoError => '«'.Stock::nombre($articulo).'» ya se contó en este recuento.']);
            }
            $sistema = (int) $fila->stock;
            $diferencia = $cantidad - $sistema;
            $movimiento = $diferencia === 0 ? null
                : Stock::mover($articulo, $diferencia, 'recuento', $r, $u, 'Recuento de '.self::nombre($r->categoria).($venta ? " (al vender, {$venta->numero})" : ''), $campoError);

            return RecuentoStockItem::create([
                'recuento_id' => $r->id, 'articulo_inventario_id' => $articulo->id, 'stock_sistema' => $sistema, 'cantidad_contada' => $cantidad,
                'diferencia' => $diferencia, 'origen' => $origen, 'venta_id' => $venta?->id, 'movimiento_id' => $movimiento?->id, 'contado_por' => $u->id,
            ]);
        });
    }

    public static function nombre(string $categoria): string
    {
        return $categoria === self::GENERAL ? 'todo el inventario' : (ArticuloInventario::CATEGORIAS[$categoria] ?? $categoria);
    }

    private static function registrar(string $accion, string $texto, User $u): void
    {
        RegistroActividad::registrar('inventario', $accion, 'info', $texto, ['usuario' => $u]);
    }
}
