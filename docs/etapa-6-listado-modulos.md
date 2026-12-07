# Etapa 6 — Calendario de años, nombre desde el catálogo y columnas configurables

## 1. Calendario de años (catálogo de dispositivos)

El filtro "Año de lanzamiento desde" pasó de ser una lista desplegable a un **calendario de años**. El componente es `resources/js/components/dispositivos/CalendarioAnios.tsx`.

Cómo se ve:
- Una cuadrícula con todos los años, del más viejo del catálogo al actual, en orden.
- Arriba está **Todos**, que quita el filtro. Al final está **Unknown**.
- Los años sin dispositivos aparecen en gris y no se pueden elegir. Si alguien los pasa en la URL, Laravel los ignora.

Qué muestra cada opción:
- **Un año** (por ejemplo 2020): los dispositivos de 2020 en adelante **y los Unknown**.
- **Unknown**: solo los dispositivos que no tienen año.
- **Todos**: el catálogo completo.

En cualquier caso, los dispositivos sin año van **siempre al final** de la lista. El orden en el servidor es: primero los que tienen año, después los que no; y dentro de cada grupo, marca y modelo.

El filtro se combina con el buscador, la marca, el estado y la paginación.

Los datos del calendario salen de `DispositivoController::calendarioAnios()`, que devuelve la prop `calendario` con cada año y su cantidad de dispositivos, más la cantidad de Unknown.

## 2. Dispositivos usados por módulos: siempre activos

> **Reemplazado en la etapa 7.** La regla ahora es más estricta: `activo = true` solo si el dispositivo es compatibilidad de al menos un módulo, y todos los demás quedan inactivos. `activo` ya no se edita a mano. El comando `inventario:activar-dispositivos` se reemplazó por `inventario:sincronizar-activos`. Ver [etapa-7-revision-compatibilidades.md](etapa-7-revision-compatibilidades.md).

## 3. Nombre del artículo desde el catálogo

La clase es `app/Support/Inventario/NombreArticulo.php` y el componente que lo dibuja es `NombreArticulo.tsx`. El nombre se arma así:

```
MARCA del dispositivo + modelo comercial (/ otros compatibles) + calidad + C/M + color · proveedor preferido
SAMSUNG Galaxy A13 / Galaxy A23 OLED C/M Azul · ITECNICO
```

Reglas del nombre:
- La marca y el modelo salen de `dispositivos` y `marcas`, nunca de los códigos técnicos.
- La marca se escribe una vez por grupo. No se escribe si el modelo ya la incluye ("Redmi Note 8").
- "C/M" quiere decir con marco. El color negro no se muestra.
- **Con búsqueda:** el modelo que coincide va primero y los demás siguen visibles, en gris.
- **Sin compatibilidades:** se usan la marca y el nombre interno del artículo, sin cambios.
- No se modifica nada guardado: los nombres del catálogo y la descripción del artículo quedan como estaban.

## 4. Columna "Modelos técnicos"

La calcula `app/Support/Inventario/CodigosTecnicos.php`:
- Muestra los códigos de `dispositivo_codigos` con `tipo = 'tecnico'`, solo de los dispositivos compatibles con el artículo.
- No incluye codenames y no repite códigos.
- Sigue el orden del nombre, con el modelo buscado primero.
- La tabla los separa con " / ". Si no hay códigos, muestra "—".
- Se calcula en cada consulta, así que cambia sola cuando cambian las compatibilidades o los códigos del catálogo.

## 5. Columnas visibles

La sección **Configuración de tabla** del menú del engranaje (`MenuInventario.tsx`, antes `MenuColumnas.tsx`) muestra u oculta columnas de la vista Tabla con casillas.

| Columna | Por defecto |
|---|---|
| Artículo | siempre visible (no se puede ocultar) |
| Modelos técnicos, Precio, Stock, Mínimo, En camino, Estado | visibles |
| Proveedor, Calidad, Marco, Color | ocultas (ya están en el nombre) |

**Acciones** (Editar) no es configurable: siempre se ve.

Cómo funciona:
- **Ocultar una columna solo cambia la vista.** Laravel sigue enviando todos los datos, y la búsqueda, los filtros, el orden y la paginación no se ven afectados.
- **Persistencia:** la elección se guarda en `users.preferencias`, una columna JSON que crea la migración `2026_12_03_140000`. Se guarda con `PUT /panel/preferencias/columnas-inventario`, a través de `ColumnasInventarioController`.
  - Vale para ese usuario en cualquier equipo.
  - Solo se aceptan columnas conocidas, y "Artículo" se agrega siempre.
- **Pantallas chicas:** la tabla se desplaza en horizontal y la columna Artículo queda fija a la izquierda.

## Tests

- `tests/Feature/ModulosColumnasTest.php`:
  - nombre desde el catálogo y con varios compatibles;
  - modelos técnicos, sin codenames, y su actualización automática;
  - columnas visibles y persistencia;
  - combinación con búsqueda, filtros y paginación;
  - activación de dispositivos usados y protección contra la desactivación.
- `tests/Feature/DispositivoTest.php`:
  - calendario de años y años vacíos deshabilitados;
  - Unknown al final y el filtro "unknown";
  - combinación con búsqueda, marca y paginación.
