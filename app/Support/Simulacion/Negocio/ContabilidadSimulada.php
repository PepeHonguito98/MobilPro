<?php

namespace App\Support\Simulacion\Negocio;

use App\Support\Demo\ModoDemo;
use App\Support\Finanzas\Contabilidad;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * S1 — Asientos contables dentro de la corrida.
 *
 * El motor no escribe asientos a mano: usa la MISMA sincronización de Contabilidad que el
 * botón «Sincronizar» y la tarea programada (Contabilidad::sincronizar), sobre la base demo.
 * Cada asiento sale de su operación de origen (venta, entrega, caja, gasto, compra a
 * proveedor…) con la fecha de esa operación, que ya es la virtual. La clave de origen es
 * única: sincronizar varias veces (cada cierre de jornada, al cerrar la corrida, a mano)
 * no duplica nada.
 *
 * La tarea programada `contabilidad:sincronizar` corre sin --demo (solo la base real): por
 * eso la corrida sincroniza su propia contabilidad al cierre de cada jornada virtual.
 */
final class ContabilidadSimulada
{
    /** @return array{creados: int, en_periodo_cerrado: int} */
    public static function sincronizar(?int $corridaId, CarbonInterface $instante, string $motivo): array
    {
        GuardiaAislamiento::verificar();
        $t = CarbonImmutable::instance($instante)->utc();

        return ModoDemo::usar(function () use ($corridaId, $t, $motivo) {
            // Los ids de las cuentas se guardan en memoria por clave: en la demo pueden ser otros que en la real.
            Contabilidad::olvidarCuentas();
            try {
                $r = BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(
                    fn () => RelojNegocio::congelar($t, fn () => Contabilidad::sincronizar(null))));
            } catch (UniqueConstraintViolationException) {
                // Otro proceso (el botón de Contabilidad) creó el mismo asiento a la vez: queda uno solo.
                $r = ['creados' => 0, 'en_periodo_cerrado' => 0];
            } finally {
                Contabilidad::olvidarCuentas();
            }
            if ($r['creados'] > 0 || $r['en_periodo_cerrado'] > 0) {
                DB::connection(ModoDemo::CONEXION)->transaction(fn () => RegistroEventos::sistema(
                    'Contabilidad al día',
                    $r['creados'].' asiento(s) automático(s) generados'.($r['en_periodo_cerrado'] ? " · {$r['en_periodo_cerrado']} en período cerrado" : '').' ('.$motivo.')',
                    'operacion', 'contabilidad.sincronizada', $t, null, $corridaId));
            }

            return $r;
        });
    }

    /** ¿Hay que sincronizar en este tramo? Al cerrar la jornada o al pasar la medianoche virtual. */
    public static function corresponde(CarbonImmutable $desde, CarbonImmutable $hasta, ?CarbonImmutable $cierre, string $zona): bool
    {
        return $cierre !== null || $desde->setTimezone($zona)->format('Y-m-d') !== $hasta->setTimezone($zona)->format('Y-m-d');
    }
}
