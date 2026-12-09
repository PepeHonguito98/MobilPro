---
name: etapa15-decisiones
description: "Decisiones del usuario para la etapa 15 (alta de órdenes): estados reusados, número reservado, mayorista, recepción múltiple"
metadata:
  node_type: memory
  type: project
  originSessionId: 098c6021-2644-4e23-8c08-a9912f2dbf8a
  modified: 2026-12-04T23:43:50.307Z
---

Etapa 15 (rediseño del alta de órdenes), decidido por el usuario el 2026-12-04:

- Estados «Pendiente»/«Cotizado»: se **reusan** los existentes (recibido se muestra «Pendiente», esperando_aprobacion «Cotizado»); el sistema pasa a Cotizado al generar/enviar la cotización. No se agregan estados.
- Número de orden en la vista previa: **se reserva** un número real; al cancelar se libera y lo toma la próxima vista previa (sin huecos); confirmar es idempotente (doble clic no duplica).
- Clientes Minorista/Mayorista: **implementar ya**, columna con predeterminado «minorista», editable en ficha y alta rápida, sin descuentos.
- Recepción múltiple, «cambiar solo el equipo»: conserva cliente, tipos de trabajo, falla, precio y entrega (marcados «copiados de OR-…»); limpia equipo, IMEI, color, encendido, elementos recibidos, acceso y observaciones.
- La segunda etapa (datos técnicos del taller) **no** se implementa sin autorización.

**Why:** respuestas a AskUserQuestion al planificar la etapa 15.
**How to apply:** respetar estas decisiones al implementar o revisar la etapa 15; ver también [[etapa14-decisiones]].
