<?php

namespace App\Support\Tesoreria;

use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\JornadaCaja;
use App\Models\JornadaCajaEvento;
use App\Models\JornadaCajaMedio;
use App\Models\MedioPago;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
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
 * - Conteo: se cuenta cada cuenta de efectivo en pesos (cuentasEfectivo). En la jornada quedan los totales y, en el
 *   evento, el detalle por cuenta y los ajustes que hizo.
 * - Apertura: conteo inicial del efectivo; si no coincide con lo que dice el sistema, pide motivo y registra siempre la
 *   diferencia como ajuste de caja: el cierre parte de lo que se contó. No bloquea: sin apertura se puede operar (la
 *   pantalla avisa).
 * - Inicio del cierre: lo hace vendedor, socio o Programador. Bloquea todo lo que mueve dinero para los demás
 *   (Caja::registrar y Caja::revertir llaman a exigirOperable). Solo socio o Programador lo desbloquean.
 * - Cierre: lo termina quien lo inició. El efectivo es obligatorio (esperado, contado, diferencia con motivo y,
 *   si se pide, ajuste de caja). Transferencias y tarjetas las informa quien supervisa (caja.supervisar); si cierra otra
 *   persona quedan en borrador para conciliarlas después.
 * - Un cierre iniciado antes de medianoche se termina después (hasta HORAS_CIERRE horas) y cierra el día en que empezó.
 * - Un día cerrado no admite dinero con su fecha; socio o Programador puede reabrirlo con motivo y el historial
 *   conserva el cierre anterior. Si el cierre (o una apertura anulada) ajustó la caja, los ajustes se revierten.
 * - Errores: quien abrió, inició o terminó el cierre lo cancela el mismo día, con motivo (la apertura se anula, el
 *   cierre iniciado se desbloquea y el terminado se reabre); socio o Programador, siempre.
 *
 * Todo queda en jornada_caja_eventos (quién, cuándo, qué y por qué).
 */
final class Jornadas
{
    /** Medio de la caja física. */
    public const EFECTIVO = 'efectivo';

    /** Horas en que un cierre iniciado un día sigue en curso al día siguiente; después se toma como olvidado. */
    private const HORAS_CIERRE = 6;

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

    /** Jornada con la que se trabaja ahora: la que se está cerrando, aunque ya sea el día siguiente, o la de hoy. */
    public static function vigente(bool $bloquear = false): ?JornadaCaja
    {
        if (! EtapaBCaja::migrada()) {
            return null;
        }
        $enCierre = JornadaCaja::query()->where('estado', 'cerrando')->whereDate('fecha', '<', self::hoy())
            ->where('cierre_iniciado_at', '>=', now()->subHours(self::HORAS_CIERRE))->orderByDesc('fecha')->when($bloquear, fn ($q) => $q->lockForUpdate())->first();

        return $enCierre ?? self::de(self::hoy(), $bloquear);
    }

    /**
     * Control de Caja::registrar y Caja::revertir (dentro de su transacción): no se registra dinero con fecha de un
     * día cerrado, ni durante un cierre que inició otra persona (con la fecha que sea: cambiaría lo que está contando).
     */
    public static function exigirOperable(Carbon $fecha, User $usuario): void
    {
        if (! EtapaBCaja::migrada()) {
            return;
        }
        $dia = $fecha->format('Y-m-d');
        $vigente = self::vigente()?->id;
        $jornadas = JornadaCaja::query()->where(fn ($q) => $q->whereDate('fecha', $dia)->orWhere('id', $vigente))->orderBy('id')->sharedLock()->get();
        if ($jornadas->contains(fn (JornadaCaja $j) => $j->fecha->format('Y-m-d') === $dia && $j->estado === 'cerrada')) {
            throw ValidationException::withMessages(['importe' => 'La caja del '.$fecha->format('d/m/Y').' está cerrada: no se registra dinero con esa fecha. Un socio puede reabrir el día.']);
        }
        $j = $jornadas->first(fn (JornadaCaja $j) => $j->estado === 'cerrando' && (int) $j->cierre_iniciado_por !== $usuario->id);
        if ($j !== null) {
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

    /**
     * Cuentas de efectivo en pesos que se cuentan al abrir y al cerrar, con su saldo. Si queda efectivo sin cuenta
     * asignada se suma la fila «sin»: el total es siempre el saldo del efectivo. Las cuentas de efectivo en divisa se
     * cierran aparte, desde Cuentas.
     *
     * @return list<array{id: string, nombre: string, saldo: string}>
     */
    public static function cuentasEfectivo(): array
    {
        $resto = self::saldo(self::EFECTIVO);
        $filas = [];
        if (Etapa1Tesoreria::migrada()) {
            $hasta = now(CuentaCorriente::ZONA)->addMinute()->format('Y-m-d H:i:s');
            foreach (CuentaFinanciera::query()->where('activa', true)->where('medio', self::EFECTIVO)->orderBy('orden')->orderBy('nombre')->get() as $c) {
                if (Cuentas::enDivisa($c)) {
                    continue;
                }
                $saldo = Cuentas::saldo($c->id, $hasta);
                $filas[] = ['id' => (string) $c->id, 'nombre' => $c->nombre, 'saldo' => $saldo];
                $resto = Dinero::restar($resto, $saldo);
            }
        }
        if ($filas === [] || Dinero::comparar($resto, '0') !== 0) {
            $filas[] = ['id' => 'sin', 'nombre' => $filas === [] ? 'Efectivo' : 'Efectivo sin cuenta asignada', 'saldo' => $resto];
        }

        return $filas;
    }

    /**
     * @param  array{cuentas?: array<int|string, ?string>, contado?: ?string, observaciones?: ?string}  $d  contado por cuenta o, con una sola
     *                                                                                                      cuenta, `contado`
     */
    public static function abrir(array $d, User $u): JornadaCaja
    {
        self::exigirMigrada();

        return DB::transaction(function () use ($d, $u) {
            $j = self::vigenteBloqueada();
            if ($j->apertura_at !== null) {
                throw ValidationException::withMessages(['contado' => 'La caja de hoy ya se abrió ('.self::quien($j->apertura_por).', '.$j->apertura_at->setTimezone(CuentaCorriente::ZONA)->format('H:i').').']);
            }
            if ($j->estado !== 'abierta') {
                throw ValidationException::withMessages(['contado' => 'La caja de hoy ya está en cierre o cerrada.']);
            }
            $conteo = self::contarEfectivo($d, 'contado');
            ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $diferencia, 'motivo' => $motivo] = $conteo;
            // Siempre: si la diferencia no entra en la caja, el cierre la espera mal.
            $ajustes = self::ajustar($conteo['cuentas'], 'Apertura de caja', $j, $motivo, $u);
            $j->update(['apertura_at' => now(), 'apertura_por' => $u->id, 'apertura_esperado' => $esperado, 'apertura_contado' => $contado,
                'apertura_diferencia' => $diferencia, 'apertura_observaciones' => $motivo]);
            self::evento($j, 'apertura', $u, $motivo, ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $diferencia,
                'cuentas' => $conteo['cuentas'], 'ajustes' => $ajustes]);

            return $j;
        });
    }

    /** Anula una apertura hecha por error (quien la hizo, el mismo día, o socio): revierte sus ajustes; se puede volver a abrir. */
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
            $revertidos = self::revertirAjustes(self::ajustesDe($j, 'apertura'), "Cancelación de la apertura: {$motivo}", $u);
            $j->update(['apertura_at' => null, 'apertura_por' => null, 'apertura_esperado' => null, 'apertura_contado' => null,
                'apertura_diferencia' => null, 'apertura_observaciones' => null]);
            self::evento($j, 'apertura_anulada', $u, $motivo, ['apertura_anterior' => $anterior, 'ajustes_revertidos' => $revertidos]);
        });
    }

    /** Inicia el cierre de hoy y bloquea la caja para los demás. */
    public static function iniciarCierre(User $u): JornadaCaja
    {
        self::exigirMigrada();

        return DB::transaction(function () use ($u) {
            $j = self::vigenteBloqueada();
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
     * @param  array{cuentas?: array<int|string, ?string>, efectivo_contado?: ?string, observaciones?: ?string, ajustar?: bool, medios?: array<string, ?string>}  $d
     */
    public static function cerrar(array $d, User $u): JornadaCaja
    {
        self::exigirMigrada();

        return DB::transaction(function () use ($d, $u) {
            $j = self::vigenteBloqueada();
            if ($j->estado !== 'cerrando') {
                throw ValidationException::withMessages(['efectivo_contado' => $j->estado === 'cerrada' ? 'La caja de hoy ya está cerrada.' : 'Primero iniciá el cierre (bloquea la caja mientras contás).']);
            }
            if ((int) $j->cierre_iniciado_por !== $u->id) {
                throw ValidationException::withMessages(['efectivo_contado' => 'El cierre lo inició '.self::quien($j->cierre_iniciado_por).': solo esa persona lo termina. Un socio puede desbloquearlo.']);
            }
            $conteo = self::contarEfectivo($d, 'efectivo_contado');
            ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $diferencia, 'motivo' => $motivo] = $conteo;
            $ajustes = ($d['ajustar'] ?? false) ? self::ajustar($conteo['cuentas'], 'Cierre de caja', $j, $motivo, $u) : [];
            $medios = self::cerrarMedios($j, $u->can('caja.supervisar') ? $d['medios'] ?? [] : [], $d['observaciones'] ?? null, $u);
            $j->update(['estado' => 'cerrada', 'cerrada_por' => $u->id, 'cerrada_at' => now(), 'efectivo_esperado' => $esperado, 'efectivo_contado' => $contado,
                'efectivo_diferencia' => $diferencia, 'cierre_observaciones' => $motivo, 'ajuste_movimiento_id' => $ajustes[0] ?? null]);
            self::evento($j, 'cierre', $u, $motivo, ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $diferencia, 'ajuste_movimiento_id' => $ajustes[0] ?? null,
                'cuentas' => $conteo['cuentas'], 'ajustes' => $ajustes, 'medios' => $medios]);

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
            // Con el día abierto, los ajustes del cierre que ya no rige se revierten (si alguien no los revirtió antes).
            $revertidos = $anterior['ajuste_movimiento_id'] === null ? []
                : self::revertirAjustes(self::ajustesDe($j, 'cierre') ?: [(int) $anterior['ajuste_movimiento_id']], "Cancelación del cierre: {$motivo}", $u);
            self::evento($j, (int) $anterior['cerrada_por'] === $u->id ? 'cierre_cancelado' : 'reapertura', $u, $motivo,
                ['cierre_anterior' => $anterior, 'ajuste_revertido_id' => $revertidos[0] ?? null, 'ajustes_revertidos' => $revertidos]);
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
     * Medios distintos del efectivo con saldo o con lo contado informado: conciliados si se contaron (una diferencia pide
     * el motivo del cierre, como en conciliarMedio), si no en borrador.
     *
     * @param  array<string, ?string>  $contados
     * @return list<array{medio: string, esperado: string, contado: ?string, estado: string}>
     */
    private static function cerrarMedios(JornadaCaja $j, array $contados, ?string $observaciones, User $u): array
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
            $diferencia = $contado === null ? null : Dinero::restar($contado, $esperado);
            $motivo = $diferencia === null || Dinero::comparar($diferencia, '0') === 0 ? null
                : self::motivoDiferencia($diferencia, $observaciones, 'observaciones', ' en '.MedioPago::nombre($medio));
            $datos = ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $diferencia, 'estado' => $contado === null ? 'borrador' : 'conciliado',
                'conciliado_at' => $contado === null ? null : now(), 'conciliado_por' => $contado === null ? null : $u->id, 'observaciones' => $motivo];
            JornadaCajaMedio::query()->updateOrCreate(['jornada_id' => $j->id, 'medio' => $medio], $datos);
            $res[] = ['medio' => $medio, 'esperado' => $esperado, 'contado' => $contado, 'estado' => $datos['estado']];
        }

        return $res;
    }

    /** La jornada con la que se trabaja (vigente()), bloqueada; si hoy todavía no tiene, la crea. */
    private static function vigenteBloqueada(): JornadaCaja
    {
        $hoy = self::hoy();
        if (($j = self::vigente(true)) !== null) {
            return $j;
        }
        // Dos pedidos a la vez: el índice único de fecha deja crear una sola.
        JornadaCaja::query()->insertOrIgnore(['fecha' => $hoy, 'estado' => 'abierta', 'created_at' => now(), 'updated_at' => now()]);

        return self::de($hoy, true) ?? throw new \RuntimeException('No se pudo crear la jornada de caja de hoy.');
    }

    /** Socio o Programador (caja.supervisar), o el autor de la acción si la jornada es de hoy. */
    private static function exigirAutor(JornadaCaja $j, ?int $autor, User $u): void
    {
        if ($u->can('caja.supervisar')) {
            return;
        }
        if ($autor !== null && (int) $autor === $u->id && ($j->fecha->format('Y-m-d') === self::hoy() || $j->id === self::vigente()?->id)) {
            return;
        }
        abort(403, $autor !== null && (int) $autor === $u->id
            ? 'Solo se cancela el mismo día. Pedile a un socio que lo haga.'
            : 'Solo quien lo hizo (el mismo día) o un socio lo puede cancelar.');
    }

    /**
     * Conteo del efectivo, cuenta por cuenta. `cuentas` trae lo contado por id; con una sola cuenta alcanza $campo. Si
     * alguna cuenta difiere pide el motivo, aunque el total coincida.
     *
     * @return array{esperado: string, contado: string, diferencia: string, motivo: ?string,
     *     cuentas: list<array{id: string, nombre: string, esperado: string, contado: string, diferencia: string}>}
     */
    private static function contarEfectivo(array $d, string $campo): array
    {
        $cuentas = self::cuentasEfectivo();
        $porCuenta = is_array($d['cuentas'] ?? null) ? $d['cuentas'] : [];
        $simple = $porCuenta === [];
        if ($simple && count($cuentas) > 1) {
            throw ValidationException::withMessages([$campo => 'Hay más de una cuenta de efectivo: contá cada una.']);
        }
        $filas = [];
        $esperado = $contado = '0.00';
        $distinta = '0.00';
        foreach ($cuentas as $c) {
            $valor = $simple ? self::contado($d[$campo] ?? null, $campo) : self::contado($porCuenta[$c['id']] ?? null, "cuentas.{$c['id']}");
            $diferencia = Dinero::restar($valor, $c['saldo']);
            $filas[] = ['id' => $c['id'], 'nombre' => $c['nombre'], 'esperado' => $c['saldo'], 'contado' => $valor, 'diferencia' => $diferencia];
            $esperado = Dinero::sumar($esperado, $c['saldo']);
            $contado = Dinero::sumar($contado, $valor);
            $distinta = Dinero::comparar($diferencia, '0') !== 0 && Dinero::comparar($distinta, '0') === 0 ? $diferencia : $distinta;
        }
        $total = Dinero::restar($contado, $esperado);

        return ['esperado' => $esperado, 'contado' => $contado, 'diferencia' => $total, 'cuentas' => $filas,
            'motivo' => self::motivoDiferencia(Dinero::comparar($total, '0') !== 0 ? $total : $distinta, $d['observaciones'] ?? null, 'observaciones')];
    }

    /**
     * Registra la diferencia de cada cuenta como ajuste de caja (sobrante o faltante), en esa cuenta.
     *
     * @param  list<array{id: string, nombre: string, esperado: string, contado: string, diferencia: string}>  $cuentas
     * @return list<int> ids de los movimientos
     */
    private static function ajustar(array $cuentas, string $titulo, JornadaCaja $j, ?string $motivo, User $u): array
    {
        $ids = [];
        foreach ($cuentas as $c) {
            if (Dinero::comparar($c['diferencia'], '0') === 0) {
                continue;
            }
            $positivo = Dinero::esPositivo($c['diferencia']);
            // El efectivo sin cuenta asignada se ajusta donde está; si todavía no hay nada, va a la cuenta que resuelva la caja.
            $ids[] = Tesoreria::ajuste(['sentido' => $positivo ? 1 : -1, 'importe' => $positivo ? $c['diferencia'] : Dinero::negar($c['diferencia']), 'medio' => self::EFECTIVO,
                'cuenta_financiera_id' => $c['id'] === 'sin' ? null : (int) $c['id'], 'sin_cuenta' => $c['id'] === 'sin' && Dinero::comparar($c['esperado'], '0') !== 0,
                'concepto' => $titulo.' del '.$j->fecha->format('d/m/Y').(count($cuentas) > 1 ? ": {$c['nombre']}" : ''), 'observaciones' => $motivo], $u)->id;
        }

        return $ids;
    }

    /** Último evento de una acción de la jornada (la apertura o el cierre que rigen). */
    public static function ultimoEvento(JornadaCaja $j, string $accion): ?JornadaCajaEvento
    {
        return JornadaCajaEvento::query()->where('jornada_id', $j->id)->where('accion', $accion)->orderByDesc('id')->first();
    }

    /** @return list<int> */
    private static function ajustesDe(JornadaCaja $j, string $accion): array
    {
        return array_map(intval(...), array_values(self::ultimoEvento($j, $accion)?->datos['ajustes'] ?? []));
    }

    /**
     * Revierte los ajustes que sigan vigentes.
     *
     * @param  list<int>  $ids
     * @return list<int> ids de las reversiones
     */
    private static function revertirAjustes(array $ids, string $motivo, User $u): array
    {
        return CajaMovimiento::query()->whereIn('id', $ids)->orderBy('id')->get()->reject(fn (CajaMovimiento $m) => $m->reversion()->exists())
            ->map(fn (CajaMovimiento $m) => Caja::revertir($m, $motivo, $u)->id)->values()->all();
    }

    /** Acciones de la jornada que se muestran en Finanzas › Caja. */
    private const REGISTRO = ['apertura', 'apertura_anulada', 'cierre', 'cierre_cancelado', 'desbloqueo', 'reapertura'];

    /**
     * Aperturas y cierres (y sus cancelaciones) de las jornadas de un período, los últimos primero.
     *
     * @return list<array<string, mixed>>
     */
    public static function registro(string $desde, string $hasta): array
    {
        if (! EtapaBCaja::migrada()) {
            return [];
        }
        $jornadas = JornadaCaja::query()->whereDate('fecha', '>=', $desde)->whereDate('fecha', '<=', $hasta)->get(['id', 'fecha'])->keyBy('id');

        return JornadaCajaEvento::query()->with('usuario:id,name')->whereIn('jornada_id', $jornadas->keys())->whereIn('accion', self::REGISTRO)
            ->orderByDesc('id')->limit(60)->get()->map(fn (JornadaCajaEvento $e) => [
                'id' => $e->id, 'accion' => $e->accion, 'texto' => JornadaCajaEvento::ACCIONES[$e->accion], 'jornada' => $jornadas[$e->jornada_id]->fecha->format('d/m/Y'),
                'fecha' => $e->created_at->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'usuario' => $e->usuario?->name, 'motivo' => $e->motivo,
                'esperado' => $e->datos['esperado'] ?? null, 'contado' => $e->datos['contado'] ?? null, 'diferencia' => $e->datos['diferencia'] ?? null,
                'cuentas' => $e->datos['cuentas'] ?? [],
                'ajustes' => count($e->datos['ajustes'] ?? array_filter([$e->datos['ajuste_movimiento_id'] ?? null])),
            ])->values()->all();
    }

    private static function contado(mixed $valor, string $campo): string
    {
        $contado = Dinero::desdeEntrada($valor === null ? null : (string) $valor);
        if ($contado === null || Dinero::comparar($contado, '0') < 0) {
            throw ValidationException::withMessages([$campo => 'Escribí lo contado (cero o más).']);
        }

        return $contado;
    }

    private static function motivoDiferencia(string $diferencia, ?string $observaciones, string $campo, string $donde = ''): ?string
    {
        $motivo = trim((string) $observaciones);
        if (Dinero::comparar($diferencia, '0') !== 0 && mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages([$campo => 'Hay una diferencia de '.Dinero::formatear($diferencia).$donde.': explicá el motivo.']);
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
