<?php

namespace App\Support\Ventas;

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\MedioPago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Pedidos as EsquemaPedidos;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Caja;
use App\Support\Inventario\Stock;
use App\Support\Numerador;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pedidos: el cliente encarga algo que no hay en stock y deja (o no) una seña.
 *
 * - Seña: dinero a favor del cliente en la cuenta corriente (origen = pedido) y cobro en la caja («Cobro en cuenta
 *   corriente»). No es una venta: no hay ingreso ni costo hasta entregar.
 * - Reserva: lo que hay o llega queda apartado para el pedido (pedido_items.reservado). No mueve stock: RegistroVentas
 *   no deja vender a otro más que stock − reservado.
 * - Entregar: crea la venta VT con el precio pactado, usa la seña como «Saldo a favor» y cobra el resto. La ganancia
 *   sale de esa venta (precio − costo del artículo).
 * - Cancelar: libera la reserva; la seña queda a favor del cliente o se le devuelve por caja. El motivo es obligatorio.
 *
 * Todo en transacción, con el pedido bloqueado.
 */
final class Pedidos
{
    /**
     * @param  array{cliente_id: int, lineas: list<array{id: int, cantidad: int, precio?: ?string}>, observaciones?: ?string,
     *     pagos?: list<array{medio: string, importe: string, cuenta_financiera_id?: ?int, llegada?: ?string}>}  $datos
     */
    public static function crear(array $datos, User $usuario): Pedido
    {
        self::exigir();

        return DB::transaction(function () use ($datos, $usuario) {
            $cliente = Cliente::findOrFail($datos['cliente_id']);
            // Una línea por artículo y proveedor elegido (vacío = el preferido).
            $conProveedor = StockProveedores::pedidosConProveedor();
            $lineas = collect($datos['lineas'])->groupBy(fn ($l) => $l['id'].':'.($conProveedor ? ($l['proveedor_id'] ?? '') : ''))
                ->map(fn ($g) => ['id' => (int) $g[0]['id'], 'cantidad' => (int) $g->sum('cantidad'), 'precio' => $g[0]['precio'] ?? null, 'indice' => $g->keys()->first(),
                    'proveedor_id' => $conProveedor && ! empty($g[0]['proveedor_id']) ? (int) $g[0]['proveedor_id'] : null]);
            if ($lineas->isEmpty()) {
                throw ValidationException::withMessages(['lineas' => 'Agregá al menos un artículo.']);
            }
            $pedido = Pedido::create([
                'numero' => Numerador::siguiente(Numerador::PEDIDO),
                'cliente_id' => $cliente->id,
                'estado' => 'abierto',
                'fecha' => now(CuentaCorriente::ZONA)->startOfMinute(),
                'observaciones' => ($o = trim((string) ($datos['observaciones'] ?? ''))) !== '' ? $o : null,
                'user_id' => $usuario->id,
            ]);
            foreach ($lineas as $i => $l) {
                $articulo = ArticuloInventario::find($l['id'])
                    ?? throw ValidationException::withMessages(["lineas.{$i}" => 'El artículo ya no existe.']);
                if (! $articulo->activo) {
                    throw ValidationException::withMessages(["lineas.{$i}" => 'El artículo «'.Stock::nombre($articulo).'» está inactivo.']);
                }
                // Proveedor elegido: cualquiera del registro (también uno nuevo). Sin precio pactado, el suyo si el
                // artículo ya lo tiene; si no, el del artículo. El vínculo con el artículo lo crea la compra.
                $precioProveedor = null;
                if ($l['proveedor_id'] !== null) {
                    if (! DB::table('proveedores')->where('id', $l['proveedor_id'])->exists()) {
                        throw ValidationException::withMessages(["lineas.{$l['indice']}" => 'El proveedor elegido ya no existe: elegí otro.']);
                    }
                    $precioProveedor = DB::table('articulo_proveedor')->where('articulo_inventario_id', $articulo->id)->where('proveedor_id', $l['proveedor_id'])->value('precio_venta');
                }
                $precio = $l['precio'] ?? $precioProveedor ?? $articulo->getRawOriginal('precio_venta');
                $pedido->items()->create([
                    ...($l['proveedor_id'] !== null ? ['proveedor_id' => $l['proveedor_id']] : []),
                    'articulo_inventario_id' => $articulo->id,
                    'descripcion' => mb_substr(Stock::nombre($articulo), 0, 255),
                    'cantidad' => $l['cantidad'],
                    'precio' => $precio !== null && Dinero::esPositivo((string) $precio) ? Dinero::normalizar((string) $precio) : null,
                ]);
            }
            // Lo que ya está en el local queda apartado desde ahora.
            self::reservar($pedido);
            if (($datos['pagos'] ?? []) !== []) {
                self::senia($pedido, $datos['pagos'], $usuario);
            }

            return $pedido;
        });
    }

    /**
     * Seña (o más seña): dinero a favor del cliente con origen en el pedido y su cobro en la caja.
     *
     * @param  list<array{medio: string, importe: string, cuenta_financiera_id?: ?int, llegada?: ?string}>  $pagos
     */
    public static function senia(Pedido $pedido, array $pagos, User $usuario): void
    {
        DB::transaction(function () use ($pedido, $pagos, $usuario) {
            $pedido = self::bloquear($pedido);
            self::exigirAbierto($pedido);
            $pagos = array_values(array_filter($pagos, fn ($p) => Dinero::esPositivo((string) ($p['importe'] ?? '0'))));
            if ($pagos === []) {
                throw ValidationException::withMessages(['pagos' => 'Escribí el importe de la seña.']);
            }
            $operacion = count($pagos) > 1 ? Caja::nuevaOperacion() : null;
            foreach ($pagos as $p) {
                Caja::exigirMedio($p['medio'] ?? null);
                $concepto = "Seña pedido {$pedido->numero}";
                $movimiento = CuentaCorriente::registrar($pedido->cliente, [
                    'tipo' => 'credito', 'importe' => $p['importe'], 'concepto' => $concepto,
                    'observaciones' => 'Medio: '.MedioPago::nombre($p['medio']).'. Queda a favor del cliente hasta que retire el pedido.',
                ], $usuario, $pedido);
                Caja::registrar([
                    'tipo' => 'cobro_cuenta', 'importe' => Dinero::normalizar($p['importe']), 'medio' => $p['medio'], 'concepto' => $concepto,
                    'origen' => $pedido, 'referencia' => $movimiento, 'cliente_movimiento_id' => $movimiento->id, 'operacion' => $operacion,
                    'cuenta_financiera_id' => $p['cuenta_financiera_id'] ?? null, 'llegada' => $p['llegada'] ?? null,
                ], $usuario);
            }
        });
    }

    /** Cambia el precio pactado de los artículos (mientras el pedido está abierto). @param  array<int, ?string>  $precios  item_id => precio */
    public static function precios(Pedido $pedido, array $precios): void
    {
        DB::transaction(function () use ($pedido, $precios) {
            $pedido = self::bloquear($pedido);
            self::exigirAbierto($pedido);
            foreach ($pedido->items as $item) {
                if (! array_key_exists($item->id, $precios)) {
                    continue;
                }
                $precio = $precios[$item->id];
                $item->update(['precio' => $precio !== null && Dinero::esPositivo($precio) ? Dinero::normalizar($precio) : null]);
            }
        });
    }

    /**
     * Aparta para el pedido lo que esté libre en el stock (stock − lo reservado para otros pedidos abiertos).
     *
     * @return int unidades apartadas ahora
     */
    public static function reservar(Pedido $pedido): int
    {
        return DB::transaction(function () use ($pedido) {
            $pedido = self::bloquear($pedido);
            if ($pedido->estado !== 'abierto') {
                return 0;
            }
            $apartadas = 0;
            foreach ($pedido->items as $item) {
                $falta = $item->cantidad - $item->reservado;
                if ($falta <= 0) {
                    continue;
                }
                $stock = (int) DB::table('articulos_inventario')->where('id', $item->articulo_inventario_id)->lockForUpdate()->value('stock');
                $libre = $stock - self::reservadoDe($item->articulo_inventario_id);
                $sumar = min($falta, max(0, $libre));
                if ($sumar > 0) {
                    $item->increment('reservado', $sumar);
                    $apartadas += $sumar;
                }
            }

            return $apartadas;
        });
    }

    /** Una compra con el pedido elegido: anota la compra en sus artículos y aparta lo que entró. */
    /**
     * Stock por proveedor: lo que trajo la compra del pedido sale del renglón de ese proveedor (si todavía alcanza y el
     * artículo lo tiene); si no, null y la venta usa el orden de descuento.
     */
    private static function proveedorDeLaCompra(PedidoItem $item): ?int
    {
        if ($item->compra_id === null || ! StockProveedores::migrada()) {
            return null;
        }
        $proveedor = ProveedorMovimiento::query()->whereKey($item->compra_id)->value('proveedor_id');
        if ($proveedor === null || ! DB::table('articulo_proveedor')->where('articulo_inventario_id', $item->articulo_inventario_id)->where('proveedor_id', $proveedor)->exists()) {
            return null;
        }
        $hay = (int) DB::table('stock_proveedor')->where('articulo_inventario_id', $item->articulo_inventario_id)->where('proveedor_id', $proveedor)->value('cantidad');

        return $hay >= $item->cantidad ? (int) $proveedor : null;
    }

    public static function vincularCompra(Pedido $pedido, ProveedorMovimiento $compra): void
    {
        DB::transaction(function () use ($pedido, $compra) {
            $pedido = self::bloquear($pedido);
            self::exigirAbierto($pedido);
            $articulos = collect($compra->lineas ?? [])->where('tipo', 'articulo')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $pedido->items()->whereIn('articulo_inventario_id', $articulos)->update(['compra_id' => $compra->id]);
            self::reservar($pedido);
        });
    }

    /**
     * Entrega: crea la venta con el precio pactado, aplica la seña y cobra el resto.
     *
     * @param  list<array{medio: string, importe: string, cuenta_financiera_id?: ?int, llegada?: ?string}>  $pagos  lo que se cobra ahora
     */
    public static function entregar(Pedido $pedido, array $pagos, ?string $excedente, User $usuario): Venta
    {
        return DB::transaction(function () use ($pedido, $pagos, $excedente, $usuario) {
            $pedido = self::bloquear($pedido);
            self::exigirAbierto($pedido);
            self::reservar($pedido);
            $pedido->load('items');
            foreach ($pedido->items as $i => $item) {
                if ($item->precio === null) {
                    throw ValidationException::withMessages(["precios.{$item->id}" => "Falta el precio de «{$item->descripcion}»."]);
                }
                if ($item->reservado < $item->cantidad) {
                    throw ValidationException::withMessages(['pedido' => "Todavía no está todo: de «{$item->descripcion}» hay {$item->reservado} de {$item->cantidad}. Registrá la compra antes de entregar."]);
                }
            }
            $total = self::total($pedido) ?? '0.00';
            // La seña es de este pedido: se usa completa (Billetera la reserva; lo que deba de otras operaciones no la descuenta).
            $usar = Dinero::minimo(Dinero::minimo(self::senado($pedido), Billetera::disponible($pedido->cliente_id, $pedido)), $total);
            $lista = array_values(array_filter($pagos, fn ($p) => Dinero::esPositivo((string) ($p['importe'] ?? '0'))));
            if (Dinero::esPositivo($usar)) {
                array_unshift($lista, ['medio' => RegistroVentas::MEDIO_SALDO, 'importe' => $usar]);
            }
            $venta = RegistroVentas::confirmar([
                'cliente_id' => $pedido->cliente_id,
                'lineas' => $pedido->items->map(fn (PedidoItem $item) => [
                    'tipo' => 'articulo', 'id' => $item->articulo_inventario_id, 'cantidad' => $item->cantidad, 'precio' => Dinero::normalizar((string) $item->getRawOriginal('precio')),
                    'proveedor_id' => self::proveedorDeLaCompra($item),
                ])->all(),
                'descuento' => '0.00',
                'pagos' => $lista,
                'excedente' => $excedente,
                'observaciones' => "Pedido {$pedido->numero}",
            ], $usuario, pedidoId: $pedido->id);
            $pedido->items()->update(['reservado' => 0]);
            $pedido->update(['estado' => 'entregado', 'venta_id' => $venta->id, 'cerrado_por' => $usuario->id, 'cerrado_at' => now()]);

            return $venta;
        });
    }

    /**
     * Cancela el pedido: libera la reserva. La seña queda a favor del cliente o se le devuelve por caja.
     *
     * @param  ?array{medio: string, cuenta_financiera_id?: ?int}  $devolver  null = la seña queda a favor
     */
    public static function cancelar(Pedido $pedido, string $motivo, ?array $devolver, User $usuario): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se cancela el pedido.']);
        }
        DB::transaction(function () use ($pedido, $motivo, $devolver, $usuario) {
            $pedido = self::bloquear($pedido);
            self::exigirAbierto($pedido);
            if ($devolver !== null) {
                Caja::exigirMedio($devolver['medio'] ?? null);
                $importe = Dinero::minimo(self::senado($pedido), Billetera::disponible($pedido->cliente_id, $pedido));
                if (! Dinero::esPositivo($importe)) {
                    throw ValidationException::withMessages(['medio' => 'No hay seña para devolver.']);
                }
                $concepto = "Devolución de la seña del pedido {$pedido->numero}";
                $movimiento = CuentaCorriente::registrar($pedido->cliente, [
                    'tipo' => 'devolucion', 'importe' => $importe, 'concepto' => $concepto,
                    'observaciones' => 'Medio: '.MedioPago::nombre($devolver['medio']).". Pedido cancelado: {$motivo}",
                ], $usuario, $pedido);
                Caja::registrar([
                    'tipo' => 'devolucion_cuenta', 'importe' => $importe, 'medio' => $devolver['medio'], 'concepto' => $concepto,
                    'origen' => $pedido, 'referencia' => $movimiento, 'cliente_movimiento_id' => $movimiento->id,
                    'cuenta_financiera_id' => $devolver['cuenta_financiera_id'] ?? null,
                ], $usuario);
            }
            $pedido->items()->update(['reservado' => 0]);
            $pedido->update(['estado' => 'cancelado', 'cerrado_por' => $usuario->id, 'cerrado_at' => now(), 'motivo_cancelacion' => mb_substr($motivo, 0, 500)]);
        });
    }

    /** Unidades de un artículo apartadas para pedidos abiertos (sin contar las de $excepto). */
    public static function reservadoDe(int $articuloId, ?int $excepto = null): int
    {
        if (! EsquemaPedidos::migrada()) {
            return 0;
        }

        return (int) PedidoItem::query()->where('articulo_inventario_id', $articuloId)
            ->whereHas('pedido', fn ($q) => $q->where('estado', 'abierto'))
            ->when($excepto !== null, fn ($q) => $q->where('pedido_id', '!=', $excepto))
            ->sum('reservado');
    }

    /**
     * Reservas de varios artículos (para listados y fichas).
     *
     * @param  list<int>  $articuloIds
     * @return array<int, list<array{numero: string, id: int, unidades: int}>> articulo_id => pedidos
     */
    public static function reservasDe(array $articuloIds): array
    {
        if ($articuloIds === [] || ! EsquemaPedidos::migrada()) {
            return [];
        }

        return PedidoItem::query()->join('pedidos', 'pedidos.id', '=', 'pedido_items.pedido_id')
            ->where('pedidos.estado', 'abierto')->where('pedido_items.reservado', '>', 0)
            ->whereIn('pedido_items.articulo_inventario_id', $articuloIds)
            ->get(['pedido_items.articulo_inventario_id', 'pedido_items.reservado', 'pedidos.numero', 'pedidos.id as pedido'])
            ->groupBy('articulo_inventario_id')
            ->map(fn ($g) => $g->map(fn ($f) => ['numero' => $f->numero, 'id' => (int) $f->pedido, 'unidades' => (int) $f->reservado])->values()->all())
            ->all();
    }

    /** Seña recibida (lo que el cliente dejó por este pedido, menos lo devuelto). */
    public static function senado(Pedido $pedido): string
    {
        return CuentaCorriente::totalesDeOrigen($pedido)['pagado'];
    }

    /** Total pactado (null si algún artículo no tiene precio todavía). */
    public static function total(Pedido $pedido): ?string
    {
        $total = '0.00';
        foreach ($pedido->items as $item) {
            $precio = $item->getRawOriginal('precio');
            if ($precio === null) {
                return null;
            }
            $total = Dinero::sumar($total, Dinero::multiplicar((string) $item->cantidad, Dinero::normalizar((string) $precio)));
        }

        return $total;
    }

    /** Situación del pedido para mostrar: «Esperando mercadería», «Listo para retirar», «Entregado» o «Cancelado». */
    public static function situacion(Pedido $pedido): string
    {
        return match (true) {
            $pedido->estado === 'entregado' => 'Entregado',
            $pedido->estado === 'cancelado' => 'Cancelado',
            $pedido->items->every(fn (PedidoItem $i) => $i->reservado >= $i->cantidad) => 'Listo para retirar',
            default => 'Esperando mercadería',
        };
    }

    public static function exigir(): void
    {
        if (! EsquemaPedidos::migrada()) {
            throw ValidationException::withMessages(['pedido' => 'Esta base todavía no tiene los pedidos: falta la migración.']);
        }
    }

    private static function bloquear(Pedido $pedido): Pedido
    {
        return Pedido::query()->with(['items', 'cliente'])->lockForUpdate()->findOrFail($pedido->id);
    }

    private static function exigirAbierto(Pedido $pedido): void
    {
        if ($pedido->estado !== 'abierto') {
            throw ValidationException::withMessages(['pedido' => "El pedido {$pedido->numero} está ".mb_strtolower(Pedido::ESTADOS[$pedido->estado] ?? $pedido->estado).'.']);
        }
    }
}
