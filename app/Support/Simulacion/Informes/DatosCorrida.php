<?php

namespace App\Support\Simulacion\Informes;

use App\Models\SimulacionCorrida;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Personal\Personal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Datos de UNA corrida para los informes (etapa R9), leídos solo de la base demo.
 *
 * Los eventos sirven para saber qué operaciones hizo la corrida (cada evento tiene corrida y
 * código); los importes, cantidades y estados salen de las operaciones confirmadas (ventas,
 * órdenes, entregas, repuestos, tareas, jornadas, movimientos), nunca del texto de un evento.
 * Una venta anulada o un evento cuya operación no existe no cuentan: quedan como avisos.
 */
final class DatosCorrida
{
    public Collection $eventos;       // eventos de negocio de la corrida en el período

    public Collection $ventas;        // id => venta (con detalles, pagos, dia, empleado_id, cliente_virtual_id)

    public Collection $recibidas;     // órdenes recibidas en el período (id => orden)

    public Collection $entregas;      // órdenes entregadas en el período (id => fila con entrega, repuestos, servicio)

    public Collection $ordenesCorrida; // todas las órdenes que recibió la corrida hasta el fin del período (estado actual)

    public Collection $tareas;        // tareas del personal que se cruzan con el período

    public Collection $jornadas;

    public Collection $comisiones;

    public Collection $liquidaciones;

    public Collection $movimientos;

    public Collection $historial;

    public Collection $esperas;

    public Collection $reclamos;

    public Collection $clientes;      // clientes virtuales que participaron (id => fila)

    public Collection $empleados;     // empleados que trabajaron en la corrida (id => fila)

    public Collection $escenarios;    // escenarios que rigieron en el período (recortados)

    /** @var list<string> avisos de calidad de datos */
    public array $avisos = [];

    public array $filtros;

    private ConnectionInterface $db;

    public function __construct(public readonly SimulacionCorrida $corrida, public readonly PeriodoInforme $periodo, array $filtros = [])
    {
        $this->db = DB::connection(ModoDemo::CONEXION);
        $this->filtros = array_filter($filtros, fn ($v) => $v !== null && $v !== '');
        $this->cargar();
    }

    // ---------------------------------------------------------------- Carga

    private function cargar(): void
    {
        $p = $this->periodo;
        $c = $this->corrida;
        $db = $this->db;
        $codigos = ['venta.confirmada', 'orden.recibida', 'orden.diagnosticada', 'cotizacion.enviada', 'cotizacion.aprobada', 'cotizacion.rechazada', 'cotizacion.alternativa',
            'orden.reparada', 'orden.entregada', 'orden.control_calidad', 'orden.control_rechazado', 'garantia.reingreso', 'garantia.rechazada', 'stock.repuesto',
            'stock.ingreso', 'stock.pedido', 'stock.ajuste', 'empleado.error', 'empleado.intervencion', 'cliente.abandono', 'cliente.sin_compra', 'vencimiento.entrega_atrasada',
            'escenario.inicio', 'escenario.fin', 'economia.gasto'];
        $this->eventos = $db->table('simulacion_eventos')->where('corrida_id', $c->id)->whereIn('codigo', $codigos)
            ->whereBetween('hora', [$p->horaDesde(), $p->horaHasta()])
            ->orderBy('hora')->orderBy('id')->get(['id', 'hora', 'codigo', 'sujeto_type', 'sujeto_id', 'tipo', 'accion', 'resultado', 'actor', 'rol', 'referencia'])
            ->map(function ($e) {
                $e->dia = substr((string) $e->hora, 0, 10);

                return $e;
            });

        $this->cargarPersonal();
        $this->cargarClientes();
        $this->cargarVentas();
        $this->cargarOrdenes();
        $this->movimientos = Escenarios::migrado()
            ? $db->table('simulacion_movimientos')->where('corrida_id', $c->id)->where('instante', '>=', $p->utc($p->inicioUtc))->where('instante', '<', $p->utc($p->finUtc))->get()
                ->map(function ($m) {
                    $m->dia = $this->periodo->diaDe($m->instante);
                    $m->datos = is_string($m->datos) ? json_decode($m->datos, true) : (array) $m->datos;

                    return $m;
                })
            : collect();
        $this->cargarEscenarios();
        $this->aplicarFiltros();
    }

    private function cargarPersonal(): void
    {
        $p = $this->periodo;
        $c = $this->corrida;
        if (! Personal::migrado()) {
            [$this->tareas, $this->jornadas, $this->comisiones, $this->liquidaciones, $this->empleados] = [collect(), collect(), collect(), collect(), collect()];

            return;
        }
        $db = $this->db;
        $this->tareas = $db->table('simulacion_empleado_tareas')->where('corrida_id', $c->id)->where('inicio', '<', $p->utc($p->finUtc))
            ->where(fn ($q) => $q->whereNull('fin')->orWhere('fin', '>=', $p->utc($p->inicioUtc)))->orderBy('inicio')->orderBy('id')->get()
            ->map(function ($t) {
                $t->datos = is_string($t->datos) ? (json_decode($t->datos, true) ?: []) : (array) ($t->datos ?? []);
                $t->con_error = (bool) $t->con_error;
                $t->requiere_intervencion = (bool) $t->requiere_intervencion;
                $t->error_detectado = $t->error_detectado === null ? null : (bool) $t->error_detectado;
                $t->dia_fin = $this->periodo->diaDe($t->fin);
                $t->en_periodo = $t->fin !== null && $t->dia_fin !== null && $t->dia_fin >= $this->periodo->desde && $t->dia_fin <= $this->periodo->hasta;

                return $t;
            });
        $this->jornadas = $db->table('simulacion_jornadas')->where('corrida_id', $c->id)->where('fecha', '>=', $p->desde)->where('fecha', '<=', $p->hasta.' 23:59:59')->get()
            ->map(function ($j) {
                $j->dia = substr((string) $j->fecha, 0, 10);

                return $j;
            });
        $this->comisiones = $db->table('simulacion_comisiones')->where('corrida_id', $c->id)->where('fecha', '>=', $p->desde)->where('fecha', '<=', $p->hasta.' 23:59:59')->get()
            ->map(function ($x) {
                $x->dia = substr((string) $x->fecha, 0, 10);

                return $x;
            });
        $this->liquidaciones = $db->table('simulacion_liquidaciones')->where('corrida_id', $c->id)->where('hasta', '>=', $p->desde)->where('desde', '<=', $p->hasta.' 23:59:59')->get();
        $ids = $this->tareas->pluck('empleado_id')->merge($this->jornadas->pluck('empleado_id'))->unique()->values();
        $this->empleados = $db->table('simulacion_empleados')->whereIn('id', $ids->all())->get()->map(function ($e) {
            foreach (['capacidades', 'especialidades', 'habilidades', 'objetivos', 'comisiones', 'horario'] as $k) {
                $e->{$k} = is_string($e->{$k}) ? (json_decode($e->{$k}, true) ?: []) : (array) $e->{$k};
            }

            return $e;
        })->keyBy('id');
    }

    private function cargarClientes(): void
    {
        $p = $this->periodo;
        $c = $this->corrida;
        $db = $this->db;
        $this->esperas = $db->table('simulacion_clientes_espera')->where('corrida_id', $c->id)->where('llegada', '>=', $p->utc($p->inicioUtc))
            ->where('llegada', '<', $p->utc($p->finUtc))->get()->map(function ($e) {
                $e->dia = $this->periodo->diaDe($e->llegada);

                return $e;
            });
        if (! ClientesVirtuales::migrado()) {
            [$this->historial, $this->reclamos, $this->clientes] = [collect(), collect(), collect()];

            return;
        }
        $this->historial = $db->table('simulacion_cliente_historial')->where('corrida_id', $c->id)->where('instante', '>=', $p->utc($p->inicioUtc))
            ->where('instante', '<', $p->utc($p->finUtc))->orderBy('instante')->orderBy('id')->get()->map(function ($h) {
                $h->dia = $this->periodo->diaDe($h->instante);

                return $h;
            });
        $this->reclamos = $db->table('simulacion_reclamos')->where('corrida_id', $c->id)->where('creado', '>=', $p->utc($p->inicioUtc))
            ->where('creado', '<', $p->utc($p->finUtc))->get();
        $ids = $this->historial->pluck('cliente_virtual_id')->merge($this->esperas->pluck('cliente_virtual_id'))->filter()->unique()->values();
        $this->clientes = $db->table('simulacion_clientes_virtuales')->whereIn('id', $ids->all())->get()->keyBy('id');
    }

    private function cargarVentas(): void
    {
        $db = $this->db;
        $porVenta = $this->eventos->where('codigo', 'venta.confirmada')->where('sujeto_type', 'venta')->keyBy('sujeto_id');
        $ids = $porVenta->keys()->all();
        $ventas = collect();
        foreach (array_chunk($ids, 500) as $chunk) {
            $ventas = $ventas->merge($db->table('ventas')->whereIn('id', $chunk)->get());
        }
        $faltan = count($ids) - $ventas->count();
        if ($faltan > 0) {
            $this->avisos[] = "{$faltan} evento(s) de venta sin la venta en la base demo (¿se reinició la demo?): no se cuentan.";
        }
        $anuladas = $ventas->filter(fn ($v) => $v->anulada_at !== null || $v->estado === 'anulada')->count();
        if ($anuladas > 0) {
            $this->avisos[] = "{$anuladas} venta(s) anulada(s): no se cuentan como ingreso.";
        }
        $ventas = $ventas->reject(fn ($v) => $v->anulada_at !== null || $v->estado === 'anulada')->keyBy('id');
        $detalles = $ventas->isEmpty() ? collect() : $db->table('venta_detalles')->whereIn('venta_id', $ventas->keys()->all())->get()->groupBy('venta_id');
        $pagos = $ventas->isEmpty() ? collect() : $db->table('venta_pagos')->whereIn('venta_id', $ventas->keys()->all())->get()->groupBy('venta_id');
        $empleadoDe = $this->tareas->where('tipo', 'venta')->filter(fn ($t) => isset($t->datos['venta_id']))->mapWithKeys(fn ($t) => [(int) $t->datos['venta_id'] => $t->empleado_id]);
        $clienteDe = $this->historial->where('sujeto_type', 'venta')->whereIn('tipo', ['compra', 'pago', 'pago_pendiente'])->mapWithKeys(fn ($h) => [(int) $h->sujeto_id => $h->cliente_virtual_id]);
        $this->ventas = $ventas->map(function ($v) use ($porVenta, $detalles, $pagos, $empleadoDe, $clienteDe) {
            $v->dia = $porVenta[$v->id]->dia ?? substr((string) $v->fecha, 0, 10);
            $v->detalles = $detalles[$v->id] ?? collect();
            $v->pagado = ($pagos[$v->id] ?? collect())->reduce(fn ($s, $x) => bcadd($s, (string) $x->importe, 2), '0.00');
            $v->empleado_id = $empleadoDe[$v->id] ?? null;
            $v->cliente_virtual_id = $clienteDe[$v->id] ?? null;

            return $v;
        });
    }

    private function cargarOrdenes(): void
    {
        $db = $this->db;
        $c = $this->corrida;
        $p = $this->periodo;
        // Todas las órdenes que recibió la corrida hasta el fin del período (para pendientes y carga).
        $todas = $db->table('simulacion_eventos')->where('corrida_id', $c->id)->where('codigo', 'orden.recibida')->where('sujeto_type', 'orden')
            ->where('hora', '<=', $p->horaHasta())->pluck('sujeto_id')->unique()->values();
        $ordenes = collect();
        foreach ($todas->chunk(500) as $chunk) {
            $ordenes = $ordenes->merge($db->table('ordenes_reparacion')->whereIn('id', $chunk->all())
                ->get(['id', 'numero', 'estado', 'fecha_ingreso', 'fecha_estimada', 'reparacion_trabajo', 'reparacion_minutos', 'tecnico_id', 'cliente_id']));
        }
        if ($todas->count() > $ordenes->count()) {
            $this->avisos[] = ($todas->count() - $ordenes->count()).' evento(s) de orden sin la orden en la base demo: no se cuentan.';
        }
        $servicio = $this->tareas->filter(fn ($t) => $t->sujeto_type === 'orden' && ! empty($t->datos['plantilla']))->mapWithKeys(fn ($t) => [$t->sujeto_id => $t->datos['plantilla']]);
        $this->ordenesCorrida = $ordenes->map(function ($o) use ($servicio) {
            $o->servicio = self::servicio($o->reparacion_trabajo, $servicio[$o->id] ?? null);

            return $o;
        })->keyBy('id');
        $ids = $this->eventos->where('codigo', 'orden.recibida')->where('sujeto_type', 'orden')->pluck('sujeto_id')->unique();
        $this->recibidas = $this->ordenesCorrida->only($ids->all());

        $entregadasIds = $this->eventos->where('codigo', 'orden.entregada')->where('sujeto_type', 'orden')->pluck('sujeto_id')->unique()->values();
        $diaEntrega = $this->eventos->where('codigo', 'orden.entregada')->where('sujeto_type', 'orden')->keyBy('sujeto_id');
        $entregas = $entregadasIds->isEmpty() ? collect() : $db->table('orden_entregas')->whereIn('orden_id', $entregadasIds->all())->orderBy('id')->get()->keyBy('orden_id');
        $repuestos = $entregadasIds->isEmpty() ? collect() : $db->table('orden_repuestos')->whereIn('orden_id', $entregadasIds->all())->get()->groupBy('orden_id');
        $sinCosto = 0;
        $this->entregas = $entregadasIds->filter(fn ($id) => isset($entregas[$id]))->mapWithKeys(function ($id) use ($entregas, $repuestos, $diaEntrega, $servicio, $db, &$sinCosto) {
            $orden = $this->ordenesCorrida[$id] ?? $db->table('ordenes_reparacion')->where('id', $id)->first(['id', 'numero', 'estado', 'fecha_ingreso', 'reparacion_trabajo', 'reparacion_minutos', 'tecnico_id']);
            $costo = '0.00';
            foreach ($repuestos[$id] ?? [] as $r) {
                if ($r->estado === 'devuelto' || $r->devuelto_at !== null) {
                    continue;
                }
                if ($r->costo_unitario === null) {
                    $sinCosto++;

                    continue;
                }
                $costo = bcadd($costo, bcmul((string) $r->costo_unitario, (string) $r->cantidad, 2), 2);
            }
            $e = $entregas[$id];

            return [$id => (object) [
                'id' => $id, 'numero' => $orden->numero ?? null, 'dia' => $diaEntrega[$id]->dia, 'hora' => $diaEntrega[$id]->hora,
                'servicio' => self::servicio($orden->reparacion_trabajo ?? null, $servicio[$id] ?? null), 'estado_final' => $e->estado_final,
                'importe' => bcadd((string) $e->importe_final, '0', 2), 'pagado' => bcadd((string) $e->importe_pagado, '0', 2), 'pendiente' => bcadd((string) $e->saldo_pendiente, '0', 2),
                'costo_repuestos' => $costo, 'fecha_ingreso' => $orden->fecha_ingreso ?? null, 'reparacion_minutos' => $orden->reparacion_minutos ?? null,
                'repuestos' => ($repuestos[$id] ?? collect())->reject(fn ($r) => $r->estado === 'devuelto' || $r->devuelto_at !== null)->values(),
            ]];
        });
        if ($sinCosto > 0) {
            $this->avisos[] = "{$sinCosto} repuesto(s) usado(s) sin costo registrado: no entran en el costo (el margen de esas reparaciones puede estar sobrestimado).";
        }
    }

    private function cargarEscenarios(): void
    {
        $this->escenarios = collect();
        if (! Escenarios::migrado()) {
            return;
        }
        $p = $this->periodo;
        $c = $this->corrida;
        // Solo el tramo ya simulado: un escenario sin fin no se extiende a horas que todavía no pasaron.
        $ini = $p->inicioSimulado();
        $fin = $p->finSimulado();
        $this->escenarios = $this->db->table('simulacion_escenarios')
            ->where(fn ($q) => $q->where('corrida_id', $c->id)->orWhereNull('corrida_id'))
            ->get()->map(function ($e) use ($ini, $fin, $c) {
                $e->condiciones = is_string($e->condiciones) ? (json_decode($e->condiciones, true) ?: []) : (array) $e->condiciones;
                $desde = $e->inicio ? CarbonImmutable::parse((string) $e->inicio, 'UTC') : null;
                $hasta = $e->fin ? CarbonImmutable::parse((string) $e->fin, 'UTC') : null;
                // Un escenario global sin evento de inicio en esta corrida solo cuenta si estaba activo.
                if ($e->corrida_id === null && ! $e->activo) {
                    $anunciado = $this->db->table('simulacion_eventos')->where('corrida_id', $c->id)->where('codigo', 'escenario.inicio')
                        ->where('accion', 'like', '%«'.$e->nombre.'»%')->exists();
                    if (! $anunciado) {
                        return null;
                    }
                }
                $d = $desde ? max($desde, $ini) : $ini;
                $h = $hasta ? min($hasta, $fin) : $fin;
                if ($h <= $d) {
                    return null;
                }
                $e->desde = $d;
                $e->hasta = $h;

                return $e;
            })->filter()->values();
    }

    // ---------------------------------------------------------------- Filtros

    private function aplicarFiltros(): void
    {
        $f = $this->filtros;
        if (isset($f['escenario_id'])) {
            $e = $this->escenarios->firstWhere('id', (int) $f['escenario_id']);
            $this->escenarios = $e ? collect([$e]) : collect();
            [$d, $h] = $e ? [$e->desde, $e->hasta] : [$this->periodo->finUtc, $this->periodo->finUtc];
            $dentroUtc = fn ($t) => $t !== null && ($x = CarbonImmutable::parse((string) $t, 'UTC')) >= $d && $x < $h;
            $dentroLocal = fn ($t) => $t !== null && ($x = CarbonImmutable::parse((string) $t, $this->periodo->zona)->utc()) >= $d && $x < $h;
            $this->eventos = $this->eventos->filter(fn ($e) => $dentroLocal($e->hora))->values();
            $this->ventas = $this->ventas->filter(fn ($v) => $this->eventos->contains(fn ($e) => $e->codigo === 'venta.confirmada' && (int) $e->sujeto_id === $v->id));
            $this->recibidas = $this->recibidas->filter(fn ($o) => $this->eventos->contains(fn ($e) => $e->codigo === 'orden.recibida' && (int) $e->sujeto_id === $o->id));
            $this->entregas = $this->entregas->filter(fn ($o) => $dentroLocal($o->hora));
            $this->tareas = $this->tareas->filter(fn ($t) => $dentroUtc($t->fin) || ($t->fin === null && $dentroUtc($t->inicio)))->values();
            $this->historial = $this->historial->filter(fn ($x) => $dentroUtc($x->instante))->values();
            $this->esperas = $this->esperas->filter(fn ($x) => $dentroUtc($x->llegada))->values();
            $this->reclamos = $this->reclamos->filter(fn ($x) => $dentroUtc($x->creado))->values();
            $this->movimientos = $this->movimientos->filter(fn ($x) => $dentroUtc($x->instante))->values();
            $dias = collect($this->periodo->listaDias())->filter(fn ($dia) => CarbonImmutable::parse($dia.' 23:59:59', $this->periodo->zona)->utc() >= $d
                && CarbonImmutable::parse($dia.' 00:00:00', $this->periodo->zona)->utc() < $h)->all();
            $this->jornadas = $this->jornadas->whereIn('dia', $dias)->values();
            $this->comisiones = $this->comisiones->whereIn('dia', $dias)->values();
        }
        if (isset($f['empleado_id'])) {
            $id = (int) $f['empleado_id'];
            $suyas = $this->tareas->where('empleado_id', $id);
            $ordenes = $suyas->where('sujeto_type', 'orden')->pluck('sujeto_id')->merge($suyas->map(fn ($t) => $t->datos['orden_id'] ?? null))->filter()->unique()->all();
            $this->tareas = $suyas->values();
            $this->ventas = $this->ventas->where('empleado_id', $id);
            $this->recibidas = $this->recibidas->only($ordenes);
            $this->entregas = $this->entregas->only($ordenes);
            $this->jornadas = $this->jornadas->where('empleado_id', $id)->values();
            $this->comisiones = $this->comisiones->where('empleado_id', $id)->values();
            $this->liquidaciones = $this->liquidaciones->where('empleado_id', $id)->values();
            $this->esperas = $this->esperas->where('empleado_id', $id)->values();
            $this->reclamos = $this->reclamos->where('empleado_id', $id)->values();
            $this->eventos = $this->eventos->filter(fn ($e) => $e->sujeto_type === 'orden' ? in_array((int) $e->sujeto_id, $ordenes, true)
                : ($e->sujeto_type === 'venta' ? $this->ventas->has((int) $e->sujeto_id) : false))->values();
            $this->movimientos = $this->movimientos->filter(fn ($m) => $suyas->contains('id', $m->datos['tarea_id'] ?? -1))->values();
            $this->empleados = $this->empleados->only([$id]);
        }
        if (isset($f['cliente_virtual_id'])) {
            $id = (int) $f['cliente_virtual_id'];
            $hechos = $this->historial->where('cliente_virtual_id', $id);
            $ordenes = $hechos->where('sujeto_type', 'orden')->pluck('sujeto_id')->map(fn ($x) => (int) $x)->unique()->all();
            $this->historial = $hechos->values();
            $this->ventas = $this->ventas->where('cliente_virtual_id', $id);
            $this->recibidas = $this->recibidas->only($ordenes);
            $this->entregas = $this->entregas->only($ordenes);
            $this->esperas = $this->esperas->where('cliente_virtual_id', $id)->values();
            $this->reclamos = $this->reclamos->where('cliente_virtual_id', $id)->values();
            $this->tareas = $this->tareas->filter(fn ($t) => ($t->sujeto_type === 'orden' && in_array($t->sujeto_id, $ordenes, true))
                || ($t->sujeto_type === 'cliente_espera' && $this->esperas->contains('id', $t->sujeto_id))
                || (isset($t->datos['venta_id']) && $this->ventas->has((int) $t->datos['venta_id'])))->values();
            $this->eventos = $this->eventos->filter(fn ($e) => ($e->sujeto_type === 'orden' && in_array((int) $e->sujeto_id, $ordenes, true))
                || ($e->sujeto_type === 'venta' && $this->ventas->has((int) $e->sujeto_id)))->values();
            $this->clientes = $this->clientes->only([$id]);
            [$this->jornadas, $this->comisiones, $this->movimientos] = [collect(), collect(), collect()];
        }
        if (isset($f['producto'])) {
            [$tipo, $pid] = array_pad(explode(':', (string) $f['producto'], 2), 2, null);
            $esDe = fn ($d) => $d->producto_tipo === $tipo && (string) $d->producto_id === (string) $pid;
            $this->ventas = $this->ventas->filter(fn ($v) => $v->detalles->contains($esDe))->map(function ($v) use ($esDe) {
                $v = clone $v;
                $v->detalles = $v->detalles->filter($esDe)->values();
                $v->solo_producto = true;

                return $v;
            });
            $this->entregas = $this->entregas->filter(fn ($o) => $tipo === 'articulo' && $o->repuestos->contains('articulo_inventario_id', (int) $pid));
            $this->recibidas = collect();
            $this->tareas = $this->tareas->filter(fn ($t) => (isset($t->datos['venta_id']) && $this->ventas->has((int) $t->datos['venta_id']))
                || ($t->sujeto_type === 'articulo' && (string) $t->sujeto_id === (string) $pid))->values();
        }
        if (isset($f['servicio'])) {
            $s = mb_strtolower((string) $f['servicio']);
            $ordenes = $this->ordenesCorrida->filter(fn ($o) => mb_strtolower($o->servicio) === $s)->keys()->all();
            $this->ventas = collect();
            $this->recibidas = $this->recibidas->only($ordenes);
            $this->entregas = $this->entregas->filter(fn ($o) => mb_strtolower($o->servicio) === $s);
            $this->tareas = $this->tareas->filter(fn ($t) => $t->sujeto_type === 'orden' && in_array($t->sujeto_id, $ordenes, true))->values();
            $this->eventos = $this->eventos->filter(fn ($e) => $e->sujeto_type === 'orden' && in_array((int) $e->sujeto_id, $ordenes, true))->values();
        }
        if (array_intersect_key($f, array_flip(['empleado_id', 'cliente_virtual_id', 'producto', 'servicio']))) {
            $this->avisos[] = 'Con un filtro de empleado, cliente, producto o servicio, los gastos generales y la nómina se muestran solo cuando corresponden a ese filtro.';
        }
    }

    // ---------------------------------------------------------------- Ayudas

    /** Nombre del servicio (trabajo) de una orden. */
    public static function servicio(?string $trabajo, ?string $plantilla): string
    {
        if ($plantilla) {
            return $plantilla;
        }
        if ($trabajo) {
            $t = trim(preg_replace('/^Trabajo realizado:\s*/u', '', $trabajo), " .\t\n");

            return $t === '' ? 'Sin trabajo registrado' : mb_strtoupper(mb_substr($t, 0, 1)).mb_substr($t, 1);
        }

        return 'Sin trabajo registrado';
    }

    /** Ingreso y costo de una línea de venta (lo devuelto no cuenta). */
    public static function linea(object $d): array
    {
        $cant = max(0, (float) $d->cantidad - (float) ($d->cantidad_devuelta ?? 0));
        $ingreso = (float) $d->cantidad > 0 ? bcmul(bcdiv((string) $d->subtotal, (string) $d->cantidad, 6), (string) $cant, 2) : '0.00';
        $costo = $d->costo_unitario !== null ? bcmul((string) $d->costo_unitario, (string) $cant, 2) : null;

        return [$cant, $ingreso, $costo];
    }

    public function filtrado(): bool
    {
        return array_intersect_key($this->filtros, array_flip(['empleado_id', 'cliente_virtual_id', 'producto', 'servicio', 'escenario_id'])) !== [];
    }
}
