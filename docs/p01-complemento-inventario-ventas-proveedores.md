# Complemento P01 — inventario, ventas y proveedores

Fecha: 2026-12-08. Rama `fix/vite-lan-access`, sin commit. Forma parte de P01: no abre una intervención aparte.

## 1. Categorías del inventario

**Qué se agregó.** Cinco categorías dentro de la tabla de siempre, `articulos_inventario`, en la columna nueva `categoria`:

- Módulos (`modulo`)
- Hojas de glass (`glass`)
- Baterías (`bateria`)
- Subplacas (`subplaca`)
- Tapas (`tapa`)

No se crearon tablas ni catálogos aparte. Las cinco categorías comparten marca, modelos compatibles, proveedores, stock, precio, costo y movimientos.

**Datos existentes.** Los 489 artículos que ya estaban quedaron como «Módulos». Sus datos originales siguen idénticos: se compararon fila por fila contra el respaldo.

**Dónde se ve:**

- **Listado de inventario.** Una fila de botones (Todas / Módulos / Hojas de glass / Baterías / Subplacas / Tapas) filtra con un toque. El título cambia, por ejemplo «Baterías en inventario». Fuera de los módulos, cada fila lleva una etiqueta corta: Glass, Batería, Subplaca o Tapa.
- **Formulario del artículo.** Tiene un selector «Categoría». «Nuevo artículo» abre con la categoría que estaba filtrada. Si se edita sin tocar la categoría, no cambia. El aviso de guardado informa el cambio, por ejemplo «categoría Baterías → Tapas».
- **Buscador de productos** (ventas y repuestos de órdenes). Filtra por categoría y la muestra en la etiqueta de cada resultado.
- **Nombre en ventas y órdenes.** Glass, baterías, subplacas y tapas llevan la categoría delante, por ejemplo «Batería SAMSUNG Galaxy A13». Así no se confunden con el módulo del mismo modelo. Los módulos conservan su nombre de siempre.

**Pendiente de decisión.** El menú lateral y la pestaña del inventario siguen diciendo «Módulos» y ahora agrupan todas las categorías. No los renombré porque no estaba pedido. Si se quiere, el cambio es de dos etiquetas; propongo «Repuestos».

## 2. «Otro» en ventas

**Selector nuevo.** En Nueva venta hay un selector «Categoría». Antes no existía: solo había un buscador único. Las opciones son:

- Todas
- cada categoría del inventario
- Equipos a la venta
- **Otro (escribir descripción)**

**Cómo funciona «Otro».** Aparecen tres campos: Descripción, Cantidad y Precio, y el botón «Agregar». La línea:

- se guarda en `venta_detalles` con `producto_tipo = 'otro'`, sin producto (`producto_id` vacío), sin costo y sin movimiento de stock;
- no exige un producto del inventario;
- no se agrupa con otras líneas: cada una es lo que se escribió.

**Dónde se muestra:**

- **Historial de ventas:** la descripción aparece en el resumen de cada venta. «Más vendidos» no la cuenta, porque no es un producto.
- **Detalle de la venta:** figura como «Otro (fuera del inventario)».
- **Comprobante:** no existía un comprobante de venta. Agregué uno, `/panel/ventas/{id}/comprobante`, con el mismo formato que el de las órdenes: para imprimir o guardar como PDF, con el botón «Comprobante» en el detalle. No es una factura fiscal y no agrega textos legales.

**Anular o devolver.** Una venta con líneas «Otro» se anula o devuelve sin tocar el stock.

**Etiqueta corregida.** En el detalle, las líneas del inventario decían siempre «Módulo». Ahora dicen «Del inventario», porque pueden ser baterías, tapas, etc.

## 3. Proveedor en los repuestos de las órdenes

**Dónde se elige.** El campo «Proveedor (opcional)» aparece en:

- **ORDEN LISTA:** en cada repuesto del inventario y en cada repuesto que no está en el inventario.
- **Modo avanzado:** en «Usar repuesto».

**Cómo se elige:**

- Al escribir, aparecen los proveedores activos del registro general que contienen ese texto.
- Si no está, «+ Agregar «NOMBRE» a proveedores» lo da de alta ahí mismo, en el mismo registro de `/panel/proveedores`.
- El nombre se normaliza con la misma regla que ya usaba Proveedores: espacios de más fuera y mayúsculas.
- Si ya existía con otra escritura («byte» = «BYTE»), se usa el existente y no se duplica.
- Uno desactivado se reutiliza sin reactivarlo: eso se sigue decidiendo en Proveedores.

**Es opcional.** Dejarlo vacío nunca impide registrar el repuesto. Un proveedor inexistente se rechaza con un mensaje claro.

**Qué se guarda.** La relación repuesto → orden → proveedor queda en `orden_repuestos.proveedor_id`. La ficha de la orden muestra «Proveedor: …» en cada repuesto.

**Permisos.** Buscar y dar de alta proveedores desde la orden requiere «ordenes.trabajar», el mismo permiso que registrar repuestos.

## 4. Cambios realizados

**Base de datos.** Migración `2026_12_19_100000_p01_complemento_categorias_otro_proveedor.php`, solo estructura, reversible:

- `articulos_inventario.categoria`: string(20), por defecto `modulo`, con índice.
- `venta_detalles.producto_id`: pasa a admitir NULL.
- `orden_repuestos.proveedor_id`: clave foránea a `proveedores`, `nullOnDelete`.
- Su `down()` se niega a revertir si ya hay líneas «Otro», para no perder ventas.

**Protección sin migrar.** `App\Support\Esquema\P01Complemento::migrada()` hace que una base sin la migración funcione como antes: sin selector, sin «Otro» y sin proveedor.

**Backend:**

- `ArticuloInventario`: CATEGORIAS y CATEGORIA_SINGULAR.
- `ArticuloInventarioRequest`, `ArticuloInventarioController`, `InventarioController`, `ResumenCambios`.
- `ProductoBusquedaController`, `Stock::nombre`.
- `VentaController`: validación de «Otro», `comprobante()` y exclusión de «Otro» en «más vendidos».
- `RegistroVentas` (LINEA_OTRO), `VentaDetalle::producto()`.
- `OrdenRepuesto::proveedor()`, `TallerOrden` (`conProveedor`), `TrabajoTecnico`, `TrabajoTecnicoController`, `OrdenAccionController`, `OrdenController`.
- Nuevo `ProveedorRapidoController`.
- Rutas: `panel.ventas.comprobante`, `panel.proveedores.opciones`, `panel.proveedores.rapido`.

**Frontend:**

- `Inventario/Index.tsx`, `Inventario/Form.tsx`, `BuscadorProducto.tsx`.
- `Ventas/Create.tsx`, `Ventas/Show.tsx`, `Ventas/Index.tsx`, `Ventas/Comprobante.tsx` (nuevo).
- `ordenes/SelectorProveedor.tsx` (nuevo), `FlujoSimple.tsx`, `Taller.tsx`.
- Tipos en `types/operaciones.ts` y `types/inventario.ts`.

## 5. Pruebas

**Pruebas automáticas.** `tests/Feature/P01ComplementoTest.php`, 9 pruebas, todas pasan. Cubren:

- categorías: alta, edición y rechazo de valores desconocidos; filtro del listado y del buscador;
- «Otro»: venta mixta, sin producto ni stock, visible en historial, detalle y comprobante; validaciones; anulación sin stock;
- proveedor en repuestos del inventario, externos y modo avanzado, opcional, rechazo de uno inexistente;
- alta rápida sin duplicados y control de permiso.

**Suite completa:** 795 de 799 pasan. Las 4 que fallan son las heredadas de siempre: Budgets ×2 y ReseteoDatosTest ×2, por `RESETEO_PERMITIR_BASE_REAL=true` en `.env`. No las cambié.

**Otros controles:** TypeScript sin errores; Pint; build de producción.

**Validación en un entorno descartable** (SQLite en el scratchpad, nunca una copia de la base real):

- **Sin la migración:** todas las páginas responden 200 y «Otro» se rechaza limpio.
- **Después de migrar,** en el navegador:
  - filtro por categoría y etiquetas en el listado;
  - venta con una batería y una línea «Otro»;
  - detalle y comprobante;
  - orden con un repuesto del inventario asignado a BYTE y uno externo con un proveedor nuevo creado desde la orden (EL REPARADOR);
  - en la ficha de la orden se ven los dos proveedores.

**Producción:**

- **Respaldo:** `MobilPro-respaldos/mobilpro-20261208-1903-antes-p01-complemento.dump`, SHA256 `c51ea3a652f27ec11a80873107d942307813d9e085540361853d5bc597eb0ce0`, verificado, 98 tablas.
- **Migración:** solo esta, con `--path`, en 154 ms. Las dos del simulador siguen pendientes, como corresponde.
- **Control posterior:**
  - las 489 filas del inventario son idénticas al respaldo en todas sus columnas originales;
  - las 489 quedaron como «modulo»;
  - las páginas de inventario, ventas, proveedores y órdenes responden 200 con las opciones nuevas;
  - durante el control no hubo escrituras (6743 → 6743).

No se importó ningún dato.

## 6. Análisis del Excel «INVENTARIO DE MÓDULOS - GESTIÓN IA»

**Archivos revisados.** Dos archivos en Descargas, los dos de solo lectura:

- la versión «(1)», con USDT 1745,9, que es la más nueva;
- la anterior, con USDT 1745,8.

**Hojas:**

- **Productos:** Modulos (500), Glass (82), Baterías (87), Subplacas (177, titulada «LISTA DE PLACAS DE CARGA») y Tapas (103).
- **Otras:** COMPARACION MERCADO LIBRE, PEDIDOS EN CAMINO, PEDIDOS de cada categoría, REGISTRO DE VENTAS, IMPUESTOS y COMPARACION PROVEEDORES.

**Hallazgos:**

- **Origen del inventario actual.** Los 489 artículos del sistema son exactamente la hoja Modulos: el mismo texto de marca y modelo, y la columna CÓDIGO / COMPATIBLES copiada en la descripción. Ninguno falta en el Excel.
- **Módulos nuevos.** En el Excel hay 11 módulos que no están en el sistema; casi todos sin stock y sin precio.
- **Stock y precios distintos.** Hay 126 stocks y 20 precios distintos entre las dos versiones del Excel y el sistema, iguales en las dos versiones. El sistema no registra movimientos de stock de artículos, así que el inventario real vino de una versión anterior del Excel y no de ventas posteriores. Hay que decidir cuál es el vigente.
- **Caso llamativo.** HONOR 400 SMART está a $356.000 en el sistema y a $28.000 en el Excel: probable error de tipeo en uno de los dos.
- **Glass, Baterías, Subplacas y Tapas** no tienen ningún artículo en el sistema. No hay duplicados dentro de cada hoja.
- **Las columnas «REFERENCIA …» no son códigos.** «REFERENCIA BYTE / JM / UNV», «REF. EL REPARADOR» y «REF. MERCADO LIBRE» son **precios de referencia en pesos** de cada proveedor o mercado. El código del proveedor está dentro de «CÓDIGO / COMPATIBLES» (p. ej. «Byte G-A02S»), junto con los compatibles («Compatibles: A05, M05») y, en baterías, el código de batería («Cód. batería: SLC50…»).
- **Proveedores.** El sistema tiene solo ITECNICO y CROWN, que también aparecen en el nombre de 69 módulos. El Excel nombra además Byte, JM, UNV, El Reparador y Mercado Libre, y en COMPARACION PROVEEDORES Smartvip, Tecnishop, Grupo 3B, UNV Tienda Nube y MundoSim.
- **Costo en USDT.** «COSTE $USDT» aparece en 209 módulos y 121 subplacas. Glass, Baterías y Tapas no tienen costo.

## 7. Propuesta de correspondencia (Excel → MobilPro)

| Excel | MobilPro | Nota |
|---|---|---|
| Hoja | `categoria` | Modulos→modulo, Glass→glass, Baterías→bateria, Subplacas→subplaca, Tapas→tapa |
| Encabezado de marca de la sección | `marca_id` (catálogo) | IPHONE → APPLE (así está en el catálogo); el resto, igual |
| MARCA / MODELO | `modelo` (texto original) + modelo principal del catálogo | El texto se conserva tal cual; el modelo principal se propone por coincidencia y se revisa |
| PRECIO | `precio_venta` | Sin precio → queda para revisar (no se inventa) |
| CANTIDAD | `stock` | STOCK (Disponible / Pocas unidades / Sin stock) es derivado: no se guarda |
| EN CAMINO | `en_camino` | |
| Cantidad Min | `stock_minimo` | Vacío → 0 |
| COSTE $USDT | `articulo_proveedor.coste_usdt` | Solo si se sabe de qué proveedor es: ITECNICO o CROWN cuando el nombre lo dice; si no, queda para revisar |
| CÓDIGO / COMPATIBLES | `descripcion` (tal cual) + compatibles propuestos en `articulo_dispositivo` | Mismo criterio que con los módulos migrados |
| Código Byte (dentro de CÓDIGO) | `articulo_proveedor.referencia` del proveedor BYTE | Requiere crear BYTE en Proveedores |
| REFERENCIA BYTE / JM / UNV / EL REPARADOR / MERCADO LIBRE | sin destino hoy | Son precios de mercado en pesos, no costos ni códigos. Propuesta: no importarlos ahora; cuando exista la comparación de precios (P2, tipo de cambio), guardarlos ahí |
| $ARS, MERCADO, GANANCIA | no se importan | Son cálculos de la planilla |

## 8. Productos que requieren revisión

La lista completa está en `docs/p01-complemento/revision-excel.csv`: 219 filas, con hoja, fila del Excel, marca, modelo y motivo.

| Motivo | Modulos | Glass | Baterías | Subplacas | Tapas |
|---|---|---|---|---|---|
| «PENDIENTE DE VERIFICACIÓN» | 117 | 7 | 4 | 24 | 8 |
| «REVISAR» | 24 | 3 | 11 | 4 | — |
| Sin precio | 12 | 2 | — | — | 1 |
| Sin cantidad | — | — | — | 1 | — |
| Módulo nuevo (no está en el sistema) | 11 | — | — | — | — |
| Precio distinto al del sistema | 20 | — | — | — | — |

Además hay 126 diferencias de stock en módulos, explicadas en la sección 6.

## 9. Dependencias con P03 / P04

En la documentación no hay definición de P03 ni de P04. No adelanté nada de esos módulos. Lo que queda preparado y lo que depende de módulos futuros:

- **Compras a proveedor.** No hay módulo de compras: OC-000001 está reservado y las compras son solo movimientos de cuenta del proveedor, sin stock ni «en camino». El `proveedor_id` del repuesto y el registro único de proveedores ya sirven para enlazarlo cuando exista.
- **Tipo de cambio y costo en USDT (P2).** `coste_usdt` sigue sin conversión a pesos. Los precios de referencia del Excel tendrían lugar ahí.
- **Facturación fiscal.** El comprobante de venta nuevo no es una factura.

## 10. Importación pendiente de autorización

No se importó nada al inventario real. La importación propuesta sería:

- **(a)** Las 449 filas de Glass, Baterías, Subplacas y Tapas, como artículos nuevos en su categoría.
- **(b)** Los 11 módulos nuevos.
- **(c)** Opcionalmente, actualizar el stock y el precio de los módulos según la versión del Excel que se indique como vigente.

En todos los casos:

- con respaldo previo;
- dejando para revisión manual lo que no tenga dato, sin inventar nada;
- sin sobrescribir el texto original.
