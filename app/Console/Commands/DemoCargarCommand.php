<?php

namespace App\Console\Commands;

use App\Support\Demo\CargaDemo;
use App\Support\Demo\ModoDemo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Carga 100 clientes, 20 órdenes y 20 ventas de demostración en la base demo. Se puede
 * repetir: lo ya cargado no se duplica. Nunca escribe en la base real.
 */
#[Signature('demo:cargar')]
#[Description('Carga clientes, órdenes y ventas de demostración en la base demo (idempotente)')]
class DemoCargarCommand extends Command
{
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('No se usa en producción.');

            return self::FAILURE;
        }
        if (! ModoDemo::disponible()) {
            $this->error('La base demo no está preparada: ejecutá php artisan demo:preparar.');

            return self::FAILURE;
        }
        $r = ModoDemo::usar(fn () => CargaDemo::cargar(fn (string $m) => $this->line($m)));
        foreach ($r['omitidas'] as $o) {
            $this->warn("Omitida: {$o}");
        }
        $this->info("Listo: {$r['clientes']} clientes, {$r['ordenes']} órdenes y {$r['ventas']} ventas nuevas en la base demo.");

        return self::SUCCESS;
    }
}
