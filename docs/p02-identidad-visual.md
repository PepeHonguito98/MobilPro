# P02 — Identidad visual, logotipos, colores y modo oscuro

Fecha: 2026-12-08 · Rama `fix/vite-lan-access` · Sin commit ni push · Sin migraciones · La base real no se modificó.

## 1. Carpeta encontrada

`C:\Users\Usuario\Downloads\Mobil Xpress - Archivos Finales\Mobil Xpress - Archivos Finales\` con:

- `Jpg (con fondo blanco)` (descartados: fondo blanco),
- `Png (sin fondo)` (20 archivos),
- `Svg (editables)` (20 archivos),
- `Mobil-xpress-marca-final.ai`.

El manual es `Downloads\Mobil-xpress-Manual.pdf`. No se modificó ni se borró nada de Descargas: solo se leyó.

## 2. Archivos identificados

La numeración de los SVG no coincide con la de los PNG. Por eso se clasificaron por sus colores de relleno.

| Forma | Color (fondo claro) | Negro | Sobre círculo negro | Sobre círculo azul |
|---|---|---|---|---|
| Principal | Principal (1) | Principal (2) | Principal (3) | Principal (4) |
| Horizontal | Horizontal1 (1) | Horizontal1 (3) | Horizontal1 (4) | Horizontal1 (5) |
| Horizontal con isotipo grande | Horizontal2 (2) | Horizontal2 (1) | Horizontal2 (3) | Horizontal2 (4) |
| Vertical | Vertical (1) | Vertical (3) | Vertical (4) | Vertical (5) |
| Isotipo | Iso (3) | Iso (5) | Iso (4) | Iso (1) |

Ninguno contiene scripts, enlaces ni imágenes incrustadas; lo comprueba el script y también un test.

## 3. Logos incorporados

Están en `public/marca/mobil-xpress/{forma}-{versión}.svg`: 30 archivos (5 formas × 6 versiones).

- **color**, **negro**, **circulo-azul** y **circulo-negro**: son los SVG oficiales. A color y negro solo se les recortó el margen (viewBox), que era muy grande, calculado sobre el PNG oficial.
- **color-oscuro** y **blanco**: son versiones derivadas, a las que se les quitó el círculo a los SVG oficiales «sobre círculo azul» y «sobre círculo negro». Coinciden con el manual (logo sobre fondo oscuro = isotipo verde + texto blanco). No se dibujó nada nuevo.
- El script que los genera, reproducible y que no toca los originales, es `docs/p02/preparar_marca.py`.

En Ajustes se eligen 4 versiones por forma: Color, Una tinta, Sobre círculo azul y Sobre círculo negro. En modo oscuro cada una usa automáticamente su par (color → color-oscuro, negro → blanco). Los comprobantes usan siempre la versión clara.

## 4. Colores oficiales

Según el manual de marca:

- Principal **#0C0A60** (azul marino)
- Secundario **#022E4B** (azul oscuro)
- Acento **#16E976** (verde)

Son los que ya tenía cargados la configuración real. Hay un botón «Colores oficiales Mobil Xpress».

## 5. Cambios realizados

- **Configuraciones de marca guardadas**: crear, duplicar, renombrar, activar, eliminar (si no está activa) y volver a una versión anterior. Se guardan 12 versiones por configuración. Siempre hay una activa, y al activarla cambia todo el sistema. Se puede editar una que no está activa sin afectar a nadie.
- **Logos por lugar** (menú expandido, contraído y comprobantes), cada uno independiente:
  - logo oficial (forma y versión) o imagen propia (PNG, JPG o WebP de hasta 1 MB, como antes);
  - vista previa sobre fondo claro y oscuro;
  - tamaño de 60 a 140 %, manteniendo las proporciones;
  - botón «Predeterminado».
- **Colores**:
  - selector visual y código HEX;
  - vista previa en vivo en modo claro y oscuro, que incluye menú lateral, botón principal y secundario, campo, etiquetas, acento, estados (correcto, advertencia, error) y tarjeta;
  - avisos de contraste;
  - «Predeterminados» y «Colores oficiales».
- **Modo oscuro con colores propios**: antes, el modo oscuro dejaba la escala azul fija o la escala clara de la marca. Ahora se genera una escala oscura. Si el principal es muy oscuro, como el azul marino, se aclara lo justo para distinguirse del fondo (contraste 3:1) y seguir llevando texto blanco (5,6:1).
- **Acento legible como texto**: la nueva variable `--color-acento-texto` lleva el acento a 4,5:1 en cada modo. El verde #16E976 sobre blanco tenía 1,6:1; como texto ahora se usa #0C8242.
- El cálculo es el mismo en PHP (`ColorMarca`) y TypeScript (`tema.ts`). Se verificó que dan el mismo resultado byte a byte.
- Los comprobantes de orden y de venta usan el logo y el tamaño de la configuración activa.

Archivos principales:

- `app/Support/Ajustes/Apariencia.php` (reescrito)
- `app/Support/Ajustes/ColorMarca.php` (nuevo)
- `app/Http/Controllers/Panel/Ajustes/IdentidadController.php` (nuevo)
- `AjustesController.php` y `MarcaController.php`: aceptan `perfil`
- `routes/web.php`: 7 rutas nuevas, todas con `can('ajustes.sistema')`
- `resources/js/components/ajustes/IdentidadVisual.tsx` (nuevo; reemplaza la sección de Apariencia de `pages/Ajustes/Index.tsx`)
- `resources/js/components/marca/LogoMarca.tsx` (nuevo)
- `resources/js/lib/tema.ts`, `types/ajustes.ts` y `layouts/admin/Sidebar.tsx`
- `pages/Ventas/Comprobante.tsx` y `pages/Ordenes/Comprobante.tsx`
- `pages/Ordenes/Index.tsx`: el acento como texto
- `resources/css/admin.css` y `resources/css/tema-oscuro.css`

## 6. Estructura de almacenamiento

No hay tablas ni columnas nuevas. Todo se guarda en la tabla existente `ajustes`, clave `apariencia` (JSON):

```
{ version, activo: "<id>",
  perfiles: { "<id>": { nombre, colores: {principal, secundario, acento},
                        logos: { menu|compacto|comprobante:
                                 {fuente: "oficial", forma, variante} | {fuente: "archivo", ruta} },
                        tamanos: { menu, compacto, comprobante }, actualizado } },
  historial: [ { id, perfil, fecha, usuario, motivo, datos: {colores, logos, tamanos} } ] }
```

El formato anterior (`{version, colores, logos: {tipo: ruta}}`) se sigue leyendo tal cual, como la configuración «Configuración actual». Recién al guardar el primer cambio desde Ajustes se escribe en el formato nuevo, conservando los mismos colores y los mismos archivos de logo; la versión previa queda en el historial.

Al estar en la base de datos, la configuración vale para todos los usuarios y dispositivos y se mantiene al cerrar sesión. No depende de localStorage.

## 7. Ubicación de los archivos

- Logos oficiales: `public/marca/mobil-xpress/` (públicos y estáticos).
- Imágenes subidas: `storage/app/private/marca/` (disco privado). Se sirven con sesión iniciada en `/panel/marca/logo/{tipo}`, y con `?perfil=` para la vista previa de otra configuración. Una imagen se borra recién cuando ninguna configuración ni versión guardada la usa.

## 8. Correcciones del modo oscuro

- **Chat** (`components/chat/Chat.tsx`): tenía el fondo `#efeae2` / `dark:bg-gray-900`, que con los grises invertidos era claro, y la burbuja propia `#d9fdd3` llevaba texto claro, así que no se leía. Ahora usa clases semánticas (`chat-fondo`, `chat-propio`, `chat-barra` en `tema-oscuro.css`):
  - en claro, los mismos tonos de siempre;
  - en oscuro, fondo oscuro, burbuja propia verde oscura, burbuja ajena en superficie y barra de escritura oscura;
  - el texto, los bordes, la etiqueta de orden, los avisos y el botón conservan su contraste.
- **Texto con el color principal en oscuro** (`text-brand-500/600`, menú activo): usa el tono claro 400. Con el azul marino, los enlaces y el menú activo quedaban casi invisibles.
- **Modales del módulo Presupuestos** (`ExpenseModal`, `ExpenseDropdown`, `DeleteExpenseModal`): tenían clases `dark:` pensadas para grises no invertidos, que en este tema daban fondos claros. Se quitaron.
- No se invirtieron colores ni se rediseñó nada más.

## 9. Pruebas realizadas

- `tests/Feature/P02IdentidadVisualTest.php` (11 tests):
  - logos oficiales presentes y seguros;
  - lectura del formato anterior sin escribir, y conversión sin pérdidas;
  - predeterminados;
  - logo oficial con su par oscuro y comprobantes en versión clara;
  - imagen propia, tamaño y predeterminado;
  - colores en claro y oscuro con contraste, y valores de referencia compartidos con TS;
  - persistencia: otro usuario, después de cerrar sesión, ve la misma configuración;
  - configuraciones (crear, duplicar, renombrar, activar, editar sin activar, eliminar, no eliminar la activa);
  - versiones;
  - archivos compartidos y su borrado;
  - permisos: sin `ajustes.sistema` da 403 y el programador puede todo;
  - comprobantes.
- `Etapa13OrdenesAjustesTest`: se ajustó la expectativa de borrado del logo reemplazado, que ahora queda en el historial.
- Suite completa: **810 tests, 806 aprobados**. Las 4 fallas son las heredadas de siempre (Budgets ×2 y ReseteoDatos ×2).
- `tsc` sin errores, Prettier, Pint y `npm run build` correctos. `public/hot` se conservó.
- Paridad PHP/TS del cálculo de colores y del CSS generado: idénticos.
- Verificación visual (HTML estático con el CSS compilado, en Edge sin ventana): chat, menú, botones, campos, estados y tarjeta, en claro y en oscuro, con los colores oficiales.
- Verificación de solo lectura en la base real (GET dentro del proceso, como usuario 1):
  - Inicio, Ajustes, Órdenes (lista, detalle y comprobante), Ventas, Inventario, Clientes y Proveedores responden 200;
  - la configuración se lee como «Configuración actual» con los colores oficiales y los 3 logos subidos, que se sirven (image/png);
  - `ajustes.apariencia` no cambió;
  - la única escritura fue la del latido de presencia del navegador abierto (`usuario_presencias`, que solo se escribe por POST), ajena a la verificación.

## 10. Pendientes

- **Revisión visual en el navegador real** de Ajustes → Apariencia: no se inició sesión en la app para no escribir sesiones en la base real.
- El logo actual del menú expandido es el PNG «sobre círculo azul» (el del «ejemplo del mal diseño»). Para corregirlo hay que elegir en Ajustes → Apariencia → Logos → Menú lateral expandido → «Logo oficial · Horizontal · Color». En modo oscuro pasa solo a verde con texto blanco. No se cambió, porque implica escribir en la base real.
- La tipografía Gelion del manual no se incorporó: no está entre los archivos y es una fuente con licencia.

## 11. Migraciones y autorización

- **No hace falta ninguna migración** ni cambio de estructura: se usa la tabla `ajustes` existente.
- No se ejecutó ninguna migración (las del simulador 2026_12_12 y 2026_12_13 siguen pendientes) y no se escribió nada en la base real.
- La única modificación de datos posible es la conversión del valor JSON de `ajustes.apariencia` al formato nuevo. Ocurre cuando alguien con `ajustes.sistema` guarda un cambio desde Ajustes, no conserva nada aparte y no pierde nada: los mismos colores y archivos, más el historial.

## Conversión en la base real (autorizada, 2026-12-08)

- **La conversión** al formato nuevo la hizo el primer guardado desde Ajustes: usuario 1, 23:16:32 UTC, cambio de tamaño del logo del menú, seguido de otros dos cambios de tamaño. Se verificó que la primera versión guardada en el historial es exactamente el valor anterior (versión 38): los mismos 3 colores y los mismos 3 archivos de logo.
- **Cambio del logo del menú expandido** (por el mismo camino que usa Ajustes, como usuario 1): pasó a «Logo oficial · Horizontal · Color», y la versión subió de 41 a 42.
  - El PNG anterior, «sobre círculo azul», quedó en el historial y se puede recuperar.
  - Los colores, los logos contraído y de comprobantes, y los tamaños elegidos no cambiaron.
- **Lo que no cambió:** los 3 archivos de `storage/app/private/marca` conservan sus nombres y sha256, y la clave `negocio` sigue igual. No se ejecutó ninguna migración.
- **Registro completo:** `docs/p02/conversion-apariencia-real.json` (valor previo a P02, valor antes y después, archivos con hash y verificaciones).
