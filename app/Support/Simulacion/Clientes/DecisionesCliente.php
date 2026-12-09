<?php

namespace App\Support\Simulacion\Clientes;

use App\Models\SimulacionClienteVirtual;
use App\Support\Demo\GeneradorDemo;

/**
 * Cómo decide un cliente virtual (etapa R6). Solo calcula: no escribe nada.
 *
 * Cada decisión combina sus rasgos (presupuesto, sensibilidad al precio y a la espera,
 * urgencia, exigencia, fidelidad, satisfacción), lo que vivió (espera, atención, errores,
 * demoras, resultado de la reparación) y las condiciones del negocio (factores de los
 * escenarios: poder adquisitivo, competencia, promociones…). Las tiradas usan un azar con
 * semilla fija por corrida, cliente y momento: la misma corrida decide lo mismo.
 */
final class DecisionesCliente
{
    /** Lo que rinde su presupuesto con el poder adquisitivo vigente. */
    public static function presupuesto(SimulacionClienteVirtual $c, array $f): float
    {
        return max(1.0, (float) $c->presupuesto * $f['poder_adquisitivo']);
    }

    public static function sensibilidad(SimulacionClienteVirtual $c, array $f): float
    {
        return max(1.0, min(7.0, $c->sensibilidad_precio + $f['sensibilidad_precio']));
    }

    /** Minutos que tolera esperar en el local antes de irse. */
    public static function paciencia(SimulacionClienteVirtual $c): int
    {
        return max(3, (int) round($c->paciencia_min * (1.3 - 0.1 * $c->sensibilidad_espera) * (1 + $c->fidelidad / 250)));
    }

    /** ¿Viene a comprar (venta) o a reparar (recepcion)? Según su interés y las preferencias del mercado. */
    public static function motivo(SimulacionClienteVirtual $c, array $f, GeneradorDemo $azar): string
    {
        $base = match ($c->preferencia('interes', 'ambos')) {
            'compra' => 15,
            'reparacion' => 85,
            default => 50,
        };

        return $azar->probabilidad(max(5, min(95, $base + $f['mezcla_reparacion']))) ? 'recepcion' : 'venta';
    }

    /**
     * ¿Deja el equipo con el plazo que le dan? Un cliente con urgencia se va si el taller
     * está muy cargado; cualquiera puede desistir según su probabilidad de abandono.
     *
     * @return array{deja: bool, motivo: ?string}
     */
    public static function dejaEquipo(SimulacionClienteVirtual $c, float $plazoDias, GeneradorDemo $azar): array
    {
        if ($c->urgencia >= 4 && $plazoDias > 3 && $azar->probabilidad((int) min(70, 15 * ($plazoDias - 3) * ($c->urgencia - 3)))) {
            return ['deja' => false, 'motivo' => 'El plazo ('.round($plazoDias, 1).' días) no le sirve: tiene urgencia'];
        }
        if ($azar->probabilidad((int) round($c->prob_abandono / 3))) {
            return ['deja' => false, 'motivo' => 'Lo pensó mejor y no dejó el equipo'];
        }

        return ['deja' => true, 'motivo' => null];
    }

    /** Probabilidad (%) de aceptar una cotización de $total. */
    public static function probabilidadCotizacion(SimulacionClienteVirtual $c, float $total, array $f, int $atencion): int
    {
        $ratio = $total / self::presupuesto($c, $f);
        $s = self::sensibilidad($c, $f);
        $p = 92 - max(0.0, $ratio - 0.5) * $s * 18
            + ($c->urgencia - 3) * 7 // el apurado acepta pagar más
            + ($c->fidelidad - 50) / 5
            + ($atencion - 3) * 3
            - ($c->exigencia - 3) * 2
            + ($c->satisfaccion - 60) / 8;
        if ($ratio > 1.0 && $c->urgencia <= 3) {
            $p -= 25 * ($ratio - 1) * $s; // no le alcanza y no está apurado
        }

        return (int) max(2, min(98, round($p)));
    }

    /**
     * Decisión sobre la cotización.
     *
     * @return array{acepta: bool, probabilidad: int, ratio: float, motivo: string, alternativa: bool}
     */
    public static function decidirCotizacion(SimulacionClienteVirtual $c, float $total, array $f, int $atencion, bool $yaTuvoAlternativa, GeneradorDemo $azar): array
    {
        $p = self::probabilidadCotizacion($c, $total, $f, $atencion);
        $ratio = round($total / self::presupuesto($c, $f), 2);
        if ($azar->probabilidad($p)) {
            return ['acepta' => true, 'probabilidad' => $p, 'ratio' => $ratio, 'motivo' => $ratio > 1 ? 'Le resultó caro, pero lo necesita' : 'El precio le pareció razonable',
                'alternativa' => false];
        }
        // Con presupuesto limitado y sensible al precio, puede aceptar una opción más económica.
        $alternativa = ! $yaTuvoAlternativa && $ratio > 0.8 && $ratio <= 1.8 && self::sensibilidad($c, $f) >= 3;

        return ['acepta' => false, 'probabilidad' => $p, 'ratio' => $ratio, 'alternativa' => $alternativa,
            'motivo' => $ratio > 1 ? 'Supera lo que puede pagar' : ($ratio > 0.7 ? 'Le pareció caro' : 'Prefirió no reparar')];
    }

    /** Probabilidad (%) de comprar al ser atendido en el mostrador. */
    public static function probabilidadCompra(SimulacionClienteVirtual $c, array $f, int $ventas, int $esperaMin): int
    {
        $p = (40 + 8 * $ventas) * $f['conversion'] * (1 + ($c->satisfaccion - 60) / 200) * (1 + ($c->fidelidad - 50) / 300);
        if ($esperaMin > self::paciencia($c) / 2) {
            $p -= 10 + 2 * $c->sensibilidad_espera; // llegó molesto por la espera
        }
        $p -= $c->prob_abandono / 4;

        return (int) max(3, min(97, round($p)));
    }

    /**
     * Qué se lleva: artículos (y a veces un equipo) dentro de su presupuesto, según su
     * preferencia de producto. Lista vacía = nada le alcanza o no hay lo que busca.
     *
     * @param  list<array{tipo: string, id: int, precio: float, nombre: string}>  $opciones
     * @return list<array{tipo: string, id: int, precio: float, nombre: string}>
     */
    public static function elegirProductos(SimulacionClienteVirtual $c, array $opciones, array $f, GeneradorDemo $azar): array
    {
        $pref = $c->preferencia('producto', 'cualquiera');
        // S4: en Navidad y fechas comerciales una parte compra regalos: mira equipos y accesorios y lleva uno más.
        $regalo = ($f['regalos_pct'] ?? 0) > 0 && $azar->probabilidad((int) $f['regalos_pct']);
        if ($regalo && $pref === 'cualquiera' && $azar->probabilidad(50)) {
            $pref = 'equipos';
        }
        $deTipo = array_values(array_filter($opciones, fn ($o) => $pref === 'cualquiera' || ($pref === 'equipos' ? $o['tipo'] === 'equipo' : $o['tipo'] === 'articulo')));
        if ($deTipo === []) {
            $deTipo = $opciones; // no está lo que buscaba: mira otra cosa
        }
        $limite = self::presupuesto($c, $f);
        $factor = 1 - $f['descuento_pct'] / 100;
        $elegidos = [];
        $gasto = 0.0;
        $cantidad = $azar->entero(1, 2) + ($regalo ? 1 : 0);
        for ($i = 0; $i < 6 && count($elegidos) < $cantidad; $i++) {
            $alcanza = array_values(array_filter($deTipo, fn ($o) => ! isset($elegidos[$o['tipo'].$o['id']]) && $gasto + $o['precio'] * $factor <= $limite));
            if ($alcanza === []) {
                break;
            }
            $o = $azar->elegir($alcanza);
            $elegidos[$o['tipo'].$o['id']] = $o;
            $gasto += $o['precio'] * $factor;
        }

        return array_values($elegidos);
    }

    /** @return array{0: string, 1: bool} medio de pago y si tuvo que cambiar el que prefería */
    public static function medioPago(SimulacionClienteVirtual $c, array $f, GeneradorDemo $azar): array
    {
        $pref = $c->preferencia('medio', 'cualquiera');
        $medio = $pref === 'cualquiera' ? $azar->elegir(['efectivo', 'transferencia', 'tarjeta']) : $pref;
        // S4: cambio en los medios de pago: una parte de los que no tenían preferencia pasa al medio del escenario.
        if ($pref === 'cualquiera' && ($f['medio_preferido'] ?? null) !== null && $azar->probabilidad((int) ($f['medio_pct'] ?? 0))) {
            $medio = $f['medio_preferido'];
        }
        if ($f['solo_efectivo'] && $medio !== 'efectivo') {
            return ['efectivo', true];
        }

        return [$medio, false];
    }

    /** ¿Paga todo ahora? Con presupuesto justo o problemas de caja, deja una parte en cuenta corriente. */
    public static function pagaTodo(SimulacionClienteVirtual $c, float $importe, array $f, GeneradorDemo $azar): bool
    {
        $p = $f['pago_diferido_pct'] + ($importe > self::presupuesto($c, $f) ? 35 : 0) + max(0, 10 - $c->fidelidad / 10);

        return ! $azar->probabilidad((int) min(90, round($p)));
    }

    /** Cambio de satisfacción por la espera en el local. */
    public static function porEspera(SimulacionClienteVirtual $c, int $esperaMin): int
    {
        $paciencia = self::paciencia($c);
        if ($esperaMin <= $paciencia / 3) {
            return 2;
        }

        return -(int) round(min(25, ($esperaMin / max(1, $paciencia)) * 4 * $c->sensibilidad_espera / 3));
    }

    /**
     * Cambio de satisfacción al retirar el equipo: demora contra la fecha prometida,
     * errores del personal, un defecto que no detectó el control, precio y atención.
     *
     * @param  array{demora_dias: float, errores: int, defecto: bool, ratio_precio: ?float, atencion: int, reparada: bool}  $d
     */
    public static function porEntrega(SimulacionClienteVirtual $c, array $d): int
    {
        $delta = $d['reparada'] ? 10 : -5;
        $delta -= (int) round(max(0, $d['demora_dias']) * (3 + $c->exigencia + ($c->urgencia >= 4 ? 4 : 0)));
        $delta -= $d['errores'] * (2 + $c->exigencia);
        $delta += ($d['atencion'] - 3) * 2;
        if ($d['ratio_precio'] !== null && $d['ratio_precio'] > 1) {
            $delta -= (int) round(($d['ratio_precio'] - 1) * 10 * $c->sensibilidad_precio / 3);
        }

        return max(-40, min(25, $delta));
    }

    /** Probabilidad (%) de quejarse después de una mala experiencia. */
    public static function probabilidadQueja(SimulacionClienteVirtual $c, array $f): int
    {
        if ($c->satisfaccion >= 45) {
            return 0;
        }

        return (int) min(90, round((45 - $c->satisfaccion) * (0.5 + $c->exigencia / 5) * $f['reclamos']));
    }

    /**
     * ¿Vuelve al negocio? Devuelve en cuántos días (o null si no planea volver).
     */
    public static function regreso(SimulacionClienteVirtual $c, array $f, GeneradorDemo $azar): ?float
    {
        $p = $c->prob_regreso * $f['regreso'] * (0.4 + $c->satisfaccion / 100) + ($c->fidelidad - 50) / 5;
        if (! $azar->probabilidad((int) max(0, min(98, round($p))))) {
            return null;
        }

        return max(0.5, $c->frecuencia_dias * $azar->entero(60, 140) / 100);
    }

    /** ¿Deja de venir? Solo con muy mala experiencia y poca fidelidad. */
    public static function abandonaNegocio(SimulacionClienteVirtual $c, GeneradorDemo $azar): bool
    {
        return $c->satisfaccion < 25 && $azar->probabilidad(max(5, 90 - $c->fidelidad));
    }
}
