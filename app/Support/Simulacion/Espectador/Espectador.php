<?php

namespace App\Support\Simulacion\Espectador;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Personal\CatalogoPersonal;
use App\Support\Simulacion\Personal\Personal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Espectador de la simulación (etapa R10): muestra la empresa desde los empleados virtuales.
 *
 * Es SOLO LECTURA: arma su vista con lo que el motor ya registró (tareas, jornadas, esperas,
 * eventos, órdenes y ventas de la base demo) para la hora virtual actual o una anterior. No
 * escribe nada ni toca datos comerciales; las intervenciones siguen yendo por R8.
 */
final class Espectador
{
    /** Lo que se ve del empleado según su tarea: verbo, pantalla de MobilPro y sector. */
    public const TAREAS = [
        'venta' => ['verbo' => 'Vendiendo', 'pantalla' => 'Ventas › Nueva venta', 'sector' => 'mostrador'],
        'recepcion' => ['verbo' => 'Recibiendo un equipo', 'pantalla' => 'Órdenes › Recepción de equipo', 'sector' => 'mostrador'],
        'entrega' => ['verbo' => 'Entregando un equipo', 'pantalla' => 'Orden › Entrega', 'sector' => 'mostrador'],
        'aprobacion' => ['verbo' => 'Atendiendo a un cliente (respuesta a la cotización)', 'pantalla' => 'Orden › Cotización › Respuesta del cliente', 'sector' => 'mostrador'],
        'reclamo' => ['verbo' => 'Gestionando un reclamo', 'pantalla' => 'Atención › Reclamo del cliente', 'sector' => 'mostrador'],
        'diagnostico' => ['verbo' => 'Diagnosticando', 'pantalla' => 'Orden › Diagnóstico', 'sector' => 'taller'],
        'cotizacion' => ['verbo' => 'Cotizando', 'pantalla' => 'Orden › Cotización', 'sector' => 'taller'],
        'reparacion' => ['verbo' => 'Reparando', 'pantalla' => 'Orden › Reparación', 'sector' => 'taller'],
        'control_calidad' => ['verbo' => 'Controlando calidad', 'pantalla' => 'Orden › Control de calidad', 'sector' => 'taller'],
        'mercaderia' => ['verbo' => 'Reponiendo mercadería', 'pantalla' => 'Inventario › Ingreso de mercadería', 'sector' => 'administracion'],
        'ajuste' => ['verbo' => 'Contando stock', 'pantalla' => 'Inventario › Conteo de stock', 'sector' => 'administracion'],
        'supervision' => ['verbo' => 'Ayudando a un compañero', 'pantalla' => 'Supervisión › Pedido de ayuda', 'sector' => 'administracion'],
    ];

    public const ESTADOS = [
        'trabajando' => 'Trabajando', 'ayuda' => 'Solicitando ayuda', 'libre' => 'Esperando trabajo', 'ausente' => 'Ausente',
        'fuera' => 'Fuera de horario', 'licencia' => 'De licencia o inactivo',
    ];

    public const SECTORES = ['mostrador' => 'Mostrador (ventas y atención)', 'taller' => 'Taller', 'administracion' => 'Administración e inventario'];

    private ConnectionInterface $db;

    private CarbonImmutable $t;      // momento observado (UTC)

    private bool $enVivo;

    private ?SimulacionCorrida $corrida;

    private string $zona;

    public function __construct(?string $momento = null)
    {
        $this->db = DB::connection(ModoDemo::CONEXION);
        $reloj = SimulacionReloj::leer();
        $this->zona = $reloj->zona ?: 'America/Argentina/Buenos_Aires';
        $this->corrida = $reloj->corrida_id ? SimulacionCorrida::query()->find($reloj->corrida_id) : null;
        if ($reloj->instante === null || $this->corrida === null) {
            throw ValidationException::withMessages(['corrida' => 'No hay una corrida con reloj virtual: creá o reanudá una corrida para observarla.']);
        }
        $ahora = CarbonImmutable::instance($reloj->instante)->utc();
        $this->enVivo = $momento === null || $momento === '';
        if ($this->enVivo) {
            $this->t = $ahora;
        } else {
            $m = CarbonImmutable::createFromFormat('Y-m-d\TH:i', (string) $momento, $this->zona);
            if ($m === false) {
                throw ValidationException::withMessages(['momento' => 'Momento no válido (AAAA-MM-DDTHH:MM).']);
            }
            $m = $m->second(0)->utc();
            $inicio = CarbonImmutable::instance($this->corrida->inicio_virtual)->utc();
            $this->t = $m > $ahora ? $ahora : ($m < $inicio ? $inicio : $m);
            $this->enVivo = $m >= $ahora; // pedir un momento posterior al reloj es ver «en vivo»
        }
    }

    // ---------------------------------------------------------------- Vista general

    public function general(): array
    {
        $empleados = $this->empleados();
        $estados = $empleados->map(fn ($e) => $this->estadoDe($e))->values();
        $esperas = $this->esperasEn();

        return [
            'reloj' => $this->reloj(),
            'empleados' => $estados,
            'conteo' => collect(self::ESTADOS)->map(fn ($texto, $k) => ['clave' => $k, 'texto' => $texto, 'cantidad' => $estados->where('estado', $k)->count()])->values(),
            'sectores' => $this->sectores($estados, $esperas),
            'aviso' => 'Vista armada con los registros de la simulación (no es una grabación). El espectador no modifica datos: para intervenir usá «Intervenciones».',
        ];
    }

    // ---------------------------------------------------------------- Un empleado

    public function empleado(int $id): array
    {
        $e = $this->empleados(true)->get($id) ?? throw ValidationException::withMessages(['empleado' => 'El empleado virtual no existe.']);
        $estado = $this->estadoDe($e);
        $actual = $estado['tarea'] ? $this->db->table('simulacion_empleado_tareas')->where('id', $estado['tarea']['id'])->first() : null;
        $recientes = $this->db->table('simulacion_empleado_tareas')->where('empleado_id', $id)->where('corrida_id', $this->corrida->id)
            ->where('inicio', '<=', $this->utc($this->t))->orderByDesc('inicio')->orderByDesc('id')->limit(12)->get();
        $siguiente = $this->db->table('simulacion_empleado_tareas')->where('empleado_id', $id)->where('corrida_id', $this->corrida->id)
            ->where('inicio', '>', $this->utc($this->t))->orderBy('inicio')->orderBy('id')->first();

        return [
            'reloj' => $this->reloj(),
            'empleado' => $estado + [
                'capacidades' => collect($e->capacidades)->map(fn ($c) => CatalogoPersonal::CAPACIDADES[$c] ?? $c)->values(),
                'estado_laboral' => $e->estado_laboral,
                'horario_hoy' => $this->franjaHoy($e),
                'experiencia_meses' => (int) $e->experiencia_meses,
            ],
            'actual' => $actual ? $this->filaTarea($actual) : null,
            'escena_actual' => $actual ? (new Reconstruccion($this->db, $this->zona, $this->t))->escena($actual) : null,
            'recientes' => $recientes->map(fn ($x) => $this->filaTarea($x))->values(),
            'siguiente' => $siguiente && ! $this->enVivo ? $this->filaTarea($siguiente) : null,
            'aviso' => 'La pantalla que se muestra es una representación de la sección de MobilPro que usa la tarea, armada con los datos registrados.',
        ];
    }

    // ---------------------------------------------------------------- Historial

    public function historial(array $f): array
    {
        $q = $this->db->table('simulacion_empleado_tareas')
            ->where('corrida_id', (int) ($f['corrida_id'] ?? $this->corrida->id))
            ->when($f['empleado_id'] ?? null, fn ($q, $v) => $q->where('empleado_id', (int) $v))
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->when($f['desde'] ?? null, fn ($q, $v) => $q->where('inicio', '>=', $this->utc(CarbonImmutable::parse($v.' 00:00:00', $this->zona))))
            ->when($f['hasta'] ?? null, fn ($q, $v) => $q->where('inicio', '<', $this->utc(CarbonImmutable::parse($v.' 00:00:00', $this->zona)->addDay())));
        match ($f['resultado'] ?? null) {
            'completada' => $q->where('estado', 'completada'),
            'rechazada' => $q->where('estado', 'fallida'),
            'error' => $q->where('con_error', true),
            'ayuda' => $q->where('requiere_intervencion', true),
            'decision' => $q->whereIn('tipo', ['venta', 'aprobacion', 'recepcion', 'control_calidad', 'cotizacion']),
            'en_curso' => $q->whereIn('estado', ['en_curso', 'intervencion']),
            default => null,
        };
        $total = (clone $q)->count();
        $pagina = max(1, (int) ($f['pagina'] ?? 1));
        $filas = $q->orderByDesc('inicio')->orderByDesc('id')->forPage($pagina, 40)->get();

        return ['filas' => $filas->map(fn ($x) => $this->filaTarea($x))->values(), 'total' => $total, 'pagina' => $pagina, 'paginas' => (int) max(1, ceil($total / 40)),
            'minutos' => (int) (clone $q)->sum('minutos_reales')];
    }

    /** Reconstrucción paso a paso de una tarea, con la anterior y la siguiente del empleado. */
    public function reconstruccion(int $tareaId): array
    {
        $tarea = $this->db->table('simulacion_empleado_tareas')->where('id', $tareaId)->first() ?? throw ValidationException::withMessages(['tarea' => 'La actividad no existe.']);
        $despues = fn ($valor) => $valor !== null && CarbonImmutable::parse((string) $valor, 'UTC')->greaterThan($this->t);
        if ($despues($tarea->inicio)) {
            throw ValidationException::withMessages(['tarea' => 'En el momento elegido esa actividad todavía no había empezado.']);
        }
        // Vista en un momento anterior a su fin: se muestra como estaba entonces (sin adelantar el resultado).
        if ($despues($tarea->fin)) {
            $tarea = (object) array_merge((array) $tarea, ['fin' => null, 'estado' => 'en_curso', 'resultado' => null, 'importe' => null, 'minutos_reales' => null,
                'con_error' => false, 'intervencion_resuelta' => $despues($tarea->intervencion_resuelta) ? null : $tarea->intervencion_resuelta]);
        }
        $r = new Reconstruccion($this->db, $this->zona, $this->t);
        $vecina = fn (string $op, string $orden) => $this->db->table('simulacion_empleado_tareas')->where('empleado_id', $tarea->empleado_id)
            ->where('corrida_id', $tarea->corrida_id)->where('id', '!=', $tarea->id)
            ->where(fn ($q) => $q->where('inicio', $op, $tarea->inicio)->orWhere(fn ($q) => $q->where('inicio', $tarea->inicio)->where('id', $op, $tarea->id)))
            ->orderBy('inicio', $orden)->orderBy('id', $orden)->first();
        $anterior = $vecina('<', 'desc');
        $siguiente = $vecina('>', 'asc');
        if ($siguiente && $despues($siguiente->inicio)) {
            $siguiente = null; // todavía no ocurrió en el momento elegido
        }
        $e = $this->db->table('simulacion_empleados')->where('id', $tarea->empleado_id)->first();

        return [
            'reloj' => $this->reloj(),
            'empleado' => $e ? ['id' => $e->id, 'nombre' => $e->nombre.' '.$e->apellido, 'rol' => CatalogoPersonal::ROLES[$e->rol]['texto'] ?? $e->rol] : null,
            'tarea' => $this->filaTarea($tarea),
            'escena' => $r->escena($tarea),
            'pasos' => $r->pasos($tarea, $siguiente),
            'anterior' => $anterior ? $this->filaTarea($anterior) : null,
            'siguiente' => $siguiente ? $this->filaTarea($siguiente) : null,
            'aviso' => 'Simulación visual de la actividad: reconstruida a partir de los datos que registró el motor. No es una grabación de la pantalla.',
        ];
    }

    // ---------------------------------------------------------------- Internos

    private function empleados(bool $todos = false): Collection
    {
        if (! Personal::migrado()) {
            return collect();
        }
        $conJornada = $this->db->table('simulacion_jornadas')->where('corrida_id', $this->corrida->id)->distinct()->pluck('empleado_id');

        return $this->db->table('simulacion_empleados')
            ->where(fn ($q) => $q->where('estado_laboral', '!=', 'inactivo')->orWhereIn('id', $conJornada->all()))
            ->when(! $todos, fn ($q) => $q)->orderBy('rol')->orderBy('apellido')->get()
            ->map(function ($e) {
                foreach (['capacidades', 'especialidades', 'horario'] as $k) {
                    $e->{$k} = is_string($e->{$k}) ? (json_decode($e->{$k}, true) ?: []) : (array) $e->{$k};
                }

                return $e;
            })->keyBy('id');
    }

    /** Estado del empleado en el momento observado. */
    private function estadoDe(object $e): array
    {
        $ts = $this->utc($this->t);
        $tarea = $this->db->table('simulacion_empleado_tareas')->where('empleado_id', $e->id)->where('corrida_id', $this->corrida->id)
            ->where('inicio', '<=', $ts)->where(fn ($q) => $q->whereNull('fin')->orWhere('fin', '>', $ts))
            ->whereNotIn('estado', ['cancelada'])->orderByDesc('inicio')->first();
        $dia = $this->t->setTimezone($this->zona)->format('Y-m-d');
        $jornada = $this->db->table('simulacion_jornadas')->where('empleado_id', $e->id)->where('corrida_id', $this->corrida->id)
            ->where('fecha', '>=', $dia)->where('fecha', '<=', $dia.' 23:59:59')->first();
        $pausado = (bool) (SimulacionPersonal::leer()->pausado ?? false);
        $estado = match (true) {
            in_array($e->estado_laboral, ['licencia', 'vacaciones', 'suspendido', 'inactivo'], true) => 'licencia',
            $tarea !== null && ($tarea->estado === 'intervencion' || ((bool) $tarea->requiere_intervencion && $tarea->intervencion_resuelta === null)) => 'ayuda',
            $tarea !== null => 'trabajando',
            $jornada !== null && $jornada->asistencia === 'ausente' => 'ausente',
            $jornada !== null && $this->enJornada($jornada) => 'libre',
            default => 'fuera',
        };
        $hechas = $this->db->table('simulacion_empleado_tareas')->where('empleado_id', $e->id)->where('corrida_id', $this->corrida->id)
            ->where('estado', 'completada')->where('fin', '<=', $ts)->count();
        $minCorrida = (int) $this->db->table('simulacion_jornadas')->where('empleado_id', $e->id)->where('corrida_id', $this->corrida->id)
            ->where('estado', 'cerrada')->where('fecha', '<', $dia)->sum('minutos_trabajados') + $this->minutosHoy($jornada);
        $pendientes = $this->db->table('simulacion_asignaciones')->where('empleado_id', $e->id)->pluck('orden_id');
        $abiertas = $pendientes->isEmpty() ? 0 : $this->db->table('ordenes_reparacion')->whereIn('id', $pendientes->all())
            ->whereNotIn('estado', ['entregado', 'cancelado', 'sin_reparacion', 'listo_para_retirar', 'abandonada'])->count();
        $ultima = $this->db->table('simulacion_empleado_tareas')->where('empleado_id', $e->id)->where('corrida_id', $this->corrida->id)
            ->whereNotNull('fin')->where('fin', '<=', $ts)->orderByDesc('fin')->first();

        return [
            'id' => $e->id, 'nombre' => $e->nombre.' '.$e->apellido, 'rol' => $e->rol, 'rol_texto' => CatalogoPersonal::ROLES[$e->rol]['texto'] ?? $e->rol,
            'especialidades' => collect($e->especialidades)->map(fn ($k) => CatalogoPersonal::ESPECIALIDADES[$k]['texto'] ?? $k)->implode(', ') ?: 'Generalista',
            'estado' => $estado, 'estado_texto' => self::ESTADOS[$estado],
            'actividad' => $tarea ? (self::TAREAS[$tarea->tipo]['verbo'] ?? $tarea->tipo) : ($estado === 'libre' ? 'Esperando trabajo' : self::ESTADOS[$estado]),
            'sector' => $tarea ? (self::TAREAS[$tarea->tipo]['sector'] ?? 'administracion') : self::sectorDeRol($e->rol),
            'tarea' => $tarea ? $this->filaTarea($tarea) : null,
            'minutos_hoy' => $this->minutosHoy($jornada),
            'minutos_corrida' => $minCorrida,
            'tareas_hechas' => $hechas,
            'productividad' => $minCorrida > 0 ? round($hechas / ($minCorrida / 60), 2) : null,
            'pendientes' => $abiertas + ($tarea ? 1 : 0),
            'ultima' => $ultima ? $this->filaTarea($ultima) : null,
            'empleados_pausados' => $pausado,
            'asistencia' => $jornada->asistencia ?? null,
        ];
    }

    private function enJornada(object $j): bool
    {
        $entrada = $j->entrada ?? $j->entrada_prevista;
        $salida = $j->salida ?? $j->salida_prevista;
        if ($entrada === null) {
            return false;
        }
        $ts = $this->t;

        return CarbonImmutable::parse((string) $entrada, 'UTC') <= $ts && ($salida === null || CarbonImmutable::parse((string) $salida, 'UTC') > $ts);
    }

    private function minutosHoy(?object $j): int
    {
        if ($j === null || ($j->entrada ?? null) === null) {
            return 0;
        }
        if ($j->estado === 'cerrada' && $j->salida !== null && CarbonImmutable::parse((string) $j->salida, 'UTC') <= $this->t) {
            return (int) $j->minutos_trabajados;
        }
        $entrada = CarbonImmutable::parse((string) $j->entrada, 'UTC');
        if ($entrada > $this->t) {
            return 0;
        }
        $fin = $j->salida_prevista ? min($this->t, CarbonImmutable::parse((string) $j->salida_prevista, 'UTC')) : $this->t;

        return max(0, (int) $entrada->diffInMinutes($fin));
    }

    /** Clientes en el local en el momento observado (por sector). */
    private function esperasEn(): Collection
    {
        $ts = $this->t;

        return $this->db->table('simulacion_clientes_espera')->where('corrida_id', $this->corrida->id)->where('llegada', '<=', $this->utc($ts))
            ->where('llegada', '>', $this->utc($ts->subDay()))->get()
            ->filter(function ($x) use ($ts) {
                if ($x->atendido !== null) {
                    return CarbonImmutable::parse((string) $x->atendido, 'UTC') > $ts;
                }
                if ($x->estado === 'abandono') { // se fue al agotar su paciencia
                    return CarbonImmutable::parse((string) $x->llegada, 'UTC')->addMinutes((int) ($x->paciencia_min ?? 30)) > $ts;
                }

                return in_array($x->estado, ['esperando', 'atendiendo'], true);
            })->values();
    }

    private function sectores(Collection $estados, Collection $esperas): array
    {
        $tolerancia = (int) (SimulacionPersonal::leer()->parametro('tolerancia_espera_min') ?? 30);
        $ts = $this->t;
        $abiertas = $this->db->table('simulacion_eventos')->where('corrida_id', $this->corrida->id)->where('codigo', 'orden.recibida')
            ->where('hora', '<=', $ts->setTimezone($this->zona)->format('Y-m-d H:i:s'))->count()
            - $this->db->table('simulacion_eventos')->where('corrida_id', $this->corrida->id)->whereIn('codigo', ['orden.entregada'])
                ->where('hora', '<=', $ts->setTimezone($this->zona)->format('Y-m-d H:i:s'))->count();
        $out = [];
        foreach (self::SECTORES as $k => $texto) {
            $gente = $estados->filter(fn ($e) => $e['sector'] === $k && in_array($e['estado'], ['trabajando', 'libre', 'ayuda'], true));
            $cola = $k === 'mostrador' ? $esperas->filter(fn ($x) => $x->atendido === null || CarbonImmutable::parse((string) $x->atendido, 'UTC') > $ts)->count()
                : ($k === 'taller' ? max(0, $abiertas) : 0);
            $masVieja = $k === 'mostrador' && $esperas->isNotEmpty()
                ? (int) CarbonImmutable::parse((string) $esperas->min('llegada'), 'UTC')->diffInMinutes($ts) : null;
            $disponibles = max(1, $gente->count());
            $sobrecarga = $k === 'mostrador' ? ($cola / $disponibles > 3 || ($masVieja !== null && $masVieja > $tolerancia)) : ($k === 'taller' && $cola / $disponibles > 6);
            $out[] = ['clave' => $k, 'texto' => $texto, 'personas' => $gente->count(), 'ocupadas' => $gente->where('estado', 'trabajando')->count(),
                'ayuda' => $gente->where('estado', 'ayuda')->count(), 'cola' => $cola, 'espera_max_min' => $masVieja, 'sobrecargado' => $sobrecarga,
                'motivo' => $sobrecarga ? ($k === 'mostrador' ? "{$cola} cliente(s) esperando para {$gente->count()} persona(s)".($masVieja !== null ? ", el que más espera lleva {$masVieja} min" : '')
                    : "{$cola} órdenes abiertas para {$gente->count()} técnico(s)") : null];
        }

        return $out;
    }

    private function franjaHoy(object $e): ?string
    {
        $dia = (int) $this->t->setTimezone($this->zona)->dayOfWeekIso;
        $h = $e->horario['dias'][(string) $dia] ?? null;

        return $h ? ($h['entrada'].' a '.$h['salida']) : null;
    }

    public function filaTarea(object $x): array
    {
        $datos = is_string($x->datos) ? (json_decode($x->datos, true) ?: []) : (array) ($x->datos ?? []);
        $inicio = CarbonImmutable::parse((string) $x->inicio, 'UTC');
        $finPrev = $x->fin_previsto ? CarbonImmutable::parse((string) $x->fin_previsto, 'UTC') : null;
        $fin = $x->fin ? CarbonImmutable::parse((string) $x->fin, 'UTC') : null;
        $progreso = null;
        if ($fin === null && $finPrev !== null && $finPrev > $inicio) {
            $progreso = (int) round(100 * min(1, max(0, $inicio->diffInSeconds($this->t, false) / $inicio->diffInSeconds($finPrev))));
        }

        return [
            'id' => $x->id, 'tipo' => $x->tipo, 'texto' => CatalogoPersonal::TAREAS[$x->tipo]['texto'] ?? $x->tipo, 'verbo' => self::TAREAS[$x->tipo]['verbo'] ?? $x->tipo,
            'pantalla' => self::TAREAS[$x->tipo]['pantalla'] ?? null, 'estado' => $x->estado,
            'estado_texto' => match ($x->estado) {
                'completada' => 'Completada', 'fallida' => 'Rechazada', 'cancelada' => 'Cancelada', 'intervencion' => 'Esperando ayuda', default => 'En curso'
            },
            'referencia' => $datos['referencia'] ?? null, 'inicio' => $inicio->setTimezone($this->zona)->format('Y-m-d H:i'),
            'fin' => $fin?->setTimezone($this->zona)->format('Y-m-d H:i'), 'fin_previsto' => $finPrev?->setTimezone($this->zona)->format('Y-m-d H:i'),
            'minutos' => $x->minutos_reales !== null ? (int) $x->minutos_reales : null, 'minutos_estimados' => (int) $x->minutos_estimados,
            'con_error' => (bool) $x->con_error, 'ayuda' => (bool) $x->requiere_intervencion, 'resultado' => $x->resultado,
            'importe' => $x->importe !== null ? (string) $x->importe : null, 'progreso' => $progreso, 'empleado_id' => (int) $x->empleado_id,
        ];
    }

    private function reloj(): array
    {
        $r = SimulacionReloj::leer();

        return [
            'ahora' => CarbonImmutable::instance($r->instante)->setTimezone($this->zona)->format('Y-m-d\TH:i'),
            'momento' => $this->t->setTimezone($this->zona)->format('Y-m-d\TH:i'),
            'en_vivo' => $this->enVivo, 'estado' => $r->estado, 'velocidad' => $r->velocidad,
            'inicio' => CarbonImmutable::instance($this->corrida->inicio_virtual)->setTimezone($this->zona)->format('Y-m-d\TH:i'),
            'corrida' => ['id' => $this->corrida->id, 'codigo' => $this->corrida->codigo, 'nombre' => $this->corrida->nombre],
        ];
    }

    private static function sectorDeRol(string $rol): string
    {
        return match ($rol) {
            'tecnico' => 'taller',
            'administrador' => 'administracion',
            default => 'mostrador',
        };
    }

    private function utc(CarbonImmutable $t): string
    {
        return $t->utc()->format('Y-m-d H:i:s.v');
    }
}
