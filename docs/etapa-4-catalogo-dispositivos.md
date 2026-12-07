# Etapa 4 — Catálogo de dispositivos

Base local de **marcas, modelos comerciales y códigos técnicos** de celulares, armada con fuentes públicas. MobilPro busca siempre en su propia base: ninguna API externa interviene mientras se usa la aplicación.

## Fuentes

| Fuente | Para qué | Licencia |
|---|---|---|
| Google Play "Supported devices" (CSV público) | Android: marca, nombre comercial, codename y modelo | Sin licencia declarada: uso interno, **no redistribuir**. |
| Wikipedia "List of iPhone models" (API de MediaWiki) | iPhone: números de modelo A#### | CC BY-SA 4.0: citar la fuente si se publica. |

El detalle, con las fuentes descartadas y los motivos, está en `storage/app/private/catalogo-dispositivos/fuentes-y-licencias.md`.

## Proceso completo

```
catalogo:descargar            → original/  (archivos sin modificar + checksums.json con SHA-256)
        ▼
catalogo:normalizar           → catalogo-modelos.csv, catalogo-codigos.csv, no-telefonos.csv,
                                duplicados.csv, incompletos.csv      (no toca la base)
        ▼
catalogo:comparar-inventario  → comparacion-inventario.csv (segura / probable / no encontrada)
        ▼
catalogo:importar --dry-run   → simulacion/  (plan completo; verifica que solo hubo SELECT)
        ▼
pg_dump + migración + catalogo:importar --confirmar --respaldo=…   → base de datos
```

Todos los archivos quedan en `storage/app/private/catalogo-dispositivos/`.

### Normalización (`App\Support\Catalogo\Normalizador`)

- **Marcas:** solo se unen por alias declarados (LGE → LG, TCT (Alcatel) → ALCATEL). Redmi, POCO y Xiaomi quedan separadas.
- **Clave:** el modelo en minúsculas, sin la marca ni la serie al principio y sin espacios ni signos. "Galaxy A13" y "A13" dan `a13`. Es la que detecta duplicados en todo el sistema: en la importación, en el alta manual y en la aplicación de compatibilidades.
- **Código técnico:** solo se toma si "parece código": tiene letras y números, no tiene espacios y no es igual al nombre comercial. Un código nunca pasa a ser un nombre, ni al revés.
- **No-teléfonos** (Tab, Pad, TV, Watch…): se separan en otro archivo, no se borran.
- **Conflictos:** si la fuente asigna un mismo código a dos modelos, **no se elige** ninguna versión. El modelo queda "dudoso" y no se importa.

Las clases están en `app/Support/Catalogo/`:

| Clase | Qué hace |
|---|---|
| `Normalizador` | Reglas de marca, clave y código, y detección de no-teléfonos. |
| `Csv` | Lee y escribe los CSV (`;` con BOM UTF-8), y lee el CSV UTF-16 de Google. |
| `ParserWikipediaIphone` | Saca las columnas de modelos y la fila "Model number" del wikitext. Si no cuadran, no adivina: avisa. |
| `ConstructorCatalogo` | Agrupa las filas de las fuentes y detecta duplicados, conflictos e incompletos. |
| `ComparadorInventario` | Clasifica un modelo del inventario como segura, probable o no encontrada. |
| `PlanificadorImportacion` | Calcula qué haría la importación. Solo lee. |
| `ImportadorCatalogo` | Ejecuta el plan en una transacción con controles finales. |
| `RevertidorImportacion` | Deshace una importación. |
| `VerificadorRespaldo` | Comprueba que el `pg_dump` exista, sea reciente y se pueda leer. |

## Importación

### Trazabilidad (migración `2026_12_03_120000_add_trazabilidad_to_catalogo_dispositivos`)

| Tabla / columna | Contenido |
|---|---|
| `catalogo_importaciones` | Un registro por lote: estado (en_curso, completa o revertida), checksums de los originales, SHA-256 de los CSV usados, respaldo, quién la ejecutó, totales y valores anteriores de lo actualizado. |
| `dispositivos.clave` | Clave normalizada, única por marca. |
| `dispositivos.fuente`, `fuente_ref`, `fecha_fuente` | De dónde salió el modelo. `fuente_ref` guarda el SHA-256 del CSV de Google o el revid de Wikipedia. `NULL` significa carga manual. |
| `dispositivo_codigos.tipo`, `region`, `fuente`, `fuente_ref`, `fecha_fuente` | Lo mismo para cada código. `fuente_ref` es la fila de origen. |
| `importacion_id` (en marcas, dispositivos y códigos) | Qué lote creó el registro. Sirve para revertir. |

### Reglas

- Solo se importan modelos y códigos con estado `ok`. Los 539 dudosos y los 623 códigos en conflicto quedan afuera.
- **Dispositivo cargado a mano que coincide:** no se toca. Se reporta como "posible asociación".
- **El nombre (`modelo`) de un dispositivo existente nunca se cambia.**
- **Código que ya pertenece a otro dispositivo:** es un conflicto, no se mueve.
- **No se crean compatibilidades** ni se tocan los artículos.
- **Controles:** una sola transacción; al final se verifican la huella de los artículos y el conteo de compatibilidades, y si algo cambió se hace rollback.
- **Antes de escribir se exige:** `--confirmar`, la migración aplicada y un respaldo `pg_dump` de menos de 2 horas que `pg_restore --list` pueda leer y que contenga las tablas clave.

### Resultado de la importación #1 (02/12/2026, 22:30)

| Concepto | Cantidad |
|---|---|
| Marcas creadas | 22 |
| Dispositivos creados | 6.337 |
| Códigos técnicos creados | 6.472 |
| Modelos excluidos (dudosos) | 539 |
| Códigos en conflicto (excluidos) | 623 |
| Compatibilidades creadas | 0 (no es tarea de la importación) |
| Respaldo previo | `C:\Users\Usuario\Desktop\MobilPro-respaldos\mobilpro-antes-catalogo-20261202-2229.dump` |

Después de importar, `catalogo:importar --dry-run` da 0 modelos y 0 códigos a crear: es idempotente.

## Reversión

```
php artisan catalogo:revertir 1 --dry-run
php artisan catalogo:revertir 1 --confirmar --respaldo=RUTA-DE-UN-PG_DUMP-NUEVO
```

- Borra **solo** lo que creó ese lote.
- Conserva todo dispositivo que ya tenga compatibilidades o códigos cargados por otro origen.
- Restaura los valores anteriores de lo que se actualizó.
- Si hace falta volver todo atrás: `pg_restore` del respaldo previo.

## Actualizar el catálogo más adelante

1. Correr `catalogo:descargar`. Si el SHA-256 o el Last-Modified de Google no cambiaron, no hay nada que hacer.
2. Correr `catalogo:normalizar` y `catalogo:importar --dry-run`. Lo que ya existe aparece como "sin cambios" y solo se crean los modelos nuevos.
3. Hacer el respaldo y correr `catalogo:importar --confirmar --respaldo=…`.

## Pendientes conocidos

- **Alias manuales** para nombres que las fuentes escriben distinto, por ejemplo "SE 2020" frente a "iPhone SE (2nd generation)". Van en una etapa separada.
- **Nombres de la fuente.** Los dispositivos importados se ven como en la fuente ("Galaxy A13", "moto g84 5G"). Al vincularlos a artículos, conviene decidir si se abrevian.
- **Región de los códigos.** Ninguna de las dos fuentes la informa, así que esa columna está vacía.
