---
name: etapa16a-decisiones
description: Etapa 16A aplicada en la base real el 2026-12-05; decisiones de roles/permisos y pendientes; esperando revisión antes de 16B
metadata:
  node_type: memory
  type: project
  originSessionId: 098c6021-2644-4e23-8c08-a9912f2dbf8a
  modified: 2026-12-05T03:09:46.546Z
---

Etapa 16A (seguridad, usuarios, permisos reales) terminada e informada el 2026-12-05. Revisada; el usuario autorizó 16B (ver [[etapa16b-decisiones]]).

- La base real `mobilpro` ya está migrada: ID 1 tiene el rol admin_programador (superadmin = id en config('permisos.superadministradores') + rol guardado + cuenta activa) y ID 2 tiene socio. Se asignaron con `usuarios:rol`. El respaldo previo es `mobilpro-20261204-antes-etapa16a.dump`.
- Las capacidades están en código (`app/Support/Permisos/Permisos.php`); el rol se guarda en `usuario_roles`. Los tests usan `rol_implicito` = admin_programador; `sinRolImplicito()` activa la denegación real.
- Una page prop nunca puede llamarse `capacidades` ni `rol`, porque pisa la prop compartida (pasó con la página de Usuarios).
- Pendientes que se informaron:
  - (resuelto en 16B) al técnico le llegaban precios en Inventario y Órdenes;
  - faltan los límites de descuento y devolución del vendedor;
  - el `down()` de la migración borra la fila admin_programador (la reversión completa se hace restaurando el respaldo).

Related: [[etapa15-decisiones]], [[etapa14-decisiones]]
