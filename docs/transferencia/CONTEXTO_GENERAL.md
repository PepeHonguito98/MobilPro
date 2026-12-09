# MobilPro: contexto general para continuar el proyecto

Paquete preparado el 2026-12-07 para retomar el trabajo en otra sesión de Claude Code.

Cada dato lleva una de tres marcas:

- **[V]**: verificado en el repositorio o la máquina el 2026-12-07.
- **[A]**: antecedente. Sale de la memoria de sesiones anteriores o de transcripciones, y no se volvió a comprobar hoy.
- **[H]**: hipótesis. Hay que confirmarla antes de actuar.

## 1. Identidad

| Dato | Valor |
|---|---|
| Proyecto | MobilPro: sistema de gestión para un local de reparación y venta de celulares (Argentina) |
| Carpeta | `C:\Users\Usuario\Desktop\MobilPro` [V] |
| Repositorio | `https://github.com/PepeHonguito98/MobilPro.git` (remoto `origin`) [V] |
| Rama de continuidad | `fix/vite-lan-access` [V]. `main` no se toca. |
| Último commit | `9c1b25a`, «MobilPro: sistema de gestión y funcionalidades principales», 2026-12-07 01:54 -0300, autor PepeHonguito98 [V]. No se pudo confirmar si ese commit está subido a `origin`: comprobarlo con `git fetch` y `git status -sb`. |
| Commits anteriores | `f4fb865`, `8c91025` (layout TailAdmin + Inertia), `3cffa91` (subida de CashTrackr), `52cd4c7` [V] |
| Sistema operativo | Windows 11 Pro. La terminal preferida es PowerShell. También está Git Bash. [V] |
| Idioma | Todo en español: código de dominio, interfaz, documentación y comunicación con el usuario. |

### Estado del árbol de trabajo [V]

- El commit `9c1b25a` (596 archivos) **incluye** la etapa 22 y la corrección de marcas. Por ejemplo, contiene la migración `2026_12_15_100000_etapa22_responsabilidades`, `Etapa22Test.php`, `MarcasDuplicadasTest.php` y `nombreEquipo.ts`.
- Fuera de ese commit, `git status` muestra solo dos elementos sin seguimiento:
  - `docs/transferencia/`: este paquete. No está commiteado.
  - Un archivo accidental, de nombre `ersUsuarioDesktopMobilPro` seguido del carácter privado U+F022. Es el resultado de una redirección de shell mal escrita. **No borrarlo sin autorización.**

## 2. Stack

Versiones verificadas el 2026-12-07 [V]:

| Pieza | Versión |
|---|---|
| PHP | 8.5.13 |
| Laravel | 13.44.1 |
| PostgreSQL | 18.7 (`psql` en PATH) |
| Composer | 2.11.3 |
| Node / npm | 26.14.0 / 11.21.3 |
| React | ^19.3 |
| Inertia | `@inertiajs/react` ^3.11, `inertia-laravel` ^3.7 |
| Tailwind | 4 (`@tailwindcss/vite`) |
| Vite | ^8 por **Vite Plus** (`vp`), versión 0.3.0 |
| TypeScript | ^7.0.2 |
| Rutas en JS | Ziggy (`route()`) y Wayfinder |
| Pruebas | Pest + pest-plugin-laravel. Corren sobre **sqlite**, no sobre PostgreSQL. |
| Calidad PHP | Pint, Larastan |
| Otros paquetes | laravel/ai, laravel/cashier (heredado), laravel/boost (dev) |

Scripts de `package.json` [V]: `dev` (`vp dev`), `build` (`vp build`), `check` (`vp check`), `types:check` (`tsc --noEmit`).

Composer `dev` ejecuta `php artisan dev` [V]. No hay ESLint.

## 3. Arquitectura

- **Backend.** Laravel con controladores bajo `app/Http/Controllers/Panel/<Módulo>/`. La lógica de negocio vive en servicios bajo `app/Support/<Área>/` (Ordenes, Ventas, Permisos, Demo, Simulacion, Contabilidad, Catalogo…). Los modelos Eloquent están en `app/Models`.
- **Frontend.** React con Inertia. Las páginas están en `resources/js/pages/<Módulo>/` y los componentes en `resources/js/components/`. El layout administrativo `resources/js/layouts/AdminLayout.tsx` viene de la plantilla TailAdmin.
- **Rutas.** Todas en `routes/web.php`, bajo el prefijo `/panel`. Los permisos se aplican con `->can('<capacidad>')`.
- **Comandos Artisan propios.** Están en `app/Console/Commands/` (catálogo, inventario, demo, simulación, contabilidad, numeración…). El detalle está en `docs/comandos.md`.
- **Documentación del repo.** `docs/etapa-1…16-*.md` y `docs/comandos.md`. Las etapas 17 en adelante y R0–R10 no tienen archivo en `docs/`: su historia está en `docs/transferencia/memoria/`.
- **Grafo de código.** `graphify-out/GRAPH_REPORT.md`, generado localmente y excluido de Git en `.git/info/exclude`.

### Autenticación y permisos [A, con el código como referencia]

- La autenticación es la de Laravel. La verificación de email es obligatoria para entrar al panel.
- `app/Support/Permisos/Permisos.php` tiene las capacidades por rol (tabla de roles propia, etapa 14) y los métodos `Permisos::tiene` y `esSuperadmin`.
- `app/Support/Permisos/Jerarquia.php` asigna niveles por rol. Para los actores de la demo usa la constante `ACTORES`: `administrador→admin_programador` y `recepcion→asistente`.
- La vista previa de rol, que solo puede usar el superadmin, limita `Gate::before` y `User::tieneCapacidad`, pero **no** limita `Permisos::tiene`. Es una limitación conocida y aceptada.
- Hay un modo simple que no usa permisos (etapas 17–20).

### Bases de datos [V]

| Conexión | Base | Uso |
|---|---|---|
| `pgsql` | `mobilpro` | **Real.** Producción local con datos comerciales. Tiene 48 migraciones aplicadas. |
| `demo` | `mobilpro_demo` | Demo y simulación. Tiene 50 migraciones aplicadas. |

También hay copias de prueba [A]: `mobilpro_r0`, `mobilpro_demo_r0`, `mobilpro_copia` y `mobilpro_demo_copia`. **No borrarlas.**

#### Separación entre la real y la demo

- `App\Support\Demo\ModoDemo` tiene los métodos `entrar()`, `usar()` y `activo()`. Su constante `CONEXION` vale `demo`.
- El middleware `AplicarModoSimulacion` pasa a la demo cuando el usuario tiene encendida la preferencia `simulacion`. No actúa en `panel/ajustes*`, `panel/usuarios*` ni `panel/marca/*`. Esas pantallas siguen en la real, y por eso las configuraciones que también existen en la demo se resuelven con `enBaseOperativa`.
- `app/Support/Simulacion/Motor/{GuardiaAislamiento, BloqueoEscriturasReales, AislamientoViolado}` bloquean las escrituras del simulador sobre la real.

#### Migraciones pendientes en la real [V]

`php artisan migrate:status` del 2026-12-07 muestra **Pending** en la real para:

- `2026_12_12_100000_simulador_empleados_nomina`
- `2026_12_13_100000_simulador_clientes_escenarios_intervenciones`

Quedaron sin aplicar **a propósito**: son tablas que solo usa el simulador, por la conexión demo. **No ejecutarlas** sin una orden expresa.

#### Respaldos

Los respaldos están en `C:\Users\Usuario\Desktop\MobilPro-respaldos\`, fuera del repo, con su `.sha256`. Los más recientes [A]:

- `mobilpro-20261207-0412-antes-etapa22.dump`, SHA256 `22b20769…4f47b9`.
- `mobilpro_demo-20261207-0329-antes-etapa22-migracion.dump`, SHA256 `07484a10…8db39198`.

**No eliminar ninguno.**

### Datos ficticios de la demo [A]

- Los actores virtuales son usuarios con id 1000001 o mayor. Sus roles están en `PreparadorDemo::ACTORES` (administrador, técnico, vendedor, recepción).
- `PreparadorDemo::TABLAS_REFERENCIA` copia tablas de referencia desde la real.
- `ReinicioDemo` hace TRUNCATE de todo lo que **no** está en `CONSERVAR`. `CONSERVAR` incluye `tipos_equipo`, `fallas`, el plantel y la configuración. **Toda tabla de configuración nueva debe agregarse a `CONSERVAR`.**
- El comando `demo:retirar` (`RetirarDemoCommand`) limpia las tablas hijas de las órdenes de la demo. **Toda tabla nueva con FK `restrict` a `ordenes_reparacion` debe limpiarse ahí.**

## 4. Módulos y estado

| Módulo | Estado |
|---|---|
| Inventario, catálogo de dispositivos (importado de Google Play y Wikipedia) y compatibilidades | Terminado (etapas 3–9) [A] |
| Equipos para la venta | Terminado (etapa 10) [A] |
| Clientes y cuenta corriente | Terminado (etapa 11) [A] |
| Órdenes de reparación | Terminado. Abarca recepción rápida, diagnóstico, presupuesto/cotización, señas, recargos, categoría en la ficha y numeración OR-F, OR-M y VT (etapas 12–21) [A] |
| Ventas, devoluciones y saldo a favor | Terminado (etapa 22) [A] |
| Proveedores, compras, caja, finanzas y contabilidad de gestión (servicio al entregar) | Terminado (etapas 17–21) [A] |
| Usuarios, roles, permisos, jerarquía, sesiones y modo oscuro | Terminado [A] |
| Etapa 22: responsabilidad por orden, solicitudes de aprobación, historial comercial y devoluciones | Implementada y **migrada en la demo y en la real** el 2026-12-07 [A] |
| Simulador R0–R10 | Implementado solo en la demo (ver §6) [A] |
| Simulador R11–R12 | **No empezado.** Ver `PLAN_CIERRE_R11_R12.md`. |
| P1 (reclamos y garantías como módulo real) y P2 (tipo de cambio real) | **No implementados.** Necesitan una autorización aparte porque migran la real [A] |

### Riesgos conocidos

- `Etapa17aIntegridadTest` y `Etapa17eRendimientoTest` fallan entre las 00:00 y las 01:00 hora argentina porque dependen de la hora. No es una regresión [A].
- `npm run build` se queda sin memoria (OOM de rolldown) salvo con `RAYON_NUM_THREADS=1` [A].
- Si queda un `public/hot` viejo, la suite se cuelga por el SSR de Inertia. Borrar `public/hot` al terminar una revisión visual [A].
- `vp check` ya fallaba en archivos anteriores (`Personal.tsx`, `RelojSimulacion.tsx`). No reformatearlos en masa [A].
- La revisión visual del bloque 4 (R9–R10) **nunca se hizo en navegador** [A].

## 5. Historia y decisiones

1. **Origen.** El proyecto empezó como **CashTrackr**, una app de presupuestos y gastos con Cashier. Algunas pruebas heredadas de CashTrackr siguen en el repo: **no modificarlas sin autorización expresa**.
2. **Etapas 1–16** (están en `docs/`): layout TailAdmin, login, inventario, catálogo, año de lanzamiento, compatibilidades, inventario relacional, equipos, clientes, órdenes y ventas, interfaz demo, operación en vivo, recepción rápida y diagnóstico.
3. **Etapa 13.** Demo en una base separada (`mobilpro_demo`). Las credenciales de los equipos se guardan cifradas y verlas exige un permiso más reconfirmación.
4. **Etapas 14–16B.** Roles en una tabla nueva, página de Análisis, numeración OR-F, OR-M y VT, y categoría en la ficha del cliente.
5. **Etapas 17–21.** Contabilidad de gestión, modo simple, horarios, estabilización y conciliación.
6. **Simulador.**
   - Auditoría del 2026-12-06: el simulador era solo un generador aleatorio (tipo A).
   - Se aprobó el plan R0–R11 y se implementó por bloques: R0–R2 (motor en el servidor, reloj, corridas y puntos de control), R3–R5 (empleados virtuales, comportamiento y nómina), R6–R8 (clientes virtuales, escenarios combinables e intervenciones) y R9–R10 (informes, comparación y espectador).
7. **Correcciones funcionales de órdenes** (2026-12-06), migradas en la real y en la demo.
8. **Etapa 22** (2026-12-07), migrada en la demo y después en la real, por pedido explícito, con respaldo y huellas md5 idénticas en las tablas comerciales.
9. **Plan de estabilización hacia GitHub** (2026-12-07), en 6 etapas, **una por vez y con autorización**:
   - Etapa 1, marcas duplicadas: **hecha**. Se corrigió solo la visualización con `Dispositivo::nombreVisible` y `resources/js/lib/nombreEquipo.ts`.
   - Etapas 2 a 6: **no autorizadas**. Son: desactivar funciones incompletas con el aviso «Programando, próximamente disponible», dólar manual, cotización china desde PDF, importación de costos e informe para GitHub.
10. **Vite LAN** (rama `fix/vite-lan-access`). En `vite.config.*`, `server.host = 0.0.0.0`. El host del HMR sale de `VITE_HMR_HOST` o, si falta, de la primera IPv4 privada de la PC. CORS acepta localhost y esa IP. Así se puede usar la app desde otros dispositivos de la red local.
11. **Publicación en GitHub** pausada desde el 2026-12-03 por falta de identidad de git y de `gh` [A]. Hoy git tiene el usuario `PepeHonguito98` [V] y `gh` **no está instalado** [V].

### Decisiones técnicas que condicionan el desarrollo [A]

- El simulador escribe **solo** en la demo. Los informes y el espectador **solo leen**: usan `SimulacionReloj::leer()` y `SimulacionPersonal::leer()`, nunca `::actual()`, porque `actual()` hace `firstOrCreate` y escribe.
- Los bloques nuevos **extienden** los servicios existentes en lugar de reescribirlos. Por ejemplo, la comparación se agrega en `ComparacionCorridas`.
- Antes de cualquier migración: respaldo con SHA256, después `current_database()`, después la copia `_r0` y por último la demo. La real solo con orden expresa.
- Para mostrar «marca modelo» se usan siempre `Dispositivo::nombreVisible` / `nombreCompleto()` y `nombreEquipo()` en TypeScript.
- El permiso del simulador es `simulacion.usar`. Se reutilizó porque el usuario prohibió cambiar los roles.

## 6. Sistema de simulación (resumen técnico) [V salvo que se indique]

- **Servicios.** Están en `app/Support/Simulacion/`:
  - `Motor/`: Motor, PasoSimulacion, LanzadorMotor, SupervisorMotor, CandadoMotor, GuardiaAislamiento, RegistroEventos…
  - `Tiempo/`: RelojVirtual, RelojNegocio, CalendarioLaboral, ProgramadorEventos.
  - `Corridas/`: Corridas, PuntosControl, ResultadosCorrida, VolcadoDemo.
  - `Personal/`: Empleados, ComportamientoEmpleados, Nomina.
  - `Clientes/`, `Escenarios/` (con `EconomiaSimulada`), `Intervenciones/`, `Informes/` y `Espectador/` (con `Reconstruccion`).
- **Comandos.** `simulacion:motor`, `simulacion:control`, `simulacion:reiniciar` y `demo:*`.
- **Controladores.** Están en `app/Http/Controllers/Panel/Simulacion/`: Simulacion, Corridas, Personal, Negocio e Informes. Hay 41 rutas bajo `panel/simulacion*` (`php artisan route:list --path=simulacion`).
- **Interfaz.**
  - Página `resources/js/pages/Simulacion/Centro.tsx` (`/panel/simulacion/centro`). Es una sola página larga con 14 secciones numeradas y sin pestañas: motor, reloj, corrida, historial, puntos, eventos, empleados, nómina, negocio, clientes, escenarios, intervenciones, informes y espectador.
  - Componentes en `resources/js/components/simulacion/`: PanelSimulacion (el panel flotante), Personal, Negocio, Informes, Espectador y RelojSimulacion.
- **Pruebas del simulador.** `tests/Feature/{EtapaR0MotorTest, Bloque1SimuladorTest, Bloque2PersonalTest, Bloque3NegocioTest, Bloque4InformesTest}.php`.

## 7. Comandos frecuentes (PowerShell)

```powershell
php artisan test                                   # suite completa (sqlite)
php artisan test --filter=Bloque4                  # una prueba
npx tsc --noEmit                                   # TypeScript
$env:RAYON_NUM_THREADS=1; npm run build            # build (sin la variable, falla por OOM)
php artisan migrate:status                         # real (solo lectura)
php artisan migrate:status --database=demo         # demo (solo lectura)
php artisan route:list --path=simulacion
php artisan simulacion:control --help
vendor/bin/pint --dirty                            # formatear solo el PHP tocado
```

Última suite completa: **626/626 aprobadas** el 2026-12-07, después de la etapa 1 de estabilización [A]. En esta sesión no se volvió a correr. Hay 634 declaraciones `test(`/`it(` en `tests/` [V].
