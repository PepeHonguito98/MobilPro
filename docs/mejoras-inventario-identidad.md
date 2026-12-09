# Mejoras de inventario, clasificaciones e identidad comercial

Fecha: 2026-12-08. Rama `fix/vite-lan-access`. Sin commit ni push. Sin migraciones.
Base real: no se escribió nada salvo una corrección de una preferencia (ver «Incidente» al final).

## 1. Archivos investigados

- Inventario: `InventarioController`, `ArticuloInventarioController`, `ArticuloInventarioRequest`,
  `ArticuloInventario` (categorías), `NombreArticulo`, `PaginacionInventario`,
  `pages/Inventario/Index.tsx` y `Form.tsx`, `components/inventario/MenuInventario.tsx` y `Unificado.tsx`.
- Equipos: `EquipoVentaController`, `pages/Equipos/Index.tsx`, `components/dispositivos/MenuDispositivos.tsx`.
- Clientes, Proveedores y Órdenes: sus controladores y `pages/*/Index.tsx`.
- Modo Simple/Avanzado: `layouts/admin/Header.tsx`, `Preferencias.tsx` y las páginas que leen
  `users.preferencias.modo` (PactoOrden, Tiempos, Caja, Contabilidad, Costos, Informes,
  Ordenes/Show, Rendimiento).
- Identidad: `Apariencia`, `Negocio`, `IdentidadController`, `IdentidadVisual.tsx`, comprobantes.

## 2. Cambios

| Área | Qué cambió |
| --- | --- |
| Paginación | Componente común `components/ui/Paginacion.tsx`, arriba (contador y ‹ ›) y abajo (cantidad por página, números de página, Anterior/Siguiente). Se usa en Inventario, Equipos, Clientes, Proveedores y Órdenes. |
| Clasificaciones | Barra Repuestos · Equipos · Insumos · Accesorios · Otros con ícono y cantidad. Nuevas categorías `insumo`, `accesorio` y `otro`. |
| Equipos por marca | Barra de marcas con cantidades («Todas» y cada marca). La marca elegida se resalta y aparece en el título y en el buscador. |
| Simple/Avanzado | Se quitó el botón del encabezado. La preferencia sigue en Ajustes → Preferencias. |
| La clínica del Celular | Plantilla de marca con logo, colores y nombre comercial. Nombre comercial por configuración; los comprobantes lo usan. |
| Vistas | Componente común `components/ui/VistaRegistros.tsx` con los 8 modos, aplicado a los 5 listados. |

Detalle de las clasificaciones:

- Las categorías nuevas son valores de la columna existente `categoria`, sin cambio de esquema.
- Insumos, Accesorios y Otros se cargan con un nombre propio (se guarda en `modelo`). La marca y el modelo compatible son opcionales.

Detalle de la paginación en Proveedores: antes no tenía paginación; ahora pagina y tiene buscador por nombre.

Detalle de la marca La clínica del Celular:

- La plantilla está en `Apariencia::PLANTILLAS`.
- El logo está en `public/marca/la-clinica/` (PNG claro y oscuro, horizontal e isotipo).
- Colores: principal y secundario `#0b2043`, acento `#e65e11`. Salen de la imagen de referencia.
- El nombre comercial se define en cada configuración de marca. Los comprobantes de órdenes y ventas usan el nombre de la configuración activa; si no tiene, el del negocio.

Archivos nuevos:

- `app/Support/Inventario/ClasificacionInventario.php`
- `resources/js/components/ui/Paginacion.tsx`
- `resources/js/components/ui/VistaRegistros.tsx`
- `tests/Feature/InventarioClasificacionTest.php`
- `public/marca/la-clinica/*`
- `docs/p02/preparar_clinica.py`

## 3. Correspondencia de clasificaciones (anterior → nueva)

No se modificó ningún registro: la clasificación se deduce de la categoría que ya tenía cada artículo.

| Antes (categoría) | Cantidad en la base real | Ahora |
| --- | ---: | --- |
| Módulos (`modulo`) | 489 | Repuestos → Módulos |
| Hojas de glass (`glass`) | 78 | Repuestos → Hojas de glass |
| Baterías (`bateria`) | 81 | Repuestos → Baterías |
| Subplacas (`subplaca`) | 174 | Repuestos → Subplacas |
| Tapas (`tapa`) | 102 | Repuestos → Tapas |
| Equipos a la venta (tabla `equipos_venta`) | 39 | Equipos |
| — | 0 | Insumos (`insumo`), nueva |
| — | 0 | Accesorios (`accesorio`), nueva |
| — | 0 | Otros (`otro`), nueva |

Íconos:

| Clasificación o categoría | Ícono |
| --- | --- |
| Repuestos | Cpu |
| Equipos | Smartphone |
| Insumos | Droplets |
| Accesorios | Headphones |
| Otros | Boxes |
| Módulo | MonitorSmartphone |
| Glass | PanelTop |
| Batería | BatteryFull |
| Subplaca | CircuitBoard |
| Tapa | Layers |

Todos los íconos usan los colores del tema activo.

## 4. Cómo funciona la paginación

- Laravel pagina en el servidor (`paginate()->withQueryString()`), así que los filtros y la búsqueda viajan en la dirección de cada página.
- Cada página arma el pedido con sus filtros actuales (`aplicar`) usando `router.get` con `preserveState`: no se recarga la página entera.
- Cambiar solo de página pide únicamente la lista y los filtros (`only`). No se recalculan marcas, cantidades ni indicadores.
- Cambiar un filtro vuelve a la página 1.
- Desde la paginación de abajo, el cambio de página vuelve al principio del listado.
- En el celular se ve «actual / última»; desde tablet, los números de página.
- Cantidades por página: Inventario, Equipos, Clientes y Proveedores ofrecen 10, 25, 50 y 100. Órdenes mantiene 24 fijas.

## 5. Cómo funcionan las vistas

El botón «Ver», junto al título de cada listado, ofrece los ocho modos:

- Iconos muy grandes, grandes y medianos: una cuadrícula con la foto (en la demo) o el ícono de la categoría, y el nombre.
- Iconos pequeños: columnas compactas.
- Lista: una fila por registro con el dato destacado (precio o saldo).
- Detalles: la tabla de cada página, con sus columnas configurables, el orden y la edición.
- Mosaicos: tarjetas. En Órdenes son las tarjetas de siempre.
- Contenido: una fila amplia con descripción y datos.

Cada página convierte sus filas una sola vez al formato común `Registro`; no hay código duplicado por modo.

El modo se recuerda por listado en cada equipo (`localStorage`, clave `mobilpro.vista.<listado>`). Modos predeterminados:

| Listado | Modo predeterminado |
| --- | --- |
| Inventario | Lista (equivale a la vista compacta anterior) |
| Equipos | El de las preferencias del usuario (compacta → Lista, extendida → Detalles) |
| Clientes | Detalles |
| Proveedores | Detalles |
| Órdenes | Mosaicos |

La vista guardada antes («compacta» o «tabla») se traduce sola. Las columnas visibles siguen guardándose en las preferencias del usuario, igual que antes.

## 6. Configuración «La clínica del Celular»

- Para crearla: Ajustes → Apariencia → nueva configuración → «Empezar desde: Marcas → La clínica del Celular».
- La configuración nueva trae:
  - nombre comercial «La clínica del Celular»;
  - logo horizontal para el menú y los comprobantes, e isotipo para el menú compacto;
  - colores navy y naranja.
- Activarla cambia el logo, los colores y el nombre de los comprobantes.
- Mobil Xpress sigue guardada y se vuelve a activar con un toque.
- El nombre que figura se puede cambiar en la sección «Nombre comercial» de cada configuración. El nombre del negocio (Ajustes → Negocio) se usa cuando la configuración activa no tiene uno.
- Logo: se recortó de la imagen de referencia (`Gemini_Generated_Image_jg5v00jg5v00jg5v.jpeg`, sin modificar el original). No hay versión vectorial ni manual de marca de La clínica: si existe uno oficial, conviene reemplazar los PNG.

## 7. Pruebas

| Prueba | Resultado |
| --- | --- |
| Suite completa (Pest, en paralelo) | 820 pruebas, 816 aprobadas. Las 4 fallas son las heredadas de antes (Budgets ×2, ReseteoDatos ×2). |
| `InventarioClasificacionTest` | 7 pruebas nuevas: correspondencia sin cambios de datos, cantidades, filtro por clasificación, alta y edición con nombre propio, repuestos que siguen exigiendo marca y modelo, marcas de equipos con búsqueda y páginas dentro de la marca, filtros conservados en la paginación, proveedores paginados. |
| `P02IdentidadVisualTest` | 3 pruebas nuevas: archivos del logo; La clínica desde la plantilla, activación, nombre comercial en los comprobantes, logo de otra marca, vuelta a Mobil Xpress intacta; permisos (un vendedor recibe 403). |
| `P01ComplementoTest` | Adaptada a las categorías nuevas. |
| `tsc --noEmit`, Prettier, Pint | Sin errores. |
| Compilación (`npm run build`) | Correcta; `public/hot` se conservó. |

Verificación de solo lectura en la base real, como usuario 1, con
`scratchpad/verificar_inventario_real.php`:

- Todas las pantallas responden 200.
- Cantidades: Repuestos 924, Equipos 39, Insumos 0, Accesorios 0, Otros 0. Hay 9 marcas de equipos.
- La huella de artículos, stock, precios, compatibilidades (851), equipos, ventas, órdenes y proveedores es idéntica antes y después.

No se pudo revisar con capturas de pantalla, porque eso exige iniciar sesión en la aplicación. Conviene mirar los listados en el navegador, en modo claro y oscuro.

## 8. Cambios en la base de datos

- Estructurales: ninguno. Sin migraciones.
- Para usar La clínica en la base real hay que crear su configuración en `ajustes.apariencia`. Se puede crear desde la pantalla (plantilla) o pedir que la cree yo.

## 9. Pendientes

- Crear o activar la configuración «La clínica del Celular» en la base real. Hace falta tu decisión.
- Revisar en el navegador los ocho modos en claro y oscuro.
- El usuario 1 tiene el modo «Simple» guardado. Ahora se cambia solo desde Ajustes → Preferencias.
- Si existe un logo vectorial oficial de La clínica, reemplazar los PNG.

## Incidente durante la verificación

La primera verificación pidió el inventario con `por_pagina=25`. La aplicación recuerda la cantidad por página elegida, así que guardó 25 en las preferencias del usuario 1, que tenía 100.

- Se restauró a 100 enseguida, en una sola actualización de esa clave, solo si el valor era 25. El contenido quedó igual; solo cambió el orden de las claves del JSON.
- El campo `users.updated_at` del usuario 1 quedó con la hora de ese cambio.
- La verificación se repitió sin ese parámetro: ninguna tabla registró escrituras.

## Anexo: identidades predeterminadas (Mobil Xpress y La clínica del Celular)

- Las dos identidades son parte del sistema (`Apariencia::PLANTILLAS`, en el código).
  - Siempre están disponibles: después de reiniciar, en una base nueva y en cualquier navegador.
  - No se guardan en la base ni en el navegador.
  - No se pueden borrar.
- En Ajustes → Apariencia → «Configuraciones de marca» aparece arriba el bloque «Identidades predeterminadas».
  - Hay una tarjeta por identidad, con el logo sobre fondo claro y sobre su color, los colores y el nombre comercial.
  - El botón «Crear configuración» guarda una copia propia y editable, y la abre para editar. No se activa sola.
  - Si el nombre ya existe, se usa «… 2», «… 3».
  - Las dos identidades siguen disponibles también en «Nueva configuración → Empezar desde».
- Cada configuración guarda de qué identidad salió (`plantilla`, solo informativo). La tarjeta lista las configuraciones creadas desde ella; una copia de otra configuración no hereda ese origen.
- Las configuraciones son independientes: copian los valores, así que editar una no cambia las otras ni la plantilla.
- El título de la pestaña del navegador usa el nombre comercial de la identidad activa (`lib/titulo.ts`). Los comprobantes ya lo usaban.
- Base real: no fue necesario modificarla. La identidad activa sigue siendo «Configuración actual» (Mobil Xpress), con el nombre «Mobilxpress».
