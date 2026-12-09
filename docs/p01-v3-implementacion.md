# P01 v3: mejoras visuales, catálogo de equipos, mensajes al cliente y repuestos externos

Actualización del 08/12/2026, hecha sobre P01 v2 en el proyecto oficial (`C:\Users\Usuario\Desktop\MobilPro`, rama `fix/vite-lan-access`) y aplicada en la base real `mobilpro`. No hay commit ni push.

## 1. Cambios visuales

**Orden lista para retirar**
- La cabecera de la ficha tiene fondo verde claro y borde verde.
- Lleva un rótulo verde sólido con «LISTA PARA RETIRAR» en blanco, en lugar del tipo de orden y del estado.
- El listado de órdenes y las tarjetas de «Mis órdenes» usan los mismos colores.

**Orden entregada**
- La cabecera tiene fondo gris.
- El cartel «ENTREGADA» va en gris oscuro con letras blancas.
- Lo importante conserva su color:
  - el botón de WhatsApp, en verde;
  - Pagada, en verde;
  - Pago parcial, en ámbar;
  - Con deuda, en rojo;
  - Sin reparación, en violeta;
  - la deuda pendiente, en rojo.
- El listado y las tarjetas siguen la misma regla: tarjeta gris con los cuatro indicadores en color, y cobrado, saldo, medio y fecha de entrega.
- En modo oscuro la paleta se adapta: no queda texto blanco sobre fondo claro.

## 2. Funcionalidades nuevas

**Catálogo de tablets, laptops y televisores**
- Son 411 modelos de 33 marcas: 149 tablets, 144 laptops y 118 televisores.
- Cada modelo tiene guardado su tipo de equipo, y la búsqueda de recepción filtra por ese tipo.
- Antes, laptops, consolas y televisores no tenían catálogo, y su búsqueda devolvía celulares.

**Mensaje estructurado al cliente**
- Está en Trabajo → Diagnóstico y precio → «Mensaje para el cliente».
- Campos: equipo, falla detectada, diagnóstico (opcional), trabajo recomendado, precio e información adicional (opcional). Se completan solos con los datos de la orden.
- Muestra una vista previa del texto tal como lo recibe el cliente.
- Botones: «Abrir WhatsApp con el mensaje», «Guardar sin abrir» y «Copiar texto».
- **Estados del mensaje:**
  - **Preparado:** guardado; se puede editar.
  - **Enviado:** solo cuando el usuario toca «Marcar como enviado» después de mandarlo. Abrir WhatsApp no lo marca como enviado.
  - Un mensaje enviado no se modifica ni se borra. Para cambiarlo se prepara uno nuevo «a partir de este».
- Enviar el mensaje **no** aprueba la reparación. La aprobación sigue el circuito de siempre.

**Repuestos fuera del inventario**
- En ORDEN LISTA hay un botón «+ Repuesto que no está en el inventario», con nombre, costo unitario y cantidad.
- No descuenta stock, no crea movimientos de inventario y queda en la orden con la marca «Fuera de inventario» y su costo.

## 3. Funcionalidades modificadas

**Trabajo realizado igual a lo informado**
- Si la orden tiene un mensaje al cliente, «Trabajo realizado» se completa con el trabajo informado y queda en solo lectura, con la leyenda «Mismo texto que se informó al cliente (enviado el …)».
- «Modificar» habilita el texto y avisa que el cambio queda registrado. Al cerrar:
  - el mensaje original no se toca;
  - en el historial de cambios (`orden_cambios`) queda el texto informado, el nuevo y el motivo «Modificado respecto de lo informado al cliente».

**Reloj inteligente**
- Ya no aparece en recepción.
- Se vuelve a habilitar en Ajustes → Tipos de equipo y fallas, con el interruptor «Se muestra en recepción» (probado en los dos sentidos).
- Las órdenes viejas de relojes siguen mostrando su tipo.

**Selector Simple / Avanzado: se conservó**
- Tiene una función real. No está en el formulario de recepción: es un interruptor de la barra superior, se guarda para cada usuario y cambia qué se ve en:
  - la ficha de la orden: costos, historial del pacto y tiempo por etapa;
  - Caja, Contabilidad, Costos, Informes y Rendimiento: filtros y detalle;
  - el simulador.
- No cambia datos ni permisos, y en recepción no cambia nada.
- Su función no estaba explicada. Ahora tiene una ayuda «?» al lado del interruptor y una explicación en Preferencias.

**Catálogo editable sin tocar código**
- La administración de modelos (Catálogo → Dispositivos) tiene un campo «Tipo de equipo». Sin elegirlo, el tipo se deduce del nombre, como hasta ahora.

**Contabilidad**
- El asiento de costo de mercadería de cada orden cuenta solo los repuestos que salieron del inventario.
- El repuesto externo no salió de mercaderías: si se pagó, el pago va por tesorería como siempre. Su costo sí entra en el margen de la orden y en los informes de márgenes.
- Ningún asiento histórico cambia, porque los repuestos libres anteriores no tenían costo.

## 4. Archivos

**Nuevos**
- `database/migrations/2026_12_18_100000_p01v3_catalogo_mensajes_repuestos.php`
- `database/data/p01v3/catalogo-equipos.json`: catálogo, con las fuentes de cada marca.
- `app/Models/OrdenMensajeCliente.php`
- `app/Support/Ordenes/MensajesCliente.php`
- `app/Support/Catalogo/CatalogoEquipos.php`
- `app/Support/Esquema/P01v3.php`
- `app/Http/Controllers/Panel/Ordenes/MensajeClienteController.php`
- `resources/js/components/ordenes/MensajeCliente.tsx`
- `tests/Feature/P01v3Test.php`

**Modificados en el servidor**
- `routes/web.php`
- Controladores: `OrdenController.php`, `TrabajoTecnicoController.php`, `DispositivoController.php`
- Validación de formularios: `DispositivoRequest.php`, `OrdenRequest.php`
- Lógica del taller: `TrabajoTecnico.php`, `TallerOrden.php`, `TableroTaller.php`, `DatosProtegidos.php`
- Contabilidad: `Contabilidad.php`
- Modelos: `Dispositivo.php`, `OrdenReparacion.php`
- Borrado de datos: `ReseteoDatos.php`, `RetirarDemoCommand.php`. Tienen en cuenta la tabla nueva, que no se borra en cascada.

**Modificados en la interfaz**
- Componentes de órdenes: `FlujoSimple.tsx`, `TrabajoTecnico.tsx`, `Taller.tsx`, `TarjetaOrden.tsx`
- Páginas: `Ordenes/Index.tsx`, `Dispositivos/Form.tsx`, `Dispositivos/Index.tsx`, `Ajustes/Preferencias.tsx`
- Selector Simple/Avanzado: `lib/modo.tsx`, `layouts/admin/Header.tsx`
- Ajustes de tipos de equipo: `components/ajustes/TiposEquipo.tsx`
- Tipos de datos: `types/operaciones.ts`, `types/tablero.ts`

## 5. Agentes y tareas

- **Director:** definió el contrato entre servidor e interfaz y repartió archivos sin superposición, cada parte en un agente distinto. También:
  - convirtió el catálogo al archivo de datos y le sacó la marca repetida en 198 nombres de modelo;
  - corrigió la búsqueda de laptops y televisores, para que los celulares sin tipo no ocupen el límite de resultados;
  - reforzó los fondos verde y gris;
  - hizo la validación visual, la auditoría final y el pase a producción.
- **Arquitecto:** analizó catálogo, ajustes, selector Simple/Avanzado, pestaña Trabajo, repuestos y costos, historial, estados y migraciones pendientes.
- **Investigador:** armó los catálogos a partir de unas 20.000 publicaciones reales de comercios argentinos, consultadas el 08/12/2026. Cada modelo se cruzó con al menos una publicación, o con GSMArena para tablets viejas. Lo que no se pudo cruzar quedó afuera.
- **Backend:** migración, catálogo, mensajes, trabajo informado, repuestos externos, contabilidad, tablero y las pruebas automáticas.
- **Frontend:** colores, redactor del mensaje, trabajo realizado, repuestos externos, ayuda del selector, Ajustes y catálogo.
- **Auditor:** se cortó a mitad de la revisión por el límite de uso de la cuenta. Terminé la auditoría yo: migración en PostgreSQL, reversión, carga del catálogo y filtro de búsqueda.

## 6. Cambios en la base de datos

- **Tabla nueva `orden_mensajes_cliente`:** orden, usuario, tipo, contenido (json), texto, estado (preparado o enviado), cuándo se marcó enviado y quién, y fechas.
- **Columna nueva `dispositivos.tipo_equipo`**, con índice.
- **Columna nueva `ordenes_reparacion.reparacion_mensaje_id`:** el mensaje con el que se informó el trabajo.
- **Datos:**
  - 404 modelos nuevos;
  - 25 marcas nuevas, sin duplicar las existentes aunque cambien mayúsculas o espacios;
  - 7 tablets que ya existían recibieron su tipo;
  - reloj inteligente desactivado en recepción.
- **Repuestos externos:** usan la tabla de repuestos existente, sin artículo y con costo. No hizo falta otra tabla.
- **Reversión:** la migración se puede revertir. Al hacerlo borra solo los modelos que cargó y que nada usa.

## 7. Migraciones ejecutadas

- **En `mobilpro`:** solo `2026_12_18_100000_p01v3_catalogo_mensajes_repuestos`, aplicada por su ruta, en 527 ms.
- **Sin aplicar:** las dos del simulador siguen pendientes (`2026_12_12_…` y `2026_12_13_…`).

## 8. Pruebas y resultados

**Automáticas**
- `P01v3Test`: 16 de 16. Cubre:
  - búsqueda por tipo;
  - reloj oculto y reactivable;
  - administración del catálogo;
  - mensaje preparado y enviado, sin edición después de enviado y sin aprobar nada;
  - trabajo igual o modificado, con su registro;
  - repuestos externos sin stock y con costo;
  - contabilidad y márgenes;
  - sin reparación en la ficha y en el listado;
  - permisos.
- Suite completa: 786 de 790. Las 4 fallas ya existían antes:
  - Budgets/DashboardTest ×2, restos del proyecto anterior;
  - ReseteoDatosTest ×2, por una opción del `.env` que se explica en el punto 10.
- Después del último ajuste de búsqueda: 58 de 58 en catálogo y P01 v3.
- `tsc`, Prettier, Pint y compilación: sin errores.

**Visuales**
- Entorno descartable: base SQLite temporal con el catálogo real y una cuenta de programador de prueba, en celular (390 px) y computadora (1366 px).
- Recorrido:
  1. Recepción sin reloj.
  2. Búsqueda de tablets (Galaxy Tab, iPad), laptops (IdeaPad, MacBook) y televisores (Crystal UHD).
  3. Orden de una Galaxy Tab A9+.
  4. Diagnóstico y mensaje, que se abrió en WhatsApp con el texto estructurado.
  5. Marcado como enviado: la aprobación siguió pendiente.
  6. Aprobación.
  7. Trabajo realizado con el texto informado, y después modificado.
  8. Un repuesto del inventario y uno externo de $3.500,50.
  9. Resultado OK, que llevó a «Lista para retirar» (verde).
  10. Entrega con pago parcial (gris, «Pago parcial», «Debe $25.000»).
  11. Listado de entregadas.
  12. Reloj activado y desactivado desde Ajustes.
- Lo que quedó en la base después de ese recorrido:
  - stock 3 → 2, con un solo movimiento, del repuesto del inventario;
  - el externo, sin movimiento y con costo guardado;
  - el cambio de texto, registrado;
  - el mensaje enviado, intacto.

## 9. Estado de producción

- **Respaldo previo:** `Desktop/MobilPro-respaldos/mobilpro-20261208-1805-antes-p01v3.dump`, con su `.sha256` al lado.
  - SHA256: `db840d0d871570473183863ceb1eaee86d5ac6573659a6c8b7dc9a0d74d6ccfa`.
  - Verificado: tiene las 97 tablas, igual que la base.
- **Huella antes y después:** solo cambiaron `dispositivos`, `marcas`, `tipos_equipo`, `migrations`, la tabla nueva y la columna nueva de `ordenes_reparacion`, que quedó vacía. Las órdenes, pagos, movimientos, notas e historial no cambiaron.
- **Comprobaciones posteriores,** como usuario 1 y en solo lectura (escrituras 5627 → 5627):
  - responden 200: órdenes, listado, tablero, chat, Ajustes, catálogo, Contabilidad, Caja, Costos y las fichas de las 3 órdenes reales;
  - la búsqueda encuentra tablets, laptops, televisores y celulares, cada uno en su tipo.

## 10. Problemas y limitaciones

- **El catálogo no es exhaustivo.**
  - Se dejaron afuera variantes de tamaño y memoria, y marcas menores.
  - Mercado Libre bloquea las consultas automáticas y Musimundo y Megatone no se consultaron, así que esos sitios solo sirvieron para algunas confirmaciones puntuales.
  - Algunas tablets (Motorola, Amazon Fire, Huawei nuevas) se respaldan con GSMArena, porque no aparecieron en comercios argentinos.
  - En los televisores, cada serie lleva un código de ejemplo: otros tamaños usan el mismo código con otro número de pulgadas.
  - Se completa desde Catálogo → Dispositivos.
- **Envío por WhatsApp.** El sistema no puede saber si el mensaje se mandó: por eso el «Marcar como enviado» es manual.
- **El alta rápida de modelos desde recepción** no carga el tipo de equipo: queda deducido del nombre y se corrige desde el catálogo.
- **Registro de mensajes.** Preparar y enviar mensajes queda en el registro de actividad, no en el historial de cambios de la orden. Los cambios del trabajo realizado sí quedan en el historial de cambios.
- **Tablero principal.** No muestra órdenes entregadas: los colores de entrega se ven en el listado, en la ficha y en «Mis órdenes».
- **Recordatorio de seguridad:** el `.env` tiene `RESETEO_PERMITIR_BASE_REAL=true`, que permite el reseteo de la base real. Es la causa de las 2 fallas de ReseteoDatosTest. No lo cambié: conviene sacarlo o ponerlo en `false` salvo que lo estés usando.
- **Validación visual** con una cuenta de prueba en la base descartable. En la base real se comprobó en solo lectura.
