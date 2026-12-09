<?php

namespace App\Support\Estadisticas;

use App\Models\User;
use App\Support\Ordenes\TrabajoTecnico;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * P01 — Estructura de las estadísticas del taller (sin ranking ni pantalla todavía).
 *
 * Todo sale de registros que ya existen y no se modifican (trazabilidad):
 * - Reparadas: cierres «OK» (historial «Reparación finalizada (OK)», con su usuario).
 * - No reparadas: pasos a «Sin reparación» (historial, con su usuario).
 * - Cotizadas: órdenes con una cotización preparada por el usuario (orden_cotizaciones.user_id).
 * - Entregadas: entregas registradas (orden_entregas.entregado_por).
 * - Tomadas: órdenes que el usuario tomó (orden_asignaciones, acción «tomar»).
 */
final class EstadisticasTaller
{
    public const INDICADORES = ['reparadas', 'no_reparadas', 'cotizadas', 'entregadas', 'tomadas'];

    /**
     * @return array{totales: array<string, int>, tecnicos: list<array<string, mixed>>}
     */
    public static function resumen(CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $rango = [$desde, $hasta];
        $porUsuario = [
            'reparadas' => DB::table('orden_estados_historial')->whereIn('estado_nuevo', ['en_control_calidad', 'listo_para_retirar'])
                ->where('observacion', 'like', TrabajoTecnico::PREFIJO_OK.'%')->whereBetween('created_at', $rango)
                ->whereNotNull('user_id')->groupBy('user_id')->selectRaw('user_id, COUNT(DISTINCT orden_id) AS n')->pluck('n', 'user_id'),
            'no_reparadas' => DB::table('orden_estados_historial')->where('estado_nuevo', 'sin_reparacion')->whereBetween('created_at', $rango)
                ->whereNotNull('user_id')->groupBy('user_id')->selectRaw('user_id, COUNT(DISTINCT orden_id) AS n')->pluck('n', 'user_id'),
            'cotizadas' => DB::table('orden_cotizaciones')->whereBetween('created_at', $rango)->whereNotNull('user_id')
                ->groupBy('user_id')->selectRaw('user_id, COUNT(DISTINCT orden_id) AS n')->pluck('n', 'user_id'),
            'entregadas' => DB::table('orden_entregas')->whereBetween('fecha', $rango)->whereNotNull('entregado_por')
                ->groupBy('entregado_por')->selectRaw('entregado_por AS user_id, COUNT(DISTINCT orden_id) AS n')->pluck('n', 'user_id'),
            'tomadas' => DB::table('orden_asignaciones')->where('accion', 'tomar')->whereBetween('created_at', $rango)->whereNotNull('tecnico_id')
                ->groupBy('tecnico_id')->selectRaw('tecnico_id AS user_id, COUNT(DISTINCT orden_id) AS n')->pluck('n', 'user_id'),
        ];

        $ids = collect($porUsuario)->flatMap(fn ($c) => $c->keys())->unique()->values();
        $nombres = User::query()->whereIn('id', $ids)->pluck('name', 'id');
        $tecnicos = $ids->map(function ($id) use ($porUsuario, $nombres) {
            $fila = ['user_id' => (int) $id, 'nombre' => $nombres[$id] ?? 'Usuario '.$id];
            foreach (self::INDICADORES as $k) {
                $fila[$k] = (int) ($porUsuario[$k][$id] ?? 0);
            }

            return $fila;
        })->sortByDesc('reparadas')->values()->all();

        $totales = [];
        foreach (self::INDICADORES as $k) {
            $totales[$k] = (int) collect($porUsuario[$k])->sum();
        }

        return ['totales' => $totales, 'tecnicos' => $tecnicos];
    }
}
