---
name: bloque4-decisiones
description: "Bloque 4 (R9 informes/comparación, R10 espectador) hecho 2026-12-06 sin migraciones; solo lectura; decisiones de cálculo"
metadata:
  node_type: memory
  type: project
  originSessionId: f4252be5-fc34-404c-8c89-5eff6823dc16
  modified: 2026-12-06T18:03:00.449Z
---

Bloque 4 (R9–R10) implemented 2026-12-06. No migrations: reports are computed on demand and the event columns `empleado_virtual_id`/`tarea_id` already existed (now filled through `RegistroEventos::enTarea`). No backups were needed. R11–R12 are not started, and there is no commit or push.

Decisions:
- **Comparison is extended, not duplicated.** The `corridas.comparar` endpoint now returns `avanzada` and accepts up to 6 ids. `ResultadosCorrida::comparar` was kept because older tests use it.
- **Snapshot on close.** `Corridas::cerrar` saves the snapshot in `resultados['informe']`. If the demo was reset, the full-run comparison falls back to that snapshot.
- **Reading never writes.** Reports and the spectator use `SimulacionReloj::leer()` and `SimulacionPersonal::leer()`. The older `::actual()` uses firstOrCreate, which would write a row.
  - This broke the Bloque 1 checkpoint test until fixed.
- **No future hours.** Per-hour scenario windows are clipped to the simulated stretch (`PeriodoInforme::inicioSimulado`/`finSimulado`), so empty future hours are not counted.
- **No invented margins.** A product with lines that have no cost gets margen null, plus a warning.
- **Past moments hide the future.** The spectator at an earlier moment shows the task as it was then: no result yet, and no later steps or next activity.
- Two UI files, rendered in Centro as sections 13 and 14: `resources/js/components/simulacion/Informes.tsx` and `Espectador.tsx`.

**Why:** the user requires read-only spectator/report views, no invented conclusions, and no duplicate panels.

**How to apply:** in future blocks, keep report and spectator code read-only, using `leer()` and never `actual()`. Extend `ComparacionCorridas` rather than adding a new comparison. See [[bloque3-decisiones]].
