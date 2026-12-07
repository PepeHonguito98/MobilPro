<?php

namespace App\Console\Commands;

use App\Support\Inventario\IntegridadInventario;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Control de que los datos ORIGINALES de los artículos no cambien sin querer.
 *
 * php artisan inventario:integridad --guardar   → guarda la huella actual como referencia
 * php artisan inventario:integridad             → compara contra la guardada
 *
 * La huella (IntegridadInventario::huella) es un SHA-256 de marca, modelo, descripción,
 * precio, stock, mínimo, en camino y activo de todos los artículos. Si alguien edita
 * un artículo desde la pantalla, la huella cambia: hay que revisar y, si el cambio
 * es correcto, volver a guardar la referencia con --guardar.
 */
#[Signature('inventario:integridad {--guardar : Guarda la huella actual como referencia}')]
#[Description('Verifica que los datos originales de los artículos de inventario no cambiaron')]
class IntegridadInventarioCommand extends Command
{
    /** Archivo con la huella de referencia (dentro de storage/app/private). */
    public const ARCHIVO = 'migracion/integridad-inicial.json';

    public function handle(): int
    {
        $actual = IntegridadInventario::huella();

        if ($this->option('guardar')) {
            Storage::put(self::ARCHIVO, json_encode($actual + ['fecha' => now()->toDateTimeString()], JSON_PRETTY_PRINT));
            $this->info("Huella guardada: {$actual['total']} artículos · {$actual['hash']}");

            return self::SUCCESS;
        }

        if (! Storage::exists(self::ARCHIVO)) {
            $this->error('No hay huella guardada. Ejecutá primero con --guardar.');

            return self::FAILURE;
        }

        $referencia = json_decode(Storage::get(self::ARCHIVO), true);

        if ($referencia['total'] === $actual['total'] && $referencia['hash'] === $actual['hash']) {
            $this->info("OK: {$actual['total']} artículos sin cambios ({$actual['hash']}).");

            return self::SUCCESS;
        }

        $this->error("Los datos cambiaron. Referencia: {$referencia['total']} · {$referencia['hash']} — Actual: {$actual['total']} · {$actual['hash']}");

        return self::FAILURE;
    }
}
