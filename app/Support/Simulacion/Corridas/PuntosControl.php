<?php

namespace App\Support\Simulacion\Corridas;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionEstado;
use App\Models\SimulacionMotor;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionPuntoControl;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Motor\SupervisorMotor;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Puntos de control de las corridas (etapa R2).
 *
 * Un punto guarda, del MISMO instante: los datos de negocio de la demo (VolcadoDemo), el
 * estado del reloj, la configuración de la corrida, el estado del motor, el escenario, las
 * filas por tabla y los indicadores. Nunca se sobrescribe (cada punto es un archivo nuevo
 * con su huella SHA-256).
 *
 * Recuperar un punto (operación explícita, confirmada con la palabra RECUPERAR):
 * 1. exige el motor DETENIDO (sin proceso vivo: nadie escribe mientras se recupera);
 * 2. verifica que el punto sea de la corrida indicada, que su archivo exista y su huella
 *    coincida, y que el esquema de la base sea el mismo;
 * 3. crea un punto «de seguridad» del estado actual (respaldo para volver atrás);
 * 4. en UNA transacción: restaura los datos, verifica las filas de cada tabla, cierra la
 *    corrida activa (si la hay) conservando sus resultados, y crea una corrida NUEVA que
 *    continúa desde el punto, con el reloj de ese instante (en pausa);
 * 5. vuelve a verificar y devuelve el resultado.
 *
 * Ninguna corrida se borra: la original conserva su historia y resultados, y la
 * continuación queda vinculada al punto y a la corrida de origen.
 */
final class PuntosControl
{
    public const CONFIRMACION = 'RECUPERAR';

    public static function directorio(): string
    {
        return storage_path('app/simulacion/puntos');
    }

    public static function crear(SimulacionCorrida $corrida, string $nombre, ?string $descripcion = null, string $tipo = 'manual', ?User $usuario = null): SimulacionPuntoControl
    {
        ControlMotor::exigirPermiso($usuario);
        if (! isset(SimulacionPuntoControl::TIPOS[$tipo])) {
            throw ValidationException::withMessages(['tipo' => 'Tipo de punto no válido.']);
        }
        if ($tipo !== 'seguridad' && ! $corrida->activa) {
            throw ValidationException::withMessages(['corrida' => 'Solo se crean puntos de control de la corrida activa.']);
        }
        $nombre = trim($nombre);
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            throw ValidationException::withMessages(['nombre' => 'El nombre del punto es obligatorio (hasta 120 caracteres).']);
        }
        GuardiaAislamiento::verificar();
        $demo = VolcadoDemo::conexion();
        if ($demo->transactionLevel() > 0) {
            throw new RuntimeException('Un punto de control no se crea dentro de otra transacción (el instante no sería consistente).');
        }

        $uuid = (string) Str::uuid();
        $archivoRel = 'simulacion/puntos/'.$uuid.(VolcadoDemo::esPostgres() ? '.sql.gz' : '.json.gz');
        $archivo = storage_path('app/'.$archivoRel);
        $demo->beginTransaction();
        try {
            // Todo lo que sigue se lee del mismo snapshot que copia pg_dump.
            $snapshot = VolcadoDemo::exportarSnapshot();
            $reloj = SimulacionReloj::actual();
            $c = SimulacionCorrida::query()->findOrFail($corrida->id);
            $motor = SimulacionMotor::actual();
            $tablas = VolcadoDemo::tablas();
            $conteos = VolcadoDemo::conteos($tablas);
            $resultados = ResultadosCorrida::calcular($c);
            VolcadoDemo::volcar($archivo, $snapshot, $tablas);
            $instante = $reloj->corrida_id === $c->id && $reloj->instante ? $reloj->instante : ($c->fin_virtual ?? $c->inicio_virtual);

            $p = SimulacionPuntoControl::query()->create([
                'uuid' => $uuid, 'corrida_id' => $c->id, 'nombre' => $nombre, 'descripcion' => $descripcion !== null ? mb_substr(trim($descripcion), 0, 2000) : null,
                'tipo' => $tipo, 'estado' => 'disponible', 'instante_virtual' => $instante,
                'reloj' => [
                    'estado' => $reloj->estado, 'velocidad' => $reloj->velocidad, 'zona' => $reloj->zona,
                    'instante' => CarbonImmutable::instance($instante)->utc()->toIso8601String(),
                    'inicio' => $reloj->inicio ? CarbonImmutable::instance($reloj->inicio)->utc()->toIso8601String() : null,
                    'real_ms' => $reloj->corrida_id === $c->id ? $reloj->real_ms : $c->real_ms,
                    'virtual_ms' => $reloj->corrida_id === $c->id ? $reloj->virtual_ms : $c->virtual_ms,
                    'avance_manual_ms' => $reloj->corrida_id === $c->id ? $reloj->avance_manual_ms : 0,
                ],
                'corrida' => [
                    'codigo' => $c->codigo, 'nombre' => $c->nombre, 'estado' => $c->estado, 'escenario' => $c->escenario, 'velocidad' => $c->velocidad,
                    'operaciones_por_hora' => $c->operaciones_por_hora, 'ritmo' => $c->ritmo, 'fuera_de_horario' => $c->fuera_de_horario,
                    'calendario' => $c->calendario, 'inicio_virtual' => CarbonImmutable::instance($c->inicio_virtual)->utc()->toIso8601String(),
                    'duracion_prevista_min' => $c->duracion_prevista_min,
                    'fin_previsto_virtual' => $c->fin_previsto_virtual ? CarbonImmutable::instance($c->fin_previsto_virtual)->utc()->toIso8601String() : null,
                    'semilla' => $c->semilla ?? null,
                ],
                'motor' => ['estado' => $motor->estado, 'intervalo_ms' => $motor->intervalo_ms, 'escenario' => SimulacionEstado::actual()->escenario,
                    'ciclos' => $motor->ciclos, 'ultimo_ciclo' => $motor->ultimo_ciclo_numero],
                'resumen' => ['tablas' => $conteos, 'indicadores' => $resultados],
                'formato' => VolcadoDemo::formato(), 'archivo' => $archivoRel, 'bytes' => (int) filesize($archivo), 'sha256' => hash_file('sha256', $archivo),
                'esquema' => VolcadoDemo::esquema(), 'creado_por' => $usuario?->id,
            ] + (Intervenciones::migrado() ? ['pendientes' => Intervenciones::paraPunto($c->id)] : []));
            $demo->commit();
        } catch (Throwable $e) {
            $demo->rollBack();
            @unlink($archivo);
            throw $e;
        }

        DB::connection($demo->getName())->transaction(fn () => RegistroEventos::sistema(
            ($tipo === 'manual' ? 'Se creó el punto de control' : ($tipo === 'seguridad' ? 'Se creó un punto de control de seguridad' : 'Se creó un punto de control automático'))." «{$p->nombre}»",
            'Hora virtual: '.RelojVirtual::texto($p->instante_virtual, $reloj->zona).' · '.number_format($p->bytes / 1024, 0, ',', '.').' KB', 'punto', 'punto.'.$tipo,
            null, null, $c->id));
        if ($tipo === 'automatico') {
            self::podarAutomaticos($c);
        }

        return $p;
    }

    /** Problemas que impiden recuperar el punto (vacío = íntegro). @return list<string> */
    public static function verificar(SimulacionPuntoControl $p): array
    {
        $problemas = [];
        if ($p->estado !== 'disponible') {
            $problemas[] = 'El punto no está disponible ('.$p->estado.').';
        }
        $archivo = storage_path('app/'.$p->archivo);
        if (! is_file($archivo)) {
            $problemas[] = 'Falta el archivo del punto de control.';
        } elseif (hash_file('sha256', $archivo) !== $p->sha256) {
            $problemas[] = 'El archivo del punto de control fue modificado (la huella SHA-256 no coincide).';
        }
        if ($p->formato !== VolcadoDemo::formato()) {
            $problemas[] = 'El punto se creó con otro motor de base de datos.';
        }
        if ($p->esquema !== VolcadoDemo::esquema()) {
            $problemas[] = 'La estructura de la base cambió desde que se creó el punto (migración '.$p->esquema.' → '.VolcadoDemo::esquema().').';
        }
        if (array_keys($p->resumen['tablas'] ?? []) !== VolcadoDemo::tablas()) {
            $problemas[] = 'Las tablas de la base demo no coinciden con las del punto.';
        }

        return $problemas;
    }

    /**
     * Recupera un punto y continúa la simulación desde él en una corrida nueva.
     *
     * @return array{corrida: SimulacionCorrida, seguridad: SimulacionPuntoControl, mensaje: string}
     */
    public static function recuperar(SimulacionPuntoControl $p, int $corridaEsperada, string $confirmacion, ?User $usuario = null): array
    {
        ControlMotor::exigirPermiso($usuario);
        if (trim($confirmacion) !== self::CONFIRMACION) {
            throw ValidationException::withMessages(['confirmacion' => 'Para recuperar el punto, escribí '.self::CONFIRMACION.'.']);
        }
        GuardiaAislamiento::verificar();
        if (SupervisorMotor::procesoVivo() !== false) {
            throw ValidationException::withMessages(['accion' => 'Detené el motor antes de recuperar un punto de control (no puede haber un proceso escribiendo).']);
        }
        if ($p->corrida_id !== $corridaEsperada) {
            throw ValidationException::withMessages(['corrida' => 'El punto de control no corresponde a la corrida indicada. No se modificó nada.']);
        }
        if (($problemas = self::verificar($p)) !== []) {
            throw ValidationException::withMessages(['punto' => 'No se puede recuperar: '.implode(' ', $problemas)]);
        }
        $origen = SimulacionCorrida::query()->findOrFail($p->corrida_id);
        $activa = SimulacionCorrida::activa();

        // Respaldo de seguridad del estado actual (para poder volver).
        $seguridad = self::crear($activa ?? $origen, 'Antes de recuperar «'.mb_substr($p->nombre, 0, 80).'»', 'Estado previo a la recuperación del punto '.$p->uuid.'.', 'seguridad', $usuario);

        $nueva = null;
        VolcadoDemo::restaurar(storage_path('app/'.$p->archivo), $p->formato, $p->resumen['tablas'], function () use ($p, $origen, $activa, $usuario, &$nueva) {
            $cfg = $p->corrida;
            if ($activa !== null) {
                Corridas::cerrar($activa, 'finalizada', $usuario, 'Se recuperó el punto de control «'.mb_substr($p->nombre, 0, 80).'» de '.$origen->codigo);
            }
            $nueva = SimulacionCorrida::query()->create([
                'uuid' => (string) Str::uuid(), 'codigo' => 'C-'.Str::upper(Str::random(8)),
                'nombre' => mb_substr($origen->nombre.' · desde «'.$p->nombre.'»', 0, 120),
                'descripcion' => 'Continúa la corrida '.$origen->codigo.' desde el punto de control «'.$p->nombre.'» ('.RelojVirtual::texto($p->instante_virtual, $p->reloj['zona'] ?? CuentaCorriente::ZONA).').',
                'estado' => 'pausada', 'activa' => true, 'automatica' => false,
                'escenario' => $cfg['escenario'], 'velocidad' => (int) $cfg['velocidad'], 'operaciones_por_hora' => (int) $cfg['operaciones_por_hora'],
                'ritmo' => $cfg['ritmo'], 'fuera_de_horario' => (bool) $cfg['fuera_de_horario'], 'calendario' => $cfg['calendario'],
                'inicio_virtual' => CarbonImmutable::parse($cfg['inicio_virtual'])->utc(), 'duracion_prevista_min' => $cfg['duracion_prevista_min'],
                'fin_previsto_virtual' => $cfg['fin_previsto_virtual'] ? CarbonImmutable::parse($cfg['fin_previsto_virtual'])->utc() : null,
                'punto_origen_id' => $p->id, 'corrida_origen_id' => $origen->id, 'creada_por' => $usuario?->id, 'iniciada_at' => RelojNegocio::real(),
            ]);
            $nueva->forceFill(['codigo' => sprintf('C-%04d', $nueva->id)] + (ClientesVirtuales::migrado() ? ['semilla' => $cfg['semilla'] ?? ClientesVirtuales::semilla($origen)] : []))->save();
            RelojVirtual::restaurarEstado($nueva, $p->reloj);
            // Bloque 3 (R8): las intervenciones pendientes en el instante del punto se reprograman en la corrida que continúa.
            Intervenciones::alRecuperar($p, $nueva, $origen);
            SimulacionEstado::actual()->fill(['escenario' => $cfg['escenario']])->save();
            if (! empty($p->motor['intervalo_ms'])) {
                SimulacionMotor::query()->whereKey(SimulacionMotor::actual()->id)->update(['intervalo_ms' => (int) $p->motor['intervalo_ms']]);
            }
            // Los vencimientos pendientes restaurados siguen en la corrida que continúa.
            SimulacionProgramado::query()->where('estado', 'pendiente')->update(['corrida_id' => $nueva->id]);
            $p->forceFill(['restauraciones' => $p->restauraciones + 1, 'ultima_restauracion_at' => RelojNegocio::real()])->save();
            RegistroEventos::sistema("Se recuperó el punto de control «{$p->nombre}»", "La simulación continúa en la corrida {$nueva->codigo}.", 'punto', 'punto.recuperado',
                null, null, $origen->id);
            RegistroEventos::sistema("Corrida creada desde el punto de control «{$p->nombre}» de {$origen->codigo}", 'Reloj en '.RelojVirtual::texto($p->instante_virtual,
                $p->reloj['zona'] ?? CuentaCorriente::ZONA).' (en pausa). Reanudala para seguir.', 'punto', 'corrida.desde_punto', null, null, $nueva->id);
        });

        // Verificación posterior (fuera de la transacción): las filas coinciden con el punto.
        $diferencias = [];
        foreach (VolcadoDemo::conteos(array_keys($p->resumen['tablas'])) as $t => $n) {
            if ($n !== (int) $p->resumen['tablas'][$t]) {
                $diferencias[] = $t;
            }
        }

        return [
            'corrida' => $nueva,
            'seguridad' => $seguridad,
            'mensaje' => "Se recuperó «{$p->nombre}». La simulación continúa en la corrida {$nueva->codigo} (en pausa). Respaldo previo: «{$seguridad->nombre}»."
                .($diferencias === [] ? ' Verificación: todas las tablas coinciden con el punto.' : ' Atención: cambiaron después de recuperar: '.implode(', ', $diferencias).'.'),
        ];
    }

    /** Diferencias entre dos puntos (filas por tabla, indicadores, tiempo). */
    public static function comparar(SimulacionPuntoControl $a, SimulacionPuntoControl $b): array
    {
        $tablas = [];
        foreach (array_unique(array_merge(array_keys($a->resumen['tablas'] ?? []), array_keys($b->resumen['tablas'] ?? []))) as $t) {
            $x = (int) ($a->resumen['tablas'][$t] ?? 0);
            $y = (int) ($b->resumen['tablas'][$t] ?? 0);
            if ($x !== $y) {
                $tablas[] = ['tabla' => $t, 'a' => $x, 'b' => $y, 'diferencia' => $y - $x];
            }
        }
        $ia = $a->resumen['indicadores'] ?? [];
        $ib = $b->resumen['indicadores'] ?? [];
        $indicadores = [
            ['texto' => 'Operaciones exitosas', 'a' => $ia['operaciones']['exitosas'] ?? 0, 'b' => $ib['operaciones']['exitosas'] ?? 0],
            ['texto' => 'Eventos', 'a' => $ia['eventos'] ?? 0, 'b' => $ib['eventos'] ?? 0],
        ];
        foreach (['ventas', 'reparaciones', 'inventario', 'incidencias'] as $g) {
            foreach ($ia['grupos'][$g] ?? [] as $k => $ind) {
                $indicadores[] = ['texto' => $ind['texto'], 'a' => $ind['valor'], 'b' => $ib['grupos'][$g][$k]['valor'] ?? null, 'unidad' => $ind['unidad'] ?? null];
            }
        }

        return [
            'a' => self::paraMostrar($a), 'b' => self::paraMostrar($b),
            'tiempo_virtual_ms' => (int) round((CarbonImmutable::instance($b->instante_virtual)->getTimestamp() - CarbonImmutable::instance($a->instante_virtual)->getTimestamp()) * 1000),
            'tablas' => $tablas,
            'indicadores' => $indicadores,
        ];
    }

    public static function paraMostrar(SimulacionPuntoControl $p): array
    {
        $zona = $p->reloj['zona'] ?? CuentaCorriente::ZONA;

        return [
            'id' => $p->id, 'uuid' => $p->uuid, 'corrida_id' => $p->corrida_id, 'nombre' => $p->nombre, 'descripcion' => $p->descripcion,
            'tipo' => $p->tipo, 'tipo_texto' => SimulacionPuntoControl::TIPOS[$p->tipo] ?? $p->tipo, 'estado' => $p->estado,
            'instante_virtual' => CarbonImmutable::instance($p->instante_virtual)->setTimezone($zona)->toIso8601String(),
            'creado' => $p->created_at?->toIso8601String(), 'bytes' => $p->bytes, 'sha256' => substr($p->sha256, 0, 12),
            'filas' => array_sum($p->resumen['tablas'] ?? []), 'operaciones' => $p->resumen['indicadores']['operaciones']['total'] ?? 0,
            'restauraciones' => $p->restauraciones, 'ultima_restauracion' => $p->ultima_restauracion_at?->toIso8601String(),
        ];
    }

    /** Conserva los últimos N puntos automáticos de una corrida (los manuales y de seguridad nunca se depuran). */
    public static function podarAutomaticos(SimulacionCorrida $c): void
    {
        $conservar = max(1, (int) config('simulacion.puntos_automaticos_conservar', 10));
        $viejos = SimulacionPuntoControl::query()->where('corrida_id', $c->id)->where('tipo', 'automatico')->where('estado', 'disponible')
            ->orderByDesc('id')->skip($conservar)->take(100)->get();
        foreach ($viejos as $p) {
            @unlink(storage_path('app/'.$p->archivo));
            $p->forceFill(['estado' => 'depurado'])->save();
        }
    }
}
