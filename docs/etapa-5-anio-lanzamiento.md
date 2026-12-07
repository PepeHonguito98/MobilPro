# Etapa 5 — Año de lanzamiento y filtro del catálogo

## Qué se agregó

- **Tres columnas** en `dispositivos`. Las crea la migración `2026_12_03_130000_add_anio_lanzamiento_to_dispositivos`, que es incremental y reversible:
  - `anio_lanzamiento`: smallint, nullable, con índice. `NULL` significa que no hay dato confiable, y la interfaz lo muestra como **Unknown**.
  - `anio_fuente`: de dónde salió el año, por ejemplo `wikipedia:Samsung Galaxy A13#rev=1388126295 [variante]`.
  - `anio_verificado_at`: cuándo se verificó. También se completa en los Unknown: se buscó y no se encontró.
- **Filtro "Año de lanzamiento desde"** en el catálogo de dispositivos, al lado del buscador.
- **Año junto al nombre** en el listado: "Galaxy A13 — 2022", "iPhone SE — Unknown". El nombre guardado no cambia.

## Reglas

1. **No se inventan años.** Si no hay dato confiable, se guarda `NULL`.
2. **Lanzamiento comercial, no anuncio.** Se usa el campo `released` de la ficha. Si falta, se usa `available` (disponibilidad a la venta). Nunca se usan `announced` ni `discontinued`. Si el texto menciona "announced", se descarta.
3. **No se deducen años de códigos técnicos.** Solo cuentan fechas escritas en la fuente.
4. **El año es del modelo comercial.** Se asocia por marca + clave de modelo, nunca por código técnico.
5. **Ante la duda, Unknown:**
   - Dos fuentes con años distintos para el mismo modelo dan **conflicto**, y se guarda `NULL`.
   - Una ficha que describe varios modelos con años distintos y sin etiqueta por modelo da `NULL`.
   - Las fechas futuras, "TBA" y "cancelled" dan `NULL`.
   - Los nombres en escritura no latina (por ejemplo "荣耀平板 10") no se comparan, porque al normalizarlos quedarían reducidos a "10".

## Fuentes

| Fuente | Para qué | Cómo |
|---|---|---|
| Wikipedia "List of iPhone models" (ya descargada por `catalogo:descargar`) | iPhone | Fila **Released** de cada tabla, expandiendo `colspan`. |
| Wikipedia, artículos con la ficha "Infobox mobile phone" (2.413 artículos) | Android y otros | Campo `released` (o `available`) de la ficha. |

- Las dos se descargan con la API oficial de MediaWiki (licencia CC BY-SA 4.0).
- Se guardan sin modificar en `storage/app/private/catalogo-dispositivos/original/`, con su SHA-256 en `checksums.json`.
- `catalogo:anios` verifica el SHA-256 antes de usarlas.

Wikidata se evaluó y se descartó: pocos teléfonos tienen fecha de publicación, y la fecha de "inicio" suele ser la de anuncio.

## Cómo se asocia una ficha con un dispositivo

Está en `app/Support/Catalogo/PlanificadorAnios.php`.

1. **Nombres.** Se toman el título del artículo (sin "(smartphone)", pero conservando "(2017)") y los nombres del campo `name`.
2. **Marcas.** Salen de `brand`, `manufacturer` y el título, comparando palabras completas.
3. **Clave.** Cada nombre se convierte en una clave **por marca**, con `Normalizador::clave`. Solo se asocia si la clave es exactamente igual a la del dispositivo.
4. **Grupos de números.** También tienen que coincidir los grupos de números del nombre: "Nokia C2-00" (2,00) no es el "Nokia C200" (200), aunque los dos den la clave `c200`.
5. **Fichas con fechas por variante.** Por ejemplo `LTE: 2022 03 25 ; 5G: 2021 12 03`: cada etiqueta se traduce a su modelo.
   - "LTE" y "4G" corresponden al modelo base.
   - "5G" se agrega al modelo base como sufijo.
   - "Note 8/Pro" se lee como Note 8 y Note 8 Pro.
   - Una etiqueta que no figura en los nombres de la ficha solo se acepta si **extiende** el modelo base ("S21 FE" en la ficha del S21). Así, el "8:" de la ficha del Redmi 8 no se asigna al "Mi 8" de XIAOMI.
   - "16 GB" o "32 GB" son capacidades, no modelos.

## Comandos

```bash
# 1. Descargar la fuente (solo archivos; tarda ~10 min porque la API limita la velocidad)
php artisan catalogo:descargar-anios

# 2. Simular: no escribe nada y deja reportes en storage/app/private/catalogo-dispositivos/anios/
php artisan catalogo:anios --dry-run

# 3. Guardar: exige un respaldo pg_dump reciente y verificable
php artisan catalogo:anios --confirmar --respaldo="C:/Users/Usuario/Desktop/MobilPro-respaldos/ARCHIVO.dump"
```

Reportes que genera en `catalogo-dispositivos/anios/`:
- `propuesta-anios.csv`: cada dispositivo con su año, su estado (confirmado, conflicto o sin_dato), la fuente y el motivo.
- `conflictos.csv`: los modelos en los que las fuentes no coinciden. Sirven para revisarlos a mano.
- `fuente-sin-dispositivo.csv`: modelos que Wikipedia tiene y el catálogo no.
- `resumen.json`: totales, distribución por año y por marca.
- `auditoria-antes.json` y `auditoria-despues.json`.

## Seguridad

`catalogo:anios` escribe **solo** las tres columnas de año, dentro de una transacción.

Antes y después toma una "foto" con `AuditoriaCatalogo`, que guarda cantidad de filas y SHA-256 de:
- los artículos (precio, stock, descripción…);
- las compatibilidades;
- los proveedores y sus costos;
- los códigos técnicos;
- el resto de las columnas de cada dispositivo;
- las marcas;
- la cuenta de duplicados.

Si algo de eso cambia, se deshace todo.

Además, el comando es **idempotente**: correrlo de nuevo con las mismas fuentes deja los mismos años.

## El filtro en la interfaz

En `resources/js/pages/Dispositivos/Index.tsx` y `DispositivoController@index`:
- **"Año de lanzamiento desde: todos"** (el valor por defecto) muestra todo.
- **Elegir un año** (por ejemplo 2020) muestra los de 2020 en adelante **y los Unknown**, que no se ocultan porque no se sabe su año. Excluye los anteriores.
- Se **combina** con el buscador, el filtro de marca y la paginación. El parámetro `desde` se conserva en los enlaces de página.
- **Solo se aceptan años que existen en el catálogo.** Un valor manipulado en la URL se ignora.

## Resultado de la carga (02/12/2026)

- **956** dispositivos con año confirmado.
- **5.381** Unknown: 5.374 sin dato y 7 en conflicto.
- Rango de años: 2007 a 2026. El detalle por año y por marca está en `anios/resumen.json`.
- Muchas marcas tienen pocos años confirmados porque la mayoría de sus modelos (ZTE, Alcatel, Vivo, Oppo…) no tiene artículo en Wikipedia.

## Tests

- `tests/Feature/CatalogoAniosTest.php`:
  - lectura de fechas, anuncio contra lanzamiento, iPhone con `colspan`;
  - asociación exacta, conflictos, variantes;
  - que no se crucen modelos entre marcas;
  - que la simulación no escriba;
  - guardado con NULL, idempotencia, auditoría y rollback.
- `tests/Feature/DispositivoTest.php`: el filtro "desde", la inclusión de Unknown, la combinación con búsqueda y marca, y la paginación.
