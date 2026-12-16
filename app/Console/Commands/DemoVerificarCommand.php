<?php

namespace App\Console\Commands;

use App\Support\Demo\ComparacionDemo;
use App\Support\Demo\ModoDemo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Muestra lo que hay en la base demo y, al lado, la base real. Termina con error si la demo quedó desactualizada. */
#[Signature('demo:verificar')]
#[Description('Compara cantidades de la base demo con la base real')]
class DemoVerificarCommand extends Command
{
    private const TABLAS = ['clientes', 'cliente_movimientos', 'ordenes_reparacion', 'ventas', 'inventario_movimientos', 'articulos_inventario',
        'articulo_dispositivo', 'dispositivos', 'equipos_venta', 'marcas', 'proveedores', 'simulacion_eventos'];

    public function handle(): int
    {
        if (! ModoDemo::disponible()) {
            $this->error('La base demo no está preparada: ejecutá php artisan demo:preparar.');

            return self::FAILURE;
        }
        $real = DB::connection(ModoDemo::conexionReal());
        $demo = DB::connection(ModoDemo::CONEXION);
        $filas = [];
        foreach (self::TABLAS as $t) {
            $filas[] = [$t, $real->table($t)->count(), $demo->table($t)->count()];
        }
        $filas[] = ['stock total de módulos', (int) $real->table('articulos_inventario')->sum('stock'), (int) $demo->table('articulos_inventario')->sum('stock')];
        $this->table(['Tabla', 'Base real', 'Base demo'], $filas);
        $this->line('Datos demo registrados: '.$demo->table('datos_demo')->selectRaw('tipo, COUNT(*) AS n')->groupBy('tipo')->pluck('n', 'tipo')->map(fn ($n, $t) => "{$t}={$n}")->implode(', '));

        return $this->informarDiferencias() ? self::FAILURE : self::SUCCESS;
    }

    /** Lo que hace que la demo funcione distinto de la real. Devuelve si encontró algo. */
    private function informarDiferencias(): bool
    {
        $avisos = array_filter([
            'Migraciones sin aplicar en la demo' => ComparacionDemo::migracionesPendientes(),
            'Tablas o columnas que faltan en la demo' => ComparacionDemo::estructuraFaltante(),
            'Datos de referencia de la real que faltan en la demo' => collect(ComparacionDemo::referenciasFaltantes())->map(fn (int $n, string $t) => "{$t}: {$n}")->values()->all(),
            'Tablas sin clasificar (ver ComparacionDemo::PROPIAS)' => ComparacionDemo::sinClasificar(),
        ]);
        if ($avisos === []) {
            $this->info('La demo está al día con la base real.');

            return false;
        }
        foreach ($avisos as $titulo => $detalle) {
            $this->error($titulo.':');
            foreach ($detalle as $d) {
                $this->line("  {$d}");
            }
        }
        $this->line('Para ponerla al día (borra lo cargado en la demo): php artisan demo:preparar --reiniciar, después demo:cargar y contabilidad:sincronizar --demo.');

        return true;
    }
}
