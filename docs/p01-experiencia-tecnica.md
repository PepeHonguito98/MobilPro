# P01 — Reorganización de la experiencia técnica

Fecha: 2026-12-08. Rama `fix/vite-lan-access`, sin commit ni push. La migración P01 **no** se aplicó en `mobilpro` ni en `mobilpro_demo`: solo en la copia descartable `mobilpro_p01` y en SQLite de pruebas.

## Resumen del cambio

| Antes | Ahora |
|---|---|
| Tres entradas de menú: Órdenes, Tablero y Pactadas | Una entrada, **Taller**. Las otras dos páginas siguen funcionando, se abren desde el tablero y dejan marcado «Taller» |
| Tablero en columnas por estado | Tablero único con 4 sectores: **Disponibles**, **En espera**, **Listos**, **Entregados hoy**. Se ordena por la fecha prometida |
| Recepción con precio obligatorio («Fijo» predeterminado) | Tipo de orden (**Diagnóstico y cotización** / **Reparación autorizada**), precio **«A cotizar»** predeterminado y **«No sé el modelo»** |
| La ficha era una sola página larga | Cabecera de trabajo más 5 pestañas: Trabajo · Notas e historial · Checklist · Datos completos · Pagos y entrega |
| Cerrar la orden pasaba por «Cambiar estado» | Botón **«Cerrar orden»** (OK / No reparada), **«Falta repuesto»** y **«Retomar»** |
| El patrón pedía permiso de credenciales y contraseña | El técnico ve el patrón sin reingresar la contraseña y puede registrarlo. Cada vista queda registrada. PIN y contraseña no cambian |

## 1. Archivos modificados

**Backend, nuevos**
- `app/Support/Ordenes/TrabajoTecnico.php`: cerrar, falta repuesto, retomar y checklist técnico.
- `app/Support/Ordenes/SectoresTaller.php`: sectores, etiquetas, urgencia y entregados hoy.
- `app/Support/Estadisticas/EstadisticasTaller.php`: estadísticas por técnico.
- `app/Http/Controllers/Panel/Ordenes/TrabajoTecnicoController.php`
- `app/Models/OrdenChecklistTecnico.php`
- `app/Support/Esquema/P01.php`
- `database/migrations/2026_12_16_100000_p01_experiencia_tecnica.php`

**Backend, modificados**
- `routes/web.php`
- `app/Models/OrdenReparacion.php`
- `app/Http/Requests/OrdenRequest.php`
- `app/Support/Ordenes/RegistroOrden.php`
- `app/Support/Ordenes/Tecnicos.php`
- `app/Support/Ordenes/CredencialesEquipo.php`
- `app/Http/Controllers/Panel/Ordenes/OrdenCredencialController.php`
- `app/Http/Controllers/Panel/Ordenes/TableroController.php`
- `app/Http/Controllers/Panel/Ordenes/OrdenController.php`

**Frontend, nuevos**
- `resources/js/components/ordenes/TableroUnico.tsx`
- `resources/js/components/ordenes/TrabajoTecnico.tsx`

**Frontend, modificados**
- `resources/js/pages/Tablero/Index.tsx`
- `resources/js/pages/Ordenes/Show.tsx`
- `resources/js/pages/Ordenes/Create.tsx`
- `resources/js/components/ordenes/TarjetaOrden.tsx`
- `resources/js/components/ordenes/CredencialOrden.tsx`
- `resources/js/layouts/admin/navigation.tsx`
- `resources/js/layouts/admin/Sidebar.tsx`
- `resources/js/types/operaciones.ts`
- `resources/js/types/tablero.ts`

**Tests**
- Nuevo: `tests/Feature/P01TallerTest.php`.
- Ajustados: `tests/Feature/Etapa17bTableroTest.php` (la vista «A mi cargo» ahora se pide con `?vista=mias`) y `tests/Feature/CorreccionesFuncionalesTest.php` (el valor predeterminado pasó a «A cotizar»).

## 2. Componentes reutilizados (sin reescribir)

- **Estados y reglas.** Se usan `FlujoOrden::cambiar`, con sus transiciones, la autorización del cliente y el historial, más `Tecnicos::tomar`, `Tecnicos::asignar` y `Tecnicos::liberar`, que toman la orden de forma atómica y dejan historial de asignaciones.
- **Notas.** Las notas inmutables (`OrdenNota`, `NotasYCambios`) son las de la etapa 22.
- **Fechas.** `Pactos::fechaEfectiva` y `Pactos::estado` dan la prioridad y la urgencia. No se inventan fechas.
- **Pantallas.** Se reutilizan la tarjeta `TarjetaOrden`, `BotonTomar`, `VerificacionEquipoPanel` y `VincularModelo` (este último es el que usa «Confirmar modelo»).
- **Secciones que ya existían.** Diagnóstico, Cotizaciones, Reparación, Repuestos, `ChecklistCalidad`, `AccionesFinales`, Pagos, Entrega, Fotos, Historial, `PanelCredencial` y `PactoOrden`. Ahora están agrupadas en pestañas, sin cambios internos.
- **Fallas.** «Cambio de FPC» es un registro más del catálogo `fallas` existente.

## 3. Funciones nuevas

### Recepción
- **Tipo de orden.**
  - «Diagnóstico y cotización» (predeterminado): el técnico diagnostica y cotiza, pero no repara.
  - «Reparación autorizada»: pide el importe autorizado y qué autoriza el cliente, ahora en el formulario principal.
- **Precio «A cotizar».** Es una modalidad explícita y no lleva importe.
- **«No sé el modelo: confirmarlo después».** La orden queda como «Modelo a confirmar» y no genera una solicitud de alta al catálogo.
- **«Opciones avanzadas».** Es la sección plegable que antes se llamaba «Datos avanzados». La orden rápida no la necesita.
- **Falla «Cambio de FPC».** Se agregó para celular y tablet, mediante la migración.

### Tablero único
- **Cuatro sectores**, cada uno con su contador y un salto rápido.
- **Filtros:** Todas, Sin asignar, A mi cargo, De otros y Requieren intervención. El selector de técnico solo aparece para quien supervisa.
- **Etiqueta de cada tarjeta.** Dice qué es la orden: «Diagnóstico y cotización», «Reparación aceptada», «Presupuesto enviado: espera respuesta del cliente», «Autorizada: espera repuesto», «Reparación finalizada: falta control de calidad», etc.
- **Urgencia:** «Vencida» (con borde rojo y un aviso arriba), «Vence pronto» y «Sin fecha prometida».
- **Repuesto:** si falta uno, la tarjeta muestra qué falta.
- **Entregados hoy** indica la hora y quién entregó. Tiene un enlace al historial de entregas.

### Ficha de la orden
- **Cabecera de trabajo:** cliente, equipo, falla, técnico, estado, etiqueta y fecha prometida. Si el modelo falta, muestra «Confirmar modelo», que lleva a la pestaña Datos completos, sección Equipo.
- **«Cerrar orden»:**
  - Opciones: OK o No reparada, más una descripción de la reparación y una observación opcional.
  - **OK** deja la orden en «Reparación finalizada» (en control de calidad). Después del control de calidad pasa a «Listo para retirar», y la entrega se registra aparte. Así las tres etapas quedan separadas y la orden nunca se entrega sola.
  - Sin la aceptación del cliente, OK aparece deshabilitado.
  - Queda registrado quién cerró y cuándo.
- **«Falta repuesto»:** registra el material y una nota. La orden pasa a «En espera» y el técnico sigue siendo el responsable.
- **«Retomar reparación»:** la orden vuelve a «En reparación».
- **Checklist técnico opcional:** cada ítem guarda quién lo agregó o lo marcó, y cuándo. No bloquea el cierre.

### Tomar orden
- Asigna la orden y registra fecha y hora.
- Si estaba pendiente, la pasa a diagnóstico. Si era una reparación autorizada o aceptada, la pasa a «En reparación».
- Si espera un repuesto, conserva ese estado.

### Desbloqueo
- El patrón queda visible para quien trabaja órdenes, sin volver a pedir la contraseña. Cada vista queda registrada.
- El técnico puede registrar un patrón (solo patrón).
- No sale en comprobantes ni en mensajes al cliente: eso no cambió.

### Estadísticas
- `GET /panel/taller/estadisticas` (JSON, solo para quien supervisa) da, por técnico: reparadas, no reparadas, cotizadas, entregadas y tomadas.
- No hay ranking ni pantalla todavía.

## 4. Funciones eliminadas o consolidadas

- **Menú.** «Órdenes de reparación», «Tablero del taller» y «Órdenes pactadas» pasan a ser **Taller**. No se borró ninguna ruta.
- **Vista predeterminada.** El tablero abre en la vista por sectores. Las vistas anteriores (columnas, sin asignar, a mi cargo, de otros, intervención) siguen disponibles por URL (`?vista=…`) y desde sus pestañas.
- **Precio fijo.** «Precio fijo» deja de ser el valor predeterminado.
- **Autorización previa.** Salió de «Opciones avanzadas» y pasó al tipo de orden «Reparación autorizada».
- **Cabecera de la ficha.** «Tomar» y «Cambiar estado» pasaron a la cabecera de trabajo. «Cambiar estado» queda como acción secundaria.

## 5. Cambios en la base de datos

Una migración: `2026_12_16_100000_p01_experiencia_tecnica`.
- Tabla nueva `orden_checklist_tecnico`. Sus registros no se pueden borrar.
- Inserta la falla «Cambio de FPC» para celular y tablet si no existe.
- El `down` borra la tabla. Borra la falla solo si ninguna orden la usa.
- No modifica columnas existentes.
- «A cotizar» se guarda como modalidad `null`. «Modelo a confirmar» se guarda en columnas que ya existían: `equipo_no_catalogado` y `solicitud_catalogo = 'a_confirmar'`.

Sin la migración, la aplicación funciona igual, salvo el checklist técnico, que avisa «estará disponible cuando se actualice la base».

**Aplicada en:**
- la copia descartable `mobilpro_p01`, creada desde `mobilpro_r11`;
- antes de aplicarla, se verificó con `current_database()` que la conexión apuntaba a la copia, y se guardó el respaldo `mobilpro_p01_antes.dump` (SHA256 verificado) en la carpeta temporal de la sesión.

**No aplicada en:** `mobilpro` ni `mobilpro_demo`. Aplicarla en esas bases requiere autorización.

## 6. Pruebas ejecutadas

- **`P01TallerTest`:** 18 tests, 342 aserciones. Cubren los escenarios 1 a 19 del pedido, más los filtros, el patrón, el modelo a confirmar, «Cambio de FPC», las acciones de la ficha y las estadísticas.
- **Suite completa (Pest):** escenario 20, sin regresiones.
- **`npx tsc --noEmit`** y **`npm run build`**.
- **Prueba visual con navegador** sobre `mobilpro_p01`, con un servidor que solo atiende si la conexión apunta a esa copia. Se hizo con un administrador y con un técnico de prueba, en escritorio y en celular (390 px). Recorrido completo:
  1. Recepción rápida sin precio, con «No sé el modelo» y la falla «Cambio de FPC».
  2. El técnico toma la orden y pasa a «En diagnóstico».
  3. Confirmar modelo y verificar el equipo.
  4. Diagnóstico.
  5. Cotización enviada: la orden va a «En espera» y «Cerrar orden OK» queda deshabilitado.
  6. Aceptación del cliente: vuelve a «Disponibles» como «Reparación aceptada».
  7. Falta repuesto: «En espera», con el mismo técnico.
  8. Checklist y nota.
  9. Retomar.
  10. Cerrar orden OK: «Reparación finalizada», registrando quién y cuándo.
  11. Control de calidad y «Listo para retirar».
  12. Entrega: aparece en «Entregados hoy» con hora y responsable.
  13. El historial de estados queda completo y en orden.

## 7. Resultados

- `P01TallerTest`: 18/18.
- Suite completa: **736 de 740**. Las 4 que fallan ya fallaban antes de P01:
  - `Budgets/DashboardTest` (2 tests);
  - `ReseteoDatosTest` (2 tests).
- Una prueba falló en la primera corrida y se corrigió. Verificaba en el código del formulario el antiguo valor predeterminado «fijo»; se actualizó a «A cotizar». La regla del servidor no cambió.
- Fallas visuales encontradas y corregidas durante la prueba:
  - los filtros se cortaban en pantallas medianas;
  - los contadores partían el texto en dos líneas;
  - la ficha repetía el estado y el equipo;
  - el resumen previo a crear la orden decía «—» cuando el modelo estaba a confirmar;
  - una orden entregada mostraba el botón «Liberar».
- Compilación y verificación de tipos: sin errores.

## 8. Problemas pendientes

- **«Rápida / Completa».** No se agregó un interruptor aparte. La orden rápida es el formulario principal; «Opciones avanzadas» es la completa.
- **Etiqueta «Falta».** Muestra el material junto con la nota («material — nota»), porque se lee del historial.
- **Tarjeta «Terminar la orden».** Es de Correcciones funcionales y no se tocó. En una orden aceptada que espera un repuesto, sigue sugiriendo «Cotizar».
- **Estadísticas.** Solo existe el endpoint JSON; falta la pantalla.
- **Cronómetro.** En la copia de prueba, la pestaña Trabajo muestra el cronómetro manual porque esa base no tiene el control de calidad actualizado. Es lógica anterior.
- **Huella de la base real.** Respecto de la referencia anterior (2026-12-07 21:00) cambiaron `actividades` (1 inicio de sesión) y `users` (1 registro). Los dos son del usuario 1 en la aplicación real, el 07/12 a las 22:16 y 23:26 (hora argentina), antes de la sesión de pruebas. Ninguna prueba de P01 apuntó a `mobilpro`. La base real sigue sin la tabla P01.

## 9. Cómo probarlo a mano

1. Aplicar la migración en una copia: `php artisan migrate --path=database/migrations/2026_12_16_100000_p01_experiencia_tecnica.php`, con `DB_DATABASE` apuntando a la copia.
2. Nueva orden:
   - dejar «Diagnóstico y cotización» y «A cotizar»;
   - tocar «No sé el modelo»;
   - marcar «Cambio de FPC» y crear la orden.
3. En **Taller**, con un usuario técnico, apretar «Tomar orden». La orden queda «En diagnóstico» a su nombre.
4. En la ficha:
   - «Confirmar modelo» lleva a Datos completos; vincular el modelo y «Confirmar datos»;
   - en la pestaña Trabajo, cargar el diagnóstico.
5. Con un administrador o vendedor: crear la cotización y marcarla enviada. En el tablero queda en «En espera», y «Cerrar orden» no permite OK.
6. Registrar la aprobación del cliente. La orden vuelve a «Disponibles» como «Reparación aceptada».
7. Técnico:
   - «Falta repuesto»: la orden va a «En espera» y sigue a su nombre;
   - Checklist: agregar y marcar un ítem;
   - Notas: agregar una;
   - «Retomar»;
   - «Cerrar orden» OK: «Reparación finalizada».
8. Control de calidad, luego «Orden lista» y después «Registrar entrega» en la pestaña Pagos y entrega. La orden aparece en «Entregados hoy».
9. Para probar la urgencia, cargar una fecha pactada vencida o próxima a vencer en otra orden y ver el orden y los avisos.

## 10. Riesgos y dependencias para P02

- **Migración.** Llevar P01 a real y demo requiere autorización, con respaldo previo. Sin la migración, solo falta el checklist técnico.
- **Cambios de navegación.** La vista predeterminada del tablero y el menú cambiaron. Si P02 usa enlaces a `panel.tablero` esperando la vista en columnas, tiene que pasar `vista=tablero`.
- **Modelo de datos.** «A cotizar» es una modalidad `null`. Los informes de precio informado y la comparación del precio con la seña deben tolerarlo (en P01 ya lo hacen).
- **Lectura del historial.** El cierre OK, el «No reparada» y el faltante se reconocen por los prefijos de la observación en el historial (`TrabajoTecnico::PREFIJO_*`). `EstadisticasTaller` depende de esos textos: no deben cambiarse sin migrar los datos.
- **Patrón.** Dejó de pedir la contraseña. Si P02 revisa permisos, conviene confirmar esa decisión.
- **Pendientes heredados.** Siguen sin cambios las 4 pruebas que fallan desde antes, y la pantalla de estadísticas queda para P02.
