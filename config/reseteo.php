<?php

/**
 * Reseteo selectivo de datos (Administración → Reseteo de datos). Ver App\Support\Reseteo\ReseteoDatos.
 *
 * El reseteo opera siempre sobre la base operativa del pedido: la demo (mobilpro_demo) cuando
 * el usuario tiene encendido el modo simulación, o la real en cualquier otro caso.
 */
return [

    /*
     * Protección explícita de la base real. Apagada (valor por defecto), el reseteo SOLO
     * funciona sobre la base demo; sobre la real la pantalla muestra el bloqueo y el
     * servidor rechaza la operación. Para habilitarlo hay que agregar a mano
     * RESETEO_PERMITIR_BASE_REAL=true al .env (y volver a quitarlo después).
     */
    'permitir_base_real' => (bool) env('RESETEO_PERMITIR_BASE_REAL', false),

];
