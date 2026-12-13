<?php

namespace App\Support\Finanzas;

use App\Models\Ajuste;
use App\Models\Asiento;
use App\Models\AsientoLinea;
use App\Models\ContabilidadInicio;
use App\Models\CuentaContable;
use App\Models\PeriodoContable;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa0Contable;
use App\Support\Finanzas\Contabilizadores\ContabilizadorCaja;
use App\Support\Finanzas\Contabilizadores\ContabilizadorCuentaCorriente;
use App\Support\Finanzas\Contabilizadores\ContabilizadorOrdenes;
use App\Support\Finanzas\Contabilizadores\ContabilizadorProveedores;
use App\Support\Finanzas\Contabilizadores\ContabilizadorVentas;
use App\Support\Finanzas\Contabilizadores\ContextoSincronizacion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Contabilidad de gestión por partida doble (etapa 19E).
 *
 * - Cada asiento tiene número correlativo, fecha, período (AAAA-MM) y líneas al debe o al
 *   haber; la suma del debe es igual a la del haber. No se modifica ni se borra: se corrige
 *   con un asiento de reversión (una sola vez por asiento).
 * - En un período cerrado no se registran asientos.
 * - Asientos automáticos (sincronizar): salen de ventas, devoluciones, entregas de órdenes,
 *   movimientos de caja, gastos y compras a proveedores. Cada uno tiene una clave de origen
 *   única («venta:12», «caja:40»…), así que sincronizar dos veces no duplica nada.
 *
 * Criterios (de gestión, simples y explícitos; NO son criterios fiscales):
 * - La venta se reconoce al registrarse (Clientes contra Ventas) y el servicio al entregar
 *   la orden (Clientes contra Servicios de reparación). Los cobros cancelan Clientes; un cobro
 *   anterior a la entrega deja Clientes con saldo acreedor (anticipo).
 * - El costo de lo vendido o usado se registra solo si la línea tiene costo guardado.
 * - Los cargos, créditos y ajustes manuales de cuenta corriente no generan asiento (no son
 *   ventas ni cobros): por eso Clientes puede no coincidir con la suma de las cuentas corrientes.
 */
final class Contabilidad
{
    /** medio de pago => clave de la cuenta de caja */
    public const CUENTAS_MEDIO = ['efectivo' => 'caja_efectivo', 'transferencia' => 'caja_transferencia', 'tarjeta' => 'caja_tarjeta'];

    private static array $cuentas = [];

    public static function cuenta(string $clave): int
    {
        return self::$cuentas[$clave] ??= (int) (CuentaContable::query()->where('clave', $clave)->value('id')
            ?? throw new \RuntimeException("Falta la cuenta contable de sistema «{$clave}»."));
    }

    public static function cuentaMedio(?string $medio): int
    {
        return self::cuenta(self::CUENTAS_MEDIO[$medio] ?? 'caja_otros');
    }

    public static function olvidarCuentas(): void
    {
        self::$cuentas = [];
    }

    /**
     * Etapa 21.9: contrapartida de los cargos y ajustes cargados a mano en la cuenta
     * corriente (sin operación de origen). Es una decisión del negocio: mientras no se elija
     * (null), siguen sin asiento, como hasta ahora, y la conciliación los muestra aparte.
     * Se guarda el CÓDIGO de la cuenta (no el id) para que valga igual en la base real y en
     * la demo. Solo se aceptan cuentas imputables y activas de resultado (ingreso o egreso).
     */
    public static function cuentaCargosManuales(): ?int
    {
        $codigo = ((array) Ajuste::leer('contabilidad', []))['cuenta_cargos_manuales'] ?? null;
        if (! is_string($codigo) || $codigo === '') {
            return null;
        }
        $id = CuentaContable::query()->where('codigo', $codigo)->where('imputable', true)->where('activa', true)->value('id');

        return $id === null ? null : (int) $id;
    }

    public static function guardarCuentaCargosManuales(?string $codigo, User $usuario): void
    {
        $actual = (array) Ajuste::leer('contabilidad', []);
        Ajuste::guardar('contabilidad', ['cuenta_cargos_manuales' => $codigo ?: null] + $actual, $usuario);
    }

    public static function periodoCerrado(string $periodo): bool
    {
        return PeriodoContable::query()->where('periodo', $periodo)->where('estado', 'cerrado')->exists();
    }

    // ------------------------------------------------------------------ Inicio de la contabilidad

    /** @var array<string, ?string> */
    private static array $inicio = [];

    /**
     * Fecha (Y-m-d) desde la que rige la contabilidad de esta base, o null si todavía no se
     * fijó (en ese caso nada queda «no contabilizado»). Lo anterior se conserva en sus tablas,
     * pero no se asienta, no figura en los libros y no cuenta como pendiente.
     */
    public static function fechaInicio(): ?string
    {
        if (! Etapa0Contable::migrada()) {
            return null;
        }
        $clave = DB::getDefaultConnection().'|'.DB::connection()->getDatabaseName();
        if (! array_key_exists($clave, self::$inicio)) {
            $fecha = ContabilidadInicio::query()->value('fecha');
            self::$inicio[$clave] = $fecha === null ? null : substr((string) $fecha, 0, 10);
        }

        return self::$inicio[$clave];
    }

    public static function anteriorAlInicio(string $fecha): bool
    {
        $inicio = self::fechaInicio();

        return $inicio !== null && substr($fecha, 0, 10) < $inicio;
    }

    /** El desde de una consulta de libros, sin ir antes del inicio de la contabilidad. */
    public static function desdeEfectivo(string $desde): string
    {
        $inicio = self::fechaInicio();

        return $inicio !== null && $desde < $inicio ? $inicio : $desde;
    }

    public static function olvidarInicio(): void
    {
        self::$inicio = [];
    }

    /**
     * Fija la fecha de inicio de la contabilidad (una sola vez, no se modifica). No genera el
     * asiento de apertura con los saldos iniciales: ese es el hito de puesta en marcha.
     */
    public static function fijarInicio(string $fecha, User $usuario, ?string $observaciones = null): ContabilidadInicio
    {
        if (! Etapa0Contable::migrada()) {
            throw ValidationException::withMessages(['fecha' => 'Esta base todavía no tiene la actualización de la contabilidad (plan maestro, etapa 0).']);
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            throw ValidationException::withMessages(['fecha' => 'La fecha de inicio no es válida (AAAA-MM-DD).']);
        }

        return DB::transaction(function () use ($fecha, $usuario, $observaciones) {
            if (ContabilidadInicio::query()->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['fecha' => 'La contabilidad ya tiene fecha de inicio: no se modifica.']);
            }
            $i = ContabilidadInicio::create(['fecha' => $fecha, 'fijado_por' => $usuario->id, 'observaciones' => $observaciones]);
            self::olvidarInicio();
            RegistroActividad::registrar('sistema', 'contabilidad_inicio_fijado', 'advertencia', "Inicio de la contabilidad fijado al {$fecha}", [
                'descripcion' => $observaciones, 'usuario' => $usuario, 'solo_admin' => true,
            ]);

            return $i;
        });
    }

    /**
     * Qué quedaría «no contabilizado» si el inicio fuera «$fecha»: asientos existentes y
     * operaciones anteriores. Solo lectura (sirve para simular antes de fijarlo).
     *
     * @return array{asientos: int, ventas: int, entregas: int, caja: int, cuenta_corriente: int, periodos_cerrados: list<string>}
     */
    public static function impactoDeInicio(string $fecha): array
    {
        $local = $fecha.' 00:00:00';
        $utc = Carbon::parse($fecha, CuentaCorriente::ZONA)->utc()->format('Y-m-d H:i:s');

        return [
            'asientos' => DB::table('asientos')->where('fecha', '<', $fecha)->count(),
            'ventas' => DB::table('ventas')->where('fecha', '<', $local)->count(),
            'entregas' => DB::table('orden_entregas')->where('fecha', '<', $utc)->count(),
            'caja' => DB::table('caja_movimientos')->where('fecha', '<', $local)->count(),
            'cuenta_corriente' => DB::table('cliente_movimientos')->whereNull('origen_type')->where('fecha', '<', $local)->count(),
            'periodos_cerrados' => array_values(array_map('strval', DB::table('periodos_contables')->where('estado', 'cerrado')->where('periodo', '<', substr($fecha, 0, 7))->orderBy('periodo')->pluck('periodo')->all())),
        ];
    }

    // ------------------------------------------------------------------ Asientos

    /**
     * Registra un asiento. Además de «diario» y «linea_negocio» (etapa 0), que se completan
     * solos desde el origen, cada línea puede traer su línea de negocio en el 5.º elemento.
     *
     * @param  list<array{0: int, 1: string, 2: string, 3?: ?string, 4?: ?string}>  $lineas  [cuenta_id, debe, haber, detalle, linea_negocio]
     */
    public static function registrar(array $lineas, string $fecha, string $descripcion, string $tipo, ?User $usuario, ?string $origenClave = null, ?int $revierteId = null): Asiento
    {
        $periodo = substr($fecha, 0, 7);
        if (self::anteriorAlInicio($fecha)) {
            throw ValidationException::withMessages(['fecha' => 'La fecha es anterior al inicio de la contabilidad ('.self::fechaInicio().'): no se registran asientos.']);
        }
        if (self::periodoCerrado($periodo)) {
            throw ValidationException::withMessages(['fecha' => "El período {$periodo} está cerrado: no se registran asientos."]);
        }
        $debe = $haber = '0.00';
        $limpias = [];
        foreach ($lineas as $i => $l) {
            $d = Dinero::normalizar((string) ($l[1] ?? '0'));
            $h = Dinero::normalizar((string) ($l[2] ?? '0'));
            if (Dinero::comparar($d, '0') < 0 || Dinero::comparar($h, '0') < 0 || (Dinero::esPositivo($d) && Dinero::esPositivo($h))) {
                throw ValidationException::withMessages(["lineas.{$i}" => 'Cada línea va al debe o al haber, con un importe positivo.']);
            }
            if (! Dinero::esPositivo($d) && ! Dinero::esPositivo($h)) {
                continue;
            }
            $limpias[] = [(int) $l[0], $d, $h, isset($l[3]) ? mb_substr((string) $l[3], 0, 255) : null, $l[4] ?? null];
            $debe = Dinero::sumar($debe, $d);
            $haber = Dinero::sumar($haber, $h);
        }
        if (count($limpias) < 2 || Dinero::comparar($debe, $haber) !== 0 || ! Dinero::esPositivo($debe)) {
            throw ValidationException::withMessages(['lineas' => 'El asiento necesita al menos dos líneas y el debe igual al haber.']);
        }
        $cuentas = CuentaContable::query()->whereIn('id', array_column($limpias, 0))->where('imputable', true)->where('activa', true)->pluck('id')->flip();
        foreach ($limpias as $i => $l) {
            if (! isset($cuentas[$l[0]])) {
                throw ValidationException::withMessages(["lineas.{$i}" => 'Usá cuentas imputables y activas.']);
            }
        }

        return DB::transaction(function () use ($limpias, $fecha, $periodo, $descripcion, $tipo, $usuario, $origenClave, $revierteId, $debe) {
            if ($origenClave !== null && ($existente = Asiento::query()->where('origen_clave', $origenClave)->first())) {
                return $existente;
            }
            // Etapa 0: diario y línea de negocio, solo si la base ya tiene esas columnas. Una
            // reversión conserva el diario y las líneas del asiento que revierte.
            $dimensiones = Etapa0Contable::migrada();
            $original = null;
            if ($dimensiones && $revierteId !== null) {
                $original = Asiento::query()->find($revierteId);
            }
            $origenDeDiario = ($original instanceof Asiento ? $original->origen_clave : null) ?? $origenClave;
            $datos = [
                'numero' => self::siguienteNumero(), 'fecha' => $fecha, 'periodo' => $periodo, 'descripcion' => mb_substr($descripcion, 0, 255),
                'tipo' => $tipo, 'origen_clave' => $origenClave, 'revierte_id' => $revierteId, 'user_id' => $usuario?->id, 'total' => $debe, 'created_at' => now(),
            ];
            if ($dimensiones) {
                $datos['diario'] = ($original instanceof Asiento ? $original->diario : null) ?? Diarios::de($origenDeDiario);
            }
            $a = Asiento::create($datos);
            foreach ($limpias as [$cuenta, $d, $h, $detalle, $linea]) {
                $fila = ['asiento_id' => $a->id, 'cuenta_id' => $cuenta, 'debe' => $d, 'haber' => $h, 'detalle' => $detalle];
                if ($dimensiones) {
                    $fila['linea_negocio'] = $linea ?? Diarios::lineaNegocio($origenDeDiario);
                }
                AsientoLinea::create($fila);
            }

            return $a;
        });
    }

    /** Asiento de reversión (las mismas líneas, debe y haber invertidos). */
    public static function revertir(Asiento $original, string $motivo, ?User $usuario, ?string $fecha = null, ?string $origenClave = null): Asiento
    {
        return DB::transaction(function () use ($original, $motivo, $usuario, $fecha, $origenClave) {
            $original = Asiento::query()->lockForUpdate()->findOrFail($original->id);
            if ($original->tipo === 'reversion') {
                throw ValidationException::withMessages(['motivo' => 'Una reversión no se revierte: registrá un asiento nuevo.']);
            }
            if (Asiento::query()->where('revierte_id', $original->id)->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Este asiento ya fue revertido.']);
            }
            if (self::anteriorAlInicio(substr((string) $original->getRawOriginal('fecha'), 0, 10))) {
                throw ValidationException::withMessages(['motivo' => 'El asiento es anterior al inicio de la contabilidad: no figura en los libros y no se revierte.']);
            }
            $lineas = $original->lineas()->get()->map(fn (AsientoLinea $l) => [$l->cuenta_id, (string) $l->getRawOriginal('haber'), (string) $l->getRawOriginal('debe'), $l->detalle, $l->getAttribute('linea_negocio')])->all();

            return self::registrar($lineas, $fecha ?? now(CuentaCorriente::ZONA)->format('Y-m-d'),
                "Reversión del asiento N.º {$original->numero}: ".trim($motivo), 'reversion', $usuario, $origenClave, $original->id);
        });
    }

    public static function cerrarPeriodo(string $periodo, User $usuario, ?string $observaciones = null): PeriodoContable
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $periodo)) {
            throw ValidationException::withMessages(['periodo' => 'Período inválido.']);
        }
        if ($periodo >= now(CuentaCorriente::ZONA)->format('Y-m')) {
            throw ValidationException::withMessages(['periodo' => 'Solo se cierran meses terminados.']);
        }
        self::sincronizar($usuario, $periodo);

        return DB::transaction(function () use ($periodo, $usuario, $observaciones) {
            $p = PeriodoContable::query()->lockForUpdate()->firstOrCreate(['periodo' => $periodo], ['estado' => 'abierto']);
            if ($p->estado === 'cerrado') {
                throw ValidationException::withMessages(['periodo' => 'El período ya estaba cerrado.']);
            }
            $p->forceFill(['estado' => 'cerrado', 'cerrado_por' => $usuario->id, 'cerrado_at' => now(), 'observaciones' => $observaciones])->save();
            RegistroActividad::registrar('sistema', 'periodo_cerrado', 'info', "Período contable {$periodo} cerrado", ['usuario' => $usuario, 'solo_admin' => true]);

            return $p;
        });
    }

    public static function reabrirPeriodo(string $periodo, User $usuario, string $motivo): void
    {
        if (mb_strlen(trim($motivo)) < 10) {
            throw ValidationException::withMessages(['motivo' => 'Reabrir un período necesita un motivo (al menos 10 caracteres).']);
        }
        $p = PeriodoContable::query()->where('periodo', $periodo)->where('estado', 'cerrado')->first()
            ?? throw ValidationException::withMessages(['periodo' => 'El período no está cerrado.']);
        $p->forceFill(['estado' => 'abierto', 'observaciones' => trim(($p->observaciones ?? '')."\nReabierto: ".trim($motivo))])->save();
        RegistroActividad::registrar('sistema', 'periodo_reabierto', 'advertencia', "Período contable {$periodo} reabierto", [
            'descripcion' => trim($motivo), 'usuario' => $usuario, 'solo_admin' => true,
        ]);
    }

    // ------------------------------------------------------------------ Asientos automáticos

    /**
     * Operaciones (ventas, entregas y movimientos de caja) que todavía no tienen su asiento
     * automático. Las que caen en un período cerrado quedan contadas (no se pueden asentar).
     * Las de importe cero (por ejemplo, una entrega sin reparación) no llevan asiento: no cuentan.
     */
    public static function pendientesDeSincronizar(): int
    {
        $sin = fn (string $tabla, string $prefijo) => DB::table($tabla)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('asientos')
            ->whereRaw("asientos.origen_clave = '{$prefijo}:' || {$tabla}.id"));
        // Lo anterior al inicio de la contabilidad queda «no contabilizado»: no cuenta como pendiente.
        // Las fechas de ventas, caja y cuenta corriente están en hora de Argentina; las de las entregas, en UTC.
        $inicio = self::fechaInicio();
        $desdeLocal = fn ($q) => $inicio === null ? $q : $q->where('fecha', '>=', $inicio.' 00:00:00');
        $desdeUtc = fn ($q) => $inicio === null ? $q : $q->where('fecha', '>=', Carbon::parse($inicio, CuentaCorriente::ZONA)->utc()->format('Y-m-d H:i:s'));

        return $desdeLocal($sin('ventas', 'venta'))->where('total', '>', 0)->count()
            + $desdeUtc($sin('orden_entregas', 'entrega'))->where('importe_final', '>', 0)->count()
            + $desdeLocal($sin('caja_movimientos', 'caja'))->whereNotIn('tipo', ['transferencia', 'acreditacion', 'apertura', 'reversion'])->where('importe', '>', 0)->count()
            + (self::cuentaCargosManuales() === null ? 0
                : $desdeLocal($sin('cliente_movimientos', 'cc_manual'))->whereNull('origen_type')->whereIn('tipo', ['cargo', 'ajuste'])->count());
    }

    /**
     * Etapa 21.5: se llama DESPUÉS de una operación confirmada (middleware
     * SincronizarContabilidad), desde el botón «Sincronizar» o desde el comando
     * contabilidad:sincronizar. Nunca desde una pantalla de consulta.
     *
     * Sincroniza con un candado por base: si otro proceso ya está sincronizando, no se
     * espera (devuelve null). Un choque con el índice único de origen_clave significa que
     * el asiento lo creó otro proceso al mismo tiempo: queda uno solo, no es un error.
     *
     * @return array{creados: int, en_periodo_cerrado: int}|null
     */
    public static function sincronizarConCandado(?User $usuario = null): ?array
    {
        $r = Cache::lock('contabilidad-sincronizar:'.DB::connection()->getDatabaseName(), 120)->get(function () use ($usuario) {
            try {
                $r = self::sincronizar($usuario);
            } catch (UniqueConstraintViolationException) {
                return ['creados' => 0, 'en_periodo_cerrado' => 0];
            } catch (Throwable $e) {
                self::registrarFallo($e);
                throw $e;
            }
            Cache::forget(self::claveFallo());

            return $r;
        });

        return is_array($r) ? $r : null;
    }

    /**
     * Etapa 21.5: el último fallo de sincronización de esta base (real o demo) queda a la
     * vista en Contabilidad e Informes hasta que una sincronización termine bien. Además
     * se informa en el log (report()) desde quien llamó.
     *
     * @return array{mensaje: string, fecha: string}|null
     */
    public static function ultimoFallo(): ?array
    {
        $f = Cache::get(self::claveFallo());

        return is_array($f) ? $f : null;
    }

    public static function registrarFallo(Throwable $e): void
    {
        try {
            Cache::forever(self::claveFallo(), ['mensaje' => mb_substr($e->getMessage(), 0, 300),
                'fecha' => now(CuentaCorriente::ZONA)->format('d/m/Y H:i')]);
        } catch (Throwable) {
            // Si ni la caché responde, queda el log.
        }
    }

    private static function claveFallo(): string
    {
        return 'contabilidad-fallo:'.DB::connection()->getDatabaseName();
    }

    /**
     * Genera los asientos automáticos que falten (idempotente). Cada origen tiene su
     * contabilizador (App\Support\Finanzas\Contabilizadores); el orden de las pasadas fija
     * el orden de los números de asiento, así que no se cambia sin necesidad.
     *
     * @return array{creados: int, en_periodo_cerrado: int}
     */
    public static function sincronizar(?User $usuario = null, ?string $soloPeriodo = null): array
    {
        $contexto = new ContextoSincronizacion($usuario, $soloPeriodo);
        foreach ([ContabilizadorVentas::class, ContabilizadorOrdenes::class, ContabilizadorProveedores::class, ContabilizadorCaja::class, ContabilizadorCuentaCorriente::class] as $contabilizador) {
            $contabilizador::ejecutar($contexto);
        }

        return $contexto->res;
    }

    // ------------------------------------------------------------------ Consultas

    /**
     * Sumas y saldos por cuenta en un rango de fechas (Y-m-d). El saldo se expresa en el
     * sentido natural de la cuenta (deudor para activo/egreso, acreedor para el resto).
     *
     * @return list<array<string, mixed>>
     */
    public static function sumasYSaldos(string $desde, string $hasta, bool $sinCierres = false): array
    {
        $desde = self::desdeEfectivo($desde); // lo anterior al inicio de la contabilidad no figura en los libros
        $mov = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->whereBetween('a.fecha', [$desde, $hasta.' 23:59:59'])->when($sinCierres, fn ($q) => $q->where('a.tipo', '!=', 'cierre'))
            ->selectRaw('l.cuenta_id, SUM(l.debe) AS debe, SUM(l.haber) AS haber')->groupBy('l.cuenta_id')->get()->keyBy('cuenta_id');

        return CuentaContable::query()->orderBy('codigo')->get()->filter(fn ($c) => $c->imputable && isset($mov[$c->id]))
            ->map(function (CuentaContable $c) use ($mov) {
                $d = Dinero::normalizar((string) $mov[$c->id]->debe);
                $h = Dinero::normalizar((string) $mov[$c->id]->haber);

                return ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'tipo' => $c->tipo, 'debe' => $d, 'haber' => $h,
                    'saldo' => CuentaContable::deudora($c->tipo) ? Dinero::restar($d, $h) : Dinero::restar($h, $d)];
            })->values()->all();
    }

    /** @return array{cuenta: array<string, mixed>, anterior: string, lineas: list<array<string, mixed>>, final: string, recortado: bool} */
    public static function mayor(int $cuentaId, string $desde, string $hasta, int $limite = 500): array
    {
        $c = CuentaContable::query()->findOrFail($cuentaId);
        $signo = fn (string $d, string $h) => CuentaContable::deudora($c->tipo) ? Dinero::restar($d, $h) : Dinero::restar($h, $d);
        $inicio = self::fechaInicio(); // lo anterior al inicio de la contabilidad no figura en los libros
        $desde = self::desdeEfectivo($desde);
        $prev = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->where('l.cuenta_id', $c->id)->where('a.fecha', '<', $desde)
            ->when($inicio !== null, fn ($q) => $q->where('a.fecha', '>=', $inicio))
            ->selectRaw('COALESCE(SUM(l.debe), 0) AS d, COALESCE(SUM(l.haber), 0) AS h')->first();
        $saldo = $signo(Dinero::normalizar((string) $prev->d), Dinero::normalizar((string) $prev->h));
        $anterior = $saldo;
        $filas = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->where('l.cuenta_id', $c->id)
            ->whereBetween('a.fecha', [$desde, $hasta.' 23:59:59'])->orderBy('a.fecha')->orderBy('a.numero')->orderBy('l.id')->limit($limite + 1)
            ->get(['a.id AS asiento_id', 'a.numero', 'a.fecha', 'a.descripcion', 'l.debe', 'l.haber', 'l.detalle']);
        $lineas = [];
        foreach ($filas->take($limite) as $f) {
            $d = Dinero::normalizar((string) $f->debe);
            $h = Dinero::normalizar((string) $f->haber);
            $saldo = Dinero::sumar($saldo, $signo($d, $h));
            $lineas[] = ['asiento_id' => $f->asiento_id, 'numero' => (int) $f->numero, 'fecha' => Carbon::parse($f->fecha)->format('d/m/Y'),
                'descripcion' => $f->detalle ?: $f->descripcion, 'debe' => $d, 'haber' => $h, 'saldo' => $saldo];
        }

        return ['cuenta' => ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'tipo' => $c->tipo], 'anterior' => $anterior,
            'lineas' => $lineas, 'final' => $saldo, 'recortado' => $filas->count() > $limite];
    }

    /**
     * Estado de resultados del rango: ingresos, costo, resultado bruto, gastos y resultado neto.
     *
     * @return array<string, mixed>
     */
    public static function resultado(string $desde, string $hasta): array
    {
        // El asiento de cierre de ejercicio no es resultado del período: se deja afuera.
        $s = collect(self::sumasYSaldos($desde, $hasta, true));
        $suma = fn ($filas) => $filas->reduce(fn ($a, $f) => Dinero::sumar($a, $f['saldo']), '0.00');
        $ingresos = $s->where('tipo', 'ingreso');
        $costos = $s->where('tipo', 'egreso')->filter(fn ($f) => str_starts_with($f['codigo'], '5.1.'));
        $gastos = $s->where('tipo', 'egreso')->reject(fn ($f) => str_starts_with($f['codigo'], '5.1.'));
        $ventas = $suma($ingresos->filter(fn ($f) => str_starts_with($f['codigo'], '4.1.')));
        $otros = $suma($ingresos->reject(fn ($f) => str_starts_with($f['codigo'], '4.1.')));
        $bruto = Dinero::restar($ventas, $suma($costos));

        return [
            'ingresos_operativos' => $ventas, 'costos' => $suma($costos), 'resultado_bruto' => $bruto,
            'otros_ingresos' => $otros, 'gastos' => $suma($gastos), 'resultado_neto' => Dinero::restar(Dinero::sumar($bruto, $otros), $suma($gastos)),
            'detalle' => $s->whereIn('tipo', ['ingreso', 'egreso'])->values()->all(),
        ];
    }

    private static function siguienteNumero(): int
    {
        $fila = DB::table('numeradores')->where('clave', 'asiento')->lockForUpdate()->first();
        if ($fila === null) {
            DB::table('numeradores')->insert(['clave' => 'asiento', 'ultimo' => (int) DB::table('asientos')->max('numero'), 'created_at' => now(), 'updated_at' => now()]);
            $fila = DB::table('numeradores')->where('clave', 'asiento')->lockForUpdate()->first();
        }
        $n = (int) $fila->ultimo + 1;
        DB::table('numeradores')->where('clave', 'asiento')->update(['ultimo' => $n, 'updated_at' => now()]);

        return $n;
    }
}
