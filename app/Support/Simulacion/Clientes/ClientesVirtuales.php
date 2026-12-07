<?php

namespace App\Support\Simulacion\Clientes;

use App\Models\Cliente;
use App\Models\OrdenReparacion;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionClienteHistorial;
use App\Models\SimulacionClienteVirtual;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionPerfilCliente;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionReclamo;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Clientes\Contactos;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Simulador;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\ProgramadorEventos;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Clientes virtuales (etapa R6): identidad, historial, fidelidad y su ciclo de visita.
 *
 * Ciclo: llega (cliente nuevo de un perfil, o uno que vuelve en su próxima visita) →
 * espera atención (con su paciencia) → lo atiende un empleado virtual (R4), que hace la
 * operación real en la demo, y el cliente decide (DecisionesCliente: compra, deja el
 * equipo, acepta o rechaza la cotización, cómo paga) → se retira con una satisfacción →
 * según su experiencia vuelve más adelante, deja de venir o reclama.
 *
 * Cada hecho queda en su historial con la hora virtual. Las tiradas usan la semilla de
 * la corrida (azar()): misma corrida y configuración, mismas decisiones.
 */
final class ClientesVirtuales
{
    private static ?bool $migrado = null;

    public static function migrado(): bool
    {
        return self::$migrado ??= Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_clientes_virtuales');
    }

    public static function olvidar(): void
    {
        self::$migrado = null;
    }

    // ---------------------------------------------------------------- Semilla

    public static function semilla(?SimulacionCorrida $c): int
    {
        if ($c === null) {
            return 1;
        }

        return (int) ($c->semilla ?? crc32((string) $c->uuid));
    }

    /** Azar con semilla fija por corrida, clave y hora virtual. */
    public static function azar(?SimulacionCorrida $c, string $clave, CarbonInterface $t): GeneradorDemo
    {
        return new GeneradorDemo(crc32(self::semilla($c).'|'.$clave.'|'.CarbonImmutable::instance($t)->getTimestamp()));
    }

    // ---------------------------------------------------------------- Perfiles

    /** Los perfiles configurados (crea los iniciales la primera vez). */
    public static function perfiles(): array
    {
        if (SimulacionPerfilCliente::query()->doesntExist()) {
            foreach (CatalogoClientes::PERFILES_INICIALES as $clave => $p) {
                SimulacionPerfilCliente::query()->firstOrCreate(['clave' => $clave], ['nombre' => $p['nombre'], 'descripcion' => $p['descripcion'], 'peso' => $p['peso'],
                    'activo' => true, 'rasgos' => $p['rasgos']]);
            }
        }

        return SimulacionPerfilCliente::query()->orderBy('id')->get()->all();
    }

    /**
     * Guarda los perfiles (editados o nuevos).
     *
     * @param  list<array>  $lista
     */
    public static function guardarPerfiles(array $lista, ?User $usuario = null): int
    {
        ControlMotor::exigirPermiso($usuario);
        if ($lista === [] || count($lista) > 20) {
            throw ValidationException::withMessages(['perfiles' => 'Indicá entre 1 y 20 perfiles.']);
        }
        $validados = [];
        foreach ($lista as $i => $p) {
            $v = Validator::make($p, CatalogoClientes::reglasPerfil() + ['id' => ['nullable', 'integer']]);
            $v->after(function ($v) use ($p) {
                foreach (CatalogoClientes::RASGOS as $k => $d) {
                    if (isset($p['rasgos'][$k][0], $p['rasgos'][$k][1]) && $p['rasgos'][$k][0] > $p['rasgos'][$k][1]) {
                        $v->errors()->add("rasgos.{$k}", "En «{$d['texto']}» el mínimo no puede superar al máximo.");
                    }
                }
            });
            if ($v->fails()) {
                throw ValidationException::withMessages(["perfiles.{$i}" => 'Perfil «'.($p['nombre'] ?? $i + 1).'»: '.$v->errors()->first()]);
            }
            $validados[] = $v->validated();
        }
        if (collect($validados)->where('activo', true)->sum('peso') <= 0) {
            throw ValidationException::withMessages(['perfiles' => 'Al menos un perfil activo tiene que tener peso mayor que cero.']);
        }
        GuardiaAislamiento::verificar();

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($validados) {
            foreach ($validados as $p) {
                $datos = ['nombre' => trim($p['nombre']), 'descripcion' => $p['descripcion'] ?? null, 'peso' => (int) $p['peso'], 'activo' => (bool) $p['activo'], 'rasgos' => $p['rasgos']];
                $existente = ! empty($p['id']) ? SimulacionPerfilCliente::query()->find($p['id']) : null;
                $existente ? $existente->fill($datos)->save() : SimulacionPerfilCliente::query()->create($datos + ['clave' => 'p'.substr(md5(uniqid('', true)), 0, 10)]);
            }
            RegistroEventos::sistema('Se modificaron los perfiles de clientes', count($validados).' perfiles', 'clientes', 'clientes.perfiles');

            return count($validados);
        });
    }

    // ---------------------------------------------------------------- Clientes: alta y edición

    public static function reglas(): array
    {
        $r = [
            'nombre' => ['required', 'string', 'max:60'], 'apellido' => ['required', 'string', 'max:60'], 'perfil_id' => ['nullable', 'integer'],
            'preferencias' => ['nullable', 'array'],
            'preferencias.interes' => ['nullable', Rule::in(array_keys(CatalogoClientes::INTERESES))],
            'preferencias.medio' => ['nullable', Rule::in(array_keys(CatalogoClientes::MEDIOS))],
            'preferencias.producto' => ['nullable', Rule::in(array_keys(CatalogoClientes::PRODUCTOS))],
            'notas' => ['nullable', 'string', 'max:500'],
        ];
        foreach (CatalogoClientes::RASGOS as $k => $d) {
            $r[$k] = [$k === 'edad' ? 'nullable' : 'required', 'numeric', 'min:'.$d['min'], 'max:'.$d['max']];
        }

        return $r;
    }

    /** @return array<string, mixed> */
    private static function validar(array $datos): array
    {
        $d = Validator::make($datos, self::reglas(), [], collect(CatalogoClientes::RASGOS)->map(fn ($x) => mb_strtolower($x['texto']))->all())->validate();
        $out = ['nombre' => trim($d['nombre']), 'apellido' => trim($d['apellido']), 'notas' => $d['notas'] ?? null,
            'perfil_id' => ! empty($d['perfil_id']) && SimulacionPerfilCliente::query()->whereKey($d['perfil_id'])->exists() ? (int) $d['perfil_id'] : null,
            'preferencias' => array_filter(['interes' => $d['preferencias']['interes'] ?? 'ambos', 'medio' => $d['preferencias']['medio'] ?? 'cualquiera',
                'producto' => $d['preferencias']['producto'] ?? 'cualquiera'])];
        foreach (array_keys(CatalogoClientes::RASGOS) as $k) {
            $out[$k] = $k === 'presupuesto' ? number_format((float) $d[$k], 2, '.', '') : (isset($d[$k]) ? (int) $d[$k] : null);
        }

        return $out;
    }

    public static function crear(array $datos, ?User $usuario = null): SimulacionClienteVirtual
    {
        ControlMotor::exigirPermiso($usuario);
        $d = self::validar($datos);
        GuardiaAislamiento::verificar();

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($d) {
            $c = self::insertar($d + ['origen' => 'manual', 'corrida_id' => SimulacionReloj::actual()->corrida_id, 'satisfaccion' => 60]);
            RegistroEventos::sistema("Se creó el cliente virtual {$c->nombreCompleto()} ({$c->codigo})", self::resumen($c), 'clientes', 'clientes.alta');

            return $c;
        });
    }

    public static function actualizar(SimulacionClienteVirtual $c, array $datos, ?User $usuario = null): SimulacionClienteVirtual
    {
        ControlMotor::exigirPermiso($usuario);
        $d = self::validar($datos);
        GuardiaAislamiento::verificar();

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($c, $d) {
            $c->fill($d)->save();
            RegistroEventos::sistema("Se modificó el cliente virtual {$c->nombreCompleto()} ({$c->codigo})", self::resumen($c), 'clientes', 'clientes.edicion');

            return $c->fresh();
        });
    }

    private static function insertar(array $d): SimulacionClienteVirtual
    {
        $c = SimulacionClienteVirtual::query()->create($d + ['codigo' => 'V-'.substr(md5(uniqid('', true)), 0, 8)]);
        $c->forceFill(['codigo' => sprintf('V-%05d', $c->id)])->save();

        return $c;
    }

    /** Cliente nuevo de un perfil (rasgos dentro de los rangos del perfil). */
    public static function generar(SimulacionPerfilCliente $p, GeneradorDemo $azar, ?int $corridaId): SimulacionClienteVirtual
    {
        $r = $p->rasgos;
        $valor = fn (string $k) => isset($r[$k]) ? $azar->entero((int) $r[$k][0], (int) max($r[$k][0], $r[$k][1])) : null;
        $fidelidad = $valor('fidelidad') ?? 50;

        return self::insertar([
            'nombre' => $azar->elegir(GeneradorDemo::NOMBRES), 'apellido' => $azar->elegir(GeneradorDemo::APELLIDOS), 'edad' => $valor('edad'),
            'perfil_id' => $p->id, 'origen' => 'generado', 'corrida_id' => $corridaId,
            'presupuesto' => number_format(round(($valor('presupuesto') ?? 30000) / 1000) * 1000, 2, '.', ''),
            'exigencia' => $valor('exigencia') ?? 3, 'paciencia_min' => $valor('paciencia_min') ?? 30, 'sensibilidad_precio' => $valor('sensibilidad_precio') ?? 3,
            'sensibilidad_espera' => $valor('sensibilidad_espera') ?? 3, 'urgencia' => $valor('urgencia') ?? 3, 'frecuencia_dias' => $valor('frecuencia_dias') ?? 30,
            'fidelidad' => $fidelidad, 'prob_regreso' => $valor('prob_regreso') ?? 50, 'prob_abandono' => $valor('prob_abandono') ?? 10,
            'satisfaccion' => (int) max(30, min(90, 60 + ($fidelidad - 50) / 5)),
            'preferencias' => ['interes' => $r['interes'] ?? 'ambos', 'medio' => $r['medio'] ?? 'cualquiera', 'producto' => $r['producto'] ?? 'cualquiera'],
        ]);
    }

    // ---------------------------------------------------------------- Llegadas, espera y abandonos

    /**
     * Clientes que llegan en el tramo: los nuevos (crédito de la corrida × parte de clientes
     * del escenario base × afluencia de los escenarios) y los que vuelven (su próxima visita
     * cae en el tramo). Solo con el local abierto (salvo que la corrida lo permita).
     */
    public static function llegadas(CarbonImmutable $desde, CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal, GeneradorDemo $azar, SimulacionReloj $reloj): int
    {
        $pesos = Simulador::ESCENARIOS[$corrida->escenario]['pesos'] ?? Simulador::ESCENARIOS['jornada']['pesos'];
        $parte = array_sum(array_intersect_key($pesos, array_flip(['recepcion', 'seguimiento', 'venta']))) / max(1, array_sum($pesos));
        if ($corrida->ritmo === 'ciclo') {
            $instantes = ($corrida->fuera_de_horario || $cal->abierto($hasta)) ? [$hasta] : [];
        } else {
            $n = (int) min(floor($reloj->credito), (int) config('simulacion.max_operaciones_por_paso', 4));
            $instantes = $n > 0 ? $cal->instantesAbiertos($desde, $hasta, $n, $azar, $corrida->fuera_de_horario) : [];
            SimulacionReloj::query()->whereKey($reloj->id)->update(['credito' => $instantes === [] && $n > 0 ? 0 : max(0, $reloj->credito - count($instantes))]);
        }

        return BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($instantes, $parte, $corrida, $cal, $desde, $hasta) {
            $n = 0;
            $perfiles = collect(self::perfiles())->filter(fn ($p) => $p->activo && $p->peso > 0)->values();
            foreach ($instantes as $t) {
                $t = CarbonImmutable::instance($t)->utc();
                $f = Escenarios::factores($t, $corrida->id);
                $esperado = $parte * $f['llegadas'];
                $a = self::azar($corrida, 'llegada', $t);
                $cantidad = (int) floor($esperado) + ($a->entero(1, 1000) <= (int) round(fmod($esperado, 1.0) * 1000) ? 1 : 0);
                for ($k = 0; $k < min(6, $cantidad) && $perfiles->isNotEmpty(); $k++) {
                    $pa = self::azar($corrida, "nuevo|{$k}", $t);
                    $perfil = $perfiles->firstWhere('id', (int) $pa->ponderado($perfiles->mapWithKeys(fn ($p) => [$p->id => $p->peso])->all()));
                    $c = self::generar($perfil, $pa, $corrida->id);
                    self::encolar($c, DecisionesCliente::motivo($c, $f, $pa), $t->addSeconds($k * 20), $corrida, 'visita');
                    $n++;
                }
            }
            $n += self::regresos($desde, $hasta, $corrida, $cal);

            return $n;
        }));
    }

    /** Los clientes cuya próxima visita cae en el tramo vuelven al local (o en la próxima apertura). */
    private static function regresos(CarbonImmutable $desde, CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal): int
    {
        $n = 0;
        $lista = SimulacionClienteVirtual::query()->where('estado', 'activo')->whereNotNull('proxima_visita')
            ->where('proxima_visita', '<=', $hasta->format('Y-m-d H:i:s.v'))->orderBy('proxima_visita')->orderBy('id')->limit(10)->get();
        foreach ($lista as $c) {
            $t = max(CarbonImmutable::instance($c->proxima_visita)->utc(), $desde);
            if (! $corrida->fuera_de_horario && ! $cal->abierto($t)) {
                $apertura = $cal->proximaApertura($t);
                $c->fill(['proxima_visita' => $apertura ? $apertura->addMinutes(10 + $c->id % 50)->utc() : null])->save();

                continue;
            }
            $f = Escenarios::factores($t, $corrida->id);
            self::encolar($c, DecisionesCliente::motivo($c, $f, self::azar($corrida, "regreso|{$c->id}", $t)), $t, $corrida, 'regreso');
            $n++;
        }

        return $n;
    }

    /** El cliente entra al local y espera ser atendido. */
    public static function encolar(SimulacionClienteVirtual $c, string $tipo, CarbonImmutable $t, ?SimulacionCorrida $corrida, string $hecho = 'visita', int $prioridad = 0): SimulacionClienteEspera
    {
        $e = SimulacionClienteEspera::query()->create([
            'corrida_id' => $corrida?->id, 'tipo' => $tipo, 'llegada' => $t->utc(), 'estado' => 'esperando', 'cliente_virtual_id' => $c->id,
            'motivo' => match ($tipo) {
                'venta' => 'compra',
                'recepcion' => 'reparacion',
                default => 'reclamo',
            },
            'prioridad' => $prioridad + ($c->urgencia >= 5 ? 3 : 0), 'paciencia_min' => DecisionesCliente::paciencia($c),
        ]);
        $c->fill(['estado' => 'en_local', 'visitas' => $c->visitas + 1, 'regresos' => $c->regresos + ($hecho === 'regreso' ? 1 : 0), 'ultima_visita' => $t->utc(),
            'proxima_visita' => null])->save();
        self::historial($c, $hecho, match ($tipo) {
            'venta' => 'Viene a comprar',
            'recepcion' => 'Viene a reparar un equipo',
            default => 'Viene a reclamar',
        }, $t, 0, $corrida?->id, $e);

        return $e;
    }

    /**
     * Se van los que esperaron más que su paciencia (o la tolerancia general si no es un
     * cliente virtual), y los que siguen esperando cuando cierra el local.
     */
    public static function abandonos(CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal, int $tolerancia): int
    {
        $abierto = $corrida->fuera_de_horario || $cal->abierto($hasta);
        $filas = SimulacionClienteEspera::query()->where('estado', 'esperando')->where('llegada', '<=', $hasta->format('Y-m-d H:i:s.v'))
            ->orderBy('llegada')->orderBy('id')->limit(300)->get()
            ->filter(fn ($e) => ! $abierto || CarbonImmutable::instance($e->llegada)->addMinutes($e->paciencia_min ?? $tolerancia) <= $hasta);
        if ($filas->isEmpty()) {
            return 0;
        }

        return BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($filas, $hasta, $corrida, $abierto) {
            $n = 0;
            foreach ($filas as $e) {
                $momento = $abierto ? CarbonImmutable::instance($e->llegada)->addMinutes($e->paciencia_min ?? 0)->utc() : $hasta;
                $momento = min($momento, $hasta);
                if (SimulacionClienteEspera::query()->whereKey($e->id)->where('estado', 'esperando')->update(['estado' => 'abandono', 'atendido' => $momento->format('Y-m-d H:i:s.v')]) !== 1) {
                    continue;
                }
                $n++;
                $c = $e->cliente_virtual_id ? SimulacionClienteVirtual::query()->find($e->cliente_virtual_id) : null;
                if ($c !== null) {
                    $espera = (int) floor(($momento->getTimestamp() - CarbonImmutable::instance($e->llegada)->getTimestamp()) / 60);
                    $c->fill(['abandonos' => $c->abandonos + 1])->save();
                    self::experiencia($c, -(8 + 3 * $c->sensibilidad_espera), 'abandono', ($abierto ? "Esperó {$espera} min y se fue" : 'Cerró el local antes de que lo atendieran'), $momento, $corrida->id);
                    self::terminarVisita($c, $momento, $corrida);
                }
            }
            if ($n > 0) {
                RegistroEventos::sistema($n === 1 ? 'Un cliente se fue sin ser atendido' : "{$n} clientes se fueron sin ser atendidos",
                    $abierto ? 'Superaron su paciencia: no había quien los atienda.' : 'Cerró el local con clientes esperando.', 'operacion', 'cliente.abandono', $hasta, null, $corrida->id);
            }

            return $n;
        }));
    }

    // ---------------------------------------------------------------- Experiencia e historial

    /** Registra un hecho y ajusta satisfacción (y fidelidad, en un tercio). */
    public static function experiencia(SimulacionClienteVirtual $c, int $delta, string $hecho, string $detalle, CarbonInterface $t, ?int $corridaId = null, ?Model $sujeto = null,
        ?string $importe = null, array $datos = []): void
    {
        $c->fill([
            'satisfaccion' => max(0, min(100, $c->satisfaccion + $delta)),
            'fidelidad' => max(0, min(100, $c->fidelidad + (int) round($delta / 3))),
        ])->save();
        self::historial($c, $hecho, $detalle, $t, $delta, $corridaId, $sujeto, $importe, $datos);
    }

    public static function historial(SimulacionClienteVirtual $c, string $hecho, ?string $detalle, CarbonInterface $t, int $delta = 0, ?int $corridaId = null, ?Model $sujeto = null,
        ?string $importe = null, array $datos = []): SimulacionClienteHistorial
    {
        return SimulacionClienteHistorial::query()->create([
            'corrida_id' => $corridaId ?? SimulacionReloj::actual()->corrida_id, 'cliente_virtual_id' => $c->id, 'instante' => CarbonImmutable::instance($t)->utc(),
            'tipo' => $hecho, 'detalle' => $detalle !== null ? mb_substr($detalle, 0, 255) : null, 'importe' => $importe, 'satisfaccion_delta' => $delta,
            'satisfaccion' => $c->satisfaccion, 'sujeto_type' => $sujeto ? self::tipoSujeto($sujeto) : null, 'sujeto_id' => $sujeto?->getKey(), 'datos' => $datos ?: null,
        ]);
    }

    /**
     * Fin de la visita: según su experiencia, planea volver, deja de venir o se queja.
     */
    public static function terminarVisita(SimulacionClienteVirtual $c, CarbonImmutable $t, ?SimulacionCorrida $corrida, ?Model $sujeto = null): void
    {
        $f = Escenarios::factores($t, $corrida?->id);
        $a = self::azar($corrida, "fin|{$c->id}", $t);
        if (! in_array($c->estado, ['retirado', 'perdido'], true)) {
            $c->fill(['estado' => 'activo']);
        }
        if (DecisionesCliente::abandonaNegocio($c, $a)) {
            $c->fill(['estado' => 'perdido', 'proxima_visita' => null])->save();
            self::historial($c, 'perdido', 'Tuvo una mala experiencia (satisfacción '.$c->satisfaccion.') y deja de venir', $t, 0, $corrida?->id);

            return;
        }
        if ($c->estado === 'activo') {
            $dias = DecisionesCliente::regreso($c, $f, $a);
            $c->fill(['proxima_visita' => $dias !== null ? $t->addMinutes((int) round($dias * 1440))->utc() : null]);
        }
        $c->save();
        // Insatisfecho: puede volver a quejarse (pronto, con el local abierto).
        $p = DecisionesCliente::probabilidadQueja($c, $f);
        if ($p > 0 && $a->probabilidad($p)) {
            self::programarReclamo($c, 'queja', 'Quedó disconforme con la atención (satisfacción '.$c->satisfaccion.')', $t->addHours($a->entero(2, 48)), $corrida, $sujeto);
        }
    }

    // ---------------------------------------------------------------- Reclamos

    /** Programa que el cliente vuelva a reclamar en una hora virtual (vencimiento del programador). */
    public static function programarReclamo(SimulacionClienteVirtual $c, string $tipo, string $motivo, CarbonImmutable $cuando, ?SimulacionCorrida $corrida, ?Model $sujeto = null): void
    {
        $cal = RelojVirtual::calendario($corrida);
        if (! $cal->abierto($cuando)) {
            $cuando = ($cal->proximaApertura($cuando) ?? $cuando)->addMinutes(15 + $c->id % 60);
        }
        ProgramadorEventos::programar('cliente_reclamo', "reclamo:{$tipo}:{$c->id}:".($sujeto ? self::tipoSujeto($sujeto).$sujeto->getKey() : $cuando->getTimestamp()), $cuando, $sujeto, [
            'cliente_virtual_id' => $c->id, 'tipo' => $tipo, 'motivo' => mb_substr($motivo, 0, 200),
            'orden_id' => $sujeto instanceof OrdenReparacion ? $sujeto->id : null,
        ]);
    }

    /** Vencimiento «cliente_reclamo»: el cliente llega al local a reclamar. @return array{0: string, 1: string} */
    public static function reclamoProgramado(SimulacionProgramado $p): array
    {
        $c = SimulacionClienteVirtual::query()->find($p->datos['cliente_virtual_id'] ?? 0);
        if ($c === null || in_array($c->estado, ['retirado'], true)) {
            return ['descartado', 'El cliente ya no está en la simulación'];
        }
        $r = self::abrirReclamo($c, $p->datos['tipo'] ?? 'queja', $p->datos['motivo'] ?? 'Reclamo', CarbonImmutable::instance($p->fecha), SimulacionCorrida::query()->find($p->corrida_id),
            $p->datos['orden_id'] ?? null);

        return ['procesado', ucfirst($r->tipo).' de '.$c->nombreCompleto()];
    }

    /** Abre un reclamo y el cliente entra al local a hacerlo. */
    public static function abrirReclamo(SimulacionClienteVirtual $c, string $tipo, string $motivo, CarbonImmutable $t, ?SimulacionCorrida $corrida, ?int $ordenId = null, ?int $ventaId = null,
        ?int $intervencionId = null): SimulacionReclamo
    {
        $r = SimulacionReclamo::query()->create([
            'corrida_id' => $corrida?->id, 'cliente_virtual_id' => $c->id, 'tipo' => $tipo, 'motivo' => mb_substr($motivo, 0, 255), 'estado' => 'abierto',
            'orden_id' => $ordenId, 'venta_id' => $ventaId, 'intervencion_id' => $intervencionId, 'creado' => $t->utc(),
        ]);
        $c->fill($tipo === 'garantia' ? ['garantias' => $c->garantias + 1] : ['reclamos' => $c->reclamos + 1])->save();
        self::experiencia($c, $tipo === 'garantia' ? -10 : -5, $tipo === 'garantia' ? 'garantia' : ($tipo === 'queja' ? 'queja' : 'reclamo'), $motivo, $t, $corrida?->id, $r);
        if ($c->estado !== 'en_local') {
            self::encolar($c, 'reclamo', $t, $corrida, 'visita', 5);
        } else {
            // Ya está en el local: suma el reclamo a lo que vino a hacer (no es otra visita).
            SimulacionClienteEspera::query()->create(['corrida_id' => $corrida?->id, 'tipo' => 'reclamo', 'llegada' => $t->utc(), 'estado' => 'esperando',
                'cliente_virtual_id' => $c->id, 'motivo' => 'reclamo', 'prioridad' => 5 + ($c->urgencia >= 5 ? 3 : 0), 'paciencia_min' => DecisionesCliente::paciencia($c)]);
        }
        (new RegistroEventos(null, null, $corrida?->id))->registrar($c->nombreCompleto().' (cliente)', 'cliente', 'reclamo',
            match ($tipo) {
                'garantia' => 'El cliente pide la garantía',
                'queja' => 'El cliente se queja',
                default => 'El cliente hace un reclamo',
            }, $c->codigo, null, $motivo, $r, 'operacion', null, null, 'cliente.'.$tipo, $t);

        return $r;
    }

    // ---------------------------------------------------------------- Enlaces con la demo

    /** El cliente de la demo que lo representa (se crea la primera vez). */
    public static function clienteDemo(SimulacionClienteVirtual $c): Cliente
    {
        if ($c->cliente_id !== null && ($cliente = Cliente::query()->find($c->cliente_id)) !== null) {
            return $cliente;
        }
        $cliente = Cliente::create(['nombre' => $c->nombre, 'apellido' => $c->apellido, 'observaciones' => "Cliente virtual de la simulación ({$c->codigo})."]);
        Contactos::crearIniciales($cliente, [['tipo' => 'whatsapp', 'valor' => sprintf('+54 9 11 0001-%04d', $c->id % 10000), 'principal' => true]]);
        $c->fill(['cliente_id' => $cliente->id])->save();

        return $cliente;
    }

    public static function deOrden(OrdenReparacion $o): ?SimulacionClienteVirtual
    {
        return $o->cliente_id && self::migrado() ? SimulacionClienteVirtual::query()->where('cliente_id', $o->cliente_id)->first() : null;
    }

    public static function deEspera(?int $esperaId): ?SimulacionClienteVirtual
    {
        $id = $esperaId && self::migrado() ? SimulacionClienteEspera::query()->whereKey($esperaId)->value('cliente_virtual_id') : null;

        return $id ? SimulacionClienteVirtual::query()->find($id) : null;
    }

    private static function tipoSujeto(Model $m): string
    {
        return match (true) {
            $m instanceof SimulacionClienteEspera => 'espera',
            $m instanceof SimulacionReclamo => 'reclamo',
            default => $m->getMorphClass(),
        };
    }

    // ---------------------------------------------------------------- Para el panel

    public static function resumen(SimulacionClienteVirtual $c): string
    {
        return 'Presupuesto $ '.number_format((float) $c->presupuesto, 0, ',', '.').' · exigencia '.$c->exigencia.'/5 · paciencia '.$c->paciencia_min.' min · precio '
            .$c->sensibilidad_precio.'/5 · urgencia '.$c->urgencia.'/5';
    }

    public static function paraMostrar(SimulacionClienteVirtual $c, array $perfiles = []): array
    {
        return $c->only(['id', 'codigo', 'nombre', 'apellido', 'edad', 'perfil_id', 'origen', 'exigencia', 'paciencia_min', 'sensibilidad_precio', 'sensibilidad_espera',
            'urgencia', 'frecuencia_dias', 'fidelidad', 'prob_regreso', 'prob_abandono', 'satisfaccion', 'preferencias', 'estado', 'visitas', 'compras', 'reparaciones',
            'cotizaciones_aceptadas', 'cotizaciones_rechazadas', 'reclamos', 'garantias', 'abandonos', 'regresos', 'notas']) + [
                'presupuesto' => (string) $c->presupuesto, 'gasto_total' => (string) $c->gasto_total, 'nombre_completo' => $c->nombreCompleto(),
                'perfil' => $perfiles[$c->perfil_id] ?? null, 'estado_texto' => CatalogoClientes::ESTADOS[$c->estado] ?? $c->estado,
                'ultima_visita' => $c->ultima_visita?->toIso8601String(), 'proxima_visita' => $c->proxima_visita?->toIso8601String(),
            ];
    }
}
