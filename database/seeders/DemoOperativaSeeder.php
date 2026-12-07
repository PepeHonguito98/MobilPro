<?php

namespace Database\Seeders;

use App\Support\Demo\CargaDemo;
use App\Support\Demo\ModoDemo;
use Illuminate\Database\Seeder;

/**
 * Datos de demostración de la etapa 13: 100 clientes, 20 órdenes y 20 ventas, SOLO en
 * la base de demostración. Se carga con:
 *
 *   php artisan demo:preparar   (una vez: crea la base demo con la copia del catálogo)
 *   php artisan demo:cargar     (idempotente)
 *
 * Ejecutado directamente contra la base real (db:seed --class=DemoOperativaSeeder) se
 * niega: no escribe nada.
 */
class DemoOperativaSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Los datos de demostración no se cargan en producción.');

            return;
        }
        if (! ModoDemo::activo()) {
            $this->command?->error('Esta carga solo va en la base de demostración: usá php artisan demo:cargar.');

            return;
        }
        $r = CargaDemo::cargar(fn (string $m) => $this->command?->info($m));
        foreach ($r['omitidas'] as $o) {
            $this->command?->warn("Omitida: {$o}");
        }
    }
}
