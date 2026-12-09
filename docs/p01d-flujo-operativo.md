# P01d — Corrección del flujo operativo y simplificación definitiva

Fecha: 08/12/2026. Sin commit, sin push, sin migraciones. P02 no se inició. Simulador sin tocar.

## 1. Problemas encontrados

- **Motivos obligatorios.** Había motivos obligatorios en:
  - liberar (mínimo 5 caracteres);
  - «Sin reparación» y «No reparado» (mínimo 10);
  - excepción administrativa (mínimo 10);
  - devolver repuesto o dinero;
  - pedir cambios de pacto o de datos protegidos;
  - rechazar solicitudes.

  En la interfaz, varios botones quedaban deshabilitados hasta escribir el motivo.
- **Liberar órdenes.** Solo el técnico dueño de la orden podía liberarla: el programador no podía liberar la orden de otro.
- **Precio informado al recibir.** No contaba como aceptación. Una orden con precio fijo pedía «REPARACIÓN APROBADA» otra vez y, al tomarla, quedaba en diagnóstico.
- **Patrón de desbloqueo.** Estaba escondido en «Datos completos → Acceso al dispositivo», detrás de un botón.
- **Preguntas de recepción.** Porta SIM, chip y memoria, funda y «enciende» solo se veían en Datos completos.
- **«Otro».** No pedía qué trabajo era. El detalle de los tipos se perdía al editarlos en la ficha (`sync` sin aclaración).
- **Fotos.** Estaban en Datos completos. El control de calidad estaba en Datos completos, no en Checklist.
- **REGISTRAR ENTREGA.** Solo existía dentro de «Pagos y entrega».
- **Información repetida:**
  - el estado y la etiqueta del sector, en la cabecera y en la tarjeta;
  - técnico y fecha, en el resumen y en la cabecera;
  - «Otro (…)» en lugar del trabajo;
  - trabajo realizado y diagnóstico, escritos dos veces.
- **Error heredado de P01c.** En «Cambiar estado», el bloqueo de «Listo para retirar» mostraba el JSON interno de requisitos.
- **Test roto de P01c.** El test de Etapa 15 borraba una orden que tenía historial; el historial es de solo agregado.

## 2. Archivos modificados

**Servidor**
- `app/Support/Ordenes/`: FlujoOrden, Tecnicos, TallerOrden, TrabajoTecnico, DatosProtegidos, Pactos, SectoresTaller, TableroTaller.
- `app/Models/`: TipoTrabajo, OrdenReparacion.
- `app/Http/Controllers/Panel/Ordenes/`: TableroController, OrdenControlController, OrdenAccionController, PactadasController, OrdenController.
- `app/Http/Requests/OrdenRequest.php`.

**Interfaz**
- `resources/js/components/ordenes/`: FlujoSimple, TrabajoTecnico, CredencialOrden, PagosEntrega, TarjetaOrden, Correcciones, CambioEstado, PactoOrden, Responsabilidad, Taller, `recepcion/TiposTrabajoAgrupados`.
- `resources/js/pages/Ordenes/`: Show, Create.
- `resources/js/types/operaciones.ts`.

**Tests**
- Nuevo: `tests/Feature/P01dFlujoTest.php` (6 tests).
- Ajustados a las reglas nuevas: CorreccionesFuncionales, Etapa15, Etapa17b, Etapa17d, Etapa18, OrdenesReparacion, P01Taller, P01cFlujo.

## 3. Cambios de interfaz

**Cabecera de trabajo**
- Estado, sin la etiqueta repetida.
- **REGISTRAR ENTREGA**: botón verde grande, debajo del estado.
- Cliente, equipo y la falla («Cambio de FPC»).
- Técnico responsable y fecha prometida.
- Respuestas de la recepción, como chips.
- Patrón de desbloqueo.
- Acciones de la orden.

**Resumen superior**
- Ya no repite técnico ni fecha: queda el enlace «Cambiar técnico o fecha».

**Pestañas**
- **Trabajo:**
  - Diagnóstico y precio.
  - Aprobación, solo cuando hay que decidir. Si ya hay aceptación se ve una línea verde.
  - Repuestos utilizados, si hay alguno.
  - ORDEN LISTA: trabajo realizado y resultado.
- **Notas e historial:** notas, fotografías, historial de estados e historial de responsables (ahora siempre visible).
- **Checklist:** checklist técnico y control de calidad opcional.
- **Datos completos:** recepción, equipo, acceso, datos protegidos, diagnóstico detallado, cotizaciones, reparación y pacto.
- **Pagos y entrega:** sin cambios.

**Tablero**
- Las tarjetas listas para retirar (o sin reparación) tienen «REGISTRAR ENTREGA».
- El estado ya no se repite.
- «Otro» se muestra con su detalle.

## 4. Cambios de lógica

- `FlujoOrden::tieneAutorizacion`:
  - un presupuesto aprobado cuenta como aceptación;
  - también la cuentan el precio fijo de la recepción y la autorización previa, salvo que exista un presupuesto rechazado, o uno abierto (borrador, enviado o pendiente) en el caso del precio fijo.
- `FlujoOrden::aceptarPrecioRecibido`:
  - al pasar a «Listo para retirar» registra **una sola vez** el presupuesto de una línea con el precio fijo, aprobado («Precio aceptado al recibir»);
  - así queda el cargo en la cuenta corriente y la entrega cobra bien;
  - si ya hay un presupuesto, no hace nada (sin duplicados);
  - no corre para el sistema ni para el simulador.
- Al tomar una orden con precio, pasa directo a «En reparación».
- `FlujoOrden::disponibles`: los requisitos se muestran como texto legible.

## 5. Correcciones de permisos

- **Liberar:** lo puede hacer quien tiene la orden, quien puede asignar y el Admin programador. Los demás roles no cambian.
- No se tocaron capacidades de ningún rol.

## 6. Cambios de recepción

- **«Otro»** pide «Detallar trabajo a realizar» (hasta 255 caracteres). Ese texto:
  - es la falla de la cabecera y del tablero;
  - completa el diagnóstico y el trabajo realizado;
  - es la descripción del presupuesto automático.
- **Sin migraciones:** «Otro» se reconoce por su nombre. Su id, su clave y las estadísticas por tipo siguen iguales.
- **Edición en la ficha:** ahora conserva y permite cambiar el detalle.
- **Tipos de trabajo y fallas frecuentes:** se superponen en «humedad», «señal», «Wi-Fi», «placa» y «software». No se borró nada:
  - las fallas frecuentes siguen en Opciones avanzadas;
  - en la base real no tienen usos (0 órdenes).

## 7. Correcciones de autorización

- **Orden con precio:**
  - sin botón «REPARACIÓN APROBADA»;
  - se ve «CLIENTE ACEPTÓ EL PRECIO» y sigue la reparación.
- **Orden sin precio:**
  - se cotiza;
  - aparece «REPARACIÓN APROBADA» (con el medio) y «El cliente no aceptó».
- **Presupuesto aceptado:** se ve «CLIENTE ACEPTÓ EL PRESUPUESTO» y no se vuelve a pedir.
- **Presupuesto rechazado:** el registro se conserva y la reparación queda bloqueada.
- **Un solo presupuesto por orden**, con las versiones de antes.

## 8. Ubicación del patrón

- **Dónde está:** en la cabecera de la ficha, visible al abrir la orden.
- **Quién lo ve:** cualquiera autorizado para verlo (con `credenciales.ver`, o quien trabaja, recibe o edita órdenes), sin pedir la contraseña.
- **Registro:** cada apertura de la ficha registra una consulta en `orden_credencial_accesos`.
- **PIN y contraseña no se muestran.** En la cabecera hay un botón «Ver (pide tu contraseña)», con los mismos controles de siempre: permiso y confirmación de contraseña. Un técnico sin permiso recibe 403.

## 9. Fotos movidas

Ahora están en «Notas e historial → Fotografías (privadas)»: agregar, ver y consultar. Las fotos y sus relaciones existentes no cambiaron.

## 10. Botón de entrega

- **Dónde aparece:** «REGISTRAR ENTREGA» está en la cabecera de la ficha, en la tarjeta del tablero (abre la ficha con el formulario ya abierto mediante `#entregar`) y en «Pagos y entrega».
- **Qué abre:** es el mismo formulario de siempre: equipo, estado, conformidad, quién retira, pago y garantía.
- **Sin duplicados:** la entrega sigue siendo una operación independiente, sin pagos ni movimientos duplicados.

## 11. Migraciones aplicadas

**Ninguna.** P01d no cambia el esquema.

## 12. Respaldo y SHA256

- **Archivo:** `Desktop/MobilPro-respaldos/mobilpro-20261208-1153-antes-p01d.dump`, con su `.sha256` al lado.
- **SHA256:** `7ab9d909b46044852bca483bbae30fdc51a1e4ae8a641fc823bf99a606f0da92`.
- **Verificación:** el `sha256sum -c` dio OK, y el dump tiene las 96 tablas, igual que la base.
- **Copia de prueba:** se restauró en la copia descartable `mobilpro_p01d`. El conteo de filas por tabla es idéntico al de `mobilpro`.

## 13 y 14. Pruebas ejecutadas y resultados

**Automáticas**
- Suite completa: 760 de 764. Las 4 fallas son heredadas y no se tocaron: Budgets DashboardTest ×2 y ReseteoDatosTest ×2.
- P01dFlujoTest: 6 de 6.
- tsc: OK. Build: OK.

**Navegador**
- Sobre `mobilpro_p01d`, a 390 px.
- Con la cuenta real del PROGRAMADOR (usuario 1), con una contraseña temporal puesta solo en la copia y sin vista previa de rol.

| # | Prueba | Resultado |
|---|---|---|
| 1 | Acceso a todas las operaciones | OK. Hizo todas las acciones del flujo, y Contabilidad, Caja, Gastos, Reseteo y Usuarios respondieron 200. Sin vista previa activa. |
| 2 | Liberar sin motivo | OK, desde el tablero. Se registró «liberar» con usuario y hora, sin motivo. |
| 3 | Cambiar responsable sin motivo | OK. Se asignó a Lourdes y se volvió a asignar, sin motivo, con registro. |
| 4 | Cambiar estado sin motivo | OK. En reparación → Control de calidad → En reparación, con historial y usuario. |
| 5 | Preguntas de recepción | OK. Chips en la cabecera: porta SIM Sí, chip No, funda Sí, enciende Sí. |
| 6 | Patrón inmediato | OK. Se ve en la cabecera sin pedir la contraseña; la consulta quedó registrada. |
| 7 | «Otro» con «Cambio de FPC» | OK. Aparece el campo «Detallar trabajo a realizar». |
| 8 | Descripción sin repetir | OK. Diagnóstico, trabajo realizado, presupuesto y entrega toman «Cambio de FPC». |
| 9 | Con precio, sin otra autorización | OK. «CLIENTE ACEPTÓ EL PRECIO», sin botón; al tomarla pasó directo a «En reparación». |
| 10 | Sin precio, cotizar | OK. Presupuesto v1 de $25.000 pendiente, y la orden pasó a «Cotizado». |
| 11 | Aceptar presupuesto | OK. «CLIENTE ACEPTÓ EL PRESUPUESTO», un solo presupuesto, un cargo, y la orden quedó «En reparación». |
| 12 | Fotos desde Notas | OK. Una foto agregada y visible. |
| 13 | Terminar con OK | OK. |
| 14 | Directo a «Listo para retirar» | OK. |
| 15 | REGISTRAR ENTREGA inmediato | OK, en la cabecera y en la tarjeta. La tarjeta abre el formulario directo. |
| 16 | Registrar la entrega | OK. Orden entregada; la credencial se borró sola. |
| 17 | Sin duplicados | OK. Un pago, un cargo y un pago en la cuenta corriente, un movimiento de caja, saldo 0. Un solo presupuesto. |
| 18 | Historial completo | OK. Estados con usuario y hora, resultado, entrega e historial de responsables. |

**Correcciones hechas durante la prueba en navegador**
- JSON en «Cambiar estado».
- «Otro (…)» en la revisión de recepción y en la tarjeta.
- Estado repetido en la tarjeta.
- Técnico y fecha repetidos en el resumen.
- Botón de entrega más arriba.
- El trabajo realizado parte del diagnóstico.

## 15. Problemas pendientes

- **Motivos de finanzas y ventas (sin cambiar).** Siguen obligatorios por decisión conservadora:
  - anular ventas y devoluciones de venta;
  - reversiones de caja, cuenta corriente y contabilidad;
  - ajustes de stock;
  - desactivar usuarios.

  Son correcciones contables fuera del flujo de órdenes. Si querés que también sean opcionales, es un cambio aparte.
- **Solicitudes de cambio de datos protegidos.** Sin motivo, se guardan con el motivo vacío: la columna no admite nulos y no se migró.
- **Aclaraciones.** «Pedir aclaración» sigue exigiendo la pregunta: es el contenido de la acción, no un motivo.
- **Título de la página en móvil.** Con el reloj visible, el título de la barra superior se corta.
- **Precio rango y máximo.** No cuentan como aceptación; solo el precio fijo y la autorización previa.

## 16. Bases distintas de «mobilpro»

- **`mobilpro`:** huella completa idéntica antes y después, y contadores de escritura sin cambios. Solo se leyó y se respaldó.
- **`mobilpro_p01d`:** copia nueva y descartable. Ahí se puso la contraseña temporal del usuario 1 y se hicieron las pruebas.
- **`mobilpro_demo`:** cambió, pero **no por P01d**. Lo escribe el motor de simulación del usuario: `artisan simulacion:motor --desde-panel`, conectado desde el 07/12 22:17, con reloj simulado. El servidor de prueba de P01d apuntó sus dos conexiones (principal y demo) a `mobilpro_p01d`; el router rechazaba cualquier otra base. No se detuvo el motor porque no es un proceso de esta tarea.
- **Las otras 17 bases:** contadores de escritura sin cambios.
