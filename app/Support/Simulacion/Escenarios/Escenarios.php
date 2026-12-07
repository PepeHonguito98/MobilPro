<?php

namespace App\Support\Simulacion\Escenarios;

use App\Models\SimulacionEscenario;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Personal\Nomina;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Escenarios empresariales combinables (etapa R7).
 *
 * Un escenario agrupa condiciones (con intensidad) y tiene prioridad y una ventana de
 * tiempo VIRTUAL: inicio (vacío = desde que se activa) y fin (o duración). Puede
 * programarse para una fecha futura del reloj virtual. Los que crea una intervención
 * valen solo para su corrida; los del usuario, para la corrida que esté corriendo.
 *
 * factores($t) combina las condiciones de los escenarios vigentes en la hora virtual $t,
 * resolviendo conflictos por eje (ver CatalogoEscenarios). La simulación consulta esos
 * factores en cada decisión (llegadas, compras, cotizaciones, repuestos, duración de las
 * tareas, asistencia, pagos, reclamos, gastos): nunca la hora real.
 */
final class Escenarios
{
    private static ?bool $migrado = null;

    /** @var array<string, array> */
    private static array $cache = [];

    public static function migrado(): bool
    {
        return self::$migrado ??= Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_escenarios');
    }

    public static function olvidar(): void
    {
        self::$migrado = null;
        self::$cache = [];
    }

    // ---------------------------------------------------------------- Configuración

    public static function reglas(): array
    {
        $fecha = 'date_format:Y-m-d\TH:i';

        return [
            'nombre' => ['required', 'string', 'max:80'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'condiciones' => ['required', 'array', 'min:1', 'max:12'],
            'condiciones.*.tipo' => ['required', Rule::in(array_keys(CatalogoEscenarios::CONDICIONES))],
            'condiciones.*.intensidad' => ['required', 'integer', 'min:1', 'max:5'],
            'condiciones.*.opcion' => ['nullable', 'string', 'max:20'],
            'condiciones.*.valor' => ['nullable', 'numeric', 'min:0', 'max:40'],
            'prioridad' => ['required', 'integer', 'min:0', 'max:100'],
            'inicio' => ['nullable', $fecha],
            'fin' => ['nullable', $fecha],
            'duracion_min' => ['nullable', 'integer', 'min:1', 'max:525600'],
            'activo' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> datos normalizados (fechas en UTC) */
    public static function validar(array $datos): array
    {
        $v = Validator::make($datos, self::reglas(), [], ['condiciones' => 'condiciones', 'duracion_min' => 'duración']);
        $v->after(function ($v) use ($datos) {
            $zona = self::zona();
            $ini = ! empty($datos['inicio']) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $datos['inicio'], $zona) : null;
            $fin = ! empty($datos['fin']) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $datos['fin'], $zona) : null;
            if ($ini && $fin && $fin <= $ini) {
                $v->errors()->add('fin', 'La finalización tiene que ser posterior al inicio.');
            }
            if ($fin && ! empty($datos['duracion_min'])) {
                $v->errors()->add('duracion_min', 'Indicá una finalización o una duración, no las dos.');
            }
            foreach ($datos['condiciones'] ?? [] as $i => $c) {
                $opciones = CatalogoEscenarios::CONDICIONES[$c['tipo'] ?? '']['opciones'] ?? null;
                if ($opciones !== null && ! isset($opciones[$c['opcion'] ?? ''])) {
                    $v->errors()->add("condiciones.{$i}.opcion", 'Elegí una opción para «'.CatalogoEscenarios::CONDICIONES[$c['tipo']]['texto'].'».');
                }
            }
        });
        $d = $v->validate();
        $zona = self::zona();
        $d['condiciones'] = array_values(array_map(fn ($c) => array_filter([
            'tipo' => $c['tipo'], 'intensidad' => (int) $c['intensidad'],
            'opcion' => isset(CatalogoEscenarios::CONDICIONES[$c['tipo']]['opciones']) ? ($c['opcion'] ?? null) : null,
            'valor' => isset(CatalogoEscenarios::CONDICIONES[$c['tipo']]['valor']) && isset($c['valor']) && $c['valor'] !== '' ? (float) $c['valor'] : null,
        ], fn ($x) => $x !== null), $d['condiciones']));
        $d['inicio'] = ! empty($d['inicio']) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $d['inicio'], $zona)->second(0)->utc() : null;
        $d['fin'] = ! empty($d['fin']) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $d['fin'], $zona)->second(0)->utc() : null;
        if ($d['inicio'] && ! empty($d['duracion_min'])) {
            $d['fin'] = $d['inicio']->addMinutes((int) $d['duracion_min']);
        }

        return $d;
    }

    public static function crear(array $datos, ?User $usuario = null): SimulacionEscenario
    {
        ControlMotor::exigirPermiso($usuario);
        $d = self::validar($datos);

        return self::escribir(function () use ($d, $usuario) {
            $e = SimulacionEscenario::query()->create([
                'nombre' => trim($d['nombre']), 'descripcion' => $d['descripcion'] ?? null, 'condiciones' => $d['condiciones'], 'prioridad' => (int) $d['prioridad'],
                'inicio' => $d['inicio'], 'fin' => $d['fin'], 'duracion_min' => $d['duracion_min'] ?? null, 'activo' => false, 'origen' => 'manual', 'creado_por' => $usuario?->id,
            ]);
            if (! empty($d['activo'])) {
                self::activar($e);
            }

            return $e->fresh();
        });
    }

    public static function actualizar(SimulacionEscenario $e, array $datos, ?User $usuario = null): SimulacionEscenario
    {
        ControlMotor::exigirPermiso($usuario);
        $d = self::validar($datos);

        return self::escribir(function () use ($e, $d) {
            $e->fill([
                'nombre' => trim($d['nombre']), 'descripcion' => $d['descripcion'] ?? null, 'condiciones' => $d['condiciones'], 'prioridad' => (int) $d['prioridad'],
                'inicio' => $d['inicio'], 'fin' => $d['fin'], 'duracion_min' => $d['duracion_min'] ?? null,
                'anunciado_inicio' => null, 'anunciado_fin' => null,
            ])->save();
            if ($e->activo) {
                self::activar($e); // completa la ventana si quedó sin inicio
            }
            RegistroEventos::sistema("Se modificó el escenario «{$e->nombre}»", self::textoCondiciones($e), 'escenario', 'escenario.modificado');

            return $e->fresh();
        });
    }

    public static function cambiarEstado(SimulacionEscenario $e, bool $activo, ?User $usuario = null): string
    {
        ControlMotor::exigirPermiso($usuario);

        return self::escribir(function () use ($e, $activo) {
            if ($activo) {
                self::activar($e);

                return $e->inicio && CarbonImmutable::instance($e->inicio) > self::ahora()
                    ? "Escenario «{$e->nombre}» programado: empieza el ".self::texto($e->inicio).'.'
                    : "Escenario «{$e->nombre}» activado.";
            }
            $e->fill(['activo' => false])->save();
            RegistroEventos::sistema("Se desactivó el escenario «{$e->nombre}»", self::textoCondiciones($e), 'escenario', 'escenario.desactivado');

            return "Escenario «{$e->nombre}» desactivado.";
        });
    }

    /** Escenario temporal creado por una intervención: vale solo para la corrida actual. */
    public static function temporal(string $nombre, array $condiciones, ?int $minutos, int $intervencionId, int $prioridad = 90): SimulacionEscenario
    {
        $ahora = self::ahora();
        $e = SimulacionEscenario::query()->create([
            'nombre' => mb_substr($nombre, 0, 80), 'condiciones' => $condiciones, 'prioridad' => $prioridad, 'activo' => true, 'origen' => 'intervencion',
            'intervencion_id' => $intervencionId, 'corrida_id' => SimulacionReloj::actual()->corrida_id, 'inicio' => $ahora,
            'fin' => $minutos ? $ahora->addMinutes($minutos) : null, 'duracion_min' => $minutos, 'anunciado_inicio' => $ahora,
        ]);
        self::$cache = [];

        return $e;
    }

    /** Termina ahora (hora virtual) un escenario vigente. */
    public static function terminar(SimulacionEscenario $e): void
    {
        $ahora = self::ahora();
        $e->fill(['fin' => $ahora, 'anunciado_fin' => $ahora])->save();
        self::$cache = [];
    }

    private static function activar(SimulacionEscenario $e): void
    {
        $ahora = self::ahora();
        $cambios = ['activo' => true];
        if ($e->inicio === null) {
            $cambios['inicio'] = $ahora;
        }
        $inicio = CarbonImmutable::instance($cambios['inicio'] ?? $e->inicio)->utc();
        if ($e->fin === null && $e->duracion_min) {
            $cambios['fin'] = $inicio->addMinutes($e->duracion_min);
        }
        $e->fill($cambios)->save();
        self::$cache = [];
        if ($inicio <= $ahora && $e->anunciado_inicio === null) {
            $e->fill(['anunciado_inicio' => $ahora])->save();
            RegistroEventos::sistema("Empezó el escenario «{$e->nombre}»", self::textoCondiciones($e), 'escenario', 'escenario.inicio', $ahora);
        }
    }

    private static function escribir(callable $f): mixed
    {
        GuardiaAislamiento::verificar();
        $r = DB::connection(ModoDemo::CONEXION)->transaction($f);
        self::$cache = [];

        return $r;
    }

    // ---------------------------------------------------------------- Vigencia y factores

    /** Escenarios vigentes en la hora virtual $t para la corrida. */
    public static function vigentes(CarbonInterface $t, ?int $corridaId = null): array
    {
        if (! self::migrado()) {
            return [];
        }
        $corridaId ??= SimulacionReloj::actual()->corrida_id;
        $ts = CarbonImmutable::instance($t)->utc()->format('Y-m-d H:i:s.v');

        return SimulacionEscenario::query()->where('activo', true)
            ->where(fn ($q) => $q->whereNull('corrida_id')->orWhere('corrida_id', $corridaId))
            ->where(fn ($q) => $q->whereNull('inicio')->orWhere('inicio', '<=', $ts))
            ->where(fn ($q) => $q->whereNull('fin')->orWhere('fin', '>', $ts))
            ->orderByDesc('prioridad')->orderByDesc('inicio')->orderByDesc('id')->get()->all();
    }

    /**
     * Condiciones aplicadas, conflictos y factores combinados en la hora virtual $t.
     *
     * @return array{condiciones: list<array>, conflictos: list<array>, factores: array, resumen: list<string>, escenarios: list<array>}
     */
    public static function estado(CarbonInterface $t, ?int $corridaId = null): array
    {
        $t = CarbonImmutable::instance($t)->utc();
        $corridaId ??= SimulacionReloj::actual()->corrida_id;
        $clave = $t->getTimestamp().'|'.$corridaId;
        if (isset(self::$cache[$clave])) {
            return self::$cache[$clave];
        }
        $porEje = [];
        $escenarios = self::vigentes($t, $corridaId);
        foreach ($escenarios as $e) { // ya vienen por prioridad: el primero de cada eje prevalece
            foreach ($e->condiciones ?? [] as $c) {
                if (! isset(CatalogoEscenarios::CONDICIONES[$c['tipo'] ?? ''])) {
                    continue;
                }
                $porEje[CatalogoEscenarios::eje($c['tipo'])][] = ['escenario' => $e, 'condicion' => $c];
            }
        }
        $aplicadas = [];
        $conflictos = [];
        $efectos = [];
        foreach ($porEje as $eje => $lista) {
            $gana = $lista[0];
            $meses = $gana['escenario']->inicio ? max(0, ($t->getTimestamp() - CarbonImmutable::instance($gana['escenario']->inicio)->getTimestamp()) / (30 * 86400)) : 0;
            $c = $gana['condicion'];
            $efectos[] = CatalogoEscenarios::efecto($c['tipo'], (int) $c['intensidad'], $c['opcion'] ?? null, isset($c['valor']) ? (float) $c['valor'] : null, $meses);
            $aplicadas[] = self::fila($gana);
            if (count($lista) > 1) {
                $conflictos[] = [
                    'eje' => $eje,
                    'prevalece' => self::fila($gana),
                    'descartadas' => array_map(fn ($x) => self::fila($x), array_slice($lista, 1)),
                    'motivo' => 'Prevalece la condición del escenario de mayor prioridad'.($lista[1]['escenario']->prioridad === $gana['escenario']->prioridad ? ' (a igual prioridad, el más reciente)' : '').'.',
                ];
            }
        }
        $factores = CatalogoEscenarios::combinar($efectos);
        if (count(self::$cache) > 200) {
            self::$cache = [];
        }

        return self::$cache[$clave] = [
            'escenarios' => array_map(fn ($e) => ['id' => $e->id, 'nombre' => $e->nombre, 'prioridad' => $e->prioridad, 'origen' => $e->origen,
                'fin' => $e->fin?->toIso8601String()], $escenarios),
            'condiciones' => $aplicadas, 'conflictos' => $conflictos, 'factores' => $factores, 'resumen' => CatalogoEscenarios::resumen($factores),
        ];
    }

    /** Factores combinados en la hora virtual $t (los neutros si no hay escenarios). */
    public static function factores(?CarbonInterface $t = null, ?int $corridaId = null): array
    {
        $t ??= self::ahora();

        return self::estado($t, $corridaId)['factores'];
    }

    private static function fila(array $x): array
    {
        $c = $x['condicion'];

        return ['escenario_id' => $x['escenario']->id, 'escenario' => $x['escenario']->nombre, 'prioridad' => $x['escenario']->prioridad, 'tipo' => $c['tipo'],
            'texto' => CatalogoEscenarios::CONDICIONES[$c['tipo']]['texto'], 'intensidad' => (int) $c['intensidad'], 'opcion' => $c['opcion'] ?? null, 'valor' => $c['valor'] ?? null];
    }

    /** Registra los escenarios que empezaron o terminaron en el tramo (una sola vez cada uno). */
    public static function anunciar(CarbonInterface $desde, CarbonInterface $hasta, ?int $corridaId = null): int
    {
        if (! self::migrado()) {
            return 0;
        }
        $corridaId ??= SimulacionReloj::actual()->corrida_id;
        $h = CarbonImmutable::instance($hasta)->utc()->format('Y-m-d H:i:s.v');
        $n = 0;
        $base = fn () => SimulacionEscenario::query()->where('activo', true)->where(fn ($q) => $q->whereNull('corrida_id')->orWhere('corrida_id', $corridaId));
        foreach ($base()->whereNull('anunciado_inicio')->whereNotNull('inicio')->where('inicio', '<=', $h)->orderBy('inicio')->get() as $e) {
            DB::connection(ModoDemo::CONEXION)->transaction(function () use ($e, &$n) {
                if (SimulacionEscenario::query()->whereKey($e->id)->whereNull('anunciado_inicio')->update(['anunciado_inicio' => CarbonImmutable::instance($e->inicio)->utc()->format('Y-m-d H:i:s.v')]) === 1) {
                    RegistroEventos::sistema("Empezó el escenario «{$e->nombre}»", self::textoCondiciones($e), 'escenario', 'escenario.inicio', CarbonImmutable::instance($e->inicio));
                    $n++;
                }
            });
        }
        foreach ($base()->whereNull('anunciado_fin')->whereNotNull('fin')->where('fin', '<=', $h)->orderBy('fin')->get() as $e) {
            DB::connection(ModoDemo::CONEXION)->transaction(function () use ($e, &$n) {
                if (SimulacionEscenario::query()->whereKey($e->id)->whereNull('anunciado_fin')->update(['anunciado_fin' => CarbonImmutable::instance($e->fin)->utc()->format('Y-m-d H:i:s.v')]) === 1) {
                    RegistroEventos::sistema("Terminó el escenario «{$e->nombre}»", 'Las condiciones vuelven a lo normal (salvo otros escenarios vigentes).', 'escenario', 'escenario.fin',
                        CarbonImmutable::instance($e->fin));
                    $n++;
                }
            });
        }
        if ($n > 0) {
            self::$cache = [];
        }

        return $n;
    }

    public static function paraMostrar(SimulacionEscenario $e, ?CarbonImmutable $ahora = null): array
    {
        $ahora ??= self::ahora();
        $estado = match (true) {
            ! $e->activo => 'inactivo',
            $e->inicio !== null && CarbonImmutable::instance($e->inicio) > $ahora => 'programado',
            $e->fin !== null && CarbonImmutable::instance($e->fin) <= $ahora => 'terminado',
            default => 'vigente',
        };
        $zona = self::zona();

        return [
            'id' => $e->id, 'nombre' => $e->nombre, 'descripcion' => $e->descripcion, 'condiciones' => $e->condiciones, 'prioridad' => $e->prioridad, 'activo' => $e->activo,
            'origen' => $e->origen, 'corrida_id' => $e->corrida_id, 'estado' => $estado,
            'inicio' => $e->inicio?->setTimezone($zona)->format('Y-m-d\TH:i'), 'fin' => $e->fin?->setTimezone($zona)->format('Y-m-d\TH:i'),
            'duracion_min' => $e->duracion_min, 'texto' => self::textoCondiciones($e),
        ];
    }

    public static function textoCondiciones(SimulacionEscenario $e): string
    {
        return collect($e->condiciones ?? [])->map(fn ($c) => (CatalogoEscenarios::CONDICIONES[$c['tipo']]['texto'] ?? $c['tipo']).' ('.($c['intensidad'] ?? 3).'/5'
            .(isset($c['opcion']) ? ', '.(CatalogoEscenarios::CONDICIONES[$c['tipo']]['opciones'][$c['opcion']] ?? $c['opcion']) : '')
            .(isset($c['valor']) ? ', '.$c['valor'].' %' : '').')')->implode(' · ').' · prioridad '.$e->prioridad;
    }

    public static function ahora(): CarbonImmutable
    {
        $i = SimulacionReloj::actual()->instante;
        if ($i === null) {
            throw ValidationException::withMessages(['corrida' => 'No hay una corrida con reloj virtual: creá o reanudá una corrida.']);
        }

        return CarbonImmutable::instance($i)->utc();
    }

    public static function zona(): string
    {
        return Nomina::zona();
    }

    public static function texto(CarbonInterface $t): string
    {
        return CarbonImmutable::instance($t)->setTimezone(self::zona())->format('d/m/Y H:i');
    }
}
