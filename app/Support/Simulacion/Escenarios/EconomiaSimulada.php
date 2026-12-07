<?php

namespace App\Support\Simulacion\Escenarios;

use App\Models\ArticuloInventario;
use App\Models\Proveedor;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionMovimiento;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionProgramado;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Inventario\Stock;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\ProgramadorEventos;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Economía de la simulación (etapa R7): costos que nacen de operaciones simuladas.
 *
 * - Compra a proveedor: cuando un empleado repone mercadería. El costo es el costo del
 *   proveedor (en USDT, con el dólar de la simulación) o, si el artículo no lo tiene, un
 *   porcentaje configurable del precio de venta (queda marcado como estimado). Con
 *   demoras de proveedores el pedido llega días después (vencimiento «proveedor_entrega»)
 *   y con problemas de abastecimiento llega incompleto: el costo es el de lo que llegó.
 * - Gasto operativo: solo si un escenario lo agrega (aumento de gastos), una vez por día
 *   con el local abierto.
 *
 * Nada de esto toca la contabilidad, el tipo de cambio ni los precios reales.
 */
final class EconomiaSimulada
{
    /** Costo unitario de reposición en la hora virtual $t: [importe, estimado?]. */
    public static function costoUnitario(ArticuloInventario $a, array $f): array
    {
        $p = SimulacionPersonal::actual();
        $usdt = DB::connection(ModoDemo::CONEXION)->table('articulo_proveedor')->where('articulo_inventario_id', $a->id)->whereNotNull('coste_usdt')
            ->orderByDesc('preferido')->orderBy('id')->value('coste_usdt');
        if ($usdt !== null && (float) $usdt > 0) {
            $base = (float) $usdt * (float) $p->parametro('tipo_cambio_base') * $f['tipo_cambio'];

            return [round($base * $f['costo_reposicion'], 2), false];
        }
        $base = (float) $a->getRawOriginal('precio_venta') * (float) $p->parametro('costo_estimado_pct') / 100;

        return [round($base * $f['costo_reposicion'], 2), true];
    }

    /**
     * Repone un artículo: llega ahora o se pide al proveedor (con demora). Devuelve el texto
     * del resultado.
     */
    public static function reponer(ArticuloInventario $a, int $cantidad, User $actor, CarbonImmutable $t, ?SimulacionCorrida $corrida, ?int $tareaId = null): array
    {
        $f = Escenarios::factores($t, $corrida?->id);
        $proveedor = Proveedor::query()->orderBy('id')->first() ?? Proveedor::query()->create(['nombre' => 'Distribuidora Demo']);
        $llega = max(1, (int) floor($cantidad * $f['abastecimiento']));
        if ($f['dias_proveedor'] > 0) {
            $cuando = $t->addDays($f['dias_proveedor']);
            ProgramadorEventos::programar('proveedor_entrega', 'pedido:'.$a->id.':'.$t->getTimestamp(), $cuando, $a,
                ['cantidad' => $llega, 'pedida' => $cantidad, 'proveedor_id' => $proveedor->id, 'actor_id' => $actor->id, 'tarea_id' => $tareaId]);

            return ['resultado' => "Pidió {$cantidad} u. de ".Stock::nombre($a)." a {$proveedor->nombre}: llegan en {$f['dias_proveedor']} días", 'pedido' => true, 'cantidad' => 0];
        }
        $costo = self::ingresar($a, $llega, $cantidad, $proveedor, $actor, $t, $corrida, $tareaId);

        return ['resultado' => "Repuso {$llega} u. de ".Stock::nombre($a).($llega < $cantidad ? " (pidió {$cantidad}: abastecimiento parcial)" : '')
            .' · costo $ '.number_format((float) $costo, 0, ',', '.'), 'pedido' => false, 'cantidad' => $llega];
    }

    /** Ingreso real de stock en la demo + su costo en la economía simulada. */
    private static function ingresar(ArticuloInventario $a, int $llega, int $pedida, Proveedor $proveedor, User $actor, CarbonImmutable $t, ?SimulacionCorrida $corrida, ?int $tareaId): string
    {
        $f = Escenarios::factores($t, $corrida?->id);
        Stock::mover($a, $llega, 'ingreso_mercaderia', $proveedor, $actor, "Ingreso de mercadería — {$proveedor->nombre}".($llega < $pedida ? " (pedido de {$pedida}, llegaron {$llega})" : ''));
        [$unitario, $estimado] = self::costoUnitario($a, $f);
        $importe = number_format($unitario * $llega, 2, '.', '');
        SimulacionMovimiento::query()->create([
            'corrida_id' => $corrida?->id, 'instante' => $t->utc(), 'tipo' => 'compra', 'concepto' => "Compra: {$llega} u. de ".Stock::nombre($a)." a {$proveedor->nombre}",
            'importe' => $importe, 'sujeto_type' => 'articulo', 'sujeto_id' => $a->id,
            'datos' => ['unitario' => $unitario, 'estimado' => $estimado, 'cantidad' => $llega, 'pedida' => $pedida, 'tarea_id' => $tareaId,
                'costo_reposicion' => round($f['costo_reposicion'], 3), 'tipo_cambio' => round($f['tipo_cambio'], 3)],
        ]);

        return $importe;
    }

    /** Vencimiento «proveedor_entrega»: llega el pedido. @return array{0: string, 1: string} */
    public static function entregaProveedor(SimulacionProgramado $p): array
    {
        $a = ArticuloInventario::query()->find($p->sujeto_id);
        $actor = User::query()->find($p->datos['actor_id'] ?? 0);
        $proveedor = Proveedor::query()->find($p->datos['proveedor_id'] ?? 0) ?? Proveedor::query()->orderBy('id')->first();
        if ($a === null || $actor === null || $proveedor === null) {
            return ['descartado', 'El artículo, el proveedor o el usuario ya no existen'];
        }
        $t = CarbonImmutable::instance($p->fecha)->utc();
        $corrida = SimulacionCorrida::query()->find($p->corrida_id);
        $llega = (int) ($p->datos['cantidad'] ?? 1);
        $costo = self::ingresar($a, $llega, (int) ($p->datos['pedida'] ?? $llega), $proveedor, $actor, $t, $corrida, $p->datos['tarea_id'] ?? null);
        (new RegistroEventos(null, null, $p->corrida_id))->registrar('Proveedor', 'sistema', 'mercaderia', 'Llegó un pedido al proveedor', Stock::nombre($a), null,
            "+{$llega} u. · costo $ ".number_format((float) $costo, 0, ',', '.'), $a, 'operacion', null, null, 'stock.pedido_recibido', $t);

        return ['procesado', "Llegaron {$llega} u."];
    }

    /** ¿Hay un pedido pendiente de ese artículo? (para no pedirlo dos veces) */
    public static function pedidoPendiente(int $articuloId): bool
    {
        return SimulacionProgramado::query()->where('tipo', 'proveedor_entrega')->where('estado', 'pendiente')->where('sujeto_id', $articuloId)->exists();
    }

    /** Gasto operativo extra de cada día con el local abierto en el tramo (si un escenario lo agrega). */
    public static function gastosHasta(CarbonImmutable $desde, CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal): int
    {
        if (! Escenarios::migrado()) {
            return 0;
        }
        $zona = Escenarios::zona();
        $n = 0;
        for ($dia = $desde->setTimezone($zona)->startOfDay(), $i = 0; $dia <= $hasta->setTimezone($zona) && $i < 400; $dia = $dia->addDay(), $i++) {
            $franja = $cal->franja($dia);
            if ($franja === null) {
                continue;
            }
            $apertura = CarbonImmutable::instance($franja['apertura'])->utc();
            if ($apertura > $hasta || $apertura < $desde->subDay()) {
                continue;
            }
            $f = Escenarios::factores($apertura, $corrida->id);
            if ($f['gasto_diario'] <= 0) {
                continue;
            }
            $n += BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($corrida, $dia, $apertura, $f) {
                $ok = SimulacionMovimiento::query()->insertOrIgnore([
                    'corrida_id' => $corrida->id, 'instante' => $apertura->format('Y-m-d H:i:s.v'), 'tipo' => 'gasto',
                    'concepto' => 'Gasto operativo extra del día (escenario)', 'importe' => number_format($f['gasto_diario'], 2, '.', ''),
                    'clave' => 'gasto:'.$corrida->id.':'.$dia->format('Y-m-d'), 'created_at' => RelojNegocio::realTexto(), 'updated_at' => RelojNegocio::realTexto(),
                ]);
                if ($ok > 0) {
                    RegistroEventos::sistema('Gasto operativo extra del día', '$ '.number_format($f['gasto_diario'], 0, ',', '.').' (aumento de gastos)', 'operacion', 'economia.gasto',
                        $apertura, null, $corrida->id);
                }

                return $ok;
            }));
        }

        return $n;
    }

    /** Totales de la economía simulada de una corrida. @return array{compras: string, gastos: string, estimadas: int} */
    public static function totales(int $corridaId, ?CarbonInterface $hasta = null): array
    {
        $q = SimulacionMovimiento::query()->where('corrida_id', $corridaId)->when($hasta, fn ($q) => $q->where('instante', '<=', CarbonImmutable::instance($hasta)->utc()->format('Y-m-d H:i:s.v')));

        return [
            'compras' => number_format((float) (clone $q)->where('tipo', 'compra')->sum('importe'), 2, '.', ''),
            'gastos' => number_format((float) (clone $q)->where('tipo', 'gasto')->sum('importe'), 2, '.', ''),
            'estimadas' => (clone $q)->where('tipo', 'compra')->get()->filter(fn ($m) => ($m->datos['estimado'] ?? false) === true)->count(),
        ];
    }
}
