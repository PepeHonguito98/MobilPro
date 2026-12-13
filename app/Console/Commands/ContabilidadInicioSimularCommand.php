<?php

namespace App\Console\Commands;

use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Etapa0Contable;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Plan maestro económico, etapa 0: simula cuánto quedaría «no contabilizado» si la contabilidad
 * empezara en una fecha. SOLO LECTURA: no fija el inicio, no crea asientos ni toca datos.
 * Fijar el inicio y cargar los saldos iniciales es el hito de puesta en marcha (con autorización).
 */
#[Signature('contabilidad:inicio-simular {fecha : Fecha de inicio (AAAA-MM-DD)} {--demo : Usa la base de demostración en lugar de la real}')]
#[Description('Simula qué quedaría sin contabilizar con una fecha de inicio (solo lectura)')]
class ContabilidadInicioSimularCommand extends Command
{
    public function handle(): int
    {
        $fecha = (string) $this->argument('fecha');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4))) {
            $this->error('La fecha no es válida: usá AAAA-MM-DD.');

            return self::FAILURE;
        }
        if ($this->option('demo')) {
            if (! ModoDemo::disponible()) {
                $this->error('La base de demostración no está disponible.');

                return self::FAILURE;
            }

            return ModoDemo::usar(fn () => $this->simular($fecha));
        }

        return $this->simular($fecha);
    }

    private function simular(string $fecha): int
    {
        $this->info('Base: '.DB::connection()->getDatabaseName().' (solo lectura)');
        if (! Etapa0Contable::migrada()) {
            $this->warn('Esta base todavía no tiene la actualización de la etapa 0: la simulación es igualmente válida, pero el inicio no se puede fijar hasta migrarla.');
        }
        $actual = Contabilidad::fechaInicio();
        $this->line('Inicio actual: '.($actual ?? 'sin fijar'));
        $i = Contabilidad::impactoDeInicio($fecha);
        $this->table(['Quedaría sin contabilizar (anterior al '.$fecha.')', 'Cantidad'], [
            ['Asientos ya generados (se conservan, no figuran en libros)', $i['asientos']],
            ['Ventas', $i['ventas']],
            ['Entregas de órdenes', $i['entregas']],
            ['Movimientos de caja', $i['caja']],
            ['Movimientos manuales de cuenta corriente', $i['cuenta_corriente']],
        ]);
        $i['periodos_cerrados'] === [] ? $this->line('Períodos cerrados anteriores: ninguno') : $this->warn('Períodos cerrados anteriores: '.implode(', ', $i['periodos_cerrados']));
        $this->line('Los registros no se borran: quedan en sus tablas y en los informes operativos.');

        return self::SUCCESS;
    }
}
