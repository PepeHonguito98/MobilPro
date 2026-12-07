<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Etapa 21.5: red de seguridad por si una sincronización posterior a una operación falló
// (requiere el programador de tareas de Laravel en ejecución; es idempotente).
Schedule::command('contabilidad:sincronizar')->everyFifteenMinutes()->withoutOverlapping();
