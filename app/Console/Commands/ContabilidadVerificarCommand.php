<?php

namespace App\Console\Commands;

use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Finanzas\Conciliacion;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 21.9: revisión de los asientos de una base, SOLO LECTURA (no crea, corrige ni
 * borra nada). Informa:
 *
 * - asientos por tipo y por origen (venta, entrega, caja, proveedor…);
 * - asientos que no balancean (debe ≠ haber) o con menos de dos líneas;
 * - asientos automáticos cuyo origen ya no existe;
 * - reversiones sin asiento original o asientos revertidos más de una vez;
 * - operaciones pendientes de asentar y la conciliación con las cuentas corrientes.
 *
 * Devuelve error si hay inconsistencias (no por lo pendiente ni por diferencias explicadas).
 */
#[Signature('contabilidad:verificar {--demo : Revisa la base de demostración en lugar de la real}')]
#[Description('Revisa la integridad de los asientos y concilia cuentas corrientes (solo lectura)')]
class ContabilidadVerificarCommand extends Command
{
    /** origen_clave (prefijo) => [tabla, columna] de la operación que lo originó. */
    private const ORIGENES = [
        'venta' => ['ventas', 'id'], 'cmv_venta' => ['ventas', 'id'], 'venta_anulada' => ['ventas', 'id'], 'cmv_anulada' => ['ventas', 'id'],
        'venta_devolucion' => ['venta_devoluciones', 'id'], 'cmv_devolucion' => ['venta_devoluciones', 'id'], 'cmv_devolucion_detalle' => ['venta_devolucion_detalles', 'id'], 'correccion_cmv_devolucion_detalle' => ['venta_devolucion_detalles', 'id'],
        'venta_devolucion_anulada' => ['venta_devoluciones', 'id'], 'cmv_devolucion_anulada' => ['venta_devoluciones', 'id'],
        'cmv_devolucion_detalle_anulada' => ['venta_devolucion_detalles', 'id'], 'correccion_cmv_devolucion_detalle_anulada' => ['venta_devolucion_detalles', 'id'],
        'entrega' => ['orden_entregas', 'id'], 'cmv_orden' => ['orden_entregas', 'id'],
        'proveedor' => ['proveedor_movimientos', 'id'], 'caja' => ['caja_movimientos', 'id'], 'caja_dif' => ['caja_movimientos', 'id'],
        'transferencia' => ['caja_movimientos', 'operacion'], 'transferencia_rev' => ['caja_movimientos', 'operacion'],
        'acreditacion' => ['caja_movimientos', 'operacion'], 'acreditacion_rev' => ['caja_movimientos', 'operacion'],
        'cc_manual' => ['cliente_movimientos', 'id'],
        'rendicion' => ['retiro_rendiciones', 'id'],
        'avatar_venta' => ['ventas', 'id'], 'avatar_venta_anulada' => ['ventas', 'id'],
        'avatar_orden' => ['ordenes_reparacion', 'id'], 'avatar_orden_anulada' => ['ordenes_reparacion', 'id'],
    ];

    public function handle(): int
    {
        if ($this->option('demo')) {
            if (! ModoDemo::disponible()) {
                $this->error('La base de demostración no está disponible.');

                return self::FAILURE;
            }

            return ModoDemo::usar(fn () => $this->verificar());
        }

        return $this->verificar();
    }

    private function verificar(): int
    {
        $base = DB::connection()->getDatabaseName();
        $this->info("Base: {$base} (solo lectura)");
        $problemas = 0;

        $total = DB::table('asientos')->count();
        $this->line("Asientos: {$total}");
        $this->table(['Tipo', 'Cantidad'], DB::table('asientos')->selectRaw('tipo, COUNT(*) as n')->groupBy('tipo')->orderBy('tipo')->get()
            ->map(fn ($r) => [$r->tipo, $r->n])->all());

        $porOrigen = [];
        foreach (DB::table('asientos')->pluck('origen_clave') as $clave) {
            $pref = $clave === null ? '(manual)' : explode(':', $clave, 2)[0];
            $porOrigen[$pref] = ($porOrigen[$pref] ?? 0) + 1;
        }
        ksort($porOrigen);
        $this->table(['Origen', 'Asientos'], collect($porOrigen)->map(fn ($n, $p) => [$p, $n])->values()->all());

        // Balance de cada asiento y reversiones (controles compartidos con las pruebas).
        $problemas += $this->control(Invariantes::balance());
        $problemas += $this->control(Invariantes::reversiones());
        // Origen inexistente.
        $huerfanos = [];
        foreach (DB::table('asientos')->whereNotNull('origen_clave')->get(['id', 'numero', 'origen_clave']) as $a) {
            [$pref, $id] = array_pad(explode(':', $a->origen_clave, 2), 2, null);
            if ($pref === 'cierre_ejercicio') {
                continue; // lleva la fecha del cierre, no una operación
            }
            if (! isset(self::ORIGENES[$pref])) {
                $huerfanos[] = "N.º {$a->numero} ({$a->origen_clave}: origen desconocido)";

                continue;
            }
            [$tabla, $col] = self::ORIGENES[$pref];
            if (str_starts_with($pref, 'avatar_')) {
                $id = explode(':', (string) $id)[0]; // «{id}:{azar}»
            }
            if (! DB::table($tabla)->where($col, $id)->exists()) {
                $huerfanos[] = "N.º {$a->numero} ({$a->origen_clave})";
            }
        }
        $problemas += $this->informar('Asientos automáticos sin su operación de origen', count($huerfanos), array_slice($huerfanos, 0, 10));

        $pendientes = Contabilidad::pendientesDeSincronizar();
        $this->line("Operaciones pendientes de asentar: {$pendientes}".($pendientes > 0 ? ' (se resuelven con contabilidad:sincronizar; no es un error)' : ''));

        $inicio = Contabilidad::fechaInicio();
        $this->line('Inicio de la contabilidad: '.($inicio ?? 'sin fijar (se contabiliza todo lo registrado)'));
        if ($inicio !== null) {
            $antes = DB::table('asientos')->where('fecha', '<', $inicio)->count();
            $this->line("Asientos anteriores al inicio (no figuran en los libros): {$antes}");
        }
        $this->line('');
        $problemas += $this->control(Invariantes::caja());
        $problemas += $this->control(Invariantes::proveedores());
        $c = Conciliacion::clientes();
        $this->line('');
        $this->line('Conciliación de cuentas corrientes con «Clientes»: CC '.Dinero::formatear($c['cuenta_corriente']).' · contable '
            .Dinero::formatear($c['contable']).' · diferencia '.Dinero::formatear($c['diferencia']));
        $filas = [];
        foreach ($c['conceptos'] as $k) {
            $filas[] = [$k['nombre'], Dinero::formatear($k['cuenta_corriente']), Dinero::formatear($k['contable']), Dinero::formatear($k['diferencia']), '', ''];
            foreach ($k['explicaciones'] as $e) {
                $filas[] = ['', '', '', '', mb_strimwidth($e['texto'], 0, 70, '…')." ({$e['cantidad']})", Dinero::formatear($e['importe'])];
            }
            if (Dinero::comparar($k['sin_explicar'], '0') !== 0) {
                $filas[] = ['', '', '', '', 'SIN EXPLICAR', Dinero::formatear($k['sin_explicar'])];
            }
        }
        $this->table(['Concepto', 'Cuentas corrientes', 'Contabilidad', 'Diferencia', 'Explicación', 'Importe'], $filas);
        $problemas += $this->informar('Diferencia sin explicar en la conciliación', Dinero::comparar($c['sin_explicar'], '0') !== 0 ? 1 : 0,
            Dinero::comparar($c['sin_explicar'], '0') !== 0 ? [Dinero::formatear($c['sin_explicar'])] : []);

        $problemas === 0 ? $this->info('Sin inconsistencias.') : $this->error("Inconsistencias encontradas: {$problemas}.");

        return $problemas === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param  array{titulo: string, estado: string, detalle: string, ejemplos: list<string>}  $c */
    private function control(array $c): int
    {
        if ($c['estado'] === 'ok') {
            $this->line("✓ {$c['titulo']}: {$c['detalle']}");

            return 0;
        }
        if ($c['estado'] === 'omitida') {
            $this->line("- {$c['titulo']}: {$c['detalle']}");

            return 0;
        }
        $this->warn("✗ {$c['titulo']}: {$c['detalle']}".($c['ejemplos'] ? ' — '.implode('; ', $c['ejemplos']) : ''));

        return 1;
    }

    private function informar(string $titulo, int $cantidad, array $ejemplos): int
    {
        if ($cantidad === 0) {
            $this->line("✓ {$titulo}: ninguno");

            return 0;
        }
        $this->warn("✗ {$titulo}: {$cantidad}".($ejemplos ? ' — '.implode(', ', $ejemplos) : ''));

        return 1;
    }
}
