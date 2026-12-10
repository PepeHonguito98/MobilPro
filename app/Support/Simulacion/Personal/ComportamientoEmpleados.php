<?php

namespace App\Support\Simulacion\Personal;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\EquipoVenta;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionAsignacion;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionClienteVirtual;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionJornada;
use App\Models\SimulacionMotor;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionReclamo;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Correcciones;
use App\Support\Inventario\Stock;
use App\Support\Ordenes\ControlCalidad;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\TallerOrden;
use App\Support\Ordenes\Tecnicos;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Clientes\DecisionesCliente;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\EjecutorCiclo;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Simulador;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\ProgramadorEventos;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Ventas\RegistroVentas;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Comportamiento de los empleados virtuales (etapa R4).
 *
 * En cada paso del motor (paso()), fuera de los ciclos:
 * - llegan clientes al local al ritmo de la corrida (los que no se atienden a tiempo se van);
 * - las tareas que terminaron en el tramo se completan, cada una en su ciclo y en su hora;
 * - los empleados libres eligen tarea, uno por ciclo, hasta que nadie puede tomar nada.
 *
 * Cada decisión sigue el mismo método (elegir()):
 * 1. evalúa las tareas que existen de verdad en la demo (órdenes según su estado, clientes
 *    esperando, stock bajo, conteos pendientes, compañeros que piden ayuda);
 * 2. filtra las que el empleado puede hacer: capacidad, especialidad, dificultad máxima,
 *    responsable de la orden, carga de órdenes y si le alcanza el horario (o las extra);
 * 3. prioriza: cliente presente, antigüedad, continuidad de sus órdenes, especialidad y
 *    objetivos;
 * 4. ejecuta con los servicios reales (las mismas reglas que una persona: si una regla lo
 *    impide, queda rechazado y no se insiste en el acto);
 * 5. registra la tarea, su duración, el error si lo hubo y los eventos a su nombre;
 * 6. si la tarea lo supera (dificultad contra autonomía), pide intervención.
 *
 * Duración y errores dependen de experiencia, productividad, habilidad, especialidad,
 * dificultad y carga del día, con una semilla fija por decisión: la misma corrida da el
 * mismo resultado. Nunca se inventa una operación que no ocurrió: los efectos de un error
 * son tiempo extra (rehacer) o un defecto que el control de calidad puede detectar.
 *
 * Sin duplicados: cada tarea en curso tiene clave activa única (una orden, un cliente o
 * un conteo no los toman dos) y cada empleado hace una sola cosa a la vez.
 */
final class ComportamientoEmpleados
{
    private const TALLER = ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad'];

    private const DE_ORDEN = ['diagnostico', 'cotizacion', 'reparacion'];

    /** Rechazos de una misma tarea en un día virtual a partir de los cuales se deja de intentar. */
    public const MAX_RECHAZOS = 3;

    /** @var array<string, ?string>|null */
    private static ?array $tipos = null;

    public function __construct(private readonly RegistroEventos $eventos, private readonly CalendarioLaboral $cal, private readonly SimulacionCorrida $corrida,
        private readonly ?int $cicloId = null) {}

    // ================================================================ Paso del motor

    /**
     * Lo que hacen los empleados en el tramo [desde, hasta] de un paso del motor.
     *
     * @return list<array> resultados de los ciclos ejecutados
     */
    public static function paso(?string $token, CarbonImmutable $desde, CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal, GeneradorDemo $azar): array
    {
        $p = SimulacionPersonal::actual();
        $reloj = SimulacionReloj::actual();
        if ($p->pausado) {
            SimulacionReloj::query()->whereKey($reloj->id)->update(['credito' => 0]);

            return [];
        }
        if (ClientesVirtuales::migrado()) {
            // Etapa R6: llegan clientes virtuales (nuevos y los que vuelven), cada uno con su paciencia.
            ClientesVirtuales::llegadas($desde, $hasta, $corrida, $cal, $azar, $reloj);
            ClientesVirtuales::abandonos($hasta, $corrida, $cal, (int) $p->parametro('tolerancia_espera_min'));
        } else {
            self::llegadas($desde, $hasta, $corrida, $cal, $azar, $reloj);
            self::abandonos($hasta, $corrida, $cal, (int) $p->parametro('tolerancia_espera_min'));
        }
        // Con el sistema caído (escenario o falla provocada) no se puede registrar nada: las tareas
        // que terminan esperan a que vuelva y nadie empieza otra. Los clientes siguen llegando y se impacientan.
        if (Escenarios::factores($hasta, $corrida->id)['sistema_caido']) {
            return [];
        }

        // S6: empleados de antes de S6 (o restaurados) pasan a operar con su propio usuario.
        UsuariosVirtuales::asegurarPendientes();

        $max = (int) $p->parametro('max_decisiones_por_paso');
        $maxFallos = (int) config('simulacion.max_fallos_consecutivos', 5);
        $ciclos = [];
        $hecho = function (array $r) use (&$ciclos, $maxFallos): bool {
            $ciclos[] = $r;

            return ! ($r['resultado'] === 'fallido' && SimulacionMotor::actual()->fallos_consecutivos >= $maxFallos);
        };

        // 1. Tareas que terminaron en el tramo, en su orden y en su hora.
        $vistas = [];
        while (count($ciclos) < $max) {
            $t = SimulacionEmpleadoTarea::query()->where('estado', 'en_curso')->where('fin_previsto', '<=', $hasta->format('Y-m-d H:i:s.v'))
                ->whereNotIn('id', $vistas)->orderBy('fin_previsto')->orderBy('id')->first();
            if ($t === null) {
                break;
            }
            $vistas[] = $t->id;
            $instante = max(CarbonImmutable::instance($t->fin_previsto)->utc(), $desde);
            $r = EjecutorCiclo::ejecutar($token, $instante, false, ['accion' => 'completar', 'tarea' => $t->id]);
            if ($r['resultado'] === 'fallido') {
                self::marcarFallida($t->id, $r['error'] ?? 'El ciclo falló.', $instante);
            }
            if (! $hecho($r)) {
                return $ciclos;
            }
        }

        // 2. Quien esperaba ayuda y nadie llegó: la resuelve solo (tarda más).
        $espera = (int) $p->parametro('espera_intervencion_min');
        $pendientes = SimulacionEmpleadoTarea::query()->where('estado', 'intervencion')->whereNull('intervencion_por')
            ->where('inicio', '<=', $hasta->subMinutes($espera)->format('Y-m-d H:i:s.v'))->orderBy('inicio')->orderBy('id')->limit($max)->pluck('id');
        foreach ($pendientes as $id) {
            if (count($ciclos) >= $max || ! $hecho(EjecutorCiclo::ejecutar($token, $hasta, false, ['accion' => 'resolver', 'tarea' => $id]))) {
                return $ciclos;
            }
        }

        // 3. Los libres eligen tarea (una decisión por ciclo) mientras haya algo que puedan hacer.
        while (count($ciclos) < $max && self::elegir($hasta, $corrida->id) !== null) {
            $r = EjecutorCiclo::ejecutar($token, $hasta, false, ['accion' => 'asignar']);
            if (! $hecho($r) || $r['resultado'] !== 'exitoso') {
                break;
            }
        }

        return $ciclos;
    }

    /** Clientes que llegan en el tramo: el crédito de la corrida × la parte de clientes del escenario. */
    private static function llegadas(CarbonImmutable $desde, CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal, GeneradorDemo $azar, SimulacionReloj $reloj): void
    {
        $pesos = Simulador::ESCENARIOS[$corrida->escenario]['pesos'] ?? Simulador::ESCENARIOS['jornada']['pesos'];
        $clientes = array_filter(['recepcion' => ($pesos['recepcion'] ?? 0) + ($pesos['seguimiento'] ?? 0), 'venta' => $pesos['venta'] ?? 0]);
        $parte = (int) round(100 * array_sum($clientes) / max(1, array_sum($pesos)));
        if ($corrida->ritmo === 'ciclo') {
            $instantes = ($corrida->fuera_de_horario || $cal->abierto($hasta)) ? [$hasta] : [];
        } else {
            $n = (int) min(floor($reloj->credito), (int) config('simulacion.max_operaciones_por_paso', 4));
            $instantes = $n > 0 ? $cal->instantesAbiertos($desde, $hasta, $n, $azar, $corrida->fuera_de_horario) : [];
            // El crédito se convierte en llegadas (o se descarta si el local está cerrado).
            SimulacionReloj::query()->whereKey($reloj->id)->update(['credito' => $instantes === [] && $n > 0 ? 0 : max(0, $reloj->credito - count($instantes))]);
        }
        if ($instantes === [] || $clientes === []) {
            return;
        }
        BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($instantes, $azar, $clientes, $parte, $corrida) {
            foreach ($instantes as $t) {
                if ($azar->probabilidad($parte)) {
                    SimulacionClienteEspera::query()->create(['corrida_id' => $corrida->id, 'tipo' => $azar->ponderado($clientes), 'llegada' => CarbonImmutable::instance($t)->utc(),
                        'estado' => 'esperando']);
                }
            }
        }));
    }

    /** Los que esperaron más que la tolerancia, o siguen esperando al cerrar el local, se van. */
    private static function abandonos(CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal, int $tolerancia): void
    {
        $q = SimulacionClienteEspera::query()->where('estado', 'esperando')
            ->where('llegada', '<=', ($corrida->fuera_de_horario || $cal->abierto($hasta) ? $hasta->subMinutes($tolerancia) : $hasta)->format('Y-m-d H:i:s.v'));
        $n = (clone $q)->count();
        if ($n === 0) {
            return;
        }
        BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($q, $n, $hasta, $corrida, $tolerancia) {
            $q->update(['estado' => 'abandono', 'atendido' => $hasta->format('Y-m-d H:i:s.v')]);
            RegistroEventos::sistema($n === 1 ? 'Un cliente se fue sin ser atendido' : "{$n} clientes se fueron sin ser atendidos",
                "Esperaron más de {$tolerancia} min o cerró el local: no había quien los atienda.", 'operacion', 'cliente.abandono', $hasta, null, $corrida->id);
        }));
    }

    /** Si el ciclo falló entero (y se deshizo), la tarea se da por fallida para no reintentarla en bucle. */
    private static function marcarFallida(int $id, string $error, CarbonImmutable $t): void
    {
        DB::connection(ModoDemo::CONEXION)->table('simulacion_empleado_tareas')->where('id', $id)->whereIn('estado', ['en_curso', 'intervencion'])
            ->update(['estado' => 'fallida', 'clave_activa' => null, 'empleado_activo' => null, 'fin' => $t->format('Y-m-d H:i:s.v'),
                'resultado' => Str::limit('Falló: '.$error, 250), 'updated_at' => RelojNegocio::real()->format('Y-m-d H:i:s.v')]);
    }

    // ================================================================ Un ciclo

    /**
     * Una decisión dentro del ciclo (la hora de negocio ya está congelada en el instante).
     *
     * @return array{operacion: ?string, resultado: string, motivo: ?string}
     */
    public function ejecutar(array $decision): array
    {
        $t = CarbonImmutable::instance(RelojNegocio::ahora())->utc();

        return match ($decision['accion'] ?? null) {
            'completar' => $this->completar((int) $decision['tarea'], $t),
            'resolver' => $this->resolverSolo((int) $decision['tarea'], $t),
            'asignar' => $this->asignar($t),
            default => ['operacion' => null, 'resultado' => 'sin_operacion', 'motivo' => null],
        };
    }

    private function asignar(CarbonImmutable $t): array
    {
        $par = self::elegir($t, $this->corrida->id);
        if ($par === null) {
            return ['operacion' => null, 'resultado' => 'sin_operacion', 'motivo' => null];
        }

        return $this->iniciar($par['empleado'], $par['tarea'], $t);
    }

    // ================================================================ 1–3. Evaluar, filtrar y priorizar

    /**
     * El primer empleado libre (el que más tiempo lleva sin tarea) con la tarea que más le
     * conviene entre las que puede hacer. Solo lee.
     *
     * @return array{empleado: SimulacionEmpleado, tarea: array, puntaje: int}|null
     */
    public static function elegir(CarbonImmutable $t, int $corridaId): ?array
    {
        $t = $t->utc(); // las columnas guardan UTC
        $libres = self::libres($t, $corridaId);
        if ($libres === []) {
            return null;
        }
        $candidatas = self::candidatas($t, $libres);
        if ($candidatas === []) {
            return null;
        }
        $activosQc = SimulacionEmpleado::query()->where('estado_laboral', 'activo')->get()->filter(fn ($e) => $e->puede('control_calidad'))->pluck('id')->all();
        // Tras MAX_RECHAZOS rechazos del sistema en un día virtual, nadie vuelve a intentar esa tarea
        // hasta que cambie la situación (queda a la vista en las intervenciones): sin bucles de reintentos.
        $agotadas = SimulacionEmpleadoTarea::query()->where('corrida_id', $corridaId)->where('estado', 'fallida')
            ->where('fin', '>', $t->subDay()->format('Y-m-d H:i:s.v'))->groupBy('clave')->havingRaw('count(*) >= ?', [self::MAX_RECHAZOS])->pluck('clave')->all();
        $candidatas = array_values(array_filter($candidatas, fn ($c) => ! in_array($c['clave'], $agotadas, true)));
        foreach ($libres as ['empleado' => $e, 'jornada' => $j]) {
            $mejor = null;
            $carga = null;
            $cargaDia = self::cargaDelDia($e, $t);
            $bloqueadas = SimulacionEmpleadoTarea::query()->where('empleado_id', $e->id)->where('estado', 'fallida')
                ->where('fin', '>', $t->subHour()->format('Y-m-d H:i:s.v'))->pluck('clave')->all();
            // S7: solo las tareas que su rol de MobilPro permite (las mismas capacidades que exigen las rutas).
            $permitidas = self::tareasPermitidas($e);
            foreach ($candidatas as $c) {
                if (in_array($c['clave'], $bloqueadas, true) || ! in_array($c['tipo'], $permitidas, true) || ! self::puede($e, $c, $activosQc)) {
                    continue;
                }
                if (in_array($c['tipo'], self::DE_ORDEN, true) && $c['responsable'] === null) {
                    $carga ??= Empleados::carga($e);
                    if ($carga >= $e->max_ordenes) {
                        continue; // ya tiene todas las órdenes que puede llevar
                    }
                }
                // ¿Le alcanza el horario? (o las horas extra que tiene permitidas)
                $limite = CarbonImmutable::instance($j->salida_prevista)->addMinutes($e->permite_extra ? $e->max_extra_min : 0);
                $min = self::minutos($e, $c, $cargaDia, self::azar($corridaId, $e, $c, $t), $t);
                if ($t->addMinutes($min) > $limite) {
                    continue;
                }
                $puntaje = self::puntaje($e, $c);
                if ($mejor === null || $puntaje > $mejor['puntaje']) {
                    $mejor = ['empleado' => $e, 'tarea' => $c, 'puntaje' => $puntaje];
                }
            }
            if ($mejor !== null) {
                return $mejor;
            }
        }

        return null;
    }

    /**
     * Empleados presentes, en horario, fuera del descanso y sin tarea, ordenados por quién
     * lleva más tiempo libre.
     *
     * @return list<array{empleado: SimulacionEmpleado, jornada: SimulacionJornada}>
     */
    public static function libres(CarbonImmutable $t, int $corridaId): array
    {
        $t = $t->utc();
        $ts = $t->format('Y-m-d H:i:s.v');
        $jornadas = SimulacionJornada::query()->where('corrida_id', $corridaId)->where('estado', 'abierta')->whereIn('asistencia', ['presente', 'tarde'])
            ->where('entrada', '<=', $ts)->where('salida_prevista', '>', $ts)->get()->keyBy('empleado_id');
        if ($jornadas->isEmpty()) {
            return [];
        }
        $ocupados = SimulacionEmpleadoTarea::query()->whereNotNull('empleado_activo')->pluck('empleado_activo')->all();
        $libres = SimulacionEmpleado::query()->where('estado_laboral', 'activo')->whereIn('id', $jornadas->keys())->whereNotIn('id', $ocupados)->get()
            ->reject(fn ($e) => Nomina::enDescanso($e, $t));
        $ultima = SimulacionEmpleadoTarea::query()->whereIn('empleado_id', $libres->pluck('id'))->selectRaw('empleado_id, max(fin) as fin')
            ->groupBy('empleado_id')->pluck('fin', 'empleado_id');

        return $libres->sortBy(fn ($e) => [(string) ($ultima[$e->id] ?? ''), $e->id])->values()
            ->map(fn ($e) => ['empleado' => $e, 'jornada' => $jornadas[$e->id]])->all();
    }

    /**
     * Tareas que existen ahora en la demo y nadie está haciendo.
     *
     * @param  list<array{empleado: SimulacionEmpleado}>  $libres
     * @return list<array>
     */
    public static function candidatas(CarbonImmutable $t, array $libres): array
    {
        $t = $t->utc();
        $capacidades = collect($libres)->flatMap(fn ($l) => $l['empleado']->capacidades ?? [])->unique()->all();
        $tiene = fn (string $c) => in_array($c, $capacidades, true);
        $activas = SimulacionEmpleadoTarea::query()->whereNotNull('clave_activa')->pluck('clave_activa')->flip();
        $ts = $t->format('Y-m-d H:i:s.v');
        $lista = [];
        $agregar = function (array $c) use (&$lista, $activas) {
            if (! isset($activas[$c['clave']])) {
                $lista[] = $c + ['orden' => null, 'plantilla' => null, 'dificultad' => 1, 'responsable' => null, 'reparo' => null, 'objetivo' => null, 'articulo' => null];
            }
        };

        // Compañeros que pidieron ayuda.
        if ($tiene('supervision')) {
            foreach (SimulacionEmpleadoTarea::query()->where('estado', 'intervencion')->whereNull('intervencion_por')->orderBy('inicio')->limit(5)->get() as $x) {
                $agregar(['tipo' => 'supervision', 'clave' => 'intervencion:'.$x->id, 'sujeto_type' => 'tarea', 'sujeto_id' => $x->id, 'objetivo' => $x->empleado_id,
                    'prioridad' => 95, 'referencia' => $x->datos['referencia'] ?? null, 'dificultad' => min(5, $x->dificultad)]);
            }
        }

        // Clientes esperando (de cada tipo, el de mayor prioridad de atención y, a igualdad, el que llegó primero).
        $conPrioridad = ClientesVirtuales::migrado();
        foreach (['venta', 'recepcion', 'reclamo'] as $tipo) {
            if (! $tiene(CatalogoPersonal::TAREAS[$tipo]['capacidad'])) {
                continue;
            }
            $cli = SimulacionClienteEspera::query()->where('estado', 'esperando')->where('tipo', $tipo)->where('llegada', '<=', $ts)
                ->when($conPrioridad, fn ($q) => $q->orderByDesc('prioridad'))->orderBy('llegada')->orderBy('id')->first();
            if ($cli !== null) {
                $espera = (int) floor(($t->getTimestamp() - CarbonImmutable::instance($cli->llegada)->getTimestamp()) / 60);
                $agregar(['tipo' => $tipo, 'clave' => 'cliente:'.$cli->id, 'sujeto_type' => 'cliente_espera', 'sujeto_id' => $cli->id,
                    'prioridad' => CatalogoPersonal::TAREAS[$tipo]['prioridad'] + min(30, intdiv($espera, 3)) + 4 * (int) ($cli->prioridad ?? 0),
                    'referencia' => $tipo === 'reclamo' ? 'Cliente que reclama' : 'Cliente en el mostrador']);
            }
        }

        // Órdenes según su estado (las que llevan más tiempo sin novedades primero).
        if ($tiene('diagnostico') || $tiene('cotizacion') || $tiene('reparacion') || $tiene('control_calidad') || $tiene('entrega') || $tiene('atencion')) {
            $ordenes = OrdenReparacion::query()->where('estado', '!=', 'entregado')->where('created_at', '<=', $ts)
                ->withCount('diagnosticos')->with(['tiposTrabajo:id,nombre', 'cotizaciones' => fn ($q) => $q->whereIn('estado', ['borrador', 'enviada', 'pendiente'])])
                ->orderBy('updated_at')->orderBy('id')->limit(80)->get();
            $responsables = SimulacionAsignacion::query()->whereIn('orden_id', $ordenes->pluck('id'))->pluck('empleado_id', 'orden_id');
            foreach ($ordenes as $o) {
                $tipo = self::tipoParaOrden($o, $t);
                if ($tipo === null) {
                    continue;
                }
                $plantilla = self::plantilla($o);
                $edad = (int) floor(max(0, $t->getTimestamp() - CarbonImmutable::instance($o->updated_at)->getTimestamp()) / 3600);
                $agregar(['tipo' => $tipo, 'clave' => 'orden:'.$o->id, 'sujeto_type' => 'orden', 'sujeto_id' => $o->id, 'orden' => $o, 'plantilla' => $plantilla,
                    'dificultad' => in_array($tipo, self::TALLER, true) ? CatalogoPersonal::dificultad($plantilla) : 1,
                    'responsable' => $responsables[$o->id] ?? null,
                    'reparo' => $tipo === 'control_calidad' ? SimulacionEmpleadoTarea::query()->where('sujeto_type', 'orden')->where('sujeto_id', $o->id)
                        ->where('tipo', 'reparacion')->where('estado', 'completada')->orderByDesc('fin')->value('empleado_id') : null,
                    'prioridad' => CatalogoPersonal::TAREAS[$tipo]['prioridad'] + min(20, $edad), 'referencia' => $o->numero]);
            }
        }

        $p = SimulacionPersonal::actual();
        // Stock bajo: una reposición por artículo y por día.
        if ($tiene('mercaderia')) {
            $umbral = (int) $p->parametro('umbral_stock');
            $recientes = SimulacionEmpleadoTarea::query()->where('tipo', 'mercaderia')->where('estado', 'completada')
                ->where('fin', '>', $t->subDay()->format('Y-m-d H:i:s.v'))->pluck('sujeto_id')->all();
            if (Escenarios::migrado()) {
                // Lo ya pedido al proveedor (llega con demora) no se vuelve a pedir.
                $recientes = array_merge($recientes, SimulacionProgramado::query()->where('tipo', 'proveedor_entrega')->where('estado', 'pendiente')->pluck('sujeto_id')->all());
            }
            $a = ArticuloInventario::query()->where('activo', true)->whereNotNull('stock')->where('stock', '<=', $umbral)->whereNotIn('id', $recientes)
                ->orderBy('stock')->orderBy('id')->first();
            if ($a !== null) {
                $agregar(['tipo' => 'mercaderia', 'clave' => 'articulo:'.$a->id, 'sujeto_type' => 'articulo', 'sujeto_id' => $a->id, 'articulo' => $a,
                    'prioridad' => CatalogoPersonal::TAREAS['mercaderia']['prioridad'] + max(0, $umbral - (int) $a->stock) * 5, 'referencia' => Stock::nombre($a)]);
            }
        }
        // Conteo periódico de stock.
        if ($tiene('ajuste_stock')) {
            $dias = (int) $p->parametro('dias_conteo');
            $hubo = SimulacionEmpleadoTarea::query()->where('tipo', 'ajuste')->where('estado', 'completada')
                ->where('fin', '>', $t->subDays($dias)->format('Y-m-d H:i:s.v'))->exists();
            if (! $hubo && ArticuloInventario::query()->where('activo', true)->where('stock', '>', 0)->exists()) {
                $agregar(['tipo' => 'ajuste', 'clave' => 'conteo', 'sujeto_type' => null, 'sujeto_id' => null, 'prioridad' => CatalogoPersonal::TAREAS['ajuste']['prioridad'],
                    'referencia' => 'Conteo de stock']);
            }
        }

        return $lista;
    }

    /** Qué tarea corresponde a una orden en su estado actual (o ninguna todavía). */
    private static function tipoParaOrden(OrdenReparacion $o, CarbonImmutable $t): ?string
    {
        return match ($o->estado) {
            'recibido', 'pendiente_diagnostico' => 'diagnostico',
            'en_diagnostico' => $o->diagnosticos_count === 0 ? 'diagnostico' : (FlujoOrden::tieneAutorizacion($o) ? 'reparacion' : 'cotizacion'),
            'esperando_aprobacion' => ($c = $o->cotizaciones->first()) === null ? 'reparacion'
                // El cliente responde un tiempo después de recibir la cotización.
                : (CarbonImmutable::instance($c->created_at)->addHours(self::horasRespuesta($o)) <= $t ? 'aprobacion' : null),
            'pendiente_reparacion', 'en_reparacion' => 'reparacion',
            'esperando_repuesto' => self::necesitaModulo($o) && (self::sinRepuesto($o, $t) || GeneradorDemo::moduloPara($o->dispositivo_id) === null) ? null : 'reparacion',
            'en_control_calidad' => 'control_calidad',
            // El cliente viene a retirar un tiempo después de que la orden quedó lista.
            'listo_para_retirar', 'sin_reparacion', 'cancelado' => CarbonImmutable::instance($o->updated_at)->addHours(self::horasRetiro($o)) <= $t ? 'entrega' : null,
            default => null,
        };
    }

    /** Filtro de capacidad, especialidad, dificultad, responsable y control cruzado. */
    private static function puede(SimulacionEmpleado $e, array $c, array $activosQc): bool
    {
        if (! $e->puede(CatalogoPersonal::TAREAS[$c['tipo']]['capacidad'])) {
            return false;
        }
        if (in_array($c['tipo'], self::TALLER, true)) {
            if (! $e->aceptaTrabajo($c['plantilla']) || $c['dificultad'] > $e->dificultad_maxima) {
                return false;
            }
        }
        // S7: la cotización que prepara recepción o venta (en MobilPro el técnico no cotiza) no es tomar la orden.
        if (in_array($c['tipo'], self::DE_ORDEN, true) && self::llevaLaOrden($e, $c['tipo']) && $c['responsable'] !== null && $c['responsable'] !== $e->id
            && SimulacionEmpleado::query()->whereKey($c['responsable'])->where('estado_laboral', 'activo')->exists()) {
            return false; // la orden es de un compañero que sigue trabajando
        }
        // El control de calidad lo hace otro, salvo que nadie más pueda hacerlo.
        if ($c['tipo'] === 'control_calidad' && $c['reparo'] === $e->id && count(array_diff($activosQc, [$e->id])) > 0) {
            return false;
        }

        return ! ($c['tipo'] === 'supervision' && $c['objetivo'] === $e->id);
    }

    /** ¿La tarea lo hace responsable de la orden? Diagnóstico y reparación siempre; la cotización, solo si es técnico. */
    private static function llevaLaOrden(SimulacionEmpleado $e, string $tipo): bool
    {
        return $tipo !== 'cotizacion' || $e->rol === 'tecnico';
    }

    private static function puntaje(SimulacionEmpleado $e, array $c): int
    {
        // Prioridad de atención cambiada por una intervención (etapa R8): suma o resta puntos al tipo de tarea.
        $p = $c['prioridad'] + (int) ((SimulacionPersonal::actual()->parametro('prioridades') ?? [])[$c['tipo']] ?? 0);
        if ($c['responsable'] === $e->id) {
            $p += 15; // sus propias órdenes primero (continuidad)
        }
        if (in_array($c['tipo'], self::TALLER, true)) {
            $p += $e->esEspecialista($c['plantilla']) ? 10 : 0;
            $p -= max(0, $c['dificultad'] - $e->habilidad('tecnica')) * 3;
        }
        foreach ($e->objetivos ?? [] as $o) {
            if ((CatalogoPersonal::OBJETIVOS[$o['tipo'] ?? '']['tarea'] ?? null) === $c['tipo']) {
                $p += 10; // trabaja para su objetivo
                break;
            }
        }

        return $p;
    }

    // ================================================================ Duración, errores, autonomía

    /** Minutos virtuales que le lleva la tarea. */
    public static function minutos(SimulacionEmpleado $e, array $c, int $cargaDelDia, GeneradorDemo $azar, ?CarbonImmutable $t = null): int
    {
        $dif = $c['dificultad'];
        $base = match ($c['tipo']) {
            'diagnostico' => 15 + $dif * 10,
            'reparacion' => 20 + $dif * 25,
            default => CatalogoPersonal::TAREAS[$c['tipo']]['minutos'],
        };
        $factor = self::factorExperiencia($e->experiencia_meses, [1.5, 1.2, 1.0, 0.85])
            * (100 / max(50, $e->productividad))
            * (in_array($c['tipo'], self::TALLER, true) && $e->esEspecialista($c['plantilla']) ? 0.8 : 1.0)
            * (1.3 - 0.1 * $e->habilidad(CatalogoPersonal::TAREAS[$c['tipo']]['habilidad']))
            * (1 + 0.03 * max(0, $cargaDelDia - 8))
            * ($azar->entero(85, 115) / 100);
        // Escenarios (etapa R7): falla de Internet o sobrecarga hacen todo más lento; demoras en reparaciones, el taller.
        $f = $t !== null ? Escenarios::factores($t, SimulacionReloj::actual()->corrida_id) : null;
        $factor *= $f === null ? 1.0 : $f['duracion'] * ($f !== null && $c['tipo'] === 'reparacion' ? $f['duracion_reparacion'] : 1.0);

        return max(3, (int) round($base * $factor));
    }

    /** Probabilidad (%) de cometer un error: dificultad, experiencia, habilidad, carga y especialidad. */
    public static function probabilidadError(SimulacionEmpleado $e, array $c, int $cargaDelDia): int
    {
        if (in_array($c['tipo'], ['aprobacion', 'supervision'], true)) {
            return 0;
        }
        $p = $c['dificultad'] * 4
            * self::factorExperiencia($e->experiencia_meses, [2.0, 1.4, 1.0, 0.6])
            * (1.4 - 0.15 * $e->habilidad(CatalogoPersonal::TAREAS[$c['tipo']]['habilidad']))
            * (1 + 0.1 * max(0, $cargaDelDia - 6))
            * (in_array($c['tipo'], self::TALLER, true) && $e->esEspecialista($c['plantilla']) ? 0.7 : 1.0);

        return max(1, min(40, (int) round($p)));
    }

    /**
     * ¿Necesita intervención? Una tarea de taller dos niveles por encima de su autonomía, siempre;
     * uno, a veces (30 %). S9: con menos de 6 meses de experiencia la brecha cuenta un nivel más y,
     * aun en una tarea a su altura, a veces (10 %) pide que lo revisen.
     */
    public static function necesitaIntervencion(SimulacionEmpleado $e, array $c, GeneradorDemo $azar): bool
    {
        if (! in_array($c['tipo'], self::DE_ORDEN, true)) {
            return false;
        }
        $novato = $e->experiencia_meses < 6;
        $brecha = $c['dificultad'] - $e->autonomia + ($novato ? 1 : 0);

        return $brecha >= 2 || ($brecha === 1 && $azar->probabilidad(30)) || ($novato && $brecha === 0 && $azar->probabilidad(10));
    }

    private static function factorExperiencia(int $meses, array $f): float
    {
        return match (true) {
            $meses < 6 => $f[0],
            $meses < 24 => $f[1],
            $meses < 60 => $f[2],
            default => $f[3],
        };
    }

    private static function cargaDelDia(SimulacionEmpleado $e, CarbonImmutable $t): int
    {
        $dia = $t->setTimezone(Nomina::zona())->startOfDay();

        return SimulacionEmpleadoTarea::query()->where('empleado_id', $e->id)->where('estado', 'completada')
            ->where('fin', '>=', $dia->utc()->format('Y-m-d H:i:s.v'))->count();
    }

    /** Semilla fija por corrida, empleado, tarea e instante: decisiones reproducibles. */
    private static function azar(int $corridaId, SimulacionEmpleado $e, array $c, CarbonImmutable $t): GeneradorDemo
    {
        return new GeneradorDemo(crc32("{$corridaId}|{$e->id}|{$c['clave']}|{$t->getTimestamp()}"));
    }

    // ================================================================ 4–6. Ejecutar, registrar, intervención

    private function iniciar(SimulacionEmpleado $e, array $c, CarbonImmutable $t): array
    {
        $azar = self::azar($this->corrida->id, $e, $c, $t);
        $carga = self::cargaDelDia($e, $t);
        $min = self::minutos($e, $c, $carga, $azar, $t);
        $error = $azar->probabilidad(self::probabilidadError($e, $c, $carga));
        // El error se paga con tiempo (rehacer); en la reparación queda un defecto para el control de calidad.
        if ($error && ! in_array($c['tipo'], ['reparacion', 'control_calidad'], true)) {
            $min = (int) round($min * 1.5);
        }
        $intervencion = self::necesitaIntervencion($e, $c, $azar);
        $tarea = null;
        try {
            // S7: el sistema autoriza con su rol (un cambio de rol entre la elección y el inicio se rechaza).
            UsuariosVirtuales::exigir($this->actor($e), $c['tipo']);
            $tarea = DB::transaction(function () use ($e, $c, $t, $min, $error, $intervencion) {
                $tarea = SimulacionEmpleadoTarea::query()->create([
                    'corrida_id' => $this->corrida->id, 'empleado_id' => $e->id, 'tipo' => $c['tipo'], 'clave' => $c['clave'], 'clave_activa' => $c['clave'],
                    'empleado_activo' => $e->id, 'sujeto_type' => $c['sujeto_type'], 'sujeto_id' => $c['sujeto_id'],
                    'estado' => $intervencion ? 'intervencion' : 'en_curso', 'dificultad' => $c['dificultad'],
                    'especialidad' => $c['plantilla'] ? CatalogoPersonal::especialidadDe($c['plantilla']) : null,
                    'inicio' => $t, 'fin_previsto' => $intervencion ? null : $t->addMinutes($min), 'minutos_estimados' => $min, 'con_error' => $error,
                    'requiere_intervencion' => $intervencion, 'ciclo_id' => $this->cicloId,
                    'datos' => ['referencia' => $c['referencia'], 'plantilla' => $c['plantilla'], 'restante' => $intervencion ? $min : null],
                ]);
                $this->eventos->enTarea($e->id, $tarea->id);
                try {
                    $this->alIniciar($e, $c, $tarea, $t);
                } finally {
                    $this->eventos->enTarea(null, null);
                }

                return $tarea;
            });
        } catch (UniqueConstraintViolationException) {
            // Otro ya la tomó (o el empleado ya tenía tarea): no se duplica.
            return ['operacion' => 'empleado.'.$c['tipo'], 'resultado' => 'sin_operacion', 'motivo' => 'La tarea ya estaba tomada.'];
        } catch (ValidationException $ex) {
            return $this->rechazo($e, $c['tipo'], $c['clave'], $c['referencia'], $ex, $t, $c['sujeto_type'], $c['sujeto_id']);
        }
        if ($intervencion) {
            $this->evento($e, 'empleado.intervencion', 'Pidió ayuda: la tarea supera su autonomía', $c['referencia'],
                CatalogoPersonal::TAREAS[$c['tipo']]['texto'].' de dificultad '.$c['dificultad'].'/5 (autonomía '.$e->autonomia.'/5)', $c['orden'], 'correccion');
        }

        return ['operacion' => 'empleado.'.$c['tipo'].'.inicio', 'resultado' => 'exitoso', 'motivo' => null];
    }

    /** Lo que pasa al empezar la tarea (tomar la orden, pasarla a reparación, usar el repuesto…). */
    private function alIniciar(SimulacionEmpleado $e, array $c, SimulacionEmpleadoTarea $tarea, CarbonImmutable $t): void
    {
        switch ($c['tipo']) {
            case 'recepcion':
            case 'venta':
            case 'reclamo':
                $n = SimulacionClienteEspera::query()->whereKey($c['sujeto_id'])->where('estado', 'esperando')->update(['estado' => 'atendiendo', 'empleado_id' => $e->id]);
                if ($n !== 1) {
                    throw ValidationException::withMessages(['cliente' => 'Ese cliente ya está siendo atendido.']);
                }
                break;

            case 'diagnostico':
                $orden = OrdenReparacion::query()->findOrFail($c['sujeto_id']);
                $actor = $this->operador($e, $orden, true);
                if ($orden->tecnico_id === null) {
                    Tecnicos::tomar($orden, $actor); // atómica: si otro la tomó, se rechaza con quién la tiene
                } elseif (in_array($orden->estado, ['recibido', 'pendiente_diagnostico'], true)) {
                    FlujoOrden::cambiar($orden, 'en_diagnostico', 'Comenzó el diagnóstico', $actor);
                }
                $this->hacerResponsable($e, $orden, $t);
                $this->evento($e, 'orden.tomada', 'Tomó la orden y comenzó el diagnóstico', $this->equipo($orden), 'Responsable: '.$e->nombreCompleto(), $orden);
                break;

            case 'cotizacion':
                if (self::llevaLaOrden($e, 'cotizacion')) {
                    $this->hacerResponsable($e, OrdenReparacion::query()->findOrFail($c['sujeto_id']), $t);
                }
                break;

            case 'reparacion':
                $orden = OrdenReparacion::query()->with('dispositivo.marca', 'tiposTrabajo')->findOrFail($c['sujeto_id']);
                $actor = $this->operador($e, $orden, true);
                $this->hacerResponsable($e, $orden, $t);
                if (self::necesitaModulo($orden) && $orden->repuestos()->doesntExist()) {
                    $modulo = self::sinRepuesto($orden, $t) ? null : GeneradorDemo::moduloPara($orden->dispositivo_id);
                    if ($modulo === null) {
                        // Sin stock del módulo: la orden queda esperando el repuesto (operación real) y la tarea termina.
                        if ($orden->estado !== 'esperando_repuesto') {
                            FlujoOrden::cambiar($orden, 'esperando_repuesto', 'Sin stock del módulo', $actor);
                        }
                        $tarea->fill(['estado' => 'completada', 'fin' => $t, 'fin_previsto' => $t, 'minutos_reales' => 0, 'clave_activa' => null, 'empleado_activo' => null,
                            'requiere_intervencion' => false, 'con_error' => false, 'resultado' => 'Sin stock del módulo: la orden espera el repuesto'])->save();
                        $this->evento($e, 'orden.esperando_repuesto', 'No hay stock del módulo: la orden queda esperando el repuesto', $this->equipo($orden), null, $orden);

                        return;
                    }
                    if ($orden->estado !== 'en_reparacion') {
                        FlujoOrden::cambiar($orden, 'en_reparacion', $orden->estado === 'esperando_repuesto' ? 'Llegó el repuesto' : 'Comenzó la reparación', $actor);
                    }
                    $antes = (int) $modulo->stock;
                    TallerOrden::usarRepuesto($orden->fresh(), ['articulo_inventario_id' => $modulo->id, 'cantidad' => 1], $actor);
                    $this->evento($e, 'stock.repuesto', 'Utilizó un módulo del inventario', Stock::nombre($modulo), 'Stock de demostración: '.$antes.' → '.($antes - 1), $orden);
                } elseif ($orden->estado !== 'en_reparacion') {
                    FlujoOrden::cambiar($orden, 'en_reparacion', $orden->estado === 'esperando_repuesto' ? 'Llegó el repuesto' : 'Comenzó la reparación', $actor);
                }
                $this->evento($e, 'orden.en_reparacion', 'Comenzó la reparación', $this->equipo($orden), null, $orden);
                break;

            case 'ajuste':
                $ids = ArticuloInventario::query()->where('activo', true)->where('stock', '>', 0)->orderBy('id')->limit(200)->pluck('id')->all();
                $id = self::azar($this->corrida->id, $e, ['clave' => 'conteo-articulo'], $t)->elegir($ids);
                $tarea->fill(['sujeto_type' => 'articulo', 'sujeto_id' => $id])->save();
                break;

            case 'supervision':
                $n = SimulacionEmpleadoTarea::query()->whereKey($c['sujeto_id'])->where('estado', 'intervencion')->whereNull('intervencion_por')->update(['intervencion_por' => $e->id]);
                if ($n !== 1) {
                    throw ValidationException::withMessages(['tarea' => 'Esa intervención ya la tomó otro compañero.']);
                }
                break;
        }
    }

    private function completar(int $id, CarbonImmutable $t): array
    {
        $tarea = SimulacionEmpleadoTarea::query()->lockForUpdate()->find($id);
        if ($tarea === null || $tarea->estado !== 'en_curso' || $tarea->fin_previsto === null || CarbonImmutable::instance($tarea->fin_previsto) > $t) {
            return ['operacion' => null, 'resultado' => 'sin_operacion', 'motivo' => null];
        }
        $e = SimulacionEmpleado::query()->findOrFail($tarea->empleado_id);
        try {
            $this->eventos->enTarea($e->id, $tarea->id);
            try {
                // S7: al registrar la operación, el sistema vuelve a controlar el permiso (pudo cambiar su rol).
                UsuariosVirtuales::exigir($this->actor($e), $tarea->tipo);
                $r = DB::transaction(fn () => $this->alCompletar($e, $tarea, $t));
            } finally {
                $this->eventos->enTarea(null, null);
            }
        } catch (ValidationException $ex) {
            $tarea->fill(['estado' => 'fallida', 'fin' => $t, 'clave_activa' => null, 'empleado_activo' => null,
                'minutos_reales' => self::minutosEntre($tarea->inicio, $t), 'resultado' => Str::limit('Rechazada: '.(collect($ex->errors())->flatten()->first() ?? 'regla de negocio'), 250)])->save();
            $this->liberarCliente($tarea);

            return $this->rechazo($e, $tarea->tipo, $tarea->clave, $tarea->datos['referencia'] ?? null, $ex, $t, $tarea->sujeto_type, $tarea->sujeto_id, false);
        }
        $tarea->refresh();
        $tarea->fill(['estado' => 'completada', 'fin' => $t, 'clave_activa' => null, 'empleado_activo' => null, 'minutos_reales' => self::minutosEntre($tarea->inicio, $t),
            'resultado' => Str::limit($r['resultado'], 250), 'importe' => $r['importe'] ?? null, 'datos' => array_merge($tarea->datos ?? [], $r['datos'] ?? [])])->save();

        return ['operacion' => 'empleado.'.$tarea->tipo, 'resultado' => 'exitoso', 'motivo' => null];
    }

    /**
     * La operación real al terminar la tarea.
     *
     * @return array{resultado: string, importe?: ?string, datos?: array}
     */
    private function alCompletar(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, CarbonImmutable $t): array
    {
        $azar = new GeneradorDemo(crc32("{$this->corrida->id}|fin|{$tarea->id}|{$t->getTimestamp()}"));
        $errorTexto = $tarea->con_error ? ' (cometió un error y tuvo que rehacer parte: tardó más)' : '';

        switch ($tarea->tipo) {
            case 'recepcion':
                return $this->terminarRecepcion($e, $tarea, $azar, $errorTexto, $t);

            case 'venta':
                return $this->terminarVenta($e, $tarea, $azar, $t);

            case 'reclamo':
                return $this->terminarReclamo($e, $tarea, $azar, $t);

            case 'diagnostico':
                $orden = OrdenReparacion::query()->with('tiposTrabajo', 'dispositivo.marca')->findOrFail($tarea->sujeto_id);
                $plantilla = self::plantilla($orden);
                TallerOrden::diagnosticar($orden, ['diagnostico' => GeneradorDemo::TRABAJOS[$plantilla]['diagnostico'], 'procedimiento' => 'Según diagnóstico.'], $this->operador($e, $orden, true));
                $this->evento($e, 'orden.diagnosticada', 'Registró el diagnóstico', $this->equipo($orden), GeneradorDemo::TRABAJOS[$plantilla]['diagnostico'].$errorTexto, $orden);
                $this->eventoError($e, $tarea, 'Tuvo que repetir el diagnóstico', $orden);

                return ['resultado' => 'Diagnóstico registrado'.$errorTexto];

            case 'cotizacion':
                $orden = OrdenReparacion::query()->with('tiposTrabajo', 'dispositivo.marca')->findOrFail($tarea->sujeto_id);
                $actor = $this->operador($e, $orden, self::llevaLaOrden($e, 'cotizacion'));
                FlujoAutomatico::verificarEquipo($orden, $actor);
                $c = $this->cotizar($orden, self::plantilla($orden), $actor);
                // Cotizaciones::marcar ya pasa la orden a «esperando aprobación» cuando el flujo lo permite.
                if ($orden->fresh()->estado !== 'esperando_aprobacion') {
                    FlujoOrden::cambiar($orden->fresh(), 'esperando_aprobacion', 'Cotización enviada', $actor);
                }
                $total = Dinero::normalizar($c->getRawOriginal('total'));
                $this->evento($e, 'cotizacion.enviada', 'Generó la cotización y la envió al cliente', $this->equipo($orden), 'Total: '.Dinero::formatear($total).$errorTexto, $orden);
                $this->eventoError($e, $tarea, 'Corrigió la cotización antes de enviarla', $orden);

                return ['resultado' => 'Cotización enviada: '.Dinero::formatear($total), 'importe' => $total];

            case 'aprobacion':
                $orden = OrdenReparacion::query()->with('dispositivo.marca')->findOrFail($tarea->sujeto_id);
                $pendiente = $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->first();
                $actor = $this->operador($e, $orden);
                if ($pendiente === null) {
                    return ['resultado' => 'La cotización ya tenía respuesta'];
                }
                if ($pendiente->estado === 'borrador') {
                    Cotizaciones::marcar($pendiente, 'pendiente');
                }
                if (($cv = ClientesVirtuales::deOrden($orden)) !== null) {
                    return $this->aprobacionCliente($e, $orden, $pendiente->fresh(), $cv, $azar, $t, $actor);
                }
                $total = Dinero::normalizar($pendiente->getRawOriginal('total'));
                $fecha = Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i');
                // Decide el cliente; quien lo atiende influye un poco (atención al cliente).
                if ($azar->probabilidad(85 + 3 * ($e->habilidad('atencion') - 3))) {
                    Cotizaciones::decidir($pendiente->fresh(), ['decision' => 'aprobada', 'fecha' => $fecha, 'medio' => 'whatsapp'], $actor);
                    FlujoOrden::cambiar($orden->fresh(), 'pendiente_reparacion', 'Cotización aprobada', $actor);
                    $this->evento($e, 'cotizacion.aprobada', 'El cliente aprobó la cotización (WhatsApp)', $this->equipo($orden), 'Cargo en cuenta corriente: '.Dinero::formatear($total), $orden);

                    return ['resultado' => 'El cliente aprobó la cotización', 'importe' => $total, 'datos' => ['aprobada' => true]];
                }
                Cotizaciones::decidir($pendiente->fresh(), ['decision' => 'rechazada', 'fecha' => $fecha, 'medio' => 'telefono'], $actor);
                FlujoOrden::cambiar($orden->fresh(), 'sin_reparacion', 'El cliente no aceptó el presupuesto', $actor);
                $this->evento($e, 'cotizacion.rechazada', 'El cliente rechazó la cotización', $this->equipo($orden), 'La orden queda sin reparación', $orden);

                return ['resultado' => 'El cliente rechazó la cotización', 'datos' => ['aprobada' => false]];

            case 'reparacion':
                $orden = OrdenReparacion::query()->with('tiposTrabajo', 'dispositivo.marca')->findOrFail($tarea->sujeto_id);
                $plantilla = self::plantilla($orden);
                TallerOrden::guardarReparacion($orden, ['reparacion_trabajo' => 'Trabajo realizado: '.mb_strtolower($plantilla).'.', 'reparacion_fin' => now()]);
                FlujoOrden::cambiar($orden->fresh(), 'en_control_calidad', 'Reparación terminada', $this->operador($e, $orden, true));
                $this->evento($e, 'orden.reparada', 'Terminó la reparación', $this->equipo($orden), 'Pasa a control de calidad', $orden);

                // Un error en la reparación deja un defecto: lo puede detectar (o no) el control de calidad.
                return ['resultado' => 'Reparación terminada', 'datos' => ['defecto' => $tarea->con_error]];

            case 'control_calidad':
                return $this->terminarControl($e, $tarea, $azar);

            case 'entrega':
                return $this->terminarEntrega($e, $tarea, $azar, $t);

            case 'mercaderia':
                $a = ArticuloInventario::query()->findOrFail($tarea->sujeto_id);
                $antes = (int) $a->stock;
                $cantidad = max(3, 10 - $antes);
                if (Escenarios::migrado()) {
                    // Etapa R7: la compra tiene costo (economía simulada), puede llegar con demora o incompleta.
                    $r = EconomiaSimulada::reponer($a, $cantidad, $this->actor($e), $t, $this->corrida, $tarea->id);
                    $this->evento($e, $r['pedido'] ? 'stock.pedido' : 'stock.ingreso', $r['pedido'] ? 'Hizo un pedido al proveedor' : 'Registró un ingreso de mercadería',
                        Stock::nombre($a), $r['resultado'].$errorTexto, $a, 'mercaderia');

                    return ['resultado' => $r['resultado']];
                }
                $proveedor = Proveedor::query()->orderBy('id')->first() ?? Proveedor::query()->create(['nombre' => 'Distribuidora Demo']);
                Stock::mover($a, $cantidad, 'ingreso_mercaderia', $proveedor, $this->actor($e), "Ingreso de mercadería — {$proveedor->nombre}");
                $this->evento($e, 'stock.ingreso', 'Registró un ingreso de mercadería', Stock::nombre($a), "Proveedor: {$proveedor->nombre} — +{$cantidad} u. — Stock: {$antes} → ".($antes + $cantidad).$errorTexto, $a);

                return ['resultado' => "Repuso {$cantidad} u. de ".Stock::nombre($a)];

            case 'ajuste':
                $a = ArticuloInventario::query()->find($tarea->sujeto_id);
                if ($a === null || (int) $a->stock <= 0) {
                    return ['resultado' => 'El artículo ya no tenía stock para contar'];
                }
                $antes = (int) $a->stock;
                if ($azar->probabilidad(30)) {
                    [$cantidad, $motivo] = $azar->probabilidad(60) ? [-1, 'Unidad dañada al revisarla'] : [1, 'Conteo físico: había una unidad más'];
                    Stock::mover($a, $cantidad, 'ajuste_manual', null, $this->actor($e), "Corrección: {$motivo}");
                    $this->evento($e, 'stock.ajuste', 'Contó el stock y lo ajustó', Stock::nombre($a), "Motivo: {$motivo} — Stock: {$antes} → ".($antes + $cantidad), $a);

                    return ['resultado' => "Ajuste: {$motivo}"];
                }
                $this->evento($e, 'stock.conteo', 'Contó el stock: sin diferencias', Stock::nombre($a), "Stock: {$antes}", $a);

                return ['resultado' => 'Conteo sin diferencias'];

            case 'supervision':
                $objetivo = SimulacionEmpleadoTarea::query()->lockForUpdate()->find($tarea->sujeto_id);
                if ($objetivo === null || $objetivo->estado !== 'intervencion') {
                    return ['resultado' => 'La intervención ya no hacía falta'];
                }
                $restante = (int) ($objetivo->datos['restante'] ?? $objetivo->minutos_estimados);
                $objetivo->fill(['estado' => 'en_curso', 'fin_previsto' => $t->addMinutes($restante), 'intervencion_resuelta' => $t])->save();
                $quien = SimulacionEmpleado::query()->find($objetivo->empleado_id);
                $this->evento($e, 'empleado.intervencion_resuelta', 'Ayudó a un compañero con una tarea difícil', $objetivo->datos['referencia'] ?? null,
                    ($quien?->nombreCompleto() ?? 'Su compañero').' continúa: termina en '.$restante.' min', null, 'correccion');

                return ['resultado' => 'Intervención resuelta para '.($quien?->nombreCompleto() ?? 'un compañero')];
        }

        throw new RuntimeException('Tipo de tarea desconocido: '.$tarea->tipo);
    }

    private function resolverSolo(int $id, CarbonImmutable $t): array
    {
        $tarea = SimulacionEmpleadoTarea::query()->lockForUpdate()->find($id);
        $espera = (int) SimulacionPersonal::actual()->parametro('espera_intervencion_min');
        if ($tarea === null || $tarea->estado !== 'intervencion' || $tarea->intervencion_por !== null
            || CarbonImmutable::instance($tarea->inicio)->addMinutes($espera) > $t) {
            return ['operacion' => null, 'resultado' => 'sin_operacion', 'motivo' => null];
        }
        $restante = (int) round(((int) ($tarea->datos['restante'] ?? $tarea->minutos_estimados)) * 1.5);
        $tarea->fill(['estado' => 'en_curso', 'fin_previsto' => $t->addMinutes($restante), 'intervencion_resuelta' => $t,
            'datos' => array_merge($tarea->datos ?? [], ['sin_ayuda' => true])])->save();
        $e = SimulacionEmpleado::query()->findOrFail($tarea->empleado_id);
        $this->evento($e, 'empleado.intervencion_resuelta', 'Nadie pudo ayudarlo: siguió solo, más despacio', $tarea->datos['referencia'] ?? null,
            "Esperó {$espera} min; termina en {$restante} min", null, 'correccion');

        return ['operacion' => 'empleado.intervencion', 'resultado' => 'exitoso', 'motivo' => null];
    }

    // ================================================================ Operaciones al terminar

    private function terminarRecepcion(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, GeneradorDemo $azar, string $errorTexto, CarbonImmutable $t): array
    {
        $dispositivo = $azar->dispositivoConModulos();
        if ($dispositivo === null) {
            throw ValidationException::withMessages(['dispositivo' => 'No hay dispositivos en el catálogo de la demo.']);
        }
        $actor = $this->actor($e);
        $hoy = Carbon::now(CuentaCorriente::ZONA);
        $cv = ClientesVirtuales::deEspera($tarea->sujeto_id);
        $dias = $azar->entero(1, 4);
        if ($cv !== null) {
            // El plazo depende de la carga real del taller; el cliente decide si le sirve.
            $dias = (int) max(1, min(15, ceil(self::plazoTaller()) + $azar->entero(0, 1)));
            $espera = $this->esperaDe($tarea);
            $decision = DecisionesCliente::dejaEquipo($cv, $dias, $azar);
            if (! $decision['deja']) {
                SimulacionClienteEspera::query()->whereKey($tarea->sujeto_id)->update(['estado' => 'atendido', 'atendido' => $t->format('Y-m-d H:i:s.v')]);
                ClientesVirtuales::experiencia($cv, DecisionesCliente::porEspera($cv, $espera) - 2, 'sin_reparacion', $decision['motivo'].($espera ? " · esperó {$espera} min" : ''), $t, $this->corrida->id);
                ClientesVirtuales::terminarVisita($cv, $t, $this->corrida);
                $this->evento($e, 'cliente.sin_reparacion', 'Atendió a un cliente que no dejó el equipo', $cv->nombreCompleto(), $decision['motivo'], null, 'recepcion');

                return ['resultado' => 'El cliente no dejó el equipo: '.$decision['motivo'], 'datos' => ['dejo' => false, 'cliente_virtual' => $cv->codigo]];
            }
            $cliente = ClientesVirtuales::clienteDemo($cv);
        } else {
            $cliente = $azar->probabilidad(60) && ($ids = Cliente::query()->orderBy('id')->limit(500)->pluck('id')->all()) !== []
                ? Cliente::findOrFail($azar->elegir($ids)) : GeneradorDemo::crearCliente(Cliente::withTrashed()->count() + 1);
        }
        $plantilla = $azar->probabilidad(50) ? 'Cambio de módulo / pantalla' : $azar->elegir(array_keys(GeneradorDemo::TRABAJOS));
        $tipo = GeneradorDemo::tipoTrabajo($plantilla);
        $falla = $azar->elegir(GeneradorDemo::TRABAJOS[$plantilla]['fallas']);
        $orden = RegistroOrden::crear([
            'cliente_id' => $cliente->id, 'dispositivo_id' => $dispositivo->id, 'tipo_dispositivo' => 'celular',
            'color' => $azar->elegir(GeneradorDemo::COLORES), 'como_se_dano' => $azar->elegir(FlujoAutomatico::COMO_SE_DANO),
            'estado_encendido' => str_contains($falla, 'no enciende') ? 'no_enciende' : 'enciende', 'desbloqueo' => 'no_informado',
            'fecha_ingreso' => $hoy->format('Y-m-d H:i:s'), 'falla_declarada' => $falla,
            'fecha_estimada' => $this->cal->sumarDiasLaborales($hoy, $dias)->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d'),
            'medio_comunicacion' => 'whatsapp',
            'checklist' => [['item' => 'enciende', 'resultado' => str_contains($falla, 'no enciende') ? 'falla' : 'funciona']],
            'accesorios' => $azar->probabilidad(30) ? [['nombre' => 'Funda', 'cantidad' => 1]] : [],
            'observaciones_recepcion' => 'Ingreso simulado (empleado virtual).',
            'tipos_trabajo' => $tipo ? [$tipo->id] : [],
            // Sin técnico: la toma un técnico virtual libre (asignación atómica del taller).
        ], $actor);
        SimulacionClienteEspera::query()->whereKey($tarea->sujeto_id)->update(['estado' => 'atendido', 'atendido' => $hoy->copy()->utc()->format('Y-m-d H:i:s.v')]);
        $equipo = $dispositivo->nombreCompleto();
        $this->evento($e, 'orden.recibida', 'Recibió un equipo y creó la orden', "{$equipo} — {$cliente->nombreCompleto()}", "Falla declarada: {$falla}{$errorTexto}", $orden);
        $this->eventoError($e, $tarea, 'Tuvo que corregir los datos de la orden', $orden);
        $estimada = $orden->fresh()->fecha_estimada;
        if ($estimada !== null) {
            $dia = Carbon::parse($estimada, CuentaCorriente::ZONA);
            ProgramadorEventos::programar('entrega_estimada', 'entrega:'.$orden->id, $this->cal->franja($dia)['cierre'] ?? $dia->copy()->setTime(19, 0), $orden, ['numero' => $orden->numero]);
        }
        if ($cv !== null) {
            $cv->fill(['reparaciones' => $cv->reparaciones + 1])->save();
            ClientesVirtuales::experiencia($cv, DecisionesCliente::porEspera($cv, $this->esperaDe($tarea)) - ($tarea->con_error ? 2 : 0), 'reparacion',
                "Dejó su {$equipo} ({$orden->numero}); se lo prometen en {$dias} día(s)", $t, $this->corrida->id, $orden);
            // Se va del local: vuelve a retirar el equipo cuando esté listo.
            $cv->fill(['estado' => in_array($cv->estado, ['retirado', 'perdido'], true) ? $cv->estado : 'activo'])->save();
        }

        return ['resultado' => "Orden {$orden->numero} creada", 'datos' => ['orden' => $orden->numero, 'orden_id' => $orden->id, 'cliente_virtual' => $cv?->codigo]];
    }

    /** Días que tardaría hoy el taller: órdenes abiertas sobre la capacidad de los técnicos activos. */
    private static function plazoTaller(): float
    {
        $abiertas = OrdenReparacion::query()->whereNotIn('estado', ['entregado', 'listo_para_retirar', 'sin_reparacion', 'cancelado', 'abandonada'])->count();
        $tecnicos = SimulacionEmpleado::query()->where('estado_laboral', 'activo')->get()->filter(fn ($e) => $e->puede('reparacion'))->count();

        return 1 + $abiertas / max(1, 4 * $tecnicos);
    }

    /** Minutos que el cliente esperó en el local hasta que lo atendieron. */
    private function esperaDe(SimulacionEmpleadoTarea $tarea): int
    {
        $llegada = SimulacionClienteEspera::query()->whereKey($tarea->sujeto_id)->value('llegada');

        return $llegada ? self::minutosEntre(Carbon::parse($llegada, 'UTC'), CarbonImmutable::instance($tarea->inicio)->utc()) : 0;
    }

    private function terminarVenta(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, GeneradorDemo $azar, CarbonImmutable $t): array
    {
        $cv = ClientesVirtuales::deEspera($tarea->sujeto_id);
        if ($cv !== null) {
            return $this->ventaACliente($e, $tarea, $cv, $azar, $t);
        }
        $atendido = fn () => SimulacionClienteEspera::query()->whereKey($tarea->sujeto_id)->update(['estado' => 'atendido', 'atendido' => $t->format('Y-m-d H:i:s.v')]);
        $articulos = ArticuloInventario::query()->where('activo', true)->where('stock', '>', 0)->where('precio_venta', '>', 0)->orderBy('id')->limit(200)->get();
        // ¿Concreta? Depende de la habilidad de venta de quien atiende.
        if ($articulos->isEmpty() || ! $azar->probabilidad(55 + 8 * $e->habilidad('ventas'))) {
            $atendido();
            $this->evento($e, 'cliente.sin_compra', 'Atendió a un cliente que no compró', 'Consumidor final', $articulos->isEmpty() ? 'No había stock para vender' : 'Consultó y se fue sin comprar');

            return ['resultado' => 'El cliente no compró', 'datos' => ['concretada' => false]];
        }
        $actor = $this->actor($e);
        $lineas = [];
        foreach (range(1, $azar->entero(1, 2)) as $_) {
            $a = $azar->elegir($articulos->all());
            $lineas[$a->id] = ['tipo' => 'articulo', 'id' => $a->id, 'modelo' => $a];
        }
        if ($azar->probabilidad(20) && ($equipos = EquipoVenta::query()->where('stock', '>', 0)->where('precio_venta', '>', 0)->orderBy('id')->limit(100)->get())->isNotEmpty()) {
            $eq = $azar->elegir($equipos->all());
            $lineas['e'.$eq->id] = ['tipo' => 'equipo', 'id' => $eq->id, 'modelo' => $eq];
        }
        $cliente = $azar->probabilidad(70) && ($ids = Cliente::query()->orderBy('id')->limit(500)->pluck('id')->all()) !== [] ? Cliente::find($azar->elegir($ids)) : null;
        $total = collect($lineas)->reduce(fn ($s, $l) => Dinero::sumar($s, Dinero::normalizar($l['modelo']->getRawOriginal('precio_venta'))), '0.00');
        $medio = $azar->elegir(['efectivo', 'transferencia', 'tarjeta']);
        $aCuenta = $cliente !== null && $azar->probabilidad(20);
        $pago = $aCuenta ? Dinero::normalizar(bcdiv($total, '2', 0)) : $total;
        $venta = RegistroVentas::confirmar([
            'cliente_id' => $cliente?->id,
            'lineas' => collect($lineas)->map(fn ($l) => ['tipo' => $l['tipo'], 'id' => $l['id'], 'cantidad' => 1])->values()->all(),
            'pagos' => Dinero::esPositivo($pago) ? [['medio' => $medio, 'importe' => $pago]] : [],
            'observaciones' => 'Venta simulada (empleado virtual).',
        ], $actor);
        $total = Dinero::normalizar($venta->fresh()->getRawOriginal('total'));
        $atendido();
        $this->evento($e, 'venta.confirmada', 'Confirmó la venta', collect($lineas)->map(fn ($l) => Stock::nombre($l['modelo']))->implode(' + '), 'Total: '.Dinero::formatear($total), $venta);
        $this->evento($e, 'venta.pago', 'Registró el pago ('.(Venta::MEDIOS_PAGO[$medio] ?? $medio).')', $cliente?->nombreCompleto() ?? 'Consumidor final',
            $aCuenta ? 'Pagó '.Dinero::formatear($pago).'; el resto queda en su cuenta corriente' : 'Venta pagada: '.Dinero::formatear($pago), $venta);
        $comision = Nomina::registrarComision($e, 'venta', $venta, $total, $t, $tarea->id, $this->corrida->id);

        return ['resultado' => "Venta {$venta->numero}: ".Dinero::formatear($total).($comision ? ' · comisión '.Dinero::formatear($comision) : ''), 'importe' => $total,
            'datos' => ['concretada' => true, 'venta' => $venta->numero, 'venta_id' => $venta->id]];
    }

    /**
     * Venta a un cliente virtual: decide si compra (habilidad de quien atiende, su espera,
     * satisfacción, condiciones del negocio), qué se lleva dentro de su presupuesto, cómo
     * paga y si deja saldo. La venta es real en la demo; su ingreso sale de ella.
     */
    private function ventaACliente(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, SimulacionClienteVirtual $cv, GeneradorDemo $azar, CarbonImmutable $t): array
    {
        $f = Escenarios::factores($t, $this->corrida->id);
        $espera = $this->esperaDe($tarea);
        $atendido = fn () => SimulacionClienteEspera::query()->whereKey($tarea->sujeto_id)->update(['estado' => 'atendido', 'atendido' => $t->format('Y-m-d H:i:s.v')]);
        $sinCompra = function (string $motivo) use ($e, $tarea, $cv, $t, $espera, $atendido) {
            $atendido();
            ClientesVirtuales::experiencia($cv, DecisionesCliente::porEspera($cv, $espera) - ($tarea->con_error ? 2 : 0), 'sin_compra', $motivo, $t, $this->corrida->id);
            ClientesVirtuales::terminarVisita($cv, $t, $this->corrida);
            $this->evento($e, 'cliente.sin_compra', 'Atendió a un cliente que no compró', $cv->nombreCompleto(), $motivo);

            return ['resultado' => 'El cliente no compró: '.$motivo, 'datos' => ['concretada' => false, 'cliente_virtual' => $cv->codigo]];
        };
        $opciones = ArticuloInventario::query()->where('activo', true)->where('stock', '>', 0)->where('precio_venta', '>', 0)->orderBy('id')->limit(200)->get()
            ->map(fn ($a) => ['tipo' => 'articulo', 'id' => $a->id, 'precio' => (float) $a->getRawOriginal('precio_venta'), 'nombre' => Stock::nombre($a)])->all();
        $opciones = array_merge($opciones, EquipoVenta::query()->where('stock', '>', 0)->where('precio_venta', '>', 0)->orderBy('id')->limit(100)->get()
            ->map(fn ($q) => ['tipo' => 'equipo', 'id' => $q->id, 'precio' => (float) $q->getRawOriginal('precio_venta'), 'nombre' => Stock::nombre($q)])->all());
        if ($opciones === []) {
            return $sinCompra('No había stock de lo que buscaba');
        }
        $p = DecisionesCliente::probabilidadCompra($cv, $f, $e->habilidad('ventas'), $espera);
        if (! $azar->probabilidad($p)) {
            return $sinCompra($espera > DecisionesCliente::paciencia($cv) / 2 ? "Llegó molesto por la espera ({$espera} min) y no compró" : 'Consultó y se fue sin comprar');
        }
        $elegidos = DecisionesCliente::elegirProductos($cv, $opciones, $f, $azar);
        if ($elegidos === []) {
            return $sinCompra('Nada de lo que le interesaba entraba en su presupuesto');
        }
        $cliente = ClientesVirtuales::clienteDemo($cv);
        $subtotal = array_reduce($elegidos, fn ($s, $o) => Dinero::sumar($s, Dinero::normalizar(number_format($o['precio'], 2, '.', ''))), '0.00');
        $descuento = $f['descuento_pct'] > 0 ? Dinero::normalizar(number_format((float) $subtotal * $f['descuento_pct'] / 100, 2, '.', '')) : '0.00';
        $total = Dinero::restar($subtotal, $descuento);
        [$medio, $cambio] = DecisionesCliente::medioPago($cv, $f, $azar);
        $pagaTodo = DecisionesCliente::pagaTodo($cv, (float) $total, $f, $azar);
        $pago = $pagaTodo ? $total : Dinero::normalizar(bcdiv($total, '2', 0));
        $venta = RegistroVentas::confirmar([
            'cliente_id' => $cliente->id,
            'lineas' => array_map(fn ($o) => ['tipo' => $o['tipo'], 'id' => $o['id'], 'cantidad' => 1], $elegidos),
            'descuento' => $descuento, 'descuento_motivo' => Dinero::esPositivo($descuento) ? 'Promoción de la simulación ('.round($f['descuento_pct']).' %)' : null,
            'pagos' => Dinero::esPositivo($pago) ? [['medio' => $medio, 'importe' => $pago]] : [],
            'observaciones' => 'Venta simulada (empleado virtual, cliente virtual '.$cv->codigo.').',
        ], $this->actor($e));
        $total = Dinero::normalizar($venta->fresh()->getRawOriginal('total'));
        $atendido();
        $nombres = implode(' + ', array_column($elegidos, 'nombre'));
        $this->evento($e, 'venta.confirmada', 'Confirmó la venta', $nombres, 'Total: '.Dinero::formatear($total).(Dinero::esPositivo($descuento) ? ' (promoción: −'.Dinero::formatear($descuento).')' : ''), $venta);
        $this->evento($e, 'venta.pago', 'Registró el pago ('.(Venta::MEDIOS_PAGO[$medio] ?? $medio).')'.($cambio ? ' — no podía pagar como prefería' : ''), $cliente->nombreCompleto(),
            $pagaTodo ? 'Venta pagada: '.Dinero::formatear($pago) : 'Pagó '.Dinero::formatear($pago).'; el resto queda en su cuenta corriente', $venta);
        $cv->fill(['compras' => $cv->compras + 1, 'gasto_total' => Dinero::sumar(Dinero::normalizar((string) $cv->gasto_total), $total)])->save();
        ClientesVirtuales::experiencia($cv, DecisionesCliente::porEspera($cv, $espera) + 3 - ($cambio ? 2 : 0) - ($tarea->con_error ? 2 : 0), 'compra', $nombres, $t, $this->corrida->id,
            $venta, $total);
        ClientesVirtuales::historial($cv, $pagaTodo ? 'pago' : 'pago_pendiente', ($pagaTodo ? 'Pagó ' : 'Pagó una parte: ').Dinero::formatear($pago), $t, 0, $this->corrida->id, $venta, $pago);
        ClientesVirtuales::terminarVisita($cv, $t, $this->corrida, $venta);
        $comision = Nomina::registrarComision($e, 'venta', $venta, $total, $t, $tarea->id, $this->corrida->id);

        return ['resultado' => "Venta {$venta->numero}: ".Dinero::formatear($total).($comision ? ' · comisión '.Dinero::formatear($comision) : ''), 'importe' => $total,
            'datos' => ['concretada' => true, 'venta' => $venta->numero, 'venta_id' => $venta->id, 'cliente_virtual' => $cv->codigo]];
    }

    /**
     * Respuesta de un cliente virtual a la cotización: acepta, rechaza o, si el precio
     * lo supera y es sensible al precio, recibe una alternativa más económica (una vez).
     */
    private function aprobacionCliente(SimulacionEmpleado $e, OrdenReparacion $orden, OrdenCotizacion $pendiente, SimulacionClienteVirtual $cv, GeneradorDemo $azar, CarbonImmutable $t,
        User $actor): array
    {
        $f = Escenarios::factores($t, $this->corrida->id);
        $total = Dinero::normalizar($pendiente->getRawOriginal('total'));
        $fecha = Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i');
        $yaTuvo = $orden->cotizaciones()->count() >= 2;
        $d = DecisionesCliente::decidirCotizacion($cv, (float) $total, $f, $e->habilidad('atencion'), $yaTuvo, $azar);
        if ($d['acepta']) {
            Cotizaciones::decidir($pendiente->fresh(), ['decision' => 'aprobada', 'fecha' => $fecha, 'medio' => 'whatsapp'], $actor);
            FlujoOrden::cambiar($orden->fresh(), 'pendiente_reparacion', 'Cotización aprobada', $actor);
            $cv->fill(['cotizaciones_aceptadas' => $cv->cotizaciones_aceptadas + 1])->save();
            ClientesVirtuales::experiencia($cv, $d['ratio'] > 1 ? -2 : 1, 'cotizacion_aceptada', "{$orden->numero}: ".Dinero::formatear($total).' — '.$d['motivo'], $t, $this->corrida->id,
                $orden, $total, ['probabilidad' => $d['probabilidad'], 'ratio' => $d['ratio']]);
            $this->evento($e, 'cotizacion.aprobada', 'El cliente aprobó la cotización (WhatsApp)', $this->equipo($orden), 'Cargo en cuenta corriente: '.Dinero::formatear($total).' · '.$d['motivo'], $orden);

            return ['resultado' => 'El cliente aprobó la cotización', 'importe' => $total, 'datos' => ['aprobada' => true, 'probabilidad' => $d['probabilidad']]];
        }
        Cotizaciones::decidir($pendiente->fresh(), ['decision' => 'rechazada', 'fecha' => $fecha, 'medio' => 'telefono'], $actor);
        $cv->fill(['cotizaciones_rechazadas' => $cv->cotizaciones_rechazadas + 1])->save();
        ClientesVirtuales::experiencia($cv, -2, 'cotizacion_rechazada', "{$orden->numero}: ".Dinero::formatear($total).' — '.$d['motivo'], $t, $this->corrida->id, $orden, $total,
            ['probabilidad' => $d['probabilidad'], 'ratio' => $d['ratio']]);
        if ($d['alternativa']) {
            // Ofrece una opción más económica (menos margen): el cliente vuelve a decidir más tarde.
            $pct = (int) min(30, max(10, round(($d['ratio'] - 0.8) * 40)));
            $nueva = $this->cotizar($orden->fresh(), self::plantilla($orden), $actor, $pct);
            if ($orden->fresh()->estado !== 'esperando_aprobacion') {
                FlujoOrden::cambiar($orden->fresh(), 'esperando_aprobacion', 'Cotización alternativa enviada', $actor);
            }
            $nuevoTotal = Dinero::normalizar($nueva->getRawOriginal('total'));
            ClientesVirtuales::historial($cv, 'alternativa', "{$orden->numero}: le ofrecieron ".Dinero::formatear($nuevoTotal)." ({$pct} % menos)", $t, 0, $this->corrida->id, $orden, $nuevoTotal);
            $this->evento($e, 'cotizacion.alternativa', 'El cliente rechazó la cotización: le ofreció una alternativa más económica', $this->equipo($orden),
                Dinero::formatear($total).' → '.Dinero::formatear($nuevoTotal).' · '.$d['motivo'], $orden);

            return ['resultado' => 'Rechazó; se le ofreció una alternativa de '.Dinero::formatear($nuevoTotal), 'datos' => ['aprobada' => false, 'alternativa' => true]];
        }
        FlujoOrden::cambiar($orden->fresh(), 'sin_reparacion', 'El cliente no aceptó el presupuesto', $actor);
        $this->evento($e, 'cotizacion.rechazada', 'El cliente rechazó la cotización', $this->equipo($orden), 'La orden queda sin reparación · '.$d['motivo'], $orden);

        return ['resultado' => 'El cliente rechazó la cotización: '.$d['motivo'], 'datos' => ['aprobada' => false, 'probabilidad' => $d['probabilidad']]];
    }

    /**
     * Retiro del equipo por un cliente virtual: su satisfacción depende de la demora contra la
     * fecha prometida, los errores del personal, el precio y la atención. Paga según su
     * comportamiento; un defecto que pasó el control vuelve como pedido de garantía.
     *
     * @return array{medio: string, pago: ?string, despues: callable}
     */
    private function retiroCliente(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, OrdenReparacion $orden, SimulacionClienteVirtual $cv, GeneradorDemo $azar, CarbonImmutable $t,
        bool $reparada, array $totales): array
    {
        $f = Escenarios::factores($t, $this->corrida->id);
        [$medio] = DecisionesCliente::medioPago($cv, $f, $azar);
        $pendiente = $totales['pendiente'];
        $pagaTodo = ! Dinero::esPositivo($pendiente) || DecisionesCliente::pagaTodo($cv, (float) $pendiente, $f, $azar);
        $pago = Dinero::esPositivo($pendiente) ? ($pagaTodo ? $pendiente : Dinero::normalizar(bcdiv($pendiente, '2', 0))) : null;
        $despues = function () use ($e, $tarea, $orden, $cv, $azar, $t, $reparada, $totales, $pago, $pagaTodo) {
            $estimada = $orden->fecha_estimada ? CarbonImmutable::parse($orden->getRawOriginal('fecha_estimada'), CuentaCorriente::ZONA)->endOfDay() : null;
            $demora = $estimada !== null ? max(0, ($t->getTimestamp() - $estimada->getTimestamp()) / 86400) : 0;
            $errores = SimulacionEmpleadoTarea::query()->where('sujeto_type', 'orden')->where('sujeto_id', $orden->id)->where('con_error', true)->count() + ($tarea->con_error ? 1 : 0);
            $control = SimulacionEmpleadoTarea::query()->where('sujeto_type', 'orden')->where('sujeto_id', $orden->id)->where('tipo', 'control_calidad')
                ->where('estado', 'completada')->orderByDesc('fin')->orderByDesc('id')->first();
            $defecto = $reparada && ($control?->datos['defecto_no_detectado'] ?? false) === true;
            $cargado = (float) $totales['cargado'];
            $delta = DecisionesCliente::porEntrega($cv, ['demora_dias' => round($demora, 2), 'errores' => $errores, 'defecto' => $defecto,
                'ratio_precio' => $cargado > 0 ? $cargado / DecisionesCliente::presupuesto($cv, Escenarios::factores($t, $this->corrida->id)) : null,
                'atencion' => $e->habilidad('atencion'), 'reparada' => $reparada]);
            $cv->fill(['visitas' => $cv->visitas + 1, 'ultima_visita' => $t, 'gasto_total' => Dinero::sumar(Dinero::normalizar((string) $cv->gasto_total), Dinero::normalizar((string) ($pago ?? '0')))])->save();
            ClientesVirtuales::experiencia($cv, $delta, 'retiro', "{$orden->numero}: ".($reparada ? 'reparado' : 'sin reparar').($demora >= 1 ? ', con '.floor($demora).' día(s) de demora' : ', a tiempo')
                .($errores ? ", {$errores} error(es) del personal" : ''), $t, $this->corrida->id, $orden, null, ['demora_dias' => round($demora, 2), 'errores' => $errores]);
            if ($pago !== null) {
                ClientesVirtuales::historial($cv, $pagaTodo ? 'pago' : 'pago_pendiente', ($pagaTodo ? 'Pagó ' : 'Pagó una parte: ').Dinero::formatear($pago), $t, 0, $this->corrida->id, $orden, $pago);
            }
            // El defecto que pasó el control aparece días después: vuelve a pedir la garantía.
            if ($defecto) {
                ClientesVirtuales::programarReclamo($cv, 'garantia', "Falla otra vez lo reparado en {$orden->numero}", $t->addDays($azar->entero(1, 10)), $this->corrida, $orden);
            } elseif ($errores > 0 && $azar->probabilidad((int) min(60, 8 * $errores * $cv->exigencia))) {
                // Errores del personal: un cliente exigente reclama.
                ClientesVirtuales::programarReclamo($cv, 'reclamo', "Errores en la atención de {$orden->numero}", $t->addHours($azar->entero(2, 72)), $this->corrida, $orden);
            }
            ClientesVirtuales::terminarVisita($cv, $t, $this->corrida, $orden);
        };

        return ['medio' => $medio, 'pago' => $pago, 'despues' => $despues];
    }

    /**
     * Atención de un reclamo, una queja o un pedido de garantía. La garantía vigente abre una
     * orden de reingreso real (sin cargo); fuera de garantía, se rechaza. Quejas y reclamos
     * se resuelven según la atención de quien los toma.
     */
    private function terminarReclamo(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, GeneradorDemo $azar, CarbonImmutable $t): array
    {
        $cv = ClientesVirtuales::deEspera($tarea->sujeto_id);
        SimulacionClienteEspera::query()->whereKey($tarea->sujeto_id)->update(['estado' => 'atendido', 'atendido' => $t->format('Y-m-d H:i:s.v')]);
        $r = $cv ? SimulacionReclamo::query()->where('cliente_virtual_id', $cv->id)->whereIn('estado', ['abierto', 'atendiendo'])->orderBy('creado')->orderBy('id')->first() : null;
        if ($cv === null || $r === null) {
            return ['resultado' => 'No había ningún reclamo abierto'];
        }
        $actor = $this->actor($e);
        $orden = $r->orden_id ? OrdenReparacion::query()->with('dispositivo.marca')->find($r->orden_id) : null;
        if ($r->tipo === 'garantia') {
            $vigente = $orden !== null && $orden->estado === 'entregado' && SimulacionProgramado::query()->where('tipo', 'garantia_vence')->where('clave', 'garantia:'.$orden->id)
                ->where('estado', 'pendiente')->where('fecha', '>', $t->format('Y-m-d H:i:s.v'))->exists();
            if ($vigente) {
                $nueva = RegistroOrden::crear([
                    'cliente_id' => $orden->cliente_id, 'dispositivo_id' => $orden->dispositivo_id, 'tipo_dispositivo' => $orden->tipo_dispositivo ?? 'celular',
                    'color' => $orden->color, 'estado_encendido' => 'enciende', 'desbloqueo' => 'no_informado',
                    'fecha_ingreso' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s'), 'falla_declarada' => "Garantía de {$orden->numero}: {$r->motivo}",
                    'fecha_estimada' => $this->cal->sumarDiasLaborales(Carbon::now(CuentaCorriente::ZONA), 2)->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d'),
                    'medio_comunicacion' => 'whatsapp', 'checklist' => [['item' => 'enciende', 'resultado' => 'funciona']], 'accesorios' => [],
                    'observaciones_recepcion' => "Reingreso por garantía de {$orden->numero} (simulación).",
                    'autorizacion_previa_importe' => '0.00', 'autorizacion_previa_detalle' => "Garantía de {$orden->numero}: sin cargo",
                    'tipos_trabajo' => $orden->tiposTrabajo()->pluck('tipos_trabajo.id')->all(),
                ], $actor);
                $r->fill(['estado' => 'resuelto', 'resuelto' => $t, 'empleado_id' => $e->id, 'orden_garantia_id' => $nueva->id,
                    'resultado' => "Garantía aceptada: reingresa como {$nueva->numero}"])->save();
                ClientesVirtuales::experiencia($cv, 4, 'reclamo_resuelto', "Garantía de {$orden->numero}: reingresa como {$nueva->numero} sin cargo", $t, $this->corrida->id, $nueva);
                $this->evento($e, 'garantia.reingreso', 'Aceptó la garantía: el equipo reingresa al taller sin cargo', $this->equipo($orden), "{$orden->numero} → {$nueva->numero}", $nueva, 'recepcion');
                ClientesVirtuales::terminarVisita($cv, $t, $this->corrida, $nueva);

                return ['resultado' => "Garantía aceptada: orden {$nueva->numero}", 'datos' => ['reclamo_id' => $r->id, 'orden_garantia' => $nueva->numero]];
            }
            $r->fill(['estado' => 'rechazado', 'resuelto' => $t, 'empleado_id' => $e->id, 'resultado' => 'Fuera de garantía (o la orden no fue entregada)'])->save();
            ClientesVirtuales::experiencia($cv, -8, 'reclamo_rechazado', 'Le rechazaron la garantía: fuera de plazo', $t, $this->corrida->id, $r);
            $this->evento($e, 'garantia.rechazada', 'Rechazó el pedido de garantía (fuera de plazo)', $cv->nombreCompleto(), $orden?->numero, $orden, 'correccion');
            ClientesVirtuales::terminarVisita($cv, $t, $this->corrida);

            return ['resultado' => 'Garantía rechazada: fuera de plazo', 'datos' => ['reclamo_id' => $r->id]];
        }
        $resuelve = $azar->probabilidad(45 + 10 * $e->habilidad('atencion') - ($tarea->con_error ? 20 : 0));
        $r->fill(['estado' => $resuelve ? 'resuelto' : 'rechazado', 'resuelto' => $t, 'empleado_id' => $e->id,
            'resultado' => $resuelve ? 'Se atendió y el cliente quedó conforme' : 'Se atendió, pero el cliente no quedó conforme'])->save();
        ClientesVirtuales::experiencia($cv, $resuelve ? 6 : -6, $resuelve ? 'reclamo_resuelto' : 'reclamo_rechazado', ucfirst($r->tipo).': '.$r->resultado, $t, $this->corrida->id, $r);
        $this->evento($e, 'cliente.reclamo_atendido', $resuelve ? 'Atendió un '.$r->tipo.' y lo resolvió' : 'Atendió un '.$r->tipo.' sin conformar al cliente', $cv->nombreCompleto(), $r->motivo, null, 'venta');
        ClientesVirtuales::terminarVisita($cv, $t, $this->corrida);

        return ['resultado' => ucfirst($r->tipo).($resuelve ? ' resuelto' : ' sin resolver'), 'datos' => ['reclamo_id' => $r->id, 'resuelto' => $resuelve]];
    }

    private function terminarControl(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, GeneradorDemo $azar): array
    {
        $orden = OrdenReparacion::query()->with('dispositivo.marca')->findOrFail($tarea->sujeto_id);
        $actor = $this->operador($e, $orden);
        $reparacion = SimulacionEmpleadoTarea::query()->where('sujeto_type', 'orden')->where('sujeto_id', $orden->id)->where('tipo', 'reparacion')
            ->where('estado', 'completada')->orderByDesc('fin')->orderByDesc('id')->first();
        $defecto = $reparacion !== null && ($reparacion->datos['defecto'] ?? false) === true && $reparacion->error_detectado === null;
        // Detectar el defecto depende de su habilidad de control; si él mismo se equivoca, la mitad.
        $detecta = $defecto && $azar->probabilidad(intdiv((50 + 10 * $e->habilidad('calidad')) * ($tarea->con_error ? 1 : 2), 2));
        if ($detecta && Correcciones::migrada()) {
            $items = collect(ControlCalidad::items())->map(fn () => ['resultado' => 'verificado'])->all();
            $items['trabajo'] = ['resultado' => 'no_verificado', 'observacion' => 'Falla en lo reparado'];
            ControlCalidad::registrar($orden->fresh(), $items, 'Se detectó una falla en la reparación: vuelve al técnico.', $actor);
            FlujoOrden::cambiar($orden->fresh(), 'en_reparacion', 'Control de calidad rechazado', $actor);
            $reparacion->fill(['error_detectado' => true])->save();
            $quien = SimulacionEmpleado::query()->find($reparacion->empleado_id);
            $this->evento($e, 'orden.control_rechazado', 'Control de calidad: detectó una falla y la orden vuelve a reparación', $this->equipo($orden),
                'Error de '.($quien?->nombreCompleto() ?? 'la reparación').' detectado', $orden, 'correccion');

            return ['resultado' => 'Control rechazado: vuelve a reparación', 'datos' => ['detecto' => true]];
        }
        FlujoAutomatico::controlAprobado($orden, $actor);
        FlujoOrden::cambiar($orden->fresh(), 'listo_para_retirar', 'Control de calidad aprobado', $actor);
        if ($defecto) {
            $reparacion->fill(['error_detectado' => false])->save(); // el defecto pasó el control (queda como indicador de calidad)
        }
        $this->evento($e, 'orden.control_calidad', 'Hizo el control de calidad: equipo listo para retirar', $this->equipo($orden), 'Checklist aprobado', $orden);

        return ['resultado' => 'Control aprobado: listo para retirar', 'datos' => ['detecto' => false, 'defecto_no_detectado' => $defecto]];
    }

    private function terminarEntrega(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, GeneradorDemo $azar, CarbonImmutable $t): array
    {
        $orden = OrdenReparacion::query()->with('dispositivo.marca', 'cliente')->findOrFail($tarea->sujeto_id);
        $reparada = $orden->estado === 'listo_para_retirar';
        $totales = CuentaCorriente::totalesDeOrigen($orden);
        $cv = ClientesVirtuales::deOrden($orden);
        $retiro = $cv !== null ? $this->retiroCliente($e, $tarea, $orden, $cv, $azar, $t, $reparada, $totales) : null;
        $pendiente = $retiro !== null ? ($retiro['pago'] ?? '0.00') : $totales['pendiente'];
        TallerOrden::entregar($orden->fresh(), [
            'retirado_por' => $orden->cliente?->nombreCompleto() ?? 'Cliente',
            'estado_final' => $reparada ? 'Funciona correctamente.' : 'Se devuelve sin reparar.',
            'pago_importe' => Dinero::esPositivo($pendiente) ? $pendiente : null,
            'pago_medio' => $retiro['medio'] ?? $azar->elegir(['efectivo', 'transferencia', 'tarjeta']),
            'garantia_dias' => $reparada ? 30 : null,
            'conformidad' => true,
        ], $this->actor($e));
        $this->evento($e, 'orden.entregada', 'Entregó el equipo al cliente', $this->equipo($orden),
            Dinero::esPositivo($pendiente) ? 'Cobró '.Dinero::formatear($pendiente) : 'Sin saldo pendiente', $orden);
        $comision = null;
        if ($reparada) {
            ProgramadorEventos::programar('garantia_vence', 'garantia:'.$orden->id, Carbon::now()->addDays(30), $orden, ['numero' => $orden->numero, 'dias' => 30]);
            // Comisión del técnico responsable: sobre lo cargado por la reparación entregada.
            $responsable = SimulacionAsignacion::query()->where('orden_id', $orden->id)->value('empleado_id');
            $tecnico = $responsable ? SimulacionEmpleado::query()->find($responsable) : null;
            if ($tecnico !== null) {
                $comision = Nomina::registrarComision($tecnico, 'reparacion', $orden, $totales['cargado'], $t, $tarea->id, $this->corrida->id);
            }
        }
        if ($retiro !== null) {
            ($retiro['despues'])();
        }

        return ['resultado' => 'Equipo entregado'.(Dinero::esPositivo($pendiente) ? ' · cobró '.Dinero::formatear($pendiente) : '')
            .($comision ? ' · comisión técnica '.Dinero::formatear($comision) : ''), 'importe' => $pendiente, 'datos' => ['reparada' => $reparada]];
    }

    private function cotizar(OrdenReparacion $orden, string $plantilla, User $tecnico, int $rebajaPct = 0): OrdenCotizacion
    {
        $datos = GeneradorDemo::TRABAJOS[$plantilla];
        $modulo = $datos['repuesto'] ? GeneradorDemo::moduloPara($orden->dispositivo_id) : null;
        // Escenarios (etapa R7): inflación y proveedores cambian los precios cotizados; las promociones, el descuento.
        $f = Escenarios::factores(CarbonImmutable::instance(RelojNegocio::ahora()), $this->corrida->id);
        $ajustar = fn (string $importe, float $factor) => $factor === 1.0 ? Dinero::normalizar($importe) : Dinero::normalizar(number_format(round((float) $importe * $factor, -2), 2, '.', ''));
        $lineas = [['tipo' => 'mano_obra', 'descripcion' => 'Mano de obra', 'cantidad' => '1.00', 'precio_unitario' => $ajustar((string) $datos['mano_obra'], $f['precio'])]];
        $precioRepuesto = $modulo?->getRawOriginal('precio_venta') !== null ? Dinero::normalizar($modulo->getRawOriginal('precio_venta')) : $datos['precio_repuesto'];
        if (Dinero::esPositivo($precioRepuesto)) {
            $lineas[] = ['tipo' => 'repuesto', 'descripcion' => $modulo ? Stock::nombre($modulo) : 'Repuesto', 'cantidad' => '1.00',
                'precio_unitario' => $ajustar((string) $precioRepuesto, $f['precio_repuesto'])];
        }
        $subtotal = array_reduce($lineas, fn ($s, $l) => Dinero::sumar($s, $l['precio_unitario']), '0.00');
        $pct = min(60, $f['descuento_pct'] + $rebajaPct);
        $descuento = $pct > 0 ? Dinero::normalizar(number_format(round((float) $subtotal * $pct / 100, 2), 2, '.', '')) : '0.00';
        $vence = Carbon::now(CuentaCorriente::ZONA)->addDays(5);
        $c = Cotizaciones::guardarBorrador($orden->fresh(), null, ['lineas' => $lineas, 'descuento' => $descuento, 'sena' => '0.00',
            'fecha' => Carbon::now(CuentaCorriente::ZONA)->format('Y-m-d'), 'vencimiento' => $vence->format('Y-m-d')], $tecnico);
        Cotizaciones::marcar($c, 'pendiente');
        ProgramadorEventos::programar('cotizacion_vence', 'cotizacion:'.$c->id, $vence->copy()->endOfDay(), $c, ['orden' => $orden->numero]);

        return $c->fresh();
    }

    // ================================================================ Ayudas

    private function rechazo(SimulacionEmpleado $e, string $tipo, string $clave, ?string $referencia, ValidationException $ex, CarbonImmutable $t, ?string $sujetoType, ?int $sujetoId,
        bool $registrarTarea = true): array
    {
        $motivo = Str::limit(collect($ex->errors())->flatten()->first() ?? 'Operación no válida.', 190);
        if ($registrarTarea) {
            // Constancia del intento: el empleado no vuelve a intentar lo mismo durante una hora.
            SimulacionEmpleadoTarea::query()->create([
                'corrida_id' => $this->corrida->id, 'empleado_id' => $e->id, 'tipo' => $tipo, 'clave' => $clave, 'estado' => 'fallida', 'inicio' => $t, 'fin' => $t,
                'sujeto_type' => $sujetoType, 'sujeto_id' => $sujetoId, 'minutos_reales' => 0, 'ciclo_id' => $this->cicloId,
                'resultado' => Str::limit('Rechazada: '.$motivo, 250), 'datos' => ['referencia' => $referencia],
            ]);
        }
        $sinPermiso = isset($ex->errors()['permiso']);
        $this->eventos->registrar($e->etiqueta(), $e->rol, 'correccion', ($sinPermiso ? 'El sistema no lo autorizó' : 'El sistema rechazó una operación')
            .' ('.(CatalogoPersonal::TAREAS[$tipo]['texto'] ?? $tipo).')', $referencia, null, $motivo, null, 'rechazo', $motivo, null,
            $sinPermiso ? 'operacion.sin_permiso' : 'operacion.rechazada');

        return ['operacion' => 'empleado.'.$tipo, 'resultado' => 'rechazado', 'motivo' => $motivo];
    }

    private function liberarCliente(SimulacionEmpleadoTarea $tarea): void
    {
        if ($tarea->sujeto_type === 'cliente_espera') {
            SimulacionClienteEspera::query()->whereKey($tarea->sujeto_id)->where('estado', 'atendiendo')->update(['estado' => 'abandono']);
        }
    }

    private function evento(SimulacionEmpleado $e, string $codigo, string $accion, ?string $entidad, ?string $resultado, ?Model $sujeto = null, ?string $categoria = null): void
    {
        $categoria ??= match (true) {
            str_starts_with($codigo, 'venta') || str_starts_with($codigo, 'cliente') => 'venta',
            str_starts_with($codigo, 'stock.ingreso') => 'mercaderia',
            str_starts_with($codigo, 'stock') => 'correccion',
            $codigo === 'orden.recibida' => 'recepcion',
            default => 'reparacion',
        };
        $referencia = $sujeto instanceof OrdenReparacion || $sujeto instanceof Venta ? $sujeto->numero : null;
        $this->eventos->registrar($e->etiqueta(), $e->rol, $categoria, $accion, $entidad, $referencia, $resultado, $sujeto, 'operacion', null, null, $codigo);
    }

    private function eventoError(SimulacionEmpleado $e, SimulacionEmpleadoTarea $tarea, string $accion, ?Model $sujeto): void
    {
        if ($tarea->con_error) {
            $this->evento($e, 'empleado.error', $accion, $tarea->datos['referencia'] ?? null, 'Error según su experiencia, carga y dificultad: tardó '.$tarea->minutos_estimados.' min', $sujeto, 'correccion');
        }
    }

    private function hacerResponsable(SimulacionEmpleado $e, OrdenReparacion $orden, CarbonImmutable $t): void
    {
        $actual = SimulacionAsignacion::query()->where('orden_id', $orden->id)->first();
        if ($actual === null) {
            SimulacionAsignacion::query()->create(['corrida_id' => $this->corrida->id, 'orden_id' => $orden->id, 'empleado_id' => $e->id, 'desde' => $t]);
        } elseif ($actual->empleado_id !== $e->id) {
            // El responsable anterior ya no está activo: la orden pasa a quien la retoma.
            $actual->fill(['empleado_id' => $e->id, 'desde' => $t, 'corrida_id' => $this->corrida->id])->save();
        }
    }

    /**
     * Usuario con el que el empleado opera la orden: el suyo (S6). Si la orden está a cargo de
     * otro técnico que ya no la lleva (desactivado, o un actor compartido de antes de S6), se le
     * reasigna con el servicio real de asignación (queda en el historial de la orden).
     */
    private function operador(SimulacionEmpleado $e, OrdenReparacion $orden, bool $continua = false): User
    {
        $u = $this->actor($e);
        // Solo quien continúa el trabajo (diagnóstico, reparación) toma la orden; el control cruzado o la respuesta del cliente no.
        if ($continua && $orden->tecnico_id !== null && $orden->tecnico_id !== $u->id && Tecnicos::esTecnico($u)) {
            Tecnicos::asignar($orden, $u->id, EconomiaSimulada::administracion(), 'Simulación: '.$e->nombreCompleto().' continúa la orden (el técnico anterior no está disponible)');
            $orden->refresh();
        }

        return $u;
    }

    private function actor(SimulacionEmpleado $e): User
    {
        return User::query()->find($e->actor_id) ?? throw new RuntimeException('Falta el usuario del empleado virtual: ejecutá php artisan demo:preparar.');
    }

    /** @return list<string> tareas que el rol de MobilPro del empleado permite */
    private static function tareasPermitidas(SimulacionEmpleado $e): array
    {
        $u = User::query()->find($e->actor_id);

        return $u === null ? [] : array_values(array_filter(array_keys(CatalogoPersonal::TAREAS), fn ($tarea) => UsuariosVirtuales::faltantes($u, $tarea) === []));
    }

    private function equipo(OrdenReparacion $orden): string
    {
        $orden->loadMissing('dispositivo.marca');

        return $orden->dispositivo ? $orden->dispositivo->nombreCompleto() : $orden->nombreEquipo();
    }

    public static function plantilla(OrdenReparacion $orden): string
    {
        $orden->loadMissing('tiposTrabajo');
        $nombres = $orden->tiposTrabajo->pluck('nombre')->all();
        // Plantilla de la demo → nombre vigente del tipo de trabajo (etapa 15), consultado una sola vez.
        self::$tipos ??= collect(array_keys(GeneradorDemo::TRABAJOS))->mapWithKeys(fn ($p) => [$p => GeneradorDemo::tipoTrabajo($p)?->nombre])->all();
        foreach (self::$tipos as $p => $nombre) {
            if (in_array($p, $nombres, true) || ($nombre !== null && in_array($nombre, $nombres, true))) {
                return $p;
            }
        }

        return 'Cambio de módulo / pantalla';
    }

    /**
     * Falta de repuestos (escenario): una parte de los módulos no se consigue ese día. Es
     * determinista por orden y día virtual (la misma corrida decide lo mismo).
     */
    private static function sinRepuesto(OrdenReparacion $o, CarbonImmutable $t): bool
    {
        $pct = Escenarios::factores($t, SimulacionReloj::actual()->corrida_id)['sin_repuesto_pct'];

        return $pct > 0 && (crc32($o->id.'|'.$t->setTimezone(Nomina::zona())->format('Y-m-d')) % 100) < $pct;
    }

    private static function necesitaModulo(OrdenReparacion $o): bool
    {
        return (bool) (GeneradorDemo::TRABAJOS[self::plantilla($o)]['repuesto'] ?? false);
    }

    private static function horasRespuesta(OrdenReparacion $o): int
    {
        // Un cliente virtual apurado responde antes; uno poco urgente se toma su tiempo.
        $cv = ClientesVirtuales::migrado() ? ClientesVirtuales::deOrden($o) : null;
        if ($cv !== null) {
            return max(1, (6 - $cv->urgencia) * 2 - 1 + ($o->id % 3));
        }

        return 1 + ($o->id * 5) % 8;
    }

    private static function horasRetiro(OrdenReparacion $o): int
    {
        return 1 + ($o->id * 7) % 30;
    }

    private static function minutosEntre(mixed $desde, CarbonImmutable $hasta): int
    {
        return max(0, (int) round(($hasta->getTimestamp() - CarbonImmutable::instance($desde)->getTimestamp()) / 60));
    }
}
