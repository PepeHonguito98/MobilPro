# Etapa 7 — Revisión de compatibilidades, dispositivos activos y filtros del catálogo

## 1. Revisión de la propuesta de compatibilidades (solo archivos)

**Comando:** `php artisan inventario:revisar-compatibilidades [archivo=migracion/propuesta-compatibilidades.csv]`

- Es de **solo lectura**: un guardián (`DB::listen`) corta el comando si se intenta cualquier consulta que no sea `SELECT`.
- No aplica compatibilidades. El CSV original no se toca.
- La lógica está en `app/Support/Inventario/RevisorCompatibilidades.php`.

**Cómo resuelve cada modelo del nombre del artículo**, en este orden:
1. **Código técnico exacto** (`dispositivo_codigos`, tipo `tecnico`).
2. **Marca explícita al inicio del texto.** Por ejemplo, "POCO M2" va a POCO aunque el artículo sea REDMI, y "ALCATEL 3X" va a ALCATEL aunque sea TCL.
3. **Serie del primer modelo** cuando el texto empieza con un número. Por ejemplo, en "REDMI NOTE 11 4G/11S", "11S" se lee como "Redmi Note 11S".
4. **Clave exacta** del catálogo:
   - un candidato: `unico`;
   - varios: `ambiguo`.
5. **Equivalencias seguras**:
   - "4G" es el modelo base, solo si existe uno solo;
   - `+` equivale a "Plus".
   - "5G" **no** se toma como equivalente, porque son equipos distintos (A22 4G ≠ A22 5G).
6. **Sin coincidencia**:
   - si al texto le falta información (no tiene número, o le falta la serie en marcas como TECNO o VIVO): `insuficiente`;
   - si no: `nuevo`. Se lista como un dispositivo que **podría** hacer falta, pero no se crea.

**Proveedores.** GX, GOLD EDITION, ITECNICO y CROWN:
- se quitan del nombre antes de buscar el modelo;
- nunca son dispositivo ni calidad;
- se reportan con confianza alta. Un "TECNICO" suelto se reporta como ITECNICO con confianza baja.

**Estado de cada artículo:**
- `auto`: todos sus modelos tienen un único dispositivo.
- `no_identificado`: ningún modelo tiene información suficiente.
- `revision_manual`: todos los demás casos.

**Archivos generados** en `storage/app/private/migracion/`:

| Archivo | Contenido |
|---|---|
| `propuesta-compatibilidades-revisada.csv` | Las 489 filas, con `dispositivo_ids`, estado nuevo y original, motivo y detalle. |
| `pendientes-revision-manual.csv` | Un renglón por modelo sin resolver, con sus candidatos. |
| `compatibilidades-adicionales.csv` | Cada referencia de `compatibles_texto`: tipo y si se incorpora. |
| `proveedores-detectados.csv` | ID, nombre original, proveedor, motivo y confianza. |
| `dispositivos-nuevos-necesarios.csv` | Modelos que no existen en el catálogo. No se crearon. |
| `informe-revision-compatibilidades.md` | El resumen completo. |

`inventario:aplicar-compatibilidades` también acepta el archivo revisado. En ese caso:
- usa los `dispositivo_ids`;
- valida que todos existan;
- **nunca** crea dispositivos.

Aplicarlo requiere una decisión aparte.

## 2. Regla de dispositivos activos

`activo = true` ⇔ el dispositivo es compatibilidad de al menos un módulo (`articulo_dispositivo`).

- `activo` ya no es un dato que se edite a mano:
  - se quitó del formulario, del botón del listado y de la ruta `panel.dispositivos.toggle`;
  - el formulario muestra el estado y cuántos módulos lo usan.
- **Todo dispositivo nuevo nace inactivo**, sea manual, importado o futuro.
- **Sincronización automática** con `Dispositivo::sincronizarActivos($ids)`:
  - al guardar un artículo, sobre los dispositivos agregados y quitados;
  - al aplicar compatibilidades.
  - Revertir una importación solo borra dispositivos sin compatibilidades, así que no altera la regla.
- **Última barrera:** el modelo lanza una excepción si se intenta guardar un `activo` que contradice la regla.
- El selector de compatibilidades busca también los inactivos. Si no, nunca se podría cargar la primera compatibilidad.

**Comando:** `php artisan inventario:sincronizar-activos [--dry-run]`
- Recalcula todo el catálogo.
- Hace auditoría antes y después, y solo permite cambios en `activo` y `updated_at`.
- Deja un registro en `catalogo-dispositivos/sincronizacion-activos-*.json`.

**Sincronización inicial (03/12/2026):**
- 0 activados y 6.337 desactivados.
- Resultado: 0 activos y 6.337 inactivos, porque todavía no hay compatibilidades.

## 3. Filtros del catálogo de dispositivos

- **"Ocultar modelos sin fecha"**:
  - es un interruptor y viene apagado;
  - encendido, oculta los dispositivos con `anio_lanzamiento` NULL;
  - **tiene prioridad** sobre el calendario: deshabilita la opción Unknown, e ignora `desde=unknown` si llega por URL.
- **Orden**:
  - "marca y modelo" es el predeterminado;
  - también "Año: más nuevos primero" y "Año: más antiguos primero";
  - usa `anio_lanzamiento`, no la fecha de alta;
  - los Unknown van siempre al final;
  - dentro del mismo año desempata por marca, modelo e id, así que el orden es estable.
- Todo se combina y se conserva en la paginación: búsqueda, marca, estado, calendario, ocultar sin fecha y orden.

## Tests

`tests/Feature/CompatibilidadesActivosTest.php` cubre:
- **El archivo revisado real:** las 489 filas, sin IDs duplicados, los 50 pendientes revisados, marcas separadas y proveedores que no son dispositivos.
- **La regla de activos:** nacen inactivos, sincronización al agregar y quitar, dispositivo compartido, la barrera del modelo y el comando.
- **El catálogo:** los filtros, el orden y la paginación.
