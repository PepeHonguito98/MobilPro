<?php

namespace App\Console\Commands;

use App\Support\Demo\ModoDemo;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 21.5: genera los asientos automáticos que falten, de forma controlada e
 * idempotente (los ya generados no se repiten; los de períodos cerrados se informan).
 * Sin --demo trabaja sobre la base real; con --demo, solo sobre mobilpro_demo.
 */
#[Signature('contabilidad:sincronizar {--demo : Sincroniza la base de demostración en lugar de la real}')]
#[Description('Genera los asientos automáticos pendientes (idempotente)')]
class ContabilidadSincronizarCommand extends Command
{
    public function handle(): int
    {
        if ($this->option('demo')) {
            if (! ModoDemo::disponible()) {
                $this->error('La base de demostración no está disponible.');

                return self::FAILURE;
            }

            return ModoDemo::usar(fn () => $this->sincronizar());
        }

        return $this->sincronizar();
    }

    private function sincronizar(): int
    {
        $base = DB::connection()->getDatabaseName();
        $antes = Contabilidad::pendientesDeSincronizar();
        try {
            $r = Contabilidad::sincronizarConCandado();
        } catch (\Throwable $e) {
            report($e);
            $this->error("Base {$base}: la sincronización falló ({$e->getMessage()}). Queda a la vista en Contabilidad; los asientos creados antes del error se conservan.");

            return self::FAILURE;
        }
        if ($r === null) {
            $this->warn("Otra sincronización de {$base} está en curso: no se hizo nada.");

            return self::SUCCESS;
        }
        $this->info("Base {$base}: {$antes} operaciones pendientes, {$r['creados']} asientos creados, {$r['en_periodo_cerrado']} en períodos cerrados.");

        return self::SUCCESS;
    }
}
