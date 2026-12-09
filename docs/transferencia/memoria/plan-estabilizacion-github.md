---
name: plan-estabilizacion-github
description: "Plan de 6 etapas hacia versión estable/GitHub (2026-12-07): UNA etapa por vez con autorización; etapa 1 (marcas duplicadas) hecha"
metadata:
  node_type: memory
  type: project
  originSessionId: 0c70e605-aceb-418b-8f14-27c9e935b08e
  modified: 2026-12-07T04:37:02.135Z
---

El usuario definió el plan el 2026-12-07. Las etapas son:
1. marcas duplicadas;
2. desactivar funciones incompletas con el aviso «Programando, próximamente disponible»;
3. dólar manual;
4. cotización china desde un PDF, con EXW + 22 %, conciliación y sin tocar la base;
5. importar los costos a la real, con respaldo;
6. informe para GitHub, sin commit ni push.

Regla: ejecutar una etapa por vez. Al terminar cada una, informar y esperar autorización explícita antes de pasar a la siguiente.

Etapa 1, hecha el 2026-12-07: la marca no estaba duplicada como registro. 1874 modelos del catálogo ya incluyen la marca en su nombre. La corrección es solo de visualización: `Dispositivo::nombreVisible` y `nombreCompleto()`, más `resources/js/lib/nombreEquipo.ts`, con la misma regla. No se cambiaron datos, claves (`claveDe`) ni búsquedas. Las pruebas están en `tests/Feature/MarcasDuplicadasTest.php`.

**Why:** el usuario quiere control paso a paso.
**How to apply:** no empezar la etapa siguiente sin un «autorizo» explícito. Para mostrar marca + modelo, usar siempre nombreVisible / nombreEquipo.
