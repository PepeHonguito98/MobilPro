# P01b — Simplificación del taller y corrección de «Tomar orden»

Fecha: 2026-12-08. Sin commit. Sin migraciones nuevas. No se tocaron las bases `mobilpro` ni `mobilpro_demo`: las pruebas manuales se hicieron sobre la copia descartable `mobilpro_p01`.

## 1. Problema crítico: no se podían tomar órdenes

**Causa (servidor):** `Tecnicos::esTecnico()` excluía a los roles con acceso total (decisión de la etapa 17A). En la base real los usuarios 1 y 2 son `admin_programador` y no hay ningún técnico, así que **nadie** podía tomar órdenes: el botón no aparecía (`es_tecnico = false`) y el servidor rechazaba la toma.

**Segunda causa:** la vista previa «como Técnico» no cambiaba esa comprobación, porque leía el rol guardado (admin), no el rol que se estaba viendo.

**Corrección:**
- `Tecnicos::puedeTomar()` = técnicos **y** administradores con acceso total. Siempre con la capacidad `ordenes.tomar` y la cuenta activa.
- Con la vista previa vale el rol que se está viendo: como Técnico toma, como Vendedor no.
- `esTecnico()` también respeta la vista previa. Sigue sin considerar «técnico» al admin para sus vistas (inicio, «A mi cargo»).
- Quien puede ser responsable de una orden usa `puedeTomar`: tomar, asignar (lista de técnicos), validación del formulario y aviso de asignaciones inválidas.
- La asignación implícita al cargar un diagnóstico sigue siendo **solo para técnicos**. Un admin que diagnostica no queda asignado sin tomarla.
- El tablero recibe `puede_tomar` del servidor en lugar de calcularlo en el navegador.
- Tomar sigue siendo atómico (bloqueo + actualización condicionada). El segundo recibe quién la tiene.
- La ficha ahora muestra el error si la toma falla («Esta orden ya la tomó…»).

**Tablero:** nuevo sector **«En trabajo»**. «Disponibles» solo muestra órdenes sin técnico; al tomarla, la orden pasa a «En trabajo».

## 2. Recepción

- «Falla declarada por el cliente» → **«Descripción de la falla»**.
- «¿Cómo se dañó?»: solo botones. El texto libre aparece únicamente con **«Otro»** (antes repetía en un cuadro de texto el botón elegido).
- «Observaciones de recepción» pasó a **Opciones avanzadas**.
- Precio y seña: con «A cotizar» quedan plegados en una línea («A cotizar: el precio se define con el diagnóstico» + «Informar precio o seña»). Se abren solos si hay un precio, una seña o un error.
- Se mantienen obligatorios los datos que el servidor ya exigía por responsabilidad: cliente, equipo, falla, si enciende, elementos recibidos y acceso.

## 3. Cotización

- Formulario básico: **Descripción** (hasta 200 caracteres, el límite de la base, con contador) y **Precio**.
- «Opciones avanzadas» abre el editor completo: varios conceptos, cantidades, descuento, seña, vencimiento y observaciones.
- Una cotización existente que ya usa algo de eso se abre directamente en modo completo.
- Por detrás se guarda igual que antes (una línea «Servicio», cantidad 1, sin descuento ni seña). Estados, envío, autorización, cargo en cuenta e historial no cambian.
- El técnico sigue sin cotizar: no maneja precios (etapa 16B).

## 4. Diagnóstico

- A la vista: **Diagnóstico / falla encontrada** (obligatorio, como antes), **Procedimiento** y **Repuestos** (opcionales).
- En «Más datos (opcional)»: falla en detalle, causa probable, mediciones, observaciones y quién lo diagnosticó.
- La ficha muestra solo lo completado.
- **Confirmación del equipo en el mismo paso:** casilla «Confirmo que el equipo es …», marcada por defecto si falta verificarlo. Antes era un paso aparte, obligatorio para enviar la cotización. No se ofrece con «modelo a confirmar».

## 5. Reparación

- Campo principal: **Trabajo realizado**.
- Debajo, lo que el sistema ya sabe: inicio, minutos trabajados y técnico.
- Observaciones e inicio, fin y técnico para corregir quedan en un desplegable opcional. Solo se envían si se abre.
- **Servidor:** con solo el trabajo, el inicio sale de la toma de la orden y el técnico del responsable. El fin lo pone «Cerrar orden». Lo registrado no se pisa.
- «Cerrar orden» viene con el trabajo y las observaciones ya escritas: no se piden dos veces.

## 6. Otros

- Control de calidad: botón **«Marcar todo verificado»** (antes eran 13 toques en el celular). Después se puede cambiar lo que no se verificó, y la confirmación sigue siendo explícita.
- Modo oscuro: la etiqueta de las tarjetas («Diagnóstico y cotización») ya no queda clara sobre clara.

## 7. Archivos

- **Servidor:**
  - `app/Support/Ordenes/Tecnicos.php`
  - `app/Support/Ordenes/SectoresTaller.php`
  - `app/Http/Controllers/Panel/Ordenes/TableroController.php`
  - `app/Http/Controllers/Panel/Ordenes/OrdenAccionController.php` (diagnóstico y reparación)
  - `app/Http/Controllers/Panel/Ordenes/OrdenController.php` (validez del responsable y textos de la reparación)
  - `app/Http/Requests/OrdenRequest.php` (validación del técnico)
- **Interfaz:**
  - `pages/Ordenes/Create.tsx`
  - `pages/Tablero/Index.tsx`
  - `components/ordenes/Cotizaciones.tsx`
  - `components/ordenes/Taller.tsx`
  - `components/ordenes/TrabajoTecnico.tsx`
  - `components/ordenes/TableroUnico.tsx`
  - `components/ordenes/Correcciones.tsx`
  - `types/operaciones.ts`
  - `types/tablero.ts`
  - `css/tema-oscuro.css`
- **Pruebas:**
  - `tests/Feature/P01bSimplificacionTest.php` (nuevo, 9 pruebas)
  - `tests/Feature/Etapa17bTableroTest.php` (actualizada: el admin ahora toma)

## 8. Pruebas

- `P01bSimplificacionTest`: 9/9.
  - Admin toma; técnico toma y pasa a «En trabajo».
  - Atomicidad con dos usuarios.
  - Vista previa como Técnico y como Vendedor; el vendedor no toma.
  - Cotización simple.
  - Reparación con datos automáticos.
  - Confirmación del equipo.
  - Recorrido completo de recepción a entrega.
- Suite completa: **745/749**. Las 4 fallas son las heredadas (Budgets DashboardTest ×2, ReseteoDatosTest ×2).
- Navegador, celular de 390 px, copia `mobilpro_p01`:
  - El administrador recibe la orden (A cotizar, Cambio de FPC).
  - El técnico la toma: pasa a «En trabajo» y arranca el reloj.
  - El técnico diagnostica y confirma el equipo.
  - El administrador hace la cotización simple ($85.000), la envía y registra la aprobación.
  - El técnico guarda la reparación (solo texto) y cierra la orden OK.
  - El técnico hace el control de calidad con «Marcar todo» y marca la orden lista.
  - El administrador registra la entrega.
  - Historial completo: recibido → en diagnóstico → esperando aprobación → en reparación → control de calidad → listo para retirar → entregado.
- Tipos y compilación sin errores. El servidor de prueba y los navegadores quedaron cerrados.

## 9. Pendientes y observaciones

- **«Tipo de trabajo» en la recepción:** son unos 25 botones, y varios se superponen con «Fallas frecuentes» (por ejemplo, cambio de módulo y FPC). Sacar uno de los dos cambia los datos que usan estadísticas e informes: conviene decidirlo antes de tocarlo.
- **La entrega** pide «Estado en que se entrega» y conformidad. No se simplificó: es un módulo comercial.
- **Nombre del equipo:** en algunos modelos del catálogo la marca se repite («HONOR HONOR X9a»). Es un dato del catálogo, no de esta etapa.
- **Vista previa en el navegador:** no se probó con navegador, porque la copia no tiene la contraseña del superadministrador. Está cubierta por las pruebas automáticas.
