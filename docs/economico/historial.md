# Historial de cambios del módulo económico y contable

## 2026-12-12 — Etapa 0: consolidación contable

**Cambios**
- Sincronización de asientos separada en contabilizadores por origen (`app/Support/Finanzas/Contabilizadores/`). Mismos asientos que antes, comprobado contra una copia literal del código anterior (`tests/Soporte/SincronizarLegado.php`).
- Migración `2026_12_23_100000_etapa0_consolidacion_contable`: `asientos.diario`, `asiento_lineas.linea_negocio` y la tabla `contabilidad_inicio`. Solo agrega; los asientos viejos conservan `diario` en NULL y se clasifican por su origen.
- `Contabilidad`: inicio de la contabilidad (`fechaInicio`, `fijarInicio`, `impactoDeInicio`), asientos con diario y línea de negocio, la reversión los hereda, los libros arrancan en el inicio.
- `Invariantes` y comandos `contabilidad:verificar` (ampliado) y `contabilidad:inicio-simular`.
- `contabilidad:verificar` ahora reconoce los asientos del Modo Avatar (`avatar_*`), que antes habría marcado como «origen desconocido».

**Pruebas:** suite completa en paralelo 1117/1117 pasan (6 pruebas nuevas en `Etapa0ContabilidadTest`). Migración aplicada en la base demo (`mobilpro_demo`). La base real **no** se migró.

**Hallazgos en la base real (solo lectura, sin tocar)**
- 28 asientos, del 8 al 11/12/2026, numerados 24 a 51 (faltan los 1 a 23). Todos cuadran.
- La venta VT-000002 tiene una devolución de $4.000 y además está anulada: «Ventas de mercadería» queda en −$4.000. Es una decisión funcional pendiente.
- La conciliación de cuenta corriente muestra $4.000 (esa venta) y $10.000 (cargos manuales sin contrapartida elegida) sin explicar. Ya existían antes de esta etapa.

**Pendiente de esta etapa:** migrar la base real (con respaldo del propietario verificado con SHA256). Hasta entonces el código funciona igual en una base sin migrar.

## 2026-12-12 — Etapa 0: revisión previa al cierre (solo análisis, sin cambios de código)

- Se preparó el procedimiento de respaldo y verificación de la base real: [respaldo-real.md](respaldo-real.md). No se migró la real (confirmado por consulta: 28 asientos, sin la tabla `contabilidad_inicio`).
- **Los $10.000 sin explicar de la conciliación** son el movimiento manual #28 («Dinero a favor», concepto «Anticipo», cliente 10, 08/12/2026 20:28, sin operación de origen y sin movimiento de caja). La sincronización solo asienta cargos y ajustes manuales —los créditos no—, así que aunque se elija la cuenta de contrapartida seguirían sin asiento. Corrige un dato del informe anterior, que lo atribuía solo a la cuenta sin elegir.
- **VT-000002**: la anulación revirtió en la cuenta corriente la devolución, pero el asiento de la devolución (N.º 47) quedó vigente. `RegistroVentas::anular` no revisa si la venta tiene devoluciones. Regla propuesta en el informe de cierre (sin implementar).

## 2026-12-12 — Etapa 0: migración aplicada en la base real

- Respaldo `mobilpro-20261212-1907-antes-etapa0.dump` (735.411 bytes, SHA256 `889D460C…C4F44`, verificado contra su `.sha256`; `pg_restore --list` con 986 entradas). Segunda copia y restauración en `mobilpro_verif_etapa0` no confirmadas.
- Ensayo en `mobilpro_verif_real_p01` (copia vieja de la real, sin asientos) y luego en `mobilpro` con `--path`: migración registrada (lote 28). Conteos idénticos antes y después (28 asientos, 56 líneas, 15 caja, 27 CC, 2 ventas, 7 entregas; sumas iguales).
- `contabilidad:verificar` sobre la real: asientos, reversiones, caja y proveedores en orden. Único hallazgo: $6.000 sin explicar (VT-000002 +$4.000 y «Anticipo» −$10.000), ya conocidos; sin corregir.

## 2026-12-12 — Etapa 3A: base técnica del desglose neto / impuesto / total

- Nuevos: migración `2026_12_24_100000_etapa3a_desglose_impositivo.php` (no aplicada en ninguna base), modelos `Alicuota` y `ComprobanteDesglose`, `Esquema\Etapa3A`, `Support\Impuestos\Desglose`, `tests/Feature/Etapa3ADesgloseTest.php` (4 pruebas).
- Suite completa en paralelo: 1121/1121. Ningún flujo existente cambió.
- Pendiente: decisiones del propietario para integrarlo (ver plan maestro).

## 2026-12-12 — Etapa 3A cerrada: desglose integrado y migrado

- Integrado en ventas, gastos y compras a proveedores (alícuota a mano, neto o incluido), pantalla de alícuotas en Ajustes con la capacidad `ajustes.impuestos`, detalle de venta con el desglose y alias `orden_entrega` preparado. `alicuotas` se conserva al reiniciar la demo.
- Migración `2026_12_24_100000_etapa3a_desglose_impositivo` aplicada en `mobilpro_demo` y `mobilpro` (ensayada antes en una copia de la real). Conteos y sumas idénticos antes y después en ambas; 28 asientos de la real conservados; `alicuotas` y `comprobante_desgloses` vacías (nada precargado).
- Suite completa en paralelo: 1125/1125 (8 pruebas propias). `npm run types:check` y Pint en orden; el frontend compiló.
- `contabilidad:verificar` en la real: sin cambios respecto de antes ($6.000 sin explicar: VT-000002 y el «Anticipo»).
- Preparación de la etapa siguiente: [etapa1-preparacion.md](etapa1-preparacion.md).

## 2026-12-12 — Etapa 1 (Tesorería): implementada; migrada en demo, real pendiente de respaldo nuevo

- Migración aditiva `2026_12_25_100000_etapa1_tesoreria.php` (entidades y cuentas financieras, cuenta por defecto de cada medio, `caja_movimientos.cuenta_financiera_id`, acreditaciones, socios y sus movimientos, extractos, líneas, historial de conciliación y cierres de caja). Nada se precarga.
- Servicios en `app/Support/Tesoreria` (`Cuentas`, `Acreditaciones`, `Socios`, `Extractos`, `Conciliacion`, `Cierres`) y guarda `Esquema\Etapa1Tesoreria`. Cada cuenta financiera crea su cuenta contable `1.1.NN`; sin cuenta asignada el movimiento sigue en la cuenta de su medio (comportamiento anterior intacto).
- Transferencias entre cuentas; acreditaciones con comisión y retenciones cargadas a mano y su cuenta contable elegida a mano; aportes y retiros con contrapartida elegida a mano (sin criterio contable por defecto); importador CSV genérico con vista previa, deduplicación y mapeo de columnas; conciliación manual con historial; cierres de caja con diferencia y motivo.
- Permisos nuevos `tesoreria.cuentas`, `tesoreria.socios` y `tesoreria.conciliar` (Programador y permiso individual «administrar»); el resto usa `finanzas.ver/registrar/anular`. Los roles no se tocaron.
- Pruebas: 11 propias; suite completa en paralelo 1136/1136; `types:check`, Pint y build en orden.
- Migrada en `mobilpro_verif_real_p01` (copia) y `mobilpro_demo`: conteos y sumas idénticos, `contabilidad:verificar` sin inconsistencias nuevas. La real queda a la espera de un respaldo nuevo hecho por el propietario.

## 2026-12-12 — Etapas 1, H, 2, 3B, 4, 5 y 6 implementadas

- Etapa 1 migrada en la real (lote tras el respaldo y los conteos idénticos: 28 asientos, mismas sumas).
- Hito H: `Apertura` (asiento de apertura inmutable, una vez, con saldos cargados a mano; el dinero entra también al libro de caja como `apertura`) y pantalla «Puesta en marcha». Con la apertura cargada, el control de caja se compara desde el inicio.
- Etapa 2: `CuentasPorPagar` (antigüedad) y `GastosRecurrentes`; migración `2026_12_26_100000`.
- Etapa 3B: `LibroImpuestos` y exportación CSV, solo informe.
- Etapa 4: `personal` y `costos_laborales`, `CostoLaboralGestion`; migración `2026_12_27_100000`.
- Etapa 5: `Balances` (situación, cierre de ejercicio, flujo proyectado). El estado de resultados excluye el asiento de cierre.
- Etapa 6: `Rentabilidad` (panel y margen por orden, técnico, cliente).
- Migraciones 2026_12_26 y 2026_12_27 aplicadas en la copia, la demo y la real: conteos idénticos. Suite completa 1152/1152, `types:check`, Pint y build en orden. `contabilidad:verificar` en la real sin cambios (−$6.000 preexistente).

