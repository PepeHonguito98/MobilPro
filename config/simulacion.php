<?php

/*
 * Simulador integral — R0 motor de simulación en el servidor, R1 reloj virtual, R2 corridas.
 *
 * El motor es un proceso aparte (php artisan simulacion:motor) que trabaja SOLO sobre la
 * conexión "demo". El navegador ya no ejecuta pasos: observa y controla.
 */
return [

    // Simulación de personas (motor, empleados y clientes virtuales, Centro de simulación):
    // RETIRADA. El entorno DEMO es solo la base de demostración. Con false sus pantallas no
    // existen, el motor no arranca y la demo usa la hora real. El código se conserva.
    'personas' => (bool) env('SIMULACION_PERSONAS', false),

    // Interruptor general: con false el motor no arranca y el panel no puede iniciarlo.
    'habilitada' => env('SIMULACION_PERSONAS', false) && env('SIMULACION_HABILITADA', true),

    // Intervalo entre ciclos (milisegundos). El panel ofrece los permitidos; la consola
    // acepta cualquier valor dentro de los límites.
    'intervalo_ms' => (int) env('SIMULACION_INTERVALO_MS', 5000),
    'intervalos_permitidos' => [2000, 5000, 10000, 30000, 60000],
    'intervalo_minimo_ms' => 200,
    'intervalo_maximo_ms' => 600000,

    // Cada cuánto el motor deja su latido aunque esté en pausa o esperando.
    'latido_ms' => 5000,

    // Sin latido durante este tiempo (o tres intervalos, lo que sea mayor) = sin respuesta.
    'sin_respuesta_ms' => 20000,

    // Si el panel pidió iniciar y en este tiempo el proceso no tomó el motor: error de
    // lanzamiento (con el motivo real). El botón «Iniciar» espera hasta confirmacion_ms la
    // confirmación (el servidor de desarrollo atiende de a un pedido: la espera es corta).
    'arranque_ms' => (int) env('SIMULACION_ARRANQUE_MS', 30000),
    'confirmacion_ms' => 6000,

    // Fallos seguidos (no rechazos de reglas de negocio) que detienen el motor con error.
    'max_fallos_consecutivos' => 5,

    // El botón «Iniciar» del panel lanza el proceso en segundo plano (Windows: Start-Process
    // oculto; Linux/macOS: nohup). Con false, el panel solo marca el pedido y el proceso
    // se inicia a mano desde la consola.
    'lanzar_desde_panel' => (bool) env('SIMULACION_LANZAR_DESDE_PANEL', true),

    // Etapa R1: tope de operaciones por paso del motor (ritmo «tiempo») y de vencimientos
    // procesados en un avance manual del calendario.
    'max_operaciones_por_paso' => 4,
    'max_vencimientos_por_avance' => 5000,

    // Etapa R2: puntos de control automáticos al cierre de cada jornada virtual, y cuántos
    // automáticos se conservan por corrida (los manuales y de seguridad nunca se depuran).
    'puntos_automaticos' => (bool) env('SIMULACION_PUNTOS_AUTOMATICOS', true),
    'puntos_automaticos_conservar' => 10,

    // Carpeta bin de PostgreSQL (pg_dump) si no está en el PATH.
    'pg_bin' => env('SIMULACION_PG_BIN'),

    // SOLO pruebas (entornos local y testing): provoca un fallo controlado dentro del
    // ciclo para verificar que no quedan movimientos parciales. Valores: tras_operacion,
    // alternado (solo ciclos impares), escritura_real. En producción se ignora siempre.
    'fallo_prueba' => env('SIMULACION_FALLO_PRUEBA'),
];
