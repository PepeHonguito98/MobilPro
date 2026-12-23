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
                'clave' => '2027-01-buscar-sin-acentos',
                'fecha' => '2026-12-22',
                'titulo' => 'El buscador ya no distingue acentos',
                'sector' => 'inicio',
                'capacidades' => ['clientes.ver', 'ordenes.ver', 'inventario.ver', 'ventas.ver'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-buscar-sin-acentos/1.png', 'texto' => 'Podés escribir con o sin acento: «julian» encuentra a Julián, «bateria» a Batería y «pena» a Peña. Vale en todos los buscadores (clientes, órdenes, inventario, ventas, proveedores…). Los guiones, puntos y espacios se siguen respetando.'],
                ],
            ],
            [
                'clave' => '2027-01-pagar-con-billetera',
                'fecha' => '2026-12-22',
                'titulo' => 'Pagar lo que debe con la billetera, desde la ficha del cliente',
                'sector' => ['panel.clientes.show'],
                'capacidades' => ['ventas.cobrar', 'ordenes.cobrar'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-pagar-con-billetera/1.png', 'texto' => 'Si el cliente tiene plata a favor, cada venta u orden que debe muestra «Pagar con billetera».'],
                    ['imagen' => 'novedades/2027-01-pagar-con-billetera/2.png', 'texto' => 'Elegís cuánto usar (de entrada, lo que alcanza para pagarla). No pasa por la caja: se usa la plata que ya dejó.'],
                ],
            ],
            [
                'clave' => '2027-01-cuenta-por-categoria',
                'fecha' => '2026-12-22',
                'titulo' => 'Cuenta para cobrar cada categoría',
                'sector' => ['panel.finanzas.cuentas', 'panel.ventas.create'],
                'capacidades' => ['tesoreria.cuentas'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-cuenta-por-categoria/1.png', 'texto' => 'En Finanzas → Cuentas, «Cuenta para cobrar cada categoría» elige a qué cuenta entra lo que se vende de cada categoría, por medio de pago (ej. Módulos en efectivo → «Efectivo módulos»). Vacío: la cuenta por defecto del medio.'],
                    ['imagen' => 'novedades/2027-01-cuenta-por-categoria/2.png', 'texto' => 'Al vender, si no elegís la cuenta a mano dice «Según la categoría». Si la venta mezcla categorías, el pago se divide según lo vendido de cada una. Las órdenes de reparación siguen como antes.'],
                ],
            ],
            [
                'clave' => '2027-01-faltantes-proveedor',
                'fecha' => '2026-12-22',
                'titulo' => 'Faltantes por proveedor, con el mensaje listo',
                'sector' => ['panel.faltantes'],
                'capacidades' => ['faltantes.gestionar'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-faltantes-proveedor/1.png', 'texto' => 'Arriba elegí el proveedor: queda solo su lista, y los sugeridos por stock mínimo de ese proveedor. Cambiá la cantidad de cada artículo y «Ver el mensaje» la muestra al momento. WhatsApp abre el chat del proveedor si tiene número cargado.'],
                ],
            ],
            [
                'clave' => '2027-01-stock-por-proveedor',
                'fecha' => '2026-12-22',
                'titulo' => 'Stock de cada proveedor en la ficha del artículo',
                'sector' => ['panel.inventario.edit'],
                'capacidades' => ['inventario.editar'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-stock-por-proveedor/1.png', 'texto' => 'Al editar un artículo con proveedores, escribí cuántas unidades hay de cada uno (y «Sin proveedor»). El stock total es la suma y cada cambio queda en el historial como un ajuste de ese proveedor. Fuera de la ficha, el total se sigue cambiando como siempre.'],
                ],
            ],
            [
                'clave' => '2027-01-plata-clientes',
                'fecha' => '2026-12-21',
                'titulo' => 'Plata a favor de clientes en Cuentas',
                'sector' => ['panel.finanzas.cuentas'],
                'capacidades' => ['finanzas.ver'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-plata-clientes/1.png', 'texto' => 'En Finanzas → Cuentas, «Plata a favor de clientes» muestra cuánta plata tienen a favor los clientes y de quién es (tocá el nombre para ir a su ficha). Es lo que pueden usar para pagar, como en su billetera: lo que deben no se descuenta y las señas de pedidos u órdenes abiertos no cuentan. Es plata de ellos, como una deuda del negocio: no se le agrega ni se transfiere plata, baja sola cuando la usan o se les devuelve. Si nadie tiene plata a favor, figura en cero.'],
                ],
            ],
            [
                'clave' => '2027-01-eliminar-usuarios',
                'fecha' => '2026-12-21',
                'titulo' => 'Eliminar cuentas de usuario en MODO AVATAR y la lista asignada sin perderse',
                'sector' => ['panel.usuarios.index', 'panel.compras.create'],
                'capacidades' => ['usuarios.administrar', 'compras.registrar'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-eliminar-usuarios/1.png', 'texto' => 'Con el MODO AVATAR encendido, en Usuarios cada cuenta tiene «Eliminar» (por ejemplo, para las cuentas de pruebas viejas). Antes de confirmar ves qué registró en cada base y qué pasa con cada cosa: lo que tiene uso (ventas, caja, órdenes…) pasa a la cuenta que elijas, la autoría de la auditoría queda en blanco y el rol, los permisos y las notificaciones se borran. Pide el motivo y escribir el nombre, y queda en las intervenciones. La propia cuenta y la del superadministrador no se eliminan. Además, al asignar la lista de compras a otra persona, el WhatsApp se abre recién cuando la orden de compra quedó en curso; si falta algo, se ve qué es arriba del botón.', 'capacidades' => ['usuarios.administrar']],
                ],
            ],
            [
                'clave' => '2027-01-historial-compras',
                'fecha' => '2026-12-21',
                'titulo' => 'Historial de compras, lista para copiar, aviso a todos y pedidos sin venta',
                'sector' => ['panel.compras.create', 'panel.pedidos.index', 'panel.ordenes.show'],
                'capacidades' => ['compras.registrar', 'ventas.ver'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-historial-compras/1.png', 'texto' => 'En la Lista de compras, «Historial» muestra todas las órdenes de compra: quién salió a comprar, cómo se pagó, qué se compró y cuánto. Al tomar la lista podés elegir a cualquier persona del personal; se abre la orden de compra con la «Lista para pasar», lista para copiar y pegar, y a todos les llega en la campanita quién la tomó. Al cerrarla en efectivo, el vuelto esperado se calcula solo (lo llevado menos lo comprado). Si un repuesto comprado para una orden quedó en el inventario, la orden lo avisa y quien hace de cajero lo carga con «Cargar a la orden».', 'capacidades' => ['compras.registrar']],
                    ['imagen' => 'novedades/2027-01-historial-compras/2.png', 'texto' => 'En Pedidos, el botón «Sin venta» muestra los pedidos que no se transformaron en venta: los que siguen abiertos y los cancelados, con los días que llevan y el motivo de la cancelación.', 'capacidades' => ['ventas.ver']],
                ],
            ],
            [
                'clave' => '2027-01-lista-vigente',
                'fecha' => '2026-12-20',
                'titulo' => 'Pedidos a la lista de compras y proveedores locales o importadores',
                'sector' => ['panel.proveedores.index', 'panel.ventas.create', 'panel.ordenes.show'],
                'capacidades' => ['proveedores.ver', 'ventas.crear', 'compras.registrar', 'ordenes.trabajar'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-lista-vigente/1.png', 'texto' => 'En Proveedores ves de cada uno su número (WhatsApp o teléfono, tocalo para escribirle o llamarlo), dónde está y si es Local o Importador. La categoría se cambia en su ficha; los que ya estaban quedaron como Local. En la lista de compras solo se eligen proveedores locales.', 'capacidades' => ['proveedores.ver']],
                    ['imagen' => 'novedades/2027-01-lista-vigente/2.png', 'texto' => 'Al crear un pedido, la casilla «Agregar lo que falta a la lista de compras» viene marcada: lo que no hay en stock queda en la lista, que sigue abierta hasta que alguien la tome. La seña es opcional. Si alguien ya salió a comprar, podés elegir sumarlo a esa orden de compra en curso. Lo mismo desde «Pedir repuesto» en la orden y desde la ficha del pedido.', 'capacidades' => ['ventas.crear']],
                ],
            ],
            [
                'clave' => '2027-01-ordenes-compra',
                'fecha' => '2026-12-20',
                'titulo' => 'Lista de compras y órdenes de compra',
                'sector' => ['panel.ordenes.show', 'panel.compras.create'],
                'capacidades' => ['ordenes.trabajar', 'compras.registrar'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-ordenes-compra/1.png', 'texto' => 'Desde la orden, «Pedir repuesto» anota lo que hace falta comprar para ese equipo, aunque no haya stock o no esté en el inventario. En la orden se ve en qué quedó: en la lista, salieron a comprarlo, comprado o no se consiguió.'],
                    ['imagen' => 'novedades/2027-01-lista-compras/1.png', 'texto' => 'Nueva compra ahora es la «Lista de compras»: lo que hay que salir a comprar, para el stock, para una orden o para un pedido de un cliente («Agregar a la lista de compras» desde el pedido). El proveedor se elige en cada renglón. Con «Tomar la lista» se elige quién va y cómo se paga: en efectivo (por defecto), cuánto se le da y de dónde, la caja y/o una o varias cuentas, y queda a rendir por quien va; o por transferencia, que se anota al volver. Ahí nace la orden de compra en curso (OC): al volver se carga qué se compró, a qué costo y precio, y si va a la orden, al pedido (queda apartado) o al inventario. Lo que no se consiguió vuelve a la lista. Una compra ya hecha, con su comprobante, se carga con «Anotar una compra ya hecha».'],
                ],
            ],
            [
                'clave' => '2027-01-pantallas-chicas',
                'fecha' => '2026-12-20',
                'titulo' => 'Todo entra en el celular',
                'sector' => ['panel'],
                'capacidades' => [],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-pantallas-chicas/1.png', 'texto' => 'En el celular la barra de arriba muestra solo los íconos, así el título de la página se lee entero. Se revisaron todas las pantallas a lo ancho de un celular: nada queda cortado, y las tablas anchas se deslizan de costado dentro de su recuadro.'],
                ],
            ],
            [
                'clave' => '2027-01-ficha-proveedor',
                'fecha' => '2026-12-20',
                'titulo' => 'Ficha del proveedor y compras pagadas con varias cuentas',
                'sector' => ['panel.proveedores.index', 'panel.compras.create'],
                'capacidades' => ['proveedores.ver', 'compras.registrar'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-ficha-proveedor/1.png', 'texto' => 'Cada proveedor tiene su ficha: tocá su nombre en Proveedores. Ahí ves los artículos que te provee, con su stock y su precio, y, si ves finanzas, cuánto se le debe y sus últimas compras y pagos.'],
                    ['imagen' => 'novedades/2027-01-ficha-proveedor/2.png', 'texto' => 'Cargá sus contactos (WhatsApp, teléfono, correo) para escribirle con un toque, y su dirección, localidad y notas.'],
                    ['imagen' => 'novedades/2027-01-ficha-proveedor/3.png', 'texto' => 'En Nueva compra, «¿Se pagó en el momento?» ofrece primero Efectivo y Transferencia. Tocá las cajitas de las cuentas de las que salió la plata, una o varias, cada una con su importe. Lo que no se paga queda en Por pagar.'],
                ],
            ],
            [
                'clave' => '2027-01-historial-cuenta-cierre',
                'fecha' => '2026-12-20',
                'titulo' => 'Historial de ventas, cuenta de la compra y cierre con control',
                'sector' => ['panel.ventas.create', 'panel.compras.create', 'panel.ordenes.show'],
                'capacidades' => ['ventas.ver', 'compras.registrar', 'ordenes.control_calidad'],
                'pasos' => [
                    ['imagen' => 'novedades/2027-01-historial-cuenta-cierre/1.png', 'texto' => 'En Nueva venta, «Historial de ventas» muestra las últimas ventas con un buscador, sin perder la venta que estás cargando. Cada una se abre en otra pestaña.'],
                    ['imagen' => 'novedades/2027-01-ficha-proveedor/3.png', 'texto' => 'En Nueva compra, si se pagó, elegís las cuentas de las que salió la plata, con su saldo. Desde una cuenta en divisa cargás la cantidad y la cotización.'],
                    ['imagen' => 'novedades/2027-01-historial-cuenta-cierre/3.png', 'texto' => 'Una orden que tomó un técnico la puede cerrar como lista otra persona: completa el control de calidad, que es su firma, y la reparación queda del técnico. Socios y Programador pueden quedarse con la reparación.'],
                ],
            ],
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
