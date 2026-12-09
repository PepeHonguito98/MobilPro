<!-- Extraído textualmente de la transcripción f4252be5 (sesión anterior). Informe de auditoría entregado por Claude (2026-12-06 01:31 UTC). Sección H = plan R0–R11 que el usuario aprobó. Describe el estado ANTES de R0; no es el estado actual. -->

# Auditoría del simulador de MobilPro

No modifiqué código, migraciones, bases, commits ni push. Todo lo que ejecuté fue de solo lectura o corrió sobre SQLite en memoria. El único archivo que creé es el script de prueba, fuera del proyecto: `C:\Users\Usuario\AppData\Local\Temp\claude\s\370174929924\scratchpad\sonda.php`.

## A. Diagnóstico general

Tu impresión es correcta: el simulador **prácticamente no cambió** desde las etapas 13 y 14. Los archivos del simulador tuvieron una sola modificación posterior, el 05/12 entre las 20:17 y las 20:21, y corresponde a la etapa 21 (reinicio con confirmación). **No encontré código de S1 a S10.** El simulador completo son 3 archivos: [Simulador.php](app/Support/Simulacion/Simulador.php) (557 líneas), [SimulacionController.php](app/Http/Controllers/Panel/Simulacion/SimulacionController.php) (86 líneas) y [PanelSimulacion.tsx](resources/js/components/simulacion/PanelSimulacion.tsx) (484 líneas). Usa 2 tablas.

**Qué existe hoy:**
- **Generador de operaciones.** En cada paso elige al azar uno de 6 tipos de acción: recepción, avanzar el taller, venta, ingreso de mercadería, ajuste de stock o seguimiento. Lo ejecuta con los servicios reales de la aplicación sobre `mobilpro_demo`.
- **5 personajes fijos:** Administración, Técnico 1, Técnico 2, Vendedor 1 y Recepción. No tienen configuración ni comportamiento propio: en cada paso se elige uno al azar según el rol.
- **Panel lateral flotante** con una lista de eventos de texto, Iniciar/Pausar, 4 escenarios fijos, velocidades ×1, ×2 y ×4, y reiniciar.
- **Modo simulación por usuario.** Cambia la base a la demo, y ese aislamiento sí funciona bien.

**Clasificación (punto 13): es tipo A, con una parte de B.** Es un generador de datos que pasa por las reglas reales del negocio: no inserta filas directamente, sino que crea órdenes y ventas válidas. No es un simulador de procesos, porque no tiene tiempo, recursos, colas ni capacidad. No es C ni D: no hay usuarios virtuales que usen la interfaz.

**Tres defectos de fondo:**
1. **El reloj simulado es solo visual.** Las operaciones se fechan con la hora real.
2. **La simulación avanza solo con una pestaña abierta.** Es el navegador el que pide los pasos cada pocos segundos. No hay un proceso en el servidor, y si la pestaña queda oculta, se frena.
3. **Las velocidades no aceleran el tiempo simulado.** Solo acortan el intervalo entre pedidos del navegador.

## B. Matriz de cumplimiento

**Cómo leer la matriz:**
- "Qué debería hacer" es el requisito tal como lo escribiste, así que no lo repito en cada fila.
- **Columna Prueba:** T = test automático, S = el script de prueba, Q = consulta de solo lectura a PostgreSQL, C = solo inspección de código.
- **Códigos de evidencia:**
  - **E1:** [Simulador.php:50-71](app/Support/Simulacion/Simulador.php#L50-L71). 4 escenarios fijos que solo cambian las probabilidades de cada tipo de acción, y velocidades `[1,2,4]`.
  - **E2:** [Simulador.php:159-165](app/Support/Simulacion/Simulador.php#L159-L165). El reloj suma entre 3 y 9 minutos por paso, de 9 a 19 h, todos los días. Las operaciones usan `Carbon::now()` y `now()` (líneas 227, 229, 316 y 342).
  - **E3:** [PanelSimulacion.tsx:186-210](resources/js/components/simulacion/PanelSimulacion.tsx#L186-L210). Los pasos los dispara un temporizador del navegador. No existe la carpeta `app/Jobs`, y [routes/console.php](routes/console.php) solo programa la tarea de contabilidad.
  - **E4:** [SimulacionController.php:39](app/Http/Controllers/Panel/Simulacion/SimulacionController.php#L39). Las únicas acciones son iniciar, pausar, reanudar, reiniciar, velocidad y escenario.
  - **E5:** [PreparadorDemo.php:52-58](app/Support/Demo/PreparadorDemo.php#L52-L58) define los 5 actores fijos, y [Simulador.php:495-504](app/Support/Simulacion/Simulador.php#L495-L504) elige uno al azar por rol.
  - **E6:** las únicas tablas son `simulacion_estado` (1 fila) y `simulacion_eventos`. No hay tablas de empleados, clientes virtuales, escenarios, sesiones, corridas ni puntos de control.
  - **E7:** [CentroOperaciones.php:111-131](app/Support/Actividad/CentroOperaciones.php#L111-L131) muestra solo la última acción de cada actor.
  - **E8:** [AplicarModoSimulacion.php](app/Http/Middleware/AplicarModoSimulacion.php) pasa a la demo todo `/panel/*`, salvo Ajustes, Marca y Usuarios.

### 3. Simulación global

En esta tabla, "Manual en demo" quiere decir: con el modo simulación activado, operar a mano desde la interfaz normal.

| # | Módulo | Estado | Qué hace hoy | Prueba | Qué falta |
|---|---|---|---|---|---|
| 3.1 | Paneles (Inicio) | PARCIAL | Lee la demo (E8) y se recarga solo cada 8 s en los listados | C | Las fechas reales hacen que los indicadores por período no reflejen el tiempo simulado |
| 3.2 | Clientes | PARCIAL | Muestra la demo. El simulador crea clientes nuevos sin perfil y carga la cuenta corriente al aprobar | T (lista y ficha en demo) | Perfiles y comportamiento (ver sección 5) |
| 3.3 | Órdenes | PARCIAL | Flujo completo recepción → entrega con servicios reales | T, Q (170 órdenes en demo) | Tiempos simulados, cronómetro, garantías y reclamos |
| 3.4 | Ventas | PARCIAL | Ventas con stock, pagos y cuenta corriente | T, S | Devoluciones, nunca simuladas |
| 3.5 | Inventario | PARCIAL | Consumo de módulos, ingreso de mercadería y ajustes | T, S | Faltantes reales: el reabastecimiento es automático y sin costo |
| 3.6 | Equipos | PARCIAL | El 25 % de las ventas incluye un equipo | C | Ingreso y compra de equipos |
| 3.7 | Proveedores | NO IMPLEMENTADO | El nombre del proveedor aparece solo como texto del ingreso. `proveedor_movimientos` = 0 | Q | Todo |
| 3.8 | Compras | NO IMPLEMENTADO | El "ingreso de mercadería" es un movimiento de stock sin costo, factura ni pago | C, Q | Todo |
| 3.9 | Caja | PARCIAL | Se generan movimientos por cobros de ventas y entregas | S (caja +1 por venta), Q (264 movimientos) | Gastos, retiros, cierres, falta de efectivo |
| 3.10 | Finanzas (gastos y costos) | NO IMPLEMENTADO | `gastos` = 0 en la demo | Q | Todo |
| 3.11 | Contabilidad | PARCIAL | Se generan asientos de lo simulado al sincronizar | S (0 → 188 asientos), T (etapa 21.5) | Fechas contables simuladas |
| 3.12 | Análisis | PARCIAL | Lee la demo | C | Mismo problema de fechas |
| 3.13 | Rendimiento | PARCIAL | Cuenta órdenes por técnico | C, Q | `orden_tiempos` = 0 en la demo, así que no hay horas trabajadas |
| 3.14 | Tiempos (cronómetro) | NO IMPLEMENTADO | El simulador nunca usa el cronómetro | Q | Todo |
| 3.15 | Actividad de usuarios | PARCIAL | La actividad queda marcada como simulada y hay filtro "Solo el simulador" (E7) | T, Q (1537 actividades simuladas) | Una sesión por actor |
| 3.16 | Ajustes, Usuarios, Pactadas | NO IMPLEMENTADO | Ajustes y Usuarios son siempre los reales, por diseño. El simulador no toca Pactadas | C | Ajustes propios de la simulación |
| 3.17 | Los datos cambian al activar | COMPLETO | Cambio de base por usuario | T | — |
| 3.18 | Crear registros manualmente | COMPLETO en ventas, NO VERIFICADO en el resto | Por código, todo `/panel` pasa a la demo | T, S en ventas | Probar en el navegador |
| 3.19 | Modificar registros | NO VERIFICADO | Debería funcionar según el código (E8) | C | Probar |
| 3.20 | Operaciones completas | PARCIAL | Venta y reparación, sí. Compra, gasto y nómina, no | S | Las que no existen |
| 3.21 | Afectan los indicadores | PARCIAL | Sí, pero fechados con la hora real | S, Q | Reloj simulado |
| 3.22 | Movimientos relacionados | COMPLETO en ventas | Una venta impacta stock, caja, movimiento de stock, actividad y asientos | S | — |
| 3.23 | Historial | PARCIAL | 60 eventos en el panel y registro de actividad | C | Historial por corrida |
| 3.24 | Conservar contexto entre módulos | COMPLETO | Preferencia del usuario y cambio de base en cada pedido | T | — |
| 3.25 | Prueba fundamental (crear en un módulo, verlo en otro) | PARCIAL | Una venta desde el servicio aparece en stock, caja, actividad y contabilidad | S | Hacerla por la interfaz: no usé el navegador |

### 4. Empleados virtuales

| # | Requisito | Estado | Qué hace hoy | Prueba | Qué falta |
|---|---|---|---|---|---|
| 4.1 | Crear empleados | NO IMPLEMENTADO | 5 actores fijos (E5) | C, Q | Todo |
| 4.2 | Cantidad configurable | NO IMPLEMENTADO | Fija en 5 | C | Todo |
| 4.3 | Nombre y apellido | NO IMPLEMENTADO | Nombres fijos ("Técnico 1") | C | Todo |
| 4.4 | Rol | PARCIAL | Rol fijo en código, solo para elegir al azar | C | Que sea configurable |
| 4.5 | Permisos | NO IMPLEMENTADO | Llama a los servicios directamente, sin controladores ni comprobación de permisos | C | Todo |
| 4.6 | Especialidad | NO IMPLEMENTADO | — | C | Todo |
| 4.7 | Horarios | NO IMPLEMENTADO | Horario global fijo de 9 a 19 | C | Todo |
| 4.8 | Días laborales | NO IMPLEMENTADO | Trabajan también los domingos | S | Todo |
| 4.9–4.15 | Productividad, velocidad, experiencia, autonomía, probabilidad de error, comportamientos, objetivos | NO IMPLEMENTADO (cada uno) | Ningún campo existe. El código es el mismo para todos | C | Todo |
| 4.16 | Identidad individual | PARCIAL | Cada actor es un usuario de la demo y las operaciones quedan a su nombre | Q | Perfil y estado propios |
| 4.17 | Sesión simulada | NO IMPLEMENTADO | — | C | Todo |
| 4.18 | Usa sus permisos | NO IMPLEMENTADO | Ver 4.5 | C | Todo |
| 4.19 | Navega por MobilPro | NO IMPLEMENTADO | No hay navegación. Se llama a funciones del servidor | C | Todo |
| 4.20 | Operaciones reales del negocio | COMPLETO | Usa `RegistroOrden`, `FlujoOrden`, `RegistroVentas`, etc. | T, S | — |
| 4.21 | Tomar órdenes | PARCIAL | El técnico se asigna al azar en la recepción y no decide | C | Decisión propia según su carga |
| 4.22 | Completar reparaciones | COMPLETO (guion fijo) | Diagnóstico → cotización → reparación → control de calidad | T | Que dependa del empleado |
| 4.23 | Registrar ventas | COMPLETO (guion fijo) | Solo Vendedor 1 | T, S | — |
| 4.24 | Cometer errores | NO IMPLEMENTADO | Solo registra los rechazos de las reglas del negocio | C | Errores provocados |
| 4.25 | Ausentarse | NO IMPLEMENTADO | — | C | Todo |
| 4.26 | Actividad visible | PARCIAL | Eventos de texto y actividad | T | Ver sección 6 |
| 4.27–4.34 | Sueldos, pago por hora, pago por jornada, comisiones, bonificaciones, horas extra, ausencias, costo por empleado | NO IMPLEMENTADO (cada uno) | No existe ninguna tabla ni cálculo | C, Q | Todo |
| 4.35 | Prueba fundamental (2 técnicos distintos) | NO IMPLEMENTADO | No se puede configurar nada. En la prueba, Técnico 1 y Técnico 2 dieron 41/8 y 45/10 (órdenes/entregadas): es ruido del azar con el mismo código | S | Todo |

### 5. Clientes virtuales

| # | Requisito | Estado | Qué hace hoy | Prueba | Qué falta |
|---|---|---|---|---|---|
| 5.1 | Crear clientes | PARCIAL | Se crean solos, con nombre generado ([Simulador.php:507-517](app/Support/Simulacion/Simulador.php#L507-L517)) | Q (176) | Configurarlos |
| 5.2 | Configurar cantidad | NO IMPLEMENTADO | — | C | Todo |
| 5.3 | Asignar nombres | NO IMPLEMENTADO | — | C | Todo |
| 5.4–5.13 | Perfiles, presupuesto, paciencia, sensibilidad al precio, frecuencia, preferencias, historial como perfil, probabilidad de compra, de reclamo y de regreso | NO IMPLEMENTADO (cada uno) | Solo hay probabilidades fijas en el código: 85 % aprueba, 60–85 % es cliente existente | C | Todo |
| 5.14 | Consultar productos | NO IMPLEMENTADO | — | C | Todo |
| 5.15 | Solicitar presupuesto | NO IMPLEMENTADO | La orden la crea "Recepción", no el cliente | C | Todo |
| 5.16 | Dejar equipos | PARCIAL | Como parte de la recepción simulada | T | Iniciativa del cliente |
| 5.17 | Autorizar presupuestos | PARCIAL | 85 % fijo | T | Según presupuesto y precio |
| 5.18 | Rechazar presupuestos | PARCIAL | 15 % fijo (14 rechazos en la demo) | Q | Según su perfil |
| 5.19 | Comprar | PARCIAL | Venta al azar | T | Decisión propia |
| 5.20 | Pagar | PARCIAL | Paga todo, o el 50 % a cuenta en el 25 % de los casos | C | Deuda y mora |
| 5.21 | Reclamar | NO IMPLEMENTADO | **MobilPro no tiene módulo de reclamos** | C | El módulo y la simulación |
| 5.22 | Solicitar garantías | NO IMPLEMENTADO | Se guardan 30 días de garantía al entregar, pero no existe el reclamo por garantía | C | El módulo y la simulación |
| 5.23 | Regresar | PARCIAL | Se vuelve a elegir un cliente existente al azar | C | Que regrese por su comportamiento |
| 5.24 | Prueba fundamental | PARCIAL | El escenario "reparación de punta a punta" lleva una orden de un cliente al azar hasta la entrega | T | Un cliente ficticio con perfil propio |

### 6. Modo espectador

| # | Requisito | Estado | Qué hace hoy | Prueba | Qué falta |
|---|---|---|---|---|---|
| 6.1 | Seleccionar un usuario | NO IMPLEMENTADO | — | C | Todo |
| 6.2 | Abrir su sesión | NO IMPLEMENTADO | — | C | Todo |
| 6.3 | Ver su pantalla | NO IMPLEMENTADO | — | C | Todo |
| 6.4 | Ver sus clics | NO IMPLEMENTADO | — | C | Todo |
| 6.5 | Botones presionados | NO IMPLEMENTADO | — | C | Todo |
| 6.6 | Formularios | NO IMPLEMENTADO | — | C | Todo |
| 6.7 | Navegación | NO IMPLEMENTADO | — | C | Todo |
| 6.8 | Operaciones | PARCIAL | Lista de texto: "Técnico 1 · Registró el diagnóstico" | C | Recorrido por la interfaz |
| 6.9 | Errores | PARCIAL | Muestra "El sistema rechazó una operación" | C | — |
| 6.10 | Tiempos de ejecución | NO IMPLEMENTADO | — | C | Todo |
| 6.11 | Pausar | PARCIAL | Pausa la simulación entera, no una sesión | T | — |
| 6.12 | Reanudar | PARCIAL | Ídem | T | — |
| 6.13 | Historial | PARCIAL | Últimos 60 a 120 eventos | C | Reproducción de una sesión |
| 6.14 | Cambiar de usuario | NO IMPLEMENTADO | — | C | Todo |

**Conclusión: no hay modo espectador.** Hay un registro de eventos generado en el servidor. Ni siquiera existe algo que mirar: los actores no usan pantallas.

### 7. Motor de tiempo

| # | Requisito | Estado | Qué hace hoy | Prueba | Qué falta |
|---|---|---|---|---|---|
| 7.1 | Reloj independiente | VISUAL SOLAMENTE | Existe y avanza, pero nadie lo usa (E2). En la demo marca 15/12 y las órdenes son del 05/12 | S, Q | Que las operaciones usen ese reloj |
| 7.2 | Iniciar | COMPLETO | — | T | — |
| 7.3 | Pausar | COMPLETO | — | T | — |
| 7.4 | Reanudar | COMPLETO | — | T | — |
| 7.5 | Reiniciar | COMPLETO | Restaura la demo con la confirmación REINICIAR | T (no lo ejecuté en `mobilpro_demo`) | — |
| 7.6–7.8 | ×1, ×2, ×4 | VISUAL SOLAMENTE | Solo acortan el intervalo del navegador (5 s → 1,25 s). Por paso, ×1 avanzó 118 min y ×4 avanzó 111 min | S | Que la velocidad multiplique el tiempo simulado |
| 7.9–7.11 | ×8, ×16, ×32 | NO IMPLEMENTADO | Al pedir ×8 o ×32 se guarda ×1 | S | Todo |
| 7.12–7.17 | Avanzar minutos, horas, jornadas; ejecutar días, semanas, meses | NO IMPLEMENTADO (cada uno) | — | C (E4) | Todo |
| 7.18 | Horario de apertura | PARCIAL | 9:00 fijo en el código. Ignora el horario de Ajustes (10:30) | C | Usar un horario configurable |
| 7.19 | Horario de cierre | PARCIAL | 19:00 fijo | C | Ídem |
| 7.20 | Días laborales | NO IMPLEMENTADO | El reloj recorrió sábado, domingo, lunes y martes | S | Todo |
| 7.21–7.23 | Vencimientos, salarios, comisiones | NO IMPLEMENTADO | — | C | Todo |
| 7.24 | Fechas contables | NO IMPLEMENTADO | Los asientos llevan la fecha real | S | Todo |
| 7.25 | Acelerar hace avanzar los procesos | NO IMPLEMENTADO | 300 pasos llevaron el reloj al 08/12, pero todos los registros quedaron con la fecha real | S | Todo |

### 8. Escenarios

| # | Requisito | Estado | Qué hace hoy | Prueba | Qué falta |
|---|---|---|---|---|---|
| 8.1–8.5 | Crear, modificar, guardar, combinar, ejecutar escenarios | NO IMPLEMENTADO (los 4 primeros) / PARCIAL (ejecutar) | 4 escenarios fijos que solo cambian la probabilidad de cada acción (E1) | S | Todo |
| 8.6–8.11 | Local tranquilo, normal, lleno, demanda elevada, acumulación de reparaciones, falta de personal | NO IMPLEMENTADO (cada uno) | — | S | Todo |
| 8.12–8.17 | Navidad, Día de la Madre, Día del Padre, vuelta a clases, vacaciones, baja actividad | NO IMPLEMENTADO (cada uno) | Al pedir `navidad` se guarda `jornada` | S | Todo |
| 8.18–8.23 | Suba del dólar, inflación, aumento de proveedores, aumento de costos, caída de ventas, cambio en medios de pago | NO IMPLEMENTADO (cada uno) | Además, **MobilPro no tiene tipo de cambio**: los costos en USD no se convierten | C | Todo |
| 8.24–8.30 | Corte de Internet, falla del sistema, técnico ausente, proveedor que no entrega, falta de stock, falta de efectivo, reclamos simultáneos | NO IMPLEMENTADO (cada uno) | — | C | Todo |
| 8.31 | Prueba fundamental combinada | NO IMPLEMENTADO | No hay forma de expresarla | S | Todo |

### 9. Intervención manual

| # | Requisito | Estado | Qué hace hoy | Prueba | Qué falta |
|---|---|---|---|---|---|
| 9.1 | Crear clientes | NO VERIFICADO | Por la interfaz normal en demo debería funcionar (E8). El simulador puede elegirlos después | C | Probar |
| 9.2 | Crear empleados | NO IMPLEMENTADO | Usuarios siempre va a la base real y los actores son fijos | C | Todo |
| 9.3 | Agregar órdenes | NO VERIFICADO | Debería funcionar, y el simulador después las avanzaría | C | Probar |
| 9.4 | Crear ventas | COMPLETO | — | T, S | — |
| 9.5 | Modificar precios | NO VERIFICADO | Editar artículos en la demo debería funcionar, y el simulador usa `precio_venta` | C | Probar |
| 9.6 | Cambiar stock | NO VERIFICADO | Ídem | C | Probar |
| 9.7 | Generar reclamos | NO IMPLEMENTADO | No existe el módulo | C | Todo |
| 9.8 | Registrar devoluciones | NO VERIFICADO | `venta_devoluciones` existe | C | Probar |
| 9.9 | Modificar costos | NO VERIFICADO | — | C | Probar |
| 9.10 | Cambiar horarios | NO IMPLEMENTADO | Ajustes es el real y el simulador lo ignora | C | Todo |
| 9.11 | Generar ausencias | NO IMPLEMENTADO | — | C | Todo |
| 9.12 | Provocar emergencias | NO IMPLEMENTADO | — | C | Todo |
| 9.13 | Modificar el dólar simulado | NO IMPLEMENTADO | — | C | Todo |

### 10. Informes y resultados

| # | Requisito | Estado | Qué hace hoy | Prueba |
|---|---|---|---|---|
| 10.1–10.5 | Ventas, reparaciones, facturación, cobros, deudas | PARCIAL (cada uno) | Se calculan sobre operaciones reales de la demo, pero fechadas con la hora real: 10 días simulados quedan comprimidos en una tarde | Q, S |
| 10.6 | Gastos | NO IMPLEMENTADO | El simulador nunca genera gastos | Q |
| 10.7–10.9 | Costos, márgenes, rentabilidad | NO VERIFICADO | — | C |
| 10.10 | Productividad | PARCIAL | Cuenta órdenes, sin horas trabajadas | Q |
| 10.11–10.15 | Sueldos, comisiones, reclamos, garantías, tiempos | NO IMPLEMENTADO (cada uno) | — | C, Q |
| 10.16 | Clientes atendidos | PARCIAL | Se puede deducir de los datos, pero no hay indicador de simulación | C |
| 10.17 | Clientes perdidos | NO IMPLEMENTADO | — | C |
| 10.18 | Faltantes de inventario | NO IMPLEMENTADO | El simulador repone lo de menor stock | C |
| 10.19 | Comparar escenarios | NO IMPLEMENTADO | — | C |
| 10.20 | Repetir con las mismas condiciones | PARCIAL | La semilla depende del número de paso ([Simulador.php:156](app/Support/Simulacion/Simulador.php#L156)), pero el resultado también depende del estado de la base y de la hora real. No hay corridas guardadas | C |

### 11. Aislamiento de datos

| # | Requisito | Estado | Evidencia / prueba |
|---|---|---|---|
| 11.1 | La simulación nunca modifica la base real | COMPLETO | El simulador exige estar en la demo ([Simulador.php:80](app/Support/Simulacion/Simulador.php#L80)). En PostgreSQL `mobilpro` hay 0 eventos, 0 actividades simuladas y 0 actores (Q). La prueba S dejó la base real en 0 |
| 11.2 | Los usuarios simulados no operan sobre datos reales | COMPLETO | Los actores existen solo en la demo, con ids mayores a 1.000.000 (Q) |
| 11.3 | Movimientos contables simulados | COMPLETO | T (21.5) |
| 11.4 | Pagos simulados | COMPLETO | T, S |
| 11.5 | Stocks simulados | COMPLETO | T |
| 11.6 | Informes en el contexto correcto | COMPLETO | E8, T |
| 11.7 | Operaciones manuales respetan el contexto | COMPLETO | T |
| 11.8 | El reinicio no afecta la base real | COMPLETO | Verifica la conexión antes de borrar ([ReinicioDemo.php](app/Support/Demo/ReinicioDemo.php)), T |

**Riesgos a futuro, no son fallas actuales:**
- Las colas y la caché van a la base real ([ModoDemo.php](app/Support/Demo/ModoDemo.php)). Hoy no hay trabajos en cola salvo el correo de verificación, pero un trabajo encolado desde el modo demo correría contra la base real.
- Quien está en modo simulación y cambia algo en Ajustes cambia la configuración **real**. Es así por diseño, pero conviene tenerlo en cuenta.

### 12. Interfaz del simulador

| # | Requisito | Estado | Qué hay hoy |
|---|---|---|---|
| 12.1 | Panel general | PARCIAL | Panel lateral flotante, sin página propia |
| 12.2 | Configuración de empleados | NO IMPLEMENTADO | — |
| 12.3 | Configuración de clientes | NO IMPLEMENTADO | — |
| 12.4 | Configuración de escenarios | NO IMPLEMENTADO | Solo un selector de 4 opciones |
| 12.5 | Control de tiempo | PARCIAL | Iniciar, Pausar, Reanudar, ×1/×2/×4 (las velocidades son solo visuales) |
| 12.6 | Control de actividad | NO IMPLEMENTADO | — |
| 12.7 | Modo espectador | NO IMPLEMENTADO | — |
| 12.8 | Estadísticas | NO IMPLEMENTADO | — |
| 12.9 | Historial | PARCIAL | Lista de eventos |
| 12.10 | Guardado de escenarios | NO IMPLEMENTADO | — |
| 12.11 | Puntos de control | NO IMPLEMENTADO | Solo el reinicio total |
| 12.12 | Reinicio con confirmación | COMPLETO | — |
| 12.13 | Vista de actores en Operaciones | PARCIAL | Última acción de cada actor (E7) |

### 13. Arquitectura inventariada

| Tipo | Qué hay |
|---|---|
| Servicios | `Simulador`, `ModoDemo`, `PreparadorDemo`, `GeneradorDemo`, `CargaDemo`, `ReinicioDemo` |
| Controladores | `SimulacionController` (4 acciones), `PreferenciasController::simulacion` |
| Modelos y tablas | `SimulacionEstado`, `SimulacionEvento`, sobre `simulacion_estado` y `simulacion_eventos` |
| Migraciones | 2 |
| Middleware | `AplicarModoSimulacion` |
| Eventos, Jobs, tareas programadas | **ninguno** |
| Comandos | `demo:preparar`, `demo:verificar`, `demo:eliminar`, reiniciar simulación |
| Componentes React | `PanelSimulacion` y el bloque de actores en Operaciones |
| Rutas | 4, todas con el permiso `simulacion.usar` |
| Tests | 17 relacionados con el simulador, todos pasan |

## C. Funcionalidades inexistentes

- **Empleados:** configuración de empleados de cualquier tipo, y todo lo que dependía de ella: permisos, sesiones, horarios individuales, comportamiento, errores, ausencias y nómina completa.
- **Clientes:** perfiles y decisiones propias, reclamos, garantías y clientes perdidos.
- **Espectador:** el modo espectador entero.
- **Tiempo:** reloj que gobierne las operaciones; velocidades ×8, ×16 y ×32; avanzar tiempo; días laborales; vencimientos y fechas contables simuladas.
- **Escenarios:** los 23 escenarios pedidos, y crear, guardar y combinar escenarios.
- **Intervención:** crear empleados virtuales, ausencias, emergencias, dólar simulado y cambio de horarios.
- **Informes:** gastos, compras y proveedores simulados; informes por corrida; comparación de escenarios; puntos de control.
- **Funcionamiento:** que la simulación corra en el servidor sin una pestaña abierta.
- **Fuera del simulador, en el producto:** MobilPro no tiene módulo de reclamos o garantías ni tipo de cambio. Son requisitos previos de varios escenarios.

## D. Funcionalidades incompletas

- **Reloj:** existe, pero es decorativo.
- **Velocidades:** ×1, ×2 y ×4 cambian solo la frecuencia de pedidos del navegador.
- **Actores:** tienen nombre y usuario propios en la demo, pero son intercambiables: el técnico se elige al azar.
- **Escenarios:** 4 fijos que son proporciones de acciones.
- **Flujos de negocio:** reparación y venta, completos y coherentes. No hay compras, gastos ni nómina.
- **Clientes:** se crean y deciden con porcentajes fijos.
- **Historial:** solo eventos de texto.
- **Rendimiento:** sin horas trabajadas, porque `orden_tiempos` está en 0.
- **Repetibilidad:** semilla por paso, sin corridas guardadas.

## E. Pruebas realizadas

1. **Tests automáticos (SQLite en memoria).** 17 tests del simulador y el aislamiento en [Etapa13DemoTest.php](tests/Feature/Etapa13DemoTest.php), [Etapa14Test.php](tests/Feature/Etapa14Test.php) y [Etapa21Test.php](tests/Feature/Etapa21Test.php): **los 17 pasaron**, con 254 comprobaciones. La primera corrida de los 3 archivos completos se cortó (la notificación dice que la detuvo el usuario o la aplicación conectada), así que no corrí la suite entera.
2. **Script de prueba sobre SQLite en memoria.** Se copiaron 3 artículos, 1 equipo y 1 proveedor, se preparó la demo y se corrieron más de 380 pasos. Resultados:
   - **Velocidad:** ×1 → 118 min por 20 pasos, ×4 → 111 min. ×8 y ×32 se guardan como ×1.
   - **Escenarios:** `navidad`, `local_lleno` y `dolar` se guardan como `jornada`.
   - **Reloj:** tras 300 pasos marcaba 08/12 17:07, con las órdenes y ventas fechadas en la hora real (05/12 y 06/12). Recorrió sábado y domingo.
   - **Actores:** Técnico 1 con 41 órdenes (8 entregadas) y Técnico 2 con 45 (10 entregadas). Es el mismo código para los dos.
   - **Venta manual en demo:** stock −1, caja +1, movimiento de stock +1, actividad +2, asientos 0 → 188 al sincronizar.
   - **Base real** tras todo: 0 ventas, 0 órdenes, 0 eventos.
3. **Consultas de solo lectura** (`BEGIN READ ONLY … ROLLBACK`) a `mobilpro`, `mobilpro_copia`, `mobilpro_demo` y `mobilpro_demo_copia`:
   - `mobilpro_demo` tiene 1582 eventos, reloj en 15/12 13:31, estado **"corriendo" a ×4 en el escenario reparación**: va a seguir generando datos apenas alguien abra el panel en modo simulación.
   - Las órdenes van del 04/12 al 05/12. Hay 0 gastos, 0 movimientos de proveedores y 0 tiempos.
   - Las bases reales están limpias de simulación.
4. **Navegador: no lo usé.** Las carencias decisivas son concluyentes por código, tests y datos, y el equipo ya cortó un proceso por falta de recursos. Por eso varias filas quedaron como NO VERIFICADO.

## F. Diferencia entre lo solicitado y lo implementado

Pediste un entorno integral con empleados y clientes virtuales configurables, un reloj que gobierne el negocio, escenarios combinables y un modo espectador. Lo que existe es **un generador aleatorio de operaciones del día a día**, con 5 personajes fijos y un reloj que solo se muestra.

Contando los requisitos de las secciones 4 a 12: menos del 10 % está COMPLETO, alrededor de un 20 % PARCIAL, y el resto está NO IMPLEMENTADO. Lo único realmente sólido es el **aislamiento de la base real** y que las operaciones generadas pasan por las reglas reales del negocio. El modo espectador, que marcaste como una de las funcionalidades más importantes, **no existe en ninguna forma**.

## G. Arquitectura recomendada

1. **Motor en el servidor.** Un proceso dedicado a la simulación que avance el tiempo en "ticks", en lugar del navegador. El navegador solo observa.
2. **Reloj que manda.** Durante cada tick, y en los pedidos manuales en modo demo, la hora del sistema es la hora simulada. Así se fechan órdenes, caja, asientos y tiempos. Se aplica únicamente sobre la conexión demo, con una protección que lo bloquee en la real.
3. **Agentes.** Cada empleado virtual es una máquina de estados con agenda, horario, cola de tareas y atributos (velocidad, error, autonomía). Cada tarea **ocupa tiempo simulado**, actúa con la identidad del agente y pasa por la verificación de permisos.
4. **Clientes virtuales.** Llegadas por hora según el escenario y el horario, y decisiones según su perfil (presupuesto vs. precio, paciencia vs. espera).
5. **Escenarios combinables.** Modificadores que se suman, por ejemplo: demanda ×1,8; mezcla de productos de temporada; dólar +15 %; ausencia del técnico X del día 3 al 5. También eventos programados.
6. **Corridas y puntos de control.** Cada corrida guarda semilla, configuración y resultados. Los puntos de control serían copias de `mobilpro_demo` hechas con PostgreSQL (`CREATE DATABASE … TEMPLATE`).
7. **Espectador.** Hay que decidir el enfoque, porque los agentes no tienen pantalla:
   - **(a) Recomendado:** cada operación de un agente emite pasos de interfaz (pantalla, campo, valor, botón, duración) y un visor los reproduce sobre los componentes reales de MobilPro, en solo lectura y con un cursor simulado. Es una reconstrucción fiel, pero no es literalmente "su pantalla".
   - **(b)** Un navegador automático por agente que use la interfaz real. Es la máxima fidelidad, pero no es viable con 8 GB de RAM y varios agentes.

## H. Plan de implementación

Las etapas están ordenadas por dependencia. Cada una incluye su parte de interfaz y sus tests, y todos los cambios de base se hacen solo en `mobilpro_demo`, salvo P1 y P2.

| Etapa | Objetivo y funcionalidades | Archivos afectados | Cambios de base | Riesgos | Prueba de aceptación |
|---|---|---|---|---|---|
| **R0 Motor en el servidor** | Ticks desde un comando o proceso; el navegador solo observa; protección de conexión; colas con la conexión correcta | `Simulador`, comando nuevo `simulacion:motor`, `PanelSimulacion`, `ModoDemo` | `simulacion_estado`: campos de corrida y latido | Procesos huérfanos; consumo de RAM | La simulación avanza con el navegador cerrado; la base real no cambia |
| **R1 Reloj** | La hora simulada se aplica a las operaciones; ×1 a ×32 multiplican el tiempo simulado; avanzar minutos, horas y días; horario y días laborales propios de la simulación | `Simulador`, middleware, `Negocio` (solo lectura), nuevo `RelojSimulado` | Velocidad pasa a smallint; campo de horario JSON | Que la hora simulada se filtre a la base real; asientos en períodos cerrados | Una semana simulada da órdenes repartidas de lunes a sábado dentro del horario, ninguna en domingo, y asientos con fechas simuladas |
| **R2 Corridas y puntos de control** | Semilla global, guardar y restaurar copias, repetir una corrida | Nuevo `CorridaSimulacion`, `ReinicioDemo` | Tablas `simulacion_corridas` y `simulacion_puntos` | Espacio en disco; permisos de PostgreSQL para crear bases | La misma semilla y configuración dan los mismos resultados; restaurar un punto deja la demo idéntica |
| **R3 Empleados virtuales: identidad** | Alta, baja y edición; nombre, rol, permisos, especialidad, horario y días; un usuario demo por empleado | Nuevos modelo, controlador y página `Simulacion/Empleados` | `sim_empleados` y roles en la demo (sin consultas cruzadas a la base real) | Hoy los permisos se leen de la base real | Un empleado sin permiso de ventas nunca registra una venta |
| **R4 Comportamiento de agentes** | Agenda, duración según velocidad y experiencia, autonomía, errores inyectados, ausencias, cronómetro (`orden_tiempos`) | `Simulador`, que se divide en `Agente` y `Tarea` | `sim_asistencias`, `sim_tareas` | Complejidad; rendimiento | Dos técnicos con productividad 1,0 y 0,5 generan, en una semana, aproximadamente el doble y la mitad de reparaciones, con horas en Rendimiento |
| **R5 Nómina simulada** | Sueldo por mes, hora o jornada, comisiones, bonos, horas extra; liquidación como gasto, caja y asiento | Nuevo `NominaSimulada`, `Gastos`, `Contabilidad` | `sim_liquidaciones` | Criterios contables (que decidas vos) | Al cierre de un mes simulado aparece el gasto de sueldos, coherente con la asistencia |
| **P1 (producto) Reclamos y garantías** | Módulo real en MobilPro | Órdenes y entregas | Migración **en la base real** | Toca el producto, requiere tu aprobación aparte | — |
| **P2 (producto) Tipo de cambio** | Cotización del dólar y conversión de costos en USD | `Costos`, Ajustes | Migración **en la base real** | Ídem | — |
| **R6 Clientes virtuales** | Perfiles, llegadas, decisiones, reclamos, garantías, regreso, clientes perdidos | Nuevo `ClienteVirtual`, página de clientes del simulador | `sim_clientes`, `sim_visitas` | Depende de P1 | Un cliente con presupuesto bajo rechaza las cotizaciones caras; si la espera supera su paciencia, cuenta como perdido |
| **R7 Escenarios combinables** | Editor de modificadores y eventos; los 23 escenarios como plantillas | Nuevo `Escenario`, página de escenarios | `sim_escenarios` (JSON) | Depende de P2 y R6 | Navidad + local lleno + dólar +20 % + técnico ausente: más demanda, cola de reparaciones creciente, costos de reposición más altos, ese técnico sin actividad |
| **R8 Intervención manual** | Durante la corrida: crear empleados o clientes, ausencias, emergencias, dólar, horarios | Panel del simulador | — | Concurrencia con el motor | Una ausencia provocada saca al técnico desde el tick siguiente |
| **R9 Informes y comparación** | Indicadores por corrida (sección 10) y comparación lado a lado | Nueva página de resultados | `sim_resultados` | — | Dos corridas con distinto escenario se comparan con las mismas métricas |
| **R10 Espectador** | Pasos de interfaz por operación; visor con cursor; pausar, reanudar, historial, cambiar de usuario | Nuevo `SesionVirtual`, visor React sobre los componentes existentes | `sim_sesion_pasos` | Volumen de datos; fidelidad con la interfaz | Elegís "Técnico Ana", la ves abrir la orden OR-F-…, completar el diagnóstico y presionar Guardar, con la duración de cada paso |
| **R11 Página del simulador** | `/panel/simulacion` con pestañas: panel general, empleados, clientes, escenarios, tiempo, espectador, estadísticas, historial, puntos de control | Página nueva; el panel flotante queda como acceso rápido | — | — | Todas las funciones anteriores se controlan desde la interfaz |

## I. Conclusión

**No. MobilPro tiene hoy una simulación básica, no el simulador integral que pediste.**

Es un generador aleatorio de operaciones, con reglas reales del negocio y una base demo bien aislada. No tiene empleados ni clientes configurables, ni un reloj que gobierne nada, ni escenarios reales, ni modo espectador. Las velocidades y el reloj son solo visuales. Las etapas S1 a S10 no tienen implementación en el código.

Antes de empezar, necesito que decidas cuatro cosas:
- **Plan:** que apruebes el plan, o lo cambies.
- **P1 y P2:** si autorizás las etapas de producto, porque tocan la base real.
- **Espectador:** qué enfoque preferís, (a) reconstrucción o (b) navegador automático.
- **Demo corriendo:** si detengo la simulación que sigue en estado "corriendo" en `mobilpro_demo`. No la toqué.
