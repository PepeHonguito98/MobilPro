# P01c — Supremacía del programador, simplificación y flujo operativo del taller

- **Fecha:** 2026-12-08.
- **Sin commit ni push. Sin migraciones.** No se empezó P02.
- **Bases de prueba:** todas las pruebas manuales se hicieron en la copia `mobilpro_p01`, con la cuenta de programador `r11@prueba.local` (rol `admin_programador`, sin vista previa), en un celular de 390 px.
- **Bases originales:** `mobilpro` y `mobilpro_demo` no se tocaron (ver punto 13).

## 1. Problemas encontrados

1. **Marca repetida («TCL TCL 40 SE»).** El tablero y el listado de órdenes armaban el nombre a mano: marca + modelo. 1.874 modelos del catálogo ya traen la marca en el nombre. La regla para no repetirla ya existía (`Dispositivo::nombreVisible`), pero esos dos lugares no la usaban.
2. **La recepción pedía datos técnicos como obligatorios:** si enciende, porta SIM, chip y memoria, funda, tipo de equipo. Además estaban a la vista el tipo de orden, el acceso y la entrega estimada.
3. **Diagnóstico y cotización eran dos pasos separados.** El mismo texto se escribía dos veces y el precio se cargaba en otra tarjeta. Para aprobar había que enviar la cotización y después registrar la respuesta: dos botones.
4. **«Tomar orden» no abría la orden:** volvía al tablero.
5. **Terminar una orden llevaba cuatro pasos:**
   - «Cerrar orden» (modal);
   - repuestos en otra tarjeta;
   - el control de calidad era obligatorio para pasar a «Listo para retirar»;
   - después, «Orden lista».
6. **Las acciones bloqueadas mostraban un solo error de texto, sin llevar a la solución.**
7. **Supremacía del programador.** Ya estaba resuelta en permisos: el rol `'*'` tiene todas las capacidades, tanto en el servidor como en la interfaz. Los bloqueos que quedaban eran reglas del flujo, no permisos.

## 2. Archivos modificados

**Servidor**

| Archivo | Qué cambió |
|---|---|
| `app/Support/Ordenes/Requisitos.php` | **Nuevo.** Lista de faltantes con su acceso. |
| `app/Support/Ordenes/TrabajoTecnico.php` | `cerrar` pasa a ser «ORDEN LISTA». Nuevos: `diagnosticoYPrecio` y `aprobar`. |
| `app/Http/Controllers/Panel/Ordenes/TrabajoTecnicoController.php` | Acción `cerrar` ampliada. Acciones nuevas: `diagnosticoPrecio` y `aprobar`. |
| `app/Http/Controllers/Panel/Ordenes/TableroController.php` | Tomar redirige a la ficha. |
| `app/Http/Controllers/Panel/Ordenes/OrdenController.php` | Datos `precio_fijo` y `equipo_verificado`. Nombre del equipo unificado. |
| `app/Http/Requests/OrdenRequest.php` | Datos técnicos de la recepción, opcionales. |
| `app/Models/OrdenReparacion.php` | `nombreEquipoActual()`. Transición `en_reparacion → listo_para_retirar`. |
| `app/Support/Ordenes/FlujoOrden.php` | El control de calidad ya no bloquea. Faltantes con acceso. |
| `app/Support/Ordenes/Finalizacion.php` | Pendientes de «Orden lista» sin el control de calidad. |
| `app/Support/Ordenes/TableroTaller.php` | Nombre del equipo unificado. |
| `app/Support/Estadisticas/EstadisticasTaller.php` | Cuenta las reparaciones que terminan directo en «Listo para retirar». |
| `routes/web.php` | Rutas nuevas: `panel.ordenes.diagnostico-precio` (capacidad `ordenes.ver`) y `panel.ordenes.aprobar` (capacidad `cotizaciones.aprobar`). |

**Interfaz**

| Archivo | Qué cambió |
|---|---|
| `components/Requisitos.tsx` | **Nuevo.** Componente global. |
| `components/ordenes/FlujoSimple.tsx` | **Nuevo.** Diagnóstico y precio, aprobación del cliente, ORDEN LISTA. |
| `pages/Ordenes/Show.tsx` | Pestañas reorganizadas. |
| `pages/Ordenes/Create.tsx` | Recepción mínima. |
| `components/ordenes/TrabajoTecnico.tsx` | Botón «ORDEN LISTA». Se quitó el modal de cierre. |
| `components/ordenes/comun.tsx` | Los avisos de error no repiten la lista de faltantes. |
| `layouts/AdminLayout.tsx` | Monta el componente global de faltantes. |
| `types/operaciones.ts` | Tipos de los datos nuevos. |

**Pruebas**

| Archivo | Qué cambió |
|---|---|
| `tests/Feature/P01cFlujoTest.php` | **Nuevo.** 9 pruebas. |
| `P01TallerTest`, `P01bSimplificacionTest`, `OrdenesReparacionTest`, `Etapa15Test`, `CorreccionesFuncionalesTest` | Actualizadas a las reglas nuevas. |

## 3. Permisos del programador

- **No hizo falta cambiar permisos.** El rol `admin_programador` (`'*'`) ya recibe todas las capacidades. Eso vale para las comprobaciones del servidor (`Permisos::tiene`, `Gate`, middleware `can:`) y para las de la interfaz (`usePuede`).
- **Revisión de comprobaciones fijas por rol.** Las que quedan (`esTecnico`) solo filtran vistas: «A mi cargo» y el inicio. No limitan acciones.
- **Servicios nuevos.** Usan capacidades. El programador:
  - toma cualquier orden;
  - termina la de otro técnico (`ordenes.supervisar`);
  - carga precio y aprueba.
- **Lo que sigue valiendo para todos, incluido el programador:** stock, dinero, historial e integridad. Eso es lo que pide la consigna.
- **Permisos de otros roles:** no se modificaron. El técnico sigue sin cargar precios (regla de la etapa 16B).

## 4. Recepción

**A la vista**

- Cliente.
- Equipo: tipo y modelo.
- Tipo de trabajo.
- Descripción de la falla.
- ¿Cómo se dañó?
- Precio: un campo. Vacío significa «a cotizar».

**En «Opciones avanzadas»**

- Fallas frecuentes.
- Qué trae: porta SIM, chip y memoria, funda.
- Si enciende.
- Entrega estimada.
- Acceso.
- Autorización previa.
- Precio aproximado o máximo, y seña.
- Técnico, color, IMEI, checklist, daños y accesorios.

**Servidor**

- «¿Enciende?» sin respuesta queda «No probado».
- El acceso sin respuesta queda «No proporcionado».
- Porta SIM, chip y funda sin respuesta quedan sin registrar (`null`). Esas columnas ya admitían vacío.
- El tipo de equipo sale del modelo elegido. Si no hay modelo, es «celular».
- Si se completan, todos estos datos se guardan igual que antes.

**Marca repetida.** Se corrigió en el origen: un solo método arma el nombre, `OrdenReparacion::nombreEquipoActual()`, con la regla `Dispositivo::nombreVisible`. Lo usan el tablero y el listado. El catálogo no se modificó: las claves y las búsquedas no cambian.

## 5. Diagnóstico y precio

- **Una tarjeta, dos campos:** «Diagnóstico / trabajo a realizar» y «Precio».
  - El texto es también la descripción del presupuesto: hasta 200 caracteres en la línea y el texto completo en las observaciones.
  - El precio acepta «30000», «30.000» y «30.000,50».
- **Guardar:**
  - Crea una versión de diagnóstico solo si el texto cambió.
  - Crea o actualiza una cotización de una línea (la misma tabla y el mismo servicio de siempre).
  - Si ya se puede, la deja **pendiente de aprobación**.
  - Si no hay precio, la orden sigue «a cotizar».
- **Confirmación del equipo:** en el mismo paso, con una casilla.
- **Datos opcionales** (procedimiento, mediciones, causas, repuestos necesarios): siguen en «Datos completos → Diagnóstico». Ninguno es obligatorio.
- **Compatibilidad:**
  - El editor completo de cotizaciones sigue en «Datos completos».
  - Un precio distinto de uno ya aceptado crea una versión nueva: la aprobada se conserva y su cargo se revierte al aprobar la nueva, como antes.

## 6. «Tomar orden»

- Una sola operación con la orden bloqueada:
  - registra la asignación (usuario, fecha y hora);
  - arranca el reloj;
  - pasa la orden a «En diagnóstico», o a «En reparación» si ya estaba autorizada.
- La orden aparece en «En trabajo».
- **Cambio de P01c:** la respuesta redirige a la ficha de la orden («el reloj ya corre»).
- No pide el modelo ni un diagnóstico previo.

## 7. ORDEN LISTA

Un solo formulario en la pestaña Trabajo. El botón de la cabecera lleva a él.

- **A. Repuestos usados:** se buscan en el inventario y se ajusta la cantidad (−/+).
  - Al terminar, se descuentan con `Stock::mover`: queda el movimiento `uso_reparacion`, ligado al repuesto de la orden.
  - Se puede terminar sin repuestos.
- **B. Trabajo realizado:** un campo.
- **C. Resultado:**
  - **OK.**
  - **NO REPARADO:** pide el motivo (al menos 10 caracteres).
- **D. Control de calidad (opcional, plegado):** botón «Marcar todo verificado». Si se completa, se registra con su resultado, aunque tenga observaciones, y **no frena** la orden.
- **Transacción:**
  - Todo pasa en una transacción con la orden bloqueada. Si algo falla, no se descuenta nada.
  - Un segundo envío encuentra la orden terminada: no hay doble descuento (probado).

## 8. Estados

- **OK:** `en_reparacion → listo_para_retirar` **directo** (transición nueva).
  - Si se hizo control de calidad, pasa antes por `en_control_calidad`, que queda en el historial.
  - Desde `en_control_calidad` también se puede terminar.
- **NO REPARADO:** `sin_reparacion`, con el motivo en el historial.
- **Control de calidad:** ya no es requisito de `listo_para_retirar` en `FlujoOrden`. Tampoco lo es en «Orden lista» ni en el cambio manual de estado. Sigue exigiéndose el equipo verificado: «ORDEN LISTA» lo confirma con la casilla.
- **Entrega:** paso aparte, directo desde «Listo para retirar». Sin cambios.
- **Estadísticas:** las «reparadas» se cuentan con el prefijo de siempre, en cualquiera de las dos transiciones.

## 9. Acciones bloqueadas: llevan a la solución

**Cómo funciona**

- En el servidor, `Requisitos` junta **todos** los faltantes y los devuelve juntos en el error `requisitos`. Cada uno dice qué falta y adónde ir.
- En la interfaz, `Requisitos.tsx` (montado una sola vez en el layout) los lista con un botón por cada uno:
  - **Un campo de la ficha:** abre la pestaña, desplaza la pantalla y pone el foco en el campo.
  - **Otro módulo** (inventario): lo abre en otra pestaña.
- Lo ya cargado se conserva: los formularios recuerdan sus datos y no se recargan.

**Dónde se aplica**

| Acción bloqueada | Adónde lleva |
|---|---|
| Aprobar sin precio | Al campo de precio (el botón bloqueado lleva directo). |
| Terminar sin trabajo | Al campo «Trabajo realizado». |
| Terminar sin aprobación, o con un presupuesto pendiente | A la aprobación. |
| No reparado sin motivo | Al campo «Motivo». |
| Repuesto sin stock | A la ficha del artículo en el inventario. |
| Modelo a confirmar | Al equipo. |
| «Listo» sin el equipo verificado | Al equipo. |
| Diagnóstico vacío | Al campo. |
| Presupuesto enviado con otro precio | A la aprobación. |

**Lo que no cambió**

- La recepción ya tenía su lista de faltantes con navegación; se completaron las etiquetas.
- La entrega conserva su validación de campos: solo exige quién retira y el estado en que se entrega, y el error se muestra junto al campo.

## 10. Migraciones

Ninguna. No hubo cambios de estructura, así que no hizo falta un respaldo nuevo. No se aplicó nada en `mobilpro` ni en `mobilpro_demo`.

## 11. Pruebas y resultados

**Suite completa:** 753 de 758.

- **Fallas heredadas, las mismas de antes:** Budgets DashboardTest ×2 y ReseteoDatosTest ×2.
- **Tipos y compilación:** sin errores.

**`P01cFlujoTest` (9 pruebas)**

1. Recepción mínima.
2. Recorrido completo con el programador.
3. Control de calidad opcional, con observaciones.
4. NO REPARADO.
5. Faltantes juntos sin aplicar nada.
6. Aprobación con el precio fijo de la recepción.
7. El técnico no carga precio.
8. El programador termina una orden de otro técnico.
9. «TCL 40 SE» sin la marca repetida.

**Navegador, 390 px, programador real sin vista previa**

- **Orden 13 (OR-F-000003):**
  1. **Recepción mínima:** TCL 40 SE (la vista previa dice «TCL 40 SE»).
  2. **Tomar:** abre la ficha, queda asignada y el reloj corre.
  3. **«REPARACIÓN APROBADA» bloqueada:** lleva al campo y pone el foco.
  4. **ORDEN LISTA vacía:** lista dos faltantes; «Ir a completarlo» enfoca el campo.
  5. **Diagnóstico con $30.000:** «Presupuesto pendiente de aprobación».
  6. **Aprobación:** «CLIENTE ACEPTÓ EL PRESUPUESTO» con $, usuario, fecha y medio.
  7. **ORDEN LISTA:** 2 módulos A22 5G (stock 8 → 6, movimiento ligado), trabajo, OK y queda **Listo para retirar** sin control de calidad.
  8. **Entrega con cobro:** cargo y pago en la cuenta.
  9. **Historial:** recibido → en diagnóstico → esperando aprobación → en reparación → listo para retirar → entregado.
- **Orden 14:**
  1. Precio fijo de $20.000 al recibir.
  2. Aprobación sin otra cotización.
  3. ORDEN LISTA con el control de calidad completo, marcado con «Marcar todo».
  4. Historial: … → control de calidad → listo para retirar.
- **Orden 15:**
  1. NO REPARADO sin motivo: aparece el faltante, el botón lleva al campo y «NO REPARADO» sigue elegido.
  2. Con el motivo, la orden queda `sin_reparacion`.
- **«Datos completos»:** muestra las tarjetas completas (diagnóstico, cotizaciones, reparación, control de calidad).

**Repuesto sin stock:** cubierto por la prueba automática (el faltante lleva a la ficha del inventario). En el navegador no se forzó.

## 12. Errores y pendientes

- **Botones bloqueados en la automatización:** la herramienta de automatización trata el botón con `aria-disabled` como deshabilitado, así que se probó con un clic por script. Una persona lo toca normalmente.
- **Cabecera de trabajo:** con la orden en diagnóstico, el estado y la etiqueta dicen lo mismo («En diagnóstico» dos veces). Es anterior a P01c.
- **Tarjeta «Repuestos utilizados»:** sigue en la pestaña Trabajo, como historial y para usar repuestos durante el diagnóstico. Si se prefiere, se puede pasar a «Datos completos».
- **Catálogo:** no se quitó la marca del nombre de los modelos, porque cambiaría claves y búsquedas. El nombre se arma con la regla única.
- **Simulador:** no se probó con este flujo, porque su motor usa sus propios servicios.

## 13. Bases originales

Se tomó una huella por tabla de cada base antes y después:

- **`mobilpro`:** idéntica.
- **`mobilpro_demo`:** solo cambiaron las filas de reloj y latido del simulador (`simulacion_estado`, `simulacion_motor`, `simulacion_reloj`). Esas filas cambian solas, y pasó lo mismo en la verificación de P01. El servidor de prueba apuntaba a `mobilpro_p01` y `mobilpro_demo_s6b`.
- **Migraciones:** no se aplicó ninguna en las originales.
