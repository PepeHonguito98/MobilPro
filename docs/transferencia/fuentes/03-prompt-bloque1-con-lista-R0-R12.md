<!-- Extraído textualmente de la transcripción f4252be5 (sesión anterior). Prompt del usuario del bloque 1 (2026-12-06 02:09 UTC). Contiene la única lista donde aparece R12 («R11: panel integral definitivo. R12: auditoría final.») y el formato de pedido por bloques. -->

# MOBILPRO — BLOQUE 1 COMPLETO
## Estabilización R0 + R1 reloj virtual + R2 corridas y puntos de control

Vamos a continuar el desarrollo de MobilPro. No es un proyecto nuevo.

El objetivo es transformar el simulador actual en una plataforma sólida para ejecutar simulaciones empresariales completas.

Quiero que implementes este bloque de manera integral. No te limites a hacer cambios superficiales ni a crear estructuras vacías para declarar que una funcionalidad está terminada.

**Podés tomar decisiones técnicas dentro de este alcance, pero no podés comprometer la integridad de los datos reales ni modificar funcionalidades ajenas al proyecto.**

---

# 1. ENTORNO

- Proyecto: `C:\Users\Usuario\Desktop\MobilPro`
- Laravel 13.
- PHP 8.5.
- PostgreSQL.
- React 19.
- Inertia.
- Tailwind CSS 4.
- Windows.
- Repositorio: `PepeHonguito98/MobilPro`.
- Rama informada: `fix/vite-lan-access`.
- HEAD informado: `f4fb865`.

Antes de comenzar, inspeccioná el estado real del repositorio y verificá los cambios existentes.

No supongas que la rama, el HEAD o los archivos siguen exactamente iguales.

# 2. OBJETIVO DEL BLOQUE

Implementar y completar:

- R0: motor independiente del navegador y estabilización.
- R1: reloj virtual y tiempo de negocio.
- R2: corridas de simulación, historial y puntos de control.

Las tres etapas deben integrarse con el simulador existente.

No quiero tres módulos aislados.

El resultado debe funcionar como una sola plataforma de simulación.

# 3. REGLAS ABSOLUTAS DE SEGURIDAD

Existen dos bases principales:

- `mobilpro`: producción real.
- `mobilpro_demo`: simulación.

Toda operación de simulación debe ejecutarse exclusivamente sobre la base demo.

Reglas:

1. No modificar datos de `mobilpro`.
2. No ejecutar migraciones sobre `mobilpro` sin autorización expresa.
3. No modificar `.env`, `APP_KEY` ni credenciales.
4. No eliminar bases existentes.
5. No eliminar `mobilpro_copia` ni `mobilpro_demo_copia`.
6. No eliminar `mobilpro_r0` ni `mobilpro_demo_r0` sin autorización.
7. No modificar roles ni permisos existentes sin necesidad justificada.
8. Lourdes debe continuar como Administradora programadora.
9. No realizar commit ni push.
10. No alterar pruebas heredadas de CashTrackr.

Antes de cualquier cambio:

- Verificar Git.
- Identificar cambios pendientes.
- Generar respaldo verificable.
- Guardar respaldos fuera del proyecto, en `MobilPro-respaldos`.
- Trabajar con copias cuando sea necesario.

La protección debe comprobar la conexión efectiva y no depender solamente del nombre configurado.

Si existe cualquier duda sobre la conexión, detener la operación.

# 4. R0 — ESTABILIZACIÓN DEL MOTOR

## 4.1. Problema detectado

El informe anterior indica que el motor funciona independientemente del navegador y que las pruebas técnicas fueron satisfactorias.

Sin embargo, al probarlo desde la interfaz apareció este problema:

- El panel muestra «Iniciando…».
- El proceso figura como «sin proceso».
- Los ciclos permanecen en cero.
- El motor no logra lanzarse.
- El mensaje de error aparece con caracteres corruptos.

La captura del usuario muestra un error relacionado con el lanzamiento mediante Windows PowerShell.

**Debés reproducir, diagnosticar y solucionar este problema antes de continuar.**

No ocultes el mensaje ni reemplaces el error por un aviso genérico.

## 4.2. Revisar el lanzador

Inspeccionar especialmente:

- `LanzadorMotor.php`.
- `Motor.php`.
- `ControlMotor.php`.
- `SupervisorMotor.php`.
- `CandadoMotor.php`.
- `GuardiaAislamiento.php`.
- `BloqueoEscriturasReales.php`.
- `SimulacionMotorCommand.php`.
- Rutas y controlador.
- Panel de simulación.

Revisar:

- Cómo se inicia PHP desde Windows.
- Cómo se construyen los argumentos del proceso.
- Cómo se resuelven las rutas.
- Cómo se heredan las variables de entorno.
- Cómo se obtiene y registra el PID.
- Cómo se detecta el proceso activo.
- Cómo se gestionan stdout y stderr.
- Cómo se manejan los caracteres UTF-8.
- Qué sucede si Windows bloquea el lanzamiento.
- Qué sucede si PHP termina inmediatamente.

No asumir que el problema es únicamente de codificación.

## 4.3. Resultado requerido

El botón «Iniciar» debe:

1. Validar las condiciones de seguridad.
2. Lanzar el proceso.
3. Confirmar que realmente se inició.
4. Obtener su PID.
5. Esperar una señal válida de actividad.
6. Actualizar el estado.
7. Mostrar errores comprensibles si falla.

No mostrar «Funcionando» antes de verificar el proceso.

Si el lanzamiento falla, no dejar el estado bloqueado en «Iniciando…».

Implementar un tiempo máximo de espera y una recuperación controlada.

El panel debe distinguir:

- Iniciando.
- Funcionando.
- Pausado.
- Detenido.
- Detenido inesperadamente.
- Sin respuesta.
- Error de lanzamiento.

Los mensajes de error deben mostrarse correctamente en español y UTF-8.

## 4.4. Pruebas de R0

Probar:

- Inicio desde el panel.
- Inicio desde PowerShell.
- Ejecución sin navegador.
- Cierre del navegador.
- Reapertura del navegador.
- Pausa.
- Reanudación.
- Detención.
- Doble lanzamiento.
- Caída inesperada.
- Recuperación.
- Error de conexión.
- Error de permisos.
- Intento de escritura en base real.

No avanzar si el motor no puede iniciarse y supervisarse correctamente.

---

# 5. R1 — RELOJ VIRTUAL COMPLETO

Esta etapa es fundamental.

Actualmente el simulador tiene un reloj visual, pero las operaciones siguen utilizando fechas reales mediante `now()` y `Carbon::now()`.

Eso debe cambiar.

## 5.1. Reloj independiente

Crear un servicio central de tiempo virtual.

El reloj debe tener:

- Fecha.
- Hora.
- Zona horaria.
- Día de la semana.
- Mes.
- Año.
- Estado.
- Velocidad.
- Fecha de inicio.
- Fecha de última actualización.
- Tiempo virtual acumulado.

El reloj debe ser independiente de la hora de Windows.

Cambiar la hora del sistema no debe alterar la simulación.

## 5.2. Controles del reloj

Implementar:

- Iniciar.
- Pausar.
- Reanudar.
- Detener.
- Reiniciar.
- Avanzar minutos.
- Avanzar horas.
- Avanzar jornadas.
- Avanzar días.
- Avanzar semanas.
- Avanzar meses.
- Avanzar años.

Velocidades:

- ×1.
- ×2.
- ×4.
- ×8.
- ×16.
- ×32.

La velocidad debe modificar el avance del tiempo virtual, no simplemente reducir el intervalo de ejecución del motor.

Diferenciar claramente:

- Intervalo técnico entre ciclos.
- Velocidad del reloj virtual.
- Tiempo real transcurrido.
- Tiempo virtual transcurrido.

No confundir estas variables.

## 5.3. Calendario laboral

Permitir configurar:

- Días laborales.
- Horario de apertura.
- Horario de cierre.
- Horarios independientes por día.
- Feriados.
- Días especiales.
- Jornadas extraordinarias.

El simulador debe reconocer cuándo el local está abierto o cerrado.

Las operaciones automáticas deben respetar los horarios configurados, salvo que el escenario permita excepciones.

Conservar la configuración de horarios existente.

No cambiar silenciosamente horarios ya configurados.

## 5.4. Tiempo de negocio

Todas las operaciones simuladas deben utilizar el tiempo virtual.

Esto incluye:

- Recepción de equipos.
- Órdenes de reparación.
- Cambios de estado.
- Ventas.
- Compras.
- Movimientos de stock.
- Pagos.
- Cobros.
- Gastos.
- Actividades.
- Vencimientos.
- Garantías.
- Historial.
- Informes.

Crear una abstracción central para obtener la fecha y hora de negocio.

No reemplazar indiscriminadamente todas las llamadas a `now()` del sistema.

Separar correctamente:

- Operaciones reales de MobilPro.
- Operaciones simuladas.

Las operaciones reales deben conservar el reloj real.

Las operaciones simuladas deben utilizar el reloj virtual.

No permitir que una operación simulada termine usando accidentalmente la fecha real.

## 5.5. Avance del tiempo

Cuando el usuario seleccione avanzar un día, semana o mes:

- El reloj debe avanzar exactamente el período indicado.
- Deben procesarse los vencimientos correspondientes.
- Deben respetarse los días laborales.
- Deben actualizarse las fechas de negocio.
- Deben registrarse los eventos correspondientes.

No generar miles de operaciones innecesarias al avanzar períodos largos.

Implementar procesamiento eficiente.

Si se producen eventos programados durante el período, deben procesarse de forma ordenada y sin duplicaciones.

## 5.6. Interfaz

El usuario debe poder visualizar claramente:

- Fecha y hora virtual.
- Día de la semana.
- Estado del reloj.
- Velocidad.
- Tiempo real transcurrido.
- Tiempo virtual transcurrido.
- Estado del local: abierto o cerrado.

La interfaz debe permitir modificar los controles sin recargar toda la página.

Mantener el diseño actual de MobilPro.

---

# 6. R2 — CORRIDAS DE SIMULACIÓN

Quiero poder crear diferentes simulaciones empresariales y conservar sus resultados.

Una corrida representa una ejecución independiente con su propia configuración, historial y resultados.

## 6.1. Crear corridas

Permitir:

- Crear una corrida nueva.
- Asignarle un nombre.
- Agregar una descripción.
- Definir fecha y hora inicial.
- Definir duración prevista.
- Seleccionar escenario inicial.
- Definir velocidad.
- Iniciar.
- Pausar.
- Reanudar.
- Finalizar.
- Cancelar.

Cada corrida debe tener un identificador único.

No mezclar eventos de diferentes corridas.

## 6.2. Historial

Conservar un historial de todas las corridas.

Mostrar:

- Nombre.
- Identificador.
- Fecha de creación.
- Fecha de inicio.
- Fecha de finalización.
- Estado.
- Duración real.
- Duración virtual.
- Escenario.
- Cantidad de eventos.
- Cantidad de operaciones.
- Errores.
- Resultados principales.

Permitir consultar una corrida anterior sin modificarla.

Las corridas finalizadas deben conservar sus resultados.

## 6.3. Puntos de control

Implementar puntos de control para guardar el estado de una simulación.

Permitir:

- Crear punto de control manual.
- Crear punto de control automático.
- Asignar nombre.
- Agregar descripción.
- Consultar puntos disponibles.
- Comparar puntos.
- Recuperar un punto de control.
- Continuar la simulación desde un punto recuperado.

Los puntos de control deben conservar, como mínimo:

- Estado del reloj.
- Configuración.
- Estado del motor.
- Escenario.
- Datos necesarios para continuar.
- Referencia a la corrida.
- Historial necesario para mantener consistencia.

## 6.4. Recuperación segura

La recuperación de un punto de control debe ser una operación explícita y confirmada.

No borrar una corrida anterior.

No sobrescribir un punto de control sin autorización.

No ejecutar una restauración parcial que deje datos inconsistentes.

Antes de restaurar:

1. Verificar que el motor esté detenido o pausado de forma segura.
2. Verificar la integridad del punto de control.
3. Verificar que corresponda a la corrida correcta.
4. Generar un respaldo de seguridad.
5. Ejecutar la recuperación dentro de un procedimiento controlado.
6. Verificar los resultados.

Si una restauración completa de los datos de negocio resulta demasiado riesgosa o incompatible con la arquitectura actual, implementar primero un mecanismo seguro y documentado. No fingir que se restauró un estado completo cuando solamente se recuperó el reloj.

## 6.5. Comparación de corridas

Preparar la estructura para comparar posteriormente:

- Ventas.
- Reparaciones.
- Ingresos.
- Gastos.
- Rentabilidad.
- Productividad.
- Tiempo.
- Incidencias.

No inventar indicadores que todavía no existan.

Los resultados deben distinguir datos disponibles de datos pendientes de implementar.

---

# 7. INTEGRACIÓN ENTRE R0, R1 Y R2

Las tres etapas deben trabajar juntas.

Ejemplo de funcionamiento esperado:

1. Crear una corrida llamada «Local diciembre».
2. Configurar fecha inicial.
3. Configurar calendario laboral.
4. Seleccionar velocidad ×4.
5. Iniciar el motor.
6. El motor ejecuta operaciones sobre la base demo.
7. Cada operación utiliza el tiempo virtual.
8. El historial registra a qué corrida pertenece.
9. Crear un punto de control.
10. Pausar.
11. Reanudar.
12. Avanzar el calendario.
13. Finalizar la corrida.
14. Consultar sus resultados.
15. Crear otra corrida sin mezclar los datos anteriores.

La arquitectura debe permitir incorporar posteriormente empleados, clientes, escenarios y comportamiento empresarial.

---

# 8. INTERFAZ Y EXPERIENCIA DE USUARIO

No quiero una colección de botones sin organización.

Diseñar una experiencia coherente.

Organizar la interfaz en secciones:

1. Motor.
2. Reloj virtual.
3. Corrida actual.
4. Historial de corridas.
5. Puntos de control.
6. Eventos y actividad.

Mantener:

- Modo claro.
- Modo oscuro.
- Diseño responsive.
- Componentes existentes.
- Permisos.
- Navegación.
- Estilo visual de MobilPro.

Los controles deben mostrar estados reales.

Los errores deben ser comprensibles.

Las acciones importantes deben solicitar confirmación.

No usar alertas genéricas para operaciones complejas.

No duplicar componentes existentes si pueden ampliarse correctamente.

---

# 9. ARQUITECTURA Y CALIDAD

Antes de programar, revisar cómo se conectan actualmente:

- Simulador.
- Motor.
- Servicios de negocio.
- Órdenes.
- Ventas.
- Inventario.
- Caja.
- Finanzas.
- Actividad.
- Modo demo.
- Middleware.
- Permisos.

Evitar duplicar lógica de negocio.

El simulador debe utilizar los servicios existentes cuando corresponda.

No crear una segunda versión paralela de las operaciones comerciales.

Implementar responsabilidades separadas y servicios reutilizables.

Todas las operaciones deben ser transaccionales cuando corresponda.

Usar identificadores idempotentes para evitar duplicaciones.

Mantener trazabilidad.

Evitar que una corrida pueda modificar accidentalmente otra.

---

# 10. PRUEBAS OBLIGATORIAS

Crear pruebas para todas las funcionalidades implementadas.

### R0
- Inicio.
- Pausa.
- Reanudación.
- Detención.
- Supervisión.
- Recuperación.
- Exclusión mutua.
- Errores.
- Independencia del navegador.

### R1
- Avance de minutos.
- Avance de horas.
- Avance de días.
- Avance de meses.
- Velocidades.
- Pausa y reanudación.
- Horarios independientes.
- Días laborales.
- Fechas de operaciones.
- Separación entre reloj real y virtual.
- Vencimientos.
- Procesamiento de eventos programados.

### R2
- Creación de corridas.
- Identificadores.
- Separación de eventos.
- Historial.
- Puntos de control.
- Recuperación.
- Integridad.
- Comparación.
- Prevención de duplicaciones.

### Seguridad
- Ninguna escritura en `mobilpro`.
- Ninguna migración no autorizada en `mobilpro`.
- Ninguna contaminación entre corridas.
- Ninguna operación fuera de la demo.

Ejecutar las pruebas sobre copias controladas.

Ejecutar TypeScript y build de producción.

Ejecutar la suite de tests.

No modificar las pruebas heredadas de CashTrackr para hacerlas pasar.

Si alguna prueba falla, informar el motivo real.

---

# 11. RENDIMIENTO

El entorno tiene aproximadamente 8 GB de RAM.

Tener en cuenta:

- Procesos persistentes livianos.
- Consultas eficientes.
- Paginación.
- Evitar cargar historiales completos.
- Evitar acumulación de memoria.
- Liberar recursos.
- No abrir navegadores por agente.
- No ejecutar procesos duplicados.
- No generar operaciones masivas innecesarias.

El motor debe poder trabajar durante períodos prolongados.

---

# 12. ALCANCE Y LÍMITES

Este bloque incluye únicamente R0, R1 y R2.

No implementar todavía:

- R3: empleados virtuales.
- R4: comportamiento de empleados.
- R5: nómina.
- R6: clientes virtuales.
- R7: escenarios combinables.
- R8: intervención manual avanzada.
- R9: informes comparativos completos.
- R10: modo espectador.
- R11: panel integral definitivo.
- R12: auditoría final.

Tampoco implementar P1 ni P2, que requieren decisiones y autorizaciones independientes.

No aprovechar esta etapa para modificar otras áreas de MobilPro.

---

# 13. INFORME FINAL

Al finalizar, entregar un informe detallado con:

1. Estado inicial de Git.
2. Problema de lanzamiento encontrado en R0.
3. Causa técnica del error.
4. Solución aplicada.
5. Archivos creados.
6. Archivos modificados.
7. Migraciones.
8. Tablas y columnas.
9. Arquitectura del reloj virtual.
10. Funcionamiento de las corridas.
11. Funcionamiento de los puntos de control.
12. Integración con servicios existentes.
13. Pruebas ejecutadas.
14. Resultados de cada prueba.
15. Resultado de TypeScript.
16. Resultado del build.
17. Estado de la base real.
18. Estado de la base demo.
19. Respaldos generados.
20. Problemas pendientes.
21. Instrucciones para utilizar el nuevo simulador.

Separar claramente:

- Terminado y probado.
- Implementado pero no probado.
- Parcial.
- Pendiente.
- Bloqueado.

No declarar una funcionalidad terminada si no fue probada.

---

# 14. CONDICIÓN FINAL

Quiero un bloque funcional, integrado y preparado para continuar con los siguientes módulos del simulador.

No quiero que te detengas a pedirme autorización para cada decisión técnica menor.

Sí debés detenerte ante cualquier operación que pueda afectar la base real, eliminar datos, cambiar credenciales o alterar información existente.

Si el trabajo es demasiado grande para una sola ejecución, dividilo internamente en subetapas, conservando el objetivo general y documentando lo realizado. No sacrifiques pruebas ni seguridad para terminar más rápido.

**No hagas commit ni push.**

Al finalizar, esperá mi revisión antes de comenzar R3–R5.
