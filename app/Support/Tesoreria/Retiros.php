<?php

namespace App\Support\Tesoreria;

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\GastoCategoria;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\RetiroCaja;
use App\Models\RetiroRendicion;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Esquema\RetirosMercaderia;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\IngresoProveedor;
use App\Support\Inventario\Stock;
use App\Support\Ordenes\TallerOrden;
use App\Support\Permisos\Permisos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Retiros de efectivo del personal (caja, etapa B). Vendedor, socio o Programador retira dinero de la caja con
 * importe, motivo, responsable (quien retira), fecha y hora; el comprobante es opcional. Sale de la caja contra
 * «Fondos a rendir» (ContabilizadorCaja). Un socio lo rinde después: lo devuelto vuelve a la caja y lo gastado se
 * imputa a una categoría de gasto (asiento contra «Fondos a rendir», sin otra salida de caja). Nada se borra: un
 * retiro sin rendir se anula con la reversión de su salida.
 *
 * El retiro puede quedar a nombre de otra persona del personal (quien se lleva el dinero); quien lo cargó queda en el
 * movimiento de caja. Si con el retiro se compró mercadería, quien lo retiró (o un socio) carga lo comprado: entra al
 * inventario («Ingreso de mercadería», sin cambiar el costo actual del artículo) y, si va en una orden, se usa en ella
 * con el costo real de la compra. En contabilidad: Mercaderías contra «Fondos a rendir». Una compra cargada por error
 * la revierte un socio (vuelve de la orden, sale del stock y queda otra fila que la revierte). El socio rinde el resto.
 */
final class Retiros
{
    /** Tipo de la línea de rendición que es mercadería comprada con el retiro. */
    public const MERCADERIA = RetiroRendicion::MERCADERIA;

    /**
     * Personal que puede llevarse dinero de un retiro: usuarios activos con rol que después pueden cargar lo comprado
     * (inventario.ver).
     *
     * @return list<array{id: int, nombre: string}>
     */
    public static function personal(): array
    {
        return self::candidatos()->map(fn (User $p) => ['id' => $p->id, 'nombre' => $p->name])->values()->all();
    }

    /** @return Collection<int, User> */
    private static function candidatos(): Collection
    {
        return User::query()->where('activo', true)->whereIn('id', UsuarioRol::query()->pluck('user_id')->all())->orderBy('name')
            ->get(['id', 'name', 'activo'])->tap(fn (Collection $c) => Permisos::precargar($c))
            ->filter(fn (User $p) => $p->can('inventario.ver'));
    }

    /**
     * Registra un retiro: la plata que se lleva alguien del personal y que después rinde.
     *
     * Con «origenes» (lista de compras) la plata sale de varias partes: la caja (cuenta vacía, efectivo) y/o cuentas en
     * pesos (se la transfieren a quien sale). El retiro es uno, por el total, con una salida por origen; todo queda en
     * «Fondos a rendir». Sin «origenes», sale todo de la caja en efectivo, como siempre.
     *
     * @param  array{importe?: string, motivo: string, fecha?: ?string, responsable_id?: int|string|null,
     *     origenes?: list<array{cuenta_financiera_id?: int|string|null, importe?: ?string}>}  $d
     */
    public static function registrar(array $d, ?UploadedFile $comprobante, User $u): RetiroCaja
    {
        self::exigirMigrada();
        $responsable = $u;
        if (($d['responsable_id'] ?? null) !== null && $d['responsable_id'] !== '' && (int) $d['responsable_id'] !== $u->id) {
            $responsable = self::candidatos()->firstWhere('id', (int) $d['responsable_id'])
                ?? throw ValidationException::withMessages(['responsable_id' => 'Elegí una persona del personal con la cuenta activa (que pueda cargar lo comprado).']);
        }
        $origenes = isset($d['origenes']) ? self::origenes($d['origenes']) : null;
        $importe = $origenes !== null
            ? array_reduce($origenes, fn (string $s, array $o) => Dinero::sumar($s, $o['importe']), '0.00')
            : (Dinero::desdeEntrada($d['importe'] ?? null) ?? '0');
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages([$origenes !== null ? 'origenes' : 'importe' => 'El importe tiene que ser mayor que cero.']);
        }
        $motivo = trim((string) ($d['motivo'] ?? ''));
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::withMessages(['motivo' => 'Escribí el motivo del retiro.']);
        }
        $fecha = CuentaCorriente::fecha($d['fecha'] ?? null);
        if ($fecha->gt(now(CuentaCorriente::ZONA)->addMinute())) {
            throw ValidationException::withMessages(['fecha' => 'La fecha no puede ser futura.']);
        }
        $ruta = $comprobante ? Tesoreria::guardarComprobante($comprobante, 'retiros') : null;

        try {
            return DB::transaction(function () use ($importe, $motivo, $fecha, $ruta, $u, $responsable, $origenes) {
                $r = RetiroCaja::create(['user_id' => $responsable->id, 'fecha' => $fecha, 'importe' => $importe, 'motivo' => $motivo, 'comprobante' => $ruta]);
                $quien = $responsable->id === $u->id ? $u->name : "{$responsable->name} (cargó {$u->name})";
                // El movimiento de caja queda a nombre de quien lo cargó. Con varios orígenes, uno por cada uno: el
                // primero es el movimiento del retiro (su referencia); los demás lo llevan como origen (la referencia es
                // única por tipo).
                $primero = null;
                foreach ($origenes ?? [['cuenta' => null, 'importe' => $importe]] as $o) {
                    $caja = Caja::registrar(['tipo' => 'retiro_personal', 'importe' => $o['importe']]
                        + ($primero === null ? ['referencia' => $r] : [])
                        + ($origenes !== null ? ['origen' => $r] : [])
                        + ['medio' => $o['cuenta']?->medio ?? Jornadas::EFECTIVO]
                        + ($o['cuenta'] !== null ? ['cuenta_financiera_id' => $o['cuenta']->id] : [])
                        + ['concepto' => Str::limit("Retiro de {$quien}: {$motivo}".($o['cuenta'] !== null ? " (desde {$o['cuenta']->nombre})" : ''), 197),
                            'fecha' => $fecha->format('Y-m-d H:i:s')], $u);
                    $primero ??= $caja;
                }
                $r->forceFill(['caja_movimiento_id' => $primero->id])->save();

                return $r;
            });
        } catch (\Throwable $e) {
            if ($ruta) {
                Storage::disk('local')->delete($ruta);
            }
            throw $e;
        }
    }

    /**
     * Valida de dónde sale la plata de un retiro: la caja (sin cuenta) y/o cuentas activas en pesos, cada una una vez y
     * con importe mayor que cero.
     *
     * @param  mixed  $origenes
     * @return list<array{cuenta: ?CuentaFinanciera, importe: string}>
     */
    private static function origenes($origenes): array
    {
        if (! is_array($origenes) || $origenes === []) {
            throw ValidationException::withMessages(['origenes' => 'Elegí de dónde sale la plata: la caja o una cuenta, con su importe.']);
        }
        $vistos = [];
        $salida = [];
        foreach (array_values($origenes) as $i => $o) {
            $id = $o['cuenta_financiera_id'] ?? null;
            $cuenta = null;
            if ($id !== null && $id !== '') {
                $cuenta = CuentaFinanciera::query()->where('activa', true)->find((int) $id)
                    ?? throw ValidationException::withMessages(["origenes.{$i}.cuenta_financiera_id" => 'Elegí una cuenta activa.']);
                if (Cuentas::enDivisa($cuenta)) {
                    throw ValidationException::withMessages(["origenes.{$i}.cuenta_financiera_id" => "{$cuenta->nombre} es en {$cuenta->moneda}: elegí una cuenta en pesos."]);
                }
            }
            $clave = $cuenta?->id ?? 'caja';
            if (isset($vistos[$clave])) {
                throw ValidationException::withMessages(["origenes.{$i}.cuenta_financiera_id" => 'Cada cuenta va una sola vez.']);
            }
            $vistos[$clave] = true;
            $importe = Dinero::desdeEntrada($o['importe'] ?? null);
            if ($importe === null || ! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(["origenes.{$i}.importe" => 'Indicá cuánto sale de '.($cuenta->nombre ?? 'la caja').'.']);
            }
            $salida[] = ['cuenta' => $cuenta, 'importe' => $importe];
        }

        return $salida;
    }

    /**
     * Complemento de un retiro pendiente (C2, decisión del propietario de diciembre de 2026): al volver de comprar se
     * gastó más de lo que se llevó y la diferencia salió de otro lado. Cada parte es una salida más del mismo retiro:
     * - «cuenta»: otra plata en efectivo (la caja sin cuenta o una cuenta de efectivo, también «Efectivo desconocido»);
     * - «socio»: la puso un socio de su bolsillo, como aporte o para devolverle (Bolsillo). Entra y sale por la cuenta
     *   interna, que queda en cero; el aporte lleva la operación de esa salida para revertirse junto con ella.
     * El importe del retiro sube en lo agregado; después se cargan las compras como siempre.
     *
     * @param  list<array{tipo?: string, cuenta_financiera_id?: int|string|null, socio_id?: int|string|null, modo?: ?string, importe?: ?string}>  $extras
     *
     * @throws ValidationException
     */
    public static function complementar(RetiroCaja $retiro, array $extras, User $u, string $campo = 'extras'): void
    {
        self::exigirMigrada();
        $partes = [];
        $vistas = [];
        foreach (array_values($extras) as $i => $e) {
            $importe = Dinero::desdeEntrada($e['importe'] ?? null);
            if ($importe === null || ! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(["{$campo}.{$i}.importe" => 'Indicá cuánto se puso (mayor que cero).']);
            }
            if (($e['tipo'] ?? '') === 'socio') {
                if (! array_key_exists((string) ($e['modo'] ?? ''), Bolsillo::MODOS)) {
                    throw ValidationException::withMessages(["{$campo}.{$i}.modo" => 'Elegí si es un aporte o plata para devolverle.']);
                }
                $partes[] = ['socio' => (int) ($e['socio_id'] ?? 0), 'modo' => (string) $e['modo'], 'importe' => $importe];

                continue;
            }
            $id = $e['cuenta_financiera_id'] ?? null;
            $cuenta = null;
            if ($id !== null && $id !== '') {
                $cuenta = CuentaFinanciera::query()->where('activa', true)->find((int) $id);
                if ($cuenta === null || $cuenta->medio !== Jornadas::EFECTIVO || Cuentas::enDivisa($cuenta) || $cuenta->id === Bolsillo::id()) {
                    throw ValidationException::withMessages(["{$campo}.{$i}.cuenta_financiera_id" => 'Elegí una cuenta de efectivo en pesos.']);
                }
            }
            $clave = $cuenta?->id ?? 'caja';
            if (isset($vistas[$clave])) {
                throw ValidationException::withMessages(["{$campo}.{$i}.cuenta_financiera_id" => 'Cada cuenta va una sola vez.']);
            }
            $vistas[$clave] = true;
            $partes[] = ['cuenta' => $cuenta, 'importe' => $importe];
        }
        if ($partes === []) {
            return;
        }

        DB::transaction(function () use ($retiro, $partes, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($retiro->id);
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['extras' => 'El retiro ya no está pendiente: no se le agrega plata.']);
            }
            $quien = $r->responsable?->name ?? $u->name;
            $total = '0.00';
            foreach ($partes as $p) {
                if (isset($p['socio'])) {
                    $interna = Bolsillo::interna($u);
                    $op = Caja::nuevaOperacion();
                    Bolsillo::poner($p['socio'], $p['modo'], $interna->id, $p['importe'], "Plata puesta para las compras del retiro #{$r->id}", $u, $op);
                    Caja::registrar(['tipo' => 'retiro_personal', 'importe' => $p['importe'], 'origen' => $r, 'medio' => $interna->medio,
                        'cuenta_financiera_id' => $interna->id, 'operacion' => $op,
                        'concepto' => Str::limit("Complemento del retiro #{$r->id} ({$quien}): plata de un socio", 197)], $u);
                } else {
                    Caja::registrar(['tipo' => 'retiro_personal', 'importe' => $p['importe'], 'origen' => $r, 'medio' => Jornadas::EFECTIVO]
                        + ($p['cuenta'] !== null ? ['cuenta_financiera_id' => $p['cuenta']->id] : [])
                        + ['concepto' => Str::limit("Complemento del retiro #{$r->id} ({$quien})".($p['cuenta'] !== null ? " desde {$p['cuenta']->nombre}" : ''), 197)], $u);
                }
                $total = Dinero::sumar($total, $p['importe']);
            }
            $r->forceFill(['importe' => Dinero::sumar(Dinero::normalizar($r->getRawOriginal('importe')), $total)])->save();
            RegistroActividad::registrar('caja', 'retiro_complementado', 'info',
                "Retiro #{$r->id}: se agregaron ".Dinero::formatear($total).' de otras partes', ['usuario' => $u, 'sujeto' => $r]);
        });
    }

    /** Anula un retiro sin rendir: sus salidas de caja se revierten. */
    public static function anular(RetiroCaja $retiro, string $motivo, User $u): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se anula.']);
        }
        DB::transaction(function () use ($retiro, $motivo, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($retiro->id);
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['motivo' => $r->estado() === 'anulado' ? 'El retiro ya estaba anulado.' : 'El retiro ya se rindió: no se anula.']);
            }
            if (Dinero::comparar(self::rendidoParcial($r), '0') !== 0) {
                throw ValidationException::withMessages(['motivo' => 'Con este retiro se cargaron compras o vuelto: revertilos antes de anularlo.']);
            }
            if ($r->movimiento) {
                Caja::revertir($r->movimiento, "Anulación del retiro: {$motivo}", $u, $r);
            }
            // Las demás salidas, si la plata salió de varias partes (sin referencia: es única por tipo).
            $otras = CajaMovimiento::query()->where('origen_type', $r->getMorphClass())->where('origen_id', $r->id)
                ->where('tipo', 'retiro_personal')->where('id', '!=', (int) $r->caja_movimiento_id)->orderBy('id')->get();
            foreach ($otras as $salida) {
                if (! $salida->reversion()->exists()) {
                    Caja::revertir($salida, "Anulación del retiro: {$motivo}", $u);
                }
                // Complemento puesto por un socio: su entrada a la cuenta interna también se anula.
                if ($salida->operacion !== null) {
                    foreach (CajaMovimiento::query()->where('operacion', $salida->operacion)->where('tipo', 'aporte')->pluck('id') as $aporte) {
                        Bolsillo::revertir((int) $aporte, "Anulación del retiro: {$motivo}", $u);
                    }
                }
            }
            $r->forceFill(['anulado_at' => now(), 'anulado_por' => $u->id, 'anulacion_motivo' => Str::limit($motivo, 250, '')])->save();
        });
    }

    /**
     * Rinde un retiro completo: devolución a la caja y/o gasto por categoría. La suma tiene que ser el importe retirado.
     *
     * @param  list<array{tipo: string, importe: string, categoria_id?: int|string|null}>  $lineas
     */
    public static function rendir(RetiroCaja $retiro, array $lineas, User $u): void
    {
        $plan = [];
        $total = '0.00';
        foreach (array_values($lineas) as $i => $l) {
            $tipo = $l['tipo'] ?? '';
            if (! isset(RetiroRendicion::TIPOS[$tipo])) {
                throw ValidationException::withMessages(["lineas.{$i}.tipo" => 'Elegí si es devolución o gasto.']);
            }
            $importe = Dinero::desdeEntrada($l['importe'] ?? null);
            if ($importe === null || ! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(["lineas.{$i}.importe" => 'Cada línea necesita un importe mayor que cero.']);
            }
            $categoria = null;
            if ($tipo === 'gasto') {
                $categoria = GastoCategoria::query()->where('activo', true)->find((int) ($l['categoria_id'] ?? 0))
                    ?? throw ValidationException::withMessages(["lineas.{$i}.categoria_id" => 'Elegí una categoría de gasto activa.']);
            }
            $plan[] = [$tipo, $importe, $categoria];
            $total = Dinero::sumar($total, $importe);
        }
        DB::transaction(function () use ($retiro, $plan, $total, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($retiro->id);
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['lineas' => $r->estado() === 'anulado' ? 'El retiro está anulado.' : 'El retiro ya se rindió.']);
            }
            // Lo comprado con el retiro y el vuelto que ya devolvió quien lo retiró ya están rendidos: se rinde el resto.
            $comprado = self::rendidoParcial($r);
            $falta = Dinero::restar(Dinero::normalizar($r->getRawOriginal('importe')), $comprado);
            if ($plan === [] && Dinero::comparar($falta, '0') !== 0) {
                throw ValidationException::withMessages(['lineas' => 'Indicá cómo se rinde el retiro.']);
            }
            if (Dinero::comparar($total, $falta) !== 0) {
                throw ValidationException::withMessages(['lineas' => 'La rendición suma '.Dinero::formatear($total).' y falta rendir '.Dinero::formatear($falta)
                    .(Dinero::esPositivo($comprado) ? ' (el retiro menos lo ya cargado, '.Dinero::formatear($comprado).')' : '').': tienen que coincidir.']);
            }
            $nombre = $r->responsable?->name ?? 'personal';
            foreach ($plan as [$tipo, $importe, $categoria]) {
                $caja = $tipo === 'devolucion'
                    ? Caja::registrar(['tipo' => 'rendicion_fondos', 'importe' => $importe, 'medio' => Jornadas::EFECTIVO, 'referencia' => $r,
                        'concepto' => Str::limit("Devolución del retiro #{$r->id} ({$nombre})", 197)], $u)
                    : null;
                RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => $tipo, 'importe' => $importe, 'categoria_id' => $categoria?->id,
                    'caja_movimiento_id' => $caja?->id, 'user_id' => $u->id, 'created_at' => now()]);
            }
            $r->forceFill(['rendido_at' => now(), 'rendido_por' => $u->id])->save();
        });
    }

    /**
     * Carga lo comprado con un retiro pendiente y el vuelto. Lo comprado entra al inventario y, si se indica una orden,
     * se usa en ella; con proveedor, queda también en su cuenta como compra pagada con el retiro (compra y pago por el
     * mismo importe, sin otra salida de caja). El vuelto vuelve a la caja en efectivo. Si compras y vuelto cubren todo
     * el retiro, queda rendido. Lo hace quien se llevó el dinero o un socio (caja.supervisar).
     *
     * Con $ordenesDeLaLista (cierre de una orden de compra), las órdenes de cada línea las indicó el técnico al pedir el
     * repuesto: quien cierra no necesita «ordenes.trabajar» para asignarlo.
     *
     * Con $aceptaSobrante, un vuelto mayor que lo que queda sin rendir (volvió más plata de la esperada) no se rechaza: lo
     * que cubre el retiro vuelve como siempre y el resto entra a la caja en efectivo como sobrante (ajuste de caja a favor,
     * que la contabilidad lleva a «Sobrantes», como en el cierre). Lo comprado nunca puede pasar lo que queda sin rendir.
     *
     * @param  list<array{articulo_inventario_id: int|string, cantidad: int|string, importe: string, orden_id?: int|string|null, prueba?: bool, proveedor_id?: int|string|null, precio_venta?: ?string}>  $lineas
     */
    public static function registrarCompra(RetiroCaja $retiro, array $lineas, User $u, ?string $vuelto = null, bool $ordenesDeLaLista = false, bool $aceptaSobrante = false): void
    {
        self::exigirCompras();
        self::exigirResponsable($retiro, $u);
        $plan = [];
        $total = '0.00';
        $vuelto = $vuelto === null || trim($vuelto) === '' ? '0.00' : Dinero::desdeEntrada($vuelto);
        if ($vuelto === null || Dinero::comparar($vuelto, '0') < 0) {
            throw ValidationException::withMessages(['vuelto' => 'Escribí el vuelto que devolvés a la caja (o dejalo vacío).']);
        }
        foreach (array_values($lineas) as $i => $l) {
            $articulo = ArticuloInventario::query()->find((int) ($l['articulo_inventario_id'] ?? 0))
                ?? throw ValidationException::withMessages(["lineas.{$i}.articulo_inventario_id" => 'Elegí el artículo comprado (o cargalo como nuevo).']);
            $cantidad = (int) ($l['cantidad'] ?? 0);
            if ($cantidad < 1 || $cantidad > 1000) {
                throw ValidationException::withMessages(["lineas.{$i}.cantidad" => 'La cantidad tiene que ser de 1 a 1000.']);
            }
            $importe = Dinero::desdeEntrada($l['importe'] ?? null);
            if ($importe === null || ! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(["lineas.{$i}.importe" => 'Escribí cuánto se pagó (mayor que cero).']);
            }
            $orden = null;
            if (($l['orden_id'] ?? null) !== null && $l['orden_id'] !== '') {
                if (! $ordenesDeLaLista && ! $u->can('ordenes.trabajar')) {
                    throw ValidationException::withMessages(["lineas.{$i}.orden_id" => 'No tenés permiso para registrar repuestos en órdenes: cargalo solo al inventario.']);
                }
                $orden = OrdenReparacion::query()->find((int) $l['orden_id'])
                    ?? throw ValidationException::withMessages(["lineas.{$i}.orden_id" => 'La orden elegida no existe.']);
            }
            $proveedorId = null;
            if (($l['proveedor_id'] ?? null) !== null && $l['proveedor_id'] !== '' && RetirosMercaderia::conProveedor()) {
                $proveedorId = Proveedor::query()->whereKey((int) $l['proveedor_id'])->value('id')
                    ?? throw ValidationException::withMessages(["lineas.{$i}.proveedor_id" => 'El proveedor elegido ya no existe: elegí otro o dejalo vacío.']);
            }
            $precio = IngresoProveedor::precioDeLinea($l['precio_venta'] ?? null, "lineas.{$i}.precio_venta", $u);
            $plan[] = [$articulo, $cantidad, $importe, $orden, (bool) ($l['prueba'] ?? false), $proveedorId, $precio];
            $total = Dinero::sumar($total, $importe);
        }
        if ($plan === [] && ! Dinero::esPositivo($vuelto)) {
            throw ValidationException::withMessages(['lineas' => 'Cargá lo comprado o el vuelto que devolvés.']);
        }

        DB::transaction(function () use ($retiro, $plan, $total, $vuelto, $u, $aceptaSobrante) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($retiro->id);
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['lineas' => 'El retiro ya no está pendiente: no se le cargan compras.']);
            }
            $importeRetiro = Dinero::normalizar($r->getRawOriginal('importe'));
            $disponible = Dinero::restar($importeRetiro, self::rendidoParcial($r));
            $sobrante = '0.00';
            if (Dinero::comparar(Dinero::sumar($total, $vuelto), $disponible) > 0) {
                if (! $aceptaSobrante || Dinero::comparar($total, $disponible) > 0) {
                    throw ValidationException::withMessages(['lineas' => 'Lo comprado ('.Dinero::formatear($total).') más el vuelto ('.Dinero::formatear($vuelto)
                        .') pasa lo que queda sin rendir del retiro, '.Dinero::formatear($disponible).'.'
                        .(Dinero::comparar($total, $disponible) > 0 ? '' : ' Si volvió más vuelto del esperado, confirmá el sobrante.')]);
                }
                // Volvió más plata de la esperada: el retiro se cubre con lo que falta y el resto es sobrante.
                $sobrante = Dinero::restar(Dinero::sumar($total, $vuelto), $disponible);
                $vuelto = Dinero::restar($disponible, $total);
            }
            $enCuenta = RetirosMercaderia::conCuentaProveedor();
            foreach ($plan as $i => [$articulo, $cantidad, $importe, $orden, $prueba, $proveedorId, $precio]) {
                // Primero entra al stock (al renglón de su proveedor, o «Sin proveedor», con su costo y su precio);
                // si va en una orden, sale de ahí con el costo real de la compra.
                $renglon = IngresoProveedor::preparar($articulo, $proveedorId, bcdiv($importe, (string) $cantidad, 2), $precio, $u, "lineas.{$i}.precio_venta");
                Stock::mover($articulo, $cantidad, 'ingreso_mercaderia', $r, $u, "Compra con el retiro #{$r->id}", "lineas.{$i}.cantidad", $renglon);
                $repuesto = $orden === null ? null : TallerOrden::usarRepuesto($orden, ['articulo_inventario_id' => $articulo->id, 'cantidad' => $cantidad,
                    'prueba' => $prueba, 'costo_compra' => bcdiv($importe, (string) $cantidad, 2), 'proveedor_id' => $proveedorId], $u);
                $nombre = Stock::nombre($articulo);
                $cuenta = $proveedorId !== null && $enCuenta ? self::enCuentaProveedor($r, $proveedorId, $importe, "{$cantidad} × {$nombre}", $u) : [];
                RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => self::MERCADERIA, 'importe' => $importe, 'articulo_inventario_id' => $articulo->id,
                    'cantidad' => $cantidad, 'orden_repuesto_id' => $repuesto?->id, 'user_id' => $u->id, 'created_at' => now()]
                    + ($proveedorId !== null ? ['proveedor_id' => $proveedorId] : []) + $cuenta);
                RegistroActividad::registrar('caja', 'compra_con_retiro', 'info',
                    "Compra con el retiro #{$r->id}: {$cantidad} × {$nombre} por ".Dinero::formatear($importe).($orden ? " (orden {$orden->numero})" : ''),
                    ['usuario' => $u, 'sujeto' => $r]);
            }
            if (Dinero::esPositivo($vuelto)) {
                $nombre = $r->responsable?->name ?? 'personal';
                $caja = Caja::registrar(['tipo' => 'rendicion_fondos', 'importe' => $vuelto, 'medio' => Jornadas::EFECTIVO, 'referencia' => $r,
                    'concepto' => Str::limit("Vuelto del retiro #{$r->id} ({$nombre})", 197)], $u);
                RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => 'devolucion', 'importe' => $vuelto, 'caja_movimiento_id' => $caja->id,
                    'user_id' => $u->id, 'created_at' => now()]);
            }
            if (Dinero::esPositivo($sobrante)) {
                $nombre = $r->responsable?->name ?? 'personal';
                Caja::registrar(['tipo' => 'ajuste', 'sentido' => 1, 'importe' => $sobrante, 'medio' => Jornadas::EFECTIVO, 'referencia' => $r,
                    'concepto' => Str::limit("Sobrante del retiro #{$r->id} ({$nombre})", 197),
                    'observaciones' => 'Volvió más vuelto que lo que quedaba sin rendir del retiro.'], $u);
                RegistroActividad::registrar('caja', 'sobrante_retiro', 'atencion',
                    "Sobrante del retiro #{$r->id}: volvió ".Dinero::formatear($sobrante).' más de lo esperado', ['usuario' => $u, 'sujeto' => $r]);
            }
            // Compras y vuelto cubren todo lo retirado: el retiro queda rendido, sin paso del socio.
            if (Dinero::comparar(self::rendidoParcial($r), $importeRetiro) === 0) {
                $r->forceFill(['rendido_at' => now(), 'rendido_por' => $u->id])->save();
            }
        });
    }

    /**
     * Compra con el retiro a un proveedor: en su cuenta, compra y pago por el mismo importe (el pago sin medio ni
     * movimiento de caja: el dinero ya salió con el retiro), imputado a esa compra. No registra costos ni stock.
     *
     * @return array{proveedor_compra_id: int, proveedor_pago_id: int}
     */
    private static function enCuentaProveedor(RetiroCaja $r, int $proveedorId, string $importe, string $detalle, User $u): array
    {
        $fecha = CuentaCorriente::fecha(null);
        $compra = ProveedorMovimiento::create(['proveedor_id' => $proveedorId, 'tipo' => 'compra', 'fecha' => $fecha,
            'descripcion' => Str::limit("Compra con el retiro de caja #{$r->id}: {$detalle}", 250, ''), 'importe' => $importe,
            'efecto' => ProveedorMovimiento::TIPOS['compra']['efecto'], 'user_id' => $u->id, 'created_at' => now()]);
        $pago = ProveedorMovimiento::create(['proveedor_id' => $proveedorId, 'tipo' => 'pago', 'fecha' => $fecha,
            'descripcion' => "Pagado con el retiro de caja #{$r->id}", 'importe' => $importe, 'medio' => null,
            'efecto' => ProveedorMovimiento::TIPOS['pago']['efecto'], 'user_id' => $u->id, 'created_at' => now()]);
        Compras::imputar($pago, [['compra_id' => $compra->id, 'importe' => $importe]], $u);

        return ['proveedor_compra_id' => $compra->id, 'proveedor_pago_id' => $pago->id];
    }

    /**
     * Socio: revierte una compra cargada por error. Si se usó en una orden, vuelve de la orden; después sale del stock.
     * Queda otra fila (importe negativo) que la revierte.
     */
    public static function revertirCompra(RetiroRendicion $compra, string $motivo, User $u): void
    {
        self::exigirCompras();
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se revierte la compra.']);
        }
        DB::transaction(function () use ($compra, $motivo, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($compra->retiro_id);
            $c = RetiroRendicion::query()->lockForUpdate()->findOrFail($compra->id);
            if ($c->tipo !== self::MERCADERIA || $c->revierte_id !== null) {
                throw ValidationException::withMessages(['motivo' => 'Solo se revierte una compra con el retiro.']);
            }
            if (RetiroRendicion::query()->where('revierte_id', $c->id)->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Esta compra ya fue revertida.']);
            }
            if ($r->estado() === 'anulado') {
                throw ValidationException::withMessages(['motivo' => 'El retiro está anulado.']);
            }
            if ($c->orden_repuesto_id !== null) {
                $repuesto = OrdenRepuesto::query()->with('orden')->find($c->orden_repuesto_id);
                if ($repuesto !== null && in_array($repuesto->estado, ['usado', 'prueba'], true)) {
                    if ($repuesto->orden?->estado === 'entregado') {
                        throw ValidationException::withMessages(['motivo' => "La orden {$repuesto->orden->numero} ya se entregó: el repuesto no vuelve."]);
                    }
                    TallerOrden::devolverRepuesto($repuesto, "Reversión de la compra con el retiro #{$r->id}: {$motivo}", $u);
                }
            }
            $articulo = ArticuloInventario::query()->findOrFail($c->articulo_inventario_id);
            // En la cuenta del proveedor: primero el pago con el retiro, después la compra.
            foreach ([$c->proveedor_pago_id, $c->proveedor_compra_id] as $idMovimiento) {
                if ($idMovimiento !== null) {
                    Tesoreria::revertirProveedor(ProveedorMovimiento::query()->findOrFail($idMovimiento), "Reversión de la compra con el retiro #{$r->id}: {$motivo}", $u, true);
                }
            }
            RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => self::MERCADERIA, 'importe' => Dinero::negar(Dinero::normalizar($c->getRawOriginal('importe'))),
                'articulo_inventario_id' => $articulo->id, 'cantidad' => $c->cantidad, 'revierte_id' => $c->id, 'user_id' => $u->id, 'created_at' => now()]
                + ($c->proveedor_id !== null ? ['proveedor_id' => $c->proveedor_id] : [])
                + ($c->proveedor_compra_id !== null ? ['proveedor_compra_id' => $c->proveedor_compra_id, 'proveedor_pago_id' => $c->proveedor_pago_id] : []));
            self::reabrir($r);
            Stock::mover($articulo, -(int) $c->cantidad, 'reversion_compra', $r, $u, "Reversión de la compra con el retiro #{$r->id}: {$motivo}", 'motivo',
                deshace: Stock::originales($articulo, $r, ['ingreso_mercaderia']));
            RegistroActividad::registrar('caja', 'compra_con_retiro_revertida', 'atencion',
                "Compra revertida del retiro #{$r->id}: {$c->cantidad} × ".Stock::nombre($articulo).": {$motivo}", ['usuario' => $u, 'sujeto' => $r]);
        });
    }

    /** Lo comprado (neto de reversiones) con un retiro. */
    public static function comprado(RetiroCaja $r): string
    {
        if (! RetirosMercaderia::migrada()) {
            return '0.00';
        }

        return Dinero::normalizar((string) (RetiroRendicion::query()->where('retiro_id', $r->id)->where('tipo', self::MERCADERIA)->sum('importe') ?: '0'));
    }

    /** Lo ya rendido de un retiro pendiente: compras netas y vuelto neto (y, si se rindió, también lo del socio). */
    public static function rendidoParcial(RetiroCaja $r): string
    {
        if (! RetirosMercaderia::migrada()) {
            return '0.00';
        }

        return Dinero::normalizar((string) (RetiroRendicion::query()->where('retiro_id', $r->id)->sum('importe') ?: '0'));
    }

    /**
     * Resumen de lo rendido de un retiro, para Caja del día y el libro de caja (usa las rendiciones cargadas con su
     * artículo): compras (con proveedor), vuelto devuelto y lo que falta rendir.
     *
     * @return array{comprado: string, devuelto: string, falta: string, compras: list<array<string, mixed>>, devoluciones: list<array<string, mixed>>}
     */
    public static function resumen(RetiroCaja $r): array
    {
        $filas = $r->rendiciones;
        $revertidas = $filas->pluck('revierte_id')->filter()->all();
        $suma = fn ($col) => $col->reduce(fn (string $t, RetiroRendicion $x) => Dinero::sumar($t, Dinero::normalizar($x->getRawOriginal('importe'))), '0.00');
        $compras = $filas->where('tipo', self::MERCADERIA);
        $devoluciones = $filas->where('tipo', 'devolucion');
        $idsProveedor = $compras->pluck('proveedor_id')->filter()->unique()->all();
        $proveedores = $idsProveedor === [] ? [] : Proveedor::query()->whereIn('id', $idsProveedor)->pluck('nombre', 'id')->all();

        return [
            'comprado' => $suma($compras),
            'devuelto' => $suma($devoluciones),
            'falta' => Dinero::restar(Dinero::normalizar($r->getRawOriginal('importe')), $suma($filas)),
            'compras' => $compras->whereNull('revierte_id')->map(fn (RetiroRendicion $c) => [
                'id' => $c->id, 'articulo' => $c->articulo ? Stock::nombre($c->articulo) : '—', 'cantidad' => (int) $c->cantidad,
                'importe' => Dinero::normalizar($c->getRawOriginal('importe')), 'en_orden' => $c->orden_repuesto_id !== null,
                'proveedor' => $c->proveedor_id !== null ? ($proveedores[$c->proveedor_id] ?? null) : null,
                'en_cuenta_proveedor' => ($c->getAttributes()['proveedor_compra_id'] ?? null) !== null,
                'revertida' => in_array($c->id, $revertidas, true),
            ])->values()->all(),
            'devoluciones' => $devoluciones->whereNull('revierte_id')->map(fn (RetiroRendicion $d) => [
                'id' => $d->id, 'importe' => Dinero::normalizar($d->getRawOriginal('importe')), 'revertida' => in_array($d->id, $revertidas, true),
            ])->values()->all(),
        ];
    }

    /** Vuelto neto devuelto a la caja (devoluciones menos sus reversiones). */
    public static function devuelto(RetiroCaja $r): string
    {
        return Dinero::normalizar((string) (RetiroRendicion::query()->where('retiro_id', $r->id)->where('tipo', 'devolucion')->sum('importe') ?: '0'));
    }

    /**
     * Socio: revierte un vuelto (devolución a la caja) cargado por error. Sale otra vez de la caja con la reversión de
     * su movimiento y queda otra fila (importe negativo) que lo revierte. Si el retiro estaba rendido, vuelve a pendiente.
     */
    public static function revertirDevolucion(RetiroRendicion $devolucion, string $motivo, User $u): void
    {
        self::exigirCompras();
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se revierte el vuelto.']);
        }
        DB::transaction(function () use ($devolucion, $motivo, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($devolucion->retiro_id);
            $d = RetiroRendicion::query()->lockForUpdate()->findOrFail($devolucion->id);
            if ($d->tipo !== 'devolucion' || $d->revierte_id !== null || $d->caja_movimiento_id === null) {
                throw ValidationException::withMessages(['motivo' => 'Solo se revierte un vuelto devuelto a la caja.']);
            }
            if (RetiroRendicion::query()->where('revierte_id', $d->id)->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Este vuelto ya fue revertido.']);
            }
            if ($r->estado() === 'anulado') {
                throw ValidationException::withMessages(['motivo' => 'El retiro está anulado.']);
            }
            $mov = CajaMovimiento::query()->findOrFail($d->caja_movimiento_id);
            $reversion = Caja::revertir($mov, "Reversión del vuelto del retiro #{$r->id}: {$motivo}", $u);
            RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => 'devolucion', 'importe' => Dinero::negar(Dinero::normalizar($d->getRawOriginal('importe'))),
                'caja_movimiento_id' => $reversion->id, 'revierte_id' => $d->id, 'user_id' => $u->id, 'created_at' => now()]);
            self::reabrir($r);
            RegistroActividad::registrar('caja', 'vuelto_retiro_revertido', 'atencion',
                "Vuelto revertido del retiro #{$r->id}: ".Dinero::formatear(Dinero::normalizar($d->getRawOriginal('importe'))).": {$motivo}", ['usuario' => $u, 'sujeto' => $r]);
        });
    }

    /** Un retiro rendido al que se le revierte algo vuelve a quedar pendiente (por lo que falta). */
    private static function reabrir(RetiroCaja $r): void
    {
        if ($r->estado() === 'rendido') {
            $r->forceFill(['rendido_at' => null, 'rendido_por' => null])->save();
        }
    }

    /** Quien se llevó el dinero del retiro o un socio; el retiro tiene que estar pendiente. */
    public static function exigirResponsable(RetiroCaja $r, User $u): void
    {
        if ((int) $r->user_id !== $u->id && ! $u->can('caja.supervisar')) {
            abort(403, 'Solo quien se llevó el dinero o un socio cargan lo comprado con el retiro.');
        }
        if ($r->estado() !== 'pendiente') {
            throw ValidationException::withMessages(['lineas' => 'El retiro ya no está pendiente.']);
        }
    }

    private static function exigirCompras(): void
    {
        if (! RetirosMercaderia::migrada()) {
            throw ValidationException::withMessages(['lineas' => 'Esta base todavía no admite compras con retiros: falta aplicar la migración.']);
        }
    }

    private static function exigirMigrada(): void
    {
        if (! EtapaBCaja::migrada()) {
            throw ValidationException::withMessages(['importe' => 'Esta base todavía no tiene los retiros de caja: falta aplicar la migración.']);
        }
    }
}
