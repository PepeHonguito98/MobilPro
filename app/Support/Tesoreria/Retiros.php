<?php

namespace App\Support\Tesoreria;

use App\Models\ArticuloInventario;
use App\Models\GastoCategoria;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\Proveedor;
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
use App\Support\Inventario\Stock;
use App\Support\Ordenes\TallerOrden;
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
            ->get(['id', 'name', 'activo'])->filter(fn (User $p) => $p->can('inventario.ver'));
    }

    /** @param  array{importe: string, motivo: string, fecha?: ?string, responsable_id?: int|string|null}  $d */
    public static function registrar(array $d, ?UploadedFile $comprobante, User $u): RetiroCaja
    {
        self::exigirMigrada();
        $responsable = $u;
        if (($d['responsable_id'] ?? null) !== null && $d['responsable_id'] !== '' && (int) $d['responsable_id'] !== $u->id) {
            $responsable = self::candidatos()->firstWhere('id', (int) $d['responsable_id'])
                ?? throw ValidationException::withMessages(['responsable_id' => 'Elegí una persona del personal con la cuenta activa (que pueda cargar lo comprado).']);
        }
        $importe = Dinero::desdeEntrada($d['importe'] ?? null) ?? '0';
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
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
            return DB::transaction(function () use ($importe, $motivo, $fecha, $ruta, $u, $responsable) {
                $r = RetiroCaja::create(['user_id' => $responsable->id, 'fecha' => $fecha, 'importe' => $importe, 'motivo' => $motivo, 'comprobante' => $ruta]);
                $quien = $responsable->id === $u->id ? $u->name : "{$responsable->name} (cargó {$u->name})";
                // El movimiento de caja queda a nombre de quien lo cargó.
                $caja = Caja::registrar(['tipo' => 'retiro_personal', 'importe' => $importe, 'medio' => Jornadas::EFECTIVO, 'referencia' => $r,
                    'concepto' => Str::limit("Retiro de {$quien}: {$motivo}", 197), 'fecha' => $fecha->format('Y-m-d H:i:s')], $u);
                $r->forceFill(['caja_movimiento_id' => $caja->id])->save();

                return $r;
            });
        } catch (\Throwable $e) {
            if ($ruta) {
                Storage::disk('local')->delete($ruta);
            }
            throw $e;
        }
    }

    /** Anula un retiro sin rendir: su salida de caja se revierte. */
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
            if (Dinero::comparar(self::comprado($r), '0') !== 0) {
                throw ValidationException::withMessages(['motivo' => 'Con este retiro se cargaron compras: revertilas antes de anularlo.']);
            }
            if ($r->movimiento) {
                Caja::revertir($r->movimiento, "Anulación del retiro: {$motivo}", $u, $r);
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
            // Lo comprado con el retiro (mercadería) ya está rendido: se rinde el resto.
            $comprado = self::comprado($r);
            $falta = Dinero::restar(Dinero::normalizar($r->getRawOriginal('importe')), $comprado);
            if ($plan === [] && Dinero::comparar($falta, '0') !== 0) {
                throw ValidationException::withMessages(['lineas' => 'Indicá cómo se rinde el retiro.']);
            }
            if (Dinero::comparar($total, $falta) !== 0) {
                throw ValidationException::withMessages(['lineas' => 'La rendición suma '.Dinero::formatear($total).' y falta rendir '.Dinero::formatear($falta)
                    .(Dinero::esPositivo($comprado) ? ' (el retiro menos lo comprado, '.Dinero::formatear($comprado).')' : '').': tienen que coincidir.']);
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
     * Carga lo comprado con un retiro pendiente: entra al inventario y, si se indica una orden, se usa en ella.
     * Lo hace quien se llevó el dinero o un socio (caja.supervisar).
     *
     * @param  list<array{articulo_inventario_id: int|string, cantidad: int|string, importe: string, orden_id?: int|string|null, prueba?: bool}>  $lineas
     */
    public static function registrarCompra(RetiroCaja $retiro, array $lineas, User $u): void
    {
        self::exigirCompras();
        self::exigirResponsable($retiro, $u);
        $plan = [];
        $total = '0.00';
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
                if (! $u->can('ordenes.trabajar')) {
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
            $plan[] = [$articulo, $cantidad, $importe, $orden, (bool) ($l['prueba'] ?? false), $proveedorId];
            $total = Dinero::sumar($total, $importe);
        }
        if ($plan === []) {
            throw ValidationException::withMessages(['lineas' => 'Cargá al menos un artículo comprado.']);
        }

        DB::transaction(function () use ($retiro, $plan, $total, $u) {
            $r = RetiroCaja::query()->lockForUpdate()->findOrFail($retiro->id);
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['lineas' => 'El retiro ya no está pendiente: no se le cargan compras.']);
            }
            $disponible = Dinero::restar(Dinero::normalizar($r->getRawOriginal('importe')), self::comprado($r));
            if (Dinero::comparar($total, $disponible) > 0) {
                throw ValidationException::withMessages(['lineas' => 'Lo comprado suma '.Dinero::formatear($total).' y del retiro quedan '.Dinero::formatear($disponible).' sin rendir.']);
            }
            foreach ($plan as $i => [$articulo, $cantidad, $importe, $orden, $prueba, $proveedorId]) {
                // Primero entra al stock; si va en una orden, sale de ahí con el costo real de la compra.
                Stock::mover($articulo, $cantidad, 'ingreso_mercaderia', $r, $u, "Compra con el retiro #{$r->id}", "lineas.{$i}.cantidad");
                $repuesto = $orden === null ? null : TallerOrden::usarRepuesto($orden, ['articulo_inventario_id' => $articulo->id, 'cantidad' => $cantidad,
                    'prueba' => $prueba, 'costo_compra' => bcdiv($importe, (string) $cantidad, 2), 'proveedor_id' => $proveedorId], $u);
                RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => self::MERCADERIA, 'importe' => $importe, 'articulo_inventario_id' => $articulo->id,
                    'cantidad' => $cantidad, 'orden_repuesto_id' => $repuesto?->id, 'user_id' => $u->id, 'created_at' => now()]
                    + ($proveedorId !== null ? ['proveedor_id' => $proveedorId] : []));
                $nombre = Stock::nombre($articulo);
                RegistroActividad::registrar('caja', 'compra_con_retiro', 'info',
                    "Compra con el retiro #{$r->id}: {$cantidad} × {$nombre} por ".Dinero::formatear($importe).($orden ? " (orden {$orden->numero})" : ''),
                    ['usuario' => $u, 'sujeto' => $r]);
            }
        });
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
            if ($r->estado() !== 'pendiente') {
                throw ValidationException::withMessages(['motivo' => 'El retiro ya se rindió: la compra no se revierte.']);
            }
            if ($c->orden_repuesto_id !== null) {
                $repuesto = OrdenRepuesto::query()->with('orden')->find($c->orden_repuesto_id);
                if ($repuesto !== null && in_array($repuesto->estado, ['usado', 'prueba'], true)) {
                    if ($repuesto->orden?->estado === 'entregada') {
                        throw ValidationException::withMessages(['motivo' => "La orden {$repuesto->orden->numero} ya se entregó: el repuesto no vuelve."]);
                    }
                    TallerOrden::devolverRepuesto($repuesto, "Reversión de la compra con el retiro #{$r->id}: {$motivo}", $u);
                }
            }
            $articulo = ArticuloInventario::query()->findOrFail($c->articulo_inventario_id);
            RetiroRendicion::create(['retiro_id' => $r->id, 'tipo' => self::MERCADERIA, 'importe' => Dinero::negar(Dinero::normalizar($c->getRawOriginal('importe'))),
                'articulo_inventario_id' => $articulo->id, 'cantidad' => $c->cantidad, 'revierte_id' => $c->id, 'user_id' => $u->id, 'created_at' => now()]
                + ($c->proveedor_id !== null ? ['proveedor_id' => $c->proveedor_id] : []));
            Stock::mover($articulo, -(int) $c->cantidad, 'reversion_compra', $r, $u, "Reversión de la compra con el retiro #{$r->id}: {$motivo}", 'motivo');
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
