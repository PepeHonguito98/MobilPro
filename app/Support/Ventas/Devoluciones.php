<?php

namespace App\Support\Ventas;

use App\Models\ArticuloInventario;
use App\Models\ClienteMovimiento;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Models\VentaDevolucion;
use App\Models\VentaDevolucionDetalle;
use App\Support\Actividad\EventosNegocio;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa22;
use App\Support\Finanzas\Caja;
use App\Support\Inventario\GarantiasProveedor;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Etapa 22 (D): devoluciones guiadas de ventas.
 *
 * Una devolución es UNA transacción: bloquea la venta, registra qué vuelve y en qué estado,
 * mueve el stock solo de lo aceptado y compensa al cliente de una de tres formas:
 *
 * - saldo: el valor queda a favor en la cuenta corriente (primero cancela lo que la venta
 *   debía; el resto queda como saldo usable en compras futuras con el medio «saldo»).
 * - reintegro: se devuelve dinero por un medio de pago. Con cliente se reintegra como
 *   máximo lo que la venta tiene efectivamente pagado de más (lo demás cancela su deuda).
 * - cambio: devolución + venta nueva en la misma transacción. El crédito de la devolución
 *   paga la venta nueva (medio interno «cambio», sin caja); la diferencia se cobra, y si el
 *   producto nuevo cuesta menos el excedente queda como saldo o se reintegra.
 *
 * Estados de cada ítem: aceptado (vuelve al stock), pendiente_revision, revision_tecnica
 * (separados, sin stock hasta resolverlos) y rechazado (no se acepta: no suma importe ni
 * cuenta como devuelto). Un ítem separado se resuelve después: al stock o descartado.
 *
 * Idempotencia: el formulario manda un token; si llega dos veces se devuelve la devolución
 * ya registrada, sin repetir movimientos.
 */
final class Devoluciones
{
    public const MODALIDADES = ['saldo' => 'Saldo a favor', 'reintegro' => 'Reintegro de dinero', 'cambio' => 'Cambio de producto'];

    /** Destino elegido en el paso 2 → estado del ítem. */
    public const DESTINOS = [
        'stock' => ['aceptado', 'Aceptado para stock'],
        'revision' => ['pendiente_revision', 'Pendiente de revisión'],
        'tecnica' => ['revision_tecnica', 'Revisión técnica'],
        'rechazado' => ['rechazado', 'Rechazado'],
    ];

    public const ESTADOS_ITEM = [
        'aceptado' => 'Volvió al stock',
        'pendiente_revision' => 'Pendiente de revisión',
        'revision_tecnica' => 'En revisión técnica',
        'rechazado' => 'Rechazado',
        'descartado' => 'Descartado (no vuelve al stock)',
    ];

    public const ESTADOS = [
        'aceptada' => 'Aceptada',
        'pendiente_revision' => 'Con ítems en revisión',
        'resuelta' => 'Resuelta',
        'rechazada' => 'Rechazada',
    ];

    /**
     * @param  array{token?: ?string, motivo: string, modalidad: string, medio?: ?string,
     *     items: array<array{detalle_id: int, cantidad: int, destino: string}>,
     *     cambio?: ?array{lineas: array, pagos?: array, descuento?: ?string, descuento_motivo?: ?string, descuento_autorizado_por?: ?string, excedente?: ?string, medio_excedente?: ?string, observaciones?: ?string}}  $datos
     */
    public static function registrar(Venta $venta, array $datos, User $usuario): VentaDevolucion
    {
        Etapa22::exigir();
        $token = isset($datos['token']) && $datos['token'] !== '' ? (string) $datos['token'] : null;
        if ($token && ($ya = VentaDevolucion::query()->where('token', $token)->first())) {
            return $ya;
        }

        return DB::transaction(function () use ($venta, $datos, $usuario, $token) {
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);
            if ($token && ($ya = VentaDevolucion::query()->where('token', $token)->first())) {
                return $ya;
            }
            if ($venta->estado === 'anulada') {
                throw ValidationException::withMessages(['items' => 'La venta está anulada.']);
            }
            $modalidad = $datos['modalidad'];
            if (! isset(self::MODALIDADES[$modalidad])) {
                throw ValidationException::withMessages(['modalidad' => 'Elegí cómo se compensa la devolución.']);
            }
            $cliente = $venta->cliente_id ? $venta->cliente : null;
            if ($modalidad === 'saldo' && $cliente === null) {
                throw ValidationException::withMessages(['modalidad' => 'Una venta sin cliente no tiene cuenta donde dejar saldo: elegí reintegro o cambio.']);
            }
            $items = collect($datos['items'])->filter(fn ($i) => (int) $i['cantidad'] > 0)->values();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Indicá qué productos se devuelven.']);
            }

            $devolucion = $venta->devoluciones()->create([
                'user_id' => $usuario->id, 'motivo' => $datos['motivo'], 'importe' => '0.00',
                'modalidad' => $modalidad, 'estado' => 'aceptada', 'token' => $token,
            ]);
            $importe = '0.00';
            $pendientes = false;
            $aceptados = 0;
            foreach ($items as $n => $item) {
                $destino = $item['destino'];
                if (! isset(self::DESTINOS[$destino])) {
                    throw ValidationException::withMessages(["items.{$n}.destino" => 'Elegí el estado del producto.']);
                }
                $detalle = VentaDetalle::query()->where('venta_id', $venta->id)->lockForUpdate()->findOrFail($item['detalle_id']);
                $disponible = $detalle->cantidad - $detalle->cantidad_devuelta;
                if ((int) $item['cantidad'] > $disponible) {
                    throw ValidationException::withMessages(["items.{$n}.cantidad" => "De «{$detalle->descripcion}» se pueden devolver {$disponible}."]);
                }
                $estado = self::DESTINOS[$destino][0];
                $valor = '0.00';
                if ($estado !== 'rechazado') {
                    $valor = Dinero::prorratear(
                        Dinero::multiplicar((string) $item['cantidad'], Dinero::normalizar($detalle->getRawOriginal('precio_unitario'))),
                        Dinero::normalizar($venta->getRawOriginal('total')),
                        Dinero::normalizar($venta->getRawOriginal('subtotal')),
                    );
                    $importe = Dinero::sumar($importe, $valor);
                    $detalle->increment('cantidad_devuelta', (int) $item['cantidad']);
                    $aceptados++;
                }
                $pendientes = $pendientes || in_array($estado, ['pendiente_revision', 'revision_tecnica'], true);
                $devolucion->detalles()->create([
                    'venta_detalle_id' => $detalle->id, 'cantidad' => $item['cantidad'], 'destino' => $destino,
                    'importe' => $valor, 'estado' => $estado,
                ]);
                if ($estado === 'aceptado' && ($producto = $detalle->producto())) {
                    Stock::mover($producto, (int) $item['cantidad'], 'devolucion_venta', $devolucion, $usuario, "Devolución {$venta->numero}", "items.{$n}.cantidad",
                        deshace: Stock::originales($producto, $venta, ['venta']));
                }
            }
            $devolucion->update([
                'importe' => $importe,
                'estado' => $aceptados === 0 ? 'rechazada' : ($pendientes ? 'pendiente_revision' : 'aceptada'),
            ]);
            EventosNegocio::ventaDevolucion($venta, $usuario);

            if ($modalidad === 'cambio') {
                self::cambio($venta, $devolucion, $importe, $datos, $usuario);
            } elseif (Dinero::esPositivo($importe)) {
                self::compensar($venta, $devolucion, $importe, $modalidad, $datos['medio'] ?? null, $datos['motivo'], $usuario,
                    isset($datos['cuenta_financiera_id']) ? (int) $datos['cuenta_financiera_id'] : null);
            }

            return $devolucion->fresh();
        });
    }

    /**
     * Saldo a favor o reintegro de dinero. Devuelve el crédito que la venta tiene disponible
     * (lo pagado de más después de la devolución), útil para el cambio.
     */
    private static function compensar(Venta $venta, VentaDevolucion $devolucion, string $importe, string $modalidad, ?string $medio, string $motivo, User $usuario, ?int $cuentaId = null): string
    {
        if ($venta->cliente_id === null) {
            // Sin cliente la venta se cobró completa: se reintegra todo por el medio elegido.
            if ($medio === null) {
                throw ValidationException::withMessages(['medio' => 'Elegí por qué medio se reintegra el dinero.']);
            }
            Caja::registrar([
                'tipo' => 'reintegro_venta', 'importe' => $importe, 'medio' => $medio, 'concepto' => "Devolución {$venta->numero}",
                'observaciones' => $motivo, 'origen' => $venta, 'referencia' => $devolucion, 'cuenta_financiera_id' => $cuentaId,
            ], $usuario);

            return '0.00';
        }

        $cliente = $venta->cliente;
        $mov = CuentaCorriente::registrar($cliente, [
            'tipo' => 'ajuste', 'sentido' => 'a_favor', 'importe' => $importe,
            'concepto' => "Devolución {$venta->numero}", 'observaciones' => $motivo,
        ], $usuario, $venta);
        $devolucion->update(['movimiento_id' => $mov->id]);

        if ($modalidad === 'reintegro') {
            // Solo se reintegra lo efectivamente pagado de más por esta venta y disponible en la cuenta.
            $global = CuentaCorriente::resumen(CuentaCorriente::saldo($cliente->id), 1)['a_favor'];
            $reintegro = Dinero::minimo(Dinero::minimo($importe, CuentaCorriente::totalesDeOrigen($venta)['a_favor']), $global);
            if (Dinero::esPositivo($reintegro)) {
                if ($medio === null) {
                    throw ValidationException::withMessages(['medio' => 'Elegí por qué medio se reintegra el dinero.']);
                }
                $sale = CuentaCorriente::registrar($cliente, [
                    'tipo' => 'devolucion', 'importe' => $reintegro,
                    'concepto' => "Reintegro por devolución {$venta->numero}", 'observaciones' => $motivo,
                ], $usuario, $venta);
                Caja::registrar([
                    'tipo' => 'reintegro_venta', 'importe' => $reintegro, 'medio' => $medio, 'concepto' => "Devolución {$venta->numero}",
                    'observaciones' => $motivo, 'origen' => $venta, 'referencia' => $devolucion, 'cliente_movimiento_id' => $sale->id,
                    'cuenta_financiera_id' => $cuentaId,
                ], $usuario);
            }
        }
        $venta->update(['estado' => Dinero::esPositivo(CuentaCorriente::totalesDeOrigen($venta)['pendiente']) ? 'pendiente' : 'pagada']);

        return CuentaCorriente::totalesDeOrigen($venta)['a_favor'];
    }

    /** Cambio: la venta nueva se paga con el crédito de la devolución; la diferencia se cobra o se compensa. */
    private static function cambio(Venta $venta, VentaDevolucion $devolucion, string $importe, array $datos, User $usuario): void
    {
        $c = $datos['cambio'] ?? null;
        if (! is_array($c) || empty($c['lineas'])) {
            throw ValidationException::withMessages(['cambio' => 'Elegí los productos que se lleva a cambio.']);
        }
        if (! $usuario->can('ventas.crear')) {
            throw ValidationException::withMessages(['cambio' => 'Un cambio registra una venta nueva: necesitás permiso para vender.']);
        }
        // Crédito usable: sin cliente, todo el valor devuelto (la venta se cobró completa);
        // con cliente, lo que la venta queda pagando de más (si debía, la devolución primero cancela esa deuda).
        $credito = $venta->cliente_id === null ? $importe
            : (Dinero::esPositivo($importe) ? Dinero::minimo($importe, self::compensar($venta, $devolucion, $importe, 'saldo', null, $datos['motivo'], $usuario)) : '0.00');

        $pagos = collect($c['pagos'] ?? [])->filter(fn ($p) => Dinero::esPositivo(Dinero::normalizar($p['importe'] ?? '0')))
            ->map(fn ($p) => ['medio' => $p['medio'], 'importe' => Dinero::normalizar($p['importe']), 'cuenta_financiera_id' => $p['cuenta_financiera_id'] ?? null])->values()->all();
        $venta2 = RegistroVentas::confirmar([
            'cliente_id' => $venta->cliente_id,
            'lineas' => $c['lineas'],
            'descuento' => $c['descuento'] ?? '0.00',
            'descuento_motivo' => $c['descuento_motivo'] ?? null,
            'descuento_autorizado_por' => $c['descuento_autorizado_por'] ?? null,
            'pagos' => $pagos,
            'observaciones' => trim("Cambio por la devolución de la venta {$venta->numero}. ".($c['observaciones'] ?? '')),
        ], $usuario, $credito);
        $aplicado = $venta2->pagos()->where('medio', RegistroVentas::MEDIO_CAMBIO)->get()
            ->reduce(fn ($t, $p) => Dinero::sumar($t, Dinero::normalizar($p->getRawOriginal('importe'))), '0.00');
        $excedente = Dinero::restar($credito, $aplicado);
        $devolucion->update(['venta_cambio_id' => $venta2->id]);

        if (Dinero::esPositivo($excedente)) {
            $destino = $venta->cliente_id === null ? 'reintegro' : ($c['excedente'] ?? 'saldo');
            if ($destino === 'reintegro') {
                $medio = $c['medio_excedente'] ?? null;
                if ($medio === null) {
                    throw ValidationException::withMessages(['medio_excedente' => 'El producto nuevo cuesta menos: elegí por qué medio se reintegra la diferencia.']);
                }
                $sale = null;
                if ($venta->cliente_id) {
                    $sale = CuentaCorriente::registrar($venta->cliente, [
                        'tipo' => 'devolucion', 'importe' => $excedente,
                        'concepto' => "Reintegro por cambio {$venta->numero}", 'observaciones' => $datos['motivo'],
                    ], $usuario, $venta);
                }
                Caja::registrar([
                    'tipo' => 'reintegro_venta', 'importe' => $excedente, 'medio' => $medio, 'concepto' => "Diferencia de cambio {$venta->numero}",
                    'observaciones' => $datos['motivo'], 'origen' => $venta, 'referencia' => $devolucion, 'cliente_movimiento_id' => $sale?->id,
                    'cuenta_financiera_id' => isset($c['cuenta_excedente_id']) ? (int) $c['cuenta_excedente_id'] : null,
                ], $usuario);
            }
            // Con cliente y destino «saldo» no hay que hacer nada: el excedente ya está a su favor.
        }
    }

    /** Resuelve un ítem separado: vuelve al stock, se descarta o (D2) va al proveedor por garantía. */
    public static function resolverItem(VentaDevolucionDetalle $item, string $resultado, string $resolucion, User $usuario): void
    {
        Etapa22::exigir();
        if (! in_array($resultado, ['stock', 'descartado', 'proveedor'], true)) {
            throw ValidationException::withMessages(['resultado' => 'Elegí si vuelve al stock o se descarta.']);
        }
        if (mb_strlen(trim($resolucion)) < 3) {
            throw ValidationException::withMessages(['resolucion' => 'Contá qué se revisó.']);
        }
        DB::transaction(function () use ($item, $resultado, $resolucion, $usuario) {
            $item = VentaDevolucionDetalle::query()->lockForUpdate()->findOrFail($item->id);
            if (! in_array($item->estado, ['pendiente_revision', 'revision_tecnica'], true)) {
                throw ValidationException::withMessages(['resultado' => 'Este producto ya fue resuelto.']);
            }
            $devolucion = VentaDevolucion::query()->lockForUpdate()->findOrFail($item->devolucion_id);
            $venta = Venta::query()->findOrFail($devolucion->venta_id);
            if ($resultado === 'stock' && ($producto = VentaDetalle::query()->findOrFail($item->venta_detalle_id)->producto())) {
                Stock::mover($producto, (int) $item->cantidad, 'devolucion_venta', $devolucion, $usuario, "Devolución {$venta->numero} (revisado)",
                    deshace: Stock::originales($producto, $venta, ['venta']));
            }
            if ($resultado === 'proveedor') {
                // D2: no vuelve al stock; queda apartado para devolver al proveedor (se ve en Faltantes).
                $producto = VentaDetalle::query()->findOrFail($item->venta_detalle_id)->producto();
                if (! $producto instanceof ArticuloInventario) {
                    throw ValidationException::withMessages(['resultado' => 'Solo un repuesto del inventario se devuelve al proveedor por garantía.']);
                }
                GarantiasProveedor::desdeVenta($item, $producto, $resolucion, $usuario);
                $resolucion = 'Al proveedor por garantía: '.trim($resolucion);
            }
            $item->forceFill([
                'estado' => $resultado === 'stock' ? 'aceptado' : 'descartado',
                'resuelto_por' => $usuario->id, 'resuelto_at' => now(), 'resolucion' => mb_substr(trim($resolucion), 0, 255),
            ])->save();
            if (VentaDevolucionDetalle::query()->where('devolucion_id', $devolucion->id)->whereIn('estado', ['pendiente_revision', 'revision_tecnica'])->doesntExist()) {
                $devolucion->update(['estado' => 'resuelta']);
            }
        });
    }

    /** Saldo a favor disponible del cliente (para usarlo en una venta). */
    public static function saldoDisponible(int $clienteId): string
    {
        return CuentaCorriente::resumen(CuentaCorriente::saldo($clienteId), 1)['a_favor'];
    }

    /** Aplicaciones de saldo de un cliente (origen, importe, venta donde se usó). */
    public static function aplicaciones(int $clienteId): array
    {
        return ClienteMovimiento::query()->where('cliente_id', $clienteId)->where('tipo', 'aplicacion')->where('signo', 1)
            ->orderByDesc('id')->limit(50)->get()
            ->map(fn (ClienteMovimiento $m) => ['id' => $m->id, 'fecha' => $m->fecha?->format('d/m/Y'), 'concepto' => $m->concepto,
                'importe' => Dinero::normalizar($m->getRawOriginal('importe')), 'venta_id' => $m->origen_type === 'venta' ? $m->origen_id : null,
                'revertido' => $m->reversion()->exists()])->all();
    }
}
