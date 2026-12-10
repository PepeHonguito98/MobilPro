<?php

namespace App\Support\Simulacion\Informes;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Escenarios\CatalogoEscenarios;
use App\Support\Simulacion\Personal\CatalogoPersonal;
use App\Support\Simulacion\Personal\Nomina;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Informe empresarial de una corrida (etapa R9): explica cómo le fue al negocio simulado.
 *
 * Criterios (contabilidad de gestión de la simulación, nunca la contabilidad real):
 *  - Ingresos: ventas confirmadas (total cobrable, sin anuladas ni devoluciones) + servicios de
 *    taller al ENTREGAR la orden (importe final de la entrega).
 *  - Costo de lo vendido: costo unitario de cada línea vendida + costo de los repuestos usados en
 *    las órdenes entregadas. Margen bruto = ingresos − costo de lo vendido.
 *  - Gastos: costo laboral devengado (jornadas cerradas, comisiones, bonificaciones y cargas) +
 *    gastos operativos de la simulación. Resultado neto = margen bruto − gastos.
 *  - Caja (aparte): lo cobrado y lo pagado (compras a proveedores, gastos, liquidaciones). Comprar
 *    mercadería es caja e inventario, no costo: el costo aparece cuando se vende.
 * Si un dato no alcanza para un indicador, el indicador queda en null con el motivo.
 */
final class InformeCorrida
{
    public static function generar(SimulacionCorrida $c, ?PeriodoInforme $p = null, array $filtros = []): array
    {
        $p ??= PeriodoInforme::de($c);
        $d = new DatosCorrida($c, $p, $filtros);
        $economia = self::economia($d);
        $ventas = self::ventas($d);
        $taller = self::taller($d);
        $empleados = self::empleados($d, $economia);
        $clientes = self::clientes($d);
        $escenarios = self::escenarios($d);
        $resumen = self::resumen($d, $economia, $ventas, $taller, $clientes);
        $informe = [
            'corrida' => ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'estado' => $c->estado, 'cerrada' => $c->cerrada(), 'escenario' => $c->escenario],
            'periodo' => $p->paraMostrar(),
            'filtros' => $d->filtros,
            'resumen' => $resumen,
            'ventas' => $ventas,
            'taller' => $taller,
            'empleados' => $empleados,
            'clientes' => $clientes,
            'economia' => $economia,
            'escenarios' => $escenarios,
            'series' => self::series($d, $economia),
            'avisos' => array_values(array_unique(array_merge($d->avisos, self::avisosGenerales($d)))),
        ];
        $informe['conclusiones'] = Conclusiones::de($informe);

        return $informe;
    }

    /** Opciones de los filtros (empleados, clientes, productos, servicios, escenarios de la corrida). */
    public static function opciones(SimulacionCorrida $c): array
    {
        $d = new DatosCorrida($c, PeriodoInforme::de($c));
        $productos = [];
        foreach ($d->ventas as $v) {
            foreach ($v->detalles as $x) {
                $productos[$x->producto_tipo.':'.$x->producto_id] = $x->descripcion;
            }
        }
        asort($productos);

        return [
            'periodo' => PeriodoInforme::de($c)->paraMostrar(),
            'empleados' => $d->empleados->map(fn ($e) => ['valor' => (string) $e->id, 'texto' => $e->nombre.' '.$e->apellido])->sortBy('texto')->values(),
            'clientes' => $d->clientes->map(fn ($x) => ['valor' => (string) $x->id, 'texto' => $x->nombre.' '.$x->apellido.' ('.$x->codigo.')'])->sortBy('texto')->values()->take(300),
            'productos' => collect($productos)->map(fn ($t, $k) => ['valor' => $k, 'texto' => $t])->values()->take(300),
            'servicios' => $d->ordenesCorrida->pluck('servicio')->merge($d->entregas->pluck('servicio'))->unique()->sort()->map(fn ($s) => ['valor' => $s, 'texto' => $s])->values(),
            'escenarios' => $d->escenarios->map(fn ($e) => ['valor' => (string) $e->id, 'texto' => $e->nombre])->values(),
        ];
    }

    // ---------------------------------------------------------------- Economía

    private static function economia(DatosCorrida $d): array
    {
        $ventas = '0.00';
        $costoVentas = '0.00';
        $lineasSinCosto = 0;
        $productos = [];
        foreach ($d->ventas as $v) {
            // El descuento de la venta se reparte entre sus líneas (proporcional al subtotal).
            $sub = bcadd((string) ($v->subtotal ?? '0'), '0', 2);
            $factor = bccomp($sub, '0', 2) > 0 ? bcdiv((string) $v->total, $sub, 8) : '1';
            foreach ($v->detalles as $x) {
                [$cant, $ingreso, $costo] = DatosCorrida::linea($x);
                $ingreso = bcmul($ingreso, $factor, 2);
                $ventas = bcadd($ventas, $ingreso, 2);
                $k = $x->producto_tipo.':'.$x->producto_id;
                $productos[$k] ??= ['clave' => $k, 'texto' => $x->descripcion, 'cantidad' => 0, 'ingresos' => '0.00', 'costo' => '0.00', 'sin_costo' => 0];
                $productos[$k]['cantidad'] += $cant;
                $productos[$k]['ingresos'] = bcadd($productos[$k]['ingresos'], $ingreso, 2);
                if ($costo === null) {
                    $lineasSinCosto++;
                    $productos[$k]['sin_costo']++;
                } else {
                    $costoVentas = bcadd($costoVentas, $costo, 2);
                    $productos[$k]['costo'] = bcadd($productos[$k]['costo'], $costo, 2);
                }
            }
            if ($v->detalles->isEmpty()) {
                $ventas = bcadd($ventas, (string) $v->total, 2);
            }
        }
        $servicios = '0.00';
        $costoRepuestos = '0.00';
        $porServicio = [];
        foreach ($d->entregas as $o) {
            $servicios = bcadd($servicios, $o->importe, 2);
            $costoRepuestos = bcadd($costoRepuestos, $o->costo_repuestos, 2);
            $s = $o->servicio;
            $porServicio[$s] ??= ['clave' => $s, 'texto' => $s, 'cantidad' => 0, 'ingresos' => '0.00', 'costo' => '0.00'];
            $porServicio[$s]['cantidad']++;
            $porServicio[$s]['ingresos'] = bcadd($porServicio[$s]['ingresos'], $o->importe, 2);
            $porServicio[$s]['costo'] = bcadd($porServicio[$s]['costo'], $o->costo_repuestos, 2);
        }
        $ingresos = bcadd($ventas, $servicios, 2);
        $costoVendido = bcadd($costoVentas, $costoRepuestos, 2);
        $margen = bcsub($ingresos, $costoVendido, 2);
        $laboral = self::costoLaboral($d);
        $operativos = $d->movimientos->where('tipo', 'gasto')->reduce(fn ($s, $m) => bcadd($s, (string) $m->importe, 2), '0.00');
        $gastos = bcadd($laboral['total'], $operativos, 2);
        $neto = bcsub($margen, $gastos, 2);
        $compras = $d->movimientos->where('tipo', 'compra')->reduce(fn ($s, $m) => bcadd($s, (string) $m->importe, 2), '0.00');
        $cobrado = bcadd($d->ventas->reduce(fn ($s, $v) => bcadd($s, (string) $v->pagado, 2), '0.00'), $d->entregas->reduce(fn ($s, $o) => bcadd($s, $o->pagado, 2), '0.00'), 2);
        $porCobrar = bcadd(
            $d->ventas->reduce(fn ($s, $v) => bcadd($s, max(0, (float) bcsub((string) $v->total, (string) $v->pagado, 2)) > 0 ? bcsub((string) $v->total, (string) $v->pagado, 2) : '0.00', 2), '0.00'),
            $d->entregas->reduce(fn ($s, $o) => bcadd($s, $o->pendiente, 2), '0.00'), 2);
        $sueldosPagados = $d->liquidaciones->where('estado', 'cerrada')->reduce(fn ($s, $l) => bcadd($s, (string) $l->total, 2), '0.00');
        $pagado = bcadd(bcadd($compras, $operativos, 2), $sueldosPagados, 2);
        $pct = fn (string $a, string $b) => bccomp($b, '0', 2) !== 0 ? round(100 * (float) $a / (float) $b, 1) : null;
        // Sin el costo de alguna línea, el margen de ese producto no se informa (no se inventa un 100 %).
        $rent = fn (array $x) => $x + (($x['sin_costo'] ?? 0) > 0
            ? ['margen' => null, 'margen_pct' => null]
            : ['margen' => bcsub($x['ingresos'], $x['costo'], 2), 'margen_pct' => $pct(bcsub($x['ingresos'], $x['costo'], 2), $x['ingresos'])]);

        return [
            'ingresos' => $ingresos,
            'ingresos_ventas' => $ventas,
            'ingresos_servicios' => $servicios,
            'costo_vendido' => $costoVendido,
            'costo_mercaderia' => $costoVentas,
            'costo_repuestos' => $costoRepuestos,
            'margen_bruto' => $margen,
            'margen_bruto_pct' => $pct($margen, $ingresos),
            'costo_laboral' => $laboral['total'],
            'laboral' => $laboral,
            'gastos_operativos' => $operativos,
            'gastos' => $gastos,
            'costos_totales' => bcadd($costoVendido, $gastos, 2),
            'resultado_neto' => $neto,
            'rentabilidad_pct' => $pct($neto, $ingresos),
            'lineas_sin_costo' => $lineasSinCosto,
            'caja' => [
                'cobrado' => $cobrado, 'por_cobrar' => $porCobrar, 'compras' => $compras, 'gastos' => $operativos, 'sueldos_pagados' => $sueldosPagados,
                'pagado' => $pagado, 'neto' => bcsub($cobrado, $pagado, 2),
                'nota' => 'Movimientos de caja de la simulación: cobrar no es ganar y comprar mercadería no es un costo hasta que se vende.',
            ],
            'productos' => collect($productos)->map($rent)->sortByDesc(fn ($x) => (float) $x['ingresos'])->values()->all(),
            'servicios' => collect($porServicio)->map($rent)->sortByDesc(fn ($x) => (float) $x['ingresos'])->values()->all(),
            'liquidez' => self::liquidez($d),
        ];
    }

    /** Costo laboral devengado con los mismos criterios que la nómina (R5). */
    private static function costoLaboral(DatosCorrida $d): array
    {
        $pctCargas = bcdiv((string) SimulacionPersonal::leer()->parametro('cargas_sociales_pct'), '100', 6);
        $porEmpleado = [];
        $porDia = [];
        foreach ($d->jornadas->where('estado', 'cerrada') as $j) {
            $porEmpleado[$j->empleado_id] = bcadd($porEmpleado[$j->empleado_id] ?? '0.00', (string) $j->total, 2);
            $porDia[$j->dia] = bcadd($porDia[$j->dia] ?? '0.00', (string) $j->total, 2);
        }
        $variable = [];
        foreach ($d->comisiones as $x) {
            $v = bcadd((string) $x->importe, bcmul((string) $x->importe, $pctCargas, 8), 2);
            $variable[$x->empleado_id]['comisiones'] = bcadd($variable[$x->empleado_id]['comisiones'] ?? '0.00', (string) $x->importe, 2);
            $porEmpleado[$x->empleado_id] = bcadd($porEmpleado[$x->empleado_id] ?? '0.00', $v, 2);
            $porDia[$x->dia] = bcadd($porDia[$x->dia] ?? '0.00', $v, 2);
        }
        foreach ($d->liquidaciones as $l) {
            if (bccomp((string) $l->bonificaciones, '0', 2) <= 0) {
                continue;
            }
            $v = bcadd((string) $l->bonificaciones, bcmul((string) $l->bonificaciones, $pctCargas, 8), 2);
            $variable[$l->empleado_id]['bonificaciones'] = bcadd($variable[$l->empleado_id]['bonificaciones'] ?? '0.00', (string) $l->bonificaciones, 2);
            $porEmpleado[$l->empleado_id] = bcadd($porEmpleado[$l->empleado_id] ?? '0.00', $v, 2);
            $dia = min(substr((string) $l->hasta, 0, 10), $d->periodo->hasta);
            $porDia[$dia] = bcadd($porDia[$dia] ?? '0.00', $v, 2);
        }

        return [
            'total' => array_reduce($porEmpleado, fn ($s, $v) => bcadd($s, $v, 2), '0.00'),
            'por_empleado' => $porEmpleado,
            'por_dia' => $porDia,
            'variable' => $variable,
            'horas' => round($d->jornadas->where('estado', 'cerrada')->sum('minutos_trabajados') / 60, 1),
        ];
    }

    /** Caja acumulada día por día: días en rojo y cobros pendientes (liquidez simulada). */
    private static function liquidez(DatosCorrida $d): array
    {
        $dias = [];
        foreach ($d->periodo->listaDias() as $dia) {
            $dias[$dia] = 0.0;
        }
        foreach ($d->ventas as $v) {
            $dias[$v->dia] = ($dias[$v->dia] ?? 0) + (float) $v->pagado;
        }
        foreach ($d->entregas as $o) {
            $dias[$o->dia] = ($dias[$o->dia] ?? 0) + (float) $o->pagado;
        }
        foreach ($d->movimientos as $m) {
            $dias[$m->dia] = ($dias[$m->dia] ?? 0) - (float) $m->importe;
        }
        foreach ($d->liquidaciones->where('estado', 'cerrada') as $l) {
            $dia = substr((string) $l->hasta, 0, 10);
            if (isset($dias[$dia])) {
                $dias[$dia] -= (float) $l->total;
            }
        }
        ksort($dias);
        $acum = 0.0;
        $rojo = [];
        $minimo = null;
        $serie = [];
        foreach ($dias as $dia => $neto) {
            $acum += $neto;
            $serie[] = ['clave' => $dia, 'valor' => round($acum, 2)];
            if ($acum < 0) {
                $rojo[] = $dia;
            }
            $minimo = $minimo === null ? $acum : min($minimo, $acum);
        }
        $diferido = $d->escenarios->contains(fn ($e) => collect($e->condiciones)->contains(fn ($x) => in_array($x['tipo'] ?? '', ['liquidez', 'problemas_caja'], true)));

        return ['dias_en_rojo' => count($rojo), 'primer_dia_en_rojo' => $rojo[0] ?? null, 'minimo' => $minimo === null ? null : round($minimo, 2), 'serie' => $serie,
            'escenario_liquidez' => $diferido];
    }

    // ---------------------------------------------------------------- Ventas

    private static function ventas(DatosCorrida $d): array
    {
        $porDia = [];
        $porSemana = [];
        $porMes = [];
        $total = 0.0;
        foreach ($d->ventas as $v) {
            $t = (float) $v->total;
            $total += $t;
            $porDia[$v->dia] = ($porDia[$v->dia] ?? 0) + $t;
            $w = CarbonImmutable::parse($v->dia)->startOfWeek()->format('Y-m-d');
            $porSemana[$w] = ($porSemana[$w] ?? 0) + $t;
            $porMes[substr($v->dia, 0, 7)] = ($porMes[substr($v->dia, 0, 7)] ?? 0) + $t;
        }
        $tVentas = $d->tareas->where('tipo', 'venta')->whereIn('estado', ['completada'])->where('en_periodo', true);
        $concretadas = $tVentas->filter(fn ($t) => ($t->datos['concretada'] ?? null) === true)->count();
        $noConcretadas = $tVentas->filter(fn ($t) => ($t->datos['concretada'] ?? null) === false)->count();
        $sinCompraEventos = $d->eventos->where('codigo', 'cliente.sin_compra')->count();
        $abandonosMostrador = $d->esperas->where('tipo', 'venta')->where('estado', 'abandono')->count();
        $consultas = $concretadas + $noConcretadas;
        if ($consultas === 0) { // modo escenario (sin empleados): consultas por eventos
            $consultas = $d->ventas->count() + $sinCompraEventos;
            $noConcretadas = $sinCompraEventos;
        }
        $empleados = $d->empleados;
        $porEmpleado = $d->ventas->groupBy(fn ($v) => $v->empleado_id ?? 0)->map(function ($g, $id) use ($empleados, $d) {
            $e = $empleados[$id] ?? null;

            return ['clave' => (string) $id, 'texto' => $e ? $e->nombre.' '.$e->apellido : 'Sin empleado (modo escenario)', 'cantidad' => $g->count(),
                'importe' => round($g->sum(fn ($v) => (float) $v->total), 2),
                'comisiones' => round($d->comisiones->where('empleado_id', (int) $id)->where('concepto', 'venta')->sum(fn ($x) => (float) $x->importe), 2)];
        })->sortByDesc('importe')->values()->all();
        $clientes = $d->clientes;
        $perfiles = DB::connection(ModoDemo::CONEXION)->table('simulacion_perfiles_cliente')->pluck('nombre', 'id');
        $porTipo = $d->ventas->groupBy(function ($v) use ($clientes, $perfiles) {
            $cv = $v->cliente_virtual_id ? ($clientes[$v->cliente_virtual_id] ?? null) : null;

            return $cv ? ($perfiles[$cv->perfil_id] ?? ($cv->origen === 'manual' ? 'Creado a mano' : 'Sin perfil')) : 'Cliente de la demo (sin perfil virtual)';
        })->map(fn ($g, $k) => ['clave' => $k, 'texto' => $k, 'cantidad' => $g->count(), 'importe' => round($g->sum(fn ($v) => (float) $v->total), 2)])
            ->sortByDesc('importe')->values()->all();
        $perdidas = $noConcretadas + $abandonosMostrador;

        return [
            'cantidad' => $d->ventas->count(),
            'importe' => round($total, 2),
            'ticket_promedio' => $d->ventas->count() > 0 ? round($total / $d->ventas->count(), 2) : null,
            'unidades' => $d->ventas->sum(fn ($v) => $v->detalles->sum(fn ($x) => (float) $x->cantidad - (float) ($x->cantidad_devuelta ?? 0))),
            'perdidas' => $perdidas,
            'no_concretadas' => $noConcretadas,
            'abandonos_mostrador' => $abandonosMostrador,
            'consultas' => $consultas,
            'conversion_pct' => $consultas > 0 ? round(100 * $d->ventas->count() / max($consultas, $d->ventas->count()), 1) : null,
            'por_dia' => self::puntos($porDia, $d->periodo->listaDias()),
            'por_semana' => self::puntos($porSemana),
            'por_mes' => self::puntos($porMes),
            'por_empleado' => $porEmpleado,
            'por_tipo_cliente' => $porTipo,
        ];
    }

    // ---------------------------------------------------------------- Taller

    private static function taller(DatosCorrida $d): array
    {
        $ev = $d->eventos;
        $cuenta = fn (string $codigo) => $ev->where('codigo', $codigo)->count();
        $finales = ['entregado', 'cancelado', 'sin_reparacion', 'abandonada'];
        $pendientes = $d->ordenesCorrida->reject(fn ($o) => in_array($o->estado, $finales, true));
        if ($d->filtrado()) {
            $pendientes = $pendientes->only($d->recibidas->keys()->all());
        }
        $taller = $d->tareas->whereIn('tipo', ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad'])->where('estado', 'completada')->where('en_periodo', true);
        $reparaciones = $d->tareas->where('tipo', 'reparacion')->where('estado', 'completada')->where('en_periodo', true);
        $defectos = $reparaciones->filter(fn ($t) => $t->con_error)->count();
        $tiempos = $d->entregas->map(function ($o) use ($d) {
            if (! $o->fecha_ingreso) {
                return null;
            }
            $ingreso = CarbonImmutable::parse((string) $o->fecha_ingreso, 'UTC');
            $entrega = CarbonImmutable::parse((string) $o->hora, $d->periodo->zona)->utc();

            return max(0, $ingreso->diffInMinutes($entrega, false));
        })->filter(fn ($x) => $x !== null);
        $esperas = $d->esperas->where('tipo', 'recepcion')->where('estado', 'atendido')->filter(fn ($e) => $e->atendido)
            ->map(fn ($e) => CarbonImmutable::parse((string) $e->llegada, 'UTC')->diffInMinutes(CarbonImmutable::parse((string) $e->atendido, 'UTC')));
        $empleados = $d->empleados;
        $porTecnico = $taller->groupBy('empleado_id')->map(function ($g, $id) use ($empleados, $d) {
            $e = $empleados[$id] ?? null;
            $min = (int) $d->jornadas->where('empleado_id', (int) $id)->where('estado', 'cerrada')->sum('minutos_trabajados');

            return ['clave' => (string) $id, 'texto' => $e ? $e->nombre.' '.$e->apellido : '—', 'ordenes' => $g->pluck('sujeto_id')->unique()->count(),
                'reparaciones' => $g->where('tipo', 'reparacion')->count(), 'tareas' => $g->count(), 'minutos' => (int) $g->sum('minutos_reales'),
                'por_hora' => $min > 0 ? round($g->count() / ($min / 60), 2) : null,
                'especialidades' => $e ? self::especialidades($e) : '—'];
        })->sortByDesc('tareas')->values()->all();
        $aprobadas = $cuenta('cotizacion.aprobada');
        $rechazadas = $cuenta('cotizacion.rechazada');

        return [
            'recibidas' => $d->recibidas->count(),
            'diagnosticadas' => $cuenta('orden.diagnosticada'),
            'finalizadas' => $cuenta('orden.reparada'),
            'entregadas' => $d->entregas->count(),
            'pendientes' => $pendientes->count(),
            'pendientes_por_estado' => $pendientes->countBy('estado')->all(),
            'canceladas' => $d->recibidas->whereIn('estado', ['cancelado', 'sin_reparacion'])->count(),
            'tiempo_reparacion_horas' => $tiempos->isNotEmpty() ? round($tiempos->avg() / 60, 1) : null,
            'tiempo_espera_min' => $esperas->isNotEmpty() ? round($esperas->avg(), 1) : null,
            'tiempo_efectivo_horas' => round($taller->sum('minutos_reales') / 60, 1),
            'reparaciones_exito' => max(0, $reparaciones->count() - $defectos) + ($d->tareas->isEmpty() ? $cuenta('orden.reparada') : 0),
            'reparaciones_fallidas' => $defectos + $d->recibidas->where('estado', 'sin_reparacion')->count(),
            'reingresos_garantia' => $cuenta('garantia.reingreso'),
            'errores_control' => $cuenta('orden.control_rechazado') + $d->tareas->where('tipo', 'control_calidad')->filter(fn ($t) => $t->con_error)->count(),
            'defectos_no_detectados' => $reparaciones->filter(fn ($t) => $t->con_error && $t->error_detectado === false)->count(),
            'cotizaciones_enviadas' => $cuenta('cotizacion.enviada'),
            'cotizaciones_aceptadas' => $aprobadas,
            'cotizaciones_rechazadas' => $rechazadas,
            'aceptacion_pct' => ($aprobadas + $rechazadas) > 0 ? round(100 * $aprobadas / ($aprobadas + $rechazadas), 1) : null,
            'entregas_atrasadas' => $cuenta('vencimiento.entrega_atrasada'),
            'por_tecnico' => $porTecnico,
            'carga' => self::carga($d),
        ];
    }

    /** Órdenes abiertas al final de cada día (recibidas − entregadas/cerradas, de la corrida). */
    private static function carga(DatosCorrida $d): array
    {
        $recib = $d->eventos->where('codigo', 'orden.recibida')->countBy('dia');
        $entreg = $d->eventos->where('codigo', 'orden.entregada')->countBy('dia');
        $abiertas = 0;
        $out = [];
        foreach ($d->periodo->listaDias() as $dia) {
            $abiertas += ($recib[$dia] ?? 0) - ($entreg[$dia] ?? 0);
            $out[] = ['clave' => $dia, 'valor' => max(0, $abiertas)];
        }

        return $out;
    }

    // ---------------------------------------------------------------- Empleados

    private static function empleados(DatosCorrida $d, array $economia): array
    {
        $filas = [];
        $ahora = SimulacionReloj::leer()->instante;
        foreach ($d->empleados as $e) {
            $suyas = $d->tareas->where('empleado_id', $e->id);
            $hechas = $suyas->where('estado', 'completada')->where('en_periodo', true);
            $jornadas = $d->jornadas->where('empleado_id', $e->id);
            $min = (int) $jornadas->where('estado', 'cerrada')->sum('minutos_trabajados');
            $productivo = (int) $hechas->sum('minutos_reales');
            $ventas = $d->ventas->where('empleado_id', $e->id);
            $reparadas = $hechas->where('tipo', 'reparacion')->pluck('sujeto_id')->unique();
            $servicios = $d->entregas->only($reparadas->all());
            $atribuible = round($ventas->sum(fn ($v) => (float) $v->total) + $servicios->sum(fn ($o) => (float) $o->importe - (float) $o->costo_repuestos), 2);
            $costo = (float) ($economia['laboral']['por_empleado'][$e->id] ?? 0);
            $genera = $ventas->isNotEmpty() || $servicios->isNotEmpty();
            $objetivos = self::objetivos($d, $e);
            $filas[] = [
                'id' => $e->id, 'nombre' => $e->nombre.' '.$e->apellido, 'rol' => $e->rol, 'rol_texto' => CatalogoPersonal::ROLES[$e->rol]['texto'] ?? $e->rol,
                'especialidades' => self::especialidades($e), 'especialidades_lista' => $e->especialidades,
                'tareas' => $hechas->count(), 'pendientes' => $suyas->whereIn('estado', ['en_curso', 'intervencion'])->count(),
                'rechazadas' => $suyas->where('estado', 'fallida')->where('en_periodo', true)->count(),
                'horas' => round($min / 60, 1), 'horas_productivas' => round($productivo / 60, 1),
                'horas_improductivas' => $min > 0 ? round(max(0, $min - $productivo) / 60, 1) : null,
                'utilizacion_pct' => $min > 0 ? round(min(100, 100 * $productivo / $min), 1) : null,
                'productividad' => $min > 0 ? round($hechas->count() / ($min / 60), 2) : null,
                'dificultad_media' => $hechas->isNotEmpty() ? round($hechas->avg('dificultad'), 1) : null,
                'errores' => $hechas->filter(fn ($t) => $t->con_error)->count(),
                'intervenciones' => $suyas->filter(fn ($t) => $t->requiere_intervencion)->count(),
                'objetivos' => $objetivos,
                'comisiones' => round((float) ($economia['laboral']['variable'][$e->id]['comisiones'] ?? 0), 2),
                'bonificaciones' => round((float) ($economia['laboral']['variable'][$e->id]['bonificaciones'] ?? 0), 2),
                'costo_laboral' => round($costo, 2),
                'ingreso_atribuible' => $genera ? $atribuible : null,
                'resultado_atribuible' => $genera ? round($atribuible - $costo, 2) : null,
                'nota_atribuible' => $genera ? 'Ventas propias + servicios de las reparaciones que hizo (menos repuestos), menos su costo laboral. Aproximado: el resto del equipo también participa.'
                    : 'Su trabajo no genera ingresos directos (recepción, administración, control): no se calcula un resultado propio.',
            ];
        }

        return ['filas' => $filas, 'grupos' => self::gruposComparables($filas), 'en_vivo' => $ahora !== null];
    }

    /** Agrupa por rol; dentro del rol separa especialidades distintas (no se comparan directo). */
    private static function gruposComparables(array $filas): array
    {
        $grupos = [];
        foreach (collect($filas)->groupBy('rol') as $rol => $g) {
            $porEsp = $g->groupBy(fn ($f) => collect($f['especialidades_lista'])->sort()->implode(',') ?: 'general');
            $prom = $g->pluck('productividad')->filter(fn ($x) => $x !== null);
            $grupos[] = [
                'rol' => $rol, 'texto' => CatalogoPersonal::ROLES[$rol]['texto'] ?? $rol, 'empleados' => $g->pluck('id')->all(),
                'productividad_media' => $prom->isNotEmpty() ? round($prom->avg(), 2) : null,
                'comparable' => $porEsp->count() <= 1,
                'advertencia' => $porEsp->count() > 1
                    ? 'Tienen especialidades distintas ('.$porEsp->keys()->map(fn ($k) => $k === 'general' ? 'generalista' : $k)->implode(' / ').'): los trabajos no son de la misma dificultad ni tipo; la comparación es orientativa.'
                    : null,
            ];
        }

        return $grupos;
    }

    private static function objetivos(DatosCorrida $d, object $e): array
    {
        $metas = collect($e->objetivos ?? []);
        if ($metas->isEmpty()) {
            return ['definidos' => 0, 'cumplidos' => 0, 'detalle' => []];
        }
        $detalle = [];
        foreach ($metas as $o) {
            $tipo = $o['tipo'] ?? '';
            if (! isset(CatalogoPersonal::OBJETIVOS[$tipo])) {
                continue;
            }
            $deTipo = $d->tareas->where('empleado_id', $e->id)->where('estado', 'completada')->where('en_periodo', true)->where('tipo', CatalogoPersonal::OBJETIVOS[$tipo]['tarea']);
            if (str_starts_with($tipo, 'ventas')) {
                $deTipo = $deTipo->filter(fn ($t) => ($t->datos['concretada'] ?? false) === true);
            }
            $logrado = $tipo === 'ventas_importe' ? round((float) $deTipo->sum(fn ($t) => (float) $t->importe), 2) : $deTipo->count();
            // Meta mensual: en un período más corto o más largo se compara proporcional a los días.
            $meta = round((float) ($o['meta'] ?? 0) * max(1, $d->periodo->dias()) / 30, 2);
            $detalle[] = ['texto' => CatalogoPersonal::OBJETIVOS[$tipo]['texto'], 'meta_mensual' => (float) ($o['meta'] ?? 0), 'meta_periodo' => $meta, 'logrado' => $logrado,
                'cumplido' => $logrado >= $meta];
        }

        return ['definidos' => count($detalle), 'cumplidos' => collect($detalle)->where('cumplido', true)->count(), 'detalle' => $detalle];
    }

    private static function especialidades(object $e): string
    {
        $l = collect($e->especialidades ?? [])->map(fn ($k) => CatalogoPersonal::ESPECIALIDADES[$k]['texto'] ?? $k);

        return $l->isEmpty() ? 'Generalista' : $l->implode(', ');
    }

    // ---------------------------------------------------------------- Clientes

    private static function clientes(DatosCorrida $d): array
    {
        $h = $d->historial;
        $cuenta = fn (string $t) => $h->where('tipo', $t)->count();
        $participantes = $h->pluck('cliente_virtual_id')->merge($d->esperas->pluck('cliente_virtual_id'))->filter()->unique();
        $nuevos = $d->clientes->filter(fn ($x) => (int) $x->corrida_id === $d->corrida->id && $h->where('cliente_virtual_id', $x->id)->whereIn('tipo', ['visita'])->isNotEmpty())->count();
        $recurrentes = $h->where('tipo', 'regreso')->pluck('cliente_virtual_id')->unique()->count();
        $sat = $participantes->map(fn ($id) => $d->clientes[$id]->satisfaccion ?? null)->filter(fn ($x) => $x !== null);
        $gasto = $h->whereIn('tipo', ['pago', 'pago_pendiente'])->groupBy('cliente_virtual_id')->map(fn ($g) => $g->sum(fn ($x) => (float) $x->importe));
        $visitas = $h->whereIn('tipo', ['visita', 'regreso'])->groupBy('cliente_virtual_id');
        $intervalos = $visitas->map(function ($g) {
            $t = $g->pluck('instante')->map(fn ($x) => CarbonImmutable::parse((string) $x, 'UTC'))->sort()->values();
            $dif = [];
            for ($i = 1; $i < $t->count(); $i++) {
                $dif[] = $t[$i - 1]->diffInHours($t[$i]) / 24;
            }

            return $dif;
        })->flatten();
        $acept = $cuenta('cotizacion_aceptada');
        $rech = $cuenta('cotizacion_rechazada');
        $abandonos = $d->esperas->where('estado', 'abandono')->count();
        $llegadas = $d->esperas->count();
        $esperaAt = $d->esperas->where('estado', 'atendido')->filter(fn ($e) => $e->atendido)
            ->map(fn ($e) => CarbonImmutable::parse((string) $e->llegada, 'UTC')->diffInMinutes(CarbonImmutable::parse((string) $e->atendido, 'UTC')));

        return [
            'participantes' => $participantes->count(),
            'atendidos' => $d->esperas->where('estado', 'atendido')->count(),
            'llegadas' => $llegadas,
            'nuevos' => $nuevos,
            'recurrentes' => $recurrentes,
            'perdidos' => $cuenta('perdido'),
            'satisfechos' => $sat->filter(fn ($x) => $x >= 70)->count(),
            'insatisfechos' => $sat->filter(fn ($x) => $x < 40)->count(),
            'satisfaccion_media' => $sat->isNotEmpty() ? round($sat->avg(), 1) : null,
            'fidelidad_media' => $participantes->isNotEmpty() ? round($participantes->map(fn ($id) => $d->clientes[$id]->fidelidad ?? null)->filter(fn ($x) => $x !== null)->avg() ?? 0, 1) : null,
            'presupuestos_aceptados' => $acept,
            'presupuestos_rechazados' => $rech,
            'abandonos' => $abandonos,
            'abandono_pct' => $llegadas > 0 ? round(100 * $abandonos / $llegadas, 1) : null,
            'espera_media_min' => $esperaAt->isNotEmpty() ? round($esperaAt->avg(), 1) : null,
            'reclamos' => $d->reclamos->whereIn('tipo', ['queja', 'reclamo'])->count(),
            'garantias' => $d->reclamos->where('tipo', 'garantia')->count(),
            'reclamos_resueltos' => $d->reclamos->where('estado', 'resuelto')->count(),
            'gasto_promedio' => $gasto->isNotEmpty() ? round($gasto->avg(), 2) : null,
            'frecuencia_regreso_dias' => $intervalos->isNotEmpty() ? round($intervalos->avg(), 1) : null,
            'por_dia' => self::puntos($h->whereIn('tipo', ['visita', 'regreso'])->countBy('dia')->all(), $d->periodo->listaDias()),
            'abandonos_por_dia' => self::puntos($d->esperas->where('estado', 'abandono')->countBy('dia')->all(), $d->periodo->listaDias()),
        ];
    }

    // ---------------------------------------------------------------- Escenarios

    /**
     * Para cada escenario: compara la operación DENTRO de su ventana con la del resto del
     * período, por hora de local abierto. Si alguna de las dos ventanas tiene menos de 2 horas
     * abiertas, el efecto queda como «datos insuficientes» (no se inventa).
     */
    private static function escenarios(DatosCorrida $d): array
    {
        if ($d->escenarios->isEmpty()) {
            return ['lista' => [], 'nota' => 'No rigió ningún escenario en el período.'];
        }
        $cal = RelojVirtual::calendario($d->corrida);
        $ini = $d->periodo->inicioSimulado();
        $fin = $d->periodo->finSimulado();
        $lista = [];
        foreach ($d->escenarios as $e) {
            $dentro = fn ($t) => $t >= $e->desde && $t < $e->hasta;
            $hDentro = $cal->horasAbiertas($e->desde, $e->hasta);
            $hFuera = max(0, $cal->horasAbiertas($ini, $fin) - $hDentro);
            $m = self::metricasVentana($d, $dentro);
            $mf = self::metricasVentana($d, fn ($t) => ! $dentro($t));
            $efectos = [];
            $suficiente = $hDentro >= 2 && $hFuera >= 2;
            foreach (['demanda' => ['Clientes que llegan por hora', false], 'ventas' => ['Ventas por hora ($)', false], 'costos' => ['Compras y gastos por hora ($)', true],
                'productividad' => ['Tareas completadas por hora', false], 'satisfaccion' => ['Cambio de satisfacción por experiencia', false],
                'rentabilidad' => ['Margen por hora (ingresos − costo de lo vendido − gastos operativos)', false]] as $k => [$texto, $inverso]) {
                $a = $k === 'satisfaccion' ? $m[$k] : ($hDentro > 0 ? $m[$k] / $hDentro : null);
                $b = $k === 'satisfaccion' ? $mf[$k] : ($hFuera > 0 ? $mf[$k] / $hFuera : null);
                $var = $suficiente && $a !== null && $b !== null && abs($b) > 0.0001 ? round(100 * ($a - $b) / abs($b), 1) : null;
                $efecto = $var === null ? 'insuficiente' : (abs($var) < 10 ? 'neutro' : ((($var > 0) xor $inverso) ? 'favorable' : 'desfavorable'));
                $efectos[$k] = ['texto' => $texto, 'dentro' => $a === null ? null : round($a, 2), 'fuera' => $b === null ? null : round($b, 2), 'variacion_pct' => $var, 'efecto' => $efecto];
            }
            $r = $efectos['rentabilidad']['efecto'];
            $lista[] = [
                'id' => $e->id, 'nombre' => $e->nombre, 'origen' => $e->origen, 'prioridad' => $e->prioridad,
                'condiciones' => collect($e->condiciones)->map(fn ($c) => ['tipo' => $c['tipo'] ?? '', 'texto' => CatalogoEscenarios::CONDICIONES[$c['tipo'] ?? '']['texto'] ?? ($c['tipo'] ?? ''),
                    'intensidad' => (int) ($c['intensidad'] ?? 3)])->values()->all(),
                'intensidad_max' => (int) collect($e->condiciones)->max('intensidad'),
                'desde' => $e->desde->setTimezone($d->periodo->zona)->format('Y-m-d H:i'), 'hasta' => $e->hasta->setTimezone($d->periodo->zona)->format('Y-m-d H:i'),
                'duracion_horas' => round($e->desde->diffInMinutes($e->hasta) / 60, 1), 'horas_abiertas' => round($hDentro, 1), 'horas_abiertas_resto' => round($hFuera, 1),
                'efectos' => $efectos, 'suficiente' => $suficiente,
                'veredicto' => ! $suficiente ? 'Datos insuficientes para medir su efecto (hace falta operación dentro y fuera del escenario).'
                    : match ($r) {
                        'favorable' => 'Benefició al negocio: el margen por hora fue mayor mientras rigió.',
                        'desfavorable' => 'Perjudicó al negocio: el margen por hora fue menor mientras rigió.',
                        'neutro' => 'Sin un efecto claro sobre el margen (variación menor al 10 %).',
                        default => 'No se pudo medir el efecto sobre el margen.',
                    },
                'clasificacion' => $suficiente ? $r : 'insuficiente',
            ];
        }

        return ['lista' => $lista, 'nota' => 'Se compara cada escenario con el resto del período por hora de local abierto. Varios escenarios a la vez se influyen entre sí: el efecto es orientativo.'];
    }

    /** Totales de una ventana de tiempo (filtro por instante UTC). */
    private static function metricasVentana(DatosCorrida $d, callable $dentro): array
    {
        $local = fn ($hora) => CarbonImmutable::parse((string) $hora, $d->periodo->zona)->utc();
        $utc = fn ($x) => CarbonImmutable::parse((string) $x, 'UTC');
        $ventasIds = $d->eventos->where('codigo', 'venta.confirmada')->filter(fn ($e) => $dentro($local($e->hora)))->pluck('sujeto_id')->map(fn ($x) => (int) $x)->all();
        $ventas = $d->ventas->only($ventasIds);
        $ingresoVentas = $ventas->sum(fn ($v) => (float) $v->total);
        $costoVentas = $ventas->sum(fn ($v) => $v->detalles->sum(fn ($x) => (float) (DatosCorrida::linea($x)[2] ?? 0)));
        $entregas = $d->entregas->filter(fn ($o) => $dentro($local($o->hora)));
        $mov = $d->movimientos->filter(fn ($m) => $dentro($utc($m->instante)));
        $gastos = (float) $mov->where('tipo', 'gasto')->sum(fn ($m) => (float) $m->importe);
        $hist = $d->historial->filter(fn ($h) => $dentro($utc($h->instante)));
        $delta = $hist->filter(fn ($h) => (int) $h->satisfaccion_delta !== 0);

        return [
            'demanda' => (float) $hist->whereIn('tipo', ['visita', 'regreso'])->count() + ($d->historial->isEmpty() ? $d->esperas->filter(fn ($e) => $dentro($utc($e->llegada)))->count() : 0),
            'ventas' => $ingresoVentas,
            'costos' => (float) $mov->sum(fn ($m) => (float) $m->importe),
            'productividad' => (float) $d->tareas->where('estado', 'completada')->filter(fn ($t) => $t->fin && $dentro($utc($t->fin)))->count(),
            'satisfaccion' => $delta->isNotEmpty() ? round($delta->avg('satisfaccion_delta'), 2) : null,
            'rentabilidad' => $ingresoVentas - $costoVentas + $entregas->sum(fn ($o) => (float) $o->importe - (float) $o->costo_repuestos) - $gastos,
        ];
    }

    // ---------------------------------------------------------------- Resumen, series, avisos

    private static function resumen(DatosCorrida $d, array $eco, array $ventas, array $taller, array $clientes): array
    {
        return [
            'ingresos' => $eco['ingresos'], 'gastos' => $eco['costos_totales'], 'resultado' => $eco['resultado_neto'], 'rentabilidad_pct' => $eco['rentabilidad_pct'],
            'ventas' => $ventas['cantidad'], 'ventas_importe' => $eco['ingresos_ventas'], 'reparaciones' => $taller['entregadas'], 'reparaciones_importe' => $eco['ingresos_servicios'],
            'ordenes_recibidas' => $taller['recibidas'], 'ordenes_terminadas' => $taller['finalizadas'], 'ordenes_pendientes' => $taller['pendientes'], 'ordenes_canceladas' => $taller['canceladas'],
            'clientes_atendidos' => $clientes['atendidos'], 'clientes_perdidos' => $clientes['perdidos'], 'clientes_recurrentes' => $clientes['recurrentes'],
            'reclamos' => $clientes['reclamos'], 'garantias' => $clientes['garantias'] + $taller['reingresos_garantia'] - min($clientes['garantias'], $taller['reingresos_garantia']),
            'costo_laboral' => $eco['costo_laboral'], 'costo_inventario' => $eco['costo_vendido'], 'costo_operativo' => $eco['gastos_operativos'],
        ];
    }

    private static function series(DatosCorrida $d, array $eco): array
    {
        $dias = $d->periodo->listaDias();
        $ingresos = array_fill_keys($dias, 0.0);
        $costos = array_fill_keys($dias, 0.0);
        foreach ($d->ventas as $v) {
            $ingresos[$v->dia] = ($ingresos[$v->dia] ?? 0) + (float) $v->total;
            $costos[$v->dia] = ($costos[$v->dia] ?? 0) + $v->detalles->sum(fn ($x) => (float) (DatosCorrida::linea($x)[2] ?? 0));
        }
        foreach ($d->entregas as $o) {
            $ingresos[$o->dia] = ($ingresos[$o->dia] ?? 0) + (float) $o->importe;
            $costos[$o->dia] = ($costos[$o->dia] ?? 0) + (float) $o->costo_repuestos;
        }
        foreach ($d->movimientos->where('tipo', 'gasto') as $m) {
            $costos[$m->dia] = ($costos[$m->dia] ?? 0) + (float) $m->importe;
        }
        foreach ($eco['laboral']['por_dia'] as $dia => $v) {
            $costos[$dia] = ($costos[$dia] ?? 0) + (float) $v;
        }
        $resultado = [];
        foreach ($dias as $dia) {
            $resultado[$dia] = ($ingresos[$dia] ?? 0) - ($costos[$dia] ?? 0);
        }
        $productividad = [];
        foreach ($dias as $dia) {
            $min = (int) $d->jornadas->where('dia', $dia)->where('estado', 'cerrada')->sum('minutos_trabajados');
            $hechas = $d->tareas->where('estado', 'completada')->where('dia_fin', $dia)->count();
            $productividad[$dia] = $min > 0 ? round($hechas / ($min / 60), 2) : 0;
        }

        return [
            'ingresos' => self::puntos($ingresos, $dias),
            'costos' => self::puntos($costos, $dias),
            'resultado' => self::puntos($resultado, $dias),
            'costo_laboral' => self::puntos($eco['laboral']['por_dia'], $dias),
            'productividad' => self::puntos($productividad, $dias),
        ];
    }

    private static function avisosGenerales(DatosCorrida $d): array
    {
        $a = [];
        if (! $d->corrida->cerrada()) {
            $a[] = 'La corrida sigue abierta: los resultados son parciales y cambian a medida que avanza.';
        }
        if ($d->ventas->isEmpty() && $d->entregas->isEmpty() && $d->tareas->isEmpty() && $d->historial->isEmpty()) {
            $a[] = 'No hay operaciones confirmadas en el período elegido.';
        }
        $sinCosto = $d->ventas->flatMap(fn ($v) => $v->detalles)->filter(fn ($x) => DatosCorrida::linea($x)[2] === null)->count();
        if ($sinCosto > 0) {
            $a[] = "{$sinCosto} línea(s) de venta de artículos sin costo cargado: no entran en el costo de lo vendido, así que el margen bruto y el resultado están sobrestimados.";
        }
        $estimadas = $d->movimientos->where('tipo', 'compra')->filter(fn ($m) => ($m->datos['estimado'] ?? false) === true)->count();
        if ($estimadas > 0) {
            $a[] = "{$estimadas} compra(s) a proveedores con costo estimado (artículo sin costo de proveedor cargado).";
        }

        return $a;
    }

    /** @return list<array{clave: string, valor: float}> */
    private static function puntos(array $mapa, ?array $claves = null): array
    {
        $claves ??= collect(array_keys($mapa))->sort()->values()->all();

        return array_map(fn ($k) => ['clave' => $k, 'valor' => round((float) ($mapa[$k] ?? 0), 2)], $claves);
    }

    /** Indicadores planos para comparar corridas (y para la foto al cerrar). */
    public static function indicadores(array $i): array
    {
        $e = $i['economia'];
        $emp = collect($i['empleados']['filas']);

        return [
            'ingresos' => (float) $e['ingresos'], 'gastos' => (float) $e['costos_totales'], 'resultado' => (float) $e['resultado_neto'], 'rentabilidad_pct' => $e['rentabilidad_pct'],
            'margen_bruto' => (float) $e['margen_bruto'], 'costo_laboral' => (float) $e['costo_laboral'], 'gastos_operativos' => (float) $e['gastos_operativos'],
            'ventas' => $i['ventas']['cantidad'], 'ventas_importe' => (float) $e['ingresos_ventas'], 'ticket_promedio' => $i['ventas']['ticket_promedio'],
            'conversion_pct' => $i['ventas']['conversion_pct'],
            'clientes' => $i['clientes']['participantes'], 'clientes_perdidos' => $i['clientes']['perdidos'], 'abandonos' => $i['clientes']['abandonos'],
            'satisfaccion' => $i['clientes']['satisfaccion_media'],
            'reparaciones' => $i['taller']['entregadas'], 'ordenes_pendientes' => $i['taller']['pendientes'], 'tiempo_reparacion_horas' => $i['taller']['tiempo_reparacion_horas'],
            'productividad' => $emp->pluck('productividad')->filter(fn ($x) => $x !== null)->avg() !== null ? round($emp->pluck('productividad')->filter(fn ($x) => $x !== null)->avg(), 2) : null,
            'horas_trabajadas' => (float) $e['laboral']['horas'],
            'reclamos' => $i['clientes']['reclamos'], 'garantias' => $i['resumen']['garantias'],
            'escenarios' => count($i['escenarios']['lista']),
        ];
    }

    /** Foto compacta para guardar al cerrar una corrida (se conserva aunque se reinicie la demo). */
    public static function foto(SimulacionCorrida $c): array
    {
        $i = self::generar($c);

        return ['periodo' => $i['periodo'], 'indicadores' => self::indicadores($i), 'series' => ['ingresos' => $i['series']['ingresos'], 'resultado' => $i['series']['resultado']],
            'escenarios' => collect($i['escenarios']['lista'])->pluck('nombre')->all(), 'calculado' => now()->toIso8601String()];
    }

    public static function nominaVerificada(SimulacionCorrida $c, PeriodoInforme $p): string
    {
        return Nomina::costos($c->id, $p->desde, $p->hasta)['total'];
    }
}
