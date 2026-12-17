<?php

namespace App\Console\Commands;

use App\Support\Demo\CopiaReal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Lo mismo que el botón de Preferencias, por si el servidor web corta la espera.
 */
#[Signature('prueba:copiar {--confirmar : Reemplaza la copia anterior, si hay}')]
#[Description('Crea la base PRUEBA como copia de la real (la real solo se lee)')]
class PruebaCopiarCommand extends Command
{
    public function handle(): int
    {
        if (CopiaReal::fecha() !== null && ! $this->option('confirmar')) {
            $this->warn('Ya hay una copia del '.CopiaReal::fechaTexto().'. Volver a copiar borra lo cargado en PRUEBA: repetí con --confirmar.');

            return self::SUCCESS;
        }
        try {
            $r = CopiaReal::copiar();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Base PRUEBA lista: {$r['filas']} filas y {$r['archivos']} archivos copiados.");

        return self::SUCCESS;
    }
}
