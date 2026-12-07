<?php

namespace App\Support\Simulacion\Motor;

use App\Support\Demo\ModoDemo;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fallos controlados para verificar el motor (etapa R0). SOLO funcionan en los entornos
 * local y testing, y solo si se pidió explícitamente (SIMULACION_FALLO_PRUEBA al iniciar
 * el proceso, o config en los tests). En cualquier otro entorno no hacen nada.
 *
 * - tras_operacion: después de que la operación del ciclo escribió sus registros, lanza
 *   un error. Toda la operación debe deshacerse (ningún movimiento parcial).
 * - alternado: como tras_operacion, pero solo en los ciclos impares.
 * - escritura_real: intenta escribir en la base real. El bloqueo de escrituras debe
 *   impedirlo y detener el motor.
 */
final class FalloPrueba
{
    public static function activo(string $tipo): bool
    {
        return app()->environment(['local', 'testing']) && config('simulacion.fallo_prueba') === $tipo;
    }

    public static function quizas(string $tipo, int $numeroCiclo = 0): void
    {
        // «alternado»: falla en los ciclos impares (para ver que el motor sigue tras un fallo).
        if ($tipo === 'tras_operacion' && self::activo('alternado') && $numeroCiclo % 2 === 1) {
            throw new RuntimeException("Fallo controlado de prueba (alternado, ciclo {$numeroCiclo}).");
        }
        if (! self::activo($tipo)) {
            return;
        }
        if ($tipo === 'escritura_real') {
            // Inocuo aunque el bloqueo fallara: una tabla TEMPORAL solo existe en esta sesión
            // y desaparece al cerrarla; no cambia ningún dato. Pero no es una lectura, así que
            // el bloqueo de escrituras tiene que rechazarla antes de enviarla.
            DB::connection(ModoDemo::conexionReal())->statement('create temporary table r0_prueba_escritura (x int)');
        }

        throw new RuntimeException("Fallo controlado de prueba ({$tipo}).");
    }
}
