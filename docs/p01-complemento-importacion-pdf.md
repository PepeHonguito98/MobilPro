# Importación real desde PDF — Complemento P01

Fecha: 2026-12-08. Base: `mobilpro` (real), PostgreSQL 127.0.0.1:5432. Sin commit ni push. No se ejecutaron migraciones.

## 1. Archivo PDF utilizado

- **«INVENTARIO DE MÓDULOS - GESTIÓN IA.pdf»**, de 34 páginas, con SHA-256 `fba329a2f315addbd22630c1c72621df3eb8637e85b859a4a98a2417e90ef120`.
- Contenido real del documento:

  | Hoja | Páginas |
  |---|---|
  | LISTA DE GLASS | 1–2 |
  | LISTA BATERIAS | 3–4 (5–17 sin filas) |
  | LISTA DE PLACAS DE CARGA | 18–20 |
  | LISTA DE TAPAS | 21–22 |
  | Notas al pie [1]–[224] | 23–34 |

- **El PDF no contiene la hoja Módulos.**
- Método de extracción:
  - Se leyó cada valor por su posición en la página, de modo que cada número queda en su columna: PRECIO, CANTIDAD, EN CAMINO, Cantidad Min y demás.
  - El texto de CÓDIGO / COMPATIBLES se tomó completo de la capa de texto del PDF. En la imagen se ve recortado, pero el texto existe entero.
  - Se comparó contra los caracteres originales: **0 diferencias en las 449 filas**.
- No se usó ningún Excel como fuente.

## 2. Productos identificados

**449 filas de producto:**

| Categoría | Filas en el PDF |
|---|---|
| Hojas de glass | 82 |
| Baterías | 87 |
| Subplacas (placas de carga) | 177 |
| Tapas | 103 |

Coincide con las 449 filas del informe anterior. Los 11 módulos de ese informe **no están en este PDF** (ver punto 6).

## 3. Productos importados por categoría

| Categoría | Importados | A revisión |
|---|---|---|
| Hojas de glass | **78** | 4 |
| Baterías | **81** | 6 |
| Subplacas | **174** | 3 |
| Tapas | **102** | 1 |
| **Total** | **435** | **14** |

Cómo se cargó cada dato:

- **Nombre:**
  - **marca** = la sección del PDF (SAMSUNG, MOTOROLA, IPHONE…);
  - **modelo** = el texto exacto de MARCA / MODELO;
  - **marca_id** = el del catálogo existente (IPHONE → APPLE, igual que en los 489).
- **Precio** = PRECIO.
- **Stock y mínimos:**
  - **stock** = CANTIDAD;
  - **en_camino** = EN CAMINO (vacío en todo el PDF → 0);
  - **stock_minimo** = Cantidad Min (solo el glass SAMSUNG A03 tiene 10; el resto, 0).
- **descripcion** = el texto completo de CÓDIGO / COMPATIBLES, tal como figura. Es la misma convención de los 489, incluidas las notas «PENDIENTE DE VERIFICACIÓN…» y «REVISAR: JM sin confirmar».
- **calidad** = ORIGINAL solo cuando el nombre dice ORIGINAL (6 subplacas). Es la misma regla de los 489.
- **color** = el color con que termina el nombre de la tapa, normalizado por la regla del sistema (negro se guarda vacío): 78 tapas.
- **No se cargaron:**
  - **proveedor ni costo.** El PDF no indica proveedor; la columna COSTE $USDT de 121 subplacas no se cargó.
  - **vínculos de compatibilidad con equipos.** Habría que deducirlos.

Detalle con el ID asignado a cada producto: `docs/p01-complemento/importacion-pdf-productos.csv`.

## 4. Módulos nuevos incorporados

**0.** El PDF entregado no tiene la hoja Módulos, así que ninguno de los 11 módulos está respaldado por el documento. Quedan en el archivo de revisión.

## 5. Productos excluidos por duplicidad

**0.** Para detectar duplicados se comparó categoría + marca + modelo, sin distinguir mayúsculas.

- Ninguno de los 435 existía en la base: los 489 artículos previos son todos módulos.
- No hay nombres repetidos dentro de una misma lista del PDF.
- Un mismo nombre en distintas categorías (por ejemplo, glass A03 y módulo A03) son productos distintos.

## 6. Productos pendientes de revisión

**25 productos** en `docs/p01-complemento/revision-importacion-pdf.csv`. Columnas: Producto, Categoría, Página del PDF, Motivo, Dato faltante o inconsistente.

| Motivo | Productos |
|---|---|
| Precio faltante | Glass HUAWEI Y9A (p. 2), glass LG K9 (p. 2), tapa HUAWEI MATE 10 PRO (p. 22) |
| Precio con formato distinto (`$14,000` con coma) | Baterías S20 PLUS (BG985), S22 ULTRA (BS908), G42 (ND50) (p. 3), IPHONE 14 PRO MAX (p. 4) |
| Cantidad faltante (STOCK = «Pendiente») | Subplaca REDMI A3 (p. 20) |
| «REVISAR: 4G/5G sin especificar» (modelo ambiguo) | Glass REDMI NOTE 9 y REDMI NOTE 10 (p. 1); batería A23/A73 (M526) (p. 3); subplacas REDMI NOTE 10 y REDMI NOTE 11 PRO (p. 20) |
| «REVISAR: el inventario indica LG50 y Byte lo lista como JK50» | Batería MOTOROLA ONE FUSION LG50 (p. 3) |
| No figuran en el PDF (no hay hoja Módulos) | Módulos SAMSUNG A23 4G C/M, SAMSUNG S22 PLUS C/M, MOTOROLA G13 C/M, G85 ORIGINAL, G85 ORIGINAL C/M, REDMI NOTE 12 4G OLED, REDMI NOTE 12 PRO PLUS 5G, REDMI NOTE 13 5G ORIGINAL, TECNO SPARK GO 2, ZTE BLADE A74 4G, INFINIX SMART 9 |

Precisiones:

- Las filas marcadas «REVISAR: JM sin confirmar» o «PENDIENTE DE VERIFICACIÓN: sin coincidencia en Byte, JM ni El Reparador» sí se importaron. Esas marcas se refieren a los precios de referencia de proveedores, no al producto. La nota queda en la descripción, igual que en los 489.
- 63 productos importados tienen en CANTIDAD una nota al pie «Lista anterior: NO DISPONIBLE (sin cantidad cargada)». Se importó la cantidad actual que muestra el PDF, y la nota figura en la columna Observación del CSV de importados.

## 7. Comparación de los 489 módulos originales

- **Idénticos.**
- Se extrajo del respaldo la tabla `articulos_inventario` a un archivo de texto (`pg_restore`, sin crear ninguna base) y se comparó contra la base actual. Son las 17 columnas (id, marca, modelo, codigo, descripcion, precio_venta, stock, stock_minimo, en_camino, activo, fechas, con_marco, color, calidad, marca_id, categoria) de las 489 filas.
- Resultado: **iguales byte a byte** (solo se normalizó el fin de línea de Windows de la salida de psql).
- Además, dentro de la transacción se verificó que una huella md5 de los 489 fuera la misma antes y después: `f09774bdd938e7b45d3c81b2b3ea0ed5`.
- Stock total de módulos: 2677, sin cambios.

## 8. Ubicación del respaldo

| Dato | Valor |
|---|---|
| Archivo | `C:\Users\Usuario\Desktop\MobilPro-respaldos\mobilpro-20261208-1924-antes-importacion-pdf-complemento.dump` |
| Formato | `pg_dump -Fc`, base completa, 98 tablas |
| SHA-256 | en el `.sha256` contiguo, verificado (`OK`) |
| Restauración de `articulos_inventario` a archivo | 489 filas |

## 9. Pruebas realizadas

**Antes de escribir:**

- Se verificó la base (`mobilpro`, puerto 5432).
- Se tomó el respaldo y se verificó.
- Se confirmó que existen la columna `categoria` y las categorías glass / bateria / subplaca / tapa.
- La tabla no tiene triggers.

**Prueba completa en transacción revertida:** 435 inserciones, huella de los 489 igual, otras tablas sin cambios, 0 duplicados.

**Importación real:**

- Una sola transacción con bloqueo de la tabla. Se revierte entera si cambian los 489, otras tablas, el total o si aparecen duplicados.
- Insertó 435 filas solo en `articulos_inventario`. Las tablas `inventario_movimientos`, `articulo_dispositivo` y `articulo_proveedor` no cambiaron.
- Contadores de PostgreSQL por tabla antes y después: el único cambio es `articulos_inventario`, con +435 inserciones, 0 actualizaciones y 0 borrados.

**Idempotencia:** al ejecutar la importación otra vez, insertó 0 y omitió las 435 existentes. Total: 924.

**Sin duplicados:** 0 grupos repetidos (categoría + marca + modelo) en toda la tabla.

**Pantallas, como el usuario programador** (lectura sin escrituras en la base: 0 escrituras durante la verificación):

| Pantalla | Resultado |
|---|---|
| Inventario (sin filtro) | 924 |
| Filtro Módulos | 489 |
| Filtro Glass | 78 |
| Filtro Baterías | 81 |
| Filtro Subplacas | 174 |
| Filtro Tapas | 102 |
| «iphone 15» en Tapas | 18 |
| Búsqueda «bn5g» (código de batería) | 1 |
| Subplacas sin stock | 65 |
| Marca APPLE en Baterías | 19 |

- Responden 200: alta y edición de artículo, ventas, nueva venta, proveedores, inicio del panel y detalle de órdenes.
- El buscador de productos de ventas y órdenes filtra por categoría y muestra la etiqueta correcta, por ejemplo «Tapa IPHONE 14 PLUS AZUL» y «Subplaca SAMSUNG A02».

**Suite completa:** 795 de 799. Las 4 fallas son las heredadas y conocidas: Budgets ×2 y ReseteoDatos ×2, sin relación con esto.

## 10. Errores y dependencias pendientes

- **Errores:** ninguno durante la operación.
- **IDs:** los nuevos productos quedaron con IDs **925–1359**. La prueba revertida consumió los valores 490–924 de la secuencia; no afecta datos ni funcionamiento.
- **Revisión pendiente:** los 25 productos del archivo de revisión, para cargarlos a mano o con una nueva autorización una vez completados.
- **Compatibilidades con equipos:** los nuevos productos no están vinculados al catálogo de equipos. Se encuentran por texto (nombre y descripción), pero no por el filtro de compatibilidad por equipo, y aparecen en «sin compatibilidad».
- **Proveedor y costo:** el PDF no indica proveedor, así que no se cargaron costos. La columna COSTE $USDT de 121 subplacas quedó sin usar.
- **Reproducción:**
  - En `docs/p01-complemento/importacion-pdf/` quedan el extractor, el clasificador, el script de importación y los datos importados.
  - Volver a ejecutar el script no duplica nada.
- **Pendiente previo, sin cambios:** las migraciones del simulador (2026_12_12_100000, 2026_12_13_100000) siguen sin aplicar en la base real, como corresponde.
