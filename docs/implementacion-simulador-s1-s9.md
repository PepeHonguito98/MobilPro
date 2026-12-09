# Simulador — implementación S1–S7 y S9

Fecha: 2026-12-07. Rama: `fix/vite-lan-access` (HEAD `ce6593a`). Sin commit ni push.
Este informe es nuevo; no reemplaza `docs/auditoria-final-simulador.md` (R12) ni `docs/transferencia/` (R11).
S8 y S10 no se implementaron (fuera del alcance autorizado).

> Nota sobre el `git diff`: el árbol de trabajo ya tenía cambios sin commit de R11/R12 (por ejemplo
> `CorridasController.php`, `EjecutorCiclo.php`, `Espectador.tsx`, `Informes.tsx`, `navigation.tsx`,
> `R11PanelSimuladorTest.php`). Abajo se listan solo los cambios de esta implementación.

---

## Fase 1 — S1 a S5: el negocio simulado opera con los módulos reales

### Qué hace ahora

| Etapa | Resultado |
|---|---|
| S1 Contabilidad | Cada ciclo del motor sincroniza la contabilidad de gestión de la demo con el servicio real `Contabilidad::sincronizar` (idempotente por `origen_clave`). Al cerrar una corrida se sincroniza una última vez. Los asientos llevan la **fecha virtual** de la operación. |
| S2 Compras y gastos | Las compras de mercadería se registran como movimiento de proveedor real (`Tesoreria::movimientoProveedor`) con su historial de costos; el pago al proveedor se programa a los días configurados y se registra una sola vez. Los gastos fijos y los de escenario se registran con `Tesoreria::gasto` en su categoría (Alquiler, Otros gastos). La nómina devengada genera el gasto «Sueldos y cargas» al cierre del mes virtual. |
| S3 Tipo de cambio | Con «costo dolarizado» activo, el costo de compra se ajusta por el tipo de cambio simulado del escenario (`costo × tipo_cambio`); sin él, el costo queda en pesos. |
| S4 Temporadas y escenarios | Nuevos escenarios: navidad, día de la madre, día del padre, vuelta a clases, vacaciones, medios de pago. Afectan demanda, proporción de regalos y medio de pago preferido de los clientes virtuales. |
| S5 Intervenciones | Tres intervenciones nuevas que operan con servicios reales: **modificar precios de venta** (un artículo o todos, ±%), **cambiar el stock de un artículo** (`Stock::mover`, motivo «ajuste_manual», rechaza stock negativo), **registrar una devolución de venta** (`Devoluciones::registrar`, idempotente por token `sim-intervencion-{id}`; saldo a favor si la venta tiene cliente, reintegro si no). |

### Archivos

- Nuevo: `app/Support/Simulacion/Negocio/ContabilidadSimulada.php`.
- Modificados: `Motor/PasoSimulacion.php` (paso de contabilidad), `Corridas/Corridas.php` (sincroniza al cerrar),
  `Escenarios/EconomiaSimulada.php` (compras, pagos, gastos, costo dolarizado), `Tiempo/ProgramadorEventos.php`
  (evento `proveedor_pago`), `Escenarios/CatalogoEscenarios.php`, `Clientes/DecisionesCliente.php`,
  `Intervenciones/Intervenciones.php`, `Personal/Nomina.php`, `Personal/Personal.php`, `Personal/CatalogoPersonal.php`,
  `resources/js/components/simulacion/Negocio.tsx`, `resources/js/components/simulacion/Personal.tsx`.
- Migraciones: **ninguna**.

### Punto de control 1 (PostgreSQL, copias descartables)

Fuente: volcado de `mobilpro_demo` → `demo_fuente_s1.sql` (SHA256 `62a47293…0f03`, verificado) restaurado en
`mobilpro_demo_s1base` y `mobilpro_demo_s1dolar`; real: `mobilpro_r11`. Corrida 2027-03-01, 3 días, semilla 4242.

| Control | s1base | s1dolar (tipo de cambio ×3 + navidad + tarjeta) |
|---|---|---|
| Ventas / compras / pagos / gastos | 29 / 53 / 34 / 4 | 55 ventas (el resto no se registró en la sonda) |
| Asientos | 176 | no registrado |
| Desbalanceados / duplicados / inconsistencias | 0 / 0 / 0 | 0 / 0 / 0 |
| Re-sincronizar crea asientos | 0 | 0 |
| Fechas de asientos | 2027-03-01 … 04 | idem |
| Costo unitario promedio | 20 490 (tc 1) | 24 411 (tc 1,21) |
| Pago con tarjeta | 4/29 | 21/55 |

Intervenciones ejecutadas: precio +15 % (18 500 → 21 275), stock −2 (62 → 60), devolución (saldo, con su asiento).

---

## Fase 2 — S6 y S7: empleados con usuario y permisos propios

### Qué hace ahora

- **S6.** Cada empleado virtual tiene su **usuario en la base demo** (nunca en la real): id `1 100 000 + id del empleado`,
  correo `empleadoN@simulacion.invalid`, contraseña aleatoria (no puede iniciar sesión), `activo` sincronizado con el
  estado laboral, y un **rol de MobilPro** en `usuario_roles` de la demo. El formulario tiene «Rol en MobilPro»;
  si no se elige, se usa el rol por defecto.
- `Permisos::cache` lee el rol de esos usuarios **solo** de la demo y **sin rol implícito**. Fuera de la demo no tienen permisos.
  Inactivo (licencia, vacaciones, suspensión) ⇒ ningún permiso mientras dure.
- **S7.** Cada tarea exige las mismas capacidades (Gates) que las rutas reales; si el rol no lo permite, la tarea
  falla con «Sin permiso en MobilPro…» y el evento `operacion.sin_permiso`. El simulador ya no elige para una tarea a
  quien no tiene el permiso. La autoría (ventas, órdenes, caja, compras, diagnósticos, entregas) es el usuario del empleado.
- Si el técnico de una orden deja de estar disponible, otro técnico la continúa mediante `Tecnicos::asignar`
  (queda en `orden_asignaciones` con motivo). La cotización la puede hacer recepción sin quitarle la orden al técnico.
- Reinicio de la demo: guarda y restaura usuarios y roles de los empleados. Empleados anteriores a S6 se migran
  solos al primer ciclo (`asegurarPendientes`).

### Tareas y permisos exigidos

| Tarea | Capacidades de MobilPro |
|---|---|
| Recepción | ordenes.crear, clientes.crear |
| Venta | ventas.crear |
| Entrega | ordenes.entregar, ordenes.cobrar |
| Respuesta a cotización | cotizaciones.aprobar |
| Reclamo | clientes.ver |
| Diagnóstico | ordenes.tomar, ordenes.trabajar |
| Cotización | cotizaciones.crear |
| Reparación | ordenes.trabajar |
| Control de calidad | ordenes.control_calidad |
| Reposición de mercadería | finanzas.registrar, inventario.editar |
| Ajuste de stock | inventario.editar |
| Supervisión | ordenes.supervisar |

Roles por defecto: técnico → Técnico; vendedor → Vendedor; recepción → Vendedor (el Asistente no cobra);
administración → Admin programador (único rol que registra compras y ajusta stock).
El Técnico **no** tiene `cotizaciones.crear`: por eso los técnicos del plantel de ejemplo ya no cotizan y recepción sí.

### Archivos

- Nuevo: `app/Support/Simulacion/Personal/UsuariosVirtuales.php`.
- Modificados: `Permisos/Permisos.php`, `Permisos/Jerarquia.php`, `Ordenes/Tecnicos.php`, `Demo/PreparadorDemo.php`,
  `Demo/ReinicioDemo.php`, `Personal/Empleados.php`, `Personal/CatalogoPersonal.php`, `Personal/ComportamientoEmpleados.php`,
  `Escenarios/EconomiaSimulada.php` (autor del pago), `Personal.tsx`.
- Migraciones: **ninguna** (se usan las tablas `users`, `usuario_roles`, `usuario_permisos` que la demo ya tenía).

### Punto de control 2

Copias `mobilpro_demo_s6` (primera sonda, con un error en la propia sonda) y `mobilpro_demo_s6b` (válida).

| Usuario virtual | Empleado | Rol simulador | Rol MobilPro | Observado |
|---|---|---|---|---|
| 1100001 | Martín | Técnico (con «cotización») | Técnico | diagnósticos; nunca cotizó (sin permiso); al pasar a licencia, usuario inactivo |
| 1100002 | Sofía | Técnico | Técnico | diagnósticos, reparaciones, control |
| 1100003 | Camila | Recepción | Vendedor | recepción, cotizaciones, entregas |
| 1100004 | Julián | Vendedor | Vendedor | ventas |
| 1100005 | Rocío | Recepción | Asistente | recepción; **nunca** entregó (el Asistente no cobra) |
| 1100006 | Paula | Administración | Admin programador | compras de mercadería |

0 roles duplicados, 0 errores del motor, ningún usuario virtual en la base real.

---

## Fase 3 — S9

- **Aviso «Nadie puede atender estas tareas»** en Empleados: lista cada tarea que ningún empleado activo puede hacer,
  con el motivo (falta la capacidad o falta el permiso de MobilPro). Desaparece al sumar a alguien que puede.
- **«Su rol no le permite: …»** por empleado. Corregido en la verificación visual: para un empleado de licencia
  informaba todas sus tareas (porque el usuario inactivo no tiene permisos); ahora informa solo lo que su **rol** no permite.
- **Período virtual:** con una corrida en marcha, el período por defecto de Estadísticas, Inicio y Rendimiento usa la
  fecha virtual (`RelojNegocio::operativo()`); fuera de la demo o sin corrida, la real.
- **Autonomía según experiencia:** el novato (< 6 meses) pide ayuda con un nivel menos de brecha y, a veces (10 %),
  aun en tareas a su altura.
- El pago a proveedor queda a nombre de quien compró; si ese usuario no tiene `finanzas.registrar`, lo registra Administración.
- Archivos: `Estadisticas/Periodo.php`, `Estadisticas/Rendimiento.php`, `Panel/PanelInicio.php`,
  `PersonalController.php`, `UsuariosVirtuales.php`, `Empleados.php`, `ComportamientoEmpleados.php`, `Personal.tsx`.

---

## Pruebas

| Grupo | Resultado |
|---|---|
| **Nuevas** | `FaseS1S5NegocioTest` 6/6 (90 aserciones) · `FaseS6S7EmpleadosTest` 8/8 (85) · `FaseS9MejorasTest` 5/5 (35) = **19/19** |
| **Existentes** | **699/699** pasan (suite completa: 718/722) |
| **Fallas heredadas** (no tocadas) | `Budgets/DashboardTest` ×2 (ruta de CashTrackr, 404) · `ReseteoDatosTest` ×2 (dependen de `RESETEO_PERMITIR_BASE_REAL` en `.env`, que no se modificó) |
| TypeScript (`tsc --noEmit`) | sin errores |
| Build de producción (`npm run build`, `RAYON_NUM_THREADS=1`) | correcto |
| Visual (Agent Browser, servidor de prueba protegido, usuario de la copia) | Empleados (rol en MobilPro, «su rol no le permite», aviso sin cobertura al poner a Camila de licencia), formulario con «Rol en MobilPro», intervenciones nuevas e historial, Ventas, Caja, Gastos, Proveedores y Contabilidad con autoría de empleados virtuales y fechas virtuales |
| **No ejecutadas** | corridas largas (más de 3 días virtuales) en PostgreSQL; vista móvil y modo oscuro de las pantallas nuevas; recorrido visual de Estadísticas con corrida *en marcha* (cubierto por prueba automática) |

Pruebas existentes ajustadas (consecuencia directa de S6/S7, no para ocultar errores):
- `Bloque2PersonalTest` R3: antes exigía que el empleado usara el actor compartido; S6 reemplaza esa regla. Ahora exige
  su usuario propio, rol, nombre y activo; se mantiene el control de que la base real no cambia.
- `Bloque2PersonalTest` R4, `Bloque3NegocioTest`, `Bloque4InformesTest`: la cotización pasa a recepción (el rol Técnico
  no tiene `cotizaciones.crear`); se le dio la capacidad «cotización» a la empleada de recepción del caso de prueba.
- No se modificó ninguna prueba heredada de CashTrackr.

Errores corregidos durante la implementación: flujo de órdenes detenido en diagnóstico (la cotización bloqueaba a
recepción por la regla de responsable), reasignación indebida en control de calidad, sonda que leía la base real con la
conexión demo, importación sin uso, aviso «su rol no le permite» engañoso para empleados de licencia.

---

## Bases usadas

| Base | Uso | Estado |
|---|---|---|
| `mobilpro` | real | **sin cambios** (huella de 88 tablas idéntica: `e68191ee…0526`) |
| `mobilpro_demo` | demo original | **sin cambios** (volcado final idéntico byte a byte al inicial, salvo el token aleatorio `\restrict` de pg_dump 18) |
| `mobilpro_r11` | real de prueba (solo lectura de usuarios para iniciar sesión) | conservada |
| `mobilpro_demo_s1base`, `mobilpro_demo_s1dolar` | punto de control 1 | conservadas, con sus corridas |
| `mobilpro_demo_s6`, `mobilpro_demo_s6b` | punto de control 2 | conservadas (Camila quedó otra vez «activa» tras la prueba visual) |
| `_r11`, `_r12base`, `_r12comb`, `_r12cli`, `_r0`, copias anteriores | no usadas | conservadas |

No se ejecutaron migraciones en ninguna base. No se modificó `.env`, `APP_KEY` ni conexiones.

---

## Cómo usarlo

**Iniciar el simulador.** Activar «Simulación» en el menú del usuario → Centro de simulación → Panel general → elegir
escenario e inicio → **Iniciar**. El motor corre en el servidor (`php artisan simulacion:motor`, lo lanza el panel);
control desde consola: `php artisan simulacion:control estado|pausar|reanudar|detener`.

**Preparar empleados.** Pestaña Empleados → «Nuevo empleado» (o «Cargar plantel de ejemplo»). En «Datos» elegir el
**Rol en MobilPro**; en «Capacidades» las casillas que el rol no permite quedan marcadas «(su rol en MobilPro no lo
permite)». Encender «Modo empleados». Revisar el aviso amarillo: si aparece, alguna tarea quedará sin atender.

**Crear escenarios.** Pestaña Escenarios → «Nuevo escenario» → tipo (temporada, tipo de cambio, medios de pago…),
intensidad y fechas. Se pueden combinar.

**Intervenir.** Pestaña Escenarios → «Intervenciones y eventos programados» (requiere corrida activa) → precios, stock,
devolución, etc. → «Ejecutar ahora» o «Programar» a una hora virtual. Todo queda en el historial con su efecto.

**Ejecutar y comparar corridas.** Panel general → Iniciar / Pausar / Finalizar. Historial → marcar dos o más corridas →
«Comparar» (ventas, ingresos, costos, márgenes, nómina).

**Verificar en los módulos reales.** Con la simulación activa, abrir Ventas, Finanzas → Caja / Gastos / Proveedores /
Contabilidad con el rango de fechas virtual (por ejemplo `?desde=2027-03-01&hasta=2027-03-12`): cada operación muestra
como autor al empleado virtual. Consistencia contable: `php artisan contabilidad:verificar --demo`.

**Recuperar.** Puntos de control → nombre → «Crear punto»; para volver, «Recuperar» en el punto elegido (pide escribir
la palabra de confirmación; antes crea un punto de seguridad y sigue en una corrida derivada, sin borrar ninguna).
Un motor caído: `php artisan simulacion:control recuperar --confirmar`. Reiniciar la demo conserva el plantel con sus usuarios y roles.

---

## Pendientes y riesgos

- La demo no trae historial de costos inicial: el costo de la mercadería vendida se registra solo para artículos
  comprados durante la corrida. Es una limitación de los datos de la demo, no del motor.
- Artículos sin precio ni costo de proveedor generan compras de $0 sin movimiento de proveedor (correcto, pero conviene
  cargar costos en la demo).
- Administración necesita el rol Admin programador para comprar y ajustar stock: es el único rol real con
  `finanzas.registrar` + `inventario.editar`. Si se crea un rol «administrativo» en MobilPro, agregarlo a `ROLES_SISTEMA`.
- `RESETEO_PERMITIR_BASE_REAL` habilitado en `.env` hace fallar dos pruebas de reseteo y deja habilitado el reseteo
  sobre la base real: revisar (no se tocó por la restricción sobre `.env`).
- El estado del motor en las copias quedó «Detenido inesperadamente» porque las sondas lo ejecutaron por ciclos desde
  consola; no afecta a las bases originales.
