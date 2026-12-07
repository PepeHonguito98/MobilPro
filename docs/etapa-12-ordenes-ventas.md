# Etapa 12: Órdenes de reparación, ventas y movimientos de inventario

En el menú lateral aparecen dos secciones nuevas, entre Clientes y Equipos:
- **Órdenes de reparación** (`/panel/ordenes`).
- **Ventas** (`/panel/ventas`).

Ambas usan la cuenta corriente de la etapa 11 y una tabla nueva de movimientos de stock.

Esta etapa no modifica los 489 módulos, las 851 compatibilidades, el catálogo de dispositivos, los 39 equipos, los proveedores ni los clientes existentes. Tampoco hay columnas nuevas en tablas que ya existían.

## 1. Tablas nuevas

| Migración | Tablas |
|---|---|
| `2026_12_03_190000` | `numeradores` y `inventario_movimientos` |
| `2026_12_03_191000` | `ordenes_reparacion`, `orden_estados_historial`, `orden_checklist`, `orden_accesorios`, `orden_diagnosticos`, `orden_cotizaciones`, `orden_cotizacion_detalles`, `orden_autorizaciones`, `orden_repuestos`, `orden_pruebas`, `orden_adjuntos` y `orden_entregas` |
| `2026_12_03_192000` | `ventas`, `venta_detalles`, `venta_pagos`, `venta_devoluciones` y `venta_devolucion_detalles` |
| `2026_12_03_193000` | `datos_demo`: registro de lo que creó la seed de demostración |

## 2. Numeración

Las órdenes se numeran `OR-2026-000001` y las ventas `V-2026-000001`. Cada serie lleva su propio contador anual en `numeradores` (`App\Support\Numerador`).

- La fila de la serie se bloquea con `SELECT … FOR UPDATE` hasta que termina la transacción que guarda la orden o la venta. Dos operaciones simultáneas nunca reciben el mismo número.
- El contador solo avanza: **un número no se reutiliza**, aunque la orden se cancele o se borre.
- El número no depende del id de PostgreSQL.
- Probado en PostgreSQL con 6 procesos simultáneos × 25 órdenes: salieron 150 números distintos y correlativos, del 1 al 150.

## 3. Órdenes de reparación

### Alta (`/panel/ordenes/nueva`)

**Cliente.** Se busca por nombre, teléfono o documento. Si no existe, se crea con un alta rápida (nombre, apellido y teléfono opcional) sin salir de la pantalla.

**Equipo.**
- Se elige un modelo del catálogo.
- Si el modelo no está, se marca **«No está en el catálogo»** y se escriben la marca y el modelo. La orden queda con una *solicitud de alta* pendiente. **No se crea ningún dispositivo**: el panel avisa cuántas órdenes esperan y, cuando el modelo se carga en el catálogo, se vincula desde la ficha.

**Unidad y recepción.**
- IMEI, serie, color y estado de encendido.
- La **falla informada por el cliente**, que queda separada del diagnóstico del técnico.
- Fecha estimada, técnico y medio de comunicación preferido.

**Checklist, daños y accesorios.** Para cada ítem del checklist se marca funciona, presenta falla, no probado o no aplica.

**Desbloqueo.** **No se guardan contraseñas, PIN ni patrones.** Solo se registra una de estas opciones:
- no informado;
- sin bloqueo;
- el cliente desbloquea en persona;
- el cliente autoriza reparar sin pruebas.

**Autorización previa.** Opcional: un importe hasta el cual el cliente autoriza reparar sin una cotización.

Todo se guarda en una transacción, con una copia de los datos del cliente y del equipo tal como estaban al recibirlo. Los comprobantes viejos no cambian aunque después se editen el cliente o el catálogo.

### Estados

Hay 12 estados:
1. Recibido
2. Pendiente de diagnóstico
3. En diagnóstico
4. Esperando aprobación
5. Esperando repuesto
6. Pendiente de reparación
7. En reparación
8. En control de calidad
9. Listo para retirar
10. Entregado
11. Sin reparación
12. Cancelado

**Transiciones.** Las válidas están en `OrdenReparacion::TRANSICIONES`, y la ficha solo ofrece las que se pueden hacer en ese momento. Además:
- **No se repara sin autorización.** Para pasar a esperando repuesto, pendiente de reparación o en reparación hace falta una cotización aprobada o una autorización previa, y ninguna cotización puede estar esperando respuesta.
- **Listo para retirar** exige una ronda de control de calidad con al menos una prueba OK y ninguna con falla. Solo cuentan las pruebas de la **última** vuelta a «En control de calidad»: si el equipo vuelve a reparación, hay que probar de nuevo.
- **Entregado** solo se alcanza registrando la entrega, desde listo para retirar, sin reparación o cancelado.

**Excepción administrativa.**
- Permite un salto fuera del mapa, con una justificación obligatoria de al menos 10 caracteres.
- Queda marcada en el historial.
- No sirve para pasar a «Entregado».

**Historial.** Cada cambio guarda el estado anterior, el nuevo, el usuario, la fecha y la observación. El modelo impide modificarlo.

### Panel (`/panel/ordenes`)

- **Indicadores.** Uno por estado, y cada uno filtra el listado. Hay además uno de atrasadas.
- **Búsqueda.** Por número, cliente, teléfono, IMEI o serie.
- **Filtros.** Vista (en el taller, atrasadas o todas), estado, técnico y rango de fechas. El listado se ordena por más recientes, más antiguas o fecha estimada.
- **Atrasadas.** Una orden está atrasada cuando sigue abierta y pasó su fecha estimada. Se marca con **texto e ícono**, «Atrasada (estimada …)», y no solo con color.

### Ficha de la orden

Muestra recepción, estado e historial, diagnóstico, cotizaciones, repuestos, reparación, control de calidad, fotos, pagos y entrega, más los comprobantes.

**Cotizaciones por versiones.**
- Solo se edita un **borrador**. Laravel calcula los importes con BCMath.
- El borrador pasa a enviada o pendiente, y la respuesta del cliente se registra con fecha, medio e importe autorizado.
- Al **aprobarse**, se registra **un** cargo en la cuenta corriente del cliente, con origen = la orden. Una cotización sin aprobar nunca genera deuda.
- Una cotización aprobada no se modifica. Para cambiarla se crea una **nueva versión**: cuando esa versión se aprueba, la anterior queda «reemplazada» y su cargo se revierte.
- No puede haber dos cotizaciones esperando respuesta a la vez.

**Repuestos.**
- Se registran durante el diagnóstico o la reparación.
- Un repuesto del inventario (`articulos_inventario`) **descuenta el stock una sola vez** y deja un movimiento `uso_reparacion`.
- Un repuesto no usado se puede devolver **una sola vez**, con el movimiento inverso `devolucion_reparacion`.
- También se aceptan repuestos libres, que no están en el inventario y no mueven stock.
- El repuesto **no suma automáticamente** a lo que paga el cliente: el importe a cobrar sale de la cotización aprobada.

**Fotos.**
- Hasta 10 imágenes por envío, de hasta 8 MB cada una.
- Se guardan en el disco privado (`storage/app/private/ordenes/{id}`) y solo se ven con sesión iniciada.

**Pagos y devoluciones de dinero.** Van a la cuenta corriente del cliente con origen = la orden.
- Antes de que haya un cargo, el pago se registra como «Seña».
- La devolución de dinero no puede superar lo pagado por esa orden, y se controla con la orden bloqueada.
- También se aplica la regla de la etapa 11: una devolución no puede superar el dinero a favor del cliente.

**Entrega.**
- Se registra quién retira y su documento, el estado final, los trabajos realizados y la conformidad.
- Se guarda la garantía en días y su alcance, tal como se carguen. **No hay texto legal predefinido.**
- Se puede cobrar el pago final en el mismo paso.
- Quedan guardados el importe final, lo pagado y el saldo pendiente del momento. Si queda saldo, sigue como deuda en la cuenta corriente.

**Comprobantes** (`/panel/ordenes/{id}/comprobante/recepcion` y `…/entrega`).
- Son páginas imprimibles sin el layout del panel.
- El PDF se obtiene con «Imprimir» → «Guardar como PDF» del navegador. No se agregó ninguna librería de PDF.
- El texto de condiciones aparece solo en el comprobante de recepción.

## 4. Ventas

### Punto de venta (`/panel/ventas/nueva`)

**Productos.** Se buscan módulos (`articulos_inventario`) y equipos (`equipos_venta`). Cada resultado muestra precio, stock y avisos.
- Un equipo con stock **sin cargar** (NULL) **no se puede vender**. Hoy los 39 equipos están así: hay que cargar su stock antes.
- Solo un equipo con precio «A definir» permite escribir el precio a mano. En el resto, el precio lo define Laravel y queda guardado en la línea de la venta.

**Cliente.** Es opcional.
- Una venta **sin cliente** tiene que cobrarse completa.
- Con cliente, lo que falte pagar queda como deuda en su cuenta corriente.

**Descuento.** Exige un motivo y quién lo autorizó, y no puede superar el subtotal.

**Pagos.** Se pueden combinar varios medios: efectivo, transferencia, tarjeta u otro.

**Confirmación.** Antes de guardar se muestra un resumen con los productos, el descuento, el total, los pagos y el saldo.

### Lo que pasa al confirmar (`RegistroVentas::confirmar`)

Todo ocurre en **una transacción**:
1. Cada producto se bloquea con `lockForUpdate`, en orden fijo para no trabarse con otra venta simultánea.
2. Se controla el stock y se descuenta de la tabla que corresponde.
3. Se registra **un movimiento de stock por línea** (`venta`).
4. Con cliente, se registran el cargo y los pagos en su cuenta corriente, con origen = la venta.

Si algo falla, no queda nada guardado.

Probado en PostgreSQL con 30 ventas simultáneas sobre un stock de 10:
- se vendieron exactamente 10 y se rechazaron 20;
- el stock terminó en 0, con 10 movimientos y 10 números de venta distintos.

### Después de vender

**Pago posterior.** Para ventas con cliente que quedaron pendientes.

**Anulación.**
- Lleva un motivo.
- Revierte los movimientos de la cuenta corriente.
- Los productos pueden volver al stock (`anulacion_venta`) o quedar **separados para revisión**, sin movimiento de stock.

**Devolución parcial.**
- Por producto y cantidad, sin superar lo vendido ni devolver dos veces lo mismo.
- Cada producto vuelve al stock (`devolucion_venta`) o queda separado.
- Con cliente, el valor devuelto queda como ajuste a su favor. Si hubo descuento, ese valor se prorratea.

**Listado** (`/panel/ventas`).
- Indicadores: vendido hoy, devoluciones de hoy, operaciones de hoy, ventas con pago pendiente y anuladas en los últimos 30 días.
- Los más vendidos de los últimos 30 días.
- Búsqueda por número, cliente o producto, y filtros por estado, vendedor y fechas.

## 5. Movimientos de inventario (`inventario_movimientos`)

Es la tabla central de entradas y salidas de stock (`App\Support\Inventario\Stock::mover`). Cada movimiento guarda:
- el producto: módulo o equipo;
- la cantidad, con signo;
- el stock anterior y el posterior;
- el tipo: `venta`, `anulacion_venta`, `devolucion_venta`, `uso_reparacion`, `devolucion_reparacion` o `ajuste_manual`;
- el origen: la venta, la devolución o el repuesto;
- el usuario y la fecha.

La base de datos garantiza:
- `cantidad ≠ 0`;
- `stock_posterior ≥ 0`;
- con un trigger de PostgreSQL, que los movimientos **no se modifican ni se borran**.

**Ajustes manuales.** Un cambio de stock hecho desde los formularios que ya existían (editar módulo o equipo) se registra solo como `ajuste_manual`. Lo hace el observer `RegistroStockManual`, que no cambia esos formularios.

## 6. Datos de demostración

**Seed `ClientesYOrdenesDemoSeeder`.** Crea **solo clientes y órdenes**: 10 clientes ficticios y 20 órdenes repartidas en los 12 estados, 3 de ellas atrasadas.
- No mueve stock, no crea ventas y no registra dinero.
- Las órdenes que necesitan autorización usan una autorización previa, y las cotizaciones quedan pendientes.
- Usa modelos reales del catálogo. Si un modelo no está, saltea esa orden y avisa.
- Es idempotente: cada registro queda anotado en `datos_demo` y una segunda ejecución no agrega nada.
- Se niega a correr en producción.

```
php artisan db:seed --class=ClientesYOrdenesDemoSeeder
```

> **Etapa 13:** esta seed ahora se niega a escribir en la base real. Solo corre dentro de la base de demostración (`mobilpro_demo`), y la demo completa se carga con `demo:preparar` y `demo:cargar`. Ver [etapa-13-interfaz-demo-simulador.md](etapa-13-interfaz-demo-simulador.md).

> **Ojo:** la seed **consume números de orden.** Si se carga en la base real, las 20 órdenes de demostración se quedan con OR-2026-000001 a 000020 y esos números no vuelven, aunque se retire la demo. Por eso **no se cargó** en la base real.

**Retirar la demo.**

```
php artisan demo:retirar --dry-run     # muestra qué se borraría
php artisan demo:retirar --confirmar   # borra
```

- Borra **solo** lo que figura en `datos_demo`.
- No borra órdenes que ya tengan movimientos de cuenta corriente o de stock.
- Tampoco borra clientes con movimientos, ventas u órdenes que no sean de la demo.
- Está bloqueado en producción.

## 7. Comportamientos a tener en cuenta

- **Importes.** Se escriben sin separador de miles: `15000`, `15000,50` o `15000.50`. Un valor como `15.000` se rechaza, igual que en la etapa 11.
- **Historial de estados.** La inmutabilidad se controla en el modelo, no con un trigger, porque al borrar una orden de demostración el borrado en cascada tiene que poder llevarse su historial.
- **Ids de las rutas.** En las rutas de órdenes y ventas son numéricos: `/panel/ventas/abc` da 404. Las rutas de clientes de la etapa 11 todavía dan un error 500 con un id que no es un número. No se cambiaron.

## 8. Tests

- `tests/Feature/OrdenesReparacionTest.php`: 23 tests.
- `tests/Feature/VentasTest.php`: 13 tests.
- `tests/Feature/DatosDemoTest.php`: 5 tests.

Corren en SQLite como el resto de la suite. También se corrieron en una base PostgreSQL descartable, junto con `ClientesTest`: 66 de 66.
