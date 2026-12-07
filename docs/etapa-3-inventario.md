# Etapa 3 — Inventario: compatibilidades, proveedores y nombre dinámico

## Modelo de datos

```
articulos_inventario ──< articulo_dispositivo >── dispositivos ──< dispositivo_codigos
        │                  (compatibilidades)          │
        │                                              └── marcas
        └──< articulo_proveedor >── proveedores
              (coste_usdt, referencia, observaciones, preferido)
```

| Tabla | Para qué sirve |
|---|---|
| `articulos_inventario` | Los módulos en venta. Las columnas originales (marca, modelo, descripción, precio, stock…) **no se tocan** en procesos masivos. Se agregaron `con_marco`, `color` y `calidad`. |
| `marcas` | Marcas del catálogo (SAMSUNG, APPLE…), siempre en mayúsculas. |
| `dispositivos` | Modelos de celular, por ejemplo "Galaxy A13". Son únicos por marca, por nombre y por `clave`. |
| `dispositivo_codigos` | Códigos técnicos, por ejemplo SM-A135F. Cada código pertenece a un solo dispositivo. |
| `articulo_dispositivo` | Con qué celulares es compatible cada módulo (relación N a N). |
| `proveedores` y `articulo_proveedor` | Proveedores, con el coste en USDT de cada uno para cada artículo. Uno puede ser el "preferido". |

### Reglas de los campos nuevos

- `calidad` solo puede ser **ORIGINAL, OLED o INCELL**. ITECNICO y CROWN son **proveedores**, no calidades.
- `color`: si es negro o está vacío se guarda `NULL` y no se muestra. Los demás colores se guardan con mayúscula inicial ("Azul").
- `con_marco`: sale de "C/M" en el texto original.

## Nombre dinámico del artículo

`App\Support\Inventario\NombreArticulo::para()` arma el nombre que se ve en la tabla. Por ejemplo:

```
Samsung A23 / A13 OLED con marco Azul · ITECNICO
```

- Si hay una búsqueda activa, primero van los modelos que coinciden. Los demás se muestran en gris.
- Los modelos se ordenan de forma "natural": A2 va antes que A10.
- El proveedor que aparece es el preferido.
- En React, el nombre lo dibuja `resources/js/components/inventario/NombreArticulo.tsx`.

## Pantallas

| Ruta | Archivo React | Controlador |
|---|---|---|
| `/panel/inventario` | `pages/Inventario/Index.tsx` | `InventarioController@index`: búsqueda por marca, modelo, color, calidad, modelo compatible o código técnico; filtros de marca, estado de stock y "sin compatibilidades"; orden y paginación. |
| `/panel/inventario/nuevo` y `/{id}/editar` | `pages/Inventario/Form.tsx` | `ArticuloInventarioController`: datos, precio y stock, compatibilidades (`SelectorDispositivos.tsx`) y proveedores. |
| `/panel/dispositivos` | `pages/Dispositivos/Index.tsx` y `Form.tsx` | `DispositivoController`: catálogo, alta manual y activar o desactivar. |
| `/panel/proveedores` | `pages/Proveedores/Index.tsx` | `ProveedorController`: alta, renombrar y activar o desactivar. |

### Guardar y volver al listado (con cartel de éxito)

```
Index.tsx  "Editar" → /panel/inventario/15/editar?volver=/panel/inventario?buscar=a13&page=2
   │                    (lleva la URL actual del listado: búsqueda, filtros, orden y página)
   ▼
ArticuloInventarioController::edit()  → valida "volver" con RetornoInventario::seguro() → Form.tsx
   │
Form.tsx  envía el formulario y "volver"
   ▼
ArticuloInventarioController::update()
   1. guarda en una transacción (artículo + compatibilidades + proveedores)
   2. ResumenCambios::mensaje() arma el texto con lo que cambió
   3. redirect(volver)->with('success', mensaje)
   ▼
Index.tsx  muestra el cartel verde, por ejemplo:
   ✓ Cambios guardados. «SAMSUNG A13 OLED» actualizado: precio $ 28.000,00 → $ 35.600,00 · stock 4 → 5
```

- **Seguridad.** `RetornoInventario::seguro()` solo acepta rutas relativas del listado de inventario. Una dirección como `https://otro-sitio` o `/panel/usuarios` se reemplaza por `/panel/inventario`, así nadie puede usar el enlace para redirigir a otro sitio. Los tests prueban cinco intentos de ese tipo.
- **Al crear un artículo** se vuelve igual al listado de origen.
- **Si no cambió nada**, el cartel lo dice.
- **El cartel se cierra** con la ✕, o desaparece solo al cambiar de filtro.

## Migración de los 489 artículos a compatibilidades

Se hace en dos pasos, con revisión humana en el medio.

1. `php artisan inventario:proponer-compatibilidades`
   - Lee los artículos sin modificarlos.
   - `ClasificadorModelo` separa cada texto. Por ejemplo, "A15/A15 5G OLED C/M ITECNICO" da como modelos A15 y A15 5G, con marco sí, calidad OLED y proveedor detectado ITECNICO.
   - El proveedor detectado es **solo informativo**: no se vincula.
   - Genera `storage/app/private/migracion/propuesta-compatibilidades.csv`, con estado `auto` o `pendiente` y el motivo de cada pendiente.
2. **Revisar el CSV en Excel.** Corregir lo que haga falta y cambiar a `auto` lo que esté bien.
3. `php artisan inventario:aplicar-compatibilidades --dry-run`, y después sin `--dry-run`.
   - Solo aplica las filas `auto`.
   - Busca cada modelo en el catálogo **por su clave**: "A13" del inventario corresponde a "Galaxy A13" del catálogo. Si no existe, lo crea, sin duplicar.
   - La marca IPHONE del inventario se traduce a APPLE.
   - En el artículo escribe solo `con_marco`, `color` y `calidad`.
   - Si la huella de los datos originales cambia, deshace todo.

> **Estado al 03/12/2026:** la propuesta está generada (439 filas auto y 50 pendientes), pero **no se aplicó**: espera la revisión del CSV. La simulación con el catálogo importado reutiliza los dispositivos existentes y crea solo 222 modelos que el catálogo no tiene.

## Control de integridad

```
php artisan inventario:integridad            # compara con la referencia guardada
php artisan inventario:integridad --guardar  # guarda la huella actual como referencia
```

Si alguien edita un artículo desde la pantalla, la huella cambia (es lo esperado). En ese caso hay que revisar el cambio y, si es correcto, guardar la nueva referencia.

## Tests

| Archivo | Qué prueba |
|---|---|
| `tests/Feature/InventarioTest.php` | Listado, filtros, búsqueda y orden. |
| `tests/Feature/ArticuloInventarioTest.php` | Alta y edición, compatibilidades, proveedores, la vuelta al listado con el mensaje y la protección contra redirecciones a otros sitios. |
| `tests/Feature/DispositivoTest.php` | Catálogo, duplicados por nombre, por clave y por código, y el buscador. |
| `tests/Feature/NombreArticuloTest.php` | Armado del nombre dinámico. |
| `tests/Feature/MigracionCompatibilidadesTest.php` | Clasificador y comandos proponer y aplicar, incluido el reuso del catálogo importado. |
