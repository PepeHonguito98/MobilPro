<!-- Extraído textualmente de la transcripción f4252be5 (sesión anterior). Prompt del usuario del bloque 4 (R9–R10). Sirve como modelo del formato, reglas e informe final que el usuario espera para R11/R12. -->

MOBILPRO — SIMULADOR — BLOQUE 4 (R9–R10)

Informes, indicadores, comparación y espectador

Continuá el desarrollo existente de MobilPro. No es un proyecto nuevo.

El objetivo es implementar R9 y R10, integrados con todos los bloques anteriores.

1. ESTADO ACTUAL

Proyecto: "C:\Users\Usuario\Desktop\MobilPro"

Tecnologías:

- Laravel 13
- PHP 8.5
- PostgreSQL
- React 19
- Inertia
- Tailwind 4

Estado informado:

- R0–R2: motor, reloj, corridas y checkpoints.
- Bloque de órdenes: terminado.
- R3–R5: empleados, comportamiento y nómina.
- R6–R8: clientes virtuales, escenarios e intervenciones.
- Suite completa: 571/571.
- 47 archivos de prueba.
- 11.364 aserciones.
- TypeScript correcto.
- Build correcto.
- Sin commit ni push.

Las migraciones del simulador están aplicadas en "mobilpro_demo".
La base real no tiene las migraciones de los bloques 2 y 3 porque pertenecen exclusivamente al simulador.

La copia "mobilpro_demo_r0" contiene datos de pruebas de los bloques anteriores. No considerarla limpia.

Antes de comenzar, revisar Git y conservar todos los cambios existentes.

2. R9 — INFORMES Y ANALÍTICA EMPRESARIAL

Crear un sistema de informes que permita entender cómo funcionó la empresa durante una simulación.

No mostrar solamente cantidades de eventos. Los informes deben explicar los resultados del negocio.

2.1. Resumen general

Mostrar:

- Ingresos totales.
- Gastos totales.
- Resultado económico.
- Rentabilidad.
- Ventas.
- Reparaciones.
- Órdenes recibidas.
- Órdenes terminadas.
- Órdenes pendientes.
- Órdenes canceladas.
- Clientes atendidos.
- Clientes perdidos.
- Clientes recurrentes.
- Reclamos.
- Garantías.
- Costos laborales.
- Costos de inventario.
- Costos operativos.

Permitir consultar resultados por corrida y período.

2.2. Análisis de ventas

Mostrar:

- Ventas por día.
- Ventas por semana.
- Ventas por mes.
- Productos más vendidos.
- Servicios más vendidos.
- Ventas por empleado.
- Ventas por tipo de cliente.
- Ticket promedio.
- Cantidad de operaciones.
- Ventas rechazadas o perdidas.
- Conversión de consultas en ventas.

2.3. Análisis del taller

Mostrar:

- Órdenes recibidas.
- Órdenes finalizadas.
- Tiempo promedio de reparación.
- Tiempo de espera.
- Tiempo efectivo de trabajo.
- Órdenes por técnico.
- Productividad por empleado.
- Reparaciones con éxito.
- Reparaciones fallidas.
- Reingresos por garantía.
- Errores de control de calidad.
- Cotizaciones aceptadas y rechazadas.

2.4. Análisis de empleados

Mostrar:

- Productividad individual.
- Tareas completadas.
- Tareas pendientes.
- Tiempo trabajado.
- Tiempo improductivo.
- Errores.
- Intervenciones requeridas.
- Objetivos alcanzados.
- Comisiones.
- Bonificaciones.
- Costo laboral individual.
- Resultado económico atribuible a cada empleado, cuando los datos permitan calcularlo.

Permitir comparar empleados con funciones equivalentes.

No comparar directamente trabajos que tengan dificultad o especialidad diferentes sin indicarlo.

2.5. Análisis de clientes

Mostrar:

- Clientes nuevos.
- Clientes recurrentes.
- Clientes perdidos.
- Clientes satisfechos.
- Clientes insatisfechos.
- Presupuestos aceptados.
- Presupuestos rechazados.
- Abandonos.
- Reclamos.
- Garantías.
- Fidelización.
- Gasto promedio por cliente.
- Frecuencia de regreso.

2.6. Análisis económico

Mostrar:

- Ingresos.
- Costos.
- Gastos.
- Margen bruto.
- Resultado neto.
- Costos laborales.
- Costos de reposición.
- Costos operativos.
- Rentabilidad por producto.
- Rentabilidad por servicio.
- Evolución económica.
- Problemas de liquidez simulados.

Separar claramente ingresos, costos, gastos y movimientos de caja.

No confundir dinero cobrado con rentabilidad.

2.7. Análisis de escenarios

Mostrar:

- Escenarios aplicados.
- Duración.
- Intensidad.
- Efectos observados.
- Cambios en demanda.
- Cambios en ventas.
- Cambios en costos.
- Cambios en productividad.
- Cambios en satisfacción.
- Efectos sobre la rentabilidad.

Permitir identificar qué condiciones perjudicaron o beneficiaron al negocio.

2.8. Gráficos y visualizaciones

Incorporar gráficos claros:

- Evolución de ingresos y gastos.
- Evolución de clientes.
- Ventas por período.
- Productividad.
- Carga del taller.
- Costos laborales.
- Rentabilidad.
- Comparación entre corridas.

Agregar filtros por:

- Corrida.
- Período.
- Empleado.
- Cliente.
- Producto.
- Servicio.
- Escenario.

No saturar la interfaz.

Priorizar información útil para tomar decisiones.

2.9. Conclusiones automáticas

Incorporar un sistema de conclusiones basadas en datos.

Ejemplos:

- El taller acumuló demasiadas órdenes pendientes.
- La demanda superó la capacidad del personal.
- Los tiempos de espera provocaron pérdida de clientes.
- El costo laboral aumentó más que los ingresos.
- Un escenario redujo la rentabilidad.
- Un empleado tuvo una productividad inferior a la esperada.

Cada conclusión debe estar respaldada por indicadores reales de la corrida.

No inventar causas ni conclusiones cuando los datos no sean suficientes.

3. COMPARACIÓN ENTRE CORRIDAS

Ampliar el sistema existente de comparación.

Permitir seleccionar dos o más corridas y comparar:

- Ingresos.
- Gastos.
- Resultado económico.
- Rentabilidad.
- Ventas.
- Clientes.
- Reparaciones.
- Productividad.
- Nómina.
- Reclamos.
- Garantías.
- Escenarios.
- Satisfacción.

Mostrar:

- Diferencias absolutas.
- Diferencias porcentuales.
- Evolución temporal.
- Indicadores que mejoraron.
- Indicadores que empeoraron.

Las comparaciones deben considerar períodos equivalentes cuando sea posible.

Advertir cuando las corridas tengan distinta duración o configuraciones incompatibles.

No presentar como comparación válida una corrida con datos incompletos.

4. R10 — ESPECTADOR DE LA SIMULACIÓN

Este módulo debe permitir observar cómo funciona la empresa desde el punto de vista de los empleados virtuales.

No debe ser solamente una lista de eventos.

4.1. Selección de empleado

Permitir seleccionar cualquier empleado virtual.

Mostrar:

- Nombre.
- Rol.
- Especialidad.
- Estado.
- Tarea actual.
- Tiempo trabajado.
- Productividad.
- Historial de actividad.

4.2. Vista del empleado

Mostrar qué está haciendo el empleado dentro de MobilPro:

- Atendiendo a un cliente.
- Recibiendo un equipo.
- Diagnosticando.
- Reparando.
- Cotizando.
- Vendiendo.
- Controlando calidad.
- Entregando.
- Gestionando reclamos.
- Esperando.
- Solicitando ayuda.

La vista debe representar la operación correspondiente.

Cuando exista información suficiente, mostrar la pantalla funcional de MobilPro relacionada con esa tarea.

4.3. Reconstrucción de actividad

Implementar una reconstrucción visual de las acciones del empleado.

Mostrar:

- Acción iniciada.
- Pantalla o sección utilizada.
- Datos consultados.
- Decisión tomada.
- Resultado.
- Duración.
- Próxima acción.

Se puede utilizar un cursor simulado para representar interacciones.

IMPORTANTE:

No afirmar que es una grabación literal de la interfaz si no se registró una captura real.

La reconstrucción debe identificarse como simulación visual de la actividad.

4.4. Historial de actividad

Permitir consultar:

- Actividades anteriores.
- Tareas realizadas.
- Tareas rechazadas.
- Errores.
- Solicitudes de ayuda.
- Decisiones.
- Resultados.
- Tiempo empleado.

Filtrar por fecha, corrida, empleado y tipo de actividad.

4.5. Vista general de la empresa

Crear una vista que permita observar a todos los empleados simultáneamente.

Mostrar:

- Quién está trabajando.
- Quién está esperando.
- Quién está ausente.
- Quién necesita ayuda.
- Quién tiene tareas pendientes.
- Qué sectores están sobrecargados.

Permitir cambiar rápidamente entre empleados.

4.6. Seguimiento temporal

El espectador debe estar sincronizado con el reloj virtual.

Permitir:

- Ver el estado actual.
- Consultar eventos anteriores.
- Seguir una actividad paso a paso.
- Consultar la secuencia de una tarea.
- Saltar entre actividades.

No permitir que el espectador modifique datos comerciales por sí mismo.

Las intervenciones deben seguir realizándose mediante el módulo R8.

5. INTEGRACIÓN CON TODOS LOS BLOQUES

R9 y R10 deben utilizar los datos existentes de:

- Motor y reloj.
- Corridas.
- Checkpoints.
- Órdenes.
- Empleados.
- Nómina.
- Clientes.
- Escenarios.
- Intervenciones.
- Ventas.
- Inventario.
- Reclamos.
- Garantías.

Evitar duplicar registros.

No calcular indicadores a partir de eventos incompletos si existen operaciones confirmadas.

Distinguir entre:

- Eventos.
- Operaciones realizadas.
- Operaciones completadas.
- Resultados económicos.

6. INTERFAZ

Integrar las nuevas secciones en el Centro de simulación:

"/panel/simulacion/centro"

Agregar:

- Informes.
- Indicadores.
- Análisis económico.
- Comparación avanzada.
- Espectador.
- Actividad individual.
- Vista general del personal.

Mantener el diseño actual de MobilPro.

Utilizar componentes existentes cuando sea posible.

Los informes deben ser fáciles de leer y el espectador debe permitir comprender rápidamente qué está haciendo cada empleado.

No crear paneles duplicados.

7. AISLAMIENTO Y SEGURIDAD

Todo el sistema de informes y espectador debe operar dentro de la simulación.

- No consultar información comercial real para construir resultados simulados.
- No modificar órdenes reales.
- No modificar clientes reales.
- No modificar inventario real.
- No generar pagos reales.
- No alterar la contabilidad real.
- No enviar notificaciones externas.

Mantener la conexión demo para los datos exclusivos de simulación.

No modificar ".env", "APP_KEY" ni credenciales.

No borrar bases, respaldos ni copias.

No modificar las pruebas heredadas de CashTrackr.

8. PRUEBAS

Crear pruebas para R9 y R10.

Como mínimo:

Informes

- Cálculo de ingresos.
- Cálculo de costos.
- Cálculo de rentabilidad.
- Nómina.
- Ventas.
- Reparaciones.
- Clientes.
- Productividad.
- Reclamos.
- Garantías.
- Filtros.
- Períodos.
- Comparación de corridas.
- Diferencias porcentuales.
- Datos incompletos.
- Conclusiones automáticas respaldadas por indicadores.

Espectador

- Selección de empleado.
- Estado actual.
- Tarea actual.
- Historial.
- Reconstrucción visual.
- Secuencia de actividad.
- Sincronización con reloj virtual.
- Vista general.
- Cambio de empleado.
- Aislamiento de datos.
- Cierre del navegador.

Ejecutar las pruebas de R0–R8 para comprobar que no existan regresiones.

Al finalizar:

- Suite completa.
- TypeScript.
- Build con "RAYON_NUM_THREADS=1".

No modificar pruebas de CashTrackr.

9. EFICIENCIA

No reescribir componentes o servicios que ya funcionan.

Extender la arquitectura existente.

No repetir auditorías anteriores.

No detenerse para pedir aprobación por decisiones técnicas ordinarias.

Resolver errores encontrados y continuar.

Si aparece un riesgo de pérdida de datos reales o una operación destructiva, detener solamente esa operación.

No empezar R11–R12 todavía.

No hacer commit ni push.

10. INFORME FINAL

Entregar un único informe:

1. R9 implementado.
2. R10 implementado.
3. Informes y métricas disponibles.
4. Comparaciones disponibles.
5. Funciones del espectador.
6. Archivos creados y modificados.
7. Migraciones y bases afectadas.
8. Respaldos.
9. Pruebas ejecutadas.
10. TypeScript.
11. Build.
12. Aislamiento.
13. Problemas pendientes.
14. Confirmación de que no hubo commit ni push.

OBJETIVO FINAL

Al terminar R9–R10, el usuario debe poder entender los resultados de cada simulación mediante informes empresariales completos y observar cómo trabajan los empleados virtuales, qué decisiones toman, qué tareas realizan y cuáles son sus resultados.

El espectador debe permitir comprender el funcionamiento interno de la empresa simulada, no solamente consultar estadísticas.
