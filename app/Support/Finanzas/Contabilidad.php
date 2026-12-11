<?php

namespace App\Support\Finanzas;

use App\Models\Ajuste;
use App\Models\Asiento;
use App\Models\AsientoLinea;
use App\Models\CuentaContable;
use App\Models\PeriodoContable;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa22;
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

    /**
     * @param  list<array{0: int, 1: string, 2: string, 3?: ?string}>  $lineas  [cuenta_id, debe, haber, detalle]
     */
    public static function registrar(array $lineas, string $fecha, string $descripcion, string $tipo, ?User $usuario, ?string $origenClave = null, ?int $revierteId = null): Asiento
    {
        $periodo = substr($fecha, 0, 7);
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
            $limpias[] = [(int) $l[0], $d, $h, isset($l[3]) ? mb_substr((string) $l[3], 0, 255) : null];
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
            $a = Asiento::create([
                'numero' => self::siguienteNumero(), 'fecha' => $fecha, 'periodo' => $periodo, 'descripcion' => mb_substr($descripcion, 0, 255),
                'tipo' => $tipo, 'origen_clave' => $origenClave, 'revierte_id' => $revierteId, 'user_id' => $usuario?->id, 'total' => $debe, 'created_at' => now(),
            ]);
            foreach ($limpias as [$cuenta, $d, $h, $detalle]) {
                AsientoLinea::create(['asiento_id' => $a->id, 'cuenta_id' => $cuenta, 'debe' => $d, 'haber' => $h, 'detalle' => $detalle]);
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
            $lineas = $original->lineas()->get()->map(fn (AsientoLinea $l) => [$l->cuenta_id, (string) $l->getRawOriginal('haber'), (string) $l->getRawOriginal('debe'), $l->detalle])->all();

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

        return $sin('ventas', 'venta')->where('total', '>', 0)->count()
            + $sin('orden_entregas', 'entrega')->where('importe_final', '>', 0)->count()
            + $sin('caja_movimientos', 'caja')->whereNotIn('tipo', ['transferencia', 'reversion'])->where('importe', '>', 0)->count()
            + (self::cuentaCargosManuales() === null ? 0
                : $sin('cliente_movimientos', 'cc_manual')->whereNull('origen_type')->whereIn('tipo', ['cargo', 'ajuste'])->count());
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
     * Genera los asientos automáticos que falten (idempotente).
     *
     * @return array{creados: int, en_periodo_cerrado: int}
     */
    public static function sincronizar(?User $usuario = null, ?string $soloPeriodo = null): array
    {
        $hechos = Asiento::query()->whereNotNull('origen_clave')->pluck('origen_clave')->flip()->all();
        $res = ['creados' => 0, 'en_periodo_cerrado' => 0];
        $crear = function (string $clave, string $fecha, string $desc, array $lineas, ?int $revierte = null) use (&$hechos, &$res, $usuario, $soloPeriodo) {
            if (isset($hechos[$clave]) || ($soloPeriodo !== null && substr($fecha, 0, 7) > $soloPeriodo)) {
                return;
            }
            if (self::periodoCerrado(substr($fecha, 0, 7))) {
                $res['en_periodo_cerrado']++;

                return;
            }
            $lineas = array_values(array_filter($lineas, fn ($l) => Dinero::esPositivo(Dinero::normalizar((string) $l[1])) || Dinero::esPositivo(Dinero::normalizar((string) $l[2]))));
            if (count($lineas) < 2) {
                $hechos[$clave] = true;

                return;
            }
            self::registrar($lineas, $fecha, $desc, $revierte ? 'reversion' : 'automatico', $usuario, $clave, $revierte);
            $hechos[$clave] = true;
            $res['creados']++;
        };
        $deUtc = fn ($v) => Carbon::parse($v, 'UTC')->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d');
        $dia = fn ($v) => substr((string) $v, 0, 10);

        $etapa22 = Etapa22::migrada();
        // MODO AVATAR: diferencias de importe de cada venta («avatar_venta:{venta}:{azar}»).
        $corregidas = collect(array_keys($hechos))->filter(fn ($k) => str_starts_with((string) $k, 'avatar_venta:'))->groupBy(fn ($k) => (int) explode(':', $k)[1]);
        // Ventas, su costo y su anulación.
        foreach (DB::table('ventas')->orderBy('id')->get(['id', 'numero', 'fecha', 'total', 'estado', 'anulada_at']) as $v) {
            $total = Dinero::normalizar((string) $v->total);
            $crear("venta:{$v->id}", $dia($v->fecha), "Venta {$v->numero}", [[self::cuenta('clientes'), $total, '0'], [self::cuenta('ventas'), '0', $total]]);
            $costo = isset($hechos["cmv_venta:{$v->id}"]) ? '0' : self::costoLineas(DB::table('venta_detalles')->where('venta_id', $v->id)->get(['cantidad', 'costo_unitario']));
            $crear("cmv_venta:{$v->id}", $dia($v->fecha), "Costo de la venta {$v->numero}", [[self::cuenta('cmv'), $costo, '0'], [self::cuenta('mercaderias'), '0', $costo]]);
            if ($v->estado === 'anulada') {
                $fechaAn = $v->anulada_at ? $deUtc($v->anulada_at) : $dia($v->fecha);
                foreach (["venta:{$v->id}" => "venta_anulada:{$v->id}", "cmv_venta:{$v->id}" => "cmv_anulada:{$v->id}"] as $orig => $clave) {
                    if (isset($hechos[$clave])) {
                        continue;
                    }
                    $o = Asiento::query()->where('origen_clave', $orig)->first();
                    if ($o && ! self::periodoCerrado(substr($fechaAn, 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                        self::revertir($o, "Venta {$v->numero} anulada", $usuario, $fechaAn, $clave);
                        $hechos[$clave] = true;
                        $res['creados']++;
                    }
                }
                // MODO AVATAR: también las diferencias de importe que se le corrigieron.
                foreach ($corregidas[$v->id] ?? [] as $orig) {
                    $clave = str_replace('avatar_venta:', 'avatar_venta_anulada:', $orig);
                    if (isset($hechos[$clave])) {
                        continue;
                    }
                    $o = Asiento::query()->where('origen_clave', $orig)->first();
                    if ($o && ! self::periodoCerrado(substr($fechaAn, 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                        self::revertir($o, "Venta {$v->numero} anulada", $usuario, $fechaAn, $clave);
                        $hechos[$clave] = true;
                        $res['creados']++;
                    }
                }
            }
        }

        // Devoluciones de ventas (valor devuelto y costo que vuelve a mercaderías).
        foreach (DB::table('venta_devoluciones as d')->join('ventas as v', 'v.id', '=', 'd.venta_id')->orderBy('d.id')
            ->get(['d.id', 'd.importe', 'd.created_at', 'v.numero', 'v.estado']) as $d) {
            $imp = Dinero::normalizar((string) $d->importe);
            $crear("venta_devolucion:{$d->id}", $deUtc($d->created_at), "Devolución de la venta {$d->numero}", [[self::cuenta('ventas'), $imp, '0'], [self::cuenta('clientes'), '0', $imp]]);
            // Etapa 22: solo vuelve a mercaderías el costo de lo que entró al stock (antes se revertía
            // también lo separado para revisión; esas líneas viejas se corrigen abajo, con trazabilidad).
            $costo = isset($hechos["cmv_devolucion:{$d->id}"]) ? '0' : self::costoLineas(DB::table('venta_devolucion_detalles as dd')->join('venta_detalles as vd', 'vd.id', '=', 'dd.venta_detalle_id')
                ->where('dd.devolucion_id', $d->id)->when($etapa22, fn ($q) => $q->where('dd.destino', 'stock'))->get(['dd.cantidad', 'vd.costo_unitario']));
            $crear("cmv_devolucion:{$d->id}", $deUtc($d->created_at), "Costo devuelto de la venta {$d->numero}", [[self::cuenta('mercaderias'), $costo, '0'], [self::cuenta('cmv'), '0', $costo]]);
        }
        if ($etapa22) {
            // Ítems separados que después se aceptaron para stock: su costo vuelve a mercaderías al resolverlos.
            // Ítems viejos cuyo costo ya se había revertido y luego se descartaron: corrección (vuelve al costo).
            foreach (DB::table('venta_devolucion_detalles as dd')->join('venta_detalles as vd', 'vd.id', '=', 'dd.venta_detalle_id')
                ->join('venta_devoluciones as d', 'd.id', '=', 'dd.devolucion_id')->join('ventas as v', 'v.id', '=', 'd.venta_id')
                ->where('dd.destino', '!=', 'stock')->whereNotNull('dd.resuelto_at')->orderBy('dd.id')
                ->get(['dd.id', 'dd.cantidad', 'dd.estado', 'dd.resuelto_at', 'dd.costo_revertido_historico', 'vd.costo_unitario', 'v.numero']) as $x) {
                $costoX = self::costoLineas(collect([(object) ['cantidad' => $x->cantidad, 'costo_unitario' => $x->costo_unitario]]));
                if ($x->estado === 'aceptado' && ! $x->costo_revertido_historico) {
                    $crear("cmv_devolucion_detalle:{$x->id}", $deUtc($x->resuelto_at), "Costo devuelto (revisado) de la venta {$x->numero}", [[self::cuenta('mercaderias'), $costoX, '0'], [self::cuenta('cmv'), '0', $costoX]]);
                } elseif ($x->estado === 'descartado' && $x->costo_revertido_historico) {
                    $crear("correccion_cmv_devolucion_detalle:{$x->id}", $deUtc($x->resuelto_at), "Corrección: producto descartado de la devolución de la venta {$x->numero}", [[self::cuenta('cmv'), $costoX, '0'], [self::cuenta('mercaderias'), '0', $costoX]]);
                }
            }
        }

        // Entregas de órdenes: servicio realizado y costo de repuestos con costo guardado.
        foreach (DB::table('orden_entregas as e')->join('ordenes_reparacion as o', 'o.id', '=', 'e.orden_id')->orderBy('e.id')
            ->get(['e.id', 'e.orden_id', 'e.fecha', 'e.importe_final', 'o.numero']) as $e) {
            $imp = Dinero::normalizar((string) ($e->importe_final ?? '0'));
            $crear("entrega:{$e->id}", $deUtc($e->fecha), "Servicio de reparación {$e->numero}", [[self::cuenta('clientes'), $imp, '0'], [self::cuenta('servicios'), '0', $imp]]);
            // P01 v3: solo los repuestos del inventario salen de mercaderías. Los externos (sin
            // artículo) son costo de la reparación (Costos::margenOrden) pero no de este asiento;
            // los libres viejos no tienen costo, así que las órdenes históricas no cambian.
            $costo = isset($hechos["cmv_orden:{$e->id}"]) ? '0' : self::costoLineas(DB::table('orden_repuestos')->where('orden_id', $e->orden_id)->where('estado', 'usado')
                ->whereNotNull('articulo_inventario_id')->get(['cantidad', 'costo_unitario']));
            $crear("cmv_orden:{$e->id}", $deUtc($e->fecha), "Repuestos usados en {$e->numero}", [[self::cuenta('cmv_reparaciones'), $costo, '0'], [self::cuenta('mercaderias'), '0', $costo]]);
        }

        // Compras, devoluciones y notas de crédito de proveedores (los pagos salen por la caja).
        foreach (DB::table('proveedor_movimientos as m')->join('proveedores as p', 'p.id', '=', 'm.proveedor_id')->orderBy('m.id')
            ->get(['m.id', 'm.tipo', 'm.fecha', 'm.importe', 'm.revierte_id', 'p.nombre']) as $m) {
            $imp = Dinero::normalizar((string) $m->importe);
            if (in_array($m->tipo, ['compra', 'devolucion', 'nota_credito'], true)) {
                $lineas = $m->tipo === 'compra'
                    ? [[self::cuenta('mercaderias'), $imp, '0'], [self::cuenta('proveedores'), '0', $imp]]
                    : [[self::cuenta('proveedores'), $imp, '0'], [self::cuenta('mercaderias'), '0', $imp]];
                $crear("proveedor:{$m->id}", $dia($m->fecha), ucfirst(str_replace('_', ' ', $m->tipo))." · {$m->nombre}", $lineas);
            } elseif ($m->tipo === 'reversion' && ($o = Asiento::query()->where('origen_clave', "proveedor:{$m->revierte_id}")->first())) {
                $clave = "proveedor:{$m->id}";
                if (! isset($hechos[$clave]) && ! self::periodoCerrado(substr($dia($m->fecha), 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                    self::revertir($o, "Reversión en la cuenta de {$m->nombre}", $usuario, $dia($m->fecha), $clave);
                    $hechos[$clave] = true;
                    $res['creados']++;
                }
            }
        }

        // Caja: cada movimiento de dinero.
        $gastos = DB::table('gastos as g')->join('gasto_categorias as c', 'c.id', '=', 'g.categoria_id')->pluck('c.cuenta_id', 'g.id');
        foreach (DB::table('caja_movimientos')->orderBy('id')->get() as $c) {
            $imp = Dinero::normalizar((string) $c->importe);
            $caja = self::cuentaMedio($c->medio);
            $fecha = $dia($c->fecha);
            $par = fn (int $contra) => $c->sentido > 0 ? [[$caja, $imp, '0'], [$contra, '0', $imp]] : [[$contra, $imp, '0'], [$caja, '0', $imp]];
            switch ($c->tipo) {
                case 'cobro_venta': case 'cobro_orden': case 'cobro_cuenta':
                case 'devolucion_orden': case 'devolucion_cuenta': case 'reintegro_venta':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(self::cuenta('clientes')));
                    break;
                case 'ingreso':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(self::cuenta('otros_ingresos')));
                    break;
                case 'gasto':
                    $cuenta = ($c->referencia_type === 'gasto' ? ($gastos[$c->referencia_id] ?? null) : null) ?? self::cuenta('faltantes');
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par((int) $cuenta));
                    break;
                case 'pago_proveedor': case 'cobro_proveedor':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(self::cuenta('proveedores')));
                    break;
                case 'ajuste':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(self::cuenta($c->sentido > 0 ? 'sobrantes' : 'faltantes')));
                    break;
                case 'transferencia':
                    if ($c->operacion && $c->sentido > 0) {
                        $filas = DB::table('caja_movimientos')->where('operacion', $c->operacion)->where('tipo', 'transferencia')->get();
                        $crear("transferencia:{$c->operacion}", $fecha, $c->concepto, $filas->map(fn ($f) => [self::cuentaMedio($f->medio),
                            $f->sentido > 0 ? Dinero::normalizar((string) $f->importe) : '0', $f->sentido < 0 ? Dinero::normalizar((string) $f->importe) : '0'])->all());
                    }
                    break;
                case 'reversion':
                    $orig = DB::table('caja_movimientos')->where('id', $c->revierte_id)->first();
                    if ($orig && $orig->tipo === 'transferencia') {
                        // Se revierten las dos filas: un asiento con ambas reversiones, cuando estén las dos.
                        $revs = DB::table('caja_movimientos as r')->join('caja_movimientos as o', 'o.id', '=', 'r.revierte_id')
                            ->where('o.operacion', $orig->operacion)->where('r.tipo', 'reversion')->get(['r.medio', 'r.importe', 'r.sentido']);
                        if ($revs->count() === 2) {
                            $crear("transferencia_rev:{$orig->operacion}", $fecha, $c->concepto, $revs->map(fn ($f) => [self::cuentaMedio($f->medio),
                                $f->sentido > 0 ? Dinero::normalizar((string) $f->importe) : '0', $f->sentido < 0 ? Dinero::normalizar((string) $f->importe) : '0'])->all());
                        }
                    } elseif ($orig && ($o = Asiento::query()->where('origen_clave', "caja:{$orig->id}")->first())) {
                        $clave = "caja:{$c->id}";
                        if (! isset($hechos[$clave]) && ! self::periodoCerrado(substr($fecha, 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                            self::revertir($o, (string) ($c->observaciones ?? 'Reversión de caja'), $usuario, $fecha, $clave);
                            $hechos[$clave] = true;
                            $res['creados']++;
                        }
                    }
                    break;
            }
        }

        // Etapa 21.9: cargos y ajustes manuales de cuenta corriente, solo si el negocio eligió
        // su contrapartida. Cargo (deuda) → Clientes al debe; a favor → Clientes al haber.
        // Su reversión revierte el asiento. Los movimientos nunca se modifican.
        if (($contra = self::cuentaCargosManuales()) !== null) {
            $clientes = self::cuenta('clientes');
            $manuales = DB::table('cliente_movimientos')->whereNull('origen_type')->orderBy('id')
                ->get(['id', 'tipo', 'signo', 'importe', 'fecha', 'concepto', 'movimiento_revertido_id'])->keyBy('id');
            foreach ($manuales as $m) {
                $imp = Dinero::normalizar((string) $m->importe);
                if (in_array($m->tipo, ['cargo', 'ajuste'], true)) {
                    $lineas = (int) $m->signo < 0 ? [[$clientes, $imp, '0'], [$contra, '0', $imp]] : [[$contra, $imp, '0'], [$clientes, '0', $imp]];
                    $crear("cc_manual:{$m->id}", $dia($m->fecha), "Cuenta corriente: {$m->concepto}", $lineas);
                } elseif ($m->tipo === 'reversion' && ($orig = $manuales->get($m->movimiento_revertido_id)) && in_array($orig->tipo, ['cargo', 'ajuste'], true)) {
                    $clave = "cc_manual:{$m->id}";
                    $o = isset($hechos[$clave]) ? null : Asiento::query()->where('origen_clave', "cc_manual:{$orig->id}")->first();
                    if ($o && ! self::periodoCerrado(substr($dia($m->fecha), 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                        self::revertir($o, "Reversión en cuenta corriente: {$m->concepto}", $usuario, $dia($m->fecha), $clave);
                        $hechos[$clave] = true;
                        $res['creados']++;
                    }
                }
            }
        }

        return $res;
    }

    // ------------------------------------------------------------------ Consultas

    /**
     * Sumas y saldos por cuenta en un rango de fechas (Y-m-d). El saldo se expresa en el
     * sentido natural de la cuenta (deudor para activo/egreso, acreedor para el resto).
     *
     * @return list<array<string, mixed>>
     */
    public static function sumasYSaldos(string $desde, string $hasta): array
    {
        $mov = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->whereBetween('a.fecha', [$desde, $hasta.' 23:59:59'])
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
        $prev = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->where('l.cuenta_id', $c->id)->where('a.fecha', '<', $desde)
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
        $s = collect(self::sumasYSaldos($desde, $hasta));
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

    private static function costoLineas($lineas): string
    {
        $t = '0.00';
        foreach ($lineas as $l) {
            if ($l->costo_unitario !== null && (int) $l->cantidad > 0) {
                $t = Dinero::sumar($t, Dinero::normalizar(bcmul((string) $l->costo_unitario, (string) (int) $l->cantidad, 2)));
            }
        }

        return $t;
    }
}
