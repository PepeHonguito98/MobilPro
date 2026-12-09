<!-- Extraído textualmente de la transcripción f4252be5 (sesión anterior). Pedido original del usuario (2026-12-06 01:23 UTC). Define qué debe tener el «simulador integral». Es la vara contra la que se mide R12. -->

# MOBILPRO — AUDITORÍA EXHAUSTIVA DEL SIMULADOR INTEGRAL

## OBJETIVO

Quiero que audites exhaustivamente el simulador de MobilPro y determines si realmente se implementaron todas las funcionalidades que solicité.

Tengo la impresión de que la simulación prácticamente no cambió.

No quiero una explicación de lo que supuestamente hace el simulador. Quiero comprobar qué funcionalidades existen, cuáles funcionan realmente y cuáles nunca fueron implementadas.

**NO QUIERO QUE DES POR TERMINADA UNA FUNCIONALIDAD PORQUE EXISTA UNA PANTALLA, UN BOTÓN, UNA RUTA O UNA CLASE CON SU NOMBRE.**

Necesito verificar el funcionamiento real de cada característica.

## 1. REGLAS DE ESTA AUDITORÍA

Durante esta etapa:

- NO modificar código.
- NO crear funcionalidades.
- NO modificar bases de datos.
- NO ejecutar migraciones.
- NO reiniciar la simulación.
- NO borrar datos.
- NO alterar las bases reales ni las de demostración.
- NO realizar commit ni push.

Podés inspeccionar código, rutas, servicios, controladores, componentes, pruebas y bases de datos en modo de solo lectura.

Podés utilizar el navegador para probar las funcionalidades existentes, siempre sobre una copia controlada y sin realizar operaciones destructivas.

Si una función no existe, indicarlo claramente.

Si existe parcialmente, explicar qué falta.

Si existe código pero no funciona desde la interfaz, clasificarlo como incompleto.

No inventar resultados ni declarar pruebas que no hayas realizado.

## 2. MATRIZ DE VERIFICACIÓN OBLIGATORIA

Evaluar cada requisito con uno de estos estados:

- COMPLETO: funciona de punta a punta.
- PARCIAL: existe, pero faltan partes.
- VISUAL SOLAMENTE: existe la interfaz, pero no tiene funcionamiento real.
- NO IMPLEMENTADO: no existe.
- NO VERIFICADO: no fue posible probarlo.

Para cada requisito indicar:

1. Estado.
2. Qué hace actualmente.
3. Qué debería hacer.
4. Evidencia en código.
5. Prueba funcional realizada.
6. Qué falta para completarlo.

No agrupar diez funcionalidades bajo una única conclusión.

---

# 3. SIMULACIÓN GLOBAL

Verificar si la simulación realmente funciona en todos los módulos.

Revisar individualmente:

- Paneles.
- Clientes.
- Órdenes.
- Ventas.
- Inventario.
- Equipos.
- Proveedores.
- Compras.
- Caja.
- Finanzas.
- Contabilidad.
- Análisis.
- Rendimiento.
- Tiempos.
- Actividad de usuarios.
- Ajustes y demás módulos existentes.

Comprobar:

- Si los datos cambian al activar la simulación.
- Si los módulos muestran los datos simulados.
- Si puedo crear registros manualmente.
- Si puedo modificar registros.
- Si puedo realizar operaciones completas.
- Si las operaciones afectan los indicadores.
- Si las operaciones generan movimientos relacionados.
- Si puedo consultar el historial.
- Si puedo navegar entre módulos conservando el contexto de simulación.

**Prueba fundamental:** crear un dato ficticio desde un módulo, navegar a otro módulo y comprobar que el registro y sus consecuencias aparecen correctamente.

No considerar global una simulación que solamente funciona en el panel principal.

# 4. EMPLEADOS VIRTUALES

Verificar si realmente puedo configurar empleados simulados.

Comprobar:

- Crear empleados.
- Cantidad configurable.
- Nombre y apellido.
- Rol.
- Permisos.
- Especialidad.
- Horarios.
- Días laborales.
- Productividad.
- Velocidad.
- Experiencia.
- Autonomía.
- Probabilidad de errores.
- Comportamientos.
- Objetivos.

Comprobar si cada empleado:

- Tiene identidad individual.
- Tiene una sesión simulada.
- Utiliza los permisos correspondientes.
- Navega por MobilPro.
- Ejecuta operaciones reales del flujo de negocio.
- Puede tomar órdenes.
- Puede completar reparaciones.
- Puede registrar ventas.
- Puede cometer errores.
- Puede ausentarse.
- Puede generar actividad visible.

Verificar también:

- Sueldos.
- Pagos por hora.
- Pagos por jornada.
- Comisiones.
- Bonificaciones.
- Horas extras.
- Ausencias.
- Costos por empleado.

**Prueba fundamental:** configurar dos técnicos con nombres y comportamientos distintos, iniciar la simulación y comprobar que trabajan de forma independiente y generan resultados diferentes.

# 5. CLIENTES VIRTUALES

Verificar si existen clientes simulados con comportamientos individuales.

Comprobar:

- Crear clientes.
- Configurar cantidad.
- Asignar nombres.
- Crear perfiles.
- Presupuesto.
- Paciencia.
- Sensibilidad al precio.
- Frecuencia de visitas.
- Preferencias.
- Historial.
- Probabilidad de compra.
- Probabilidad de reclamar.
- Probabilidad de regresar.

Comprobar si realmente pueden:

- Consultar productos.
- Solicitar presupuestos.
- Dejar equipos.
- Autorizar presupuestos.
- Rechazar presupuestos.
- Comprar.
- Pagar.
- Reclamar.
- Solicitar garantías.
- Regresar al negocio.

**Prueba fundamental:** crear un cliente ficticio, hacerlo recorrer un proceso completo y comprobar que sus operaciones quedan registradas en MobilPro.

# 6. MODO ESPECTADOR

Esta es una de las funcionalidades más importantes.

Quiero poder observar a los empleados y clientes simulados como si estuviera mirando su pantalla.

Comprobar si puedo:

- Seleccionar un usuario.
- Abrir su sesión.
- Ver la pantalla que está utilizando.
- Ver sus clics.
- Identificar botones presionados.
- Observar formularios.
- Ver navegación.
- Ver operaciones.
- Ver errores.
- Ver tiempos de ejecución.
- Pausar.
- Reanudar.
- Revisar el historial.
- Cambiar de usuario.

Determinar si existe una reproducción visual de la sesión o si solamente se registran eventos de backend.

**No confundir un registro de actividad con un modo espectador.**

Si solamente se muestra que un usuario creó una orden, pero no se puede observar su recorrido por la interfaz, la funcionalidad está incompleta.

# 7. MOTOR DE TIEMPO

Comprobar:

- Reloj simulado independiente.
- Iniciar.
- Pausar.
- Reanudar.
- Reiniciar.
- x1.
- x2.
- x4.
- x8.
- x16.
- x32.
- Avanzar minutos.
- Avanzar horas.
- Avanzar jornadas.
- Ejecutar días.
- Ejecutar semanas.
- Ejecutar meses.
- Horarios de apertura.
- Horarios de cierre.
- Días laborales.
- Vencimientos.
- Salarios.
- Comisiones.
- Fechas contables.

Comprobar si acelerar el reloj realmente provoca el avance de los procesos dependientes del tiempo.

No alcanza con modificar el número mostrado en pantalla.

# 8. ESCENARIOS

Comprobar si existe un sistema configurable de escenarios.

Quiero poder crear, modificar, guardar, combinar y ejecutar situaciones como:

### Actividad
- Local tranquilo.
- Actividad normal.
- Local lleno.
- Demanda elevada.
- Acumulación de reparaciones.
- Falta de personal.

### Temporadas
- Navidad.
- Día de la Madre.
- Día del Padre.
- Vuelta a clases.
- Vacaciones.
- Temporadas de baja actividad.

### Economía
- Suba del dólar.
- Inflación.
- Aumento de proveedores.
- Aumento de costos.
- Caída de ventas.
- Cambios en medios de pago.

### Emergencias
- Corte de Internet.
- Falla del sistema.
- Técnico ausente.
- Proveedor que no entrega.
- Falta de stock.
- Falta de efectivo.
- Reclamos simultáneos.

**Prueba fundamental:** combinar Navidad, local lleno, aumento del dólar y un técnico ausente. Comprobar que esas condiciones afectan efectivamente las operaciones, los tiempos, el inventario y los resultados.

No aceptar escenarios que solamente cambien el título o los indicadores.

# 9. INTERVENCIÓN MANUAL

Comprobar si puedo intervenir durante una simulación activa.

Por ejemplo:

- Crear clientes.
- Crear empleados.
- Agregar órdenes.
- Crear ventas.
- Modificar precios.
- Cambiar stock.
- Generar reclamos.
- Registrar devoluciones.
- Modificar costos.
- Cambiar horarios.
- Generar ausencias.
- Provocar emergencias.
- Modificar el dólar simulado.

Comprobar que las intervenciones tienen consecuencias reales dentro del entorno simulado.

# 10. INFORMES Y RESULTADOS

Comprobar si los indicadores se calculan a partir de las operaciones simuladas.

Revisar:

- Ventas.
- Reparaciones.
- Facturación.
- Cobros.
- Deudas.
- Gastos.
- Costos.
- Márgenes.
- Rentabilidad.
- Productividad.
- Sueldos.
- Comisiones.
- Reclamos.
- Garantías.
- Tiempos.
- Clientes atendidos.
- Clientes perdidos.
- Faltantes de inventario.

Verificar si puedo comparar escenarios y repetirlos con las mismas condiciones.

# 11. AISLAMIENTO DE DATOS

Verificar exhaustivamente la separación entre:

- `mobilpro`
- `mobilpro_demo`

Comprobar que:

- La simulación nunca modifica la base real.
- Los usuarios simulados no pueden operar sobre datos reales.
- Los movimientos contables son simulados.
- Los pagos son simulados.
- Los stocks son simulados.
- Los informes consultan el contexto correcto.
- Las operaciones manuales respetan el contexto.
- Los reinicios no afectan la base real.

No ejecutar pruebas destructivas sobre las bases reales.

# 12. INTERFAZ DEL SIMULADOR

Evaluar si la interfaz permite controlar realmente todas las funcionalidades anteriores.

Quiero saber si existe:

- Panel general.
- Configuración de empleados.
- Configuración de clientes.
- Configuración de escenarios.
- Control de tiempo.
- Control de actividad.
- Modo espectador.
- Estadísticas.
- Historial.
- Guardado de escenarios.
- Recuperación de puntos de control.

No considerar completa una función porque exista un botón que todavía no tiene una acción funcional.

# 13. REVISIÓN DE LA IMPLEMENTACIÓN

Inspeccionar la arquitectura existente.

Identificar:

- Servicios.
- Controladores.
- Modelos.
- Tablas.
- Migraciones.
- Eventos.
- Jobs.
- Comandos.
- Componentes React.
- Rutas.
- Permisos.
- Pruebas.

Determinar si el simulador actual es:

A. Un generador de datos ficticios.

B. Un simulador de procesos de negocio.

C. Un conjunto de usuarios virtuales que interactúan con MobilPro.

D. Un entorno integral que combina A, B y C.

No asumir que se encuentra en D.

---

# 14. INFORME FINAL OBLIGATORIO

Entregar el resultado en este orden:

## A. Diagnóstico general

Explicar qué tipo de simulador existe realmente hoy.

## B. Matriz de cumplimiento

Incluir todos los requisitos de esta auditoría, uno por uno, con su estado.

## C. Funcionalidades inexistentes

Enumerar todo lo que pedí y todavía no está implementado.

## D. Funcionalidades incompletas

Explicar qué existe y qué falta.

## E. Pruebas realizadas

Detallar qué se probó realmente, con qué datos y cuál fue el resultado.

## F. Diferencia entre lo solicitado y lo implementado

Ser directo. No suavizar las deficiencias.

## G. Arquitectura recomendada

Explicar qué hace falta para convertir el simulador actual en el simulador integral que solicité.

## H. Plan de implementación

Dividir lo pendiente en etapas pequeñas, ordenadas por dependencia y prioridad.

Para cada etapa indicar:
- Objetivo.
- Funcionalidades.
- Archivos afectados.
- Cambios de base de datos.
- Riesgos.
- Pruebas de aceptación.

## I. Conclusión

Responder claramente:

**¿MobilPro tiene actualmente el simulador integral que solicité o solamente una simulación básica?**

No modificar nada hasta que yo revise el informe y autorice el plan.

No realizar commit ni push.

No inventar avances.
