<?php

namespace App\Support\Ventas;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\EquipoVenta;
use App\Models\MedioPago;
use App\Models\Pedido;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Models\VentaPago;
use App\Support\Actividad\EventosNegocio;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Excedente;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Costos;
use App\Support\Impuestos\Desglose;
use App\Support\Inventario\Recuentos;
use App\Support\Inventario\Stock;
use App\Support\Inventario\ValoresArticulo;
use App\Support\Numerador;
use App\Support\Proveedores\CostosProveedor;
use App\Support\Tesoreria\CuentasPorCategoria;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ventas de módulos (articulos_inventario) y equipos (equipos_venta).
 *
 * Confirmar es UNA transacción: bloquea cada producto (en orden fijo, para no trabarse
 * con otra venta simultánea), controla el stock, descuenta de la tabla que corresponde,
 * registra un movimiento de stock por línea y, con cliente, el cargo y los pagos en su
 * cuenta corriente (origen = la venta). Si algo falla, no queda nada.
 *
 * Precios: los define Laravel (precio de venta del inventario en ese momento) y quedan
 * guardados en la línea; cambiar el precio del inventario después no cambia la venta.
 * Solo un equipo con precio «A definir» admite que el vendedor escriba el precio.
 */
final class RegistroVentas
{
    /** Etapa 22: medios internos (no son dinero: no pasan por la caja). */
    public const MEDIO_SALDO = Excedente::MEDIO_BILLETERA;

    public const MEDIO_CAMBIO = 'cambio';

    /** Complemento P01: línea «Otro» (descripción escrita, sin producto del inventario ni stock). */
    public const LINEA_OTRO = 'otro';

    public const MEDIOS_INTERNOS = [self::MEDIO_SALDO => 'Billetera del cliente', self::MEDIO_CAMBIO => 'Crédito por cambio'];

    /**
     * @param  array{cliente_id?: ?int, lineas: array<array{tipo: string, id: int, cantidad: int, precio?: ?string}>, descuento?: ?string,
     *     descuento_motivo?: ?string, descuento_autorizado_por?: ?string, pagos?: array<array{medio: string, importe: string}>, observaciones?: ?string,
     *     excedente?: ?string}  $datos  excedente: qué hacer si los pagos superan el total (Excedente::DESTINOS)
     * @param  ?int  $pedidoId  entrega de un pedido (Pedidos::entregar): vale el precio pactado de cada línea y sus
     *                          unidades reservadas se pueden vender
     */
    public static function confirmar(array $datos, User $usuario, ?string $creditoCambio = null, bool $conRecuento = false, ?int $pedidoId = null): Venta
    {
        return DB::transaction(function () use ($datos, $usuario, $creditoCambio, $conRecuento, $pedidoId) {
            $cliente = ! empty($datos['cliente_id']) ? Cliente::findOrFail($datos['cliente_id']) : null;

            // Una línea por producto (si se agregó dos veces, se suman las cantidades), en orden fijo.
            // Las líneas «Otro» no se agrupan: cada una es lo que se escribió (complemento P01).
            // «indice» conserva la posición original de la primera aparición (para marcar la línea correcta).
            $lineas = collect($datos['lineas'])
                ->map(fn ($l, $n) => $l + ['indice' => $n])
                ->groupBy(fn ($l, $n) => $l['tipo'] === self::LINEA_OTRO ? sprintf('%s:%05d', self::LINEA_OTRO, $n) : $l['tipo'].':'.$l['id'].':'.($l['proveedor_id'] ?? ''))
                ->map(fn ($grupo) => ['tipo' => $grupo[0]['tipo'], 'id' => (int) ($grupo[0]['id'] ?? 0), 'cantidad' => $grupo->sum('cantidad'), 'precio' => $grupo[0]['precio'] ?? null,
                    'proveedor_id' => ($grupo[0]['proveedor_id'] ?? null) === null || $grupo[0]['proveedor_id'] === '' ? null : (int) $grupo[0]['proveedor_id'],
                    'descripcion' => $grupo[0]['descripcion'] ?? null, 'indice' => $grupo[0]['indice'],
                    'existentes' => $grupo->pluck('existentes')->first(fn ($e) => $e !== null && $e !== '')])
                ->sortKeys()->values();

            $detalles = [];
            $subtotal = '0.00';
            foreach ($lineas as $i => $l) {
                if ($l['tipo'] === self::LINEA_OTRO) {
                    $descripcion = trim(preg_replace('/\s+/u', ' ', (string) $l['descripcion']));
                    if ($l['proveedor_id'] !== null && (! StockProveedores::migrada() || ! DB::table('proveedores')->where('id', $l['proveedor_id'])->exists())) {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}" => 'El proveedor elegido ya no existe: elegí otro.']);
                    }
                    $precio = $l['precio'] ?? null;
                    if ($descripcion === '') {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}" => 'Escribí qué se vende en la línea «Otro».']);
                    }
                    if ($precio === null || ! Dinero::esPositivo($precio)) {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}" => "Indicá el precio de «{$descripcion}»."]);
                    }
                    $precio = Dinero::normalizar($precio);
                    $importe = Dinero::multiplicar((string) $l['cantidad'], $precio);
                    $subtotal = Dinero::sumar($subtotal, $importe);
                    $detalles[] = [null, ['descripcion' => mb_substr($descripcion, 0, 255)] + $l, $precio, $importe, $l['indice']];

                    continue;
                }
                $producto = $l['tipo'] === 'equipo' ? EquipoVenta::findOrFail($l['id']) : ArticuloInventario::findOrFail($l['id']);
                if ($producto instanceof ArticuloInventario && ! $producto->activo) {
                    throw ValidationException::withMessages(["lineas.{$l['indice']}" => 'El artículo «'.Stock::nombre($producto).'» está inactivo.']);
                }
                $precio = $producto->getRawOriginal('precio_venta');
                // Proveedor elegido: cualquiera del registro. En un artículo que ya lo tiene, su precio de venta.
                if ($l['proveedor_id'] !== null) {
                    if (! StockProveedores::migrada() || ! DB::table('proveedores')->where('id', $l['proveedor_id'])->exists()) {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}" => 'El proveedor elegido ya no existe: elegí otro.']);
                    }
                    $suyo = $producto instanceof ArticuloInventario
                        ? DB::table('articulo_proveedor')->where('articulo_inventario_id', $producto->id)->where('proveedor_id', $l['proveedor_id'])->value('precio_venta')
                        : null;
                    if ($suyo !== null) {
                        $precio = (string) $suyo;
                    }
                }
                if ($pedidoId !== null && ($l['precio'] ?? null) !== null && Dinero::esPositivo($l['precio'])) {
                    $precio = $l['precio'];
                }
                if ($precio === null) {
                    // Solo equipos con precio "A definir": el precio lo indica el vendedor.
                    $precio = $l['precio'] ?? null;
                    if ($precio === null || ! Dinero::esPositivo($precio)) {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}" => '«'.Stock::nombre($producto).'» no tiene precio de venta: indicá el precio.']);
                    }
                }
                $precio = Dinero::normalizar($precio);
                $importe = Dinero::multiplicar((string) $l['cantidad'], $precio);
                $subtotal = Dinero::sumar($subtotal, $importe);
                // Recuento de stock abierto en su categoría y artículo sin contar: hay que cargar cuántos hay antes de vender.
                $l['recuento'] = $conRecuento && $producto instanceof ArticuloInventario ? Recuentos::pendiente($producto) : null;
                if ($l['recuento'] !== null) {
                    $existentes = $l['existentes'] ?? null;
                    if ($existentes === null || ! preg_match('/^\d{1,6}$/', (string) $existentes)) {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}.existentes" => 'Recuento en curso: contá cuántas unidades de «'.Stock::nombre($producto).'» hay antes de vender.']);
                    }
                    if ((int) $existentes < $l['cantidad']) {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}.existentes" => "Contaste {$existentes} y se venden {$l['cantidad']}: no alcanza."]);
                    }
                }
                // Pedidos: lo apartado para otro cliente no se vende.
                if ($producto instanceof ArticuloInventario && ($reservado = Pedidos::reservadoDe($producto->id, $pedidoId)) > 0
                    && (int) $producto->stock - $reservado < $l['cantidad']) {
                    $libres = max(0, (int) $producto->stock - $reservado);
                    $numeros = collect(Pedidos::reservasDe([$producto->id])[$producto->id] ?? [])->reject(fn ($r) => $r['id'] === $pedidoId)->pluck('numero')->join(', ');
                    throw ValidationException::withMessages(["lineas.{$l['indice']}" => 'De «'.Stock::nombre($producto)."» hay {$producto->stock} y {$reservado} están reservadas para {$numeros}: se pueden vender {$libres}."]);
                }
                $detalles[] = [$producto, $l, $precio, $importe, $l['indice']];
            }

            $descuento = $datos['descuento'] ?? '0.00';
            if (Dinero::comparar($descuento, $subtotal) > 0) {
                throw ValidationException::withMessages(['descuento' => 'El descuento no puede superar el subtotal.']);
            }
            $total = Dinero::restar($subtotal, $descuento);
            // Etapa 3A: alícuota elegida a mano; con importe neto, el total de la venta suma el impuesto.
            $desglose = Desglose::plan($total, $datos['alicuota_id'] ?? null, $datos['importe_modo'] ?? null);
            $total = $desglose['total'] ?? $total;
            $pagos = collect($datos['pagos'] ?? [])->filter(fn ($p) => Dinero::esPositivo($p['importe']))->values();
            // Etapa 22: el medio «cambio» solo lo usa una devolución por cambio (crédito ya calculado).
            if ($pagos->contains(fn ($p) => $p['medio'] === self::MEDIO_CAMBIO)) {
                throw ValidationException::withMessages(['pagos' => 'El crédito por cambio se aplica desde la devolución.']);
            }
            if ($creditoCambio !== null && Dinero::esPositivo($creditoCambio)) {
                $pagos->prepend(['medio' => self::MEDIO_CAMBIO, 'importe' => Dinero::minimo($creditoCambio, $total)]);
            }
            $usaSaldo = $pagos->filter(fn ($p) => $p['medio'] === self::MEDIO_SALDO)->reduce(fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
            if (Dinero::esPositivo($usaSaldo)) {
                Etapa22::exigir();
                if ($cliente === null) {
                    throw ValidationException::withMessages(['pagos' => 'La billetera solo se usa en ventas con cliente.']);
                }
                // Disponible ANTES del cargo de esta venta, con la cuenta bloqueada.
                Cliente::query()->whereKey($cliente->id)->lockForUpdate()->first();
                // Billetera: todo su dinero a favor, sin descontar lo que debe de otras operaciones. Al entregar un
                // pedido suma su propia seña.
                $disponible = Billetera::disponible($cliente->id, $pedidoId !== null ? Pedido::query()->find($pedidoId) : null);
                if (Dinero::comparar($usaSaldo, $disponible) > 0) {
                    throw ValidationException::withMessages(['pagos' => 'El cliente tiene '.Dinero::formatear($disponible).' en su billetera.']);
                }
            }
            $pagado = $pagos->reduce(fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
            // Con billetera y pago de más: o se usa menos billetera o se da vuelto («a cuenta» sería lo mismo que usar menos
            // billetera, con un ida y vuelta por la caja).
            if (Dinero::esPositivo($usaSaldo) && Dinero::comparar($pagado, $total) > 0
                && ! in_array($datos['excedente'] ?? null, [Excedente::MENOS_BILLETERA, Excedente::VUELTO], true)) {
                throw ValidationException::withMessages(['pagos' => 'El pago supera el total en '.Dinero::formatear(Dinero::restar($pagado, $total)).': elegí usar menos de la billetera o dar el vuelto.']);
            }
            // Pago mayor que el total: vuelto o a cuenta del cliente, según lo que se eligió.
            $reparto = ['pagos' => $pagos->all(), 'excedente' => '0.00', 'vuelto' => '0.00', 'a_cuenta' => []];
            if (Dinero::comparar($pagado, $total) > 0) {
                $reparto = Excedente::repartir($pagos->all(), $total, $datos['excedente'] ?? null, $cliente !== null);
                $pagos = collect($reparto['pagos']);
                $pagado = $pagos->reduce(fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
            }
            $nota = Excedente::nota($reparto);
            if ($cliente === null && Dinero::comparar($pagado, $total) !== 0) {
                throw ValidationException::withMessages(['pagos' => 'Una venta sin cliente se cobra completa: los pagos tienen que sumar '.Dinero::formatear($total).'.']);
            }

            $venta = Venta::create([
                'numero' => Numerador::siguiente(Numerador::VENTA),
                'fecha' => now(CuentaCorriente::ZONA)->startOfMinute(),
                'cliente_id' => $cliente?->id,
                'user_id' => $usuario->id,
                'subtotal' => $subtotal,
                'descuento' => $descuento,
                'descuento_motivo' => Dinero::esPositivo($descuento) ? ($datos['descuento_motivo'] ?? null) : null,
                'descuento_autorizado_por' => Dinero::esPositivo($descuento) ? ($datos['descuento_autorizado_por'] ?? null) : null,
                'total' => $total,
                'estado' => Dinero::comparar($pagado, $total) >= 0 ? 'pagada' : 'pendiente',
                'observaciones' => $nota === null ? ($datos['observaciones'] ?? null)
                    : trim(trim((string) ($datos['observaciones'] ?? '')).'
'.$nota),
            ]);

            if ($desglose !== null) {
                Desglose::registrar($venta, $desglose['lineas'], $desglose['total'], $usuario);
            }

            foreach ($detalles as [$producto, $l, $precio, $importe, $i]) {
                if ($producto === null) {
                    // Línea «Otro»: solo queda escrita en el detalle (sin producto, costo ni movimiento de stock).
                    $venta->detalles()->create([
                        ...(($l['proveedor_id'] ?? null) !== null ? ['proveedor_id' => $l['proveedor_id']] : []),
                        'producto_tipo' => self::LINEA_OTRO,
                        'producto_id' => null,
                        'descripcion' => $l['descripcion'],
                        'condicion' => null,
                        'cantidad' => $l['cantidad'],
                        'precio_unitario' => $precio,
                        'subtotal' => $importe,
                        'costo_unitario' => null,
                    ]);

                    continue;
                }
                $conProveedor = ($l['proveedor_id'] ?? null) !== null;
                // Stock por proveedor: solo los artículos del inventario. En un equipo el proveedor queda anotado.
                $deArticulo = $conProveedor && $producto instanceof ArticuloInventario;
                $venta->detalles()->create([
                    ...($conProveedor ? ['proveedor_id' => $l['proveedor_id']] : []),
                    'producto_tipo' => $l['tipo'],
                    'producto_id' => $producto->id,
                    'descripcion' => Stock::nombre($producto),
                    'condicion' => $producto instanceof EquipoVenta ? $producto->condicion : null,
                    'cantidad' => $l['cantidad'],
                    'precio_unitario' => $precio,
                    'subtotal' => $importe,
                    // Etapa 19C: costo de ese momento (null si el ítem no tiene costo registrado).
                    // Con un proveedor elegido, su costo en pesos (si lo tiene).
                    'costo_unitario' => ($deArticulo ? (CostosProveedor::porProveedor([$producto->id])[$producto->id][$l['proveedor_id']]['pesos'] ?? null) : null)
                        ?? Costos::actual($l['tipo'], $producto->id),
                ]);
                if (($l['recuento'] ?? null) !== null) {
                    // Primero el conteo (ajusta el stock a lo que hay) y después la venta lo descuenta.
                    Recuentos::contar($l['recuento'], $producto, (int) $l['existentes'], $usuario, 'venta', $venta, "lineas.{$i}.existentes");
                }
                // Con un proveedor elegido sale primero lo que hay de él; lo que falte, en el orden de siempre.
                $deEl = $deArticulo ? min($l['cantidad'], (int) DB::table('stock_proveedor')->where('articulo_inventario_id', $producto->id)
                    ->where('proveedor_id', $l['proveedor_id'])->value('cantidad')) : 0;
                if ($deEl > 0) {
                    Stock::mover($producto, -$deEl, 'venta', $venta, $usuario, "Venta {$venta->numero}", "lineas.{$i}", $l['proveedor_id']);
                }
                if ($l['cantidad'] - $deEl > 0) {
                    Stock::mover($producto, -($l['cantidad'] - $deEl), 'venta', $venta, $usuario, "Venta {$venta->numero}", "lineas.{$i}");
                }
                // El proveedor elegido queda en el artículo y pasa a ser el preferido (si tiene precio, el artículo toma
                // el suyo). Al entregar un pedido el proveedor es el de su compra, no una elección: el preferido no cambia.
                if ($deArticulo && $pedidoId === null && Stock::proveedorPrincipal($producto->id) !== $l['proveedor_id']) {
                    if (! DB::table('articulo_proveedor')->where('articulo_inventario_id', $producto->id)->where('proveedor_id', $l['proveedor_id'])->exists()) {
                        DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $producto->id, 'proveedor_id' => $l['proveedor_id'], 'preferido' => false,
                            'created_at' => now(), 'updated_at' => now()]);
                    }
                    ValoresArticulo::elegirProveedor($producto, $l['proveedor_id'], $usuario);
                }
            }

            if ($cliente && Dinero::esPositivo($total)) {
                $cargo = CuentaCorriente::registrar($cliente, ['tipo' => 'cargo', 'importe' => $total, 'concepto' => "Venta {$venta->numero}"], $usuario, $venta);
                $venta->update(['cargo_movimiento_id' => $cargo->id]);
            }
            EventosNegocio::ventaRegistrada($venta, $usuario);
            $operacion = $pagos->count() + count($reparto['a_cuenta']) > 1 ? Caja::nuevaOperacion() : null;
            foreach ($pagos as $p) {
                self::guardarPago($venta, $cliente, $p['medio'], $p['importe'], $usuario, $operacion, $p['nota'] ?? null,
                    isset($p['cuenta_financiera_id']) ? (int) $p['cuenta_financiera_id'] : null, $p['llegada'] ?? null);
            }
            if ($cliente && $reparto['a_cuenta'] !== []) {
                Excedente::acreditar($cliente, $reparto['a_cuenta'], "Venta {$venta->numero}", $usuario, $venta, $operacion);
            }

            return $venta;
        });
    }

    /** Pago posterior de una venta con saldo pendiente. */
    public static function registrarPago(Venta $venta, string $medio, string $importe, User $usuario, ?int $cuentaId = null, ?string $llegada = null): void
    {
        DB::transaction(function () use ($venta, $medio, $importe, $usuario, $cuentaId, $llegada) {
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);
            if ($venta->estado === 'anulada') {
                throw ValidationException::withMessages(['importe' => 'La venta está anulada.']);
            }
            if ($venta->cliente_id === null) {
                throw ValidationException::withMessages(['importe' => 'Una venta sin cliente ya se cobró completa.']);
            }
            if ($medio === self::MEDIO_CAMBIO) {
                throw ValidationException::withMessages(['medio' => 'El crédito por cambio se aplica desde la devolución.']);
            }
            if ($medio === self::MEDIO_SALDO) {
                Etapa22::exigir();
                Cliente::query()->whereKey($venta->cliente_id)->lockForUpdate()->first();
                $t = CuentaCorriente::totalesDeOrigen($venta);
                // La billetera no descuenta lo que debe (tampoco esta venta).
                $tope = Dinero::minimo(Billetera::disponible($venta->cliente_id), $t['pendiente']);
                if (Dinero::comparar($importe, $tope) > 0) {
                    throw ValidationException::withMessages(['importe' => 'Con la billetera del cliente se pueden aplicar hasta '.Dinero::formatear($tope).'.']);
                }
            }
            self::guardarPago($venta, $venta->cliente, $medio, $importe, $usuario, null, null, $cuentaId, $llegada);
            $venta->update(['estado' => Dinero::esPositivo(CuentaCorriente::totalesDeOrigen($venta)['pendiente']) ? 'pendiente' : 'pagada']);
        });
    }

    /**
     * Anulación: la venta queda registrada como anulada (no se borra). El stock pendiente de
     * devolver vuelve (o queda separado para revisión) con movimientos inversos, y en la
     * cuenta corriente se revierten el cargo y los pagos de la venta. No se anula dos veces.
     */
    public static function anular(Venta $venta, string $motivo, bool $vuelveAlStock, User $usuario): void
    {
        DB::transaction(function () use ($venta, $motivo, $vuelveAlStock, $usuario) {
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);
            if ($venta->estado === 'anulada') {
                throw ValidationException::withMessages(['motivo' => 'La venta ya está anulada.']);
            }
            if ($venta->cliente_id === null && $venta->pagos()->where('medio', self::MEDIO_CAMBIO)->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Esta venta salió de un cambio sin cliente: para deshacerla registrá una devolución.']);
            }
            if ($vuelveAlStock) {
                foreach ($venta->detalles as $d) {
                    $pendiente = $d->cantidad - $d->cantidad_devuelta;
                    if ($pendiente > 0 && ($producto = $d->producto())) {
                        Stock::mover($producto, $pendiente, 'anulacion_venta', $venta, $usuario, "Anulación {$venta->numero}",
                            deshace: Stock::originales($producto, $venta, ['venta']));
                    }
                }
            }
            if ($venta->cliente_id) {
                $movimientos = ClienteMovimiento::query()->where('origen_type', 'venta')->where('origen_id', $venta->id)
                    ->where('tipo', '!=', 'reversion')->whereDoesntHave('reversion')->with('cliente')->orderBy('id')->get();
                foreach ($movimientos as $m) {
                    // El del movimiento: el cliente de la venta pudo cambiar (MODO AVATAR).
                    CuentaCorriente::revertir($m->cliente, $m, "Anulación de la venta {$venta->numero}: {$motivo}", $usuario);
                }
                // Etapa 22: la contrapartida de cada saldo aplicado (origen = el pago) también se revierte,
                // así el saldo a favor vuelve a estar disponible y no se descuenta dos veces.
                $contrapartidas = ClienteMovimiento::query()->where('origen_type', (new VentaPago)->getMorphClass())
                    ->whereIn('origen_id', $venta->pagos()->pluck('id'))->where('tipo', 'aplicacion')->whereDoesntHave('reversion')->get();
                foreach ($contrapartidas as $m) {
                    CuentaCorriente::revertir($m->cliente, $m, "Anulación de la venta {$venta->numero}: {$motivo}", $usuario);
                }
            }
            // Etapa 17A: lo cobrado se reintegra. Con cliente ya lo revirtió la cuenta corriente
            // (Caja::alRevertirCuenta); sin cliente se revierte acá cada cobro de caja.
            foreach ($venta->pagos as $pago) {
                Caja::revertirDe($pago, 'cobro_venta', "Anulación de la venta {$venta->numero}: {$motivo}", $usuario);
            }
            // Lo que ya se había reintegrado por una devolución también se revierte: si no, saldría dos veces de la caja.
            // Con cliente ya lo revirtió su cuenta corriente.
            foreach ($venta->devoluciones as $devolucion) {
                Caja::revertirDe($devolucion, 'reintegro_venta', "Anulación de la venta {$venta->numero}: {$motivo}", $usuario);
            }
            $venta->update([
                'estado' => 'anulada',
                'anulada_at' => now(),
                'anulada_por' => $usuario->id,
                'anulacion_motivo' => $motivo.($vuelveAlStock ? '' : ' (los productos quedaron separados para revisión)'),
            ]);
            EventosNegocio::ventaAnulada($venta, $usuario);
        });
    }

    /**
     * Devolución parcial. Cada producto devuelto vuelve al stock o queda separado para
     * revisión (sin movimiento de stock). No se devuelve más de lo vendido (ni dos veces).
     * Con cliente: el valor devuelto (prorrateado si hubo descuento) queda como ajuste a su favor.
     *
     * @param  array<array{detalle_id: int, cantidad: int, destino: string}>  $items
     */
    public static function devolver(Venta $venta, array $items, string $motivo, User $usuario, ?string $medio = null): void
    {
        if (Etapa22::migrada()) {
            Devoluciones::registrar($venta, ['motivo' => $motivo, 'items' => $items, 'medio' => $medio,
                'modalidad' => $venta->cliente_id ? 'saldo' : 'reintegro'], $usuario);

            return;
        }
        DB::transaction(function () use ($venta, $items, $motivo, $usuario, $medio) {
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);
            if ($venta->estado === 'anulada') {
                throw ValidationException::withMessages(['items' => 'La venta está anulada.']);
            }
            $items = collect($items)->filter(fn ($i) => (int) $i['cantidad'] > 0)->values();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Indicá qué productos se devuelven.']);
            }

            $devolucion = $venta->devoluciones()->create(['user_id' => $usuario->id, 'motivo' => $motivo, 'importe' => '0.00']);
            $importe = '0.00';
            foreach ($items as $n => $item) {
                $detalle = VentaDetalle::query()->where('venta_id', $venta->id)->lockForUpdate()->findOrFail($item['detalle_id']);
                $disponible = $detalle->cantidad - $detalle->cantidad_devuelta;
                if ((int) $item['cantidad'] > $disponible) {
                    throw ValidationException::withMessages(["items.{$n}.cantidad" => "De «{$detalle->descripcion}» se pueden devolver {$disponible}."]);
                }
                $valor = Dinero::prorratear(
                    Dinero::multiplicar((string) $item['cantidad'], Dinero::normalizar($detalle->getRawOriginal('precio_unitario'))),
                    Dinero::normalizar($venta->getRawOriginal('total')),
                    Dinero::normalizar($venta->getRawOriginal('subtotal')),
                );
                $importe = Dinero::sumar($importe, $valor);
                $detalle->increment('cantidad_devuelta', (int) $item['cantidad']);
                $devolucion->detalles()->create(['venta_detalle_id' => $detalle->id, 'cantidad' => $item['cantidad'], 'destino' => $item['destino'], 'importe' => $valor]);
                if ($item['destino'] === 'stock' && ($producto = $detalle->producto())) {
                    Stock::mover($producto, (int) $item['cantidad'], 'devolucion_venta', $devolucion, $usuario, "Devolución {$venta->numero}",
                        deshace: Stock::originales($producto, $venta, ['venta']));
                }
            }
            $devolucion->update(['importe' => $importe]);
            EventosNegocio::ventaDevolucion($venta, $usuario);

            if ($venta->cliente_id && Dinero::esPositivo($importe)) {
                $mov = CuentaCorriente::registrar($venta->cliente, [
                    'tipo' => 'ajuste', 'sentido' => 'a_favor', 'importe' => $importe,
                    'concepto' => "Devolución parcial {$venta->numero}", 'observaciones' => $motivo,
                ], $usuario, $venta);
                $devolucion->update(['movimiento_id' => $mov->id]);
                $venta->update(['estado' => Dinero::esPositivo(CuentaCorriente::totalesDeOrigen($venta)['pendiente']) ? 'pendiente' : 'pagada']);
            } elseif (! $venta->cliente_id && Dinero::esPositivo($importe)) {
                // Etapa 17A: sin cliente no hay cuenta donde dejar saldo a favor: el valor se
                // reintegra en dinero, por el medio que se indique.
                if ($medio === null) {
                    throw ValidationException::withMessages(['medio' => 'Elegí por qué medio se reintegra el dinero.']);
                }
                Caja::registrar([
                    'tipo' => 'reintegro_venta', 'importe' => $importe, 'medio' => $medio, 'concepto' => "Devolución {$venta->numero}",
                    'observaciones' => $motivo, 'origen' => $venta, 'referencia' => $devolucion,
                ], $usuario);
            }
        });
    }

    private static function guardarPago(Venta $venta, ?Cliente $cliente, string $medio, string $importe, User $usuario, ?string $operacion = null, ?string $nota = null, ?int $cuentaId = null, ?string $llegada = null): void
    {
        if (isset(self::MEDIOS_INTERNOS[$medio])) {
            self::aplicarCredito($venta, $cliente, $medio, $importe, $usuario);

            return;
        }
        Caja::exigirMedio($medio);
        // Sin cuenta elegida a mano: la cuenta preferida de cada categoría vendida (CuentasPorCategoria). Si la venta mezcla
        // categorías con cuentas distintas, el pago se divide en un pago por cuenta, todos en la misma operación de caja.
        $partes = $cuentaId === null ? CuentasPorCategoria::repartir($venta, $medio, $importe) : [['cuenta' => $cuentaId, 'importe' => $importe]];
        if (count($partes) > 1) {
            $operacion ??= Caja::nuevaOperacion();
        }
        foreach ($partes as $parte) {
            self::guardarParte($venta, $cliente, $medio, $parte['importe'], $usuario, $operacion, $nota, $parte['cuenta'], $llegada);
        }
    }

    /** Un pago de la venta con dinero, a una cuenta (null = la por defecto del medio): cuenta corriente, pago y caja. */
    private static function guardarParte(Venta $venta, ?Cliente $cliente, string $medio, string $importe, User $usuario, ?string $operacion, ?string $nota, ?int $cuentaId, ?string $llegada): void
    {
        $movimiento = $cliente
            ? CuentaCorriente::registrarIngreso($cliente, $importe, "Pago venta {$venta->numero}", 'Medio: '.MedioPago::nombre($medio).($nota ? ". {$nota}" : ''), $usuario, $venta)
            : null;
        $pago = $venta->pagos()->create(['medio' => $medio, 'importe' => $importe, 'movimiento_id' => $movimiento?->id, 'user_id' => $usuario->id]);
        // Etapa 17A: el dinero entra a la caja con su medio.
        Caja::registrar([
            'tipo' => 'cobro_venta', 'importe' => $importe, 'medio' => $medio, 'concepto' => "Pago venta {$venta->numero}",
            'origen' => $venta, 'referencia' => $pago, 'cliente_movimiento_id' => $movimiento?->id, 'operacion' => $operacion,
            'observaciones' => $nota, 'cuenta_financiera_id' => $cuentaId, 'llegada' => $llegada,
        ], $usuario);
        EventosNegocio::pagoRegistrado($venta, $importe, $medio, $usuario);
    }

    /**
     * Etapa 22: pago con saldo a favor o con el crédito de un cambio. No es dinero: no pasa por
     * la caja. Con cliente se registra un par de movimientos «aplicacion» que se anulan entre
     * sí en el saldo total (+ con origen en la venta, que la da por pagada; − con origen en el
     * pago, que consume el saldo): el crédito se usa una sola vez y queda trazado.
     */
    private static function aplicarCredito(Venta $venta, ?Cliente $cliente, string $medio, string $importe, User $usuario): void
    {
        $pago = $venta->pagos()->create(['medio' => $medio, 'importe' => $importe, 'movimiento_id' => null, 'user_id' => $usuario->id]);
        if ($cliente) {
            $texto = $medio === self::MEDIO_SALDO ? 'Billetera aplicada' : 'Crédito por cambio aplicado';
            $mas = CuentaCorriente::aplicacion($cliente, $importe, 1, "{$texto} a la venta {$venta->numero}", $usuario, $venta);
            CuentaCorriente::aplicacion($cliente, $importe, -1, "{$texto}: usado en la venta {$venta->numero}", $usuario, $pago);
            $pago->update(['movimiento_id' => $mas->id]);
        }
        EventosNegocio::pagoRegistrado($venta, $importe, $medio, $usuario);
    }
}
