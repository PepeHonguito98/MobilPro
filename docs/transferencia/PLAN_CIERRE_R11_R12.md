# Plan de cierre: R11 y R12 del simulador

Investigación del 2026-12-07. Marcas: **[V]** verificado, **[A]** antecedente, **[H]** hipótesis.

## 0. De dónde sale el alcance (no inventado)

R11 y R12 **no aparecen en ningún archivo del repositorio** [V]. Su definición está en las transcripciones de la sesión del 2026-12-06, copiadas textualmente en `fuentes/`:

| Fuente | Qué dice |
|---|---|
| `fuentes/02-informe-auditoria-y-plan-R0-R11.md`, sección H (plan aprobado por el usuario) | **R11 «Página del simulador»**: «`/panel/simulacion` con pestañas: panel general, empleados, clientes, escenarios, tiempo, espectador, estadísticas, historial, puntos de control». Archivos: «Página nueva; el panel flotante queda como acceso rápido». Cambios de base: «—». Prueba de aceptación: «**Todas las funciones anteriores se controlan desde la interfaz**». |
| `fuentes/03-prompt-bloque1-con-lista-R0-R12.md` (palabras del usuario) | «R11: **panel integral definitivo**. R12: **auditoría final**.» |
| Prompt del bloque 3 (usuario) | «R11–R12: panel integral y auditoría final». |
| `fuentes/01-brief-auditoria-simulador.md` | Requisitos del «simulador integral». La §12 «Interfaz del simulador» es la base de R11. Las §§2–14 (matriz, pruebas fundamentales y formato de informe A–I) son la base de R12. |

**El plan original no define R12 en una tabla.** Solo existe el nombre «auditoría final». La interpretación de este documento: R12 consiste en repetir, sobre el sistema terminado, la auditoría del brief 01 con su misma matriz y formato [H, razonable pero no confirmada]. **Si R12 incluye corregir lo que la auditoría encuentre** es una decisión del usuario: preguntarlo al entregar el informe de R12.

---

## R11: panel integral definitivo

### Estado real: NO EMPEZADO

Lo que existe hoy [V] **no es R11**. Son las piezas que R11 debe integrar:

- **Página.** `resources/js/pages/Simulacion/Centro.tsx` (1263 líneas), en la ruta `/panel/simulacion/centro`, controlador `CorridasController@centro`. Es una sola página larga con 14 paneles numerados y **sin pestañas**:

  | N.° | Panel |
  |---|---|
  | 1 | Motor |
  | 2 | Reloj virtual |
  | 3 | Corrida actual |
  | 4 | Historial de corridas |
  | 5 | Puntos de control |
  | 6 | Eventos y actividad |
  | 7 | Empleados virtuales |
  | 8 | Nómina y costos laborales |
  | 9 | Estado actual del negocio |
  | **9** (repetido) | Negocio simulado: clientes, escenarios e intervenciones |
  | 10 | Clientes virtuales |
  | 11 | Escenarios |
  | 12 | Intervenciones y eventos programados |
  | 13 | Informes e indicadores |
  | 14 | Espectador del personal |

- **Componentes.** Están en `resources/js/components/simulacion/` y suman 6982 líneas entre todos: `PanelSimulacion.tsx` (panel flotante), `Personal.tsx`, `Negocio.tsx`, `Informes.tsx`, `Espectador.tsx`, `RelojSimulacion.tsx`, `FilaEvento.tsx` y `tipos.ts`.
- **Endpoints.** Hay 41 rutas bajo `panel/simulacion*`, todas con `->can('simulacion.usar')`. **`GET /panel/simulacion` ya está ocupada** por `SimulacionController@estado`, que devuelve el JSON que consulta el panel flotante. La URL del plan (`/panel/simulacion`) choca con ella.
- **Acceso.** Al Centro solo se llega desde el panel flotante (`PanelSimulacion.tsx:438`), y ese panel solo se muestra cuando la simulación está activa (`AdminLayout.tsx:101`). **No hay una entrada en el menú lateral.**
- **Revisión visual.** Nunca se hizo en navegador para R9–R10 [A]. La de R0 quedó pendiente para el usuario [A].

### Trabajo pendiente

1. **Decidir la URL** (decisión técnica; documentarla en el informe). Hay dos opciones:
   - **Recomendada.** Mantener `/panel/simulacion/centro` como página integral y agregar pestañas con `?pestana=` en la URL. No hay que mover el endpoint JSON ni tocar el polling del panel flotante.
   - **Alternativa.** Mover el JSON a `/panel/simulacion/estado`, actualizando `PanelSimulacion.tsx` y las pruebas, y usar `/panel/simulacion` para la página. Es más riesgosa.
2. **Reorganizar el Centro en las 9 pestañas del plan**, reutilizando los componentes existentes sin reescribirlos:

   | Pestaña del plan | Contenido actual que la compone |
   |---|---|
   | Panel general | 1 Motor, 3 Corrida actual, 9 Estado del negocio, más un resumen |
   | Empleados | 7 Empleados virtuales y 8 Nómina |
   | Clientes | 10 Clientes virtuales (con los perfiles) |
   | Escenarios | 11 Escenarios y 12 Intervenciones |
   | Tiempo | 2 Reloj virtual: controles, velocidad y calendario laboral |
   | Espectador | 14 Espectador |
   | Estadísticas | 13 Informes, más la comparación avanzada |
   | Historial | 4 Historial de corridas y 6 Eventos |
   | Puntos de control | 5 Puntos de control: crear, verificar, comparar y recuperar |

   Hay que eliminar la numeración repetida («9.» aparece dos veces) y conservar un aviso global cuando la demo no está activa o le faltan tablas (props `disponible` y `activa`).
3. **Matriz de controles.** Recorrer las 41 rutas y comprobar que cada acción de R0–R10 tiene un control funcional en alguna pestaña. Esto es la prueba de aceptación del plan. Cada endpoint sin control se completa o se informa. Usar como lista los ítems de la §12 del brief: panel general, empleados, clientes, escenarios, control de tiempo, control de actividad, espectador, estadísticas, historial, guardado de escenarios y recuperación de puntos de control.
4. **Acceso.** El plan dice que el panel flotante queda como acceso rápido. Además conviene un enlace estable al Centro, por ejemplo en el bloque Administración del menú, visible solo con `simulacion.usar` [H: el plan no lo exige de forma explícita; proponerlo y confirmarlo].
5. **Comportamiento entre pestañas.** El estado de la pestaña sobrevive a la recarga. Las pestañas que no están visibles no hacen polling, o lo hacen moderado: hay que vigilar el rendimiento del Centro, que hoy consulta muchos endpoints. Cada pestaña necesita sus estados de carga, vacío y error.
6. **Verificación visual** con agent-browser sobre `mobilpro_demo`, con capturas de cada pestaña.

### Archivos involucrados

- `resources/js/pages/Simulacion/Centro.tsx`: el cambio principal.
- `resources/js/components/simulacion/*.tsx`: solo ajustes de exportación o de props. **No reescribirlos.** `Personal.tsx` y `RelojSimulacion.tsx` ya fallaban en `vp check`, así que no hay que reformatearlos.
- `app/Http/Controllers/Panel/Simulacion/CorridasController.php` (`centro()`): solo si hacen falta props, como la pestaña inicial.
- `routes/web.php`: solo si se elige la alternativa de URL.
- `resources/js/layouts/AdminLayout.tsx` o el componente del menú: solo si se agrega la entrada al menú.
- Prueba nueva: `tests/Feature/R11PanelSimuladorTest.php`.

### Dependencias

- R0–R10 implementados [A]. Sus pruebas (`EtapaR0MotorTest`, `Bloque1…4*Test`) deben seguir pasando.
- Migraciones `2026_12_10…`, `2026_12_12…` y `2026_12_13…` aplicadas en la **demo**. Ya lo están: la demo tiene 50 migraciones [V].
- **No hay cambios de base** (según el plan). Si apareciera la necesidad de alguno, detenerse y pedir autorización.
- P1 y P2 **no** son requisito de R11.

### Pruebas necesarias

- **Feature.** `GET panel.simulacion.centro`:
  - sin `simulacion.usar` devuelve 403;
  - con el permiso devuelve 200;
  - el componente que se renderiza es `Simulacion/Centro`;
  - las props `disponible` y `activa` son correctas.
- **Que el JSON del panel flotante sigue funcionando** (`panel.simulacion.estado`).
- **Contenido estático** (estilo `MejorasRecepcionTest`):
  - existen las 9 pestañas con sus nombres;
  - no queda ningún título numerado repetido;
  - cada componente existente está montado en su pestaña.
- **Suite completa, TypeScript y build:** `php artisan test` en verde (con la salvedad de las pruebas horarias 00–01 ART), `npx tsc --noEmit` sin errores y `$env:RAYON_NUM_THREADS=1; npm run build` sin errores.
- **Aislamiento.** Huella md5 de las tablas comerciales de `mobilpro` antes y después de la revisión visual: deben ser idénticas.
- **Visual.** Capturas de las 9 pestañas en la demo, con un caso de uso por pestaña. Por ejemplo, en Tiempo: avanzar 1 hora y ver que el reloj cambia.

### Criterios verificables de cierre

R11 se considera cerrado **solo** cuando se cumplen todos los puntos:

1. El Centro muestra las 9 pestañas del plan, con nombres equivalentes, y una URL que las conserva al recargar.
2. Hay una matriz entregada «ruta → control de la interfaz → probado (sí/no)» que cubre las 41 rutas, sin acciones de R0–R10 inaccesibles desde la interfaz. Las que queden sin control están justificadas.
3. El panel flotante sigue funcionando y enlaza al Centro.
4. Las pruebas nuevas y la suite completa pasan, con la salida real citada.
5. TypeScript y el build pasan.
6. Hay capturas de la revisión visual (o, si no fue posible, se dice de forma explícita «no verificado visualmente»).
7. La real no cambió (huellas idénticas), no hubo migraciones y no se hizo commit sin autorización.
8. La memoria y los documentos quedan actualizados, por ejemplo con un `memoria/r11-decisiones.md` nuevo.

---

## R12: auditoría final

### Estado real: NO EMPEZADO

No existe ningún informe de auditoría posterior a R10 [V: no hay archivos; A: la memoria del bloque 4 dice «R11–R12 are not started»].

### Trabajo pendiente

1. Repetir la auditoría del brief `fuentes/01-brief-auditoria-simulador.md` **sobre el sistema actual**:
   - Matriz requisito por requisito, con los estados COMPLETO, PARCIAL, VISUAL SOLAMENTE, NO IMPLEMENTADO o NO VERIFICADO.
   - Por cada requisito: estado, qué hace, qué debería hacer, evidencia en el código, prueba funcional realizada y qué falta.
   - Cubrir las §§3–13 del brief: simulación global por módulo, empleados, clientes, espectador, motor de tiempo, escenarios, intervención, informes, aislamiento, interfaz y arquitectura (tipos A, B, C o D).
2. Ejecutar las **pruebas fundamentales** del brief sobre la demo o una copia:
   - Un dato creado en un módulo aparece en otro.
   - Dos técnicos con comportamientos distintos dan resultados distintos.
   - Un cliente ficticio recorre un proceso completo.
   - Navidad + local lleno + dólar +20 % + técnico ausente tiene efectos medibles.
3. Comparar el resultado con la auditoría inicial (`fuentes/02-…`, que describía un simulador de tipo A) y con lo que reportó cada bloque.
4. Entregar el informe con el formato A–I del brief.
5. Preguntar al usuario si las brechas encontradas se corrigen dentro de R12 o en etapas nuevas.

### Puntos de riesgo que la auditoría debe mirar con lupa [H: no verificados]

- **Espectador.** El brief exige ver la pantalla del usuario («No confundir un registro de actividad con un modo espectador»). La implementación es una **reconstrucción** (`Espectador/Reconstruccion.php`). Hay que evaluar si cumple o si queda PARCIAL.
- **Reclamos y garantías.** P1, el módulo real, no existe. Los reclamos de clientes virtuales probablemente estén solo simulados.
- **Dólar.** P2 no existe. El dólar está simulado en `EconomiaSimulada` (tipo de cambio base en la configuración del personal) [A].
- **Simulación global.** El brief la pide en todos los módulos (caja, contabilidad, compras…). Hay que verificar módulo por módulo con el modo simulación activo.
- **Escenarios.** Deben afectar inventario y costos, no solo los indicadores.
- **Pruebas sobre sqlite.** Las pruebas automatizadas corren en sqlite. El comportamiento en PostgreSQL de la demo debe probarse aparte.

### Archivos involucrados

- **Lectura.** Todo `app/Support/Simulacion/**`, `app/Http/Controllers/Panel/Simulacion/**`, `resources/js/{pages/Simulacion,components/simulacion}/**`, el middleware `AplicarModoSimulacion`, `app/Support/Demo/**` y las pruebas `EtapaR0MotorTest` y `Bloque1…4*Test`.
- **Escritura.** Solo el informe, por ejemplo `docs/auditoria-final-simulador.md`, y la memoria. **No se escribe código** salvo autorización.

### Dependencias

- R11 cerrado según sus criterios.
- Demo operativa. Para las pruebas destructivas (reinicio, recuperación de puntos), usar una **copia** (`mobilpro_demo_r0`) o hacer un respaldo con SHA256 antes.
- Agent-browser para las pruebas de interfaz.

### Pruebas necesarias

- **Huella de `mobilpro`** al inicio y al final de la auditoría: debe ser idéntica.
- **Las cuatro pruebas fundamentales** del brief, con los datos usados y el resultado.
- **Suite completa** al final, con la salida real.
- **Cada afirmación de la matriz con su evidencia:** archivo y línea, o la acción y el resultado observado.

### Criterios verificables de cierre

1. Hay un informe A–I entregado y guardado en `docs/`, con la matriz completa sin requisitos agrupados.
2. Cada fila de la matriz tiene evidencia. Las filas sin prueba funcional figuran como NO VERIFICADO, nunca como COMPLETO.
3. Las cuatro pruebas fundamentales se ejecutaron y su resultado quedó documentado.
4. La real no cambió (huellas idénticas antes y después).
5. Hay una respuesta explícita a la pregunta del brief: «¿MobilPro tiene el simulador integral o una simulación básica?».
6. Las brechas están listadas y el usuario decidió qué hacer con ellas.
