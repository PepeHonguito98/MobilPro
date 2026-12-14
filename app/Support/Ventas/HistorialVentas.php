<?php

namespace App\Support\Ventas;

use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Database\Eloquent\Builder as Consulta;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Caja, etapa D: el historial completo de ventas es de socios y Programador (capacidad «ventas.historial»).
 * Sin ella (vendedor) se ven las ventas del día y las que tienen pago pendiente, que hacen falta para cobrar.
 * La regla se aplica en el servidor: listado, detalle, comprobante y los enlaces de otras pantallas.
 */
final class HistorialVentas
{
    public const CAPACIDAD = 'ventas.historial';

    public static function completo(?User $u): bool
    {
        return $u !== null && $u->can(self::CAPACIDAD);
    }

    /** Lo mismo, respetando la vista por rol elegida (solo para mostrar). */
    public static function muestraCompleto(?User $u): bool
    {
        return VistaPreviaRol::muestra($u, self::CAPACIDAD);
    }

    /** Limita una consulta de ventas a lo que puede ver quien no tiene el historial completo. */
    public static function limitar(Builder|Consulta $q, string $tabla = 'ventas'): Builder|Consulta
    {
        [$ini, $fin] = self::hoy();

        return $q->where(fn ($w) => $w->whereBetween("{$tabla}.fecha", [$ini, $fin])->orWhere("{$tabla}.estado", 'pendiente'));
    }

    public static function puedeVer(Venta $v, ?User $u): bool
    {
        if (self::completo($u)) {
            return true;
        }
        [$ini, $fin] = self::hoy();
        $fecha = $v->getRawOriginal('fecha');

        return $v->estado === 'pendiente' || ($fecha >= $ini && $fecha <= $fin);
    }

    /**
     * De estas ventas, cuáles puede abrir el usuario (para no mostrar enlaces que darían 403).
     *
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    public static function abribles(array $ids, ?User $u, bool $segunVista = true): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        if ($segunVista ? self::muestraCompleto($u) : self::completo($u)) {
            return array_fill_keys($ids, true);
        }

        return self::limitar(DB::table('ventas')->whereIn('id', $ids))->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /** @return array{0: string, 1: string} */
    private static function hoy(): array
    {
        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');

        return ["{$hoy} 00:00:00", "{$hoy} 23:59:59"];
    }
}
