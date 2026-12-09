---
name: etapa-responsabilidades-plan
description: "Etapa 22 (A–D) IMPLEMENTADA y migrada en demo y en REAL (mobilpro) 2026-12-07; simulador sigue demo-only"
metadata:
  node_type: memory
  type: project
  originSessionId: 0c70e605-aceb-418b-8f14-27c9e935b08e
  modified: 2026-12-07T03:54:23.527Z
---

2026-12-07 (tarde): por pedido explícito del usuario se aplicó también en mobilpro, SOLO esa migración. Respaldo: mobilpro-20261207-0412-antes-etapa22.dump, SHA256 22b20769…4f47b9 (con .sha256 al lado). Las huellas md5 de las tablas comerciales quedaron idénticas. Las 2 migraciones del simulador (2026_12_12 y 2026_12_13) siguen solo en la demo, a propósito.

2026-12-07: la etapa 22 (A–D) está implementada. La migración `2026_12_15_100000_etapa22_responsabilidades` se aplicó SOLO en mobilpro_demo. Respaldo previo: `mobilpro_demo-20261207-0329-antes-etapa22-migracion.dump`, SHA256 07484a10…8db39198. mobilpro (la real) quedó con 47 migraciones, sin cambios; demo_r0 tampoco se migró. No se hizo commit.

Decisiones conservadoras tomadas sin consultar al usuario (documentadas en el informe final):
- ventas.devolver no se amplió a otros roles;
- el cambio de producto exige además ventas.crear;
- una venta de cambio sin cliente no se puede anular;
- el saldo a favor solo se usa en bases migradas;
- el reintegro con cliente tiene como tope lo pagado de más;
- al aprobar una solicitud, quien aprueba queda como autor del dato;
- para quien supervisa, «Requieren intervención» incluye toda orden atrasada;
- el actor `recepcion` del simulador equivale a asistente (nivel 40).

Trampas encontradas:
- Ajustes no cambia de base en simulación (AplicarModoSimulacion excluye panel/ajustes). Por eso los tipos de equipo usan `enBaseOperativa`, como los medios de pago.
- ReinicioDemo hace TRUNCATE de todo lo que no está en CONSERVAR. tipos_equipo y fallas se agregaron a CONSERVAR porque se siembran en la migración. Toda tabla de configuración nueva debe ir ahí.
- Toda tabla nueva con FK restrict a ordenes_reparacion debe limpiarse en RetirarDemoCommand.
- Etapa17aIntegridadTest y Etapa17eRendimientoTest fallan entre las 00:00 y las 01:00 hora de Argentina, porque dependen de la hora. No es una regresión.

Revisión visual: front.php del scratchpad con DB_DATABASE=mobilpro_demo, ModoDemo::entrar() y usuarios ficticios ≥1000001 (actores). Se fija el nivel de Jerarquia en memoria. Ver [[modo-oscuro-sesiones-decisiones]].

**Why:** para retomar sin repetir la auditoría, y para no migrar la real sin pedido explícito.
**How to apply:** mobilpro ya tiene la etapa 22. Las migraciones del simulador no van a la real. Para cualquier migración nueva en la real, seguir el procedimiento, con respaldo, SHA256 y current_database(). Antes de cualquier etapa nueva, revisar CONSERVAR y RetirarDemo.
