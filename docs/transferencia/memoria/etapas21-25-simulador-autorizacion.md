---
name: etapas21-25-simulador-autorizacion
description: "Autorización integral 2026-12-05 para etapas 21-25 y simulador S1-S10, sin pedir aprobación entre etapas; valores iniciales y límites"
metadata:
  node_type: memory
  type: project
  originSessionId: 098c6021-2644-4e23-8c08-a9912f2dbf8a
  modified: 2026-12-05T22:30:06.263Z
---

El 2026-12-05 el usuario autorizó implementar, sin aprobaciones intermedias, las etapas 21 (estabilización), 22 (Presupuestar/Cotizar/Cotizado, precio de diagnóstico, recargos, seña explícita, versión de términos), 23 (formularios plegables), 24 (tema claro/oscuro), 25 (modo simple/avanzado) y simulador S1-S10. Sigue prohibido commit/push.

Valores iniciales dados: lun-vie 10:30-19:00, sábado 10:30-15:00, domingo cerrado (editables en Ajustes). Términos: URL de muestra editable (no hay oficial). Recargos y precio de diagnóstico: configuración editable SIN valores predeterminados inventados.

Contabilidad: autorizó corregir los 398 asientos demo, la diferencia de $241.000 CC vs contabilidad y los cargos manuales sin asiento, pero no borrar/revertir asientos sin determinar origen; documentar criterios, no afirmar cumplimiento fiscal.

Demo: autorizó botón «Reiniciar simulación» que borre todos los datos de prueba de mobilpro_demo (verificando la conexión, sin tocar usuarios/roles/config de la real, repetible, con confirmación).

**Why:** quiere avanzar autónomo hacia las pruebas operativas del lunes 7/12/2026 y luego el simulador.
**How to apply:** no pedir aprobación entre estas etapas; detener solo una operación que arriesgue la base real; respaldar antes de cada migración. Ver [[etapas17-20-decisiones]].
