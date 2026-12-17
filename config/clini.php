<?php

/*
 | Clini, el asistente con IA. Etapa 1: lee un texto o un PDF y propone una carga de stock.
 | El servicio es OpenRouter (config/ai.php); se elige en App\Ai\Agents\LectorCargas.
 */
return [
    // Modelo de OpenRouter que lee las cargas.
    'modelo' => 'anthropic/claude-haiku-5.5',

    // US$ por millón de tokens [entrada, salida], para estimar lo gastado. Precios de OpenRouter del 17/12/2026.
    'precios' => [
        'anthropic/claude-haiku-5.5' => ['0.10', '0.50'],
        'openai/gpt-6-luna' => ['0.10', '0.50'],
        'google/gemini-3.5-flash-lite' => ['0.30', '2.50'],
    ],

    // Lecturas por persona y por día, hasta que el propietario fije un tope de gasto.
    'lecturas_por_dia' => 20,

    // Segundos que se espera la respuesta.
    'espera' => 90,

    // Tope por carga: es el mismo de una compra a proveedor (Tesoreria::lineasCompra).
    'renglones' => 50,

    'texto_maximo' => 10000,
    'pdf_kb' => 2048,
];
