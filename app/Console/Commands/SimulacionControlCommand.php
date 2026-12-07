<?php

namespace App\Console\Commands;

use App\Models\SimulacionMotor;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Motor\AislamientoViolado;
use App\Support\Simulacion\Motor\CandadoMotor;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\SupervisorMotor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Etapa R0: consultar y controlar el motor desde la consola (sin navegador).
 *
 *   estado     muestra el estado real (contrastado con el proceso y el latido)
 *   pausar     el motor deja de ejecutar ciclos pero conserva todo
 *   reanudar   continúa desde donde estaba
 *   detener    el proceso termina su ciclo y se cierra (los datos quedan)
 *   recuperar  motor COLGADO (vivo, sin latido): libera su bloqueo para poder iniciar otro
 *
 * Siempre sobre la base demo verificada; nunca la real.
 */
#[Signature('simulacion:control {accion : estado|pausar|reanudar|detener|recuperar} {--confirmar : Necesario para recuperar}')]
#[Description('Consulta o controla el motor de simulación (estado, pausar, reanudar, detener, recuperar)')]
class SimulacionControlCommand extends Command
{
    public function handle(): int
    {
        $accion = (string) $this->argument('accion');
        if (! in_array($accion, ['estado', 'pausar', 'reanudar', 'detener', 'recuperar'], true)) {
            $this->error('Acción no válida. Usá: estado, pausar, reanudar, detener o recuperar.');

            return self::INVALID;
        }
        if (! ModoDemo::disponible()) {
            $this->error('La base de demostración no está disponible.');

            return self::FAILURE;
        }

        return ModoDemo::usar(function () use ($accion) {
            try {
                GuardiaAislamiento::verificar();
            } catch (AislamientoViolado $e) {
                $this->error('Aislamiento no verificado: '.$e->getMessage());

                return self::FAILURE;
            }
            try {
                match ($accion) {
                    'pausar' => ControlMotor::pausar(),
                    'reanudar' => $this->line(ControlMotor::reanudar(lanzar: false)['mensaje']),
                    'detener' => ControlMotor::detener(motivo: 'Detenido desde la consola'),
                    'recuperar' => $this->recuperar(),
                    default => null,
                };
            } catch (ValidationException $e) {
                $this->error(collect($e->errors())->flatten()->first());

                return self::FAILURE;
            }
            $this->mostrarEstado();

            return self::SUCCESS;
        });
    }

    private function recuperar(): void
    {
        $m = SimulacionMotor::actual();
        $d = SupervisorMotor::diagnostico();
        if ($d['proceso_activo'] !== true) {
            $this->info('No hay ningún proceso con el bloqueo: no hace falta recuperar. Podés iniciar el motor.');
            if (in_array($m->estado, SimulacionMotor::ACTIVOS, true) || $m->estado === 'iniciando') {
                ControlMotor::detener(motivo: 'Marcado como detenido al recuperar (el proceso ya no existía)');
            }

            return;
        }
        if ($d['salud'] !== 'sin_respuesta') {
            throw ValidationException::withMessages(['accion' => "El motor responde (salud: {$d['salud_texto']}). No se libera el bloqueo de un proceso activo; usá «detener»."]);
        }
        if (! $this->option('confirmar')) {
            throw ValidationException::withMessages(['accion' => "El motor (PID {$m->pid}) no late hace {$d['latido_hace_s']} s. Para liberar su bloqueo: php artisan simulacion:control recuperar --confirmar"]);
        }
        $ok = CandadoMotor::terminarTitular();
        $this->warn($ok ? "Se cerró la sesión de base de datos del motor colgado (PID {$m->pid}); el bloqueo quedó libre. Si el proceso sigue existiendo, al detectar la pérdida se detiene solo (o: Stop-Process -Id {$m->pid})."
            : 'No se pudo cerrar la sesión del motor colgado.');
        if ($ok) {
            ControlMotor::detener(motivo: 'Recuperado: el motor no respondía');
        }
    }

    private function mostrarEstado(): void
    {
        $d = SupervisorMotor::diagnostico();
        $m = SimulacionMotor::actual();
        $this->table(['Dato', 'Valor'], [
            ['Base demo', GuardiaAislamiento::descripcion()],
            ['Estado guardado', $d['estado']],
            ['Salud (real)', $d['salud_texto']],
            ['Proceso activo', $d['proceso_activo'] === null ? 'no se puede saber' : ($d['proceso_activo'] ? 'sí' : 'no')],
            ['PID / equipo', $m->pid ? "{$m->pid} / {$m->host}" : '—'],
            ['Versión', $d['version'] ?? '—'],
            ['Intervalo', $d['intervalo_ms'].' ms'],
            ['Último latido', $d['latido'] ? "{$d['latido']} (hace {$d['latido_hace_s']} s)" : '—'],
            ['Último ciclo', $d['ultimo_ciclo'] ? "#{$d['ultimo_ciclo']['numero']} {$d['ultimo_ciclo']['resultado']} ({$d['ultimo_ciclo']['fecha']})" : '—'],
            ['Ciclos / exitosas / fallidas / sin operación', "{$d['ciclos']} / {$d['exitosas']} / {$d['fallidas']} / {$d['sin_operacion']}"],
            ['Memoria del proceso', $d['memoria_mb'] !== null ? $d['memoria_mb'].' MB' : '—'],
            ['Último error', $d['ultimo_error'] ? mb_substr($d['ultimo_error'], 0, 160) : '—'],
            ['Motivo de la última detención', $d['motivo_detencion'] ?? '—'],
        ]);
        if ($d['aviso']) {
            $this->warn($d['aviso']);
        }
    }
}
