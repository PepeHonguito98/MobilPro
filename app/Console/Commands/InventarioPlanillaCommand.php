<?php

namespace App\Console\Commands;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Inventario\Planilla\GoogleSheets;
use App\Support\Inventario\Planilla\LanzadorPlanilla;
use App\Support\Inventario\Planilla\ListaClientes;
use App\Support\Inventario\Planilla\Sincronizador;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Planillas de Google para clientes (disponibilidad y precio). Sin opciones envía las listas una vez; con --seguir queda en
 * marcha y las reenvía cada vez que cambian, hasta que se apaga desde Inventario.
 */
#[Signature('inventario:planilla
    {--seguir : Queda en marcha y actualiza las planillas cuando cambia el inventario}
    {--desde-panel : Lo inició el botón de Inventario}
    {--dry-run : Muestra qué enviaría, sin conectarse a Google}
    {--filas=10 : Con --dry-run, filas de muestra por hoja}')]
#[Description('Actualiza las planillas de Google con la disponibilidad y los precios para clientes')]
class InventarioPlanillaCommand extends Command
{
    private const SEGUNDOS = 5;

    public function handle(Sincronizador $sincronizador): int
    {
        if ($this->option('dry-run')) {
            return $this->simular();
        }
        if (! $this->option('seguir')) {
            return $this->unaVez($sincronizador);
        }

        $candado = fopen(LanzadorPlanilla::candado(), 'c');
        if ($candado === false || ! flock($candado, LOCK_EX | LOCK_NB)) {
            $this->warn('La actualización automática ya está en marcha: no se hizo nada.');

            return self::FAILURE;
        }
        try {
            return $this->seguir($sincronizador);
        } finally {
            rescue(fn () => Sincronizador::detenida(), report: false);
            fclose($candado);
        }
    }

    private function unaVez(Sincronizador $sincronizador): int
    {
        try {
            $r = $sincronizador->enviar(forzar: true);
        } catch (Throwable $e) {
            $this->fallo($e);

            return self::FAILURE;
        }
        $this->informar($r);

        return $r['errores'] === [] ? self::SUCCESS : self::FAILURE;
    }

    private function seguir(Sincronizador $sincronizador): int
    {
        if (! $this->option('desde-panel')) {
            Sincronizador::marcarEncendida(); // así el panel la muestra encendida y la puede apagar
        }
        $this->info('Actualizando las planillas cada vez que cambia el inventario. Se apaga desde Inventario › Planillas (si solo cerrás esta ventana, vuelve a arrancar al abrir Inventario).');
        $forzar = true;
        $ultimo = null;
        while (true) {
            try {
                if (! Sincronizador::encendida()) {
                    $this->info('Actualización automática apagada.');

                    return self::SUCCESS;
                }
                Sincronizador::latir();
                $this->informar($sincronizador->enviar($forzar));
                $forzar = false;
                $ultimo = null;
            } catch (Throwable $e) {
                // Por ejemplo, la base sin conexión: se sigue intentando, sin repetir el mismo aviso.
                if ($ultimo !== $e->getMessage()) {
                    $this->fallo($e);
                    $ultimo = $e->getMessage();
                }
            }
            sleep(self::SEGUNDOS);
        }
    }

    /** @param  array{enviados: list<string>, errores: array<string, string>}  $r */
    private function informar(array $r): void
    {
        $hora = now(CuentaCorriente::ZONA)->format('H:i:s');
        foreach ($r['enviados'] as $d) {
            $this->line("{$hora} ".GoogleSheets::DOCUMENTOS[$d]['nombre'].': planilla actualizada.');
        }
        foreach ($r['errores'] as $d => $mensaje) {
            $this->error("{$hora} ".GoogleSheets::DOCUMENTOS[$d]['nombre'].": {$mensaje}");
        }
    }

    /** Un error inesperado va además al registro. */
    private function fallo(Throwable $e): void
    {
        if ($e::class !== RuntimeException::class) {
            rescue(fn () => report($e), report: false);
        }
        $this->error($e->getMessage());
    }

    private function simular(): int
    {
        foreach (ListaClientes::documentos() as $documento => $hojas) {
            $this->newLine();
            $this->info('== Documento de '.mb_strtolower(GoogleSheets::DOCUMENTOS[$documento]['nombre'])
                .(GoogleSheets::planillaId($documento) === null ? ' (sin configurar)' : ''));
            foreach ($hojas as $nombre => $hoja) {
                $filas = array_merge(...array_column($hoja['grupos'], 'filas'));
                $cuenta = array_count_values(array_column($filas, 2));
                $this->info("{$nombre}: ".count($filas).' productos · '.collect($cuenta)->map(fn ($n, $k) => "{$k}: {$n}")->implode(' · ')
                    .' · sin precio: '.count(array_filter($filas, fn (array $f) => $f[1] === null)));
                $this->line('Marcas: '.implode(', ', array_filter(array_column($hoja['grupos'], 'marca'))));
                $this->table(['Detalle', 'Precio', 'Disponibilidad'], array_map(
                    fn (array $f) => [$f[0], $f[1] ?? ListaClientes::CONSULTAR, $f[2]],
                    array_slice($filas, 0, max(0, (int) $this->option('filas'))),
                ));
            }
        }
        $this->info('Simulación: no se envió nada.');

        return self::SUCCESS;
    }
}
