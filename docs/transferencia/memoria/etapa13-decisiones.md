---
name: etapa13-decisiones
description: "Decisiones de arquitectura de la etapa 13 de MobilPro (demo/simulador aislado, credenciales de equipos, alcance de simulación)"
metadata:
  node_type: memory
  type: project
  originSessionId: 098c6021-2644-4e23-8c08-a9912f2dbf8a
  modified: 2026-12-04T03:10:48.750Z
---

Decidido por el usuario el 2026-12-04 para la etapa 13 (interfaz, demo, simulador, personalización):

- Datos demo y simulador viven en una **base PostgreSQL separada `mobilpro_demo`** (copia de catálogo/inventario/equipos/proveedores). El modo simulación cambia la conexión; usuarios y ajustes siempre de la base real.
- Credenciales de equipos (PIN/patrón/contraseña): cifradas; verlas exige **permiso de usuario (tabla nueva) + reconfirmar contraseña** (15 min) y se registra cada acceso. Permiso inicial al usuario actual.
- Modo simulación **por usuario**, no global.

**Why:** aislar totalmente los datos reales (stock, ventas, cuentas) y no mezclar demo en listados normales.
**How to apply:** cualquier trabajo futuro de demo/simulación va sobre la conexión demo; nunca escribir demo en `mobilpro`. Relacionado: [[publicacion-github-pendiente]].
