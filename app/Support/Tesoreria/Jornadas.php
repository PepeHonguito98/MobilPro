<?php

namespace App\Support\Tesoreria;

use App\Models\CajaMovimiento;
use App\Models\JornadaCaja;
use App\Models\JornadaCajaEvento;
use App\Models\JornadaCajaMedio;
use App\Models\MedioPago;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Informes;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jornadas de la caja física (caja, etapa B). Hay una sola caja física (el efectivo) y un único cierre por día.
 *
 * - Apertura: conteo inicial del efectivo; si no coincide con lo que dice el sistema, pide motivo. No bloquea:
 *   sin apertura se puede operar (la pantalla avisa).
 * - Inicio del cierre: lo hace vendedor, socio o Programador. Bloquea todo lo que mueve dinero para los demás
 *   (Caja::registrar y Caja::revertir llaman a exigirOperable). Solo socio o Programador lo desbloquean.
 * - Cierre: lo termina quien lo inició. El efectivo es obligatorio (esperado, contado, diferencia con motivo y,
 *   si se pide, ajuste de caja). Transferencias y tarjetas pueden quedar en borrador para conciliarlas después.
 * - Un día cerrado no admite dinero con su fecha; socio o Programador puede reabrirlo con motivo y el historial
 *   conserva el cierre anterior. Si el cierre ajustó la caja, el ajuste se revierte.
 * - Errores: quien abrió, inició o terminó el cierre lo cancela el mismo día, con motivo (la apertura se anula, el
 *   cierre iniciado se desbloquea y el terminado se reabre); socio o Programador, siempre.
 *
 * Todo queda en jornada_caja_eventos (quién, cuándo, qué y por qué).
 */
final class Jornadas
{
    /** Medio de la caja física. */
    public const EFECTIVO = 'efectivo';

    /** Día operativo de hoy (Y-m-d, hora de Argentina). */
    public static function hoy(): string
    {
        return now(CuentaCorriente::ZONA)->format('Y-m-d');
    }

    public static function de(string $dia, bool $bloquear = false): ?JornadaCaja
    {
        if (! EtapaBCaja::migrada()) {
            return null;
        }

        return JornadaCaja::query()->whereDate('fecha', $dia)->when($bloquear, fn ($q) => $q->lockForUpdate())->first();
    }

    /**
     * Control de Caja::registrar y Caja::revertir (dentro de su transacción): no se registra dinero con fecha de un
     * día cerrado, ni durante un cierre que inició otra persona.
     */
    public static function exigirOperable(Carbon $fecha, User $usuario): void
    {
        if (! EtapaBCaja::migrada()) {
            return;
        }
        $dia = $fecha->format('Y-m-d');
        $j = JornadaCaja::query()->whereDate('fecha', $dia)->sharedLock()->first();
        if ($j === null) {
            return;
        }
        if ($j->estado === 'cerrada') {
            throw ValidationException::withMessages(['importe' => 'La caja del '.$fecha->format('d/m/Y').' está cerrada: no se registra dinero con esa fecha. Un socio puede reabrir el día.']);
        }
        if ($j->estado === 'cerrando' && (int) $j->cierre_iniciado_por !== $usuario->id) {
            $quien = User::query()->whereKey($j->cierre_iniciado_por)->value('name') ?? 'otra persona';
            throw ValidationException::withMessages(['importe' => "La caja está bloqueada: {$quien} está haciendo el cierre. Esperá a que termine o pedile a un socio que la desbloquee."]);
        }
    }

    /** Saldo del sistema de un medio, a este momento. */
    public static function saldo(string $medio): string
    {
        $saldos = collect(Informes::saldosPorMedio(now(CuentaCorriente::ZONA)->addMinute()->format('Y-m-d H:i:s')))->pluck('saldo', 'medio');

        return Dinero::normalizar((string) ($saldos[$medio] ?? '0'));
    }

    /** @param  array{contado: string, observaciones?: ?string}  $d */
    public static function abrir(array $d, User $u): JornadaCaja
    {
        self::exigirMigrada();
        $contado = self::contado($d['contado'] ?? null, 'contado');

        return DB::transaction(function () use ($d, $u, $contado) {
            $j = self::hoyBloqueada();
            if ($j->apertura_at !== null) {
                throw ValidationException::withMessages(['contado' => 'La caja de hoy ya se abrió ('.self::quien($j->apertura_por).', '.$j->apertura_at->setTimezone(CuentaCorriente::ZONA)->format('H:i').').']);
            }
            if ($j->estado !== 'abierta') {
                throw ValidationException::withMessages(['contado' => 'La caja de hoy ya está en cierre o cerrada.']);
            }
            $esperado = self::saldo(self::EFECTIVO);
            $diferencia = Dinero::restar($contado, $esperado);
            $motivo = self::motivoDiferencia($diferencia, $d['observaciones'] ?? null, 'observaciones');
            $j->update(['apertura_at' => now(), 'apertura_por' => $u->id, 'apertura_esperado' => $esperado, 'apertura_contado' => $contado,
                'apertura_diferencia' => $diferencia, 'apertura_observaciones' => $motivo]);
            self::evento($j, 'apertura', $u, $motivo, ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $diferencia]);

            return $j;
        });
    }

    /** Anula una apertura hecha por error (quien la hizo, el mismo día, o socio): no movió dinero; se puede volver a abrir. */
    public static function anularApertura(JornadaCaja $jornada, string $motivo, User $u): void
    {
        $motivo = self::motivo($motivo);
        DB::transaction(function () use ($jornada, $motivo, $u) {
            $j = JornadaCaja::query()->lockForUpdate()->findOrFail($jornada->id);
            self::exigirAutor($j, $j->apertura_por, $u);
            if ($j->apertura_at === null) {
                throw ValidationException::withMessages(['motivo' => 'La caja de ese día no tiene apertura.']);
            }
            if ($j->estado !== 'abierta') {
                throw ValidationException::withMessages(['motivo' => 'La caja está en cierre o cerrada: primero cancelá el cierre.']);
            }
            $anterior = ['apertura_at' => $j->apertura_at->toIso8601String(), 'apertura_por' => $j->apertura_por, 'apertura_por_nombre' => self::quien($j->apertura_por)]
                + collect(['apertura_esperado', 'apertura_contado', 'apertura_diferencia'])->mapWithKeys(fn ($c) => [$c => $j->getRawOriginal($c)])->all()
                + ['apertura_observaciones' => $j->apertura_observaciones];
            $j->update(['apertura_at' => null, 'apertura_por' => null, 'apertura_esperado' => null, 'apertura_contado' => null,
                'apertura_diferencia' => null, 'apertura_observaciones' => null]);
            self::evento($j, 'apertura_anulada', $u, $motivo, ['apertura_anterior' => $anterior]);
        });
    }

    /** Inicia el cierre de hoy y bloquea la caja para los demás. */
    public static function iniciarCierre(User $u): JornadaCaja
    {
        self::exigirMigrada();

        return DB::transaction(function () use ($u) {
            $j = self::hoyBloqueada();
            if ($j->estado === 'cerrando') {
                throw ValidationException::withMessages(['cierre' => 'El cierre ya lo inició '.self::quien($j->cierre_iniciado_por).'.']);
            }
            if ($j->estado === 'cerrada') {
                throw ValidationException::withMessages(['cierre' => 'La caja de hoy ya está cerrada.']);
            }
            $j->update(['estado' => 'cerrando', 'cierre_iniciado_por' => $u->id, 'cierre_iniciado_at' => now()]);
            self::evento($j, 'inicio_cierre', $u, null, ['esperado' => self::saldo(self::EFECTIVO)]);

            return $j;
        });
    }

    /** Deja operar de nuevo durante un cierre iniciado: socio o Programador, o quien lo inició (lo cancela) el mismo día. */
    public static function desbloquear(JornadaCaja $jornada, string $motivo, User $u): void
    {
        $motivo = self::motivo($motivo);
        DB::transaction(function () use ($jornada, $motivo, $u) {
            $j = JornadaCaja::query()->lockForUpdate()->findOrFail($jornada->id);
            self::exigirAutor($j, $j->cierre_iniciado_por, $u);
            if ($j->estado !== 'cerrando') {
                throw ValidationException::withMessages(['motivo' => 'La caja no está bloqueada por un cierre.']);
            }
            $iniciado = $j->cierre_iniciado_por;
            $j->update(['estado' => 'abierta', 'cierre_iniciado_por' => null, 'cierre_iniciado_at' => null, 'desbloqueado_por' => $u->id, 'desbloqueado_at' => now()]);
            self::evento($j, (int) $iniciado === $u->id ? 'cierre_cancelado' : 'desbloqueo', $u, $motivo, ['cierre_iniciado_por' => $iniciado, 'iniciado_por' => self::quien($iniciado)]);
        });
    }

    /**
     * Termina el cierre (solo quien lo inició).
     *
     * @param  array{efectivo_contado: string, observaciones?: ?string, ajustar?: bool, medios?: array<string, ?string>}  $d
     */
    public static function cerrar(array $d, User $u): JornadaCaja
    {
        self::exigirMigrada();
        $contado = self::contado($d['efectivo_contado'] ?? null, 'efectivo_contado');

        return DB::transaction(function () use ($d, $u, $contado) {
            $j = self::hoyBloqueada();
            if ($j->estado !== 'cerrando') {
                throw ValidationException::withMessages(['efectivo_contado' => $j->estado === 'cerrada' ? 'La caja de hoy ya está cerrada.' : 'Primero iniciá el cierre (bloquea la caja mientras contás).']);
            }
            if ((int) $j->cierre_iniciado_por !== $u->id) {
                throw ValidationException::withMessages(['efectivo_contado' => 'El cierre lo inició '.self::quien($j->cierre_iniciado_por).': solo esa persona lo termina. Un socio puede desbloquearlo.']);
            }
            $esperado = self::saldo(self::EFECTIVO);
            $diferencia = Dinero::restar($contado, $esperado);
            $motivo = self::motivoDiferencia($diferencia, $d['observaciones'] ?? null, 'observaciones');
            $ajuste = null;
            if (($d['ajustar'] ?? false) && Dinero::comparar($diferencia, '0') !== 0) {
                $positivo = Dinero::esPositivo($diferencia);
                $ajuste = Tesoreria::ajuste(['sentido' => $positivo ? 1 : -1, 'importe' => $positivo ? $diferencia : Dinero::negar($diferencia), 'medio' => self::EFECTIVO,
                    'concepto' => 'Cierre de caja del '.now(CuentaCorriente::ZONA)->format('d/m/Y'), 'observaciones' => $motivo], $u);
            }
            $medios = self::cerrarMedios($j, $d['medios'] ?? []);
            $j->update(['estado' => 'cerrada', 'cerrada_por' => $u->id, 'cerrada_at' => now(), 'efectivo_esperado' => $esperado, 'efectivo_contado' => $contado,
                'efectivo_diferencia' => $diferencia, 'cierre_observaciones' => $motivo, 'ajuste_movimiento_id' => $ajuste?->id]);
            self::evento($j, 'cierre', $u, $motivo, ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $diferencia, 'ajuste_movimiento_id' => $ajuste?->id, 'medios' => $medios]);

            return $j;
        });
    }

    /**
     * Reabre un día cerrado: socio o Programador, o quien lo cerró (cancela su cierre) el mismo día. El cierre anterior
     * queda en el historial; si ajustó la caja, el ajuste se revierte (con la fecha de hoy).
     */
    public static function reabrir(JornadaCaja $jornada, string $motivo, User $u): void
    {
        $motivo = self::motivo($motivo);
        DB::transaction(function () use ($jornada, $motivo, $u) {
            $j = JornadaCaja::query()->lockForUpdate()->findOrFail($jornada->id);
            self::exigirAutor($j, $j->cerrada_por, $u);
            if ($j->estado !== 'cerrada') {
                throw ValidationException::withMessages(['motivo' => 'El día no está cerrado.']);
            }
            $anterior = $j->only(['cerrada_por', 'efectivo_esperado', 'efectivo_contado', 'efectivo_diferencia', 'cierre_observaciones', 'ajuste_movimiento_id'])
                + ['cerrada_at' => $j->cerrada_at?->toIso8601String(), 'cerrada_por_nombre' => self::quien($j->cerrada_por)];
            $j->update(['estado' => 'abierta', 'cierre_iniciado_por' => null, 'cierre_iniciado_at' => null, 'cerrada_por' => null, 'cerrada_at' => null,
                'efectivo_esperado' => null, 'efectivo_contado' => null, 'efectivo_diferencia' => null, 'cierre_observaciones' => null, 'ajuste_movimiento_id' => null]);
            // Con el día abierto, el ajuste del cierre que ya no rige se revierte (si alguien no lo revirtió antes).
            $ajuste = $anterior['ajuste_movimiento_id'] ? CajaMovimiento::query()->find($anterior['ajuste_movimiento_id']) : null;
            $reversion = $ajuste !== null && ! $ajuste->reversion()->exists() ? Caja::revertir($ajuste, "Cancelación del cierre: {$motivo}", $u) : null;
            self::evento($j, (int) $anterior['cerrada_por'] === $u->id ? 'cierre_cancelado' : 'reapertura', $u, $motivo,
                ['cierre_anterior' => $anterior, 'ajuste_revertido_id' => $reversion?->id]);
        });
    }

    /** Socio o Programador: concilia un medio que quedó en borrador. */
    public static function conciliarMedio(JornadaCajaMedio $medio, ?string $contadoEntrada, ?string $observaciones, User $u): void
    {
        $contado = self::contado($contadoEntrada, 'contado');
        DB::transaction(function () use ($medio, $contado, $observaciones, $u) {
            $m = JornadaCajaMedio::query()->lockForUpdate()->findOrFail($medio->id);
            if ($m->estado === 'conciliado') {
                throw ValidationException::withMessages(['contado' => 'Este medio ya está conciliado.']);
            }
            $diferencia = Dinero::restar($contado, Dinero::normalizar($m->getRawOriginal('esperado')));
            $motivo = self::motivoDiferencia($diferencia, $observaciones, 'observaciones');
            $m->update(['contado' => $contado, 'diferencia' => $diferencia, 'estado' => 'conciliado', 'observaciones' => $motivo, 'conciliado_por' => $u->id, 'conciliado_at' => now()]);
            self::evento($m->jornada, 'conciliacion', $u, $motivo, ['medio' => $m->medio, 'esperado' => Dinero::normalizar($m->getRawOriginal('esperado')), 'contado' => $contado, 'diferencia' => $diferencia]);
        });
    }

    /**
     * Medios distintos del efectivo con saldo o con lo contado informado: conciliados si se contaron, si no en borrador.
     *
     * @param  array<string, ?string>  $contados
     * @return list<array{medio: string, esperado: string, contado: ?string, estado: string}>
     */
    private static function cerrarMedios(JornadaCaja $j, array $contados): array
    {
        $saldos = collect(Informes::saldosPorMedio(now(CuentaCorriente::ZONA)->addMinute()->format('Y-m-d H:i:s')))->pluck('saldo', 'medio');
        $res = [];
        foreach (MedioPago::claves() as $medio) {
            if ($medio === self::EFECTIVO) {
                continue;
            }
            $esperado = Dinero::normalizar((string) ($saldos[$medio] ?? '0'));
            $entrada = $contados[$medio] ?? null;
            $contado = $entrada === null || $entrada === '' ? null : self::contado($entrada, "medios.{$medio}");
            if ($contado === null && Dinero::comparar($esperado, '0') === 0) {
                continue;
            }
            $datos = ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $contado === null ? null : Dinero::restar($contado, $esperado),
                'estado' => $contado === null ? 'borrador' : 'conciliado', 'conciliado_at' => null, 'conciliado_por' => null, 'observaciones' => null];
            JornadaCajaMedio::query()->updateOrCreate(['jornada_id' => $j->id, 'medio' => $medio], $datos);
            $res[] = ['medio' => $medio, 'esperado' => $esperado, 'contado' => $contado, 'estado' => $datos['estado']];
        }

        return $res;
    }

    private static function hoyBloqueada(): JornadaCaja
    {
        $hoy = self::hoy();
        if (self::de($hoy) === null) {
            // Dos pedidos a la vez: el índice único de fecha deja crear una sola.
            JornadaCaja::query()->insertOrIgnore(['fecha' => $hoy, 'estado' => 'abierta', 'created_at' => now(), 'updated_at' => now()]);
        }

        return self::de($hoy, true) ?? throw new \RuntimeException('No se pudo crear la jornada de caja de hoy.');
    }

    /** Socio o Programador (caja.supervisar), o el autor de la acción si la jornada es de hoy. */
    private static function exigirAutor(JornadaCaja $j, ?int $autor, User $u): void
    {
        if ($u->can('caja.supervisar')) {
            return;
        }
        if ($autor !== null && (int) $autor === $u->id && $j->fecha->format('Y-m-d') === self::hoy()) {
            return;
        }
        abort(403, $autor !== null && (int) $autor === $u->id
            ? 'Solo se cancela el mismo día. Pedile a un socio que lo haga.'
            : 'Solo quien lo hizo (el mismo día) o un socio lo puede cancelar.');
    }

    private static function contado(mixed $valor, string $campo): string
    {
        $contado = Dinero::desdeEntrada($valor === null ? null : (string) $valor);
        if ($contado === null || Dinero::comparar($contado, '0') < 0) {
            throw ValidationException::withMessages([$campo => 'Escribí lo contado (cero o más).']);
        }

        return $contado;
    }

    private static function motivoDiferencia(string $diferencia, ?string $observaciones, string $campo): ?string
    {
        $motivo = trim((string) $observaciones);
        if (Dinero::comparar($diferencia, '0') !== 0 && mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages([$campo => 'Hay una diferencia de '.Dinero::formatear($diferencia).': explicá el motivo.']);
        }

        return $motivo === '' ? null : $motivo;
    }

    private static function motivo(string $motivo): string
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá el motivo (mínimo 5 caracteres).']);
        }

        return $motivo;
    }

    /** @param  array<string, mixed>|null  $datos */
    private static function evento(JornadaCaja $j, string $accion, User $u, ?string $motivo, ?array $datos): void
    {
        JornadaCajaEvento::create(['jornada_id' => $j->id, 'accion' => $accion, 'user_id' => $u->id, 'motivo' => $motivo, 'datos' => $datos, 'created_at' => now()]);
    }

    private static function quien(?int $userId): string
    {
        return $userId ? (User::query()->whereKey($userId)->value('name') ?? "usuario #{$userId}") : 'alguien';
    }

    private static function exigirMigrada(): void
    {
        if (! EtapaBCaja::migrada()) {
            throw ValidationException::withMessages(['cierre' => 'Esta base todavía no tiene las jornadas de caja: falta aplicar la migración.']);
        }
    }
}
