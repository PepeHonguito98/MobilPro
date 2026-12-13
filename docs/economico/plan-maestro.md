# Plan maestro económico y contable de MobilPro (V3)

Hoja de ruta para administrar económicamente MobilXpress. Cada etapa necesita autorización
expresa del propietario para empezar. El historial de lo hecho está en
[historial.md](historial.md).

## Contabilidad de gestión y contabilidad fiscal

| | **Gestión** (existe) | **Fiscal** (no existe) |
|---|---|---|
| Para qué | Decidir y controlar el negocio | Cumplir con ARCA, el contador y los libros legales |
| Criterio | El del propietario, explícito. Ejemplo: el servicio se reconoce al entregar. | El que fijan la norma y el contador |
| Quién decide | Propietario | **Contador y propietario** |

Cada pantalla, informe y asiento se etiqueta como de gestión o fiscal. La fiscal se construye
al lado de la de gestión, sin reemplazarla.

## Orden de las etapas

**0 → 3A → 1 → H → 2 → 3B → 4 → 5 → 6** (la 5 puede ir antes que la 4).

| Etapa | Contenido | Estado |
|---|---|---|
| **0. Consolidación contable** | Contabilizadores por origen, diario, línea de negocio, inicio de la contabilidad, controles de integridad | **Hecha y migrada en la real** (2026-12-12) |
| **3A. Desglose neto / impuesto / total** | Estructura neutral en ventas y compras; alícuotas configurables | **Hecha y migrada en demo y real** (2026-12-12) |
| **1. Tesorería** | Entidades y cuentas financieras (cualquier banco o billetera), acreditación de tarjetas, extractos CSV, conciliación bancaria, aportes y retiros de socios | **Hecha y migrada en demo y real** (2026-12-12). Pendiente de configurar: cuentas reales y saldos iniciales, criterio contable de aportes/retiros, comisiones y retenciones (contador), moneda extranjera, formato de extractos por entidad, permisos de roles |
| **H. Puesta en marcha contable** | Fecha de inicio, saldos iniciales y asiento de apertura, numeración de asientos | **Mecanismo hecho** (pantalla «Puesta en marcha»: fecha de inicio y asiento de apertura con saldos cargados a mano). **Sin ejecutar en la real**: faltan la fecha de inicio, los saldos y la confirmación del contador sobre IVA |
| **2. Compras y cuentas por pagar** | Documento de compra con ítems, costeo, vencimientos, gastos recurrentes | **Hecha y migrada en demo y real**: antigüedad de deuda por vencimiento y gastos recurrentes (avisan, nunca registran solos). El documento de compra con ítems y costos ya existía. Pendiente: ingreso de la compra al stock y costeo (decisión del propietario) |
| **3B. Fiscal** | Libro de IVA, percepciones, retenciones, facturación electrónica | **Parcial**: libro de impuestos de gestión con CSV (informe, no declaración). No hecho: percepciones, retenciones sufridas como impuesto y facturación electrónica (requieren al contador y certificados de ARCA) |
| **4. Nómina** | Costo laboral real de gestión (no liquidación legal) | **Hecha y migrada en demo y real**: personal y costo laboral de gestión pagado como gasto. No liquida sueldos ni cargas (decisión del contador) |
| **5. Balances y cierres** | Balance general, cierre de ejercicio, flujo proyectado | **Hecha** (sin migración): situación patrimonial, cierre de ejercicio como asiento reversible y flujo proyectado sin cobranzas |
| **6. Rentabilidad, presupuestos y auditoría** | Rentabilidad por línea, técnico, orden y cliente; panel de situación económica; rol de contador | **Parcial**: panel de situación económica y rentabilidad por orden, técnico y cliente. No hecho: presupuestos, rol «Contador» (cambio de roles: requiere decisión del propietario) y auditoría integral (al final, como se acordó) |

## Decisiones del propietario

- **D8** (inicio contable): no se contabilizan los períodos anteriores a la puesta en marcha;
  quedan como «no contabilizados» y se fija una fecha de inicio con saldos iniciales.
- **D3** (entidades financieras): configurables, cualquier banco o billetera de Argentina.
- **D1** (fiscal): S.A.S.; se **cree** que es Responsable Inscripta en IVA, **sin confirmar** por el contador.
- Mejoras aprobadas: aportes y retiros de socios (etapa 1), gastos recurrentes (etapa 2), panel de situación económica (etapa 6).

## Pendientes de decisión

- **Bloquean el hito H:** confirmación del contador sobre IVA; fecha de inicio exacta; origen y validación de saldos iniciales; si los precios incluyen IVA; qué hacer con los asientos ya generados antes del inicio; si se reinicia la numeración de asientos; si las operaciones actuales son datos reales o de prueba.
- **Decisión funcional abierta:** anular una venta que ya tiene una devolución (hoy el efecto se cuenta dos veces; ver historial).
- **Operaciones en un período ya cerrado** (con fecha posterior al inicio): bloquearlas o asentarlas en el primer período abierto.
- D2 costeo de inventario; D4 facturación electrónica; D5 nómina; D6 formato para el contador; D7 cierre de ejercicio; quién lleva los libros legales.
- Etapa 1: entidades que se precargan como sugerencia, comisiones y acreditación de tarjetas, cheques, moneda extranjera, formato de los extractos de cada entidad.

## Etapa 0: qué quedó (resumen técnico)

- `app/Support/Finanzas/Contabilizadores/`: un contabilizador por origen (ventas, órdenes, proveedores, caja, cuenta corriente) y un contexto común. `Contabilidad::sincronizar()` solo los ordena y ejecuta. Genera **los mismos asientos** que antes (prueba de equivalencia).
- `Diarios`: diario del asiento (`ventas`, `compras`, `tesoreria`, `varios`, `apertura` reservado) y línea de negocio (`venta`, `servicio`) de cada línea.
- Inicio de la contabilidad (`contabilidad_inicio`, una fila inmutable): lo anterior no se asienta, no cuenta como pendiente, no figura en los libros y no se revierte. Sin fecha fijada todo funciona como antes.
- `Invariantes`: asientos que cuadran, reversiones, caja contra mayor y proveedores contra mayor.
- Comandos de solo lectura: `contabilidad:verificar` (ampliado) y `contabilidad:inicio-simular`.
- Cambios respecto del plan: **no** se agregó una columna «fecha contable» (la fecha del asiento ya lo es); **no** se hizo la sincronización incremental por cursor (reversiones y cambios de estado de documentos viejos obligan a revisar todo, y con el volumen actual no hace falta: se medirá); **no** se creó una tabla «evento → cuenta» (las cuentas de sistema ya se resuelven por `clave` y son editables).

## Etapa 3A: qué quedó (resumen técnico)

- Tablas nuevas (migración `2026_12_24_100000_etapa3a_desglose_impositivo`, **sin aplicar** en ninguna base): `alicuotas` (nombre, tasa, activa; no se borran, se desactivan) y `comprobante_desgloses` (comprobante, alícuota, tasa copiada, neto, impuesto, total; inmutables).
- `App\Support\Impuestos\Desglose`: `partir()` (el importe incluye el impuesto o es el neto, con `Dinero`) y `registrar()` (transacción con bloqueo, una sola vez por comprobante, las líneas tienen que sumar el total, alícuotas activas).
- Neutral: no cambia totales, asientos ni saldos; no se precarga ninguna alícuota. `Etapa3A::migrada()` protege las bases sin migrar.
- Integrada (decisiones del propietario): en **ventas, gastos y compras a proveedores** la alícuota se elige **a mano** en cada comprobante, sin valores por defecto, indicando si el importe es **neto** o **incluye** el impuesto. Con importe neto, el total del comprobante suma el impuesto; con incluido no cambia. Los registros existentes no se alteran.
- Pantalla de alícuotas en Ajustes («Impuestos»), con la capacidad nueva `ajustes.impuestos` (solo Programador y el permiso individual «administrar»). Cada alta y cambio queda en la actividad reservada.
- Preparado para las entregas de órdenes de reparación (alias `orden_entrega`); falta conectarlo.
- Modo avatar: el importe de una venta con desglose no se corrige desde ahí (se anula y se registra de nuevo).
- Pendiente: mostrar el desglose en el listado de gastos y compras (hoy solo en el detalle de la venta).
