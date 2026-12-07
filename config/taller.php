<?php

/**
 * Configuración del taller (órdenes de reparación).
 *
 * Los datos del negocio y las condiciones de los comprobantes se cargan en .env o acá.
 * Si no están configurados, los comprobantes no los muestran: MobilPro no inventa
 * condiciones legales ni plazos de garantía.
 */
return [
    'datos' => [
        'nombre' => env('TALLER_NOMBRE', env('APP_NAME', 'MobilPro')),
        'direccion' => env('TALLER_DIRECCION'),
        'telefono' => env('TALLER_TELEFONO'),
        'email' => env('TALLER_EMAIL'),
        'cuit' => env('TALLER_CUIT'),
        // Ruta pública del logo (ej. "/images/logo.png"); vacío = sin logo.
        'logo' => env('TALLER_LOGO'),
    ],

    // Condiciones adicionales del comprobante de recepción (una por línea). Vacío = ninguna.
    'condiciones_recepcion' => array_values(array_filter(explode('|', (string) env('TALLER_CONDICIONES_RECEPCION', '')))),

    // Checklist de ingreso: clave => texto. Se puede ampliar sin tocar la base.
    'checklist' => [
        'enciende' => 'Enciende',
        'pantalla' => 'Pantalla',
        'tactil' => 'Táctil',
        'camaras' => 'Cámaras',
        'parlante' => 'Parlante',
        'microfono' => 'Micrófono',
        'pin_carga' => 'Pin de carga',
        'botones' => 'Botones',
        'wifi' => 'Wi-Fi',
        'bluetooth' => 'Bluetooth',
        'senal' => 'Señal móvil',
        'huella' => 'Huella digital',
        'facial' => 'Reconocimiento facial',
        'vibracion' => 'Vibración',
        'bateria' => 'Batería',
        'carcasa' => 'Carcasa',
        'vidrio_trasero' => 'Vidrio trasero',
        'humedad' => 'Indicadores de humedad',
    ],

    // Correcciones funcionales: checklist de control de calidad (después de reparar).
    // obligatorio: tiene que quedar Verificado (o No corresponde si se admite) para aprobar.
    // no_corresponde: se puede marcar «No corresponde» (ej.: el equipo no tiene huella).
    'control_calidad' => [
        'trabajo' => ['texto' => 'La reparación realizada funciona', 'obligatorio' => true, 'no_corresponde' => false],
        'enciende' => ['texto' => 'Enciende y arranca normalmente', 'obligatorio' => true, 'no_corresponde' => false],
        'pantalla' => ['texto' => 'Pantalla: imagen, brillo y sin manchas', 'obligatorio' => true, 'no_corresponde' => true],
        'tactil' => ['texto' => 'Táctil en toda la pantalla', 'obligatorio' => true, 'no_corresponde' => true],
        'carga' => ['texto' => 'Carga (pin de carga y batería)', 'obligatorio' => true, 'no_corresponde' => true],
        'audio' => ['texto' => 'Parlante, auricular y micrófono', 'obligatorio' => true, 'no_corresponde' => true],
        'senal' => ['texto' => 'Señal móvil y llamadas', 'obligatorio' => true, 'no_corresponde' => true],
        'botones' => ['texto' => 'Botones', 'obligatorio' => true, 'no_corresponde' => true],
        'camaras' => ['texto' => 'Cámaras', 'obligatorio' => false, 'no_corresponde' => true],
        'conectividad' => ['texto' => 'Wi-Fi y Bluetooth', 'obligatorio' => false, 'no_corresponde' => true],
        'biometria' => ['texto' => 'Huella / reconocimiento facial', 'obligatorio' => false, 'no_corresponde' => true],
        'carcasa' => ['texto' => 'Carcasa, tornillos y cierre', 'obligatorio' => true, 'no_corresponde' => true],
        'limpieza' => ['texto' => 'Limpieza final del equipo', 'obligatorio' => false, 'no_corresponde' => true],
    ],

    'danos' => [
        'rayones' => 'Rayones',
        'golpes' => 'Golpes',
        'roturas' => 'Roturas',
        'pantalla_fisurada' => 'Pantalla fisurada',
        'marco_danado' => 'Marco dañado',
        'faltantes' => 'Faltantes',
        'humedad' => 'Señales de humedad',
        'reparaciones_previas' => 'Reparaciones anteriores visibles',
    ],

    // Colores del equipo para elegir con muestras (etapa 15). Se guarda el nombre; «Otro» permite escribirlo.
    'colores_equipo' => [
        'Negro' => '#111827', 'Grafito' => '#4b5563', 'Gris' => '#9ca3af', 'Plateado' => '#d1d5db', 'Blanco' => '#ffffff',
        'Dorado' => '#d4af37', 'Rosa' => '#f9a8d4', 'Rojo' => '#dc2626', 'Naranja' => '#f97316', 'Amarillo' => '#facc15',
        'Verde' => '#16a34a', 'Celeste' => '#7dd3fc', 'Azul' => '#2563eb', 'Violeta' => '#8b5cf6',
    ],

    // Funda, chip y memoria se registran aparte como «Elementos recibidos» (etapa 15).
    'accesorios_sugeridos' => ['Cargador', 'Cable', 'Auriculares', 'Caja'],
];
