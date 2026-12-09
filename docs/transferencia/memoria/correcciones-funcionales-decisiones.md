---
name: correcciones-funcionales-decisiones
description: Bloque de órdenes (correcciones funcionales) cerrado 2026-12-06 — migrado en mobilpro, mobilpro_demo y copias _r0; reglas de categoría, teléfonos, técnicos, reloj, aislamiento de medios de pago
metadata:
  type: project
---

Bloque «Correcciones funcionales» (órdenes), trabajado el 2026-12-06. Sin commit ni push. NO empezar R3–R5.

- **Migraciones (autorizadas por el usuario, 2026-12-06):** `mobilpro` recibió R0, R2 y correcciones; `mobilpro_demo`, correcciones. Respaldos `*-20261206-0854-antes-migrar-bloque-ordenes.dump`. Las copias _r0 también tienen correcciones (`mobilpro_r0` sin R0/R2).
- **Categoría:** vive en la ficha del cliente (obligatoria al crearlo, con historial `cliente_categoria_cambios`). La orden la toma de la ficha y rechaza una distinta. Reemplaza la regla de 16B.
- **Teléfonos:** WhatsApp, o un número con 15 o 9, es celular (+54 9). Un Teléfono sin marca es fijo (`asumir_movil` = false por defecto). El enlace de WhatsApp de la orden solo se arma con un celular. El valor original se conserva y la corrección manual cubre los casos especiales.
- **Aislamiento de medios de pago:** con la simulación activa, Ajustes edita los medios de la demo. Preparar o reiniciar la demo conserva sus recargos y no copia los de la real.
- **Excepción `ordenes.excepciones`:** se mantiene (permiso, justificación, historial con autor y actividad); no borra los controles.
- **Técnicos:** `esTecnico` = rol Técnico (o un rol que incluya `ordenes.tomar`, salvo el acceso total). Los admins no son técnicos. Los permisos individuales son paquetes con nombre (INDIVIDUALES), no capacidades sueltas.
- **Reloj:** automático (tramos `origen=automatico`). El cronómetro manual se rechaza en una base migrada. Los puntos de control R2 previos a la migración no se restauran (R2 lo detecta por el esquema).

**Why:** pedido del usuario; reglas de seguridad sobre bases reales.
**How to apply:** el bloque está cerrado; no volver a la regla «categoría por orden». R3–R5 esperan autorización.

Related: [[etapa16b-decisiones]], [[bloque1-decisiones]]
