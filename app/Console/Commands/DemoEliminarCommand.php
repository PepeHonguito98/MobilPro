<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Borra la base de demostración completa y apaga el modo simulación de todos los
 * usuarios. La base real no se toca.
 */
#[Signature('demo:eliminar {--confirmar : Necesario para borrar la base demo}')]
#[Description('Borra la base de demostración (la base real no se toca)')]
class DemoEliminarCommand extends Command
{
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('No se usa en producción.');

            return self::FAILURE;
        }
        $nombre = config('database.connections.'.ModoDemo::CONEXION.'.database');
        if (! $this->option('confirmar')) {
            $this->warn("Se borraría la base demo «{$nombre}» con todo lo simulado. Repetí con --confirmar.");

            return self::SUCCESS;
        }
        foreach (User::on(ModoDemo::conexionReal())->get() as $u) {
            if (Entorno::propio($u) === Entorno::DEMO) {
                Entorno::elegirPropio($u, null);
            }
        }
        if (Entorno::delSistema() === Entorno::DEMO) {
            Entorno::elegirDelSistema(Entorno::PRODUCCION, null);
        }
        PreparadorDemo::eliminar();
        $this->info("Base demo «{$nombre}» borrada. El modo simulación quedó apagado para todos.");

        return self::SUCCESS;
    }
}
