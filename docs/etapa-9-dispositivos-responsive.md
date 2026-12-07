# Etapa 9: Dispositivos responsive (vista compacta y extendida)

La pantalla **Dispositivos** (`/panel/dispositivos`) se adapta al celular con el mismo diseño compacto de **Módulos**. El catálogo técnico queda completo: no se borró ni se cambió ningún dato.

## 1. Vistas

La vista se elige en el menú del engranaje y **se recuerda por usuario** en `users.preferencias.vistas.dispositivos`.

| Vista | Qué muestra |
|---|---|
| **Compacta** (predeterminada) | El punto de stock, el modelo comercial con su marca y el precio, sin desplazamiento horizontal. La marca no se repite si el modelo ya la dice, por ejemplo «Redmi Note 8» o «iPhone 11». Tocar el modelo abre la edición del dispositivo. |
| **Extendida** | La tabla técnica: marca, modelo comercial con el año, códigos técnicos, artículos, estado activo o inactivo y Editar. |

**Configuración de tabla.** Está dentro del mismo menú y elige las columnas de la vista extendida. Se guarda en `users.preferencias.columnas.dispositivos`. «Modelo comercial» siempre se muestra.

**Menú del engranaje.** Además de la vista y la configuración de tabla, tiene **Nuevo dispositivo**, el formulario de alta que ya existía.

**Búsqueda y filtros:**
- La búsqueda siempre está visible.
- Marca, Todos/Activos/Inactivos, el calendario de años, «Ocultar modelos sin fecha» y el orden van en el panel **Filtros**.
- El panel empieza cerrado, y cerrarlo no borra lo elegido.
- El botón muestra cuántos filtros hay activos.
- La lógica de filtrado no cambió.

## 2. Stock y precio comerciales (todavía sin datos)

El punto y el precio de la vista compacta son del **inventario comercial de equipos para la venta**, que todavía no existe. Por eso:
- el punto es **neutro**: un círculo gris hueco que dice «Stock comercial sin cargar»;
- el precio dice **«A definir»**.

`DispositivoController::index` manda `stock`, `stock_minimo` y `precio` en `null` a propósito.

**No** se usan el stock, el precio ni las compatibilidades de los módulos. Un test lo comprueba: un módulo con stock 7 y precio $25.000 no aparece en el equipo.

Cuando existan datos, el color sigue las mismas reglas de Módulos:

| Color | Stock |
|---|---|
| Verde | Mayor que el mínimo |
| Amarillo | De 1 al mínimo |
| Rojo | 0 |

## 3. Propuesta: inventario comercial de equipos (implementada en la etapa 10, ver [etapa-10-equipos-venta.md](etapa-10-equipos-venta.md))

Hace falta una estructura **independiente** del catálogo técnico y de los módulos. Esta es una propuesta para aprobar antes de crear ninguna migración.

**Tabla `equipos_venta`**, una fila por variante que se vende:

| Columna | Tipo | Nota |
|---|---|---|
| id | bigint | |
| dispositivo_id | FK → dispositivos, `restrictOnDelete` | El modelo del catálogo. El catálogo no se modifica. |
| variante | string nullable | Por ejemplo «128 GB», «4/128». |
| color | string nullable | |
| condicion | string | `nuevo`, `usado` o `reacondicionado`. |
| precio_venta | decimal(12,2) nullable | NULL se muestra como «A definir». |
| stock | unsigned int, default 0 | Equipos físicos. |
| stock_minimo | unsigned int, default 0 | |
| en_camino | unsigned int, default 0 | No cambia el color del punto. |
| activo | boolean, default true | Si el equipo está a la venta. No tiene relación con `dispositivos.activo`. |
| observaciones | text nullable | |
| timestamps | | |

**Cómo se mostraría en la vista compacta**, por dispositivo:
- **Stock:** la suma del stock de sus variantes activas.
- **Mínimo:** la suma de sus mínimos.
- **Precio:** el menor precio definido, mostrado como «desde $…».
- **Sin variantes:** el estado neutro de ahora.

**Por qué una tabla nueva:**
- `dispositivos` es el catálogo técnico (miles de modelos) y su campo `activo` significa «lo usa algún módulo».
- `articulos_inventario` son repuestos.
- Mezclarlos rompería la regla de activos y las auditorías de integridad de los 489 artículos.

**Implementación futura:**
1. Una migración incremental y reversible, solo `create table`.
2. Un modelo `EquipoVenta`.
3. Un formulario de alta y edición.
4. El cálculo por dispositivo dentro de `DispositivoController::index`, reemplazando los `null`.

## Archivos

| Archivo | Cambio |
|---|---|
| `resources/js/pages/Dispositivos/Index.tsx` | Vista compacta y extendida, panel de filtros y engranaje. |
| `resources/js/components/dispositivos/MenuDispositivos.tsx` | Menú del engranaje. |
| `app/Support/Dispositivos/PreferenciasDispositivos.php` | Vista y columnas por usuario. |
| `app/Http/Controllers/Panel/Dispositivos/PreferenciasDispositivosController.php` y ruta `PUT /panel/preferencias/dispositivos` (`panel.preferencias.dispositivos`) | Guardar las preferencias. |
| `app/Http/Controllers/Panel/Dispositivos/DispositivoController.php` | `nombre`, `stock`, `stock_minimo` y `precio` en cada fila, y las `preferencias`. |
| `app/Support/Inventario/NombreArticulo.php` | `empiezaCon()` pasa a ser pública, sin cambio de comportamiento. |
| `tests/Feature/DispositivosVistaTest.php` | Tests. |
