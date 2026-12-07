# Etapa 16 — Diagnóstico, investigación y propuesta

Estado: **propuesta para aprobar**. No se modificó código ni datos para esta etapa. Lo único que se
hizo fue leer el proyecto y consultar (solo lectura) qué usuarios existen en la base real.

---

## 1. Estado actual del proyecto (auditoría)

| Área | Qué hay hoy | Observación para la etapa 16 |
|---|---|---|
| Usuarios | 2 cuentas reales: **id 1 — Pablo Alejandro Mansilla Ferro** (verificado, permisos `administrar` y `ver_credenciales`, sin rol) e **id 2 — Lourdes Soledad Barroso** (verificada, sin permisos ni rol). | Pablo se identifica por `id = 1`, no por el nombre. |
| Permisos | `usuario_permisos` con solo 2 permisos: `administrar` y `ver_credenciales`. | **Riesgo actual:** todo lo demás del panel (ventas, órdenes, clientes, inventario, cuentas corrientes, análisis) solo exige sesión y email verificado. Cualquier cuenta verificada, incluida una creada por el registro público, puede operar casi todo. |
| Roles | `usuario_roles` con 4 roles *informativos* (administración, recepción, técnico, ventas). No otorgan ni quitan nada. | Hay que convertirlos en roles reales (5 perfiles) sin perder la tabla. |
| Registro | Público, rediseñado en React. Sin bloqueo para usuarios con sesión. | Se cierra en 16A. |
| Recuperación / restablecimiento | Recuperar dice si el email existe; restablecer exige solo 8 caracteres. | Se corrige en 16A. |
| Sesiones | `SESSION_DRIVER=database`: la tabla `sessions` guarda `user_id`. | Permite cerrar sesiones de un usuario desde administración. |
| Correo | SMTP configurado; cola en base de datos. | Permite invitaciones por correo. Hay que confirmar que el worker de colas corre en producción (si se encolan). |
| Órdenes | `ordenes_reparacion` con 12 estados y transiciones validadas, `orden_estado_historial`, `tecnico_id` (diagnóstico) y `reparacion_tecnico_id`, cotizaciones **versionadas** (`version`, `reemplaza_id`, estados, `vencimiento`), autorizaciones con medio (`presencial`, WhatsApp, etc.), repuestos, pruebas, checklist, entrega, credenciales cifradas con registro de accesos. | Buena base: los tiempos (sección 8) se pueden **derivar del historial de estados** ya existente. Falta: prioridad, fecha prometida explícita, toma de orden con bloqueo, planificación. |
| Ventas | `ventas`, `venta_detalles`, `venta_pagos` (medio, importe, usuario), devoluciones con destino a stock o revisión, anulación con motivo. | Distingue venta de cobro (pagos). Falta caja (apertura, cierre, arqueo). |
| Cuentas corrientes | `cliente_movimientos` **append-only con reversión** (`revertido_id`), con origen polimórfico (venta, pago, cotización). | Es el patrón correcto; la contabilidad debe seguir la misma idea. Solo existe para clientes, no para proveedores. |
| Inventario | `inventario_movimientos` (tipo, origen, usuario). Artículos y equipos tienen **precio de venta, pero no costo**. Proveedores tienen `coste_usdt` por ítem. | **Sin costo no se puede calcular costo de mercadería ni margen.** Es la principal falta de datos para la parte económica. |
| Actividad | `actividades` + `actividad_lecturas` (centro de eventos), presencia en vivo, módulo Análisis. | Las notificaciones y aprobaciones de la etapa 16 deben vivir acá, no en un sistema nuevo. |
| Contabilidad | No existe. Quedan tablas de CashTrackr (`budgets`, `expenses`) que no son contabilidad de MobilPro. | Módulo nuevo; no reutilizar `expenses`. |
| Simulación | Base `mobilpro_demo` separada; modo por usuario. | Todas las pruebas de la etapa 16 se hacen ahí o en bases descartables. |
| Tests | 367 tests (365 pasan; 2 fallas heredadas de CashTrackr). | Cada subetapa agrega los suyos. |

---

## 2. Investigación

### 2.1 Hallazgos principales

1. **El ciclo de reparación de referencia es el mismo en los sistemas grandes:** recepción → diagnóstico → cotización → aceptación, renegociación o rechazo → ejecución → control → entrega y liquidación. En SAP (In-House Repair), si el cliente rechaza la cotización el equipo se devuelve; si la acepta, el trabajo se planifica, se asigna a un técnico, se ejecuta y se factura según la cotización aceptada. MobilPro ya modela casi todo ese ciclo; lo que falta es **asignación explícita, planificación y liquidación económica**, no más estados.
2. **La cotización aceptada es el documento que manda.** SAP factura contra la cotización aceptada. La Ley 24.240 (art. 21) exige que el presupuesto detalle trabajo, materiales, precios de materiales y mano de obra, tiempo de realización y plazo de aceptación, y (art. 22) que todo trabajo no previsto se **comunique antes de realizarlo**. Coincide con lo que pediste: cotizaciones inmutables y autorización adicional.
3. **En los sistemas especializados (RepairShopr y similares) la asignación de técnico es opcional y la lista de estados es configurable;** el cliente aprueba o rechaza la cotización y el taller recibe aviso. No encontré evidencia publicada de que esos sistemas aumenten la productividad en una medida concreta: las afirmaciones de ese tipo vienen de listas comerciales, así que **no las uso como argumento**.
4. **Libros contables: el patrón consolidado es "lo registrado no se modifica".** Los asientos confirmados no se editan ni borran; un error se corrige con un **asiento de reversión** enlazado al original y un asiento nuevo. Se valida débito = crédito en la aplicación **y** en la base de datos. Algunos sistemas permiten editar solo mientras el asiento está "pendiente". El costo conocido: las reversiones agregan filas que hay que filtrar en los listados.
5. **Interfaz: la "revelación progresiva"** (mostrar lo frecuente y llevar lo avanzado a una segunda capa) es un principio documentado de usabilidad para reducir errores y facilitar el aprendizaje. La recomendación es **no pasar de dos niveles**, porque con más niveles la gente se pierde. Encaja exactamente con "modo simple / modo avanzado".

### 2.2 Normativa argentina relevante para las condiciones de reparación (resumen, a revisar por un abogado)

| Tema | Qué dice | Consecuencia para MobilPro |
|---|---|---|
| Presupuesto (Ley 24.240, art. 21) | Debe incluir nombre y domicilio del prestador, descripción del trabajo, materiales con precio, mano de obra, tiempo de realización, si otorga garantía y su alcance, y plazo de aceptación. | La cotización necesita **domicilio del negocio, plazo estimado y garantía** además de lo que ya tiene. |
| Trabajos no previstos (art. 22) | Se comunican al consumidor **antes** de hacerlos (con una excepción cuando interrumpir el servicio dañaría el bien). Las transcripciones difieren en un detalle: verificar el texto oficial. | Autorización adicional obligatoria; una aceptación general no la reemplaza. |
| Garantía del servicio (art. 23) | Si en los **30 días** siguientes a la conclusión del servicio aparecen deficiencias, el prestador debe corregirlas sin costo, salvo pacto expreso y escrito en contrario. | La "garantía de reparación" legal mínima del servicio es de 30 días desde la conclusión. |
| Garantía de cosas (art. 11, texto según Ley 26.361) | **3 meses** para cosas muebles usadas y **6 meses** para las nuevas, desde la entrega; las partes pueden pactar más. | Aplica a **equipos y repuestos vendidos**, no al servicio de reparación. Los antiguos "30 días usados / 90 días nuevos" **no coinciden** con la ley vigente y no deben aplicarse. |
| Constancia de reparación y prolongación (arts. 15 y 16) | Cuando se repara bajo garantía, se entrega constancia (con fecha de entrega y de devolución) y el tiempo sin uso **prolonga** la garantía. | Las reparaciones en garantía deben generar constancia y extender el plazo. |
| Retención (CCyC, arts. 2587 y siguientes) | Quien tiene un crédito cierto y exigible vinculado a la cosa puede retenerla. | El taller puede retener el equipo hasta el pago, **pero no disponer de él**. |
| Equipos no retirados | No encontré una norma que autorice a disponer de equipos no retirados por el simple paso del tiempo. | No se programa ningún "abandono automático". Se propone solo registrar avisos fehacientes y dejar la decisión a un abogado. |
| Firma (Ley 25.506, art. 5; CCyC, art. 288) | La **firma electrónica** (casilla, trazo en pantalla) no tiene la presunción de autoría de la **firma digital**: si se desconoce, quien la invoca debe probarla. | La aceptación en pantalla se guarda como **evidencia** (texto y versión, fecha y hora, usuario, medio, trazo y huella del documento), sin presentarla como firma digital. |

La normativa provincial o municipal (por ejemplo, exhibición de precios o carteles obligatorios) depende de la localidad del local, y **necesito saber cuál es** para revisarla.

### 2.3 Funciones que conviene incorporar

- Roles reales con autorización en el backend (Policies y Gates) y auditoría de las operaciones sensibles.
- Alta de cuentas solo desde administración, con invitación por correo y cierre de sesiones.
- Asignación y **toma de órdenes con bloqueo** (actualización condicional: solo se asigna si la orden sigue libre).
- Prioridad y fecha prometida, y planificación del día o de la semana con historial.
- Tiempos derivados del historial de estados, separando las esperas del cliente y de repuestos.
- Caja diaria (apertura, movimientos, cierre y arqueo), que es lo que da "dinero disponible" real.
- Contabilidad de partida doble **generada automáticamente** desde ventas, pagos, compras, gastos y caja.
- Condiciones de reparación versionadas, con advertencias según el tipo de trabajo y aceptación registrada.

### 2.4 Funciones que conviene simplificar

- **Estados de la orden para el técnico:** hoy hay 12. Las fichas agrupan en las 6 columnas pedidas sin borrar estados (por ejemplo, "Pendiente" reúne recibido, pendiente de diagnóstico y en diagnóstico).
- **Contabilidad visible:** el día a día ve caja, cobros, gastos y saldos. El diario y el mayor viven en modo avanzado. Nadie carga asientos a mano salvo ajustes autorizados.
- **Plan de cuentas:** uno corto (alrededor de 25 cuentas) en lugar de un plan general completo.
- **Paneles:** como máximo 4 o 5 indicadores por rol, cada uno con fórmula y fuente visibles.

### 2.5 Riesgos de complejidad

- **Contabilidad sin costos:** sin costo de compra en artículos y equipos, el costo de mercadería y el margen serían inventados. Hace falta cargar costos antes (decisión 6).
- **Doble registro:** si ventas, cuentas corrientes y contabilidad registran el mismo hecho por separado, pueden diferir. Solución: el asiento contable se genera **desde** el documento de origen, con clave única `(origen_tipo, origen_id, evento)`.
- **Métricas de rendimiento mal usadas:** medir solo velocidad empuja a reparar mal. Toda métrica de técnico debe ir con retrabajos y garantías.
- **Exceso de pantallas:** riesgo real con 8 subetapas. Cada pantalla nueva debe reemplazar o integrarse a una existente.
- **Matriz de permisos demasiado granular:** 5 roles × 15 módulos × 8 acciones son 600 casillas que nadie mantiene. Propongo permisos por **capacidad** (alrededor de 35) agrupados en roles, más excepciones por usuario.

---

## 3. Arquitectura propuesta

- **Autorización:** el rol pasa a ser real (`usuario_roles`, migrado a los 5 perfiles). Cada rol trae un conjunto de **capacidades** definido en código (`app/Support/Permisos/Matriz.php`), versionado y con tests. `usuario_permisos` sigue existiendo para **excepciones individuales** (otorgar o quitar). Toda ruta del panel se valida con `Gate`/`Policy`; el frontend recibe la lista de capacidades solo para mostrar u ocultar botones.
- **Superadministrador:** se define por **id de usuario** en una tabla o ajuste protegido (no por nombre ni por rol editable). `Gate::before` le concede todo. Ningún usuario puede asignarse un rol igual o superior al propio ni modificar al superadministrador.
- **Auditoría:** una tabla `auditoria` (append-only) con actor, acción, entidad, valores anterior y nuevo (sin credenciales ni contraseñas), motivo, aprobación, IP y fecha. El centro de actividad existente muestra un resumen; el detalle queda en modo avanzado.
- **Aprobaciones:** una tabla `solicitudes` genérica (tipo, solicitante, entidad, cambio propuesto en JSON, motivo, estado, resolutor, resolución). Se usa para cambios de planificación, descuentos, anulaciones y trabajos adicionales internos. Se notifica por `actividades`, sin duplicar avisos (clave única por solicitud).
- **Tiempos:** sin contadores guardados. Se calculan del `orden_estado_historial` (hora del servidor) y se clasifica cada estado como *taller*, *espera de cliente* o *espera de repuesto*. Para el tiempo laboral se reutiliza el horario del negocio de la etapa 15.
- **Contabilidad:** `cuentas_contables`, `asientos` y `asiento_lineas`, más `cajas` y `caja_movimientos`. Los asientos se generan por un servicio único (`Contabilizador`) en la misma transacción que el documento de origen.

## 4. Matriz preliminar de roles

V = ver, C = crear, E = editar, A = aprobar, N = anular, X = exportar, Adm = administrar. "Propio" = solo lo suyo.

| Módulo | Admin programador | Socio | Vendedor | Técnico | Asistente |
|---|---|---|---|---|---|
| Usuarios y roles | Adm | V | — | — | — |
| Ajustes técnicos y simulación | Adm | — | — | — | — |
| Ajustes de negocio (horarios, condiciones, plan de cuentas) | Adm | V, A | — | — | — |
| Clientes | Adm | V, X | V, C, E | V | V, C, E |
| Órdenes: recepción | Adm | V | C, E | V | C, E |
| Órdenes: diagnóstico y reparación | Adm | V | V | C, E (asignadas o tomadas) | V |
| Órdenes: tomar | Adm | — | — | C | — |
| Cotizaciones | Adm | V, A | C, E | C (borrador) | V |
| Precios de venta | Adm | E, A | V | — | V |
| Ventas | Adm | V, N, X | C, V (propio y del día) | — | — |
| Cobros y pagos | Adm | V, N | C | — | C (solo cobro de entrega) a definir |
| Devoluciones | Adm | A | C (requiere aprobación) | — | — |
| Inventario | Adm | V, X | V | V, C (consumo de repuestos) | V |
| Planificación | Adm | V, E, A | V, E | V, solicitar | V, solicitar |
| Credenciales de equipos | Adm | — | — | V (con registro, en órdenes asignadas) | — |
| Rendimiento | todo | todo | propio | propio | propio |
| Desempeño económico | V, X | V, X | — | — | — |
| Contabilidad y caja | Adm | V, A, X | caja: C (cobros) | — | — |
| Auditoría | V, X | V | — | — | — |

Las celdas "a definir" son decisiones tuyas (sección 10).

## 5. Flujos de trabajo principales

1. **Alta de cuenta:** el administrador crea la cuenta (nombre, email, rol) → se envía una invitación con un enlace firmado que vence → el usuario elige su contraseña con las mismas reglas que el registro → el email queda verificado al usar el enlace.
2. **Toma de orden:** el técnico pulsa "Tomar" → `UPDATE … WHERE tecnico_id IS NULL` → si otro la tomó antes, ve "Ya la tomó X" → se registra en el historial y en la auditoría.
3. **Cambio de planificación:** quien tiene permiso reordena y queda historial (orden anterior y nuevo). Quien no lo tiene crea una solicitud con motivo → se notifica a administración y socios → se aprueba o rechaza → si se aprueba, se aplica y queda vinculada.
4. **Cotización:** borrador → enviada (inmutable) → aprobada o rechazada con medio y evidencia → si hay trabajo adicional, nueva versión que reemplaza a la anterior y nueva autorización.
5. **Venta y cobro:** venta confirmada → asiento (cuenta del cliente contra ventas) → pago → asiento (caja o banco contra cuenta del cliente) → movimiento de caja. Anular genera reversiones, no borra.

## 6. Modelo de datos (nuevas tablas o columnas, preliminar)

- `users`: `activo` (bool) y `desactivado_at`. Nunca se borra un usuario con historial.
- `usuario_roles.rol`: pasa a `admin`, `socio`, `vendedor`, `tecnico` o `asistente`, con mapeo de los valores viejos.
- `superadministradores (user_id)`: una fila, id 1.
- `auditoria`, `solicitudes`.
- `ordenes_reparacion`: `prioridad`, `fecha_prometida`, `tomada_por`, `tomada_at`.
- `planificaciones` y `planificacion_items` (fecha o período, orden, posición) y `planificacion_historial`.
- Costos: `costo` en artículos y equipos, y `costo_unitario` en `venta_detalles` y `orden_repuestos` (costo histórico al momento del uso).
- `cuentas_contables`, `asientos` (número, fecha, concepto, origen, usuario, `revierte_id`), `asiento_lineas` (cuenta, debe, haber).
- `cajas` y `caja_movimientos`, `proveedor_movimientos` (cuenta corriente de proveedores, igual que la de clientes).
- `condiciones_versiones` (texto, versión, vigente desde), `clausulas` (procedimiento, texto, versión) y `orden_aceptaciones` (orden, versión, cláusula, aceptó o rechazó, medio, usuario, fecha y hora, huella SHA-256 del texto, trazo opcional).

## 7. Modelo contable recomendado

- **Partida doble, solo para gestión interna.** No reemplaza la contabilidad fiscal ni emite comprobantes fiscales. Se aclara en la pantalla.
- **Plan de cuentas corto** (propuesta): Caja, Bancos y billeteras, Deudores por ventas, Mercaderías, Proveedores, Ventas de productos, Ingresos por servicios de reparación, Costo de mercadería vendida, Repuestos consumidos, Gastos (alquiler, servicios, sueldos, otros), Ajustes de redondeo y Resultado del ejercicio. Las cuentas finales las definís vos o tu contador.
- **Reglas:** cada asiento debe balancear (validación en PHP y en la base de datos). Una vez confirmado es inmutable (trigger). Las correcciones se hacen con reversión más un asiento nuevo. Clave única por documento de origen y evento, para no contabilizar dos veces. Los períodos cerrados no admiten asientos con fecha anterior.
- **Indicadores** (cada uno con fórmula visible):
  - **Facturado:** suma de ventas y servicios confirmados.
  - **Cobrado:** suma de pagos.
  - **Margen bruto:** ventas menos costo de mercadería y repuestos.
  - **Resultado:** ingresos menos costos y gastos.
  - **Disponible:** saldo de caja más bancos.
  - **Por cobrar** y **por pagar:** saldos de las cuentas corrientes.
- **Atribución por persona sin duplicar:** cada ingreso se reparte entre participantes (vendedor que vendió o recibió, técnico que reparó) solo como **contribución informativa**. El total de la empresa no se suma por persona. No hay comisiones hasta que definas reglas.

## 8. Modelo de indicadores de rendimiento

| Rol | Indicador | Fórmula | Fuente |
|---|---|---|---|
| Vendedor | Ventas del día, importe, ticket promedio | cantidad y suma de ventas no anuladas; importe / cantidad | `ventas` |
| Vendedor | Órdenes creadas, clientes atendidos | conteo por `recibido_por`; clientes distintos en ventas y órdenes | órdenes, ventas |
| Técnico | Tomadas, terminadas, en curso | conteo por `tomada_por` y transición a listo o sin reparación | historial |
| Técnico | Tiempo de taller | suma de períodos en estados de taller (excluye esperas) | historial |
| Técnico | Retrabajo | órdenes del mismo equipo e IMEI que reingresan en ≤ 30 días por la misma falla | órdenes |
| Técnico | Cumplimiento de plazo | terminadas antes de `fecha_prometida` / terminadas con fecha | órdenes |
| Asistente | Recepciones, entregas, clientes nuevos | conteos por usuario | órdenes, entregas, clientes |
| Socio y admin | Todo lo anterior por período y comparación | idem | idem |

## 9. Diseño de paneles

Un mismo `/panel` que elige la vista según el rol. Arriba siempre las **acciones** (Nueva venta, Nueva orden, Tomar orden, Aprobar). Debajo, "requiere atención" (lista corta). Al final, 3 o 4 indicadores del día. El modo avanzado agrega filtros, comparación de períodos y desglose. El reloj va en el encabezado, con la hora del servidor sincronizada al cargar.

## 10. Decisiones que necesito de vos (no las invento)

1. **Lourdes Soledad Barroso (id 2):** ¿qué rol tiene?
2. **Cobros:** ¿el asistente puede cobrar al entregar un equipo?
3. **Descuentos y devoluciones:** ¿hasta qué importe o porcentaje puede un vendedor sin aprobación?
4. **Garantías comerciales:** ¿qué plazo ofrecés por encima del mínimo legal (30 días para el servicio; 3 o 6 meses para cosas usadas o nuevas)?
5. **Equipos no retirados:** ¿qué procedimiento querés (avisos, plazos) para que lo revise un abogado?
6. **Costos:** ¿quién carga el costo de compra de artículos y equipos, y en qué moneda (los proveedores están en USDT)?
7. **Plan de cuentas:** ¿lo arma tu contador o usamos la propuesta corta?
8. **Localidad del negocio**, para revisar la normativa provincial y municipal.
9. **Texto de condiciones:** no tengo en este repositorio el texto base de condiciones que mencionás ("el que entregué en esta conversación"). Necesito que lo pegues de nuevo.

## 11. Plan de etapas (orden propuesto)

Mantengo tu orden con un cambio: **16A y 16B van juntas como 16A**. Cerrar el registro sin roles reales no resuelve el riesgo actual, porque cualquier cuenta verificada ya opera todo.

| Etapa | Contenido | Depende de | Requiere migración de datos reales |
|---|---|---|---|
| **16A** | Cierre de registro público, cuentas desde administración (invitación, activar o desactivar, cerrar sesiones), recuperación neutral, restablecimiento con reglas del registro, 5 roles y capacidades, superadministrador por id, Policies en todas las rutas, auditoría básica | — | Sí: asignar Pablo como superadministrador y rol de Lourdes (2 filas). Respaldo previo. |
| 16B | Paneles por rol, reloj, modo simple o avanzado (preferencia guardada) | 16A | No |
| 16C | Fichas de técnico, toma de órdenes con bloqueo, prioridad, fecha prometida, planificación y solicitudes | 16A | Columnas nuevas, nulas |
| 16D | Tiempos y rendimiento individual | 16C | No |
| 16E | Costos, caja, partida doble automática, cuentas corrientes de proveedores, indicadores económicos | 16A; decisiones 6 y 7 | Columnas de costo nulas; asientos solo desde la fecha de inicio (sin inventar el pasado) |
| 16F | Condiciones y cláusulas versionadas, aceptación y evidencia, presupuesto ampliado y garantías | decisiones 4, 5, 8 y 9 | No |
| 16G | Integración de notificaciones, desempeño económico, auditoría completa, pruebas de punta a punta | todas | No |

## 12. Plan de pruebas

Cada subetapa agrega tests Pest de backend (permitido y denegado por rol y por ruta, concurrencia en la toma de órdenes, balance e inmutabilidad de asientos, idempotencia, versionado de condiciones) y pruebas en navegador de escritorio y móvil en bases descartables. Al final se corre `inventario:integridad` contra la base real. **Una función no se considera terminada por verse bien:** tiene que pasar sus tests.

---

## Fuentes

- Ley 24.240 (texto oficial): https://www.argentina.gob.ar/normativa/nacional/ley-24240-638/texto
- Ley 26.361 (reforma, art. 11): https://www.argentina.gob.ar/normativa/nacional/ley-26361-139252/texto
- Decreto 1798/94: https://www.argentina.gob.ar/normativa/nacional/decreto-1798-1994-13734/texto
- Transcripción arts. 21 a 23 (Infoleg, vía Neuquén): https://proteccionalconsumidor.neuquen.gob.ar/wp-content/uploads/2026/09/Ley-Nacional-N%C2%B0-24240-1.pdf
- Derecho de retención, CCyC arts. 2587 y siguientes: https://codigocivilonline.com.ar/derecho-de-retencion-arts-2587-a-2593
- Ley 25.506 de firma digital: https://www.argentina.gob.ar/normativa/nacional/ley-25506-70749/texto
- SAP In-House Repair: https://learning.sap.com/courses/implementing-in-house-service-processes-in-sap-s-4hana-cloud-public-edition-service/explaining-the-process-steps-for-in-house-repairs_a5ddc919-9c1b-435b-b031-d413d9182f6c
- RepairShopr (funciones y tickets): https://www.repairshopr.com/features — https://feedback.repairshopr.com/knowledgebase/articles/1851781-tickets
- Inmutabilidad de libros: https://www.moderntreasury.com/journal/enforcing-immutability-in-your-double-entry-ledger — https://docs.frappe.io/erpnext/immutable-ledger-in-erpnext — https://martinfowler.com/eaaDev/ReversalAdjustment.html
- Revelación progresiva: https://ixdf.org/encyclopedia/progressive_disclosure.html — https://www.nngroup.com/videos/progressive-disclosure/

Limitaciones: no consulté manuales de Oracle ni de PRONTO Xi. Algunas transcripciones de la Ley 24.240 difieren en el art. 22: hay que verificar contra Infoleg o el Boletín Oficial antes de redactar las condiciones.
