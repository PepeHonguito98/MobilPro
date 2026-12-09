# R11 — Panel integral del simulador: decisiones

Fecha: 2026-12-07. Rama `fix/vite-lan-access`, HEAD `ce6593a`. Sin commits, sin migraciones y sin cambios en `.env`.

## Alcance

El Centro de simulación (`/panel/simulacion/centro`) pasa de una página larga con secciones numeradas a **nueve pestañas**. No se rehízo nada: cada pestaña monta los componentes que ya existían.

## Decisiones

1. **URL.** Se conserva `/panel/simulacion/centro`. La pestaña elegida viaja en `?pestana=`:
   - El servidor la valida contra `CorridasController::PESTANAS`. Un valor desconocido, vacío, en mayúsculas o en forma de arreglo vuelve a `general`.
   - El cliente la actualiza con `history.replaceState`, sin pedir la página de nuevo.
   - Al recargar se abre la misma pestaña.
2. **El panel flotante no cambia.** `GET /panel/simulacion` (JSON) y su consulta periódica siguen igual. El panel flotante ya enlazaba al Centro.
3. **Solo se monta la pestaña visible.** Un `switch` en `Centro.tsx` monta los componentes de la pestaña activa; las ocultas no consultan al servidor. Medido en el navegador: en 12 s solo se llamó a `/panel/simulacion` y `/panel/simulacion/personal`.
4. **Distribución de las pestañas:**

   | Pestaña | Componentes |
   |---|---|
   | Panel general | SeccionMotor, SeccionCorrida, SeccionesNegocio `estado` |
   | Empleados | SeccionEmpleados, SeccionNomina |
   | Clientes | SeccionesNegocio `clientes` |
   | Escenarios | SeccionesNegocio `escenarios` + `intervenciones` |
   | Tiempo | Reloj virtual (RelojSimulacion), **SeccionCalendario (nueva, solo lectura)**, SeccionesNegocio `intervenciones` |
   | Espectador | SeccionEspectador |
   | Estadísticas | SeccionInformes |
   | Historial | SeccionHistorial, SeccionEventos |
   | Puntos de control | SeccionPuntos |

   Las intervenciones aparecen en dos pestañas a propósito: son una acción sobre los escenarios y también sobre el tiempo (ausencias, emergencias programadas). `SeccionesNegocio` recibe `partes` para mostrar solo lo que corresponde.
5. **Calendario.** La pestaña Tiempo muestra, en solo lectura, la semana laboral, los feriados y los días especiales de la corrida activa. Se editan en el formulario de la corrida, como antes.
6. **Avisos globales.** El Centro avisa en cuatro casos:
   - simulación no disponible;
   - falta la base demo o sus tablas (`sin_demo` y `sin_migracion`, con try/catch en `hasTable`);
   - simulación inactiva para el usuario;
   - error de comunicación, con el botón «Reintentar ahora».
7. **Barra de estado.** Muestra motor, hora virtual, corrida y resultado. Cada celda lleva a su pestaña.
8. **Accesibilidad.** La barra de pestañas usa `tablist`/`tab`/`tabpanel`. Se recorre con las flechas, Inicio y Fin, y el foco queda visible.
9. **Títulos.** Se quitaron los números de los títulos («1. Motor» y similares): con pestañas ya no representan una secuencia.
10. **Entrada en el menú.** Se agregó «Centro de simulación» al bloque Administración, antes de «Reseteo de datos», con la capacidad `simulacion.usar`.
    - Antes solo se llegaba desde el panel flotante, que aparece únicamente con la simulación activa.
    - Quien tiene el permiso pero todavía no activó la simulación no tenía cómo llegar al Centro, que justamente le explica cómo activarla.
    - No se tocaron roles ni permisos.
11. **Celular.** Se corrigieron desbordes horizontales en la barra de estado, en el selector de corrida de Puntos y en los filtros de Estadísticas. Las nueve pestañas miden 390 px de ancho a 390 px.

## Fallas encontradas en la prueba visual y corregidas (sin migraciones)

1. **No se podía crear ningún escenario desde la interfaz (respuesta 422).**
   - `CatalogoEscenarios.php` repetía la clave `valor` en cada condición; la segunda, la etiqueta del campo numérico, pisaba la clave de la condición.
   - La interfaz mandaba el texto en lugar de la clave, y React mostraba 876 avisos de clave duplicada.
   - Se renombró la segunda a `campo_valor`, y `Negocio.tsx` la usa para la etiqueta y el placeholder.
2. **El motor se detenía con error en PostgreSQL.**
   - `simulacion_ciclos.operacion` es `varchar(30)` y `empleado.control_calidad.inicio` tiene 31 caracteres.
   - SQLite no controla el largo, por eso las pruebas no lo veían.
   - `EjecutorCiclo::recortar()` guarda el código recortado; el código completo sigue en el evento y en la respuesta.

## Matriz de rutas (41)

Todas exigen `can:simulacion.usar` y todas se usan desde la interfaz. Lo verifica `R11PanelSimuladorTest`.

| Método | URI | Nombre | Pestaña / lugar |
|---|---|---|---|
| PUT | panel/ajustes/simulacion | panel.ajustes.simulacion | Preferencias (interruptor) |
| GET | panel/simulacion | panel.simulacion.estado | Panel flotante y barra de estado |
| GET | panel/simulacion/centro | panel.simulacion.centro | Centro |
| POST | panel/simulacion/control | panel.simulacion.control | General (motor) |
| GET | panel/simulacion/reinicio | panel.simulacion.reinicio | General (reinicio) |
| GET | panel/simulacion/eventos | panel.simulacion.eventos | Historial |
| POST | panel/simulacion/reloj | panel.simulacion.reloj | Tiempo |
| GET | panel/simulacion/corridas | panel.simulacion.corridas | General / Historial |
| GET | panel/simulacion/corridas/formulario | panel.simulacion.corridas.formulario | General |
| GET | panel/simulacion/corridas/comparar | panel.simulacion.corridas.comparar | Historial |
| POST | panel/simulacion/corridas | panel.simulacion.corridas.store | General |
| GET | panel/simulacion/corridas/{corrida} | panel.simulacion.corridas.show | Historial |
| POST | panel/simulacion/corridas/{corrida}/accion | panel.simulacion.corridas.accion | General |
| POST | panel/simulacion/puntos | panel.simulacion.puntos.store | Puntos |
| GET | panel/simulacion/puntos/comparar | panel.simulacion.puntos.comparar | Puntos |
| GET | panel/simulacion/puntos/{punto}/verificar | panel.simulacion.puntos.verificar | Puntos |
| POST | panel/simulacion/puntos/{punto}/recuperar | panel.simulacion.puntos.recuperar | Puntos |
| GET | panel/simulacion/personal | panel.simulacion.personal | Empleados |
| PUT | panel/simulacion/personal | panel.simulacion.personal.configurar | Empleados |
| POST | panel/simulacion/personal/accion | panel.simulacion.personal.accion | Empleados |
| GET | panel/simulacion/nomina | panel.simulacion.nomina | Empleados |
| POST | panel/simulacion/empleados | panel.simulacion.empleados.store | Empleados |
| GET | panel/simulacion/empleados/{empleado} | panel.simulacion.empleados.show | Empleados |
| PUT | panel/simulacion/empleados/{empleado} | panel.simulacion.empleados.update | Empleados |
| POST | panel/simulacion/empleados/{empleado}/estado | panel.simulacion.empleados.estado | Empleados |
| GET | panel/simulacion/negocio | panel.simulacion.negocio | General / Clientes / Escenarios / Tiempo |
| GET | panel/simulacion/clientes | panel.simulacion.clientes | Clientes |
| POST | panel/simulacion/clientes | panel.simulacion.clientes.store | Clientes |
| GET | panel/simulacion/clientes/{cliente} | panel.simulacion.clientes.show | Clientes |
| PUT | panel/simulacion/clientes/{cliente} | panel.simulacion.clientes.update | Clientes |
| PUT | panel/simulacion/perfiles | panel.simulacion.perfiles | Clientes |
| POST | panel/simulacion/escenarios | panel.simulacion.escenarios.store | Escenarios |
| PUT | panel/simulacion/escenarios/{escenario} | panel.simulacion.escenarios.update | Escenarios |
| POST | panel/simulacion/escenarios/{escenario}/estado | panel.simulacion.escenarios.estado | Escenarios |
| POST | panel/simulacion/intervenciones | panel.simulacion.intervenciones.store | Escenarios / Tiempo |
| POST | panel/simulacion/intervenciones/{intervencion}/cancelar | panel.simulacion.intervenciones.cancelar | Escenarios / Tiempo |
| GET | panel/simulacion/informes | panel.simulacion.informes | Estadísticas |
| GET | panel/simulacion/espectador | panel.simulacion.espectador | Espectador |
| GET | panel/simulacion/espectador/historial | panel.simulacion.espectador.historial | Espectador |
| GET | panel/simulacion/espectador/empleados/{empleado} | panel.simulacion.espectador.empleado | Espectador |
| GET | panel/simulacion/espectador/actividades/{tarea} | panel.simulacion.espectador.actividad | Espectador |

## Archivos

- Modificados:
  - `app/Http/Controllers/Panel/Simulacion/CorridasController.php`
  - `app/Support/Simulacion/Escenarios/CatalogoEscenarios.php`
  - `app/Support/Simulacion/Motor/EjecutorCiclo.php`
  - `resources/js/pages/Simulacion/Centro.tsx`
  - `resources/js/components/simulacion/{Negocio,Personal,Informes,Espectador}.tsx`
  - `resources/js/layouts/admin/navigation.tsx`
- Nuevo: `tests/Feature/R11PanelSimuladorTest.php` (12 pruebas).

## Validación

- `R11PanelSimuladorTest`: 12/12.
- Suite completa (`php -d memory_limit=1G vendor/bin/pest`): 699/703. Las 4 fallas ya existían antes de R11:
  - `Budgets/DashboardTest` ×2: ruta heredada de CashTrackr que devuelve 404.
  - `ReseteoDatosTest` ×2: `.env` tiene `RESETEO_PERMITIR_BASE_REAL=true`.
- `npx tsc --noEmit`: sin errores.
- `npm run build` con `RAYON_NUM_THREADS=1`: correcto.
- Prueba visual en el navegador (agent-browser) sobre **copias** de PostgreSQL (`mobilpro_r11` y `mobilpro_demo_r11`), con un servidor de prueba protegido:
  - Se probaron las 9 pestañas, con una operación real en cada una.
  - Consola sin errores.
  - Las capturas quedaron en el scratchpad de la sesión.
- Huella de solo lectura de la base real `mobilpro`, antes y después: idéntica (88 tablas, `e68191eef719c8948a29a2984b620526`).

## Copias descartables (conservadas; el dueño decide si se borran)

`mobilpro_r11`, `mobilpro_demo_r11`, `mobilpro_demo_r12base`, `mobilpro_demo_r12comb`, `mobilpro_demo_r12cli`.

## Pendientes observados (no se hicieron)

- El Centro no avisa cuando ningún empleado tiene la capacidad «atención»: las cotizaciones vencen sin que nadie las atienda.
- La comparación de puntos de control intercala columnas en pantallas angostas (detalle menor).
- Aviso de PHP 8.5 en `Permisos.php:196` por usar `null` como índice de arreglo.
