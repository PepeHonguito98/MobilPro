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

    /*
     | Chat de Clini (botón flotante). Se prueba cada servicio en este orden: si uno está agotado, sin clave, sin saldo o no
     | responde, pasa al siguiente con el mismo mensaje y todo el historial. El que se agota se saltea hasta que se renueva.
     |
     | - servicio: nombre en config/ai.php (su clave va en las variables de entorno). Sin clave, se saltea.
     | - modelo: null = el modelo por defecto de ese servicio.
     | - entrena: true si el servicio puede usar lo enviado para entrenar (los gratis). Con datos de clientes se usan solo
     |   los que tienen false.
     | - imagenes / pdf: si lee fotos o PDF. Un mensaje con adjuntos solo va a los que los leen.
     | Lista de modelos gratis de OpenRouter (cambia seguido): https://openrouter.ai/models?max_price=0
     */
    'chat' => [
        'cadena' => [
            ['nombre' => 'Gemini Flash (gratis)', 'servicio' => 'gemini', 'modelo' => 'gemini-3.8-flash', 'entrena' => true, 'imagenes' => true, 'pdf' => true],
            // Cuando Flash está sobrecargado (pasa seguido en el plan gratis), Flash-Lite suele responder.
            ['nombre' => 'Gemini Flash-Lite (gratis)', 'servicio' => 'gemini', 'modelo' => 'gemini-3.1-flash-lite', 'entrena' => true, 'imagenes' => true, 'pdf' => true],
            ['nombre' => 'Groq (gratis)', 'servicio' => 'groq', 'modelo' => null, 'entrena' => true, 'imagenes' => false, 'pdf' => false],
            ['nombre' => 'OpenRouter Nemotron (gratis)', 'servicio' => 'openrouter', 'modelo' => 'nvidia/nemotron-3.5-super-vl:free', 'entrena' => true, 'imagenes' => true, 'pdf' => false],
            ['nombre' => 'OpenRouter GLM (gratis)', 'servicio' => 'openrouter', 'modelo' => 'z-ai/glm-5.3:free', 'entrena' => true, 'imagenes' => false, 'pdf' => false],
            // El modelo grande no entra en el plan gratis; el chico necesita el plan «Experiment» activado en Mistral.
            ['nombre' => 'Mistral (gratis)', 'servicio' => 'mistral', 'modelo' => 'mistral-small-2603', 'entrena' => true, 'imagenes' => false, 'pdf' => false],
            // Respaldo pago, sin entrenamiento con lo enviado: el único que recibe datos de clientes.
            ['nombre' => 'OpenRouter Claude Haiku (pago)', 'servicio' => 'openrouter', 'modelo' => 'anthropic/claude-haiku-5.5', 'entrena' => false, 'imagenes' => true, 'pdf' => true],
        ],

        // Minutos que se saltea un servicio según por qué falló.
        'pausa' => ['limite' => 15, 'sobrecarga' => 5, 'sin_saldo' => 1440, 'clave' => 1440, 'otro' => 60],

        // Mensajes por persona y por día (aparte de las lecturas de cargas).
        'mensajes_por_dia' => 150,
        // Mensajes anteriores que se mandan como contexto.
        'historial' => 30,
        'texto_maximo' => 8000,
        'archivos' => 4,
        'archivo_kb' => 4096,
        // Texto de un CSV o TXT adjunto que se pasa a la IA.
        'texto_adjunto' => 20000,
        'espera' => 90,
    ],
];
