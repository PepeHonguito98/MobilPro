# Etapa 15 — Recepción rápida de órdenes

Nueva pantalla de alta de órdenes de reparación (`/panel/ordenes/nueva`). Lo esencial queda a la vista. Lo opcional va en **Datos avanzados**, que empieza cerrado y nunca tiene campos obligatorios.

## Orden de los campos

1. **Cliente.** Se busca o se crea en un modal: nombre, apellido, teléfono y categoría.
2. **Equipo.** Tipo (Celular, Tablet, Reloj inteligente u Otro) y modelo del catálogo, vinculados entre sí:
   - Al elegir un modelo se fija el tipo.
   - El tipo filtra los modelos que se ofrecen.
   - Si el tipo cambia a uno incompatible, se avisa y se quita el modelo.
3. **Precio** (opcional): Fijo, Aproximado («Entre $X y $Y») o Máximo («Menos de $X»). Es lo que se le informa al cliente; no es un pago ni una cotización.
4. **Falla** declarada por el cliente, y aparte las observaciones de recepción.
5. **Tipo de trabajo**, agrupado y con hasta 6 por orden:
   - Mojado / Daño por humedad va primero y destacado, y nunca se marca solo.
   - Después vienen los grupos Hardware, Software y Generales.
   - Backup, Paso de información y Virus piden una aclaración.
6. **Recepción.** Son obligatorios:
   - ¿Con porta SIM?, ¿Con chip y memoria? y ¿Con funda?, cada uno Sí/No y guardado por separado.
   - ¿Enciende? (solo Sí o No), con el aviso «Esta acción implica responsabilidades».
7. **Entrega estimada.** Opciones +1 h, +2 h, 1/2/3 días hábiles, una hora a elección o calendario, según los horarios del negocio. Nunca se ofrece una hora pasada.
8. **Acceso al dispositivo.** Es el mismo componente de la etapa 13.
9. **Datos avanzados.** Técnico, aviso, fecha de ingreso, color (muestras con nombre u «Otro»), IMEI, serie, detalles de la falla, checklist, daños, otros accesorios y autorización previa.

## Variante 4G/5G

Sale del catálogo, nunca solo del nombre comercial (`App\Support\Catalogo\IdentidadEquipo`):

- Si el nombre dice 5G, o 4G/LTE, esa es la variante.
- Si no lo dice y el catálogo tiene el mismo modelo con «5G» como entrada aparte, es la versión 4G. Por ejemplo, Galaxy A17 (SM-A175F) frente a Galaxy A17 5G (SM-A176B).
- Si no hay forma de saberlo, queda **sin confirmar**.

Buscar por código técnico encuentra la variante exacta. La orden guarda la variante y el código elegido (`variante`, `codigo_tecnico`). Los dos se muestran en la ficha, el comprobante y la imagen de WhatsApp.

El tipo de equipo se deduce del nombre del modelo (Tab, Pad, Watch, Band, TV…), porque el catálogo no tiene esa columna.

## Validación guiada (ajuste complementario)

Si falta un dato obligatorio al tocar «Revisar y crear» (o si Laravel rechaza algo, también al confirmar), no se crea nada y la pantalla lleva al usuario al primer dato pendiente:

- Cada campo tiene un ancla (`data-campo`). Un error se traduce a su ancla: por ejemplo, el código técnico va con el modelo y el IMEI con la identificación. Los pendientes se ordenan como aparecen en la pantalla.
- Si el campo está en «Datos avanzados», la sección se abre antes de desplazarse.
- La pantalla se desplaza dejando el campo debajo del encabezado fijo (`scroll-margin`), con un desplazamiento suave salvo que el sistema pida movimiento reducido. El foco va al primer control del campo, sin otro salto.
- Cada pendiente queda resaltado con un borde rojo y su mensaje debajo. Arriba se listan todos, y cada uno lleva a su campo. En la barra inferior, «Falta: …» lleva al siguiente sin volver al principio.
- El error de un campo se borra al corregirlo. Nada se reinicia: cliente, modelo, tipos de trabajo, precio, entrega, elementos y accesorios se conservan.
- La vista previa tiene «Volver a corregir», que conserva todo, y «Confirmar creación».
- «¿Enciende?» no tiene respuesta por defecto: si falta, el mensaje es «Seleccioná si el equipo enciende o no».

Las órdenes anteriores que tienen «No probado» se siguen mostrando así.

## Vista previa y número

- **Revisar y crear** (o Ctrl+Enter) valida todo en Laravel y **reserva** el número (`orden_reservas`).
- **Volver y corregir** libera el número, y la próxima vista previa lo vuelve a tomar: no quedan huecos.
- **Confirmar** crea la orden con ese número. Un doble clic o un reintento devuelve la misma orden, no crea dos.
- Una reserva abandonada por más de 30 minutos queda disponible para otro usuario.
- Un número usado nunca se reutiliza.

## Después de crear

- **Enviar orden por WhatsApp.** El navegador arma una imagen (canvas) con:
  - logo, nombre comercial y colores;
  - número, cliente, equipo, falla y trabajo;
  - elementos recibidos, entrega y precio.

  Nunca incluye PIN, patrón, contraseña, técnico ni diagnóstico. Desde ahí se puede:
  - **Compartir** (Web Share, en el celular).
  - **Abrir el chat** (`wa.me`, solo si el número tiene código de país).
  - **Descargar** la imagen, con instrucciones.

  MobilPro no puede saber si el mensaje se envió y nunca lo afirma. La ficha de la orden tiene el mismo botón.
- **Recepción múltiple.** Cada equipo lleva su propia orden y su propio número:
  1. Otra para el mismo cliente: se conserva solo el cliente.
  2. Otra cambiando solo el equipo: se conservan cliente, falla, tipo de trabajo, precio y entrega, con el aviso «copiados de OR-…».
  3. Otra conservando los datos comunes: cliente, precio, entrega, medio de aviso y técnico.

  Siempre se vuelven a cargar el equipo, el IMEI, el color, ¿enciende?, los elementos, el acceso y las observaciones. Las credenciales nunca se copian.

## Estados

- No se agregaron estados nuevos: `recibido` se muestra como **Pendiente** y `esperando_aprobacion` como **Cotizado**.
- La orden pasa sola a Cotizado cuando la cotización se envía o se marca pendiente.
- A mano no se puede pasar a Cotizado sin una cotización cargada.

## Ajustes

- **Ajustes → Ajustes avanzados** (solo quien administra):
  - nombre comercial, que aparece en la imagen de WhatsApp;
  - días de atención, apertura, cierre y días no laborables.
- Sin horario configurado, los días hábiles se cuentan de lunes a viernes y la hora se elige a mano.
- **Tipos de trabajo**: cada uno tiene un grupo editable. Desactivar un tipo no lo quita de las órdenes que ya lo tienen.

## Clientes

Categoría **Minorista** (por defecto) o **Mayorista**:

- se elige en el alta rápida y en el formulario;
- se cambia con un clic en la ficha;
- se ve como insignia en el buscador.

Es informativa: no aplica descuentos.

## Error «No se pudo guardar» al crear un cliente

El alta rápida mandaba el token CSRF de `<meta name="csrf-token">`, que se dibuja una sola vez en la pantalla de login. Al iniciar sesión, Laravel regenera la sesión sin recargar la página, así que el token quedaba viejo. Laravel respondía 419 y el formulario lo convertía en «No se pudo guardar».

Ahora se usa la cookie `XSRF-TOKEN`, que siempre está vigente, y se muestra el motivo real de cada error: campo, sesión, permiso o servidor. Lo mismo vale para las altas rápidas de marcas y modelos.

## Migración

`2026_12_05_100000_etapa15_recepcion_rapida` es reversible y no borra datos.

- **`ordenes_reparacion`**: columnas nuevas `variante`, `codigo_tecnico`, `porta_sim`, `chip_memoria`, `funda`, `precio_modalidad`, `precio_desde` y `precio_hasta`. `fecha_estimada` pasa a fecha y hora; las fechas anteriores quedan a las 00:00 y se muestran sin hora.
- **`orden_tipo_trabajo.detalle`**: columna nueva.
- **`tipos_trabajo`**: columnas nuevas `grupo` y `detalle`. Algunos tipos se renombran, otros se agregan y otros se desactivan; se conservan los ids.
- **`clientes.categoria`**: columna nueva, con `minorista` por defecto.
- **`orden_reservas`**: tabla nueva.

## Pendiente (segunda etapa, sin empezar)

La carga de datos técnicos queda para una etapa aparte, que necesita autorización. Hoy no hay ninguna validación que la anticipe ni que bloquee el alta.
