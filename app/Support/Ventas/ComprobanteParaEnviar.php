<?php

namespace App\Support\Ventas;

use App\Models\Cliente;
use App\Models\MedioPago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Support\Ajustes\Apariencia;
use App\Support\Ajustes\Negocio;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Telefonos;
use App\Support\Inventario\NombreArticulo;

/**
 * V2: comprobante de una venta o de un pedido para mandarle al cliente: un texto con emojis (WhatsApp) y los datos con
 * que el navegador dibuja la imagen. Solo lo que el cliente necesita: número, fecha, qué se llevó o pidió, importes y
 * pagos. Nunca costos, proveedores ni quién lo atendió.
 *
 * @phpstan-type Comprobante array{titulo: string, numero: string, fecha: string, cliente: ?string, whatsapp: ?string,
 *     renglones: list<array{texto: string, importe: ?string}>, totales: list<array{etiqueta: string, importe: string, destacado: bool}>,
 *     notas: list<string>, texto: string, negocio: array{nombre: string, logo: ?string}}
 */
final class ComprobanteParaEnviar
{
    /** @return Comprobante */
    public static function deVenta(Venta $venta): array
    {
        $venta->loadMissing(['cliente.contactos', 'detalles', 'pagos']);
        $renglones = $venta->detalles->map(function (VentaDetalle $d) {
            $devuelta = $d->cantidad_devuelta > 0 ? " ({$d->cantidad_devuelta} devuelto".($d->cantidad_devuelta > 1 ? 's' : '').')' : '';

            return ['texto' => "{$d->cantidad} × ".NombreArticulo::sinProveedor((string) $d->descripcion).$devuelta, 'importe' => Dinero::normalizar($d->getRawOriginal('subtotal'))];
        })->values()->all();

        $descuento = Dinero::normalizar($venta->getRawOriginal('descuento'));
        $pagado = $venta->pagos->reduce(fn (string $t, $p) => Dinero::sumar($t, Dinero::normalizar($p->getRawOriginal('importe'))), '0.00');
        $totales = [
            ...(Dinero::esPositivo($descuento) ? [['etiqueta' => 'Descuento', 'importe' => Dinero::negar($descuento), 'destacado' => false]] : []),
            ['etiqueta' => 'Total', 'importe' => Dinero::normalizar($venta->getRawOriginal('total')), 'destacado' => true],
            ...(Dinero::esPositivo($pagado) ? [['etiqueta' => 'Pagado', 'importe' => $pagado, 'destacado' => false]] : []),
        ];
        $pendiente = $venta->cliente_id ? (CuentaCorriente::totalesDeOrigen($venta)['pendiente'] ?? '0.00') : '0.00';
        if (Dinero::esPositivo($pendiente)) {
            $totales[] = ['etiqueta' => 'Falta pagar', 'importe' => $pendiente, 'destacado' => false];
        }
        $medios = $venta->pagos->pluck('medio')->unique()->map(fn ($m) => MedioPago::nombre($m))->values()->all();
        $notas = array_values(array_filter([
            $venta->estado === 'anulada' ? 'Venta anulada.' : null,
            $medios !== [] ? 'Pagó con: '.implode(', ', $medios).'.' : null,
        ]));

        return self::armar('Comprobante de venta', '🧾', $venta->numero, $venta->fecha->format('d/m/Y H:i'), $venta->cliente,
            '🛒 *Detalle*', $renglones, $totales, $notas, '¡Gracias por tu compra! 🙌');
    }

    /** @return Comprobante */
    public static function dePedido(Pedido $pedido): array
    {
        $pedido->loadMissing(['cliente.contactos', 'items']);
        $renglones = $pedido->items->map(function (PedidoItem $i) {
            $precio = $i->getRawOriginal('precio');

            return ['texto' => "{$i->cantidad} × ".NombreArticulo::sinProveedor((string) $i->descripcion),
                'importe' => $precio === null ? null : Dinero::multiplicar(Dinero::normalizar((string) $precio), (string) $i->cantidad)];
        })->values()->all();

        $total = Pedidos::total($pedido);
        $senia = Pedidos::senado($pedido);
        $totales = [
            ...($total !== null ? [['etiqueta' => 'Total', 'importe' => $total, 'destacado' => true]] : []),
            ...(Dinero::esPositivo($senia) ? [['etiqueta' => 'Seña', 'importe' => $senia, 'destacado' => false]] : []),
        ];
        if ($total !== null && Dinero::esPositivo(Dinero::restar($total, $senia))) {
            $totales[] = ['etiqueta' => 'Falta pagar', 'importe' => Dinero::restar($total, $senia), 'destacado' => false];
        }
        $notas = array_values(array_filter([
            'Estado: '.(Pedido::ESTADOS[$pedido->estado] ?? $pedido->estado).'.',
            $total === null ? 'Hay precios a confirmar: te avisamos el total.' : null,
        ]));

        return self::armar('Pedido', '📦', $pedido->numero, $pedido->fecha->format('d/m/Y H:i'), $pedido->cliente,
            '📋 *Lo que pediste*', $renglones, $totales, $notas, 'Te avisamos cuando llegue. 🙌');
    }

    /**
     * @param  list<array{texto: string, importe: ?string}>  $renglones
     * @param  list<array{etiqueta: string, importe: string, destacado: bool}>  $totales
     * @param  list<string>  $notas
     * @return Comprobante
     */
    private static function armar(string $titulo, string $emoji, string $numero, string $fecha, ?Cliente $cliente, string $encabezado,
        array $renglones, array $totales, array $notas, string $cierre): array
    {
        $nombre = $cliente?->nombreCompleto();
        $negocio = Negocio::nombreComercial();
        $emojiTotal = ['Total' => '💰', 'Pagado' => '✅', 'Seña' => '💵', 'Falta pagar' => '⏳', 'Descuento' => '🏷️'];

        $lineas = [
            "{$emoji} *{$titulo} {$numero}*",
            ...($negocio !== '' ? ["🏪 {$negocio}"] : []),
            "📅 {$fecha}",
            ...($nombre ? ["👤 {$nombre}"] : []),
            '',
            $encabezado,
            ...array_map(fn ($r) => "• {$r['texto']} — ".($r['importe'] === null ? 'precio a confirmar' : Dinero::formatear($r['importe'])), $renglones),
            '',
            ...array_map(fn ($t) => ($emojiTotal[$t['etiqueta']] ?? '•').' '.($t['destacado'] ? "*{$t['etiqueta']}: ".Dinero::formatear($t['importe']).'*' : "{$t['etiqueta']}: ".Dinero::formatear($t['importe'])), $totales),
            ...($notas !== [] ? ['', ...array_map(fn ($n) => "📌 {$n}", $notas)] : []),
            '',
            $cierre,
        ];

        return [
            'titulo' => $titulo,
            'numero' => $numero,
            'fecha' => $fecha,
            'cliente' => $nombre,
            'whatsapp' => Telefonos::whatsappDeCliente($cliente),
            'renglones' => $renglones,
            'totales' => $totales,
            'notas' => $notas,
            'texto' => implode("\n", $lineas),
            'negocio' => ['nombre' => $negocio, 'logo' => Apariencia::logoUrl('comprobante') ?? Apariencia::logoUrl('menu')],
        ];
    }
}
