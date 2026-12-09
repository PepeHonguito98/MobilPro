---
name: etapa21-decisiones
description: "Etapa 21 cerrada 2026-12-05 salvo build (OOM del equipo); decisiones de horarios iniciales, conciliación, cargos manuales, reinicio demo y entorno de copia"
metadata:
  node_type: memory
  type: project
  originSessionId: 2a9ac2a4-a13a-4c09-b173-0f6b73c53287
  modified: 2026-12-05T23:23:47.001Z
---

Etapa 21 implementada el 2026-12-05 (sin commit; sin migraciones). Pendiente: `npm run build` no pudo correr por falta de RAM del equipo (~1 GB libre de 8), tsc limpio.

Decisiones que no se deducen del código:
- Horario inicial (lun-vie 10:30-19, sáb 10:30-15, dom cerrado) RIGE mientras no haya horario guardado (`inicial: true`), sin escribirse en la base; ni mobilpro ni mobilpro_demo tenían `ajustes.negocio` guardado.
- Diferencia CC vs «Clientes» de $241.000 en demo = 7 órdenes aprobadas sin entregar (criterio vigente), no error. Comando `contabilidad:verificar [--demo]` (solo lectura) y vista Contabilidad → Conciliación.
- Cargos/ajustes manuales de CC: contrapartida CONFIGURABLE por código de cuenta (Ajuste `contabilidad.cuenta_cargos_manuales`), por defecto sin asiento; no se inventó cuenta.
- Reinicio demo heredado (etapa 14) dejaba la demo rota en PostgreSQL (vaciaba medios_pago/cuentas_contables/gasto_categorias); ahora se copian de la real. Reinicio exige escribir REINICIAR y restablece escenario/velocidad. NO se ejecutó sobre mobilpro_demo (decide el usuario).
- tsconfig: se comentó `baseUrl` (TypeScript 7 lo rechaza y ocultaba errores reales).
- Entorno de prueba: bases `mobilpro_copia` y `mobilpro_demo_copia` (copias con datos reales), usuario e2e solo en la copia, `.claude/launch.json` «mobilpro-copia» en puerto 8010.

**Why:** el usuario pidió no inventar criterios contables ni tocar la base real.
**How to apply:** seguir con etapa 22 desde acá; ver [[etapas21-25-simulador-autorizacion]] y [[etapas17-20-decisiones]].
