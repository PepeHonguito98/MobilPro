# Etapa 10: Inventario comercial de equipos

Los teléfonos para la venta tienen su propio inventario: la tabla `equipos_venta`, la pantalla **Equipos** y la ruta `/panel/equipos`. Está relacionado con el catálogo técnico (`dispositivos`) y no tiene relación con los módulos (`articulos_inventario`).

## Estructura

La migración es `2026_12_03_170000_create_equipos_venta_table`. Solo crea esa tabla, y su `down()` solo la elimina.

| Campo | Contenido |
|---|---|
| `dispositivo_id` | El modelo del catálogo técnico. De ahí salen la marca y el modelo. Un dispositivo con equipos no se puede borrar. |
| `condicion` | `nuevo`, `usado` o NULL (sin informar). |
| `ram_gb`, `almacenamiento_gb` | NULL si no se informó. |
| `precio_venta` | NULL se muestra como «A definir». |
| `stock`, `stock_minimo` | **NULL significa sin cargar**, que es distinto de 0. |
| `estado_fisico`, `bateria_porcentaje`, `accesorios`, `descripcion`, `observaciones` | Opcionales. |
| `requiere_revision`, `motivo_revision` | Equipos con datos insuficientes o dudosos. |
| `origen` | Trazabilidad, por ejemplo `formulario` o `lista-propietario:archivo.csv`. |

**Variantes.** Cada variante es una fila: Galaxy A57 5G 128/8 y 256/8 son dos registros distintos.

**Duplicados.** Una variante nueva o sin condición (mismo modelo, condición, almacenamiento y RAM) no se puede repetir. Los usados sí se pueden repetir, porque cada unidad puede tener otro estado físico o de batería.

## Pantalla

Sigue el diseño de Módulos y Dispositivos.

- **Vista compacta** (predeterminada): punto de stock, modelo con su marca y variante, y precio. No tiene desplazamiento horizontal. Al tocar el modelo se abre la ficha, con el botón **Editar**.
- **Vista extendida**: marca, modelo, nuevo/usado, RAM, almacenamiento, precio, stock, mínimo, estado físico, batería y observaciones. Las columnas se eligen en la «Configuración de tabla» del menú del engranaje. La vista y las columnas se guardan por usuario, en `vistas.equipos` y `columnas.equipos`.

**Punto de stock:**

| Color | Significado |
|---|---|
| Verde | Stock mayor que el mínimo |
| Amarillo | Stock entre 1 y el mínimo |
| Rojo | Stock 0 |
| Gris | Stock sin cargar |

**Búsqueda:** por marca, modelo, marca y modelo juntos («samsung a54») o código técnico del modelo. Primero aparece lo que coincide por modelo comercial.

**Filtros:** marca, stock (incluye «sin cargar»), nuevo/usado/sin informar, a revisar y orden.

**Formulario:** marca y modelo del catálogo, con alta confirmada si el modelo no existe (el mismo mecanismo que Módulos). Todo lo demás es opcional.

## Carga inicial desde la lista del propietario

```
php artisan equipos:importar --dry-run
php artisan equipos:importar --confirmar --respaldo=RUTA.dump
```

**Archivo de entrada:** `storage/app/private/equipos/lista-propietario.csv`, separado por «;». Las columnas son `marca;modelo;almacenamiento;ram;precio;condicion;observaciones`; hay una plantilla en `database/data/etapa-10/plantilla-lista-equipos.csv`.

**Qué hace:**
- Busca el modelo en el catálogo de esa marca, por nombre o por clave («A54 5G» encuentra «Galaxy A54 5G»).
- Si no lo encuentra, lo busca en las marcas relacionadas (XIAOMI ↔ REDMI/POCO, HONOR ↔ HUAWEI…), solo si hay un único candidato.

**Qué no hace:**
- No crea marcas ni modelos. Los modelos que no encuentra quedan en `modelos-a-crear.csv`, con los candidatos, para aprobarlos.
- No inventa datos: stock y mínimo quedan siempre sin cargar, la condición solo se carga si la lista la dice, y el precio es el informado.

**Repetidos:** el mismo modelo, condición, almacenamiento y RAM se carga **una sola vez** y queda «a revisar», indicando si el precio era el mismo. Es el caso del A54 5G 256/8.

**Faltantes:** si falta nuevo/usado, almacenamiento o precio, el equipo queda «a revisar» con el motivo.

**Idempotente:** no repite lo que ya existe.

**Seguridad:** todo corre en una transacción, con una auditoría de módulos, compatibilidades, dispositivos, códigos y marcas. Si algo cambiara, se deshace todo.

**Reportes:** en `storage/app/private/equipos/carga-inicial/` (o en `simulacion/`): `equipos.csv`, `modelos-a-crear.csv`, `duplicados.csv`, `ya-existian.csv`, `errores.csv` e `informe.md`.

## Búsqueda del catálogo técnico

En Dispositivos y en los selectores de modelo, el orden es:
1. lo que coincide por modelo comercial;
2. lo que coincide por marca y modelo, o marca y clave («samsung a13» encuentra Galaxy A13);
3. al final, lo encontrado solo por código técnico.

Por ejemplo, al buscar «A13» los iPhone viejos (cuyo código A1303 contiene «A13») aparecen después de los Galaxy A13. La búsqueda por código sigue funcionando.

## Resolución de modelos (`database/data/etapa-10/resolucion-modelos.csv`)

Este archivo lo revisa una persona. Define qué modelo del catálogo corresponde a cada texto de la lista que no se reconoce solo.

| Acción | Qué hace |
|---|---|
| `vincular` | Usa ese dispositivo. El importador comprueba que el id exista y que el nombre coincida; si no coinciden, aborta. |
| `crear` | El modelo es real y falta en el catálogo. No se carga y queda propuesto, con su justificación. |
| `revisar` | El modelo es ambiguo o no se identificó. No se carga. |

## Carga inicial realizada (03/12/2026)

- **Respaldo previo:** `MobilPro-respaldos/mobilpro-antes-carga-equipos-20261203-0936.dump`.
- **Lista del propietario:** 45 renglones, guardada en `storage/app/private/equipos/lista-propietario.csv`.
- **Resultado:** 39 equipos creados, de 36 modelos del catálogo.
  - El Samsung A54 5G 256/8 de $210.000 aparece dos veces con el mismo precio y se cargó una sola vez.
  - 5 modelos no se cargaron, porque requieren aprobación (ver `modelos-a-crear.csv`):
    - **Para crear:** vivo Y04, vivo Y11s y ZTE Blade A56 Pro.
    - **Para revisar:** ZTE Blade A75 (4G o 5G) y vivo A5 (no se identificó el modelo).
- **Campos cargados:**
  - **Precio:** el informado, guardado en `precio_venta` (suma total: $7.625.000).
  - **Stock y mínimo:** sin cargar. **Nuevo/usado y estado físico:** sin informar.
  - **Batería:** solo en los dos iPhone (73 % y 100 %). **Accesorios:** «EN CAJA» solo en el TECNO SPARK Go 1. Las observaciones originales se conservaron.
- **Revisión:** los 39 equipos quedan marcados «a revisar» porque la lista no indica si son nuevos o usados.
- **Auditoría:** artículos (489), compatibilidades (851), dispositivos (6.458), códigos y marcas sin cambios.
