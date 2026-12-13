# Etapa 1: Tesorería. Preparación (sin código)

Estado: **propuesta para autorizar**. Nada de esta etapa está implementado. Contabilidad de gestión.

## Punto de partida (verificado en la base real)

- La caja registra movimientos por **medio de pago** (`caja_movimientos.medio`): efectivo, transferencia, tarjeta, otro. No hay cuentas ni entidades.
- El plan de cuentas tiene una cuenta por medio: `1.1.01` Caja: efectivo, `1.1.02` Banco: transferencias, `1.1.03` Tarjetas a acreditar, `1.1.09` Otros. No hay cuenta de socios (aportes y retiros).
- Los movimientos de caja son inmutables (se revierten) y cada uno se asienta con origen `caja:{id}`. El control de integridad `caja` compara el mayor con el libro de caja.

## Objetivo

Saber cuánto dinero hay y dónde, por cuenta real (caja física, cada banco o billetera), y poder conciliarlo contra el extracto de la entidad.

## Alcance propuesto (de menor a mayor riesgo)

1. **Entidades financieras (D3).** Catálogo configurable, sin lista cerrada y sin precarga: cualquier banco o billetera. Se administra en Ajustes con permiso propio, igual que las alícuotas.
2. **Cuentas financieras.** Una cuenta por entidad (y por caja física): nombre, tipo (efectivo, banco, billetera, tarjetas a acreditar), moneda, activa. Cada una tiene su cuenta contable propia (hija de `1.1.xx`), creada al dar de alta la cuenta financiera.
3. **Medio de pago → cuenta financiera.** Cada medio de pago se asocia a una cuenta por defecto, que se puede cambiar al cobrar. Sin la asociación todo sigue como hoy.
4. **Transferencias entre cuentas** (ya existe el origen `transferencia` en `Diarios`). Con comisión opcional.
5. **Aportes y retiros de socios** (mejora aprobada). Cuenta de patrimonio nueva (a definir con el contador); movimiento de caja con motivo obligatorio.
6. **Acreditación de tarjetas.** Cobro con tarjeta queda en «Tarjetas a acreditar» y se pasa a la cuenta bancaria al acreditarse, con comisión y retenciones como datos a cargar a mano. No se calcula ninguna comisión ni retención por defecto.
7. **Extractos CSV y conciliación bancaria.** Importar el extracto de una cuenta, proponer coincidencias con los movimientos de caja y confirmarlas a mano. El formato de cada entidad se define con ejemplos reales.

## Dependencias

- **Etapa 0 y 3A:** hechas.
- **Hito H** (puesta en marcha contable): conviene definir la fecha de inicio **antes** de cargar los saldos iniciales de cada cuenta financiera. La Etapa 1 puede construirse antes, pero los saldos iniciales se cargan en el hito H.

## Cambios técnicos previstos

- Tablas nuevas, aditivas: `entidades_financieras`, `cuentas_financieras`, `caja_movimientos.cuenta_financiera_id` (nulo en lo histórico, que no se reescribe) y conciliaciones/extractos.
- `Caja::registrar` pasa a recibir la cuenta; si no se indica, usa la asociada al medio. En bases sin migrar, todo igual que hoy (patrón `Esquema\Etapa1`).
- Contabilizador de caja: la línea de dinero va a la cuenta contable de la cuenta financiera. Los asientos ya hechos no se tocan.
- Nuevos controles en `Invariantes`: saldo del mayor por cuenta financiera contra el libro de caja.
- Capacidades nuevas (a confirmar): `tesoreria.cuentas` (administrar entidades y cuentas) y `tesoreria.conciliar`. No se otorgan a roles existentes sin autorización.
- Demo: tablas de configuración en `ReinicioDemo::CONSERVAR`; movimientos y extractos se borran al reiniciar.

## Riesgos

- Mezclar caja histórica (sin cuenta) con la nueva: se resuelve con una cuenta «Sin asignar» implícita para lo anterior.
- Doble conteo entre transferencias y cobros: la transferencia es un par de movimientos con una sola operación.
- Redondeo y comisiones: todo con `Dinero`, nunca `float`.
- Conciliar automáticamente movimientos mal asignados: toda coincidencia se confirma a mano.

## Pruebas previstas

Equivalencia con la caja actual (mismos asientos y saldos sin cuentas), saldos por cuenta, transferencias y su reversión, aportes y retiros, acreditación de tarjetas, importación de extractos (duplicados, formato), conciliación manual, permisos y base sin migrar.

## Decisiones que necesito del propietario antes de programar

1. **¿Cuántas cuentas reales hay hoy?** (caja física, bancos, billeteras) y sus saldos al día de inicio, para modelar el caso real.
2. **¿Se opera en moneda extranjera?** Si sí, es otra etapa de diseño.
3. **Tarjetas:** ¿se registra la comisión y las retenciones de cada acreditación a mano, o hay un porcentaje fijo por medio? (no lo asumo).
4. **Aportes y retiros:** ¿qué cuenta de patrimonio usa el contador? ¿Los retiros se distinguen por socio?
5. **Extractos:** un CSV de ejemplo de cada entidad que usen, para definir los formatos.
6. **Permisos:** ¿quién administra cuentas y quién concilia? (hoy solo el Programador tendría ambas).

## Criterio de terminada

Cada cobro y pago cae en una cuenta financiera; los saldos por cuenta coinciden con el mayor; se puede transferir, aportar, retirar y conciliar un extracto; suite completa en verde; migrada en demo y real con respaldo verificado.
