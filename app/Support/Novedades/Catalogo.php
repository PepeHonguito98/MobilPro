<?php

namespace App\Support\Novedades;

/**
 * Novedades del sistema: qué cambió, con capturas y poco texto. Se agrega una con cada cambio visible.
 *
 * Cada novedad:
 * - clave: única y fija (si cambia, cuenta como otra novedad). Sus capturas van en public/novedades/{clave}/.
 * - fecha (AAAA-MM-DD) y titulo.
 * - sector: 'inicio' (cambios del menú, se muestra en Inicio) o nombres de ruta donde se muestra (admite «*»).
 * - capacidades: quien tenga alguna la ve (solo muestra: la novedad no da acceso a nada).
 * - pasos: una captura y una o dos líneas de texto cada uno. Un paso con «capacidades» propias se omite para
 *   quien no tiene ninguna (ej. el formulario de edición para quien solo consulta).
 *
 * Nace desactivada: se activa en Ajustes → Novedades (Novedades::cambiar).
 */
final class Catalogo
{
    /**
     * @return list<array{clave: string, fecha: string, titulo: string, sector: string|list<string>, capacidades: list<string>,
     *   pasos: list<array{imagen: string, texto: string, capacidades?: list<string>}>}>
     */
    public static function todas(): array
    {
        return [
            [
                'clave' => '2027-01-cotizados-taller',
                'fecha' => '2026-12-19',
                'titulo' => 'Cotizados en el taller',
                'sector' => ['panel.tablero'],
                'capacidades' => ['ordenes.ver'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-cotizados-taller/1.png', 'texto' => 'En «En espera» los presupuestos enviados que esperan la respuesta del cliente van aparte, con su cantidad: «Cotizados: esperan respuesta del cliente». Debajo, las que esperan un repuesto, están en pausa o tienen el presupuesto rechazado.'],
                ],
            ],
            [
                'clave' => '2027-01-precios-proveedor',
                'fecha' => '2026-12-18',
                'titulo' => 'Precios, costos y stock por proveedor',
                'sector' => ['panel.inventario', 'panel.ventas.create', 'panel.compras.create'],
                'capacidades' => ['inventario.precios'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-precios-proveedor/1.png', 'texto' => 'Cada artículo tiene su precio, su costo y su stock con cada proveedor. Tocá la flecha del precio para verlos; tocar otro proveedor lo vuelve el preferido y el artículo pasa a tener su precio.'],
                    ['imagen' => 'novedades/2027-01-precios-proveedor/2.png', 'texto' => 'En la ficha cambiás el precio de cada proveedor y pasás unidades de uno a otro. Las compras entran al stock de su proveedor con costo y precio de venta, y se pueden pagar con la caja del día.'],
                    ['imagen' => 'novedades/2027-01-precios-proveedor/3.png', 'texto' => 'En Nueva venta buscás cualquier proveedor (o agregás uno nuevo) en cada línea; abajo ves el stock de cada uno. Sale primero lo que hay de él, cobra su precio y queda como preferido. En la ficha del artículo, «+ Agregar proveedor» suma cualquiera con su precio.'],
                    ['imagen' => 'novedades/2027-01-precios-proveedor/4.png', 'texto' => 'En un pedido buscás cualquier proveedor o agregás uno nuevo ahí mismo. Si el artículo ya tiene precio con él, completa el precio pactado; queda anotado en el pedido y «Registrar compra» abre la compra con ese proveedor.'],
                ],
            ],
            [
                'clave' => '2026-12-billetera-cliente',
                'fecha' => '2026-12-18',
                'titulo' => 'Billetera del cliente',
                'sector' => ['panel.ventas.create', 'panel.ordenes.show', 'panel.clientes.show'],
                'capacidades' => ['ventas.crear', 'ordenes.cobrar', 'cuentas.ver'],
                'pasos' => [
                    ['imagen' => 'novedades/2026-12-billetera-cliente/1.png', 'texto' => 'Al elegir el cliente, su billetera aparece arriba: todo el dinero que dejó a favor, y aparte lo que debe. «Usar billetera para pagar» arma el pago solo.'],
                    ['imagen' => 'novedades/2026-12-billetera-cliente/2.png', 'texto' => 'En la venta, elegir «Billetera» como medio completa el importe solo. Si paga el resto con un billete más grande, elegís usar menos billetera o darle el vuelto. Al cobrar una orden también está como medio. No pasa por la caja.'],
                ],
            ],
            [
                'clave' => '2026-12-buscar-ordenes-por',
                'fecha' => '2026-12-18',
                'titulo' => 'Buscar órdenes por cliente, número o equipo',
                'sector' => ['panel.ordenes.index', 'panel.tablero'],
                'capacidades' => ['ordenes.ver'],
                'pasos' => [
                    ['imagen' => 'novedades/2026-12-buscar-ordenes-por/1.png', 'texto' => 'Arriba del buscador elegí dónde buscar: Cliente, N.º de orden o Equipo. «Todo» busca como siempre.'],
                    ['imagen' => 'novedades/2026-12-buscar-ordenes-por/2.png', 'texto' => 'Por número alcanza con los últimos dígitos, sin que aparezcan teléfonos ni IMEI parecidos.'],
                ],
            ],
            [
                'clave' => '2026-12-estrellas-taller',
                'fecha' => '2026-12-18',
                'titulo' => 'Estrellas en el taller',
                'sector' => ['panel.tablero'],
                'capacidades' => ['ordenes.pactar'],
                'pasos' => [
                    ['imagen' => 'novedades/2026-12-estrellas-taller/1.png', 'texto' => 'Tocá la ☆ de una orden para darle prioridad. Podés poner para cuándo la necesitás: es interna, no cambia la fecha del cliente.'],
                    ['imagen' => 'novedades/2026-12-estrellas-taller/2.png', 'texto' => 'Las órdenes con estrella aparecen arriba del taller y primeras en su sector. Cada persona tiene un límite de estrellas (lo ajusta el Programador en Preferencias).'],
                ],
            ],
            [
                'clave' => '2026-12-recuento-en-equipo',
                'fecha' => '2026-12-18',
                'titulo' => 'Recuento de stock en equipo',
                'sector' => ['panel.inventario'],
                'capacidades' => ['inventario.contar'],
                'pasos' => [
                    ['imagen' => 'novedades/2026-12-recuento-en-equipo/1.png', 'texto' => 'El recuento es de todo el inventario: cada artículo queda en rojo hasta contarlo.'],
                    ['imagen' => 'novedades/2026-12-recuento-en-equipo/2.png', 'texto' => '«Contar en la tabla»: tocá el stock en rojo, escribí cuántos hay y Enter. Si está bien, ✓.'],
                    ['imagen' => 'novedades/2026-12-recuento-en-equipo/3.png', 'texto' => 'Queda en verde con la fecha y quién contó. Vendedores, socios y programadores cuentan a la vez, también desde el celular.'],
                ],
            ],
            [
                'clave' => '2026-12-etiquetas-a-mano',
                'fecha' => '2026-12-17',
                'titulo' => 'Etiquetas de cajas a mano',
                'sector' => ['panel.inventario.etiquetas'],
                'capacidades' => ['inventario.editar'],
                'pasos' => [
                    ['imagen' => 'novedades/2026-12-etiquetas-a-mano/1.png', 'texto' => '«Elegir artículos»: buscá cada módulo, elegí cuántas etiquetas lleva y juntá hasta 3 en una caja compartida.'],
                    ['imagen' => 'novedades/2026-12-etiquetas-a-mano/2.png', 'texto' => '«Empezar en la etiqueta» aprovecha una hoja ya usada. La ✕ quita una etiqueta antes de imprimir.'],
                    ['imagen' => 'novedades/2026-12-etiquetas-a-mano/3.png', 'texto' => 'Desde la ficha de un módulo, «Imprimir etiqueta» lo agrega a la lista.'],
                ],
            ],
            [
                'clave' => '2026-12-codigos-caja',
                'fecha' => '2026-12-17',
                'titulo' => 'Códigos de caja en el inventario',
                'sector' => ['panel.inventario', 'panel.inventario.*'],
                'capacidades' => ['inventario.ver'],
                'pasos' => [
                    ['imagen' => 'novedades/2026-12-codigos-caja/1.png', 'texto' => 'Cada módulo muestra a la izquierda la caja donde está guardado: SAM-001, SAM-001/M, SAM-001/OM…'],
                    ['imagen' => 'novedades/2026-12-codigos-caja/2.png', 'texto' => 'Buscá por el código (ej. «sam-001») u ordená la tabla por caja.'],
                    ['imagen' => 'novedades/2026-12-codigos-caja/3.png', 'texto' => 'Al editar un módulo se puede corregir su código. Vacío, se asigna solo.', 'capacidades' => ['inventario.editar']],
                    ['imagen' => 'novedades/2026-12-codigos-caja/4.png', 'texto' => 'Menú ⚙ → «Etiquetas de cajas»: etiquetas de 10 × 9,5 cm, 6 por hoja A4, para imprimir.', 'capacidades' => ['inventario.editar']],
                ],
            ],
        ];
    }
}
