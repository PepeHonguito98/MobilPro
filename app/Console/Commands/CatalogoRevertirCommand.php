<?php

namespace App\Console\Commands;

use App\Support\Catalogo\RevertidorImportacion;
use App\Support\Catalogo\VerificadorRespaldo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Deshace una importación del catálogo (php artisan catalogo:revertir N).
 *
 * 1. Siempre muestra primero qué se borraría / conservaría / restauraría.
 * 2. Con --dry-run termina ahí, sin tocar nada.
 * 3. La reversión real exige --confirmar y un --respaldo=RUTA de pg_dump reciente.
 *
 * La lógica está en App\Support\Catalogo\RevertidorImportacion.
 */
#[Signature('catalogo:revertir
    {importacion : Número de importación (catalogo_importaciones.id)}
    {--dry-run : Mostrar qué se borraría sin tocar la base}
    {--confirmar : Necesario para la reversión real}
    {--respaldo= : Archivo pg_dump (-Fc) hecho justo antes}')]
#[Description('Revierte una importación del catálogo (solo lo que ella creó)')]
class CatalogoRevertirCommand extends Command
{
    public function handle(RevertidorImportacion $revertidor, VerificadorRespaldo $verificador): int
    {
        // Calcular qué haría (solo lectura). Falla si la importación no existe o ya se revirtió.
        try {
            $plan = $revertidor->planificar((int) $this->argument('importacion'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Concepto', 'Cantidad'], [
            ['códigos a borrar', count($plan['codigos_borrar'])],
            ['dispositivos a borrar', count($plan['dispositivos_borrar'])],
            ['dispositivos que se conservan', count($plan['dispositivos_conservar'])],
            ['marcas a borrar', count($plan['marcas_borrar'])],
            ['dispositivos a restaurar', count($plan['restaurar'])],
        ]);
        foreach ($plan['dispositivos_conservar'] as [$id, $modelo, $motivo]) {
            $this->warn("Se conserva #{$id} {$modelo}: {$motivo}");
        }

        if ($this->option('dry-run')) {
            $this->line('Simulación — no se modificó nada.');

            return self::SUCCESS;
        }
        if (! $this->option('confirmar')) {
            $this->error('La reversión real requiere --confirmar.');

            return self::FAILURE;
        }
        if (($problemas = $verificador->verificar($this->option('respaldo'))) !== []) {
            array_map(fn ($p) => $this->error($p), $problemas);

            return self::FAILURE;
        }

        $revertidor->ejecutar($plan);
        $this->info("Importación #{$plan['importacion_id']} revertida.");

        return self::SUCCESS;
    }
}
