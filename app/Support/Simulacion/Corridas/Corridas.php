<?php

namespace App\Support\Simulacion\Corridas;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionEstado;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Informes\InformeCorrida;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Motor\AislamientoViolado;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Negocio\ContabilidadSimulada;
use App\Support\Simulacion\Simulador;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Corridas de simulación (etapa R2).
 *
 *   preparada --iniciar--> en_curso <--pausar/reanudar--> pausada
 *   en_curso/pausada --finalizar--> finalizada      (conserva sus resultados)
 *   preparada/en_curso/pausada --cancelar--> cancelada
 *
 * Una sola corrida activa (en curso o en pausa) a la vez: lo garantiza la base (columna
 * «activa» única), no solo esta clase. Cada ciclo, evento y vencimiento registra a qué
 * corrida pertenece; al cerrarla se guarda la foto de sus resultados, que se conserva
 * aunque después se reinicie la demo.
 */
final class Corridas
{
    public const DURACIONES = ['minutos' => 1, 'horas' => 60, 'dias' => 1440, 'semanas' => 10080];

    /** @return array<string, mixed> reglas de validación de una corrida nueva */
    public static function reglas(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:120'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'inicio' => ['required', 'date_format:Y-m-d\TH:i'],
            'duracion_cantidad' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'duracion_unidad' => ['nullable', Rule::in(array_keys(self::DURACIONES))],
            'escenario' => ['required', Rule::in(array_keys(Simulador::ESCENARIOS))],
            'velocidad' => ['required', 'integer', Rule::in(SimulacionReloj::VELOCIDADES)],
            'operaciones_por_hora' => ['required', 'integer', 'min:1', 'max:240'],
            'ritmo' => ['required', Rule::in(['tiempo', 'ciclo'])],
            'fuera_de_horario' => ['boolean'],
            'calendario' => ['nullable', 'array'],
            'semilla' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ];
    }

    public static function crear(array $datos, ?User $usuario = null, bool $automatica = false): SimulacionCorrida
    {
        ControlMotor::exigirPermiso($usuario);
        $d = Validator::make($datos, self::reglas(), [], ['inicio' => 'fecha y hora inicial', 'operaciones_por_hora' => 'operaciones por hora'])->validate();
        $calendario = isset($d['calendario']) ? CalendarioLaboral::validar($d['calendario']) : CalendarioLaboral::inicial();
        $zona = SimulacionReloj::actual()->zona ?: CuentaCorriente::ZONA;
        $inicio = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $d['inicio'], $zona)->second(0);
        $minutos = ! empty($d['duracion_cantidad']) ? (int) $d['duracion_cantidad'] * self::DURACIONES[$d['duracion_unidad'] ?? 'dias'] : null;

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($d, $calendario, $inicio, $minutos, $usuario, $automatica) {
            $c = SimulacionCorrida::query()->create([
                'uuid' => (string) Str::uuid(),
                'codigo' => 'C-'.Str::upper(Str::random(8)), // provisorio hasta tener el id
                'nombre' => trim($d['nombre']),
                'descripcion' => $d['descripcion'] ?? null,
                'estado' => 'preparada',
                'automatica' => $automatica,
                'escenario' => $d['escenario'],
                'velocidad' => (int) $d['velocidad'],
                'operaciones_por_hora' => (int) $d['operaciones_por_hora'],
                'ritmo' => $d['ritmo'],
                'fuera_de_horario' => (bool) ($d['fuera_de_horario'] ?? false),
                'calendario' => $calendario,
                'inicio_virtual' => $inicio->utc(),
                'duracion_prevista_min' => $minutos,
                'fin_previsto_virtual' => $minutos ? $inicio->addMinutes($minutos)->utc() : null,
                'creada_por' => $usuario?->id,
            ]);
            // Bloque 3: semilla de la corrida (la misma semilla reproduce las decisiones de los clientes).
            $c->forceFill(['codigo' => sprintf('C-%04d', $c->id)] + (ClientesVirtuales::migrado() ? ['semilla' => (int) ($d['semilla'] ?? random_int(1, 2147483647))] : []))->save();

            return $c;
        });
    }

    /** Datos por defecto para el formulario (inicio en la próxima apertura del calendario inicial). */
    public static function valoresIniciales(): array
    {
        $r = SimulacionReloj::actual();
        $zona = $r->zona ?: CuentaCorriente::ZONA;
        $cal = CalendarioLaboral::desde(CalendarioLaboral::inicial(), $zona);
        $ahora = CarbonImmutable::instance(RelojNegocio::real())->setTimezone($zona);
        $inicio = $cal->abierto($ahora) ? $ahora : ($cal->proximaApertura($ahora) ?? $ahora);

        return [
            'nombre' => '', 'descripcion' => '', 'inicio' => $inicio->format('Y-m-d\TH:i'), 'duracion_cantidad' => null, 'duracion_unidad' => 'dias',
            'escenario' => SimulacionEstado::actual()->escenario ?: 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 30, 'ritmo' => 'tiempo',
            'fuera_de_horario' => false, 'calendario' => CalendarioLaboral::inicial(),
        ];
    }

    public static function iniciar(SimulacionCorrida $corrida, ?User $usuario = null): SimulacionCorrida
    {
        ControlMotor::exigirPermiso($usuario);
        try {
            return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($corrida) {
                $c = SimulacionCorrida::query()->lockForUpdate()->findOrFail($corrida->id);
                if ($c->estado !== 'preparada') {
                    throw ValidationException::withMessages(['corrida' => 'Solo se puede iniciar una corrida preparada.']);
                }
                if (($otra = SimulacionCorrida::activa()) !== null) {
                    throw ValidationException::withMessages(['corrida' => "Ya hay una corrida activa ({$otra->codigo} «{$otra->nombre}»). Finalizala o cancelala antes de iniciar otra."]);
                }
                $c->fill(['estado' => 'en_curso', 'activa' => true, 'iniciada_at' => RelojNegocio::real()])->save();
                RelojVirtual::prepararParaCorrida($c);
                RegistroEventos::sistema("Se inició la corrida {$c->codigo} «{$c->nombre}»", self::resumenConfig($c), 'corrida', 'corrida.iniciada', null, null, $c->id);

                return $c;
            });
        } catch (QueryException $e) {
            // La base impide dos corridas activas aunque dos pedidos lleguen a la vez.
            throw ValidationException::withMessages(['corrida' => 'Ya hay otra corrida activa.']);
        }
    }

    /** Corrida activa; si no hay, crea e inicia una automática (al iniciar el motor sin corrida). */
    public static function asegurarActiva(?User $usuario = null): SimulacionCorrida
    {
        if (($c = SimulacionCorrida::activa()) !== null) {
            return $c;
        }
        $v = self::valoresIniciales();
        $r = SimulacionReloj::actual();
        if ($r->instante !== null) {
            // Continúa donde quedó el reloj (no vuelve atrás en el tiempo de negocio).
            $v['inicio'] = CarbonImmutable::instance($r->instante)->setTimezone($r->zona)->format('Y-m-d\TH:i');
        }
        $v['nombre'] = 'Simulación libre del '.CarbonImmutable::instance(RelojNegocio::real())->setTimezone($r->zona ?: CuentaCorriente::ZONA)->format('d/m/Y H:i');
        $v['descripcion'] = 'Creada automáticamente al iniciar el motor sin una corrida activa.';

        return self::iniciar(self::crear($v, $usuario, true), $usuario);
    }

    public static function pausar(SimulacionCorrida $c, ?User $usuario = null): void
    {
        $c = $c->fresh() ?? $c;
        self::exigirActiva($c);
        if ($c->estado !== 'en_curso') {
            throw ValidationException::withMessages(['corrida' => 'Solo se puede pausar una corrida en curso.']);
        }
        RelojVirtual::controlar(SimulacionReloj::actual()->estado === 'corriendo' ? 'pausar' : 'detener', $usuario);
    }

    public static function reanudar(SimulacionCorrida $c, ?User $usuario = null): void
    {
        $c = $c->fresh() ?? $c;
        self::exigirActiva($c);
        if ($c->estado !== 'pausada') {
            throw ValidationException::withMessages(['corrida' => 'Solo se puede reanudar una corrida en pausa.']);
        }
        RelojVirtual::controlar(SimulacionReloj::actual()->estado === 'detenido' ? 'iniciar' : 'reanudar', $usuario);
    }

    /** Finaliza (o cancela) la corrida y guarda la foto de sus resultados. */
    public static function cerrar(SimulacionCorrida $corrida, string $estado, ?User $usuario = null, ?string $motivo = null): SimulacionCorrida
    {
        ControlMotor::exigirPermiso($usuario);
        if (! in_array($estado, SimulacionCorrida::CERRADOS, true)) {
            throw ValidationException::withMessages(['corrida' => 'Cierre no válido.']);
        }
        // S1: la contabilidad de la corrida queda al día antes de la foto final (mismo mecanismo que el botón «Sincronizar»).
        $reloj = SimulacionReloj::actual();
        if (! $corrida->cerrada() && $reloj->corrida_id === $corrida->id && $reloj->instante !== null) {
            try {
                ContabilidadSimulada::sincronizar($corrida->id, $reloj->instante, 'cierre de la corrida');
            } catch (AislamientoViolado $e) {
                throw $e;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($corrida, $estado, $motivo) {
            $c = SimulacionCorrida::query()->lockForUpdate()->findOrFail($corrida->id);
            if ($c->cerrada()) {
                throw ValidationException::withMessages(['corrida' => 'La corrida ya está '.mb_strtolower(SimulacionCorrida::ESTADOS[$c->estado]).'.']);
            }
            if ($estado === 'finalizada' && $c->estado === 'preparada') {
                throw ValidationException::withMessages(['corrida' => 'Una corrida que no empezó no se finaliza: cancelala.']);
            }
            $r = SimulacionReloj::paraActualizar();
            $esDelReloj = $r->corrida_id === $c->id;
            [$realMs, $virtualMs] = ResultadosCorrida::tiempos($c);
            $resultados = ResultadosCorrida::calcular($c);
            // Bloque 4 (R9): foto compacta del informe, para comparar aunque después se reinicie la demo.
            try {
                $c->fin_virtual = $esDelReloj ? $r->instante : $c->fin_virtual;
                $resultados['informe'] = InformeCorrida::foto($c);
            } catch (Throwable $ex) {
                report($ex);
            }
            $c->fill([
                'estado' => $estado, 'activa' => null, 'finalizada_at' => RelojNegocio::real(), 'resultados' => $resultados,
                'real_ms' => $realMs, 'virtual_ms' => $virtualMs, 'fin_virtual' => $esDelReloj ? $r->instante : null,
                'motivo_fin' => $motivo ? mb_substr($motivo, 0, 255) : null,
            ])->save();
            RegistroEventos::sistema(($estado === 'finalizada' ? 'Se finalizó' : 'Se canceló')." la corrida {$c->codigo} «{$c->nombre}»",
                $motivo ?? ($resultados['operaciones']['total'].' operaciones · '.$resultados['eventos'].' eventos'), 'corrida', 'corrida.'.$estado, null, null, $c->id);
            // Bloque 3 (R8): lo programado para esta corrida ya no se ejecuta.
            Intervenciones::alCerrarCorrida($c);
            if ($esDelReloj) {
                $r->fill(['estado' => 'detenido', 'corrida_id' => null, 'credito' => 0, 'actualizado_at' => RelojNegocio::real()])->save();
            }

            return $c;
        });
    }

    /** Datos de una corrida para el panel (no modifica nada). */
    public static function paraMostrar(SimulacionCorrida $c, bool $conResultados = false): array
    {
        [$realMs, $virtualMs] = ResultadosCorrida::tiempos($c);
        $zona = SimulacionReloj::actual()->zona ?: CuentaCorriente::ZONA;
        $demo = DB::connection(ModoDemo::CONEXION);
        $fecha = fn ($t) => $t ? CarbonImmutable::instance($t)->setTimezone($zona)->toIso8601String() : null;
        $datos = [
            'id' => $c->id, 'uuid' => $c->uuid, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'descripcion' => $c->descripcion,
            'estado' => $c->estado, 'estado_texto' => SimulacionCorrida::ESTADOS[$c->estado] ?? $c->estado, 'activa' => (bool) $c->activa, 'automatica' => $c->automatica,
            'escenario' => $c->escenario, 'escenario_texto' => Simulador::ESCENARIOS[$c->escenario]['texto'] ?? $c->escenario,
            'velocidad' => $c->velocidad, 'operaciones_por_hora' => $c->operaciones_por_hora, 'ritmo' => $c->ritmo, 'fuera_de_horario' => $c->fuera_de_horario,
            'calendario' => $c->calendario,
            'creada' => $c->created_at?->toIso8601String(), 'iniciada' => $c->iniciada_at?->toIso8601String(), 'finalizada' => $c->finalizada_at?->toIso8601String(),
            'inicio_virtual' => $fecha($c->inicio_virtual), 'fin_previsto_virtual' => $fecha($c->fin_previsto_virtual), 'fin_virtual' => $fecha($c->fin_virtual),
            'duracion_prevista_min' => $c->duracion_prevista_min, 'real_ms' => $realMs, 'virtual_ms' => $virtualMs, 'motivo_fin' => $c->motivo_fin,
            'eventos' => (int) $demo->table('simulacion_eventos')->where('corrida_id', $c->id)->count(),
            'operaciones' => (int) $demo->table('simulacion_ciclos')->where('corrida_id', $c->id)->count(),
            'errores' => (int) $demo->table('simulacion_eventos')->where('corrida_id', $c->id)->where('tipo', 'error')->count(),
            'puntos' => $c->puntos()->count(),
            'origen' => $c->corrida_origen_id ? SimulacionCorrida::query()->whereKey($c->corrida_origen_id)->value('codigo') : null,
        ];
        if ($conResultados) {
            $datos['resultados'] = ResultadosCorrida::vigentes($c);
        }

        return $datos;
    }

    public static function resumenConfig(SimulacionCorrida $c): string
    {
        return sprintf('Inicio %s · ×%d · %s · %s%s', RelojVirtual::texto($c->inicio_virtual, SimulacionReloj::actual()->zona),
            $c->velocidad, Simulador::ESCENARIOS[$c->escenario]['texto'] ?? $c->escenario,
            $c->ritmo === 'ciclo' ? 'una operación por ciclo' : $c->operaciones_por_hora.' operaciones por hora virtual',
            $c->duracion_prevista_min ? ' · duración prevista '.self::duracionTexto($c->duracion_prevista_min) : '');
    }

    public static function duracionTexto(int $minutos): string
    {
        return match (true) {
            $minutos % 10080 === 0 => ($minutos / 10080).' semana(s)',
            $minutos % 1440 === 0 => ($minutos / 1440).' día(s)',
            $minutos % 60 === 0 => ($minutos / 60).' hora(s)',
            default => $minutos.' minuto(s)',
        };
    }

    private static function exigirActiva(SimulacionCorrida $c): void
    {
        if (! $c->activa) {
            throw ValidationException::withMessages(['corrida' => 'Esa corrida no está activa.']);
        }
    }
}
