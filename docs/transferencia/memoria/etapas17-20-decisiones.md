---
name: etapas17-20-decisiones
description: "Etapas 17-20 aplicadas en real y demo 2026-12-05 (tablero, cronómetro, pactadas, finanzas/contabilidad, modo simple); criterios contables y decisiones menores"
metadata:
  node_type: memory
  type: project
  originSessionId: 098c6021-2644-4e23-8c08-a9912f2dbf8a
  modified: 2026-12-05T13:40:28.506Z
---

Etapas 17A-E, 18, 19 y 20 implementadas y migradas en mobilpro y mobilpro_demo el 2026-12-05 (respaldos `*-20261205-1023-antes-etapas17-20.dump` + SHA256 en MobilPro-respaldos). Sin commit ni push.

Decisiones que no se deducen del código:
- Contabilidad = gestión interna, no fiscal ni certificada (19G). Servicio de reparación se reconoce al ENTREGAR; la cuenta corriente carga al APROBAR la cotización → la cuenta contable Clientes difiere de las cuentas corrientes en lo aprobado sin entregar (no es error).
- Cargos/ajustes manuales de cuenta corriente no generan asiento; pagos a proveedores se asientan desde la caja; orden_costos no genera asiento.
- Asientos automáticos: se generan al abrir Informes/Contabilidad si hay pendientes (Contabilidad::alDia, con candado), además del botón Sincronizar.
- Costos: USDT de proveedor no se convierte; ventas/repuestos anteriores a la etapa 19 quedan "sin costo" (no se estima).
- Socio tiene `ordenes.pactar` (excepción a "socio solo consulta", pedida en etapa 18).
- Modo simple/avanzado: predeterminado avanzado; solo presentación, nunca permisos (users.preferencias.modo).
- Consultas en modo simulación: nunca subconsultas a tablas de la base real (usuario_roles) desde la demo → usar pluck (fallo encontrado en PactadasController).

**Why:** el usuario pidió documentar decisiones menores y no inventar criterios fiscales.
**How to apply:** respetar estos criterios al tocar finanzas; ver [[etapa16b-decisiones]] y [[publicacion-github-pendiente]].
