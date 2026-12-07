<?php

namespace App\Support\Simulacion\Corridas;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionReloj;
use App\Models\Venta;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Personal\Nomina;
use App\Support\Simulacion\Personal\Personal;
use Illuminate\Support\Facades\DB;

/**
 * Resultados de una corrida (etapa R2), calculados SOLO con lo que la corrida registró:
 * sus ciclos y sus eventos (cada evento tiene corrida y un código estable). Así dos
 * corridas sobre la misma base demo nunca se mezclan.
 *
 * Cada indicador dice si está disponible. Los que todavía no se pueden calcular con
 * datos propios de la corrida (ingresos de caja, gastos, rentabilidad, productividad) se
 * informan como pendientes, con el motivo: no se inventan.
 */
final class ResultadosCorrida
{
    /** Código de evento → [grupo, clave, texto]. */
    public const CONTADORES = [
        'venta.confirmada' => ['ventas', 'cantidad', 'Ventas confirmadas'],
        'orden.recibida' => ['reparaciones', 'recibidas', 'Equipos recibidos'],
        'orden.diagnosticada' => ['reparaciones', 'diagnosticadas', 'Diagnósticos'],
        'cotizacion.enviada' => ['reparaciones', 'cotizaciones', 'Cotizaciones enviadas'],
        'cotizacion.aprobada' => ['reparaciones', 'aprobadas', 'Cotizaciones aprobadas'],
        'cotizacion.rechazada' => ['reparaciones', 'rechazadas', 'Cotizaciones rechazadas'],
        'orden.reparada' => ['reparaciones', 'reparadas', 'Reparaciones terminadas'],
        'orden.entregada' => ['reparaciones', 'entregadas', 'Equipos entregados'],
        'stock.ingreso' => ['inventario', 'ingresos', 'Ingresos de mercadería'],
        'stock.ajuste' => ['inventario', 'ajustes', 'Ajustes de stock'],
        'stock.repuesto' => ['inventario', 'repuestos', 'Repuestos usados en reparaciones'],
        'vencimiento.entrega_atrasada' => ['incidencias', 'entregas_atrasadas', 'Entregas atrasadas'],
        'vencimiento.cotizacion' => ['incidencias', 'cotizaciones_vencidas', 'Cotizaciones vencidas sin respuesta'],
        'garantia.vencida' => ['incidencias', 'garantias_terminadas', 'Garantías terminadas'],
    ];

    public const PENDIENTES = [
        'ingresos' => ['Ingresos de caja', 'Requiere vincular los movimientos de caja a la corrida (informes comparativos, etapa R9).'],
        'gastos' => ['Gastos', 'El simulador todavía no genera gastos (comportamiento empresarial, etapas R3–R7).'],
        'rentabilidad' => ['Rentabilidad', 'Depende de ingresos y gastos de la corrida (etapa R9).'],
        'productividad' => ['Productividad', 'Se calcula cuando la corrida usa empleados virtuales (modo empleados).'],
    ];

    public static function calcular(SimulacionCorrida $c): array
    {
        $demo = DB::connection(ModoDemo::CONEXION);
        $ciclos = $demo->table('simulacion_ciclos')->where('corrida_id', $c->id)->selectRaw('estado, count(*) as n')->groupBy('estado')->pluck('n', 'estado')->map(fn ($n) => (int) $n);
        $codigos = $demo->table('simulacion_eventos')->where('corrida_id', $c->id)->whereNotNull('codigo')
            ->selectRaw('codigo, count(*) as n')->groupBy('codigo')->pluck('n', 'codigo')->map(fn ($n) => (int) $n);
        $eventos = (int) $demo->table('simulacion_eventos')->where('corrida_id', $c->id)->count();
        $errores = (int) $demo->table('simulacion_eventos')->where('corrida_id', $c->id)->where('tipo', 'error')->count();

        $grupos = ['ventas' => [], 'reparaciones' => [], 'inventario' => [], 'incidencias' => []];
        foreach (self::CONTADORES as $codigo => [$grupo, $clave, $texto]) {
            $grupos[$grupo][$clave] = ['texto' => $texto, 'valor' => $codigos[$codigo] ?? 0];
        }
        // Importe vendido: las ventas que esta corrida confirmó (por su evento), no por fecha.
        $ventas = $demo->table('simulacion_eventos')->where('corrida_id', $c->id)->where('codigo', 'venta.confirmada')
            ->where('sujeto_type', 'venta')->pluck('sujeto_id')->unique()->values();
        $importe = '0.00';
        foreach ($ventas->chunk(500) as $ids) {
            foreach (Venta::query()->whereIn('id', $ids->all())->pluck('total') as $t) {
                $importe = Dinero::sumar($importe, Dinero::normalizar($t));
            }
        }
        $grupos['ventas']['importe'] = ['texto' => 'Importe vendido', 'valor' => $importe, 'unidad' => 'dinero',
            'nota' => $ventas->count() > 0 ? null : 'Sin ventas en la corrida'];
        $grupos['incidencias']['errores'] = ['texto' => 'Errores', 'valor' => $errores];

        [$realMs, $virtualMs] = self::tiempos($c);
        $pendientes = self::PENDIENTES;
        // Bloque 2 (R3–R5): personal virtual, costo laboral y su efecto económico (solo si la corrida los tuvo).
        if (($personal = self::personal($c, $importe)) !== null) {
            $grupos['personal'] = $personal['personal'];
            $grupos['economia'] = $personal['economia'];
            unset($pendientes['productividad']);
            $pendientes['gastos'] = ['Gastos generales', 'El costo laboral ya se calcula; alquiler, servicios y otros gastos llegan con el comportamiento empresarial (etapas R6–R7).'];
        }
        // Bloque 3 (R6–R7): clientes virtuales y economía simulada (compras a proveedores y gastos de escenarios).
        if (($clientes = self::clientes($c)) !== null) {
            $grupos['clientes'] = $clientes;
        }
        if (isset($grupos['economia']) && Escenarios::migrado()) {
            $mov = EconomiaSimulada::totales($c->id);
            $e = $grupos['economia'];
            $resultado = Dinero::restar(Dinero::restar(Dinero::restar($e['ingresos']['valor'], $e['costo_laboral']['valor']), $mov['compras']), $mov['gastos']);
            $grupos['economia'] = array_merge(array_diff_key($e, ['resultado' => 1]), [
                'compras' => ['texto' => 'Compras a proveedores', 'valor' => $mov['compras'], 'unidad' => 'dinero',
                    'nota' => $mov['estimadas'] > 0 ? "{$mov['estimadas']} compra(s) con costo estimado (artículo sin costo de proveedor)" : null],
                'gastos' => ['texto' => 'Gastos de los escenarios', 'valor' => $mov['gastos'], 'unidad' => 'dinero'],
                'resultado' => ['texto' => 'Ingresos − costo laboral − compras − gastos', 'valor' => $resultado, 'unidad' => 'dinero',
                    'nota' => 'Indicador de la simulación: no pasa por la contabilidad ni usa el tipo de cambio real.'],
            ]);
            $pendientes['gastos'] = ['Gastos fijos del local', 'Ya se cuentan el costo laboral, las compras a proveedores y los gastos que agregan los escenarios; alquiler y servicios fijos quedan para los informes (etapa R9).'];
        }

        return [
            'calculado' => now()->toIso8601String(),
            'operaciones' => [
                'exitosas' => $ciclos['exitoso'] ?? 0,
                'rechazadas' => $ciclos['rechazado'] ?? 0,
                'fallidas' => $ciclos['fallido'] ?? 0,
                'sin_operacion' => $ciclos['sin_operacion'] ?? 0,
                'total' => $ciclos->sum(),
            ],
            'eventos' => $eventos,
            'errores' => $errores,
            'tiempo' => ['real_ms' => $realMs, 'virtual_ms' => $virtualMs],
            'grupos' => $grupos,
            'pendientes' => collect($pendientes)->map(fn ($p, $k) => ['clave' => $k, 'texto' => $p[0], 'motivo' => $p[1]])->values()->all(),
        ];
    }

    /**
     * Indicadores del personal virtual de la corrida y su costo laboral (etapas R3–R5),
     * calculados con sus tareas, jornadas, comisiones y liquidaciones. null si no tuvo.
     *
     * @return array{personal: array, economia: array}|null
     */
    private static function personal(SimulacionCorrida $c, string $importeVendido): ?array
    {
        if (! Personal::migrado()) {
            return null;
        }
        $demo = DB::connection(ModoDemo::CONEXION);
        $tareas = $demo->table('simulacion_empleado_tareas')->where('corrida_id', $c->id);
        $jornadas = $demo->table('simulacion_jornadas')->where('corrida_id', $c->id);
        if (! (clone $tareas)->exists() && ! (clone $jornadas)->exists()) {
            return null;
        }
        $completadas = (int) (clone $tareas)->where('estado', 'completada')->count();
        $minutos = (int) (clone $jornadas)->where('estado', 'cerrada')->sum('minutos_trabajados');
        $clientes = $demo->table('simulacion_clientes_espera')->where('corrida_id', $c->id);
        $costos = Nomina::costos($c->id);
        $cobros = '0.00';
        foreach ((clone $tareas)->where('tipo', 'entrega')->where('estado', 'completada')->whereNotNull('importe')->pluck('importe') as $v) {
            $cobros = Dinero::sumar($cobros, Dinero::normalizar($v));
        }
        $ingresos = Dinero::sumar($importeVendido, $cobros);

        return [
            'personal' => [
                'tareas' => ['texto' => 'Tareas completadas por empleados', 'valor' => $completadas],
                'errores' => ['texto' => 'Errores de empleados', 'valor' => (int) (clone $tareas)->where('con_error', true)->count()],
                'defectos' => ['texto' => 'Defectos que pasaron el control', 'valor' => (int) (clone $tareas)->where('tipo', 'reparacion')->where('error_detectado', false)->count()],
                'intervenciones' => ['texto' => 'Pedidos de intervención', 'valor' => (int) (clone $tareas)->where('requiere_intervencion', true)->count()],
                'rechazos' => ['texto' => 'Tareas rechazadas por reglas de negocio', 'valor' => (int) (clone $tareas)->where('estado', 'fallida')->count()],
                'atendidos' => ['texto' => 'Clientes atendidos', 'valor' => (int) (clone $clientes)->where('estado', 'atendido')->count()],
                'perdidos' => ['texto' => 'Clientes que se fueron sin atención', 'valor' => (int) (clone $clientes)->where('estado', 'abandono')->count()],
                'horas' => ['texto' => 'Horas trabajadas', 'valor' => round($minutos / 60, 1)],
                'horas_extra' => ['texto' => 'Horas extra', 'valor' => round(((int) (clone $jornadas)->sum('minutos_extra')) / 60, 1)],
                'ausencias' => ['texto' => 'Ausencias', 'valor' => (int) (clone $jornadas)->where('asistencia', 'ausente')->count()],
                'tardes' => ['texto' => 'Llegadas tarde', 'valor' => (int) (clone $jornadas)->where('asistencia', 'tarde')->count()],
                'productividad' => ['texto' => 'Productividad (tareas por hora trabajada)', 'valor' => $minutos > 0 ? round($completadas / ($minutos / 60), 2) : null,
                    'nota' => $minutos > 0 ? null : 'Todavía no hay jornadas cerradas'],
            ],
            'economia' => [
                'costo_laboral' => ['texto' => 'Costo laboral', 'valor' => $costos['total'], 'unidad' => 'dinero'],
                'costo_hora' => ['texto' => 'Costo por hora trabajada', 'valor' => $costos['costo_hora'], 'unidad' => 'dinero'],
                'costo_jornada' => ['texto' => 'Costo por jornada trabajada', 'valor' => $costos['costo_jornada'], 'unidad' => 'dinero'],
                'cobros' => ['texto' => 'Cobrado al entregar (empleados)', 'valor' => $cobros, 'unidad' => 'dinero'],
                'ingresos' => ['texto' => 'Ventas + cobros de entregas', 'valor' => $ingresos, 'unidad' => 'dinero'],
                'resultado' => ['texto' => 'Ingresos menos costo laboral', 'valor' => Dinero::restar($ingresos, $costos['total']), 'unidad' => 'dinero',
                    'nota' => 'Indicador de la simulación: no incluye repuestos ni gastos generales y no pasa por la contabilidad.'],
            ],
        ];
    }

    /** Indicadores de los clientes virtuales de la corrida (etapa R6). null si no tuvo. */
    private static function clientes(SimulacionCorrida $c): ?array
    {
        if (! ClientesVirtuales::migrado()) {
            return null;
        }
        $demo = DB::connection(ModoDemo::CONEXION);
        $hechos = $demo->table('simulacion_cliente_historial')->where('corrida_id', $c->id)->selectRaw('tipo, count(*) as n')->groupBy('tipo')->pluck('n', 'tipo')->map(fn ($n) => (int) $n);
        if ($hechos->isEmpty()) {
            return null;
        }
        $ids = $demo->table('simulacion_cliente_historial')->where('corrida_id', $c->id)->distinct()->pluck('cliente_virtual_id');
        $promedio = fn (string $col) => $ids->isEmpty() ? null : round((float) $demo->table('simulacion_clientes_virtuales')->whereIn('id', $ids->all())->avg($col), 1);
        $reclamos = $demo->table('simulacion_reclamos')->where('corrida_id', $c->id)->selectRaw('tipo, count(*) as n')->groupBy('tipo')->pluck('n', 'tipo')->map(fn ($n) => (int) $n);
        $compras = $hechos['compra'] ?? 0;
        $consultas = $compras + ($hechos['sin_compra'] ?? 0);
        $cotizadas = ($hechos['cotizacion_aceptada'] ?? 0) + ($hechos['cotizacion_rechazada'] ?? 0);

        return [
            'clientes' => ['texto' => 'Clientes que participaron', 'valor' => $ids->count()],
            'nuevos' => ['texto' => 'Clientes nuevos', 'valor' => (int) $demo->table('simulacion_clientes_virtuales')->where('corrida_id', $c->id)->count()],
            'visitas' => ['texto' => 'Visitas al local', 'valor' => ($hechos['visita'] ?? 0) + ($hechos['regreso'] ?? 0)],
            'regresos' => ['texto' => 'Regresos', 'valor' => $hechos['regreso'] ?? 0],
            'abandonos' => ['texto' => 'Se fueron sin ser atendidos', 'valor' => $hechos['abandono'] ?? 0],
            'conversion' => ['texto' => 'Conversión en el mostrador (%)', 'valor' => $consultas > 0 ? round(100 * $compras / $consultas, 1) : null],
            'aceptacion' => ['texto' => 'Cotizaciones aceptadas (%)', 'valor' => $cotizadas > 0 ? round(100 * ($hechos['cotizacion_aceptada'] ?? 0) / $cotizadas, 1) : null],
            'rechazos' => ['texto' => 'Cotizaciones rechazadas', 'valor' => $hechos['cotizacion_rechazada'] ?? 0],
            'reclamos' => ['texto' => 'Quejas y reclamos', 'valor' => ($reclamos['queja'] ?? 0) + ($reclamos['reclamo'] ?? 0)],
            'garantias' => ['texto' => 'Pedidos de garantía', 'valor' => $reclamos['garantia'] ?? 0],
            'perdidos' => ['texto' => 'Clientes que dejaron de venir', 'valor' => $hechos['perdido'] ?? 0],
            'satisfaccion' => ['texto' => 'Satisfacción promedio (0–100)', 'valor' => $promedio('satisfaccion')],
            'fidelidad' => ['texto' => 'Fidelidad promedio (0–100)', 'valor' => $promedio('fidelidad')],
        ];
    }

    /** Resultados vigentes: la foto guardada si la corrida está cerrada, si no se calculan. */
    public static function vigentes(SimulacionCorrida $c): array
    {
        return $c->cerrada() && is_array($c->resultados) ? $c->resultados : self::calcular($c);
    }

    /** @return array{0: int, 1: int} tiempo real y virtual transcurridos */
    public static function tiempos(SimulacionCorrida $c): array
    {
        $r = SimulacionReloj::actual();
        if ($r->corrida_id === $c->id && ! $c->cerrada()) {
            return [$r->real_ms, $r->virtual_ms + $r->avance_manual_ms];
        }

        return [(int) $c->real_ms, (int) $c->virtual_ms];
    }

    /**
     * Comparación de varias corridas: una fila por indicador, una columna por corrida.
     *
     * @param  list<SimulacionCorrida>  $corridas
     */
    public static function comparar(array $corridas): array
    {
        $res = array_map(fn ($c) => self::vigentes($c), $corridas);
        $filas = [
            ['grupo' => 'Operaciones', 'texto' => 'Operaciones exitosas', 'valores' => array_map(fn ($r) => $r['operaciones']['exitosas'] ?? 0, $res)],
            ['grupo' => 'Operaciones', 'texto' => 'Rechazadas por reglas de negocio', 'valores' => array_map(fn ($r) => $r['operaciones']['rechazadas'] ?? 0, $res)],
            ['grupo' => 'Operaciones', 'texto' => 'Fallidas', 'valores' => array_map(fn ($r) => $r['operaciones']['fallidas'] ?? 0, $res)],
            ['grupo' => 'Tiempo', 'texto' => 'Tiempo real', 'unidad' => 'ms', 'valores' => array_map(fn ($r) => $r['tiempo']['real_ms'] ?? 0, $res)],
            ['grupo' => 'Tiempo', 'texto' => 'Tiempo virtual', 'unidad' => 'ms', 'valores' => array_map(fn ($r) => $r['tiempo']['virtual_ms'] ?? 0, $res)],
        ];
        $nombres = ['ventas' => 'Ventas', 'reparaciones' => 'Reparaciones', 'inventario' => 'Inventario', 'incidencias' => 'Incidencias',
            'personal' => 'Personal', 'clientes' => 'Clientes virtuales', 'economia' => 'Economía de la simulación'];
        foreach ($nombres as $g => $titulo) {
            $modelo = collect($res)->first(fn ($r) => ! empty($r['grupos'][$g]))['grupos'][$g] ?? [];
            foreach ($modelo as $clave => $ind) {
                $filas[] = ['grupo' => $titulo, 'texto' => $ind['texto'], 'unidad' => $ind['unidad'] ?? null,
                    'valores' => array_map(fn ($r) => $r['grupos'][$g][$clave]['valor'] ?? null, $res)];
            }
        }

        return [
            'corridas' => array_map(fn ($c) => ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'estado' => $c->estado], $corridas),
            'filas' => $filas,
            'pendientes' => $res[0]['pendientes'] ?? [],
        ];
    }
}
