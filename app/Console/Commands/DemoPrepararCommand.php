<?php

namespace App\Console\Commands;

use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Crea (o pone al día) la base de demostración "mobilpro_demo": estructura, copia del
 * catálogo, inventario, equipos, proveedores y tipos de trabajo, usuarios (sin
 * contraseñas utilizables) y actores del simulador. La base real solo se lee.
 *
 *   php artisan demo:preparar              crea la base si falta (o sincroniza)
 *   php artisan demo:preparar --reiniciar  la borra y la vuelve a armar (pierde lo simulado)
 */
#[Signature('demo:preparar {--reiniciar : Borrar la base demo y armarla de nuevo}')]
#[Description('Crea o pone al día la base de demostración (copia del catálogo e inventario; la base real no se toca)')]
class DemoPrepararCommand extends Command
{
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('No se usa en producción.');

            return self::FAILURE;
        }
        $this->info('Base real: '.config('database.connections.'.ModoDemo::conexionReal().'.database').' (solo lectura)');
        $this->info('Base demo: '.config('database.connections.'.ModoDemo::CONEXION.'.database'));
        PreparadorDemo::preparar((bool) $this->option('reiniciar'), fn (string $m) => $this->line($m));

        return self::SUCCESS;
    }
}
