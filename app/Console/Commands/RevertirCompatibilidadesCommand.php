<?php

namespace App\Console\Commands;

use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\MigradorCompatibilidades;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Deshace un lote de inventario:migrar-compatibilidades:
 * - quita las relaciones que creó ese lote (las cargadas a mano después no se tocan);
 * - devuelve marca_id / calidad / marco / color a los valores anteriores;
 * - borra los dispositivos y marcas que creó, solo si ya no los usa nadie;
 * - recalcula `activo` de los dispositivos afectados (regla automática).
 * No toca precio, stock, descripción, proveedores ni costos (se verifica la huella).
 */
#[Signature('inventario:revertir-compatibilidades {lote : Id de compatibilidad_lotes} {--confirmar : Revertir de verdad}')]
#[Description('Deshace un lote de compatibilidades aplicado por inventario:migrar-compatibilidades')]
class RevertirCompatibilidadesCommand extends Command
{
    public function handle(): int
    {
        $lote = (int) $this->argument('lote');
        $relaciones = DB::table('articulo_dispositivo')->where('lote_id', $lote)->count();
        $this->line("El lote {$lote} tiene {$relaciones} relaciones.");
        if (! $this->option('confirmar')) {
            $this->line('Simulación — agregá --confirmar para revertir.');

            return self::SUCCESS;
        }

        $huella = IntegridadInventario::huella();
        try {
            $r = DB::transaction(function () use ($lote, $huella) {
                $r = MigradorCompatibilidades::revertir($lote);
                if (IntegridadInventario::huella() !== $huella) {
                    throw new RuntimeException('La huella del inventario cambió.');
                }

                return $r;
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage().' — no se revirtió nada.');

            return self::FAILURE;
        }

        $this->info("Revertido: {$r['relaciones']} relaciones, {$r['articulos']} artículos, "
            ."{$r['dispositivos']} dispositivos y {$r['marcas']} marcas creados por el lote.");

        return self::SUCCESS;
    }
}
