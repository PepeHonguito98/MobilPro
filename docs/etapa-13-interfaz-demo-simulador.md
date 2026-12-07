# Etapa 13 — Interfaz, acceso al dispositivo, datos demo, simulador y personalización

## Resumen

| Tema | Dónde |
|---|---|
| Secciones plegables compartidas | `resources/js/components/ui/Seccion.tsx` |
| Acceso al dispositivo (PIN / patrón / contraseña) | `components/ordenes/AccesoDispositivo.tsx`, `PatronDesbloqueo.tsx`, `CredencialOrden.tsx`; backend `app/Support/Ordenes/CredencialesEquipo.php`, `OrdenCredencialController` |
| Tipos de trabajo | tabla `tipos_trabajo` + pivote `orden_tipo_trabajo`; `components/ordenes/TiposTrabajo.tsx`; Ajustes |
| Panel de órdenes | `pages/Ordenes/Index.tsx` (4 indicadores: `OrdenReparacion::GRUPOS`) |
| Base demo y simulador | `app/Support/Demo/*`, `app/Support/Simulacion/Simulador.php`, middleware `AplicarModoSimulacion`, `components/simulacion/PanelSimulacion.tsx` |
| Logos y colores | `app/Support/Ajustes/Apariencia.php`, `resources/js/lib/tema.ts`, `pages/Ajustes/Index.tsx` |
| Menú lateral | `layouts/admin/Sidebar.tsx`, `navigation.tsx` (grupo Ajustes); se quitó «Suscribirse a PRO» de `UserMenu.tsx` |

## Formularios

- `Seccion`: título, flecha, indicador de estado (resumen), animación corta (grid-rows), el contenido no se desmonta (los datos se conservan al plegar), lo obligatorio no se puede plegar, y una sección con errores se abre sola.
- Aplicado en: alta de orden, clientes, inventario, equipos, venta (cliente), perfil, contraseña, Ajustes y Preferencias.
- Valores predeterminados: fecha y hora de ingreso actuales, «No probado» en el checklist y en «¿Enciende?», «No proporcionado» en el acceso, país Argentina en el cliente (solo se envía si se carga otro dato fiscal), cantidad 1 en ventas y accesorios, WhatsApp como tipo de contacto. Nunca se inventan datos personales, precios, stock ni resultados.

## Acceso al dispositivo — seguridad

- El dato se guarda en `orden_credenciales.valor` con cifrado reversible (cast `encrypted`, AES-256 con APP_KEY) y nunca en columnas de la orden. El patrón se guarda como secuencia de puntos (`1-5-9-6`), no como imagen.
- Hace falta el consentimiento del cliente. Al guardar se muestra la advertencia.
- Ver el dato exige el permiso `ver_credenciales` **y** la contraseña del usuario (vale 15 minutos). La respuesta es JSON sin caché y nunca va en las props de la página. Cada intento (también los rechazados) queda en `orden_credencial_accesos`.
- No aparece en comprobantes, logs, old input (`dontFlash`), DevTools de Inertia ni en la base demo.
- Se borra solo al entregar, cancelar o cerrar sin reparación, y se puede borrar a mano antes.
- **APP_KEY:** es la llave de las credenciales cifradas.
  - Vive solo en `.env`, que está fuera de Git, y no se comparte.
  - Si se cambia, las credenciales guardadas no se pueden leer. Para rotarla sin perderlas, poné la llave anterior en `APP_PREVIOUS_KEYS` (separadas por comas) hasta que esas órdenes se cierren.
  - Un respaldo `pg_dump` guarda las credenciales cifradas: quien tenga el respaldo **y** la APP_KEY puede leerlas. Guardá los respaldos y el `.env` por separado.
- Registrar y eliminar una credencial puede hacerlo cualquier usuario con sesión: lo necesitan recepción y el taller, y la acción queda registrada. Verla exige el permiso.
- La lista de usuarios y permisos de Ajustes solo la recibe quien tiene `administrar`.

## Páginas de error

`resources/views/errors/layout.blade.php` con las páginas 403, 404, 419, 429, 500 y 503.
- Tienen la identidad de MobilPro, sin CashTrackr ni «Suscribirse a PRO».
- No consultan la base ni la sesión, así que funcionan aunque la base esté caída. Si hay colores personalizados, los aplican.

## Seeders de demostración

`ClientesYOrdenesDemoSeeder` (etapa 12) y `DemoOperativaSeeder` se niegan en producción y fuera de la base demo, y en ese caso no escriben nada. `demo:retirar` sigue trabajando sobre la base real, solo para limpiar restos de instalaciones anteriores a esta etapa.

## Base de demostración y simulación

- Es una base aparte (`mobilpro_demo`, conexión `demo`). La real solo se lee.
- El modo simulación es por usuario (Preferencias). Mientras está activo, las pantallas del panel de ese usuario leen y escriben en la demo. Ajustes y Preferencias muestran siempre lo real.
- Los actores (Administración, Técnico 1 y 2, Vendedor 1, Recepción) existen solo en la demo, con ids desde 1.000.001 y sin contraseña utilizable.
- Numeración propia: `OR-DEMO-AAAA-…`, `V-DEMO-AAAA-…`.

```
php artisan demo:preparar     # crea/migra la base demo y copia datos de referencia
php artisan demo:cargar       # 100 clientes, 20 órdenes, 20 ventas (idempotente)
php artisan demo:verificar    # compara real vs demo
php artisan demo:eliminar --confirmar   # borra la base demo entera
```

Los comandos se niegan a correr en producción y nunca hacen `migrate:fresh` ni `truncate` sobre la base real.

## Permisos

Tabla `usuario_permisos`: `ver_credenciales` y `administrar`. La migración se los dio a los usuarios que ya existían. Nadie puede quitarse a sí mismo `administrar`.

## Migraciones

`2026_12_04_100000` a `2026_12_04_100300`. Solo crean tablas nuevas; no modifican tablas existentes.

## Pruebas

- `tests/Feature/Etapa13DemoTest.php` y `tests/Feature/Etapa13OrdenesAjustesTest.php`.
- Pruebas visuales con Chrome headless (escritorio 1440×900 y móvil 390×844 táctil) sobre una copia descartable de la base.
