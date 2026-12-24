<?php

namespace App\Support\Compras;

use App\Models\ArticuloInventario;
use App\Models\CuentaFinanciera;
use App\Models\Faltante;
use App\Models\OrdenCompra;
use App\Models\OrdenCompraItem;
use App\Models\OrdenReparacion;
use App\Models\Pedido;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\RetiroCaja;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Telefonos;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Esquema\OrdenesCompra as Esquema;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Faltantes;
use App\Support\Inventario\ValoresArticulo;
use App\Support\Notificaciones\Notificaciones;
use App\Support\Numerador;
use App\Support\Ordenes\Pausas;
use App\Support\Ordenes\TallerOrden;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Retiros;
use App\Support\Ventas\Pedidos;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Órdenes de compra: la listita de lo que hay que salir a comprar.
 *
 * - Lista abierta: los faltantes «Para pedir» (pedidos desde una orden por un técnico o anotados por cualquiera). No es
 *   un registro: se arma con lo pendiente en cada momento.
 * - En curso: alguien la toma («La tomo yo») o se la mandan por WhatsApp. Nace la orden de compra (OC-000001) con la
 *   foto de cada renglón, y esos faltantes pasan a «Pedido». Lo que se pida después queda en la lista abierta. Puede
 *   llevarse efectivo de la caja: es un retiro (Retiros) a nombre de quien sale.
 * - Cerrada: al volver, cada renglón queda comprado (artículo, unidades, proveedor, costo, precio de venta y destino: la
 *   orden que lo pidió o el inventario) o no comprado (su faltante vuelve a la lista abierta). Se paga con el efectivo del
 *   retiro (lo comprado sale del retiro y el vuelto vuelve a la caja) o desde cuentas (una compra por proveedor, pagada
 *   con una o varias cuentas; lo que no se paga queda en Por pagar).
 * - Anulada: con motivo; los faltantes vuelven a la lista abierta y el retiro sin usar se anula.
 *
 * Stock, caja, cuenta del proveedor y asientos salen de los servicios de siempre (Retiros, Tesoreria, TallerOrden).
 * Todo en una transacción, con la orden de compra bloqueada.
 */
final class OrdenesCompra
{
    /** Faltantes de la lista abierta, con su orden, su pedido y su proveedor. */
    public static function abierta(): Collection
    {
        return Faltante::query()->with(['orden:id,numero', 'proveedor:id,nombre', 'usuario:id,name'])
            ->when(Esquema::listaCompras(), fn ($q) => $q->with('pedidoItem.pedido:id,numero'))
            ->where('estado', 'pendiente')->orderBy('id')->get();
    }

    /**
     * Suma un renglón a la lista abierta: un artículo del inventario (aunque no tenga stock) o un texto, con sus unidades
     * y, si ya se sabe, el proveedor. Va para el stock.
     *
     * Con «orden» (número de una orden abierta) el renglón es para esa orden, como si lo hubiera pedido desde la orden.
     *
     * @param  array{articulo_inventario_id?: ?int, descripcion?: ?string, cantidad?: ?int, proveedor_id?: ?int, nota?: ?string, orden?: ?string}  $datos
     */
    public static function agregar(array $datos, User $usuario): Faltante
    {
        MejorasOrdenes::exigir();
        self::exigirLocal($datos['proveedor_id'] ?? null, 'proveedor_id');
        $ordenId = filled($datos['orden'] ?? null) ? self::ordenAbierta((string) $datos['orden']) : null;

        return self::soloLocal(Faltantes::agregar(collect($datos)->only(['articulo_inventario_id', 'descripcion', 'cantidad', 'proveedor_id', 'nota'])->all()
            + ['orden_id' => $ordenId], $usuario));
    }

    /**
     * Id de la orden abierta (no entregada, cancelada ni abandonada) con ese número; alcanza con los últimos números.
     *
     * @throws ValidationException si no hay una sola
     */
    public static function ordenAbierta(string $numero): int
    {
        $ordenes = OrdenReparacion::query()->buscar(trim($numero), 'orden')->limit(3)->get(['id', 'numero', 'estado']);
        if ($ordenes->count() !== 1) {
            throw ValidationException::withMessages(['orden' => $ordenes->isEmpty() ? 'No hay una orden con ese número.'
                : 'Hay varias órdenes con ese número ('.$ordenes->pluck('numero')->implode(', ').'): escribilo completo.']);
        }
        $orden = $ordenes->first();
        if (in_array($orden->estado, ['entregado', 'cancelado', 'abandonada'], true)) {
            throw ValidationException::withMessages(['orden' => "La orden {$orden->numero} está cerrada: no se le compran repuestos."]);
        }

        return $orden->id;
    }

    /**
     * Cambia un renglón de la lista abierta: unidades, proveedor o nota.
     *
     * Con «orden» se asigna a esa orden abierta (vacío = para el stock); un renglón de un pedido de cliente no cambia de destino.
     *
     * @param  array{cantidad?: int, proveedor_id?: ?int, nota?: ?string, orden?: ?string}  $datos
     */
    public static function editar(Faltante $faltante, array $datos): void
    {
        self::exigirEnLista($faltante);
        if (array_key_exists('proveedor_id', $datos)) {
            self::exigirLocal($datos['proveedor_id'], 'proveedor_id');
        }
        if (array_key_exists('orden', $datos)) {
            if (($faltante->getAttribute('pedido_item_id') ?? null) !== null) {
                throw ValidationException::withMessages(['orden' => 'Este renglón es de un pedido de cliente: no se le asigna una orden.']);
            }
            $faltante->update(['orden_id' => filled($datos['orden']) ? self::ordenAbierta((string) $datos['orden']) : null]);
        }
        Faltantes::editar($faltante, $datos);
    }

    /**
     * Saca un renglón de la lista abierta. Si lo pidió una orden o un pedido queda descartado (para que se vea en qué
     * quedó); si se anotó suelto, se borra.
     */
    public static function quitar(Faltante $faltante, User $usuario): void
    {
        self::exigirEnLista($faltante);
        if ($faltante->orden_id !== null || ($faltante->getAttribute('pedido_item_id') ?? null) !== null) {
            Faltantes::marcar([$faltante->id], 'descartado', $usuario);
        } else {
            Faltantes::eliminar($faltante, $usuario);
        }
    }

    /**
     * Suma a la lista lo que le falta a un pedido de cliente (lo pedido menos lo apartado y lo que ya está en la lista o
     * en curso). Al comprarlo entra al stock y queda apartado para el pedido.
     *
     * Con «orden de compra» se suma a esa orden de compra en curso (alguien ya salió a comprar). En modo silencioso (al
     * crear el pedido) no es un error que no falte nada.
     *
     * @return int renglones agregados
     */
    public static function desdePedido(Pedido $pedido, User $usuario, ?int $ordenCompraId = null, bool $silencioso = false): int
    {
        if (! Esquema::listaCompras()) {
            Esquema::exigir();
            throw ValidationException::withMessages(['pedido' => 'Esta base todavía no tiene la lista de compras: falta aplicar la migración.']);
        }
        if ($pedido->estado !== 'abierto') {
            throw ValidationException::withMessages(['pedido' => 'El pedido ya no está abierto.']);
        }

        return DB::transaction(function () use ($pedido, $usuario, $ordenCompraId, $silencioso) {
            $agregados = 0;
            foreach ($pedido->items()->get() as $item) {
                $enLista = (int) Faltante::query()->where('pedido_item_id', $item->id)->whereIn('estado', Faltante::ABIERTOS)->sum('cantidad');
                $falta = $item->cantidad - $item->reservado - $enLista;
                if ($falta <= 0) {
                    continue;
                }
                $f = Faltantes::agregar(['articulo_inventario_id' => $item->articulo_inventario_id, 'cantidad' => $falta,
                    'proveedor_id' => $item->getAttribute('proveedor_id'), 'nota' => "Pedido {$pedido->numero}"], $usuario);
                $f->forceFill(['pedido_item_id' => $item->id])->save();
                self::soloLocal($f);
                if ($ordenCompraId !== null) {
                    self::sumarAEnCurso($f, $ordenCompraId, $usuario);
                }
                $agregados++;
            }
            if ($agregados === 0 && ! $silencioso) {
                throw ValidationException::withMessages(['pedido' => 'No falta nada: todo lo del pedido ya está apartado o en la lista de compras.']);
            }

            return $agregados;
        });
    }

    /**
     * Repuesto pedido desde una orden, aunque no haya stock o no esté en el inventario. No pausa la orden.
     *
     * @param  array{articulo_inventario_id?: ?int, descripcion?: ?string, cantidad?: ?int, nota?: ?string}  $datos
     */
    public static function pedirDesdeOrden(OrdenReparacion $orden, array $datos, User $usuario): Faltante
    {
        MejorasOrdenes::exigir();
        if (in_array($orden->estado, ['entregada', 'cancelada'], true)) {
            throw ValidationException::withMessages(['descripcion' => 'La orden ya está cerrada: no se le piden repuestos.']);
        }

        $ordenCompraId = ! empty($datos['orden_compra_id']) ? (int) $datos['orden_compra_id'] : null;
        unset($datos['orden_compra_id']);

        return DB::transaction(function () use ($orden, $datos, $usuario, $ordenCompraId) {
            $f = self::soloLocal(Faltantes::agregar([...$datos, 'orden_id' => $orden->id], $usuario));
            if ($ordenCompraId !== null) {
                self::sumarAEnCurso($f, $ordenCompraId, $usuario);
            }

            return $f;
        });
    }

    /**
     * Órdenes de compra en curso, para elegir a cuál sumar lo que se pide (alguien ya salió a comprar).
     *
     * @return list<array{id: int, numero: string, tiene: ?string}>
     */
    public static function enCurso(): array
    {
        if (! Esquema::migrada()) {
            return [];
        }

        return OrdenCompra::query()->with('tomadaPor:id,name')->where('estado', 'en_curso')->orderBy('id')->get()
            ->map(fn (OrdenCompra $oc) => ['id' => $oc->id, 'numero' => $oc->numero, 'tiene' => $oc->tomadaPor?->name])->values()->all();
    }

    /**
     * Suma un renglón recién pedido a una orden de compra en curso: queda en su lista (con su orden o su pedido) y el
     * faltante pasa a «Pedido», como los demás de esa lista.
     */
    public static function sumarAEnCurso(Faltante $faltante, int $ordenCompraId, User $usuario): OrdenCompraItem
    {
        Esquema::exigir();

        return DB::transaction(function () use ($faltante, $ordenCompraId, $usuario) {
            $oc = OrdenCompra::query()->lockForUpdate()->find($ordenCompraId);
            if ($oc === null || $oc->estado !== 'en_curso') {
                throw ValidationException::withMessages(['orden_compra_id' => 'Esa orden de compra ya no está en curso: elegí la lista abierta.']);
            }
            $item = $oc->items()->create([
                'faltante_id' => $faltante->id, 'orden_id' => $faltante->orden_id, 'descripcion' => $faltante->descripcion,
                'cantidad_pedida' => $faltante->cantidad, 'nota' => $faltante->nota, 'articulo_inventario_id' => $faltante->articulo_inventario_id,
                'proveedor_id' => $faltante->proveedor_id,
            ] + (Esquema::listaCompras() ? ['pedido_item_id' => $faltante->getAttribute('pedido_item_id')] : []));
            Faltantes::marcar([$faltante->id], 'pedido', $usuario);
            RegistroActividad::registrar('compras', 'orden_compra_sumado', 'info',
                "Sumado a la orden de compra {$oc->numero} (en curso): {$faltante->cantidad} × {$faltante->descripcion}", ['usuario' => $usuario, 'sujeto' => $oc]);

            return $item;
        });
    }

    /**
     * C1: algo que no estaba en la lista se suma a una orden de compra en curso (se pidió de más o se compró de más al
     * volver). Se anota como renglón y pasa a esa orden en el mismo paso; al cerrar se marca como cualquier otro.
     *
     * @param  array{articulo_inventario_id?: ?int, descripcion?: ?string, cantidad?: ?int, proveedor_id?: ?int, nota?: ?string}  $datos
     */
    public static function agregarAEnCurso(OrdenCompra $ordenCompra, array $datos, User $usuario): OrdenCompraItem
    {
        Esquema::exigir();

        return DB::transaction(fn () => self::sumarAEnCurso(self::agregar($datos, $usuario), $ordenCompra->id, $usuario));
    }

    /**
     * Pone en curso la lista abierta: la toma quien sale a comprar (él mismo o a quien se la mandan por WhatsApp).
     * Con «efectivo», le registra un retiro de caja por ese importe.
     *
     * Con «medio» (lista de compras): «efectivo» exige de dónde sale la plata (la caja y/o cuentas en pesos, cada una con su
     * importe) y la registra como un retiro a nombre de quien sale; «transferencia» no mueve plata: se anota al volver.
     *
     * @param  array{tomada_por?: ?int, enviada?: bool, efectivo?: ?string, faltantes?: ?list<int>, medio?: ?string,
     *     origenes?: list<array{cuenta_financiera_id?: int|string|null, importe?: ?string}>}  $datos
     */
    public static function ponerEnCurso(array $datos, User $usuario): OrdenCompra
    {
        Esquema::exigir();
        $medio = $datos['medio'] ?? null;
        if ($medio !== null && ! in_array($medio, ['efectivo', 'transferencia'], true)) {
            throw ValidationException::withMessages(['medio' => 'Elegí si se paga en efectivo o por transferencia.']);
        }
        $origenes = $medio === 'efectivo' ? array_values(array_filter($datos['origenes'] ?? [], fn ($o) => trim((string) ($o['importe'] ?? '')) !== '')) : null;
        if ($medio === 'efectivo' && $origenes === []) {
            throw ValidationException::withMessages(['origenes' => 'Elegí de dónde sale el efectivo (la caja o una o varias cuentas) y cuánto de cada una.']);
        }
        if ($origenes !== null && ! $usuario->can('caja.retirar')) {
            throw ValidationException::withMessages(['origenes' => 'No tenés permiso para retirar plata: elegí transferencia o pedile a quien pueda.']);
        }
        $quienSale = $usuario;
        if (! empty($datos['tomada_por']) && (int) $datos['tomada_por'] !== $usuario->id) {
            $quienSale = User::on(ModoDemo::conexionReal())->where('activo', true)->find((int) $datos['tomada_por'])
                ?? throw ValidationException::withMessages(['tomada_por' => 'Elegí un usuario activo.']);
        }
        if (($origenes !== null || trim((string) ($datos['efectivo'] ?? '')) !== '') && $quienSale->id !== $usuario->id && ! $quienSale->can('inventario.ver')) {
            throw ValidationException::withMessages(['tomada_por' => "{$quienSale->name} no puede llevar efectivo a rendir (no ve el inventario para cargar lo comprado): elegí transferencia u otra persona."]);
        }
        $efectivo = trim((string) ($datos['efectivo'] ?? '')) === '' ? null : Dinero::desdeEntrada($datos['efectivo']);
        if ($efectivo !== null && ! Dinero::esPositivo($efectivo)) {
            throw ValidationException::withMessages(['efectivo' => 'El efectivo que se lleva tiene que ser mayor que cero.']);
        }
        if ($efectivo !== null && ! $usuario->can('caja.retirar')) {
            throw ValidationException::withMessages(['efectivo' => 'No tenés permiso para retirar efectivo de la caja.']);
        }

        return DB::transaction(function () use ($datos, $usuario, $quienSale, $efectivo, $medio, $origenes) {
            $faltantes = Faltante::query()->where('estado', 'pendiente')
                ->when(! empty($datos['faltantes']), fn ($q) => $q->whereIn('id', $datos['faltantes']))
                ->orderBy('id')->lockForUpdate()->get();
            if ($faltantes->isEmpty()) {
                throw ValidationException::withMessages(['faltantes' => 'La lista está vacía: no hay nada para salir a comprar.']);
            }
            $oc = OrdenCompra::create([
                'numero' => Numerador::siguiente(Numerador::COMPRA),
                'estado' => 'en_curso',
                'tomada_por' => $quienSale->id,
                'tomada_at' => now(),
                'enviada_por' => ! empty($datos['enviada']) ? $usuario->id : null,
                'user_id' => $usuario->id,
            ] + (Esquema::listaCompras() ? ['medio' => $medio] : []));
            foreach ($faltantes as $f) {
                $oc->items()->create([
                    'faltante_id' => $f->id, 'orden_id' => $f->orden_id, 'descripcion' => $f->descripcion, 'cantidad_pedida' => $f->cantidad,
                    'nota' => $f->nota, 'articulo_inventario_id' => $f->articulo_inventario_id, 'proveedor_id' => $f->proveedor_id,
                ] + (Esquema::listaCompras() ? ['pedido_item_id' => $f->getAttribute('pedido_item_id')] : []));
            }
            Faltantes::marcar($faltantes->pluck('id')->all(), 'pedido', $usuario);
            $retiro = null;
            try {
                if ($origenes !== null) {
                    $retiro = Retiros::registrar(['origenes' => $origenes, 'motivo' => "Compras de la orden {$oc->numero}", 'responsable_id' => $quienSale->id], null, $usuario);
                } elseif ($efectivo !== null) {
                    $retiro = Retiros::registrar(['importe' => $efectivo, 'motivo' => "Compras de la orden {$oc->numero}", 'responsable_id' => $quienSale->id], null, $usuario);
                }
            } catch (ValidationException $e) {
                // El responsable del retiro es quien sale a comprar: su error va junto a «¿Quién va a comprar?».
                $errores = $e->errors();
                if (isset($errores['responsable_id'])) {
                    $errores['tomada_por'] = $errores['responsable_id'];
                    unset($errores['responsable_id']);
                }
                throw ValidationException::withMessages($errores);
            }
            if ($retiro !== null) {
                $oc->forceFill(['retiro_caja_id' => $retiro->id])->save();
                $efectivo = $retiro->importe;
            }
            Notificaciones::alTomarCompra($oc, $usuario);
            RegistroActividad::registrar('compras', 'orden_compra_en_curso', 'info',
                "Orden de compra {$oc->numero} en curso: la tiene {$quienSale->name} ({$faltantes->count()} renglones)"
                .($efectivo !== null ? ', con '.Dinero::formatear((string) $efectivo).' en efectivo' : ($medio === 'transferencia' ? ', por transferencia' : '')), ['usuario' => $usuario, 'sujeto' => $oc]);

            return $oc;
        });
    }

    /**
     * Cierra la orden de compra al volver.
     *
     * @param  array{pago: string, vuelto?: ?string, sobrante?: bool, pagos?: list<array<string, mixed>>, extras?: list<array<string, mixed>>,
     *     items: array<int|string, array{resultado: string, articulo_inventario_id?: ?int, cantidad?: ?int, costo_unitario?: ?string,
     *     precio_venta?: ?string, proveedor_id?: ?int, destino?: ?string}>}  $datos
     */
    public static function cerrar(OrdenCompra $ordenCompra, array $datos, User $usuario): void
    {
        Esquema::exigir();
        // Con el medio elegido al tomarla, el pago ya está decidido: efectivo → lo que se llevó; transferencia → cuentas.
        $medio = $ordenCompra->getAttribute('medio');
        $pago = match ($medio) {
            'efectivo' => 'retiro',
            'transferencia' => 'cuentas',
            default => $datos['pago'] ?? '',
        };
        if (! in_array($pago, ['retiro', 'cuentas'], true)) {
            throw ValidationException::withMessages(['pago' => 'Elegí cómo se pagó: con el efectivo que se llevó o desde cuentas.']);
        }

        DB::transaction(function () use ($ordenCompra, $datos, $pago, $usuario) {
            $oc = OrdenCompra::query()->lockForUpdate()->findOrFail($ordenCompra->id);
            if ($oc->estado !== 'en_curso') {
                throw ValidationException::withMessages(['orden_compra' => 'La orden de compra ya no está en curso.']);
            }
            $items = $oc->items()->with(['orden', ...(Esquema::listaCompras() ? ['pedidoItem.pedido'] : [])])->get();
            $comprados = [];
            $noComprados = [];
            foreach ($items as $item) {
                $d = $datos['items'][$item->id] ?? $datos['items'][(string) $item->id] ?? null;
                $resultado = $d['resultado'] ?? null;
                if ($resultado === 'no_comprado') {
                    $noComprados[] = $item;

                    continue;
                }
                if ($resultado !== 'comprado') {
                    throw ValidationException::withMessages(["items.{$item->id}.resultado" => "Indicá si se compró «{$item->descripcion}»."]);
                }
                $comprados[] = [$item, self::lineaComprada($item, $d, $pago, "items.{$item->id}")];
            }

            // C2: con efectivo, lo que se gastó de más pudo salir de otras cuentas o del bolsillo de un socio.
            $extras = $pago === 'retiro' && $comprados !== [] ? array_values($datos['extras'] ?? []) : [];
            if ($extras !== []) {
                if (! $usuario->can('caja.retirar')) {
                    throw ValidationException::withMessages(['extras' => 'No tenés permiso para registrar salidas de plata: pedíselo a quien pueda.']);
                }
                if ($oc->retiro_caja_id === null) {
                    throw ValidationException::withMessages(['extras' => 'Esta orden de compra no se llevó efectivo de la caja: pagala desde cuentas.']);
                }
                Retiros::complementar(RetiroCaja::findOrFail($oc->retiro_caja_id), $extras, $usuario);
            }
            if ($comprados !== []) {
                $pago === 'retiro'
                    ? self::pagarConRetiro($oc, $comprados, $datos['vuelto'] ?? null, $usuario, (bool) ($datos['sobrante'] ?? false))
                    : self::pagarDesdeCuentas($oc, $comprados, $datos['pagos'] ?? [], $usuario);
            } elseif ($pago === 'retiro' && $oc->retiro_caja_id !== null && trim((string) ($datos['vuelto'] ?? '')) !== '') {
                // Nada comprado: se devuelve el efectivo (el vuelto) a la caja.
                Retiros::registrarCompra(RetiroCaja::findOrFail($oc->retiro_caja_id), [], $usuario, $datos['vuelto'], true, (bool) ($datos['sobrante'] ?? false));
            }

            // Lo comprado para un pedido de cliente entró al stock: queda apartado para él.
            $pedidos = [];
            foreach ($comprados as [$item, $l]) {
                if ($l['destino'] === 'pedido') {
                    $pedidos[$item->pedidoItem->pedido_id] = [$item->pedidoItem->pedido, $l['compra_id'] ?? null];
                }
            }
            foreach ($pedidos as [$pedido, $compraId]) {
                if ($pedido->estado !== 'abierto') {
                    continue;
                }
                $compraId !== null
                    ? Pedidos::vincularCompra($pedido, ProveedorMovimiento::findOrFail($compraId))
                    : Pedidos::reservar($pedido);
            }

            foreach ($comprados as [$item, $l]) {
                $item->update(['resultado' => 'comprado', 'articulo_inventario_id' => $l['articulo']->id, 'proveedor_id' => $l['proveedor_id'],
                    'cantidad' => $l['cantidad'], 'costo_unitario' => $l['costo'], 'precio_venta' => $l['precio'], 'destino' => $l['destino'],
                    'proveedor_movimiento_id' => $l['compra_id'] ?? null]);
                if ($l['destino'] === 'orden') {
                    Pausas::llego($item->orden, 'repuesto', $usuario);
                }
            }
            foreach ($noComprados as $item) {
                $item->update(['resultado' => 'no_comprado']);
            }
            // Comprado: su faltante queda recibido. No comprado: vuelve a la lista abierta.
            Faltantes::marcar(collect($comprados)->map(fn ($c) => $c[0]->faltante_id)->all(), 'recibido', $usuario);
            Faltantes::marcar(collect($noComprados)->pluck('faltante_id')->all(), 'pendiente', $usuario);

            $oc->update(['estado' => 'cerrada', 'pago' => $pago, 'cerrada_por' => $usuario->id, 'cerrada_at' => now()]);
            RegistroActividad::registrar('compras', 'orden_compra_cerrada', 'info',
                "Orden de compra {$oc->numero} cerrada: ".count($comprados).' comprados, '.count($noComprados).' no comprados', ['usuario' => $usuario, 'sujeto' => $oc]);
        });
    }

    /** Anula una orden de compra en curso: los faltantes vuelven a la lista abierta y el retiro sin usar se anula. */
    public static function anular(OrdenCompra $ordenCompra, string $motivo, User $usuario): void
    {
        Esquema::exigir();
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se anula (mínimo 5 caracteres).']);
        }
        DB::transaction(function () use ($ordenCompra, $motivo, $usuario) {
            $oc = OrdenCompra::query()->lockForUpdate()->findOrFail($ordenCompra->id);
            if ($oc->estado !== 'en_curso') {
                throw ValidationException::withMessages(['motivo' => 'Solo se anula una orden de compra en curso.']);
            }
            if ($oc->retiro_caja_id !== null) {
                $retiro = RetiroCaja::findOrFail($oc->retiro_caja_id);
                if ($retiro->estado() === 'pendiente') {
                    Retiros::anular($retiro, "Orden de compra {$oc->numero} anulada: {$motivo}", $usuario);
                }
            }
            Faltantes::marcar($oc->items()->pluck('faltante_id')->all(), 'pendiente', $usuario);
            $oc->update(['estado' => 'anulada', 'motivo_anulacion' => mb_substr($motivo, 0, 500), 'cerrada_por' => $usuario->id, 'cerrada_at' => now()]);
            RegistroActividad::registrar('compras', 'orden_compra_anulada', 'advertencia', "Orden de compra {$oc->numero} anulada: {$motivo}", ['usuario' => $usuario, 'sujeto' => $oc]);
        });
    }

    /**
     * Texto de la lista para WhatsApp. Sin precios: es lo que hay que conseguir.
     *
     * @param  iterable<Faltante|OrdenCompraItem>  $renglones
     */
    public static function texto(string $titulo, iterable $renglones): string
    {
        $lineas = ["*{$titulo}*"];
        foreach ($renglones as $r) {
            $cantidad = $r instanceof OrdenCompraItem ? $r->cantidad_pedida : $r->cantidad;
            $orden = $r->orden?->numero;
            $pedido = Esquema::listaCompras() ? $r->pedidoItem?->pedido?->numero : null;
            $para = $orden ? " (orden {$orden})" : ($pedido ? " (pedido {$pedido})" : '');
            $nota = $r->nota && $r->nota !== "Pedido {$pedido}" ? " — {$r->nota}" : '';
            $proveedor = $r->proveedor?->nombre ? " · {$r->proveedor->nombre}" : '';
            $lineas[] = "• {$cantidad} × {$r->descripcion}{$para}{$nota}{$proveedor}";
        }

        return implode("\n", $lineas);
    }

    /**
     * La lista escrita para quien sale a comprar, para copiar y pegar: qué comprar (con su proveedor) y cómo se paga. Con
     * el efectivo que lleva: es la plata que tiene en la mano.
     */
    public static function textoParaQuienVa(OrdenCompra $ordenCompra): string
    {
        $ordenCompra->loadMissing(['items.orden:id,numero', 'items.proveedor:id,nombre', 'tomadaPor:id,name', 'retiro',
            ...(Esquema::listaCompras() ? ['items.pedidoItem.pedido:id,numero'] : [])]);
        $titulo = "Orden de compra {$ordenCompra->numero}".($ordenCompra->tomadaPor ? " · la tiene {$ordenCompra->tomadaPor->name}" : '');
        $pago = match (true) {
            $ordenCompra->retiro !== null => 'En efectivo: llevás '.Dinero::formatear(Dinero::normalizar((string) $ordenCompra->retiro->getRawOriginal('importe'))).'.',
            $ordenCompra->getAttribute('medio') === 'transferencia' => 'Por transferencia.',
            default => null,
        };

        return self::texto($titulo, $ordenCompra->items).($pago !== null ? "\n\n{$pago}" : '');
    }

    /** Enlace de WhatsApp a un usuario con la lista (null si el usuario no tiene un WhatsApp válido). */
    public static function enlace(?string $whatsapp, string $texto): ?string
    {
        $base = Telefonos::whatsapp($whatsapp);

        return $base === null ? null : $base.'?text='.rawurlencode($texto);
    }

    /**
     * Usuarios activos que pueden salir a comprar (de la base real), con su WhatsApp si lo tienen cargado.
     *
     * @return list<array{id: int, nombre: string, whatsapp: ?string}>
     */
    public static function destinatarios(): array
    {
        $conWhatsapp = Esquema::whatsappUsuarios();

        return User::on(ModoDemo::conexionReal())->where('activo', true)->whereIn('id', UsuarioRol::query()->pluck('user_id')->all())->orderBy('name')->get(['id', 'name', ...($conWhatsapp ? ['whatsapp'] : [])])
            ->map(fn (User $u) => ['id' => $u->id, 'nombre' => $u->name,
                'whatsapp' => $conWhatsapp && trim((string) $u->getAttribute('whatsapp')) !== '' ? (string) $u->getAttribute('whatsapp') : null])->values()->all();
    }

    /**
     * Un repuesto comprado para una orden que quedó en el inventario (al cerrar se eligió el inventario, o la orden no
     * admitía repuestos): lo carga a la orden quien hace de cajero. Sale del stock con el costo real de la compra.
     */
    public static function cargarALaOrden(OrdenCompraItem $item, User $usuario): void
    {
        Esquema::exigir();
        DB::transaction(function () use ($item, $usuario) {
            $i = OrdenCompraItem::query()->with(['orden', 'ordenCompra:id,numero'])->lockForUpdate()->findOrFail($item->id);
            if ($i->resultado !== 'comprado' || $i->orden === null || $i->articulo_inventario_id === null) {
                throw ValidationException::withMessages(['item' => 'Ese renglón no es un repuesto comprado para una orden.']);
            }
            if ($i->destino !== 'inventario') {
                throw ValidationException::withMessages(['item' => "«{$i->descripcion}» ya está cargado en la orden {$i->orden->numero}."]);
            }
            if (! in_array($i->orden->estado, TallerOrden::ESTADOS_REPUESTOS, true)) {
                throw ValidationException::withMessages(['item' => "La orden {$i->orden->numero} ya no admite repuestos."]);
            }
            TallerOrden::usarRepuesto($i->orden, ['articulo_inventario_id' => $i->articulo_inventario_id, 'cantidad' => $i->cantidad,
                'costo_compra' => $i->costo_unitario !== null ? Dinero::normalizar((string) $i->costo_unitario) : null, 'proveedor_id' => $i->proveedor_id], $usuario);
            $i->update(['destino' => 'orden']);
            Pausas::llego($i->orden, 'repuesto', $usuario);
            RegistroActividad::registrar('compras', 'orden_compra_a_la_orden', 'info',
                "{$i->cantidad} × {$i->descripcion} (comprado en {$i->ordenCompra?->numero}) cargado a la orden {$i->orden->numero}", ['usuario' => $usuario, 'sujeto' => $i->orden]);
        });
    }

    /**
     * Desde una orden de compra cerrada: el proveedor al que se le compró un artículo pasa a ser su proveedor favorito
     * (el preferido). Si todavía no estaba cargado en el artículo, se le agrega. Lo demás lo hace
     * ValoresArticulo::elegirProveedor (el precio del artículo pasa al de ese proveedor si tiene uno, y queda registrado).
     * Devuelve el nombre del proveedor.
     */
    public static function hacerFavorito(OrdenCompraItem $item, User $usuario): string
    {
        Esquema::exigir();

        return DB::transaction(function () use ($item, $usuario) {
            $i = OrdenCompraItem::query()->with('articulo')->lockForUpdate()->findOrFail($item->id);
            if ($i->resultado !== 'comprado' || $i->articulo === null || $i->proveedor_id === null) {
                throw ValidationException::withMessages(['item' => 'Ese renglón no es un artículo comprado a un proveedor.']);
            }
            ArticuloInventario::query()->lockForUpdate()->findOrFail($i->articulo->id);
            if (! DB::table('articulo_proveedor')->where('articulo_inventario_id', $i->articulo->id)->where('proveedor_id', $i->proveedor_id)->exists()) {
                DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $i->articulo->id, 'proveedor_id' => $i->proveedor_id,
                    'preferido' => false, 'created_at' => now(), 'updated_at' => now()]);
            }

            return ValoresArticulo::elegirProveedor($i->articulo, (int) $i->proveedor_id, $usuario);
        });
    }

    /**
     * Datos de un renglón comprado, validados.
     *
     * @param  array<string, mixed>|null  $d
     * @return array{articulo: ArticuloInventario, cantidad: int, costo: string, precio: ?string, proveedor_id: ?int, destino: string, orden: ?OrdenReparacion}
     */
    private static function lineaComprada(OrdenCompraItem $item, ?array $d, string $pago, string $clave): array
    {
        $articulo = ArticuloInventario::query()->find((int) ($d['articulo_inventario_id'] ?? 0))
            ?? throw ValidationException::withMessages(["{$clave}.articulo_inventario_id" => "Elegí el artículo comprado para «{$item->descripcion}» (o crealo)."]);
        $cantidad = (int) ($d['cantidad'] ?? 0);
        if ($cantidad < 1 || $cantidad > 1000) {
            throw ValidationException::withMessages(["{$clave}.cantidad" => 'Las unidades tienen que ser de 1 a 1000.']);
        }
        $costo = Dinero::desdeEntrada($d['costo_unitario'] ?? null);
        if ($costo === null || ! Dinero::esPositivo($costo)) {
            throw ValidationException::withMessages(["{$clave}.costo_unitario" => "Escribí cuánto costó cada unidad de «{$item->descripcion}»."]);
        }
        $precio = trim((string) ($d['precio_venta'] ?? '')) === '' ? null : Dinero::desdeEntrada($d['precio_venta']);
        $proveedorId = ! empty($d['proveedor_id']) ? (int) $d['proveedor_id'] : null;
        if ($proveedorId !== null && ! Proveedor::query()->whereKey($proveedorId)->exists()) {
            throw ValidationException::withMessages(["{$clave}.proveedor_id" => 'El proveedor elegido ya no existe.']);
        }
        self::exigirLocal($proveedorId, "{$clave}.proveedor_id");
        if ($pago === 'cuentas' && $proveedorId === null) {
            throw ValidationException::withMessages(["{$clave}.proveedor_id" => "Elegí a qué proveedor se le compró «{$item->descripcion}»."]);
        }
        $pedidoItem = Esquema::listaCompras() ? $item->pedidoItem : null;
        $destino = match ($d['destino'] ?? null) {
            'orden' => 'orden',
            'pedido' => 'pedido',
            'inventario' => 'inventario',
            default => $pedidoItem !== null ? 'pedido' : 'inventario',
        };
        if ($destino === 'pedido' && $pedidoItem === null) {
            throw ValidationException::withMessages(["{$clave}.destino" => "«{$item->descripcion}» no se pidió para un pedido: cargalo al inventario."]);
        }
        if ($destino === 'orden' && $item->orden === null) {
            throw ValidationException::withMessages(["{$clave}.destino" => "«{$item->descripcion}» no se pidió para una orden: cargalo al inventario."]);
        }
        if ($destino === 'orden' && ! in_array($item->orden->estado, TallerOrden::ESTADOS_REPUESTOS, true)) {
            throw ValidationException::withMessages(["{$clave}.destino" => "La orden {$item->orden->numero} ya no admite repuestos: cargalo al inventario."]);
        }

        return ['articulo' => $articulo, 'cantidad' => $cantidad, 'costo' => $costo, 'precio' => $precio, 'proveedor_id' => $proveedorId,
            'destino' => $destino, 'orden' => $destino === 'orden' ? $item->orden : null];
    }

    /**
     * Con el efectivo del retiro: lo comprado sale del retiro (al stock y, si va en una orden, a la orden) y el vuelto vuelve.
     *
     * @param  list<array{0: OrdenCompraItem, 1: array<string, mixed>}>  $comprados
     */
    private static function pagarConRetiro(OrdenCompra $oc, array $comprados, ?string $vuelto, User $usuario, bool $aceptaSobrante = false): void
    {
        if ($oc->retiro_caja_id === null) {
            throw ValidationException::withMessages(['pago' => 'Esta orden de compra no se llevó efectivo de la caja: pagala desde cuentas.']);
        }
        $lineas = array_map(fn (array $c) => [
            'articulo_inventario_id' => $c[1]['articulo']->id, 'cantidad' => $c[1]['cantidad'],
            'importe' => Dinero::multiplicar($c[1]['costo'], (string) $c[1]['cantidad']),
            'orden_id' => $c[1]['orden']?->id, 'proveedor_id' => $c[1]['proveedor_id'], 'precio_venta' => $c[1]['precio'],
        ], $comprados);
        Retiros::registrarCompra(RetiroCaja::findOrFail($oc->retiro_caja_id), $lineas, $usuario, $vuelto, true, $aceptaSobrante);
    }

    /**
     * Desde cuentas: una compra por proveedor (sus ítems entran al stock) pagada con las cuentas elegidas, en orden;
     * lo que no se paga queda en Por pagar. Lo que va en una orden sale del stock para esa orden con su costo real.
     *
     * @param  list<array{0: OrdenCompraItem, 1: array<string, mixed>}>  $comprados
     * @param  list<array<string, mixed>>  $pagos
     */
    private static function pagarDesdeCuentas(OrdenCompra $oc, array &$comprados, array $pagos, User $usuario): void
    {
        $porProveedor = collect($comprados)->groupBy(fn (array $c) => $c[1]['proveedor_id'], preserveKeys: true);
        $totales = $porProveedor->map(fn (Collection $g) => $g->reduce(fn (string $s, array $c) => Dinero::sumar($s, Dinero::multiplicar($c[1]['costo'], (string) $c[1]['cantidad'])), '0.00'));
        $reparto = self::repartirPagos(array_values($pagos), $totales->all());

        foreach ($porProveedor as $proveedorId => $grupo) {
            $pagosCompra = $reparto[$proveedorId] ?? [];
            $medio = $pagosCompra === [] ? null : CuentaFinanciera::query()->whereKey($pagosCompra[0]['cuenta_financiera_id'])->value('medio');
            $compra = Tesoreria::movimientoProveedor(Proveedor::findOrFail($proveedorId), [
                'tipo' => 'compra', 'importe' => $totales[$proveedorId], 'descripcion' => "Orden de compra {$oc->numero}",
                'ingresar_stock' => true, 'pagar_ahora' => $medio, 'pagos' => $pagosCompra,
                'lineas' => $grupo->map(fn (array $c) => ['tipo' => 'articulo', 'id' => $c[1]['articulo']->id, 'cantidad' => $c[1]['cantidad'],
                    'costo_unitario' => $c[1]['costo'], 'precio_venta' => $c[1]['precio']])->values()->all(),
            ], $usuario);
            foreach ($grupo as $i => $c) {
                $comprados[$i][1]['compra_id'] = $compra->id;
                if ($c[1]['orden'] !== null) {
                    TallerOrden::usarRepuesto($c[1]['orden'], ['articulo_inventario_id' => $c[1]['articulo']->id, 'cantidad' => $c[1]['cantidad'],
                        'costo_compra' => $c[1]['costo'], 'proveedor_id' => $proveedorId], $usuario);
                }
            }
        }
    }

    /**
     * Reparte los pagos (cada cuenta con su importe) entre las compras de cada proveedor, en orden. Una cuenta en divisa
     * solo se acepta si hay un único proveedor (va entera a esa compra). La suma no puede pasar el total.
     *
     * @param  list<array<string, mixed>>  $pagos
     * @param  array<int, string>  $totales
     * @return array<int, list<array<string, mixed>>>
     */
    private static function repartirPagos(array $pagos, array $totales): array
    {
        if ($pagos === []) {
            return [];
        }
        $proveedores = array_keys($totales);
        if (count($proveedores) === 1) {
            return [$proveedores[0] => $pagos];
        }
        $restante = $totales;
        $reparto = [];
        $suma = '0.00';
        foreach ($pagos as $i => $p) {
            $cuenta = CuentaFinanciera::query()->where('activa', true)->find((int) ($p['cuenta_financiera_id'] ?? 0))
                ?? throw ValidationException::withMessages(["pagos.{$i}.cuenta_financiera_id" => 'Elegí una cuenta activa.']);
            if (Cuentas::enDivisa($cuenta)) {
                throw ValidationException::withMessages(["pagos.{$i}.cuenta_financiera_id" => "Con varios proveedores, pagá desde cuentas en pesos ({$cuenta->nombre} es en {$cuenta->moneda})."]);
            }
            $importe = Dinero::desdeEntrada($p['importe'] ?? null);
            if ($importe === null || ! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(["pagos.{$i}.importe" => "Indicá cuánto salió de {$cuenta->nombre}."]);
            }
            $suma = Dinero::sumar($suma, $importe);
            foreach ($proveedores as $prov) {
                if (! Dinero::esPositivo($importe)) {
                    break;
                }
                if (! Dinero::esPositivo($restante[$prov])) {
                    continue;
                }
                $parte = Dinero::comparar($importe, $restante[$prov]) > 0 ? $restante[$prov] : $importe;
                $reparto[$prov][] = ['cuenta_financiera_id' => $cuenta->id, 'importe' => $parte];
                $restante[$prov] = Dinero::restar($restante[$prov], $parte);
                $importe = Dinero::restar($importe, $parte);
            }
        }
        $total = array_reduce($totales, fn (string $s, string $t) => Dinero::sumar($s, $t), '0.00');
        if (Dinero::comparar($suma, $total) > 0) {
            throw ValidationException::withMessages(['pagos' => 'Lo pagado ('.Dinero::formatear($suma).') supera el total comprado ('.Dinero::formatear($total).').']);
        }

        return $reparto;
    }

    private static function exigirEnLista(Faltante $faltante): void
    {
        if ($faltante->estado !== 'pendiente') {
            throw ValidationException::withMessages(['faltante' => 'Ese renglón ya no está en la lista abierta (alguien la tomó).']);
        }
    }

    /** En la lista de compras solo van proveedores locales: un importador se rechaza. */
    private static function exigirLocal(mixed $proveedorId, string $clave): void
    {
        if ($proveedorId === null || $proveedorId === '' || ! Esquema::categoriaProveedores()) {
            return;
        }
        if (Proveedor::query()->whereKey((int) $proveedorId)->value('categoria') === 'importador') {
            throw ValidationException::withMessages([$clave => 'En la lista de compras solo van proveedores locales: ese proveedor es importador.']);
        }
    }

    /** Si el proveedor que quedó (el preferido del artículo o el del pedido) es importador, el renglón queda sin proveedor. */
    private static function soloLocal(Faltante $faltante): Faltante
    {
        if ($faltante->proveedor_id !== null && Esquema::categoriaProveedores()
            && Proveedor::query()->whereKey($faltante->proveedor_id)->value('categoria') === 'importador') {
            $faltante->forceFill(['proveedor_id' => null])->save();
        }

        return $faltante;
    }
}
