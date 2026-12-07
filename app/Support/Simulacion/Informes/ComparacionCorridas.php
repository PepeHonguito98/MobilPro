<?php

namespace App\Support\Simulacion\Informes;

use App\Models\SimulacionCorrida;
use App\Support\Demo\ModoDemo;
use Illuminate\Support\Facades\DB;

/**
 * Comparación avanzada de dos o más corridas (etapa R9). La primera elegida es la base:
 * para cada indicador se da la diferencia absoluta y porcentual de las demás contra ella y si
 * mejoró o empeoró (según el sentido del indicador).
 *
 * - Períodos equivalentes: por defecto se compara la misma cantidad de días desde el inicio de
 *   cada corrida (la duración de la más corta).
 * - Advertencias: distinta duración, configuración distinta (escenario base, ritmo, velocidad,
 *   calendario, cantidad de empleados, escenarios aplicados).
 * - Datos incompletos: una corrida sin operaciones, en curso o con operaciones que ya no están
 *   en la base demo no se presenta como comparación válida (se muestra, sin diferencias).
 */
final class ComparacionCorridas
{
    /** clave => [texto, grupo, unidad, sentido] (sentido: mayor | menor = mejor; null = neutro). */
    public const INDICADORES = [
        'ingresos' => ['Ingresos', 'Economía', 'dinero', 'mayor'],
        'gastos' => ['Costos y gastos', 'Economía', 'dinero', 'menor'],
        'resultado' => ['Resultado económico', 'Economía', 'dinero', 'mayor'],
        'rentabilidad_pct' => ['Rentabilidad', 'Economía', 'pct', 'mayor'],
        'margen_bruto' => ['Margen bruto', 'Economía', 'dinero', 'mayor'],
        'ventas' => ['Ventas (cantidad)', 'Ventas', null, 'mayor'],
        'ventas_importe' => ['Ventas (importe)', 'Ventas', 'dinero', 'mayor'],
        'ticket_promedio' => ['Ticket promedio', 'Ventas', 'dinero', 'mayor'],
        'conversion_pct' => ['Conversión de consultas', 'Ventas', 'pct', 'mayor'],
        'clientes' => ['Clientes que participaron', 'Clientes', null, 'mayor'],
        'clientes_perdidos' => ['Clientes perdidos', 'Clientes', null, 'menor'],
        'abandonos' => ['Se fueron sin atención', 'Clientes', null, 'menor'],
        'satisfaccion' => ['Satisfacción promedio', 'Clientes', null, 'mayor'],
        'reparaciones' => ['Reparaciones entregadas', 'Taller', null, 'mayor'],
        'ordenes_pendientes' => ['Órdenes pendientes', 'Taller', null, 'menor'],
        'tiempo_reparacion_horas' => ['Tiempo promedio de reparación', 'Taller', 'horas', 'menor'],
        'productividad' => ['Productividad (tareas por hora)', 'Personal', null, 'mayor'],
        'horas_trabajadas' => ['Horas trabajadas', 'Personal', 'horas', null],
        'costo_laboral' => ['Nómina (costo laboral)', 'Personal', 'dinero', 'menor'],
        'reclamos' => ['Reclamos', 'Calidad', null, 'menor'],
        'garantias' => ['Garantías', 'Calidad', null, 'menor'],
        'escenarios' => ['Escenarios aplicados', 'Escenarios', null, null],
    ];

    /** @param  list<SimulacionCorrida>  $corridas */
    public static function comparar(array $corridas, bool $equivalente = true): array
    {
        $extremos = array_map(fn ($c) => PeriodoInforme::de($c), $corridas);
        $dias = array_map(fn ($p) => $p->dias(), $extremos);
        $minDias = min($dias);
        $columnas = [];
        foreach ($corridas as $k => $c) {
            $p = $equivalente ? PeriodoInforme::primerosDias($c, $minDias) : $extremos[$k];
            $vivo = InformeCorrida::generar($c, $p);
            $ind = InformeCorrida::indicadores($vivo);
            $incompleta = self::incompleta($c, $vivo);
            $foto = is_array($c->resultados) ? ($c->resultados['informe'] ?? null) : null;
            $origen = 'calculado';
            // Si las operaciones ya no están en la base demo (se reinició), sirve la foto guardada al cerrar.
            if ($incompleta !== null && $foto && ! $equivalente) {
                $ind = $foto['indicadores'];
                $incompleta = null;
                $origen = 'foto';
            }
            $columnas[] = [
                'id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'estado' => $c->estado, 'origen' => $origen,
                'periodo' => $p->paraMostrar(), 'dias_totales' => $dias[$k], 'indicadores' => $ind,
                'valida' => $incompleta === null, 'motivo_invalida' => $incompleta,
                'config' => self::config($c), 'escenarios' => collect($vivo['escenarios']['lista'])->pluck('nombre')->all(),
                'serie' => array_values(array_map(fn ($x, $n) => ['dia' => $n + 1, 'clave' => $x['clave'], 'ingresos' => $x['valor']], $vivo['series']['ingresos'], array_keys($vivo['series']['ingresos']))),
                'serie_resultado' => array_values(array_map(fn ($x, $n) => ['dia' => $n + 1, 'valor' => $x['valor']], $vivo['series']['resultado'], array_keys($vivo['series']['resultado']))),
            ];
        }
        $base = $columnas[0];
        $filas = [];
        foreach (self::INDICADORES as $clave => [$texto, $grupo, $unidad, $sentido]) {
            $valores = array_map(fn ($col) => $col['indicadores'][$clave] ?? null, $columnas);
            $diferencias = [];
            foreach ($columnas as $k => $col) {
                if ($k === 0) {
                    continue;
                }
                $a = $valores[0];
                $b = $valores[$k];
                if (! $base['valida'] || ! $col['valida'] || $a === null || $b === null) {
                    $diferencias[$k] = ['absoluta' => null, 'porcentual' => null, 'tendencia' => 'sin_datos'];

                    continue;
                }
                $abs = round((float) $b - (float) $a, 2);
                $pct = abs((float) $a) > 0.0001 ? round(100 * $abs / abs((float) $a), 1) : null;
                $tendencia = abs($abs) < 0.005 ? 'igual' : ($sentido === null ? 'cambio' : ((($abs > 0) === ($sentido === 'mayor')) ? 'mejoro' : 'empeoro'));
                $diferencias[$k] = ['absoluta' => $abs, 'porcentual' => $pct, 'tendencia' => $tendencia];
            }
            $filas[] = ['clave' => $clave, 'texto' => $texto, 'grupo' => $grupo, 'unidad' => $unidad, 'sentido' => $sentido, 'valores' => $valores, 'diferencias' => $diferencias];
        }
        $resumen = [];
        foreach (array_slice(array_keys($columnas), 1) as $k) {
            $resumen[] = ['corrida' => $columnas[$k]['codigo'],
                'mejoraron' => collect($filas)->filter(fn ($f) => $f['diferencias'][$k]['tendencia'] === 'mejoro')->pluck('texto')->values()->all(),
                'empeoraron' => collect($filas)->filter(fn ($f) => $f['diferencias'][$k]['tendencia'] === 'empeoro')->pluck('texto')->values()->all()];
        }

        return [
            'equivalente' => $equivalente, 'dias_comparados' => $equivalente ? $minDias : null,
            'columnas' => array_map(fn ($c) => array_diff_key($c, ['indicadores' => 1]), $columnas),
            'filas' => $filas, 'resumen' => $resumen, 'advertencias' => self::advertencias($columnas, $equivalente, $minDias),
        ];
    }

    /** Motivo por el que la corrida no sirve para comparar, o null. */
    private static function incompleta(SimulacionCorrida $c, array $informe): ?string
    {
        foreach ($informe['avisos'] as $a) {
            if (str_contains($a, 'sin la venta en la base demo') || str_contains($a, 'sin la orden en la base demo')) {
                return 'Faltan operaciones de esta corrida en la base demo (probablemente se reinició): sus indicadores están incompletos.';
            }
        }
        $ops = DB::connection(ModoDemo::CONEXION)->table('simulacion_ciclos')->where('corrida_id', $c->id)->where('estado', 'exitoso')->count()
            + DB::connection(ModoDemo::CONEXION)->table('simulacion_eventos')->where('corrida_id', $c->id)->whereIn('codigo', ['venta.confirmada', 'orden.recibida'])->count();
        if ($ops === 0) {
            return 'La corrida no tiene operaciones confirmadas.';
        }
        if ($c->estado === 'preparada') {
            return 'La corrida todavía no empezó.';
        }

        return null;
    }

    private static function config(SimulacionCorrida $c): array
    {
        $empleados = DB::connection(ModoDemo::CONEXION)->table('simulacion_jornadas')->where('corrida_id', $c->id)->distinct()->count('empleado_id');

        return ['escenario' => $c->escenario, 'ritmo' => $c->ritmo, 'velocidad' => $c->velocidad, 'operaciones_por_hora' => $c->operaciones_por_hora,
            'calendario' => md5(json_encode($c->calendario)), 'empleados' => $empleados, 'en_curso' => ! $c->cerrada()];
    }

    private static function advertencias(array $columnas, bool $equivalente, int $minDias): array
    {
        $a = [];
        $dias = array_unique(array_column($columnas, 'dias_totales'));
        if (count($dias) > 1) {
            $a[] = $equivalente
                ? "Las corridas duran distinto ({$minDias} a ".max($dias)." días): se comparan los primeros {$minDias} días de cada una."
                : 'Las corridas duran distinto ('.min($dias).' a '.max($dias).' días): los totales no son comparables directamente.';
        }
        $nombres = ['escenario' => 'escenario base', 'ritmo' => 'ritmo de operaciones', 'calendario' => 'calendario laboral', 'empleados' => 'cantidad de empleados',
            'operaciones_por_hora' => 'operaciones por hora'];
        foreach ($nombres as $k => $texto) {
            if (count(array_unique(array_map(fn ($c) => $c['config'][$k], $columnas))) > 1) {
                $a[] = "Configuración distinta: {$texto}. Las diferencias pueden deberse a la configuración y no al desempeño.";
            }
        }
        $esc = array_map(fn ($c) => implode('|', $c['escenarios']), $columnas);
        if (count(array_unique($esc)) > 1) {
            $a[] = 'Rigieron escenarios distintos en cada corrida.';
        }
        foreach ($columnas as $c) {
            if ($c['config']['en_curso']) {
                $a[] = "{$c['codigo']} sigue en curso: sus resultados son parciales.";
            }
            if (! $c['valida']) {
                $a[] = "{$c['codigo']} no es una comparación válida: {$c['motivo_invalida']}";
            }
            if ($c['origen'] === 'foto') {
                $a[] = "{$c['codigo']}: se usan los resultados guardados al cerrarla (sus operaciones ya no están en la base demo; sin evolución temporal).";
            }
        }

        return array_values(array_unique($a));
    }
}
