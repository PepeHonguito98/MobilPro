<?php

namespace App\Console\Commands;

use App\Support\Demo\ModoDemo;
use App\Support\Ordenes\Tecnicos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Asignaciones de técnicos inválidas (etapa 17A): órdenes cuyo técnico hoy no puede recibir
 * órdenes (no tiene el rol Técnico o su cuenta está desactivada). SOLO informa: no cambia
 * nada. La reasignación la decide una persona desde la ficha de la orden.
 *
 * --demo: revisa la base de demostración (por defecto, la real).
 */
#[Signature('ordenes:tecnicos {--demo : Revisar la base de demostración}')]
#[Description('Informa órdenes asignadas a usuarios que no son técnicos activos (no modifica nada).')]
class TecnicosOrdenesCommand extends Command
{
    public function handle(): int
    {
        $invalidas = $this->option('demo') ? ModoDemo::usar(fn () => Tecnicos::asignacionesInvalidas()) : Tecnicos::asignacionesInvalidas();
        $this->line('Base: '.($this->option('demo') ? 'demostración' : 'real').' · solo lectura');
        if ($invalidas === []) {
            $this->info('No hay órdenes asignadas a usuarios que no sean técnicos activos.');

            return self::SUCCESS;
        }
        $this->warn(count($invalidas).' órdenes con asignación inválida (no se modificaron):');
        $this->table(['Orden', 'Número', 'Estado', 'Asignada a', 'Motivo'], array_map(
            fn ($o) => [$o['id'], $o['numero'], $o['estado'], $o['tecnico'] ?? "#{$o['tecnico_id']}", $o['motivo']], $invalidas,
        ));

        return self::SUCCESS;
    }
}
