---
name: bloque1-decisiones
description: Bloque 1 (R0 estabilización + R1 reloj virtual + R2 corridas/puntos) implementado 2026-12-06; migrado en mobilpro_demo y copias; esperando revisión antes de R3–R5
metadata:
  node_type: memory
  type: project
  originSessionId: f4252be5-fc34-404c-8c89-5eff6823dc16
  modified: 2026-12-06T04:33:10.512Z
---

Bloque 1 implementado el 2026-12-06, sin commit. Migración `2026_12_10_100000_simulador_reloj_corridas_puntos` aplicada en `mobilpro_demo_r0` y `mobilpro_demo` (respaldo previo `MobilPro-respaldos/mobilpro_demo-20261206-0132-antes-migracion-bloque1.dump`). Nunca en `mobilpro`.

**El usuario pidió esperar su revisión antes de empezar R3–R5.** No implementar R3…R12, P1 ni P2 sin pedido.

Decisiones que no se deducen del código:
- Causa del «Iniciando…» eterno: dentro de `php -S` el hijo PowerShell nacía sin `SystemRoot` (Symfony Process cruza getenv con $_SERVER); se pasa el entorno completo (`EntornoProcesos::completo`).
- `npm run build` falla con OOM de rolldown en este equipo; funciona con `RAYON_NUM_THREADS=1`.
- La app admin no tiene modo oscuro (solo welcome.tsx); el Centro mantiene el estilo claro.
- Al comparar huellas de `mobilpro`, `cache`, `sessions` y `usuario_presencias` cambian por la sesión del navegador del usuario (LAN 192.168.1.60) contra el servidor de desarrollo: no es una escritura del simulador.
- `storage/app/simulacion/puntos` es compartido por todas las bases: hay 2 `.sql.gz` de la copia `mobilpro_demo_r0` (C-0001/C-0002 de prueba).
- Probar contra copias con un router `php -S` que aborta si `current_database()` no es `_r0` (ver [[r0-motor-decisiones]]).
