# Etapa 11: Clientes y cuentas corrientes

La sección **Clientes** (`/panel/clientes`) está en el menú lateral, entre Dispositivos y Equipos. Guarda personas, sus medios de contacto, datos de facturación opcionales y una cuenta corriente con dinero a favor y deudas.

No toca los módulos, las compatibilidades, el catálogo, los equipos ni los proveedores.

## 1. Pantallas

| Pantalla | Ruta | Qué hace |
|---|---|---|
| Listado | `panel.clientes.index` | Lista compacta: nombre, contacto principal con sus acciones directas, saldo y estado de la cuenta. Ver los detalles abajo. |
| Nuevo cliente | `panel.clientes.create` | Datos personales, contactos («Agregar contacto»), datos de facturación (plegables) y observaciones. |
| Ficha | `panel.clientes.show` | Arriba, el saldo y los botones de la cuenta corriente siempre a la vista. Debajo, las secciones en orden: datos personales, contactos, datos de facturación, historial de la cuenta corriente y observaciones. |
| Editar | `panel.clientes.edit` | Datos personales, de facturación y observaciones. Los contactos se administran desde la ficha. |

**Detalles del listado:**
- Se busca por nombre, apellido (en cualquier orden), teléfono, DNI o CUIT. Los números se encuentran con o sin espacios, guiones o puntos.
- Filtros por estado de cuenta y por activos o dados de baja.
- Se ordena por apellido, nombre, mayor deuda, más dinero a favor o últimos agregados.
- Paginación de 50.

**Baja lógica.** «Dar de baja», con confirmación, oculta al cliente del listado de activos. **No borra nada**: contactos, datos fiscales y movimientos se conservan. Desde la ficha se puede **restaurar**. Mientras está dado de baja, la ficha es de solo lectura.

## 2. Contactos

Un cliente puede tener varios contactos. Los tipos son teléfono, WhatsApp, correo, Instagram, Facebook, otra red social u otro. Cada uno lleva una etiqueta y observaciones opcionales.

**Contacto principal:**
- Hay exactamente uno si el cliente tiene contactos.
- Al elegir otro, el anterior se desmarca solo, en la misma transacción.
- Si se elimina el principal, pasa a serlo el más antiguo que quede.
- La base de datos lo garantiza con el índice único parcial `cliente_contactos_un_principal`.

**Acciones directas.** Las arma Laravel con `ClienteContacto::acciones()`. El dato guardado nunca se reescribe.

| Tipo | Acción |
|---|---|
| Teléfono | `tel:` con los dígitos. |
| WhatsApp | `https://wa.me/<dígitos>`, solo si el número ya trae el código de país (`+54…` o `0054…`). Si no lo trae, **no se inventa un prefijo**: se ofrece «Llamar» y un aviso para cargarlo con +54 9. |
| Correo | `mailto:`, si es válido. |
| Instagram | El enlace guardado, o `instagram.com/<usuario>` a partir de `@usuario`. |
| Facebook, otra red u otro | Solo si se guardó un enlace `http(s)://` o `www.…`. Si no, se muestra sin acción. |

## 3. Datos de facturación

- Son todos opcionales: tipo y número de identificación, razón social, nombre fiscal, domicilio, localidad, provincia, código postal, país, condición frente al IVA y correo de facturación.
- Si se vacían todos, no queda ninguna fila.
- Validaciones de formato:
  - DNI: 7 u 8 dígitos.
  - CUIT y CUIL: 11 dígitos.
  - Un número sin tipo no se acepta.
- **No** se emiten facturas ni hay integración con ARCA.

## 4. Cuenta corriente

Es un **libro de movimientos**. El saldo **no se guarda** en ningún lado: se calcula como `SUM(importe × signo)`.

- `importe` es `decimal(14,2)` y siempre positivo.
- `signo` vale +1 a favor del cliente o −1 deuda.
- Saldo > 0 = dinero a favor; saldo < 0 = deuda pendiente.
- Así, un pago mayor que la deuda deja el excedente a favor sin cálculos aparte.
- En PHP los importes se manejan como texto con BCMath (`App\Support\Clientes\Dinero`). **Nunca con float.**

| Tipo | Efecto | Regla |
|---|---|---|
| Dinero a favor (`credito`) | +1 | — |
| Deuda o cargo (`cargo`) | −1 | — |
| Pago de deuda (`pago`) | +1 | Exige deuda pendiente. El excedente queda a favor. |
| Devolución al cliente (`devolucion`) | −1 | No puede superar el dinero a favor. |
| Ajuste (`ajuste`) | ±1 según «a favor» o «en contra» | El motivo es obligatorio. |
| Reversión (`reversion`) | Opuesto al original | Solo desde «Revertir», con motivo. Una vez por movimiento; una reversión no se revierte. |

**Cada movimiento guarda:**
- cliente, tipo, importe, fecha y hora de la operación, concepto y observaciones;
- el usuario que lo registró y `created_at`;
- `movimiento_revertido_id`, si es una reversión;
- `origen_type` / `origen_id`, ver la sección 5.

**Seguridad:**
- **Inmutables.** No hay rutas para editar ni borrar movimientos. El modelo lo impide con una excepción y la base también, con el trigger `cliente_movimientos_inmutables` en PostgreSQL y otro equivalente en SQLite para los tests. Los errores se corrigen con una reversión o un ajuste.
- **Validez.** PostgreSQL controla `CHECK (importe > 0)` y `CHECK (signo IN (-1, 1))`.
- **Sin borrado físico.** `cliente_movimientos.cliente_id` es `restrictOnDelete`: un cliente con movimientos no se puede borrar físicamente.
- **Concurrencia.** `CuentaCorriente::registrar()` y `revertir()` corren en una transacción y bloquean la fila del cliente con `SELECT … FOR UPDATE`. Las operaciones simultáneas sobre un mismo cliente se hacen en fila y las validaciones ven el saldo real.
- **Referencias manipuladas.** Las rutas de contactos y movimientos usan `scopeBindings()`: un contacto o movimiento de otro cliente da 404.

**Historial (ficha):**
- Muestra fecha, concepto, tipo, importe con signo y **saldo resultante**.
- El saldo resultante se calcula con `SUM(...) OVER (ORDER BY fecha, id)` sobre todos los movimientos, aunque se filtre por período o tipo.
- Indica quién registró cada movimiento y las reversiones en ambos sentidos.
- Muestra 25 movimientos por página.

**Fecha.** La aplicación trabaja en UTC. La fecha del movimiento se carga y se muestra en la hora del negocio (`America/Argentina/Buenos_Aires`, `CuentaCorriente::ZONA`), y no se aceptan fechas futuras.

## 5. Preparado para integraciones

`CuentaCorriente::registrar($cliente, $datos, $usuario, $origen)` acepta un modelo de origen y lo guarda en `origen_type` / `origen_id`, que es nullable y polimórfico. El historial ya lo muestra.

Cuando existan ventas o reparaciones, alcanza con llamar a `registrar()` desde ahí: no hace falta cambiar la cuenta corriente. **No** se crearon tablas de ventas, reparaciones ni facturación.

## 6. Tablas (migración `2026_12_03_180000_create_clientes_tables`)

| Tabla | Columnas principales |
|---|---|
| `clientes` | nombre, apellido, fecha_nacimiento, observaciones, timestamps, `deleted_at`. Índice (apellido, nombre). |
| `cliente_contactos` | cliente_id (FK cascade), tipo, valor, etiqueta, principal, observaciones. Índices: valor y el único parcial del principal. |
| `cliente_datos_fiscales` | cliente_id (FK única, cascade), los 11 campos fiscales. Índice: numero_identificacion. |
| `cliente_movimientos` | cliente_id (FK restrict), tipo, importe decimal(14,2), signo, fecha, concepto, observaciones, user_id (FK restrict), movimiento_revertido_id (FK propia, única), origen_type/origen_id, timestamps. Índices: (cliente_id, fecha, id) y (cliente_id, tipo). |

Es reversible: `down()` elimina solo estas tablas y la función del trigger.

## Archivos

| Archivo | Qué es |
|---|---|
| `app/Models/Cliente.php`, `ClienteContacto.php`, `ClienteDatosFiscales.php`, `ClienteMovimiento.php` | Modelos. |
| `app/Support/Clientes/CuentaCorriente.php` | Registro, reversión, saldo e historial. |
| `app/Support/Clientes/Contactos.php` | Regla del contacto principal. |
| `app/Support/Clientes/Dinero.php` | Importes exactos con BCMath. |
| `app/Http/Controllers/Panel/Clientes/*` | Clientes, contactos y movimientos. |
| `app/Http/Requests/ClienteRequest.php`, `ContactoRequest.php`, `MovimientoRequest.php` | Validaciones. |
| `resources/js/pages/Clientes/{Index,Form,Show}.tsx` | Pantallas. |
| `resources/js/components/clientes/*` | Componentes. |
| `resources/js/types/clientes.ts` | Tipos. |
| `tests/Feature/ClientesTest.php` | 25 tests. |
