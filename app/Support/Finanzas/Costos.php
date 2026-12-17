<?php

namespace App\Support\Finanzas;

use App\Models\CostoHistorial;
use App\Models\OrdenCosto;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Costos (etapa 19C).
 *
 * - El costo en pesos de un módulo o equipo se registra con fecha en costos_historial
 *   (a mano o desde una compra a proveedor). El costo actual es el último registro; los
 *   anteriores quedan como costo histórico. Los precios de venta no se tocan.
 * - Al vender o usar un repuesto se guarda el costo unitario de ese momento en la línea
 *   (venta_detalles / orden_repuestos). Las operaciones anteriores a la etapa 19 no tienen
 *   costo guardado: se informan como «sin costo registrado» (no se estiman).
 * - Repuesto de una orden: en la orden y en la rentabilidad cuenta por su precio de venta (decisión del propietario,
 *   diciembre de 2026; ver deRepuesto). Los asientos siguen con el costo de compra (ContabilizadorOrdenes).
 * - El costo de USDT por proveedor (inventario) es una referencia de compra en otra moneda:
 *   no se convierte a pesos automáticamente (no hay un tipo de cambio registrado).
 */
final class Costos
{
    public const TIPOS = ['articulo' => 'Módulo o repuesto', 'equipo' => 'Equipo'];

    /** deRepuesto() en SQL, sobre orden_repuestos. */
    public const SQL_REPUESTO = 'CASE WHEN orden_repuestos.articulo_inventario_id IS NOT NULL THEN COALESCE(orden_repuestos.precio_unitario, orden_repuestos.costo_unitario) ELSE orden_repuestos.costo_unitario END';

    /**
     * Lo que cuenta cada unidad de un repuesto en su orden: del inventario, el precio de venta que tenía al usarlo (y sin
     * él, su costo); comprado afuera, lo que costó. Null = no hay importe registrado.
     */
    public static function deRepuesto(int|string|null $articuloId, int|float|string|null $precio, int|float|string|null $costo): ?string
    {
        $valor = $articuloId !== null ? ($precio ?? $costo) : $costo;

        return $valor === null ? null : Dinero::normalizar((string) $valor);
    }

    public static function actual(string $tipo, int $id): ?string
    {
        $c = CostoHistorial::query()->where('item_type', $tipo)->where('item_id', $id)->orderByDesc('id')->value('costo');

        return $c === null ? null : Dinero::normalizar((string) $c);
    }

    /** @param  list<int>  $ids  @return array<int, string> id => costo actual */
    public static function actuales(string $tipo, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ultimos = CostoHistorial::query()->where('item_type', $tipo)->whereIn('item_id', $ids)
            ->selectRaw('item_id, MAX(id) AS id')->groupBy('item_id')->pluck('id');

        return CostoHistorial::query()->whereIn('id', $ultimos)->get(['item_id', 'costo'])
            ->mapWithKeys(fn ($c) => [(int) $c->item_id => Dinero::normalizar((string) $c->costo)])->all();
    }

    public static function registrar(string $tipo, int $id, string $costo, User $usuario, string $origen = 'manual', ?int $referencia = null, ?string $observaciones = null): CostoHistorial
    {
        if (! array_key_exists($tipo, self::TIPOS)) {
            throw ValidationException::withMessages(['tipo' => 'Tipo de ítem desconocido.']);
        }
        $tabla = $tipo === 'articulo' ? 'articulos_inventario' : 'equipos_venta';
        if (! DB::table($tabla)->where('id', $id)->exists()) {
            throw ValidationException::withMessages(['item_id' => 'El ítem no existe.']);
        }
        $costo = Dinero::normalizar($costo);
        if (Dinero::comparar($costo, '0') < 0) {
            throw ValidationException::withMessages(['costo' => 'El costo no puede ser negativo.']);
        }

        return CostoHistorial::create([
            'item_type' => $tipo, 'item_id' => $id, 'costo' => $costo, 'origen' => $origen, 'referencia_id' => $referencia,
            'observaciones' => $observaciones, 'user_id' => $usuario->id, 'created_at' => now(),
        ]);
    }

    /** Insumo o trabajo asignado a una reparación (para su margen). */
    public static function asignarAOrden(OrdenReparacion $orden, string $tipo, string $descripcion, string $importe, User $usuario): OrdenCosto
    {
        if (! array_key_exists($tipo, OrdenCosto::TIPOS)) {
            throw ValidationException::withMessages(['tipo' => 'Elegí el tipo de costo.']);
        }
        $importe = Dinero::normalizar($importe);
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }

        return OrdenCosto::create(['orden_id' => $orden->id, 'tipo' => $tipo, 'descripcion' => trim($descripcion), 'importe' => $importe,
            'user_id' => $usuario->id, 'created_at' => now()]);
    }

    public static function revertirDeOrden(OrdenCosto $c, User $usuario): OrdenCosto
    {
        return DB::transaction(function () use ($c, $usuario) {
            $c = OrdenCosto::query()->lockForUpdate()->findOrFail($c->id);
            if ($c->revierte_id !== null || OrdenCosto::query()->where('revierte_id', $c->id)->exists()) {
                throw ValidationException::withMessages(['costo' => 'Este costo ya fue revertido (o es una reversión).']);
            }

            return OrdenCosto::create(['orden_id' => $c->orden_id, 'tipo' => $c->tipo, 'descripcion' => 'Reversión: '.$c->descripcion,
                'importe' => Dinero::negar(Dinero::normalizar((string) $c->importe)), 'user_id' => $usuario->id, 'revierte_id' => $c->id, 'created_at' => now()]);
        });
    }

    /**
     * Resultado de una venta: ingreso neto (total − devoluciones) − costo de lo que quedó vendido.
     *
     * @return array{ingreso: string, costo: ?string, margen: ?string, completo: bool}
     */
    public static function margenVenta(int $ventaId): array
    {
        $v = DB::table('ventas')->where('id', $ventaId)->first(['total', 'estado']);
        if ($v === null || $v->estado === 'anulada') {
            return ['ingreso' => '0.00', 'costo' => '0.00', 'margen' => '0.00', 'completo' => true];
        }
        $devuelto = Dinero::normalizar((string) (DB::table('venta_devoluciones')->where('venta_id', $ventaId)->sum('importe') ?: '0'));
        $ingreso = Dinero::restar(Dinero::normalizar((string) $v->total), $devuelto);
        [$costo, $completo] = self::costoLineas(DB::table('venta_detalles')->where('venta_id', $ventaId)
            ->get(['cantidad', 'cantidad_devuelta', 'costo_unitario'])->map(fn ($l) => [(int) $l->cantidad - (int) $l->cantidad_devuelta, $l->costo_unitario]));

        return ['ingreso' => $ingreso, 'costo' => $costo, 'margen' => Dinero::restar($ingreso, $costo), 'completo' => $completo];
    }

    /**
     * Resultado de una reparación entregada: importe final − (repuestos usados + insumos/trabajos asignados).
     *
     * @return array{ingreso: string, costo: string, margen: string, completo: bool}
     */
    public static function margenOrden(int $ordenId): array
    {
        $ingreso = Dinero::normalizar((string) (DB::table('orden_entregas')->where('orden_id', $ordenId)->value('importe_final') ?? '0'));
        ['costo' => $costo, 'faltan' => $faltan] = self::deOrden($ordenId);

        return ['ingreso' => $ingreso, 'costo' => $costo, 'margen' => Dinero::restar($ingreso, $costo), 'completo' => $faltan === []];
    }

    /**
     * Costo de una reparación: repuestos usados + insumos/trabajos asignados.
     *
     * @return array{costo: string, faltan: list<string>, registrado: bool} faltan = repuestos sin importe; registrado = hay algún costo
     */
    public static function deOrden(int $ordenId): array
    {
        $usados = DB::table('orden_repuestos')->where('orden_id', $ordenId)->where('estado', 'usado')->where('cantidad', '>', 0)->orderBy('id')
            ->get(['descripcion', 'cantidad', 'articulo_inventario_id', 'precio_unitario', 'costo_unitario'])
            ->map(fn ($l) => [(int) $l->cantidad, self::deRepuesto($l->articulo_inventario_id, $l->precio_unitario, $l->costo_unitario), $l->descripcion]);
        [$repuestos] = self::costoLineas($usados);
        $otros = Dinero::normalizar((string) (DB::table('orden_costos')->where('orden_id', $ordenId)->sum('importe') ?: '0'));
        $faltan = $usados->filter(fn ($l) => $l[1] === null)->map(fn ($l) => (string) $l[2])->values()->all();

        return ['costo' => Dinero::sumar($repuestos, $otros), 'faltan' => $faltan,
            'registrado' => count($faltan) < $usados->count() || Dinero::comparar($otros, '0') !== 0];
    }

    /** @return array{0: string, 1: bool} costo total y si todas las líneas tenían costo */
    private static function costoLineas($lineas): array
    {
        $total = '0.00';
        $completo = true;
        foreach ($lineas as [$cantidad, $costo]) {
            if ($cantidad <= 0) {
                continue;
            }
            if ($costo === null) {
                $completo = false;

                continue;
            }
            $total = Dinero::sumar($total, Dinero::normalizar(bcmul((string) $costo, (string) $cantidad, 2)));
        }

        return [$total, $completo];
    }
}
