---
name: r0-motor-decisiones
description: "Etapa R0 (motor de simulación en servidor) 2026-12-05/06 — decisiones, bases migradas, copias de prueba y pendientes"
metadata:
  node_type: memory
  type: project
  originSessionId: f4252be5-fc34-404c-8c89-5eff6823dc16
  modified: 2026-12-06T02:03:43.925Z
---

R0 implementada el 2026-12-05/06 (sin commit). Auditoría previa: simulador era tipo A (generador); plan R0–R11 aprobado por el usuario, que pidió etapa por etapa ("implementá exclusivamente R0").

Decisiones que no se deducen del código:
- Migración R0 aplicada SOLO en `mobilpro_demo` y en la copia `mobilpro_demo_r0`; la real `mobilpro` queda con esa migración PENDIENTE a propósito (tablas vacías si se migra; el usuario decide).
- Copias de prueba nuevas `mobilpro_r0` / `mobilpro_demo_r0` (restauradas de los respaldos `*-20261205-2236-antes-r0.dump`); `mobilpro_copia` y `mobilpro_demo_copia` NO se tocaron (prohibido borrarlas sin permiso).
- Permiso: se reusó `simulacion.usar` para ver y controlar el motor (el usuario prohibió cambiar roles).
- La "velocidad" ×1/×2/×4 se quitó del panel: en R0 solo hay intervalo real entre ciclos; la velocidad de tiempo de negocio es R1 (la columna `velocidad` sigue en la tabla).
- `--intervalo` de la consola también queda guardado como intervalo configurado.
- La pestaña vieja del usuario estaba generando pasos en `mobilpro_demo` durante el trabajo (1684→1801 eventos); por eso hubo un segundo respaldo antes de migrar (`mobilpro_demo-20261205-2301-antes-migracion-r0.dump`).
- No hay navegador automatizable en este entorno: la verificación visual del panel quedó para el usuario.

**Why:** el usuario exige no tocar la base real, no inventar avances y no declarar terminada una etapa con pruebas sin ejecutar.
**How to apply:** R1 (reloj de negocio) parte de `TiemposSimulacion`; antes de migrar la real preguntar. Ver [[etapa21-decisiones]] y [[etapas21-25-simulador-autorizacion]].
