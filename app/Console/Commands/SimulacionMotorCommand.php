<?php

namespace App\Console\Commands;

use App\Support\Simulacion\Motor\Motor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Etapa R0: el motor de simulación como proceso de servidor. Queda corriendo mientras la
 * simulación esté activa (aunque nadie mire el panel) y termina al detenerla.
 *
 * Trabaja SOLO sobre la conexión «demo» y verifica la base efectiva antes de cada ciclo.
 * Un solo motor por base demo: si ya hay uno, informa quién lo tiene y no opera.
 *
 * Códigos de salida: 0 normal, 1 error, 2 ya hay otro motor, 3 no disponible,
 * 4 aislamiento no verificado, 5 se perdió el bloqueo.
 */
#[Signature('simulacion:motor
    {--intervalo= : Milisegundos entre ciclos (si no, el configurado en el panel)}
    {--ciclos=0 : Detenerse después de N ciclos (0 = sin límite; útil para pruebas)}
    {--desde-panel : Uso interno: lo lanzó el panel y solo arranca si el pedido sigue vigente}')]
#[Description('Ejecuta el motor de simulación en la base de demostración (nunca la real)')]
class SimulacionMotorCommand extends Command
{
    public function handle(): int
    {
        $intervalo = $this->option('intervalo');
        if ($intervalo !== null) {
            $intervalo = (int) $intervalo;
            if ($intervalo < (int) config('simulacion.intervalo_minimo_ms') || $intervalo > (int) config('simulacion.intervalo_maximo_ms')) {
                $this->error('Intervalo fuera de rango ('.config('simulacion.intervalo_minimo_ms').'–'.config('simulacion.intervalo_maximo_ms').' ms).');

                return self::INVALID;
            }
        }

        $desdePanel = (bool) $this->option('desde-panel');
        $motor = new Motor(function (string $nivel, string $mensaje) use ($desdePanel) {
            // Lanzado desde el panel, la consola es un archivo: solo avisos y errores (el
            // detalle de cada ciclo ya queda en storage/logs/simulacion-motor-*.log).
            if ($desdePanel && $nivel === 'info') {
                return;
            }
            $linea = '['.now()->format('H:i:s').'] '.$mensaje;
            match ($nivel) {
                'error' => $this->error($linea),
                'warn' => $this->warn($linea),
                default => $this->line($linea),
            };
        }, max(0, (int) $this->option('ciclos')), $intervalo, $desdePanel);

        return $motor->correr();
    }
}
