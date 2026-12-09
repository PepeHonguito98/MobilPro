---
name: bloque2-decisiones
description: "Bloque 2 del simulador (R3 empleados, R4 comportamiento, R5 nómina) hecho 2026-12-06; migrado en mobilpro_demo_r0 y mobilpro_demo, no en mobilpro; sin commit"
metadata:
  node_type: memory
  type: project
  originSessionId: f4252be5-fc34-404c-8c89-5eff6823dc16
  modified: 2026-12-06T13:07:31.823Z
---

Bloque 2 implementado el 2026-12-06, sin commit. Migración `2026_12_12_100000_simulador_empleados_nomina` (solo crea 8 tablas) aplicada en `mobilpro_demo_r0` y `mobilpro_demo` (respaldos `MobilPro-respaldos/*-20261206-1000-antes-bloque2.dump` + SHA256). **No** en `mobilpro` ni `mobilpro_r0`: las tablas solo se usan por la conexión demo (queda «Pending» en la real, a propósito).

Decisiones que no se deducen del código:
- Los empleados virtuales operan con los actores de la demo (`PreparadorDemo::ACTORES`) por rol, repartidos al de menos empleados; no se crean usuarios.
- El reinicio de la demo conserva plantel y configuración; vacía tareas, jornadas y nómina. Nómina por corrida.
- Columnas `fecha`/`desde`/`hasta` se guardan como fecha pura (accesor en el modelo); los rangos por día usan `< día siguiente`.
- Tras 3 rechazos del sistema de una misma tarea en un día virtual, nadie la reintenta (`ComportamientoEmpleados::MAX_RECHAZOS`).
- Los puntos de control del bloque 1 anteriores a esta migración pueden no restaurarse por el cambio de esquema.
- La copia `mobilpro_demo_r0` quedó con el plantel de ejemplo, modo empleados encendido y el reloj avanzado (prueba de humo en PostgreSQL).
- Siguiente: R6–R8 solo cuando el usuario lo pida. Ver [[bloque1-decisiones]].
