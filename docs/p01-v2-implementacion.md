# P01: nueva versión integral

Implementación del 08/12/2026 sobre el proyecto oficial (`C:\Users\Usuario\Desktop\MobilPro`, rama `fix/vite-lan-access`) y la base real `mobilpro`. Sin commit ni push.

## 1. Archivos modificados

**Servidor**
- `app/Http/Controllers/Panel/Ordenes/OrdenAccionController.php`: en la entrega, la conformidad es obligatoria; el estado en que se entrega pasa a ser opcional; los trabajos realizados se toman del técnico.
- `app/Http/Controllers/Panel/Ordenes/OrdenController.php`: cada fila del listado trae `precio` y `entregada` (fecha y medios de cobro).
- `app/Support/Ordenes/TallerOrden.php`: si el estado en que se entrega queda vacío, se guarda un texto según el resultado de la orden («Reparado.», «Se devuelve sin reparar.» o «Orden cancelada: se devuelve el equipo.»).
- `routes/web.php`: 5 rutas del chat.

**Interfaz**
- `resources/js/pages/Ordenes/Create.tsx`: recepción simplificada; precio, modalidad, tipo de orden y seña en un solo bloque.
- `resources/js/components/ordenes/recepcion/ImagenWhatsApp.tsx`: un solo botón «Enviar por WhatsApp».
- `resources/js/components/ordenes/TrabajoTecnico.tsx`: cabecera unificada, tipo de orden, precio y saldo, cartel ENTREGADA.
- `resources/js/pages/Ordenes/Show.tsx`: pestañas con forma de pestañas del navegador; «ORDEN LISTA» fija debajo de cualquier pestaña; resumen unificado.
- `resources/js/components/ordenes/PagosEntrega.tsx`: formulario de entrega.
- `resources/js/components/ordenes/Responsabilidad.tsx`: las observaciones internas pasan a ser el chat de la orden.
- `resources/js/components/ordenes/TarjetaOrden.tsx`: insignia ENTREGADA en el tablero.
- `resources/js/pages/Ordenes/Index.tsx`: tarjetas con jerarquía y datos de entrega.
- `resources/js/types/operaciones.ts`.
- `resources/js/layouts/admin/navigation.tsx`: entrada «Chat del taller» en el menú.

## 2. Componentes nuevos

- `database/migrations/2026_12_17_100000_p01_chat_interno.php`
- `app/Models/ChatMensaje.php`: mensajes de solo agregado; no se modifican ni se borran.
- `app/Support/Chat/ChatInterno.php`
- `app/Http/Controllers/Panel/Chat/ChatController.php`
- `resources/js/components/chat/Chat.tsx`
- `resources/js/pages/Chat/Index.tsx`
- `tests/Feature/P01v2Test.php`: 10 pruebas que cubren los 24 escenarios en su parte de servidor.
- En `Create.tsx`: el componente `Desplegable`.
- En `TrabajoTecnico.tsx`: `TipoOrden`, `PrecioOrden` y `Entregada`.

## 3. Funcionalidades modificadas

**A. Recepción**
- La descripción de la falla va primero.
- Los botones de tipo de trabajo agregan su nombre al texto, y lo quitan al desmarcarlos. Con «Otro», se agrega la aclaración escrita.
- «¿Cómo se dañó?» y las fallas frecuentes pasan a un desplegable dentro del mismo recuadro.
- Precio en un solo recuadro: el importe se escribe directo. Un desplegable reúne la modalidad (A cotizar, Fijo, Aproximado o Máximo), el tipo de orden con la autorización previa, y la seña con su medio de pago y el saldo restante.
- La lógica financiera no cambió.

**B. WhatsApp**
- Hay un solo botón, «Enviar por WhatsApp».
- **Con Web Share** (celular por HTTPS), la imagen y el texto van juntos a WhatsApp.
- **Sin Web Share**, el botón:
  - abre el chat del cliente con el mensaje escrito;
  - descarga la imagen;
  - la copia al portapapeles, si el navegador lo permite;
  - indica cómo adjuntarla.
- Nunca se afirma que se envió.
- Quedan además los enlaces «Abrir chat sin imagen» y «Solo descargar la imagen».

**C. Tipo de orden**
- Se ve en letras grandes en la cabecera, separado del estado. Puede ser:
  - REPARACIÓN AUTORIZADA;
  - ESPERANDO APROBACIÓN;
  - NO AUTORIZADA;
  - DIAGNÓSTICO Y COTIZACIÓN.
- Sale de lo ya registrado (precio fijo, autorización previa o presupuesto). No se guarda aparte.
- La cabecera única reúne: tipo, estado, número, cliente, botón «WhatsApp del cliente», equipo, falla, precio, lo pagado y lo que resta, y la entrega.

**D. Pantalla de trabajo**
- Las 5 pestañas tienen la misma forma, como las del navegador.
- «ORDEN LISTA» (repuestos, trabajo realizado, resultado, confirmación del equipo y control de calidad opcional) queda fija debajo de cualquier pestaña. No es un desplegable.
- Un resultado OK sigue pasando directo a «Lista para retirar».

**E. Chat**
- **Chat de la orden:** son sus observaciones internas, guardadas en `orden_notas`, con autor, fecha y hora.
- **Chat global** («Chat del taller», en el menú):
  - mensajes y avisos, guardados en `chat_mensajes`;
  - todas las notas de las órdenes, cada una con el enlace a su orden.
- Todo se guarda en la base.
- La pantalla se actualiza cada 5 segundos mientras está visible.
- Pueden enviar avisos quienes supervisan el taller y el programador.

**F. Entrega**
- La única confirmación obligatoria nueva es «El cliente revisó el equipo y está conforme». Sin ella, el botón «Entregar equipo» no se habilita y el servidor la rechaza.
- Los trabajos realizados se muestran tal como los registró el técnico y no se vuelven a escribir.
- El estado en que se entrega pasa a ser opcional.
- Cobros parciales y con varios medios: sin cambios.
- Una vez entregada, la ficha muestra el cartel **ENTREGADA** con:
  - su situación: Pagada, Pago parcial o Con deuda;
  - quién retiró y quién entregó;
  - lo cobrado, el medio y el saldo.

**G. Listados**
- Cada tarjeta muestra, en este orden: estado, número, cliente, modelo, precio y falla.
- En las entregadas se agregan: situación de pago, cobrado, saldo, medio y fecha de entrega.
- En el tablero, las entregadas llevan la insignia ENTREGADA.

## 4. Tablas y columnas

- **Nueva tabla `chat_mensajes`:**
  - `id`;
  - `user_id`, con FK a `users`;
  - `tipo` (mensaje o aviso);
  - `texto`;
  - `created_at`, con índice.
- No se modificó ninguna tabla existente.
- El chat de las órdenes reutiliza `orden_notas`.
- El tipo de orden, la conformidad (`orden_entregas.conformidad`), las señas y la modalidad de precio ya existían.

## 5. Migraciones ejecutadas

- **En `mobilpro`:** solo `2026_12_17_100000_p01_chat_interno`, aplicada por su ruta, en 93 ms.
- **Sin aplicar:** las dos migraciones pendientes del simulador (`2026_12_12_…` y `2026_12_13_…`). No son parte de esta versión.

## 6. Validaciones y resultados

**Técnicas**
- `tsc`: sin errores.
- Build: correcto.
- Suite completa: 770 de 774. Las 4 fallas ya existían antes de esta versión: Budgets/DashboardTest ×2 y ReseteoDatosTest ×2.
- P01v2Test: 10 de 10.
- Pint y Prettier aplicados.
- ESLint no aplica: el proyecto no tiene configuración.

**Funcionales en el servidor (P01v2Test)**

| Escenarios | Qué se comprobó | Resultado |
|---|---|---|
| 1–4 | Órdenes a cotizar, fijo, aproximado y máximo, sin cobros ni cargos | OK |
| 5 | Una sola seña registrada; saldo = precio − seña | OK |
| 6 | El comprobante no incluye el PIN | OK |
| 7–8 | Tipo de orden según precio y autorización | OK |
| 9–13 | Diagnóstico, aprobación, repuesto con descuento de stock y movimiento de inventario, OK que lleva a «Lista para retirar», un solo presupuesto y un solo cargo | OK |
| 14–15 | Chat de la orden con autor y hora, visto por otros usuarios; la ruta anterior de notas sigue funcionando | OK |
| 16 | Chat global con mensaje, aviso (el vendedor no puede enviar avisos) y notas con enlace | OK |
| 17–19 | Sin conformidad no hay entrega ni cobro; el trabajo del técnico no se reemplaza | OK |
| 20–23 | Pagada, pago parcial y con deuda; el listado muestra cobrado, medio, saldo y fecha, y las entregas no se modifican | OK |
| 24 | El programador entra a todo; un usuario sin rol no puede usar el chat | OK |

**Visual**
- Se probó en un entorno de validación descartable: base SQLite temporal, vacía, en `127.0.0.1:8098`, a 390 px.
- Recorrido: recepción, revisión, WhatsApp, ficha, tomar la orden, chat, ORDEN LISTA, entrega con pago parcial, ENTREGADA, listado de entregadas y chat del taller.
- Sin errores de consola ni del servidor.
- Correcciones hechas durante esa prueba:
  - el pendiente de pago no tenía en cuenta la seña antes de cargar el precio;
  - la etiqueta del sector repetía el tipo de orden;
  - «Pago parcial» se ve ahora en ámbar.

**Integridad**
- La huella por tabla de `mobilpro` antes y después de migrar es idéntica: solo cambian `chat_mensajes` (nueva, vacía) y `migrations` (49 → 50).
- Ninguna orden, pago, movimiento de tesorería, foto, observación ni historial cambió.

## 7. Estado de la base real

- **Respaldo previo a la migración:** `Desktop/MobilPro-respaldos/mobilpro-20261208-1540-antes-p01v2.dump`, con su `.sha256` al lado.
  - SHA256: `708b09d61e6a2cbcde40483b018c9d10bd8de3af963d714074c4ad059a37123e`.
  - Verificado: tiene las 96 tablas, igual que la base.
- **Respaldo anterior del mismo día:** `mobilpro-20261208-1338-p01d-oficial.dump`. No se sobrescribió.
- **Comprobaciones posteriores sobre datos reales**, como usuario 1 y en solo lectura, con el contador de escrituras sin cambios:
  - órdenes reales, listado de entregadas, tablero, chat (global y de orden), usuarios, contabilidad y caja: todas responden 200.

## 8. Problemas encontrados y soluciones

- **El estado del presupuesto llega como texto.** En la cabecera, el resumen `orden.cotizacion` trae el estado como texto («Aprobada»). El tipo de orden y el precio pasaron a leer `orden.cotizaciones`, que trae la clave.
- **Mensajes en el mismo segundo.** Los mensajes de dos tablas creados en el mismo segundo se ordenan por su origen. En el uso normal no se nota.
- **Recepción sin autorización contradictoria.** Con precio fijo ya no se envía una autorización previa contradictoria.

## 9. Lo que no se pudo completar o tiene límites

- **WhatsApp con imagen adjunta automática.** Un enlace de WhatsApp no puede adjuntar archivos. El adjunto automático solo funciona con Web Share, que el navegador habilita únicamente por HTTPS. MobilPro se abre por `http://192.168.1.60:8000`, así que en el celular se usa la alternativa: chat abierto con el texto, la imagen descargada (y copiada si se puede) y el usuario la adjunta. Para el adjunto automático hay que servir MobilPro por HTTPS.
- **Tiempo real.** Se consulta cada 5 segundos; no hay servidor de difusión. No hay contador de mensajes sin leer.
- **Validación visual.** No se usó tu cuenta real (no tengo la contraseña ni la cambié), sino una cuenta de programador en la base descartable. En la base real se comprobó en solo lectura.
- **Órdenes anteriores.** Las órdenes previas a P01d no tienen las respuestas de recepción ni el detalle de «Otro».
