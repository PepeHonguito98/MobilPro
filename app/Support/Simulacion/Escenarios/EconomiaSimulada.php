<?php

namespace App\Support\Simulacion\Escenarios;

use App\Models\ArticuloInventario;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionMovimiento;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionProgramado;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Stock;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\ProgramadorEventos;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Tesoreria\Jornadas;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Economía de la simulación (etapa R7): costos que nacen de operaciones simuladas.
 *
 * - Compra a proveedor: cuando un empleado repone mercadería. El costo es el costo del
 *   proveedor (en USDT, con el dólar de la simulación) o, si el artículo no lo tiene, un
 *   porcentaje configurable del precio de venta (queda marcado como estimado). Con
 *   demoras de proveedores el pedido llega días después (vencimiento «proveedor_entrega»)
 *   y con problemas de abastecimiento llega incompleto: el costo es el de lo que llegó.
 * - Gasto operativo: el gasto fijo diario configurado más el extra de los escenarios
 *   (aumento de gastos), una vez por día con el local abierto.
 *
 * S2 (Fase 1): cada compra y cada gasto se registran ADEMÁS con los procesos reales de
 * MobilPro en la base demo (Tesoreria): la compra queda en la cuenta del proveedor con su
 * línea de costo (costos_historial: el costo que después usan las ventas y los repuestos),
 * su pago sale por la caja al vencimiento y el gasto sale por la caja con su categoría.
 * La contabilidad los toma de ahí (S1). La economía simulada (simulacion_movimientos)
 * sigue siendo el índice de la corrida para sus informes, con el id del registro real.
 *
 * S3: el dólar de la simulación también encarece el costo ESTIMADO (artículos sin costo de
 * proveedor en USDT) si «costo_dolarizado» está activo: en el rubro la reposición sigue al
 * dólar. Nada toca el tipo de cambio ni los precios de la base real.
 */
final class EconomiaSimulada
{
    /** Id del actor «Administración» de la demo: registra lo administrativo (pagos, gastos, sueldos). */
    public const ADMINISTRACION = PreparadorDemo::ID_ACTORES + 1;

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
        if ($p->parametro('costo_dolarizado') ?? true) {
            $base *= $f['tipo_cambio'];
        }

        return [round($base * $f['costo_reposicion'], 2), true];
    }

    public static function administracion(): User
    {
        return User::query()->find(self::ADMINISTRACION) ?? throw new \RuntimeException('Falta el actor de Administración de la demo (php artisan demo:preparar).');
    }

    /** Categoría de gasto de la demo por nombre (la primera activa si no está). */
    public static function categoria(string $nombre): ?GastoCategoria
    {
        return GastoCategoria::query()->where('activo', true)->where('nombre', $nombre)->first()
            ?? GastoCategoria::query()->where('activo', true)->where('nombre', 'Otros gastos')->first()
            ?? GastoCategoria::query()->where('activo', true)->orderBy('id')->first();
    }

    /**
     * Registra un gasto real en la demo (Tesoreria::gasto: gasto + salida de caja) en la hora
     * virtual $t. Sin categorías de gasto en la demo no se registra (devuelve null).
     */
    public static function gastoReal(string $categoria, string $descripcion, string $importe, string $medio, CarbonImmutable $t, ?User $usuario = null): ?Gasto
    {
        $cat = self::categoria($categoria);
        $usuario ??= User::query()->find(self::ADMINISTRACION);
        if ($cat === null || $usuario === null || ! Dinero::esPositivo(Dinero::normalizar($importe))) {
            return null;
        }

        return RelojNegocio::congelar($t, fn () => Tesoreria::gasto([
            'categoria_id' => $cat->id, 'descripcion' => mb_substr($descripcion, 0, 250), 'importe' => Dinero::normalizar($importe), 'medio' => $medio,
            'fecha' => $t->setTimezone(Escenarios::zona())->format('Y-m-d H:i:s'),
        ], null, $usuario));
    }

    /** Medio de un egreso: efectivo si el escenario lo obliga y alcanza (la caja no deja sacar más de lo que hay). */
    private static function medioEgreso(bool $soloEfectivo, string $importe, CarbonImmutable $t): string
    {
        return $soloEfectivo && Dinero::comparar(RelojNegocio::congelar($t, fn () => Jornadas::saldo(Jornadas::EFECTIVO)), Dinero::normalizar($importe)) >= 0
            ? 'efectivo' : 'transferencia';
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

    /**
     * Ingreso real de stock en la demo + la compra real al proveedor (cuenta del proveedor,
     * costo por línea y pago programado) + su índice en la economía simulada.
     */
    private static function ingresar(ArticuloInventario $a, int $llega, int $pedida, Proveedor $proveedor, User $actor, CarbonImmutable $t, ?SimulacionCorrida $corrida, ?int $tareaId): string
    {
        $f = Escenarios::factores($t, $corrida?->id);
        Stock::mover($a, $llega, 'ingreso_mercaderia', $proveedor, $actor, "Ingreso de mercadería — {$proveedor->nombre}".($llega < $pedida ? " (pedido de {$pedida}, llegaron {$llega})" : ''));
        [$unitario, $estimado] = self::costoUnitario($a, $f);
        $importe = number_format($unitario * $llega, 2, '.', '');
        $compra = null;
        if (Dinero::esPositivo($importe)) {
            $zona = Escenarios::zona();
            $plazo = max(0, (int) (SimulacionPersonal::actual()->parametro('plazo_pago_proveedor_dias') ?? 7));
            // Compra real (Tesoreria, como la pantalla «Cuenta del proveedor»): queda la deuda y el costo del ítem.
            $compra = Tesoreria::movimientoProveedor($proveedor, [
                'tipo' => 'compra', 'fecha' => $t->setTimezone($zona)->format('Y-m-d H:i:s'), 'vencimiento' => $t->setTimezone($zona)->addDays($plazo)->format('Y-m-d'),
                'comprobante_tipo' => 'factura', 'comprobante_numero' => 'SIM-'.($corrida?->id ?? 0).'-'.$a->id.'-'.$t->getTimestamp(),
                'descripcion' => "Compra simulada: {$llega} u. de ".Stock::nombre($a), 'importe' => $importe,
                'lineas' => [['tipo' => 'articulo', 'id' => $a->id, 'descripcion' => mb_substr(Stock::nombre($a), 0, 120), 'cantidad' => $llega,
                    'costo_unitario' => number_format($unitario, 2, '.', '')]],
            ], $actor);
            ProgramadorEventos::programar('proveedor_pago', 'pago:'.$compra->id, $t->addDays($plazo), $compra,
                ['proveedor_id' => $proveedor->id, 'importe' => $importe, 'actor_id' => $actor->id]); // S6: lo paga quien compró (si ya no puede, Administración)
        }
        SimulacionMovimiento::query()->create([
            'corrida_id' => $corrida?->id, 'instante' => $t->utc(), 'tipo' => 'compra', 'concepto' => "Compra: {$llega} u. de ".Stock::nombre($a)." a {$proveedor->nombre}",
            'importe' => $importe, 'sujeto_type' => 'articulo', 'sujeto_id' => $a->id,
            'datos' => ['unitario' => $unitario, 'estimado' => $estimado, 'cantidad' => $llega, 'pedida' => $pedida, 'tarea_id' => $tareaId,
                'costo_reposicion' => round($f['costo_reposicion'], 3), 'tipo_cambio' => round($f['tipo_cambio'], 3), 'proveedor_movimiento_id' => $compra?->id],
        ]);

        return $importe;
    }

    /** Vencimiento «proveedor_pago»: se paga la compra por la caja (Tesoreria). @return array{0: string, 1: string} */
    public static function pagoProveedor(SimulacionProgramado $p): array
    {
        $compra = ProveedorMovimiento::query()->find($p->sujeto_id);
        if ($compra === null) {
            return ['descartado', 'La compra ya no existe'];
        }
        if ($compra->reversion()->exists()) {
            return ['descartado', 'La compra fue revertida: no se paga'];
        }
        $proveedor = Proveedor::query()->find($compra->proveedor_id);
        $actor = User::query()->find($p->datos['actor_id'] ?? 0);
        if ($actor === null || (UsuariosVirtuales::esVirtual($actor) && ! Gate::forUser($actor)->allows('finanzas.registrar'))) {
            $actor = self::administracion();
        }
        $t = CarbonImmutable::instance($p->fecha)->utc();
        $f = Escenarios::factores($t, $p->corrida_id);
        $importe = Dinero::normalizar((string) $compra->getRawOriginal('importe'));
        $medio = self::medioEgreso((bool) $f['solo_efectivo'], $importe, $t);
        Tesoreria::movimientoProveedor($proveedor, ['tipo' => 'pago', 'importe' => $importe, 'medio' => $medio,
            'fecha' => $t->setTimezone(Escenarios::zona())->format('Y-m-d H:i:s'), 'comprobante_tipo' => 'recibo',
            'descripcion' => 'Pago de la compra '.($compra->comprobante_numero ?? '#'.$compra->id)], $actor);
        (new RegistroEventos(null, null, $p->corrida_id))->registrar('Administración', 'sistema', 'mercaderia', 'Pagó una compra al proveedor', $proveedor->nombre, null,
            '$ '.number_format((float) $importe, 0, ',', '.').' por '.($medio === 'efectivo' ? 'efectivo' : 'transferencia'), $compra, 'operacion', null, null, 'economia.pago_proveedor', $t);

        return ['procesado', 'Pagado: $ '.number_format((float) $importe, 0, ',', '.')];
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

    /**
     * Gasto operativo de cada día con el local abierto en el tramo: el gasto fijo diario de la
     * configuración más el extra de los escenarios (aumento de gastos, con inflación). Una vez
     * por día (clave única) y registrado como gasto real de la demo (Tesoreria: gasto + caja).
     */
    public static function gastosHasta(CarbonImmutable $desde, CarbonImmutable $hasta, SimulacionCorrida $corrida, CalendarioLaboral $cal): int
    {
        if (! Escenarios::migrado()) {
            return 0;
        }
        $zona = Escenarios::zona();
        $fijo = (float) (SimulacionPersonal::actual()->parametro('gasto_fijo_diario') ?? 0);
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
            foreach (array_filter(['fijo' => $fijo, 'escenario' => (float) $f['gasto_diario']], fn ($v) => $v > 0) as $origen => $monto) {
                $n += BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($corrida, $dia, $apertura, $f, $origen, $monto) {
                    $concepto = $origen === 'fijo' ? 'Gastos fijos del día (alquiler, servicios)' : 'Gasto operativo extra del día (escenario)';
                    $importe = number_format($monto, 2, '.', '');
                    $ok = SimulacionMovimiento::query()->insertOrIgnore([
                        'corrida_id' => $corrida->id, 'instante' => $apertura->format('Y-m-d H:i:s.v'), 'tipo' => 'gasto', 'concepto' => $concepto, 'importe' => $importe,
                        // La clave del extra se conserva como antes (corridas viejas); el fijo tiene la suya.
                        'clave' => ($origen === 'fijo' ? 'gasto_fijo:' : 'gasto:').$corrida->id.':'.$dia->format('Y-m-d'),
                        'created_at' => RelojNegocio::realTexto(), 'updated_at' => RelojNegocio::realTexto(),
                    ]);
                    if ($ok > 0) {
                        // El gasto real (Finanzas → Gastos y Caja) sale de la misma transacción: o están los dos o ninguno.
                        $gasto = self::gastoReal($origen === 'fijo' ? 'Alquiler' : 'Otros gastos', $concepto.' — '.$dia->format('d/m/Y'), $importe,
                            self::medioEgreso((bool) $f['solo_efectivo'], $importe, $apertura), $apertura);
                        if ($gasto !== null) {
                            SimulacionMovimiento::query()->where('clave', ($origen === 'fijo' ? 'gasto_fijo:' : 'gasto:').$corrida->id.':'.$dia->format('Y-m-d'))
                                ->update(['datos' => json_encode(['gasto_id' => $gasto->id])]);
                        }
                        RegistroEventos::sistema($origen === 'fijo' ? 'Gastos fijos del día' : 'Gasto operativo extra del día',
                            '$ '.number_format($monto, 0, ',', '.').($origen === 'fijo' ? '' : ' (aumento de gastos)').($gasto ? " · gasto #{$gasto->id} en Finanzas" : ''),
                            'operacion', 'economia.gasto', $apertura, null, $corrida->id);
                    }

                    return $ok;
                }));
            }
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
