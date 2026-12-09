# Auditoría final del simulador de MobilPro (R12)

Fecha: 2026-12-07. Rama `fix/vite-lan-access`, HEAD `ce6593a` más los cambios de R11 (sin commit).

**Método.** Se leyó el código, se corrió la suite de pruebas, se recorrió la interfaz en el navegador (agent-browser) y se hicieron 4 pruebas fundamentales. Todo se ejecutó sobre **copias descartables** de las bases:

| Copia | Origen | Uso |
|---|---|---|
| `mobilpro_r11` | base real | prueba visual |
| `mobilpro_demo_r11` | demo | prueba visual |
| `mobilpro_demo_r12base` | demo | sonda base |
| `mobilpro_demo_r12comb` | demo | sonda combinada |
| `mobilpro_demo_r12cli` | demo | sonda de cliente |

La base real `mobilpro` solo se leyó para tomar la huella, idéntica antes y después (`e68191eef719c8948a29a2984b620526`, 88 tablas). No se corrieron migraciones.

**Estados:**

| Estado | Significado |
|---|---|
| COMPLETO | Funciona de punta a punta. |
| PARCIAL | Existe, pero faltan partes. |
| VISUAL SOLAMENTE | Hay interfaz, pero no funciona. |
| NO IMPLEMENTADO | No existe. |
| NO VERIFICADO | No se probó en esta auditoría. |

**Columna «Prueba»:**

| Valor | Significado |
|---|---|
| UI | Probado en el navegador sobre las copias. |
| S | Sonda de PostgreSQL sobre las copias. |
| T | Prueba automatizada existente. |
| C | Solo lectura de código. |

---

## A. Diagnóstico general

Hoy MobilPro tiene un **simulador de procesos de negocio (tipo B)** sólido:

- **Reloj virtual.** Las operaciones quedan fechadas en tiempo virtual. En la sonda, las ventas y la caja quedaron fechadas del 07/12 al 11/12 virtual.
- **Corridas.** Son reproducibles con semilla y tienen puntos de control verificables y recuperables.
- **Escenarios combinables.** Cambian la llegada de clientes, los precios, las ausencias y los resultados.
- **Empleados virtuales configurables.** Su comportamiento cambia según experiencia, productividad, habilidades y especialidad.
- **Nómina simulada.**
- **Clientes virtuales con perfil e historial.**
- **Intervenciones manuales.**
- **Informes y comparación de corridas.**
- **Aislamiento real** de la base `mobilpro`.

Tiene además una parte de **tipo C**: los empleados y clientes virtuales *deciden* y ejecutan operaciones reales del negocio (`RegistroOrden`, `FlujoOrden`, `RegistroVentas`…). Pero **no son usuarios de MobilPro**:

- No tienen sesión.
- No pasan por los controladores ni por los permisos.
- No navegan la interfaz.
- Las operaciones quedan a nombre de un usuario actor compartido por rol (`ComportamientoEmpleados.php:1387`, `Empleados::actorPara`, `Empleados.php:227`).

El **modo espectador** es una *reconstrucción* armada con los registros, y la propia pantalla lo aclara: «Vista armada con los registros de la simulación (no es una grabación)». No es la pantalla real de un usuario.

Por eso **no es el entorno integral D**: falta la capa de usuarios virtuales que operan la interfaz con sesión y permisos propios, y que se puedan observar de verdad.

---

## B. Matriz de cumplimiento

### §3 Simulación global

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 3.1 | Paneles | PARCIAL | En modo simulación leen la demo y muestran los datos simulados con fecha virtual | Indicadores sobre el período virtual | `AplicarModoSimulacion.php:24` | UI | Los filtros «hoy/mes» usan la fecha real del servidor, no la virtual |
| 3.2 | Clientes | COMPLETO | Los clientes virtuales generan clientes reales en la demo con sus órdenes | — | OR-F-000056 a nombre de «Rocío Ficticia R12» | S | — |
| 3.3 | Órdenes | COMPLETO | Recepción → diagnóstico → cotización → reparación → control de calidad → entrega, con servicios reales y hora virtual | — | `ComportamientoEmpleados.php` | S (75 recibidas, 20 reparadas en la sonda de cliente) | — |
| 3.4 | Ventas | COMPLETO | Ventas manuales y simuladas con stock, caja y asientos | — | VT-000056 | UI + S (38 ventas simuladas) | Devoluciones (ver 9.8) |
| 3.5 | Inventario | COMPLETO | La venta descuenta stock (movimientos 170→171); los empleados ingresan mercadería | — | — | UI + S (78 ingresos) | — |
| 3.6 | Equipos | NO VERIFICADO | — | — | — | — | Probarlo |
| 3.7 | Proveedores | PARCIAL | Las compras simuladas se registran en la economía del simulador (`simulacion_movimientos`), no en el módulo Proveedores | Movimientos de proveedor en el módulo real de la demo | `EconomiaSimulada.php:157-163` | S | Escribir en `proveedor_movimientos` y compras reales de la demo |
| 3.8 | Compras | PARCIAL | Ídem 3.7: los importes existen (14,2 M en la sonda base) pero solo en la economía simulada | Compras con factura y pago en el módulo | ídem | S | ídem |
| 3.9 | Caja | COMPLETO | Cobros de ventas y entregas con fecha virtual | — | caja 56→57 | UI + S | — |
| 3.10 | Finanzas | PARCIAL | Gastos operativos simulados = 0 en las dos sondas | Gastos, retiros y cierres | `EconomiaSimulada::totales` | S | Gastos operativos generados por la simulación |
| 3.11 | Contabilidad | PARCIAL | El motor no registra asientos. Se crean al sincronizar en la pantalla de Contabilidad; la tarea programada `contabilidad:sincronizar` corre sin `--demo`, solo sobre la base real | Asientos automáticos con fecha virtual | `routes/console.php:13`; `ContabilidadController.php:64` | UI (asientos 112→114 tras la venta) + S (0 asientos nuevos en la sonda base) | Sincronizar la demo dentro de la corrida |
| 3.12 | Análisis | NO VERIFICADO | Lee la demo por el middleware | — | — | — | Probar los períodos virtuales |
| 3.13 | Rendimiento | NO VERIFICADO | — | — | — | — | ídem |
| 3.14 | Tiempos (cronómetro de órdenes) | NO VERIFICADO | Las tareas tienen inicio y fin virtuales en `simulacion_empleado_tareas` | Que el cronómetro de la orden lo refleje | — | S | Confirmar `orden_tiempos` |
| 3.15 | Actividad de usuarios | PARCIAL | Queda marcada como simulación, a nombre del actor compartido por rol | Una actividad por empleado virtual | `ComportamientoEmpleados.php:1387` | C | Usuario propio por empleado |
| 3.16 | Ajustes y demás | NO IMPLEMENTADO (por diseño) | Ajustes, marca y usuarios siempre van a la base real | — | `AplicarModoSimulacion.php:24` | C | Decidir si debe simularse |
| 3.17 | Los datos cambian al activar | COMPLETO | Cambio de base por usuario | — | middleware | UI + T | — |
| 3.18 | Los módulos muestran lo simulado | COMPLETO | — | — | — | UI (Caja muestra «Pago venta VT-000056») | — |
| 3.19 | Crear registros manualmente | COMPLETO | Venta manual en la demo | — | — | UI | — |
| 3.20 | Modificar registros | NO VERIFICADO | — | — | — | — | Probar una edición en la demo |
| 3.21 | Operaciones completas | PARCIAL | Venta y reparación, sí | Compras y gastos en sus módulos | — | UI + S | ver 3.7, 3.8, 3.10 |
| 3.22 | Afectan los indicadores | PARCIAL | Sí, con fecha virtual | Por período virtual | — | S | ver 3.1 |
| 3.23 | Movimientos relacionados | COMPLETO | Venta → stock, caja y asientos | — | — | UI | — |
| 3.24 | Consultar historial | COMPLETO | Historial por corrida, eventos e historial de cada cliente | — | — | UI | — |
| 3.25 | Conservar el contexto entre módulos | COMPLETO | Preferencia del usuario aplicada en cada pedido | — | — | UI | — |
| 3.26 | **Prueba fundamental** | COMPLETO (camino de ventas) | Venta en Nueva venta → aparece en Caja, Inventario y Contabilidad; la base real no cambió | — | ver E.1 | UI | Repetirla con Compras cuando exista |

### §4 Empleados virtuales

#### Configuración

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 4.1 | Crear empleados | COMPLETO | Formulario y plantel de ejemplo | — | `Empleados.php:30-78` | UI + S | — |
| 4.2 | Cantidad configurable | COMPLETO | Se crean uno por uno, sin límite | — | — | UI | Alta masiva (opcional) |
| 4.3 | Nombre y apellido | COMPLETO | — | — | `Empleados.php:38-39` | S | — |
| 4.4 | Rol | COMPLETO | — | — | `Empleados.php:40` | S | — |
| 4.5 | Permisos | NO IMPLEMENTADO | Hay «capacidades» propias del simulador; no se usan los roles ni los permisos de MobilPro | Que cada uno opere con un rol y permisos reales | `ComportamientoEmpleados.php` (0 usos de Gate/can/tieneCapacidad) | C | Usuario real con rol |
| 4.6 | Especialidad | COMPLETO | Filtra tareas y cambia la probabilidad de error | — | `ComportamientoEmpleados.php:462, 530` | T | — |
| 4.7 | Horarios | COMPLETO | — | — | `Empleados.php:51-60` | S | — |
| 4.8 | Días laborales | COMPLETO | — | — | horario por día | S | — |
| 4.9 | Productividad | COMPLETO | Cambia la duración de las tareas | — | — | S (130 contra 80, ver E.2) | — |
| 4.10 | Velocidad | PARCIAL | Es el mismo campo que productividad | — | — | S | Campo propio si se quiere separar |
| 4.11 | Experiencia | COMPLETO | — | — | `experiencia_meses` | S | — |
| 4.12 | Autonomía | PARCIAL | Se configura, pero en la sonda la técnica con autonomía 2 no pidió ninguna ayuda | Pedidos de ayuda según la autonomía | — | S | Revisar el efecto |
| 4.13 | Probabilidad de errores | PARCIAL | Se calcula según dificultad, experiencia, habilidad, carga y especialidad; no se puede fijar directamente | Configurable | `ComportamientoEmpleados.php:530` | S | Campo directo (opcional) |
| 4.14 | Comportamientos | PARCIAL | Salen de capacidades, habilidades, asistencia y puntualidad | Perfiles de conducta | — | S | — |
| 4.15 | Objetivos | COMPLETO | Meta y bono que se liquidan en la nómina | — | `Empleados.php:65-68` | T | — |

#### Lo que hace cada empleado

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 4.16 | Identidad individual | PARCIAL | Ficha propia en `simulacion_empleados`, pero las operaciones quedan a nombre del actor de su rol | Usuario propio | `Empleados.php:227` | C | — |
| 4.17 | Sesión simulada | NO IMPLEMENTADO | — | Sesión autenticada propia | — | C | Todo |
| 4.18 | Usa sus permisos | NO IMPLEMENTADO | — | — | ver 4.5 | C | Todo |
| 4.19 | Navega por MobilPro | NO IMPLEMENTADO | Llama a servicios del servidor | Recorrer la interfaz | — | C | Todo |
| 4.20 | Operaciones reales del negocio | COMPLETO | Usa los servicios reales | — | — | S | — |
| 4.21 | Tomar órdenes | COMPLETO | Elige según capacidad, carga y prioridad | — | `ComportamientoEmpleados.php:71-73` | S | — |
| 4.22 | Completar reparaciones | COMPLETO | — | — | — | S | — |
| 4.23 | Registrar ventas | COMPLETO | — | — | — | S (38 ventas, vendedor Julián) | — |
| 4.24 | Cometer errores | COMPLETO | — | — | — | S (2 contra 6) | — |
| 4.25 | Ausentarse | COMPLETO | — | — | — | S (6 ausencias en la sonda combinada) | — |
| 4.26 | Generar actividad visible | COMPLETO | Eventos, espectador y tareas | — | — | UI | — |

#### Nómina

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 4.27 | Sueldos | COMPLETO | Costo del período (220.408 por técnico en 5 días) | — | `Nomina.php` | S | — |
| 4.28 | Pago por hora | NO VERIFICADO | Existe en el código | — | `CatalogoPersonal.php:84`, `Nomina.php:222` | T (`Bloque2PersonalTest`) | Corrida con esa modalidad |
| 4.29 | Pago por jornada | NO VERIFICADO | Existe en el código | — | `CatalogoPersonal.php:83` | T | ídem |
| 4.30 | Comisiones | NO VERIFICADO | Existe en el código | — | `Empleados.php:71-74` | T | Corrida con comisiones |
| 4.31 | Bonificaciones | NO VERIFICADO | Presentismo y objetivos | — | `Nomina.php:373-392` | T | — |
| 4.32 | Horas extras | NO VERIFICADO | — | — | `Nomina.php:389` | T | Corrida con horas extra permitidas |
| 4.33 | Ausencias | COMPLETO | Restan presentismo y horas | — | — | S | — |
| 4.34 | Costo por empleado | COMPLETO | — | — | — | S | — |
| 4.35 | **Prueba fundamental (2 técnicos)** | COMPLETO | Martín (senior) y Sofía (junior) trabajaron por separado con resultados distintos y explicables | — | ver E.2 | S | — |

### §5 Clientes virtuales

#### Configuración

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 5.1 | Crear clientes | COMPLETO | Uno por uno o generados desde perfiles | — | `ClientesVirtuales.php:108, 209` | UI + S | — |
| 5.2 | Configurar cantidad | PARCIAL | Se generan por peso de perfil y llegada | Número fijo | `CatalogoClientes.php:70` | C | — |
| 5.3 | Asignar nombres | COMPLETO | — | — | — | UI | — |
| 5.4 | Perfiles | COMPLETO | — | — | `CatalogoClientes.php:67-82` | T | — |
| 5.5 | Presupuesto | COMPLETO | — | — | `RASGOS` | S | — |
| 5.6 | Paciencia | COMPLETO | — | — | `paciencia_min` | S (abandonos 77→508 con el local lleno) | — |
| 5.7 | Sensibilidad al precio | NO VERIFICADO (existe en código) | — | — | — | C | — |
| 5.8 | Frecuencia de visitas | NO VERIFICADO (existe en código) | — | — | `frecuencia_dias` | C | — |
| 5.9 | Preferencias | COMPLETO | Interés, medio de pago y producto | — | `CatalogoClientes.php:72-74` | S | — |
| 5.10 | Historial | COMPLETO | — | — | `simulacion_cliente_historial` | S | — |
| 5.11 | Probabilidad de compra | PARCIAL | Se calcula según interés, presupuesto y precio; no se configura directamente | — | `DecisionesCliente.php:40` | C | — |
| 5.12 | Probabilidad de reclamar | PARCIAL | Se calcula según satisfacción y exigencia | — | `DecisionesCliente.php:205` | S | — |
| 5.13 | Probabilidad de regresar | NO VERIFICADO (existe en código) | — | — | `prob_regreso` | C | — |

#### Lo que hace cada cliente

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 5.14 | Consultar productos | PARCIAL | Existe el hecho «Consultó y no compró»; no navega un catálogo | — | `CatalogoClientes.php:59` | C | — |
| 5.15 | Solicitar presupuestos | COMPLETO | — | — | — | S | — |
| 5.16 | Dejar equipos | COMPLETO | — | — | iPhone 14, OR-F-000056 | S | — |
| 5.17 | Autorizar presupuestos | COMPLETO | — | — | $115.000 aceptado | S | — |
| 5.18 | Rechazar presupuestos | COMPLETO | — | — | `cotizacion_rechazada` | S (corrida) | — |
| 5.19 | Comprar | COMPLETO | — | — | — | S | — |
| 5.20 | Pagar | COMPLETO | — | — | pagó $115.000 | S | — |
| 5.21 | Reclamar | PARCIAL | Reclamo propio del simulador (`simulacion_reclamos`); MobilPro no tiene módulo de reclamos | Reclamo en un módulo real | `ClientesVirtuales.php:433-454` | S (reclamo rechazado) | Módulo de reclamos |
| 5.22 | Solicitar garantías | PARCIAL | Ídem 5.21 | — | `ClientesVirtuales.php:441` | C | Módulo de garantías |
| 5.23 | Regresar al negocio | COMPLETO | Vuelve por comportamiento y por vencimientos programados | — | `ClientesVirtuales.php:407-421` | S | — |
| 5.24 | **Prueba fundamental** | COMPLETO | Recorrido completo registrado, ver E.3 | — | — | S | — |

### §6 Modo espectador

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 6.1 | Seleccionar un usuario | COMPLETO | Elige un empleado virtual | — | `Espectador.tsx:357-369` | UI | — |
| 6.2 | Abrir su sesión | NO IMPLEMENTADO | No hay sesión | — | — | C | Sesión real |
| 6.3 | Ver la pantalla que usa | PARCIAL | Pantalla *representada* a partir de los registros | Pantalla real | `Reconstruccion.php`; leyenda en la UI | UI | Grabación o captura real |
| 6.4 | Ver sus clics | PARCIAL | «Pasos» reconstruidos, no clics reales | — | `Espectador.tsx:505-518` | UI | — |
| 6.5 | Botones presionados | PARCIAL | Ídem | — | — | UI | — |
| 6.6 | Observar formularios | PARCIAL | Campos rearmados con los datos guardados | — | — | UI | — |
| 6.7 | Ver navegación | PARCIAL | Pantalla deducida de la operación | — | — | UI | — |
| 6.8 | Ver operaciones | COMPLETO | — | — | — | UI | — |
| 6.9 | Ver errores | COMPLETO | — | — | — | UI | — |
| 6.10 | Tiempos de ejecución | COMPLETO | Inicio, fin y duración virtuales | — | — | UI | — |
| 6.11 | Pausar | COMPLETO | Pausa la reproducción | — | `Espectador.tsx:514` | UI | — |
| 6.12 | Reanudar | COMPLETO | — | — | ídem | UI | — |
| 6.13 | Revisar historial | COMPLETO | — | — | `espectador/historial` | UI | — |
| 6.14 | Cambiar de usuario | COMPLETO | Empleado anterior y siguiente | — | `Espectador.tsx:357-369` | UI | — |
| 6.15 | ¿Reproducción visual o eventos? | PARCIAL | **Reconstrucción visual a partir de los registros del servidor**, no una reproducción de sesión | — | `Reconstruccion.php` | UI | Clientes virtuales: no se observan |

### §7 Motor de tiempo

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 7.1 | Reloj independiente | COMPLETO | Registros con fecha virtual | — | `RelojVirtual.php`, `RelojNegocio::congelar` | S | — |
| 7.2 | Iniciar | COMPLETO | — | — | `SimulacionController.php:119` | UI | — |
| 7.3 | Pausar | COMPLETO | — | — | ídem | UI | — |
| 7.4 | Reanudar | COMPLETO | — | — | ídem | UI | — |
| 7.5 | Reiniciar | COMPLETO | Pide confirmar con REINICIAR | — | `SimulacionController.php:123` | T | — |
| 7.6 | x1 | COMPLETO | — | — | `SimulacionReloj.php:20` | UI | — |
| 7.7 | x2 | COMPLETO | — | — | ídem | C/T | — |
| 7.8 | x4 | COMPLETO | — | — | ídem | C/T | — |
| 7.9 | x8 | COMPLETO | — | — | ídem | C/T | — |
| 7.10 | x16 | COMPLETO | — | — | ídem | C/T | — |
| 7.11 | x32 | COMPLETO | — | — | ídem | C/T | — |
| 7.12 | Avanzar minutos | COMPLETO | — | — | `RelojVirtual.php:39` | T | — |
| 7.13 | Avanzar horas | COMPLETO | — | — | — | UI (+1 h, +9 h) | — |
| 7.14 | Avanzar jornadas | COMPLETO | — | — | `RelojVirtual.php:41` | T | — |
| 7.15 | Ejecutar días | COMPLETO | — | — | — | S (5 días) | — |
| 7.16 | Ejecutar semanas | COMPLETO | — | — | `RelojVirtual.php:43` | T | — |
| 7.17 | Ejecutar meses | COMPLETO | — | — | `RelojVirtual.php:44` | T | Rendimiento en meses largos no medido |
| 7.18 | Horario de apertura | COMPLETO | — | — | calendario de la corrida | S | — |
| 7.19 | Horario de cierre | COMPLETO | — | — | ídem | S | — |
| 7.20 | Días laborales | COMPLETO | — | — | ídem | S | — |
| 7.21 | Vencimientos | COMPLETO | Programador en tiempo virtual | — | `ProgramadorEventos.php:22-103` | S (reclamo programado) | — |
| 7.22 | Salarios | PARCIAL | Costo calculado por período; en 5 días no hubo liquidación (`simulacion_liquidaciones` = 0) | Liquidación al cierre del período virtual | `Nomina.php` | S | Probarlo con un mes virtual |
| 7.23 | Comisiones | NO VERIFICADO | — | — | — | T | ídem |
| 7.24 | Fechas contables | PARCIAL | La simulación no registra asientos (ver 3.11) | Asientos con fecha virtual | — | S | Sincronización dentro de la corrida |
| 7.25 | ¿Acelerar provoca los procesos? | COMPLETO | Cada paso del reloj ejecuta ciclos y vencimientos, no solo cambia el número | — | `PasoSimulacion`, `EjecutorCiclo` | S | — |

### §8 Escenarios

28 condiciones (`CatalogoEscenarios.php:30-60`). Se pueden crear, modificar, guardar, combinar y activar (UI). La creación desde la interfaz estaba rota y se corrigió en R11.

#### Actividad

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 8.1 | Local tranquilo | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.2 | Actividad normal | COMPLETO | Sin escenario | — | — | S (base) | — |
| 8.3 | Local lleno | COMPLETO | — | — | `local_lleno` | S (visitas 248→707) | — |
| 8.4 | Demanda elevada | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.5 | Acumulación de reparaciones | COMPLETO | — | — | catálogo | UI (17 en espera, 51 órdenes para 1 técnico) | — |
| 8.6 | Falta de personal | COMPLETO | — | — | `ausencia_empleados` | S | — |

#### Temporadas

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 8.7 | Navidad | PARCIAL | No hay condición propia; se usa «temporada alta» | Temporada con fechas y productos propios | catálogo | S | Condición específica |
| 8.8 | Día de la Madre | NO IMPLEMENTADO | — | — | — | C | ídem |
| 8.9 | Día del Padre | NO IMPLEMENTADO | — | — | — | C | ídem |
| 8.10 | Vuelta a clases | NO IMPLEMENTADO | — | — | — | C | ídem |
| 8.11 | Vacaciones | NO IMPLEMENTADO | — | — | — | C | ídem |
| 8.12 | Baja actividad | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |

#### Economía

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 8.13 | Suba del dólar | PARCIAL | El factor (+21 %) sube las cotizaciones, pero solo encarece el inventario de artículos con `coste_usdt`, y la demo no tiene ninguno | Costo de reposición en dólares | `EconomiaSimulada.php:39-52` | S | Datos con costo en dólares en la demo |
| 8.14 | Inflación | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.15 | Aumento de proveedores | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.16 | Aumento de costos | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.17 | Caída de ventas | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.18 | Cambios en medios de pago | NO IMPLEMENTADO | Solo `falla_internet` fuerza el efectivo | — | — | C | Condición propia |

#### Emergencias

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 8.19 | Corte de Internet | NO VERIFICADO | La condición existe y su efecto está programado | — | `falla_internet` | C | Medirla en una corrida |
| 8.20 | Falla del sistema | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.21 | Técnico ausente | COMPLETO | — | — | — | S | — |
| 8.22 | Proveedor que no entrega | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.23 | Falta de stock | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.24 | Falta de efectivo | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.25 | Reclamos simultáneos | NO VERIFICADO | La condición existe y su efecto está programado | — | catálogo | C | Medirla en una corrida |
| 8.26 | **Prueba fundamental (combinado)** | PARCIAL | Cambian las operaciones, los tiempos, el personal y los resultados. El dólar no llegó al costo del inventario y no hay condición de Navidad | — | ver E.4 | S | 8.7 y 8.13 |

### §9 Intervención manual

Hay 17 tipos de intervención (`Intervenciones.php:65-83`).

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 9.1 | Crear clientes | COMPLETO | — | — | — | UI | — |
| 9.2 | Crear empleados | COMPLETO | — | — | — | UI | — |
| 9.3 | Agregar órdenes | NO VERIFICADO (existe en código) | Desde los módulos en modo simulación o como intervención | — | — | C | — |
| 9.4 | Crear ventas | COMPLETO | — | — | — | UI | — |
| 9.5 | Modificar precios | NO IMPLEMENTADO como intervención | Solo editando el artículo en la demo | — | — | C | Tipo de intervención |
| 9.6 | Cambiar stock | NO IMPLEMENTADO como intervención | Solo con un ajuste en Inventario | — | — | C | ídem |
| 9.7 | Generar reclamos | NO VERIFICADO (existe en código) | — | — | — | C | — |
| 9.8 | Registrar devoluciones | NO IMPLEMENTADO | — | — | — | C | Todo |
| 9.9 | Modificar costos | NO VERIFICADO (existe en código) | — | — | — | C | — |
| 9.10 | Cambiar horarios | PARCIAL | Editando al empleado, no como intervención | — | — | UI | — |
| 9.11 | Generar ausencias | NO VERIFICADO (existe en código) | — | — | — | C | — |
| 9.12 | Provocar emergencias | NO VERIFICADO (existe en código) | — | — | — | C | — |
| 9.13 | Modificar el dólar | NO VERIFICADO (existe en código) | El efecto tiene el límite de 8.13 | — | — | C | — |
| 9.14 | Consecuencias reales | PARCIAL | Probado en escenarios; las intervenciones una por una no se probaron en esta auditoría | — | — | T | — |

### §10 Informes y resultados

Todos se calculan a partir de las operaciones de la corrida (`InformeCorrida.php`).

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 10.1 | Ventas | COMPLETO | — | — | — | S | — |
| 10.2 | Reparaciones | COMPLETO | — | — | — | S | — |
| 10.3 | Facturación | COMPLETO | — | — | — | S | — |
| 10.4 | Cobros | COMPLETO | — | — | — | S | — |
| 10.5 | Deudas | NO VERIFICADO | — | — | — | — | — |
| 10.6 | Gastos | PARCIAL | Gastos operativos = 0 | — | — | S | ver 3.10 |
| 10.7 | Costos | COMPLETO | — | — | — | S | — |
| 10.8 | Márgenes | COMPLETO | — | — | — | T | — |
| 10.9 | Rentabilidad | COMPLETO | Resultado de −12,66 M en 5 días, por compras de reposición sin ventas equivalentes | — | — | S | Revisar el realismo del modelo de reposición |
| 10.10 | Productividad | COMPLETO | — | — | — | S | — |
| 10.11 | Sueldos | COMPLETO | — | — | — | S | — |
| 10.12 | Comisiones | NO VERIFICADO | — | — | — | T | — |
| 10.13 | Reclamos | COMPLETO | — | — | — | S | — |
| 10.14 | Garantías | PARCIAL | ver 5.22 | — | — | T | — |
| 10.15 | Tiempos | COMPLETO | — | — | — | S | — |
| 10.16 | Clientes atendidos | COMPLETO | — | — | — | S | — |
| 10.17 | Clientes perdidos | COMPLETO | — | — | — | S (abandonos) | — |
| 10.18 | Faltantes de inventario | NO VERIFICADO | — | — | — | — | — |
| 10.19 | Comparar escenarios | COMPLETO | Comparación de corridas y de puntos | — | — | UI (C-0002 contra C-0001) | — |
| 10.20 | Repetir con las mismas condiciones | COMPLETO | Semilla fija (4242 en las sondas) y recuperación de puntos | — | — | S + UI | — |

### §11 Aislamiento de datos

| # | Requisito | Estado | Qué hace hoy | Qué debería hacer | Evidencia | Prueba | Qué falta |
|---|---|---|---|---|---|---|---|
| 11.1 | Nunca modifica la base real | COMPLETO | — | — | `GuardiaAislamiento`, `BloqueoEscriturasReales` | S (huella idéntica) | — |
| 11.2 | Los usuarios simulados no operan datos reales | COMPLETO | Los actores existen solo en la demo | — | — | C | — |
| 11.3 | Asientos simulados | COMPLETO | — | — | — | UI (asientos de la venta en la demo; copia real = 0) | — |
| 11.4 | Pagos simulados | COMPLETO | — | — | — | UI | — |
| 11.5 | Stock simulado | COMPLETO | — | — | — | UI | — |
| 11.6 | Informes en el contexto correcto | COMPLETO | — | — | — | UI | — |
| 11.7 | Operaciones manuales respetan el contexto | COMPLETO | — | — | — | UI | — |
| 11.8 | Reinicios no afectan la base real | COMPLETO | — | — | — | T | **Riesgo aparte:** `.env` tiene `RESETEO_PERMITIR_BASE_REAL=true`; el reseteo de la base real hoy está habilitado (hace fallar 2 pruebas) |

### §12 Interfaz del simulador (Centro con 9 pestañas, R11)

| # | Requisito | Estado | Prueba |
|---|---|---|---|
| 12.1 | Panel general | COMPLETO | UI |
| 12.2 | Configuración de empleados | COMPLETO | UI |
| 12.3 | Configuración de clientes | COMPLETO | UI |
| 12.4 | Configuración de escenarios | COMPLETO (desde R11) | UI |
| 12.5 | Control de tiempo | COMPLETO | UI |
| 12.6 | Control de actividad (motor, intervenciones) | COMPLETO | UI |
| 12.7 | Modo espectador | PARCIAL (ver §6) | UI |
| 12.8 | Estadísticas | COMPLETO | UI |
| 12.9 | Historial | COMPLETO | UI |
| 12.10 | Guardado de escenarios | COMPLETO | UI |
| 12.11 | Recuperación de puntos de control | COMPLETO (pide escribir RECUPERAR y creó C-0003 más un punto de respaldo) | UI |

### §13 Revisión de la implementación

| Pieza | Qué hay |
|---|---|
| Servicios | `app/Support/Simulacion/` en 9 carpetas, unos 45 archivos: Motor, Tiempo, Corridas, Personal, Clientes, Escenarios, Intervenciones, Informes, Espectador |
| Controladores | `Panel/Simulacion/`: Simulacion, Corridas, Personal, Negocio, Informes; más `PreferenciasController` |
| Tablas | 23 `simulacion_*` en la demo |
| Migraciones | 2 pendientes en la base real (`2026_12_12`, `2026_12_13`); no se ejecutaron |
| Eventos | `simulacion_eventos` (registro propio) |
| Jobs | No hay `app/Jobs`; el motor es un proceso (`simulacion:motor`) |
| Comandos | `simulacion:motor`, `simulacion:control`, `simulacion:reiniciar`; `contabilidad:sincronizar` (programado, solo en la base real) |
| Componentes React | `pages/Simulacion/Centro.tsx`; `components/simulacion/` (Negocio, Personal, Informes, Espectador, PanelSimulacion, RelojSimulacion…) |
| Rutas | 41, todas con `can:simulacion.usar` |
| Permisos | `simulacion.usar` |
| Pruebas | Bloque1–4, Etapa22, R11 y otras: 703 en total; 699 pasan y las 4 que fallan ya fallaban antes |

**Clasificación: B (simulador de procesos de negocio) con una parte de C.** No es A puro, porque no inserta filas sueltas: pasa por las reglas reales del negocio. Tampoco es D.

---

## C. Funcionalidades inexistentes

1. Sesión propia por empleado virtual, con su usuario, rol y permisos de MobilPro (4.5, 4.17, 4.18).
2. Navegación de la interfaz por los usuarios virtuales (4.19).
3. Abrir la sesión de un usuario simulado en el espectador (6.2).
4. Temporadas Día de la Madre, Día del Padre, Vuelta a clases y Vacaciones (8.8–8.11).
5. Condición «cambios en medios de pago» (8.18).
6. Devoluciones (9.8).
7. Intervenciones «modificar precios» y «cambiar stock» como tipos propios (9.5, 9.6).
8. Módulo real de reclamos y garantías en MobilPro; hoy solo existe dentro del simulador.

## D. Funcionalidades incompletas

1. **Espectador.** Reconstruye la pantalla a partir de registros. Falta ver la pantalla real, los clics reales y a los clientes virtuales.
2. **Compras, proveedores y gastos.** Las compras existen solo en la economía del simulador y los gastos operativos simulados son 0.
3. **Contabilidad.** El motor no registra asientos; la sincronización programada no corre sobre la demo.
4. **Dólar.** Mueve las cotizaciones pero no el costo del inventario, porque la demo no tiene costos en dólares.
5. **Navidad.** Se aproxima con «temporada alta».
6. **Autonomía.** La técnica junior con autonomía 2 no pidió ninguna ayuda en 5 días.
7. **Identidad.** Las operaciones quedan a nombre del actor compartido de cada rol.
8. **Paneles.** Los filtros de período usan la fecha real.
9. **Salarios.** No se liquidan dentro de una corrida corta.
10. **Sin aviso de «nadie atiende».** Si ningún empleado tiene la capacidad «atención», las cotizaciones vencen y no se avisa.

## E. Pruebas realizadas

### E.1 Prueba de módulos cruzados (UI)

- **Base:** `mobilpro_demo_r11`, con un servidor protegido.
- **Operación:** venta manual VT-000056, Galaxy A10s, $17.000, desde Nueva venta.
- **Efectos en la demo:**

  | Tabla | Antes | Después |
  |---|---|---|
  | ventas | 55 | 56 |
  | caja | 56 | 57 (cobro ligado a la venta 77) |
  | inventario_movimientos | 170 | 171 |
  | asientos | 112 | 114 |

- **Interfaz:** Caja muestra «Pago venta VT-000056».
- **Copia real:** sin cambios.
- **Resultado:** COMPLETO.

### E.2 Prueba de dos técnicos (sonda)

- **Base:** `mobilpro_demo_r12base`.
- **Corrida:** semilla 4242, 5 días virtuales, pasos de 10 minutos.
- **Martín Senior:** productividad 130, 96 meses de experiencia, técnica 5.
- **Sofía Junior:** productividad 80, 2 meses de experiencia, técnica 1.
- Los dos trabajaron las mismas horas (2.700 minutos) con el mismo costo (220.408).

| | Martín Senior | Sofía Junior |
|---|---|---|
| Tareas | 70 | 39 |
| Errores | 2 | 6 |
| Diagnóstico | 22 min (25 terminados) | 83 min (12 terminados) |
| Reparación | 44 min (10 terminadas) | 143 min (6 terminadas) |

**Resultado:** COMPLETO.

### E.3 Prueba de cliente (sonda)

- **Base:** `mobilpro_demo_r12cli`.
- **Cliente:** Rocío Ficticia R12. Recorrido:
  1. Visita.
  2. Deja un iPhone 14 (OR-F-000056, prometido a 8 días).
  3. Acepta la cotización de $115.000.
  4. Retira el equipo, reparado a tiempo.
  5. Paga $115.000.
  6. Se queja por un error en la atención.
  7. Vuelve a reclamar y el reclamo se rechaza.
- **Corrida completa:** 75 órdenes recibidas, 19 aprobadas y 20 reparadas.
- **Resultado:** COMPLETO.

### E.4 Prueba de escenario combinado (sonda)

- **Base:** `mobilpro_demo_r12comb`, comparada con la corrida base de E.2. Misma semilla 4242.
- **Escenario:** temporada alta 5 + local lleno 4 + tipo de cambio 3 (+21 %) + ausencia de empleados 3.

| Medida | Base | Combinado |
|---|---|---|
| Visitas | 248 | 707 |
| Abandonos | 77 | 508 |
| Ventas | 38 ($2,29 M) | 85 ($3,89 M) |
| Reparaciones recibidas | 71 | 46 |
| Entregadas | 21 | 5 |
| Ausencias | 0 | 6 |
| Horas | 225 | 171 |
| Costo laboral | 1,10 M | 0,84 M |
| Cotización promedio | $35.091 | $61.294 |
| Satisfacción | 53,2 | 46,2 |
| Resultado | −12,66 M | −12,26 M |

- **Lo que cambió:** las operaciones, los tiempos y el personal. Las tareas del senior bajaron de 70 a 36 y las de la junior de 39 a 22.
- **Inventario:** el costo unitario de los artículos no cambió, por la causa explicada en 8.13. Las compras subieron de 14,2 M a 15,4 M solo por volumen.
- **Resultado:** PARCIAL.

### E.5 Otras pruebas

- R11 en la interfaz: las 9 pestañas, con una operación en cada una.
- Suite completa: 699/703.
- `tsc` y `build`: correctos.
- Huella de la base real, antes y después: idéntica.

## F. Diferencia entre lo solicitado y lo implementado

Lo solicitado tenía tres capas:

1. **Negocio simulado.** Hoy está **bien resuelto**: hay tiempo virtual, corridas, escenarios, nómina, clientes con perfil, informes, comparación y aislamiento.
2. **Usuarios virtuales que *usan* MobilPro como personas.** **No existe.** Los empleados virtuales son procesos del servidor que llaman a los servicios con un actor compartido. No inician sesión, no tienen permisos propios y no navegan.
3. **Mirar su pantalla.** El espectador **reconstruye** una pantalla aproximada a partir de los registros y lo declara. No muestra lo que pasó en una interfaz, porque no hubo interfaz.

Además faltan temporadas específicas, devoluciones, compras y gastos en sus módulos reales, y el efecto del dólar sobre el inventario.

## G. Arquitectura recomendada

1. **Identidad real por empleado.** Un usuario de la demo por cada empleado virtual, con un rol de MobilPro; nunca en la base real. Las operaciones del motor pasarían por `Gate` con ese usuario.
2. **Capa de acciones por controlador.** Las decisiones del empleado se ejecutan como pedidos HTTP internos, autenticados como su usuario, contra los controladores existentes, en lugar de llamar a los servicios. Así se validan los permisos y los formularios reales.
3. **Agente de interfaz (opcional, más costoso).** Un navegador sin interfaz que maneje las pantallas para algunos empleados y grabe la sesión. Solo así el espectador puede ser real; sin esto queda la reconstrucción.
4. **Completar el negocio.** Compras y proveedores en sus módulos de la demo, gastos operativos, sincronización contable dentro de la corrida, costos en dólares en los datos de la demo, temporadas y devoluciones.

## H. Plan de implementación (no se ejecuta sin autorización)

| Etapa | Objetivo | Funcionalidades | Archivos afectados | Base de datos | Riesgos | Prueba de aceptación |
|---|---|---|---|---|---|---|
| S1 | Asientos dentro de la corrida | Sincronizar la demo en cada día virtual | `EjecutorCiclo`/`PasoSimulacion`, `Contabilidad` | ninguno | Rendimiento | Corrida de 5 días → asientos con fecha virtual |
| S2 | Compras y gastos reales en la demo | Compras y proveedores desde `EconomiaSimulada`; gastos operativos | `EconomiaSimulada`, `ComportamientoEmpleados` | ninguno (tablas existentes) | Doble registro con la economía simulada | Compras visibles en el módulo Compras de la demo |
| S3 | Dólar sobre el inventario | Costo en dólares en los artículos de la demo; reposición con el factor | `PreparadorDemo`, `EconomiaSimulada` | datos de la demo | Desajuste con precios | Mismo artículo con costo +21 % en la corrida con el dólar en suba |
| S4 | Temporadas y medios de pago | Navidad, Madre, Padre, Clases, Vacaciones; cambio de medios de pago | `CatalogoEscenarios`, `DecisionesCliente` | ninguno | Bajo | Escenario combinado con Navidad que cambia el mix de productos |
| S5 | Intervenciones faltantes | Precios, stock, devoluciones | `Intervenciones`, `Negocio.tsx` | quizás devoluciones | Devoluciones tocan caja, stock y asientos | Devolución simulada con reverso en los tres módulos |
| S6 | Identidad por empleado | Usuario de la demo por empleado, con rol | `Empleados`, `ComportamientoEmpleados::actor` | columna `user_id` en la demo | Sincronización de usuarios entre bases | Actividad a nombre de cada empleado |
| S7 | Acciones por controlador con permisos | Pedidos internos autenticados | nueva capa en `Motor/` | ninguno | Lentitud; dobles validaciones | Empleado sin permiso → operación rechazada |
| S8 | Espectador de sesión real (opcional) | Navegador sin interfaz + grabación | servicio nuevo + `Espectador` | tabla de grabaciones | Costo de máquina y fragilidad | Ver los clics reales de un empleado |
| S9 | Detalles | Aviso «nadie atiende», filtros por período virtual, autonomía | `Centro.tsx`, paneles | ninguno | Bajo | — |
| S10 | Reclamos y garantías reales | Módulo real (dato real, no solo de la simulación) | módulo nuevo | migración | Alto (toca producción) | Autorización aparte |

Prioridad sugerida: S1 → S2 → S3 → S4 → S5 (completan B), después S6 → S7 (llevan a C), y S8 solo si se decide pagar ese costo.

## I. Conclusión

**¿MobilPro tiene actualmente el simulador integral solicitado o solamente una simulación básica?**

Ninguna de las dos cosas. **No es una simulación básica**:

- Simula el negocio de punta a punta en tiempo virtual.
- Tiene empleados y clientes con comportamiento propio, escenarios que cambian de verdad los resultados, nómina, informes, corridas repetibles y aislamiento comprobado.

**Tampoco es el simulador integral** que se pidió:

- Los empleados virtuales no son usuarios que inician sesión, tienen permisos y navegan MobilPro.
- El modo espectador muestra una reconstrucción, no su pantalla.
- Faltan temporadas, devoluciones, compras y gastos en sus módulos, y el efecto del dólar sobre el inventario.

Clasificación: **B con una parte de C. No es D.**
