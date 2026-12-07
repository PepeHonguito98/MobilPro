# Etapa 8 — Inventario relacional: marca, modelos y compatibilidades desde el catálogo

El inventario deja de usar la marca y el modelo escritos como texto. Todo sale de relaciones con el catálogo de dispositivos.

## 1. Estructura (migración `2026_12_03_150000_reestructurar_inventario_relacional`)

Es incremental y reversible: no borra columnas, no trunca y no hace DROP de datos.

| Cambio | Para qué |
|---|---|
| `articulos_inventario.marca_id` → `marcas` | Marca del artículo. |
| `articulos_inventario.marca` / `modelo` pasan a aceptar NULL | Quedan como **texto original** de los 489 artículos migrados (protegido por la huella de integridad). Los artículos nuevos no lo usan. |
| `articulo_dispositivo.principal` | Modelo principal del artículo (uno por artículo). |
| `articulo_dispositivo.origen` | De dónde salió la relación: `formulario`, `nombre`, `descripcion` o `equivalencia`. |
| `articulo_dispositivo.lote_id` → `compatibilidad_lotes` | Carga masiva que creó la relación (NULL = formulario). |
| Tabla `compatibilidad_lotes` | Trazabilidad de cada carga: respaldo, totales y detalle para revertir. |

**Nombre del artículo** (`NombreArticulo`), en este orden:
1. el modelo principal;
2. los compatibles de la marca del artículo;
3. los de otras marcas;
4. calidad, C/M y color.

Si el artículo todavía no tiene relaciones, muestra la marca del catálogo y el texto original, sin repetir calidad, C/M o color que ese texto ya diga.

## 2. Formulario de artículo

- **Marca** (`SelectorMarca`): se elige de la tabla `marcas`, filtrando mientras se escribe.
  - Si no existe, ofrece «Crear marca» y **pide confirmación**.
  - Laravel no la duplica: «samsung » es igual a «SAMSUNG».
- **Modelo principal** (`SelectorModelo`): se busca en los dispositivos de esa marca, por nombre comercial o código técnico.
  - Si no existe, ofrece «Crear modelo» y pide confirmación.
  - No se duplica por denominaciones equivalentes: «Galaxy A13», «A13» y «a-13» son el mismo modelo, y «Q6 Plus» es igual a «Q6+».
- **Compatibles adicionales** (`SelectorDispositivos`): varios dispositivos, de **cualquier marca**.
  - Se agregan y se quitan.
  - Si un modelo no existe, se puede crear eligiendo su marca.
- **Validación** (`ArticuloInventarioRequest`):
  - la marca es obligatoria;
  - el principal tiene que ser de esa marca;
  - el principal es obligatorio al crear y en los artículos que ya tienen uno;
  - los migrados pendientes, sin principal, se pueden seguir editando (precio, stock…).
- **Altas rápidas** (JSON, `CatalogoRapidoController`): `POST /panel/marcas/rapida` y `POST /panel/dispositivos/rapido`.
  - Si el registro ya existe, devuelven el existente con `creado: false`.
  - Los modelos nuevos nacen **inactivos**.
- Todas las altas, ediciones y bajas de compatibilidades pasan por `ArticuloInventario::guardarCompatibilidades()`, que:
  - no duplica;
  - mantiene un solo principal;
  - sincroniza `activo` de los dispositivos afectados.

## 3. Listado de inventario

- **Búsqueda:** marca del catálogo, modelo comercial o código técnico de **cualquier** compatible, color, calidad y, en los pendientes, el texto original. Si se busca un modelo secundario, el artículo aparece igual.
- **Filtro de marca:** artículos de esa marca **o** con algún compatible de esa marca (un módulo puede servir a varias marcas).
- **Orden:**
  - «marca» ordena por el nombre en `marcas`;
  - «modelo» ordena por el modelo principal;
  - los artículos sin principal van al final.
- Las columnas visibles y los demás filtros no cambian.

## 4. Pantalla de dispositivos

El selector de estado pasó a ser un control de tres opciones, **Todos / Activos / Inactivos**, con la cantidad de cada uno. Se combina con la marca, la búsqueda, el calendario de años, «Ocultar modelos sin fecha» y el orden.

La regla no cambió: activo significa que el dispositivo tiene al menos una compatibilidad. Se mantiene al crear, editar o quitar compatibilidades, al migrarlas y al revertirlas.

## 5. Migración de los modelos escritos en los artículos

```
php artisan inventario:migrar-compatibilidades --dry-run
php artisan inventario:migrar-compatibilidades --confirmar --respaldo=RUTA.dump
php artisan inventario:revertir-compatibilidades LOTE [--confirmar]
```

**Insumos versionados**, en `database/data/etapa-8/`:

| Archivo | Contenido |
|---|---|
| `dispositivos-nuevos.csv` | Modelos comerciales oficiales que faltaban en el catálogo (marca, nombre oficial y motivo). |
| `equivalencias.csv` | Textos del inventario que corresponden a **un** dispositivo concreto, con el motivo. Ejemplos: Samsung «A33» = Galaxy A33 5G, porque solo existe en 5G; «GO 2023» = TECNO SPARK Go 2023; «PC C3» = POCO C3. |

**Reglas:**
- Solo se aplica lo que lleva a **un** dispositivo: clave exacta, código técnico, equivalencia verificada o código Samsung sin «SM-» cuando todos sus códigos son del mismo equipo.
- Lo ambiguo o inexistente queda pendiente, con sus candidatos.
- El texto «Compatibles: …» de la descripción se interpreta, pero la descripción no se modifica.
- Las palabras de calidad, marco, color, proveedor o pieza (DISPLAY, TOUCH, SERVIPACK) nunca se toman como modelo.
- Calidad, C/M y color se completan desde el nombre original **solo si estaban vacíos**.
- No toca precios, stock, mínimos, en camino, descripciones, proveedores, costos ni el texto original.
- Todo ocurre en **una transacción**, con auditoría. Si cambia algo protegido, o algún dispositivo incumple la regla de activos, se deshace todo.

**Revertir** un lote:
- quita solo sus relaciones (las cargadas después a mano quedan);
- devuelve los atributos anteriores;
- borra los dispositivos y marcas que creó, si ya no los usa nadie;
- recalcula `activo`.

**Reportes**, en `storage/app/private/migracion/etapa8/` (con `--dry-run`, en `etapa8/simulacion/`):

| Archivo | Contenido |
|---|---|
| `compatibilidades-aplicadas.csv` | Cada relación, con su principal, origen, texto y motivo. |
| `pendientes-compatibilidades.csv` | ID del artículo, nombre original, modelo dudoso, posibles candidatos y motivo de la duda. |
| `dispositivos-creados.csv` | Los dispositivos que creó la migración. |
| `informe-reestructuracion.md` | El resumen, los artículos sin principal y los modelos no identificados. |

### Ejecución real (03/12/2026, lote 6)

**Respaldos:**
- antes de la etapa: `MobilPro-respaldos/mobilpro-antes-reestructuracion-20261203-0801.dump`;
- antes de aplicar: `MobilPro-respaldos/mobilpro-antes-migrar-compatibilidades-20261203-0818.dump`.

**Valores originales:** `storage/app/private/migracion/etapa8/valores-originales-489.csv`.

| Dato | Valor |
|---|---|
| Artículos conservados | 489 (huella `b85492be…` sin cambios) |
| Marcas | 22 (0 nuevas) |
| Dispositivos | 6.458 (121 nuevos) |
| Compatibilidades aplicadas | 851 (603 por nombre, 126 por descripción, 122 por equivalencia) |
| Artículos con modelo principal | 471 |
| Artículos con alguna compatibilidad | 474 |
| Artículos con pendientes | 63 (89 modelos) |
| Dispositivos activos / inactivos | 623 / 5.835 |

## Tests

`tests/Feature/ReestructuracionInventarioTest.php` cubre:
- alta con marca, principal y compatibles de otra marca;
- validaciones del formulario;
- edición de pendientes;
- agregar y quitar varias compatibilidades sin duplicar;
- altas rápidas sin duplicados;
- búsqueda por cualquier compatible y filtro de marca;
- nombre armado desde el catálogo;
- Todos / Activos / Inactivos;
- migración (simulación, aplicación, pendientes, idempotencia);
- reversión;
- datos curados bien formados.
