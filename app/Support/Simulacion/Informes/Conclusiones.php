<?php

namespace App\Support\Simulacion\Informes;

/**
 * Conclusiones automáticas de un informe (etapa R9). Cada regla mira indicadores reales de la
 * corrida, exige un mínimo de datos y adjunta la evidencia con la que concluye. Si los datos
 * no alcanzan, la regla no dice nada: se informa qué faltó, nunca se inventa una causa.
 */
final class Conclusiones
{
    /** Mínimos para que una regla pueda concluir. */
    public const MINIMOS = ['llegadas' => 10, 'ordenes' => 5, 'consultas' => 10, 'horas_empleado' => 4, 'dias' => 2];

    public static function de(array $i): array
    {
        $out = [];
        $faltan = [];
        $r = $i['resumen'];
        $e = $i['economia'];
        $t = $i['taller'];
        $c = $i['clientes'];
        $v = $i['ventas'];
        $empleados = collect($i['empleados']['filas']);
        $utilizacion = $empleados->pluck('utilizacion_pct')->filter(fn ($x) => $x !== null);
        $utilMedia = $utilizacion->isNotEmpty() ? round($utilizacion->avg(), 1) : null;
        $ev = fn (string $texto, $valor, ?string $unidad = null) => ['texto' => $texto, 'valor' => $valor, 'unidad' => $unidad];

        // 1. Resultado económico.
        if ((float) $e['ingresos'] > 0 || (float) $e['costos_totales'] > 0) {
            $neto = (float) $e['resultado_neto'];
            $out[] = self::c($neto < 0 ? 'mal' : 'bien', 'resultado',
                ($neto < 0 ? 'El negocio perdió dinero en el período: los costos y gastos superaron a los ingresos.' : 'El negocio ganó dinero en el período.')
                    .(($e['lineas_sin_costo'] ?? 0) > 0 ? ' Hay artículos vendidos sin costo cargado: el resultado real es menor que el indicado.' : ''),
                [$ev('Ingresos', $e['ingresos'], 'dinero'), $ev('Costo de lo vendido', $e['costo_vendido'], 'dinero'), $ev('Gastos (laborales y operativos)', $e['gastos'], 'dinero'),
                    $ev('Resultado neto', $e['resultado_neto'], 'dinero'), $ev('Rentabilidad', $e['rentabilidad_pct'], 'pct')]);
        } else {
            $faltan[] = 'No hubo ingresos ni costos registrados: no se puede evaluar el resultado económico.';
        }

        // 2. Órdenes pendientes acumuladas.
        if ($t['recibidas'] >= self::MINIMOS['ordenes']) {
            if ($t['pendientes'] >= 5 && $t['pendientes'] > 0.5 * $t['recibidas'] && $t['pendientes'] > $t['entregadas']) {
                $out[] = self::c('alerta', 'pendientes', 'El taller acumuló demasiadas órdenes pendientes: quedaron más abiertas que las que se entregaron.',
                    [$ev('Órdenes recibidas', $t['recibidas']), $ev('Órdenes entregadas', $t['entregadas']), $ev('Órdenes pendientes', $t['pendientes']),
                        $ev('Tiempo efectivo de taller', $t['tiempo_efectivo_horas'], 'horas')]);
            }
        } else {
            $faltan[] = 'Menos de '.self::MINIMOS['ordenes'].' órdenes recibidas: no se evalúa la carga del taller.';
        }

        // 3. Demanda vs capacidad y 4. esperas que hicieron perder clientes.
        if ($c['llegadas'] >= self::MINIMOS['llegadas']) {
            $abPct = (float) ($c['abandono_pct'] ?? 0);
            if ($abPct >= 10 && $utilMedia !== null && $utilMedia >= 80) {
                $out[] = self::c('alerta', 'capacidad', 'La demanda superó la capacidad del personal: los empleados estuvieron casi siempre ocupados y aun así se fueron clientes sin atención.',
                    [$ev('Clientes que llegaron', $c['llegadas']), $ev('Se fueron sin atención', $c['abandonos']), $ev('Abandono', $abPct, 'pct'),
                        $ev('Tiempo ocupado del personal (promedio)', $utilMedia, 'pct')]);
            } elseif ($abPct >= 10 && $utilMedia !== null && $utilMedia < 60) {
                $out[] = self::c('alerta', 'organizacion', 'Se fueron clientes sin atención aunque el personal tuvo tiempo libre: el problema no fue de capacidad sino de quién atendía y cuándo (horarios, capacidades o prioridades).',
                    [$ev('Abandono', $abPct, 'pct'), $ev('Tiempo ocupado del personal (promedio)', $utilMedia, 'pct')]);
            }
            if ($c['abandonos'] >= 3 && $c['perdidos'] > 0) {
                $out[] = self::c('alerta', 'esperas', 'Los tiempos de espera provocaron pérdida de clientes: hubo abandonos en el local y clientes que dejaron de venir.',
                    [$ev('Se fueron sin atención', $c['abandonos']), $ev('Espera promedio de los atendidos', $c['espera_media_min'], 'min'), $ev('Clientes que dejaron de venir', $c['perdidos']),
                        $ev('Satisfacción promedio', $c['satisfaccion_media'])]);
            }
        } else {
            $faltan[] = 'Menos de '.self::MINIMOS['llegadas'].' llegadas de clientes: no se evalúan esperas ni capacidad.';
        }

        // 5. Costo laboral vs ingresos (mitad contra mitad del período).
        $serieIng = collect($i['series']['ingresos']);
        $serieLab = collect($i['series']['costo_laboral']);
        if ($serieIng->count() >= 2 * self::MINIMOS['dias']) {
            $mitad = intdiv($serieIng->count(), 2);
            [$i1, $i2] = [$serieIng->take($mitad)->sum('valor'), $serieIng->skip($mitad)->sum('valor')];
            [$l1, $l2] = [$serieLab->take($mitad)->sum('valor'), $serieLab->skip($mitad)->sum('valor')];
            if ($l1 > 0 && $i1 > 0) {
                $gl = 100 * ($l2 - $l1) / $l1;
                $gi = 100 * ($i2 - $i1) / $i1;
                if ($gl - $gi >= 10) {
                    $out[] = self::c('alerta', 'costo_laboral', 'El costo laboral aumentó más que los ingresos entre la primera y la segunda mitad del período.',
                        [$ev('Variación del costo laboral', round($gl, 1), 'pct'), $ev('Variación de los ingresos', round($gi, 1), 'pct')]);
                }
            }
        } else {
            $faltan[] = 'El período tiene menos de '.(2 * self::MINIMOS['dias']).' días: no se compara la evolución de costos e ingresos.';
        }
        if ((float) $e['ingresos'] > 0 && (float) $e['costo_laboral'] / (float) $e['ingresos'] >= 0.6) {
            $out[] = self::c('alerta', 'peso_laboral', 'El costo laboral es muy alto frente a lo que se vende: se lleva más del 60 % de los ingresos.',
                [$ev('Costo laboral', $e['costo_laboral'], 'dinero'), $ev('Ingresos', $e['ingresos'], 'dinero'),
                    $ev('Costo laboral / ingresos', round(100 * (float) $e['costo_laboral'] / (float) $e['ingresos'], 1), 'pct')]);
        }

        // 6. Escenarios que perjudicaron o beneficiaron.
        foreach ($i['escenarios']['lista'] as $x) {
            if ($x['clasificacion'] === 'desfavorable' || $x['clasificacion'] === 'favorable') {
                $m = $x['efectos']['rentabilidad'];
                $out[] = self::c($x['clasificacion'] === 'desfavorable' ? 'alerta' : 'bien', 'escenario',
                    'El escenario «'.$x['nombre'].'» '.($x['clasificacion'] === 'desfavorable' ? 'redujo' : 'mejoró').' la rentabilidad mientras rigió.',
                    [$ev('Margen por hora con el escenario', $m['dentro'], 'dinero'), $ev('Margen por hora sin el escenario', $m['fuera'], 'dinero'),
                        $ev('Variación', $m['variacion_pct'], 'pct'), $ev('Horas de local abierto con el escenario', $x['horas_abiertas'], 'horas')]);
            }
        }

        // 7. Productividad por debajo de lo esperado (solo entre comparables).
        foreach ($i['empleados']['grupos'] as $g) {
            $miembros = $empleados->whereIn('id', $g['empleados'])->filter(fn ($f) => $f['productividad'] !== null && $f['horas'] >= self::MINIMOS['horas_empleado']);
            if ($miembros->count() < 2 || ! $g['comparable']) {
                continue;
            }
            $media = $miembros->avg('productividad');
            foreach ($miembros as $f) {
                if ($media > 0 && $f['productividad'] < 0.7 * $media) {
                    $out[] = self::c('alerta', 'productividad', $f['nombre'].' tuvo una productividad inferior a la esperada para su función ('.mb_strtolower($g['texto']).').',
                        [$ev('Tareas por hora', $f['productividad']), $ev('Promedio de su función', round($media, 2)), $ev('Horas trabajadas', $f['horas'], 'horas'),
                            $ev('Dificultad media de sus tareas', $f['dificultad_media'])]);
                }
            }
        }

        // 8. Garantías, 9. liquidez y 10. conversión.
        if ($t['entregadas'] >= self::MINIMOS['ordenes'] && $t['reingresos_garantia'] / $t['entregadas'] >= 0.1) {
            $out[] = self::c('alerta', 'garantias', 'Muchas reparaciones volvieron por garantía: falló la calidad del taller o del control.',
                [$ev('Reingresos por garantía', $t['reingresos_garantia']), $ev('Órdenes entregadas', $t['entregadas']),
                    $ev('Defectos que pasaron el control', $t['defectos_no_detectados'])]);
        }
        if ($e['liquidez']['dias_en_rojo'] > 0) {
            $out[] = self::c('alerta', 'liquidez', 'Hubo problemas de liquidez simulados: la caja acumulada quedó en negativo.',
                [$ev('Días con caja en negativo', $e['liquidez']['dias_en_rojo']), $ev('Primer día en negativo', $e['liquidez']['primer_dia_en_rojo']),
                    $ev('Peor saldo acumulado', $e['liquidez']['minimo'], 'dinero'), $ev('Pendiente de cobro', $e['caja']['por_cobrar'], 'dinero')]);
        }
        if ($v['consultas'] >= self::MINIMOS['consultas'] && $v['conversion_pct'] !== null && $v['conversion_pct'] < 40) {
            $out[] = self::c('alerta', 'conversion', 'Pocas consultas terminaron en venta.',
                [$ev('Consultas', $v['consultas']), $ev('Ventas', $v['cantidad']), $ev('Conversión', $v['conversion_pct'], 'pct')]);
        }

        return ['lista' => $out, 'sin_datos' => $faltan,
            'nota' => 'Conclusiones calculadas con los indicadores de esta corrida y este período. Si un dato no alcanza, no se concluye.'];
    }

    private static function c(string $nivel, string $clave, string $texto, array $evidencia): array
    {
        return ['nivel' => $nivel, 'clave' => $clave, 'texto' => $texto, 'evidencia' => array_values(array_filter($evidencia, fn ($x) => $x['valor'] !== null))];
    }
}
