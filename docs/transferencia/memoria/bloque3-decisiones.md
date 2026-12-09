---
name: bloque3-decisiones
description: "Simulador bloque 3 (R6–R8 clientes virtuales, escenarios, intervenciones) — decisiones, dónde se migró y qué queda pendiente"
metadata:
  node_type: memory
  type: project
  originSessionId: f4252be5-fc34-404c-8c89-5eff6823dc16
  modified: 2026-12-06T17:09:40.531Z
---

Bloque 3 (R6 clientes virtuales, R7 escenarios combinables, R8 intervenciones) hecho 2026-12-06, sin commit ni push.

- Migración `2026_12_13_100000_simulador_clientes_escenarios_intervenciones` (aditiva): se aplica solo con `--database=demo` a mobilpro_demo_r0 y mobilpro_demo; NUNCA a mobilpro ni mobilpro_r0 (tablas exclusivas del simulador). Respaldos "antes-bloque3" 2026-12-06 14:09 en MobilPro-respaldos con SHA256.
- La UI vive en `resources/js/components/simulacion/Negocio.tsx` (secciones 9–12 de /panel/simulacion/centro); los endpoints están en NegocioController, bajo `simulacion.usar`.
- Economía simulada (compras, gastos) en simulacion_movimientos: no toca la contabilidad ni el tipo de cambio reales (tipo_cambio_base vive en la config del personal).
- Escenarios en conflicto: prevalece la mayor prioridad (a igual prioridad, el más reciente). Las intervenciones pendientes viajan en el punto de control (columna `pendientes`) y se reprograman al recuperar.
- Los formateadores `vp check` fallan ya en los archivos previos (Personal.tsx, RelojSimulacion.tsx): no se reformatea.

**Why:** el usuario exige aislamiento total de la base real y conservar los datos existentes.
**How to apply:** en los bloques siguientes (R9–R12), extender estos servicios en lugar de reescribirlos; antes de migrar, repetir respaldo → copia → demo. Relacionado: [[bloque2-decisiones]], [[bloque1-decisiones]].
