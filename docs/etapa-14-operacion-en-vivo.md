# Etapa 14 — Operación en vivo, simulación, presencia y navegación

## Resumen

- **Simulador**: Iniciar, Pausar, Reanudar, Reiniciar y velocidades ×1, ×2 y ×4. Tiene cuatro escenarios: Jornada completa, Taller, Mostrador y Reparación de principio a fin. Usa los mismos servicios que las pantallas y trabaja solo en la base demo.
- **Usuarios conectados**: presencia real por latido HTTP. No hace falta infraestructura nueva (ni websockets ni colas).
- **Centro de operaciones** (`/panel/operaciones`, botón «En vivo» del encabezado): usuarios conectados, actores de la simulación y actividad en vivo con niveles, filtros, historial, avisos de lectura y enlaces.
- **Menú izquierdo** reorganizado: Inicio, Acciones rápidas, Gestión, Inventario y Análisis, más un bloque inferior de Administración.
- **Inventario unificado**: pestañas Módulos y Equipos a la venta. En modo simulación muestra fotos ilustrativas.
- **Filtros plegables**: un componente común en todos los listados.
- **Análisis e informes** (`/panel/analisis`): ventas, órdenes, módulos usados y stock.
- **Roles informativos** por usuario (Administración, Recepción, Técnico, Ventas), en Ajustes.
- **Correcciones**: la IP de Vite sale de una variable de entorno, los ids no numéricos devuelven 404 y se auditaron los permisos de credenciales.

## Tablas nuevas

Las crea la migración `2026_12_04_200000`; no modifica tablas existentes.

| Tabla | Base | Contenido |
|---|---|---|
| `usuario_roles` | real | Rol informativo de cada usuario. Los permisos siguen en `usuario_permisos`. |
| `usuario_presencias` | real | Una fila por pestaña abierta: pantalla (nombre de ruta, nunca la URL), último latido, último uso, cierre. La sesión se guarda como hash SHA-256. |
| `actividades` | real y demo | Eventos relevantes y alertas. La columna `clave` es única y evita alertas duplicadas mientras siguen vigentes. `simulada` marca lo que generó el simulador. |
| `actividad_lecturas` | real y demo | Alertas que cada usuario marcó como leídas. |

La migración `2026_12_04_200100` cambia `simulacion_estado.ultimo_paso_at` a milisegundos. Esa tabla solo se usa en la demo y en la base real está vacía. Antes, con la hora redondeada al segundo, el control de velocidad podía dejar pasar dos pasos seguidos a ×4.

## Presencia

El latido está en `resources/js/lib/presencia.ts`, lo recibe `PresenciaController` y la lógica vive en `app/Support/Actividad/Presencia.php`.

- **Frecuencia del latido**: cada 20 s con la pestaña visible y cada 55 s oculta. También late enseguida al cambiar de pantalla o al volver a la pestaña.
- **Qué envía**: la ruta, el id de la pestaña (en `sessionStorage`) y cuánto hace que se usó el teclado, el mouse o la pantalla táctil. Nunca qué se escribió.
- **Estados**:
  - *conectado*: hay latido en los últimos 120 s y hubo uso en los últimos 5 min.
  - *inactivo*: hay latido pero no hubo uso en los últimos 5 min.
  - *desconectado*: no hay latido en 120 s, la pestaña se cerró (aviso `pagehide`) o se cerró la sesión.
- **Varias pestañas** cuentan como una sola persona. Se informa la pestaña más reciente y la cantidad.
- **Sesión vencida por inactividad** (más que `SESSION_LIFETIME`): el latido devuelve 401, cierra la sesión y lleva al login. El latido no mantiene viva una sesión que nadie usa.
- **Usuarios registrados frente a conectados**: el panel lista solo a quienes tienen presencia en las últimas 24 h. Los desconectados aparecen aparte y plegados.

## Actividad y alertas

Se registra desde los servicios, dentro de sus transacciones. Cubre las pantallas y el simulador por igual.

| Módulo | Eventos |
|---|---|
| Sesión | inicio y cierre de sesión (solo administración) |
| Órdenes | orden creada, cambio de estado, cotización aprobada o rechazada, pago, entrega |
| Ventas | venta registrada, anulada, devolución, pago |
| Inventario | ingreso de mercadería, ajuste manual, uso en reparación |
| Clientes | cliente nuevo |
| Sistema | errores 500 del panel, operación rechazada por el simulador |

- **Alertas**: «sin stock», «stock bajo», «cotización pendiente», «listo para retirar» y «repuesto pendiente». Cada una tiene una `clave`: mientras sigue vigente no se repite, y se resuelve sola cuando la situación vuelve a la normalidad.
- **Niveles**: Información, Comercial, Atención requerida, Advertencia y Error.
- **Qué no se registra**: clics ni búsquedas.
- **Privacidad**: los eventos de sesión y de errores solo los ve quien tiene el permiso «administrar». Ningún evento incluye contraseñas ni credenciales de equipos.
- **Eventos de la demo**: van marcados **DEMO** y quedan en la base demo.

## Simulador

- **Velocidad**: ×1, ×2 y ×4 cambian el intervalo real entre pasos (5 s, 2,5 s y 1,25 s). El servidor rechaza pasos más seguidos de lo que permite la velocidad, así que dos pestañas abiertas no duplican pasos.
- **Operaciones**: cada paso usa `RegistroOrden`, `FlujoOrden`, `Cotizaciones`, `TallerOrden` y `RegistroVentas`, igual que las pantallas.
- **Controles de coherencia**:
  - el stock nunca queda negativo;
  - un equipo se vende solo si tiene stock y precio;
  - los pagos no superan el total.
- **Reiniciar**: vacía las tablas de la demo (`TRUNCATE`), vuelve a copiar los datos de referencia desde la base real, que solo se lee, y recarga 100 clientes, 20 órdenes y 20 ventas. Conserva el escenario y la velocidad. En las pruebas tardó unos 3 s.

## Menú izquierdo

Orden de los grupos:
- **INICIO**: Inicio.
- **ACCIONES RÁPIDAS**: Nueva venta, Nueva orden, Nuevo cliente.
- **GESTIÓN**: Órdenes de reparación, Clientes.
- **INVENTARIO**: Módulos, Equipos a la venta.
- **ANÁLISIS**: Análisis e informes.

Abajo está el bloque **Administración**: Ventas (historial), Catálogo de dispositivos, Proveedores y Ajustes (Mi perfil, Cambiar contraseña, Preferencias y Ajustes).

Las rutas y los permisos no cambiaron. El Centro de operaciones se abre con el botón «En vivo» del encabezado, que muestra cuántas personas están conectadas y cuántas alertas hay sin leer.

## Fotos ilustrativas de la demo

- **Lista**: `database/data/etapa-14/fotos-demo.json` tiene 19 fotos de Wikimedia Commons, con autor y licencia verificados con la API de Commons el 4/12/2026. Son 13 de equipos (Samsung, Motorola, Redmi, Xiaomi, Apple y Huawei) y 6 genéricas de módulos (despiece, reparación y pantallas rotas).
- **Licencias**: CC BY-SA 4.0, CC BY-SA 2.0, CC BY 2.0 y CC0.
- **Descarga**: `php artisan demo:fotos` baja miniaturas de 480 px (en total ocupan unos 1,2 MB) a `storage/app/private/demo-fotos`. Esa carpeta no va a Git.
- **Cuándo se muestran**: solo con el modo simulación activo y con la etiqueta «IMAGEN ILUSTRATIVA» y el crédito del autor. La base real nunca guarda ni muestra fotos ficticias.
- **Cómo se sirven**: la ruta `panel.fotos-demo` entrega solo archivos que figuran en la lista.

## Filtros plegables

Se usa el componente `resources/js/components/ui/Filtros.tsx`.
- Arranca cerrado y muestra cuántos filtros hay aplicados.
- Tiene «Limpiar» y «Listo».
- Cuando está cerrado, el contenido queda `inert`.
- El buscador sigue siempre visible.

**Dónde se aplicó**: Ventas, Clientes, ficha de cliente (cuenta corriente), Órdenes, Módulos, Equipos, Catálogo de dispositivos, Centro de operaciones y Análisis (período).

**Dónde no se aplicó**: los campos de formularios necesarios para operar (alta de orden, venta y cliente). Esos formularios ya tienen secciones plegables desde la etapa 13.

## Correcciones

### A. IP de Vite

`vite.config.ts` toma `VITE_HMR_HOST` del entorno. Si no está, usa la primera IPv4 privada de la máquina, y si no hay, `localhost`. La variable está documentada en `.env.example`. El `.env` no se modificó.

### B. `/panel/clientes/abc` devolvía 500

PostgreSQL rechazaba el texto como id (error 22P02). Ahora los parámetros numéricos de las rutas del panel solo aceptan dígitos (`AppServiceProvider::parametrosNumericos`) y devuelven 404. Hay un test de regresión en `tests/Feature/Etapa14Test.php`.

### C. Auditoría de credenciales de equipos

Controlador: `OrdenCredencialController`.

| Acción | Quién | Control |
|---|---|---|
| Registrar | cualquier usuario con sesión iniciada y verificada | exige el consentimiento del cliente; queda cifrada y registrada |
| Ver | solo con el permiso `ver_credenciales` y la contraseña reconfirmada (vale unos minutos) | máximo 10 intentos por minuto; respuestas sin caché; cada intento, aceptado o rechazado, queda registrado |
| Eliminar | cualquier usuario con sesión iniciada y verificada | queda registrado |

**Conclusión**: no hizo falta cambiar nada. Recepción y taller pueden registrar, que es lo que necesitan. Ver la credencial sigue restringido. Si se quisiera limitar quién elimina, habría que agregar un permiso nuevo; queda como decisión pendiente.
