---
name: etapa16b-decisiones
description: Etapa 16B — A y B aplicadas en real 2026-12-05; categoría F/M obligatoria por orden; 96 órdenes demo se conservan OR-DEMO (opción C)
metadata:
  node_type: memory
  type: project
  originSessionId: 098c6021-2644-4e23-8c08-a9912f2dbf8a
  modified: 2026-12-05T04:13:04.516Z
---

Etapa 16B, informada el 2026-12-05.

- **Parte A (datos económicos):**
  - Capacidades `inventario.precios` y `ordenes.importes`, solo para socio y vendedor; el admin las tiene por '*'.
  - El filtrado está en los controladores, con `DatosEconomicos`.
- **Parte B (numeración), decidida por el usuario:**
  - Órdenes OR-F-000001 (minorista) y OR-M-000001 (mayorista), con contadores separados. Ventas VT-000001. OC-000001 queda reservado; NO hay módulo de compras.
  - Sin año y sin prefijo DEMO. La demo usa su propia tabla `numeradores`.
- **Implementación:**
  - `ordenes_reparacion.categoria_cliente` se congela al crear la orden.
  - `numero_anterior` se agregó en órdenes y ventas; la búsqueda funciona por los dos números.
  - Migración `2026_12_07_100000_etapa16b_numeracion`.
- **Regla de clasificación:** la categoría histórica NUNCA se deduce automáticamente. Los clientes anteriores a la etapa 15 tienen «minorista» por el valor predeterminado. La evidencia por xmin de PostgreSQL solo vale en la base viva, no en una restaurada. Se clasifica con `php artisan ordenes:numeracion --clasificar=ID:cat --aplicar`.
- **Base real:** orden 1 → OR-F-000001 y orden 2 → OR-M-000001, clasificadas con evidencia (cliente sin cambios desde su alta, posterior a la columna). Respaldo: `mobilpro-20261205-antes-etapa16b-numeracion.dump`.
- **Cierre de B (2026-12-05), decidido por el usuario:**
  - **Opción C:** las 96 órdenes demo conservan OR-DEMO-2026-… para siempre (no renumerar, no clasificar, no regenerar). Las ventas demo ya están en VT.
  - ~~Categoría obligatoria por orden~~ — **REEMPLAZADO 2026-12-06** por [[correcciones-funcionales-decisiones]]: la clasificación vive en la ficha del cliente (obligatoria al crearlo), la orden la toma de ahí y no la cambia.
  - Procesos automáticos de la demo (CargaDemo, Simulador, seeder): desde 2026-12-06 usan la categoría de la ficha del cliente (ya no `GeneradorDemo::categoriaOrden`).

**Why:** el usuario exige no suponer categorías y proteger los datos antes de migrar.
**How to apply:** no tocar las 96 OR-DEMO. La categoría de la orden sale de la ficha del cliente (ver correcciones funcionales). No avanzar de etapa sin revisión.

Related: [[etapa16a-decisiones]], [[etapa15-decisiones]]
