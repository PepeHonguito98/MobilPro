---
name: modo-oscuro-sesiones-decisiones
description: "Modo oscuro, panel del programador (vista previa de roles) y 419 hechos 2026-12-06; sin migraciones; límites de la vista previa"
metadata:
  node_type: memory
  type: project
  originSessionId: f4252be5-fc34-404c-8c89-5eff6823dc16
  modified: 2026-12-07T00:38:32.808Z
---

Hecho 2026-12-06, sin commit, sin cambios de base.
- Modo oscuro: tema-oscuro.css remapea variables --color-* bajo .dark. Se guarda en localStorage 'mobilpro.tema'.
- Vista previa de roles: se guarda en la sesión ('vista_previa_rol'). Solo la puede usar Permisos::esSuperadmin.
  - Limita Gate::before y User::tieneCapacidad.
  - El código que llama Permisos::tiene o esSuperadmin() directamente no queda limitado (límite aceptado y documentado).
- 419: render callback en bootstrap/app.php lleva a /auth/sesion-vencida. JSON sigue en 419.
- Laravel 13 usa PreventRequestForgery: acepta peticiones del mismo origen (Sec-Fetch-Site) sin token. No es un bug.

**Why:** el usuario pidió explícitamente no elevar privilegios ni desactivar CSRF.
**How to apply:** para nuevas restricciones visibles en la vista previa, usar Gate/can: o tieneCapacidad, no Permisos::tiene.
Entorno visual: front.php del scratchpad con VIS_ROL/VIS_INVITADO. Borrar public/hot al terminar, porque un hot viejo cuelga la suite (SSR de Inertia).
