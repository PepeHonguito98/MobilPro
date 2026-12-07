<?php

namespace App\Console\Commands;

use App\Models\SimulacionEstado;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Simulacion\Motor\ControlMotor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Etapa 21: «Reiniciar simulación» desde la consola. Sin --confirmar solo informa qué se
 * borraría (no modifica nada). Con --confirmar borra los datos de la base demo y la deja
 * en su estado inicial reproducible. Nunca toca la base real (se verifica la conexión).
 */
#[Signature('simulacion:reiniciar {--confirmar : Ejecuta el reinicio (sin esto solo informa)}')]
#[Description('Informa o ejecuta el reinicio de la base de demostración (nunca la real)')]
class SimulacionReiniciarCommand extends Command
{
    public function handle(): int
    {
        if (! ModoDemo::disponible()) {
            $this->error('La base de demostración no está disponible.');

            return self::FAILURE;
        }
        try {
            $r = ReinicioDemo::resumen();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Base demo: {$r['base']} · {$r['total']} filas a borrar");
        $this->table(['Datos', 'Tabla', 'Filas'], array_map(fn ($t) => [$t['nombre'], $t['tabla'], $t['filas']], $r['tablas']));
        if (! $this->option('confirmar')) {
            $this->line('No se borró nada. Para reiniciar: php artisan simulacion:reiniciar --confirmar');

            return self::SUCCESS;
        }
        try {
            // Etapa R0: con el motor vivo no se reinicia (primero hay que detenerlo).
            $e = ModoDemo::usar(function () {
                ControlMotor::reiniciar();

                return SimulacionEstado::actual();
            });
        } catch (ValidationException $ex) {
            $this->error(collect($ex->errors())->flatten()->first());

            return self::FAILURE;
        }
        $despues = ReinicioDemo::resumen();
        $this->info("Demo reiniciada: escenario {$e->escenario}, motor detenido. Quedan {$despues['total']} filas (datos iniciales).");

        return self::SUCCESS;
    }
}
