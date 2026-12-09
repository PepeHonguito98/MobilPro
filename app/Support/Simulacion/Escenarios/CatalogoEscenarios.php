<?php

namespace App\Support\Simulacion\Escenarios;

/**
 * Condiciones de negocio que se combinan en los escenarios (etapa R7).
 *
 * Cada condición tiene un grupo (comercial, económica u operativa), un eje de conflicto y
 * un efecto según su intensidad (1 a 5; 3 = media). Los efectos son factores sobre lo que
 * ya hace la simulación (llegada de clientes, decisión de compra, precios de las
 * cotizaciones simuladas, costo de reposición, duración de las tareas, disponibilidad de
 * repuestos, demoras de proveedores, medios de pago, ausentismo, reclamos, gastos).
 *
 * Conflictos: dos condiciones del mismo eje no se suman (local tranquilo y local lleno, o
 * temporada alta y baja, o la misma condición en dos escenarios): prevalece la del
 * escenario de mayor prioridad (a igual prioridad, el que empezó después) y se informa
 * cuál quedó sin efecto. Las de ejes distintos se combinan (los factores se multiplican y
 * las cantidades se suman, con topes).
 *
 * Los valores económicos son de la simulación: no tocan el tipo de cambio, los precios ni
 * la contabilidad reales.
 */
final class CatalogoEscenarios
{
    public const GRUPOS = ['comercial' => 'Comerciales', 'economica' => 'Económicas', 'operativa' => 'Operativas'];

    /** tipo => [texto, grupo, eje (null = el propio tipo), descripción, opciones?] */
    public const CONDICIONES = [
        // Comerciales
        'local_tranquilo' => ['texto' => 'Local tranquilo', 'grupo' => 'comercial', 'eje' => 'afluencia', 'descripcion' => 'Llegan menos clientes.'],
        'local_normal' => ['texto' => 'Movimiento normal', 'grupo' => 'comercial', 'eje' => 'afluencia', 'descripcion' => 'Afluencia habitual (anula otra condición de afluencia de menor prioridad).'],
        'local_lleno' => ['texto' => 'Local lleno', 'grupo' => 'comercial', 'eje' => 'afluencia', 'descripcion' => 'Llegan muchos más clientes: más espera y más carga de trabajo.'],
        'aumento_demanda' => ['texto' => 'Aumento de demanda', 'grupo' => 'comercial', 'eje' => null, 'descripcion' => 'Más clientes y más ganas de comprar.'],
        'caida_ventas' => ['texto' => 'Caída de ventas', 'grupo' => 'comercial', 'eje' => null, 'descripcion' => 'Los clientes compran menos.'],
        'temporada_alta' => ['texto' => 'Temporada alta', 'grupo' => 'comercial', 'eje' => 'temporada', 'descripcion' => 'Más clientes y más compras.'],
        'temporada_baja' => ['texto' => 'Temporada baja', 'grupo' => 'comercial', 'eje' => 'temporada', 'descripcion' => 'Menos clientes y menos compras.'],
        'promociones' => ['texto' => 'Promociones', 'grupo' => 'comercial', 'eje' => null, 'descripcion' => 'Descuento en ventas y cotizaciones (por defecto 5 % por nivel; o el % indicado): atrae clientes y reduce el margen.', 'valor' => 'Descuento %'],
        'competencia' => ['texto' => 'Competencia cercana', 'grupo' => 'comercial', 'eje' => null, 'descripcion' => 'Menos clientes, más sensibles al precio y menos regresos.'],
        'cambio_preferencias' => ['texto' => 'Cambio en las preferencias', 'grupo' => 'comercial', 'eje' => null, 'descripcion' => 'Los clientes se inclinan hacia comprar o hacia reparar.',
            'opciones' => ['compra' => 'Prefieren comprar', 'reparacion' => 'Prefieren reparar']],
        // Fase 1 (S4): temporadas y fechas comerciales propias (antes se aproximaban con «temporada alta»).
        'navidad' => ['texto' => 'Navidad y fiestas', 'grupo' => 'comercial', 'eje' => 'temporada', 'descripcion' => 'Más clientes que vienen a comprar regalos: equipos y accesorios, compras de más de un producto; menos reparaciones.'],
        'dia_madre' => ['texto' => 'Día de la Madre', 'grupo' => 'comercial', 'eje' => 'fecha_comercial', 'descripcion' => 'Pico de compras de regalo (equipos y accesorios).'],
        'dia_padre' => ['texto' => 'Día del Padre', 'grupo' => 'comercial', 'eje' => 'fecha_comercial', 'descripcion' => 'Pico de compras de regalo (equipos y accesorios).'],
        'vuelta_clases' => ['texto' => 'Vuelta a clases', 'grupo' => 'comercial', 'eje' => 'fecha_comercial', 'descripcion' => 'Llegan equipos a reparar antes de empezar las clases y se venden accesorios.'],
        'vacaciones' => ['texto' => 'Vacaciones', 'grupo' => 'comercial', 'eje' => 'temporada', 'descripcion' => 'Menos clientes (la gente viaja) y parte del personal se toma vacaciones.'],
        // Económicas
        'inflacion' => ['texto' => 'Inflación', 'grupo' => 'economica', 'eje' => null, 'descripcion' => '2 % mensual por nivel, acumulado mientras dura: suben las cotizaciones, los costos y los gastos; cae el poder adquisitivo.'],
        'variacion_costos' => ['texto' => 'Variación de costos', 'grupo' => 'economica', 'eje' => null, 'descripcion' => 'Sube el costo de reposición de la mercadería.'],
        'precios_proveedores' => ['texto' => 'Cambio de precios de proveedores', 'grupo' => 'economica', 'eje' => null, 'descripcion' => 'Los proveedores aumentan: sube la reposición y el precio de los repuestos cotizados.'],
        'poder_adquisitivo' => ['texto' => 'Caída del poder adquisitivo', 'grupo' => 'economica', 'eje' => null, 'descripcion' => 'El presupuesto de los clientes rinde menos y miran más el precio.'],
        'tipo_cambio' => ['texto' => 'Variación del tipo de cambio', 'grupo' => 'economica', 'eje' => null, 'descripcion' => 'Sube el dólar de la simulación (7 % por nivel): repuestos y reposición más caros. No toca el tipo de cambio real.'],
        'medios_pago' => ['texto' => 'Cambio en los medios de pago', 'grupo' => 'economica', 'eje' => 'medios_pago', 'descripcion' => 'Los clientes pasan a pagar con otro medio (15 % por nivel de los que no tenían preferencia).',
            'opciones' => ['tarjeta' => 'Más pagos con tarjeta', 'transferencia' => 'Más transferencias', 'efectivo' => 'Más pagos en efectivo']],
        'reduccion_margenes' => ['texto' => 'Reducción de márgenes', 'grupo' => 'economica', 'eje' => null, 'descripcion' => 'Costos más altos sin poder trasladarlos al precio.'],
        'aumento_gastos' => ['texto' => 'Aumento de gastos', 'grupo' => 'economica', 'eje' => null, 'descripcion' => 'Gasto operativo extra de $ 15.000 por nivel en cada día con el local abierto.'],
        'liquidez' => ['texto' => 'Problemas de liquidez', 'grupo' => 'economica', 'eje' => null, 'descripcion' => 'Se compra menos mercadería y los pedidos tardan más.'],
        // Operativas
        'falta_repuestos' => ['texto' => 'Falta de repuestos', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Una parte de los módulos no se consigue (15 % por nivel): las reparaciones esperan el repuesto.'],
        'retraso_proveedores' => ['texto' => 'Retraso de proveedores', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'La mercadería pedida llega 1 día más tarde por nivel.'],
        'abastecimiento' => ['texto' => 'Problemas de abastecimiento', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Los pedidos llegan incompletos.'],
        'falla_internet' => ['texto' => 'Falla de Internet', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Solo se cobra en efectivo y todo tarda un poco más.'],
        'caida_sistema' => ['texto' => 'Caída del sistema', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'No se puede registrar nada: los empleados esperan y los clientes se impacientan.'],
        'ausencia_empleados' => ['texto' => 'Ausencia de empleados', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Más ausencias en las jornadas que empiezan (8 % por nivel).'],
        'sobrecarga_taller' => ['texto' => 'Sobrecarga del taller', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Entran más reparaciones y cada una tarda más.'],
        'aumento_reclamos' => ['texto' => 'Aumento de reclamos', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Los clientes insatisfechos reclaman más.'],
        'problemas_caja' => ['texto' => 'Problemas de caja', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Más cobros quedan pendientes en cuenta corriente.'],
        'demoras_reparacion' => ['texto' => 'Demoras en reparaciones', 'grupo' => 'operativa', 'eje' => null, 'descripcion' => 'Las reparaciones tardan 12 % más por nivel.'],
    ];

    /** Condiciones que «Resolver una emergencia» da por terminadas. */
    public const EMERGENCIAS = ['caida_sistema', 'falla_internet', 'problemas_caja'];

    /** Factores sin ninguna condición (la simulación como antes). */
    public const NEUTROS = [
        'llegadas' => 1.0, 'mezcla_reparacion' => 0, 'conversion' => 1.0, 'precio' => 1.0, 'precio_repuesto' => 1.0, 'descuento_pct' => 0,
        'costo_reposicion' => 1.0, 'tipo_cambio' => 1.0, 'poder_adquisitivo' => 1.0, 'sensibilidad_precio' => 0.0, 'regreso' => 1.0, 'duracion' => 1.0,
        'duracion_reparacion' => 1.0, 'sin_repuesto_pct' => 0, 'dias_proveedor' => 0, 'abastecimiento' => 1.0, 'solo_efectivo' => false,
        'sistema_caido' => false, 'ausentismo_pct' => 0, 'reclamos' => 1.0, 'pago_diferido_pct' => 0, 'gasto_diario' => 0,
        // S4: compras de regalo (prefieren equipos/accesorios y llevan un producto más) y medio de pago preferido.
        'regalos_pct' => 0, 'medio_preferido' => null, 'medio_pct' => 0,
    ];

    /** Topes de los factores combinados (para que ninguna combinación dé valores absurdos). */
    private const TOPES = [
        'llegadas' => [0.1, 5.0], 'conversion' => [0.1, 2.5], 'precio' => [0.5, 5.0], 'precio_repuesto' => [0.5, 5.0], 'costo_reposicion' => [0.5, 6.0],
        'tipo_cambio' => [0.5, 5.0], 'poder_adquisitivo' => [0.2, 1.5], 'regreso' => [0.1, 2.0], 'duracion' => [0.5, 3.0], 'duracion_reparacion' => [0.5, 4.0],
        'abastecimiento' => [0.1, 1.0], 'reclamos' => [0.2, 5.0], 'descuento_pct' => [0, 40], 'sin_repuesto_pct' => [0, 90], 'dias_proveedor' => [0, 30],
        'ausentismo_pct' => [0, 60], 'pago_diferido_pct' => [0, 80], 'mezcla_reparacion' => [-60, 60], 'sensibilidad_precio' => [-2, 4],
        'regalos_pct' => [0, 90], 'medio_pct' => [0, 90],
    ];

    public static function eje(string $tipo): string
    {
        return self::CONDICIONES[$tipo]['eje'] ?? $tipo;
    }

    /**
     * Efecto de una condición. $meses: meses virtuales que lleva activa (para lo que se
     * acumula, como la inflación).
     *
     * @return array<string, float|int|bool> multiplicadores (×), sumandos (+) o banderas
     */
    public static function efecto(string $tipo, int $i, ?string $opcion = null, ?float $valor = null, float $meses = 0): array
    {
        $i = max(1, min(5, $i));

        return match ($tipo) {
            'local_tranquilo' => ['llegadas' => 1 - 0.1 * $i],
            'local_normal' => [],
            'local_lleno' => ['llegadas' => 1 + 0.25 * $i],
            'aumento_demanda' => ['llegadas' => 1 + 0.1 * $i, 'conversion' => 1 + 0.03 * $i],
            'caida_ventas' => ['conversion' => 1 - 0.1 * $i],
            'temporada_alta' => ['llegadas' => 1 + 0.1 * $i, 'conversion' => 1 + 0.05 * $i],
            'temporada_baja' => ['llegadas' => 1 - 0.08 * $i, 'conversion' => 1 - 0.04 * $i],
            'promociones' => ['descuento_pct' => $valor !== null ? (int) round($valor) : 5 * $i, 'conversion' => 1 + 0.08 * $i, 'llegadas' => 1 + 0.05 * $i],
            'competencia' => ['llegadas' => 1 - 0.06 * $i, 'sensibilidad_precio' => 0.4 * $i, 'regreso' => 1 - 0.08 * $i],
            'cambio_preferencias' => ['mezcla_reparacion' => ($opcion === 'reparacion' ? 1 : -1) * 8 * $i],
            'navidad' => ['llegadas' => 1 + 0.12 * $i, 'conversion' => 1 + 0.06 * $i, 'regalos_pct' => 12 * $i, 'mezcla_reparacion' => -4 * $i],
            'dia_madre', 'dia_padre' => ['llegadas' => 1 + 0.08 * $i, 'conversion' => 1 + 0.05 * $i, 'regalos_pct' => 10 * $i, 'mezcla_reparacion' => -3 * $i],
            'vuelta_clases' => ['llegadas' => 1 + 0.07 * $i, 'mezcla_reparacion' => 5 * $i, 'regalos_pct' => 4 * $i],
            'vacaciones' => ['llegadas' => 1 - 0.07 * $i, 'conversion' => 1 - 0.03 * $i, 'ausentismo_pct' => 3 * $i],
            'medios_pago' => ['medio_preferido' => in_array($opcion, ['tarjeta', 'transferencia', 'efectivo'], true) ? $opcion : 'tarjeta', 'medio_pct' => 15 * $i],
            'inflacion' => (function () use ($i, $meses) {
                $indice = (1 + 0.02 * $i) ** max(0.0, $meses);

                return ['precio' => $indice, 'costo_reposicion' => $indice, 'poder_adquisitivo' => 1 / max(1.0, $indice * 0.85 + 0.15), 'gasto_inflacion' => $indice];
            })(),
            'variacion_costos' => ['costo_reposicion' => 1 + 0.06 * $i],
            'precios_proveedores' => ['costo_reposicion' => 1 + 0.08 * $i, 'precio_repuesto' => 1 + 0.05 * $i],
            'poder_adquisitivo' => ['poder_adquisitivo' => 1 - 0.08 * $i, 'sensibilidad_precio' => 0.3 * $i],
            'tipo_cambio' => ['tipo_cambio' => 1 + 0.07 * $i, 'precio_repuesto' => 1 + 0.07 * $i],
            'reduccion_margenes' => ['costo_reposicion' => 1 + 0.05 * $i, 'precio' => 1 - 0.03 * $i],
            'aumento_gastos' => ['gasto_diario' => 15000 * $i],
            'liquidez' => ['abastecimiento' => 1 - 0.12 * $i, 'dias_proveedor' => (int) ceil($i / 2)],
            'falta_repuestos' => ['sin_repuesto_pct' => 15 * $i],
            'retraso_proveedores' => ['dias_proveedor' => $i],
            'abastecimiento' => ['abastecimiento' => 1 - 0.15 * $i],
            'falla_internet' => ['solo_efectivo' => true, 'duracion' => 1.1],
            'caida_sistema' => ['sistema_caido' => true],
            'ausencia_empleados' => ['ausentismo_pct' => 8 * $i],
            'sobrecarga_taller' => ['mezcla_reparacion' => 6 * $i, 'duracion_reparacion' => 1 + 0.05 * $i],
            'aumento_reclamos' => ['reclamos' => 1 + 0.4 * $i],
            'problemas_caja' => ['pago_diferido_pct' => 10 * $i],
            'demoras_reparacion' => ['duracion_reparacion' => 1 + 0.12 * $i],
            default => [],
        };
    }

    /** Combina efectos: multiplicadores (los que valen 1 neutro) se multiplican; el resto se suma; las banderas, «o». */
    public static function combinar(array $efectos): array
    {
        $f = self::NEUTROS;
        $gastoIndice = 1.0;
        foreach ($efectos as $e) {
            foreach ($e as $k => $v) {
                if ($k === 'gasto_inflacion') {
                    $gastoIndice *= $v;

                    continue;
                }
                $neutro = self::NEUTROS[$k] ?? null;
                if ($k === 'medio_preferido') {
                    $f[$k] = $v; // un solo eje: prevalece la de mayor prioridad (no se combinan dos)

                    continue;
                }
                if (is_bool($neutro)) {
                    $f[$k] = $f[$k] || (bool) $v;
                } elseif (is_float($neutro) && $neutro === 1.0) {
                    $f[$k] *= $v;
                } else {
                    $f[$k] += $v;
                }
            }
        }
        foreach (self::TOPES as $k => [$min, $max]) {
            $f[$k] = max($min, min($max, $f[$k]));
        }
        // La inflación también encarece los gastos operativos extra.
        $f['gasto_diario'] = (int) round($f['gasto_diario'] * $gastoIndice);
        foreach (['dias_proveedor', 'sin_repuesto_pct', 'ausentismo_pct', 'pago_diferido_pct', 'mezcla_reparacion', 'descuento_pct', 'regalos_pct', 'medio_pct'] as $k) {
            $f[$k] = (int) round($f[$k]);
        }

        return $f;
    }

    /** Texto breve de los factores que se apartan de lo normal (para el panel y los eventos). */
    public static function resumen(array $f): array
    {
        $pct = fn (float $x) => ($x >= 1 ? '+' : '−').abs((int) round(($x - 1) * 100)).' %';
        $lineas = [];
        $mult = ['llegadas' => 'Llegada de clientes', 'conversion' => 'Decisión de compra', 'precio' => 'Precio de las cotizaciones', 'precio_repuesto' => 'Precio de los repuestos',
            'costo_reposicion' => 'Costo de reposición', 'tipo_cambio' => 'Dólar de la simulación', 'poder_adquisitivo' => 'Poder adquisitivo', 'regreso' => 'Regreso de clientes',
            'duracion' => 'Duración de las tareas', 'duracion_reparacion' => 'Duración de las reparaciones', 'abastecimiento' => 'Mercadería que llega', 'reclamos' => 'Reclamos'];
        foreach ($mult as $k => $t) {
            if (abs($f[$k] - 1.0) >= 0.005) {
                $lineas[] = "{$t}: {$pct($f[$k])}";
            }
        }
        if ($f['mezcla_reparacion'] !== 0) {
            $lineas[] = 'Clientes que vienen a reparar: '.($f['mezcla_reparacion'] > 0 ? '+' : '−').abs($f['mezcla_reparacion']).' puntos';
        }
        if ($f['sensibilidad_precio'] != 0) {
            $lineas[] = 'Sensibilidad al precio: '.($f['sensibilidad_precio'] > 0 ? '+' : '−').round(abs($f['sensibilidad_precio']), 1);
        }
        foreach (['descuento_pct' => 'Descuento de promoción: %d %%', 'sin_repuesto_pct' => 'Módulos que no se consiguen: %d %%', 'dias_proveedor' => 'Demora de proveedores: %d días',
            'ausentismo_pct' => 'Ausentismo extra: %d %%', 'pago_diferido_pct' => 'Cobros que quedan pendientes: +%d %%'] as $k => $fmt) {
            if ($f[$k] > 0) {
                $lineas[] = sprintf($fmt, $f[$k]);
            }
        }
        if ($f['gasto_diario'] > 0) {
            $lineas[] = 'Gasto operativo extra: $ '.number_format($f['gasto_diario'], 0, ',', '.').' por día abierto';
        }
        if ($f['regalos_pct'] > 0) {
            $lineas[] = "Compras de regalo (equipos y accesorios, un producto más): {$f['regalos_pct']} %";
        }
        if ($f['medio_preferido'] !== null && $f['medio_pct'] > 0) {
            $lineas[] = 'Pagan con '.['tarjeta' => 'tarjeta', 'transferencia' => 'transferencia', 'efectivo' => 'efectivo'][$f['medio_preferido']].": {$f['medio_pct']} % de los que no tenían preferencia";
        }
        if ($f['solo_efectivo']) {
            $lineas[] = 'Solo se cobra en efectivo';
        }
        if ($f['sistema_caido']) {
            $lineas[] = 'Sistema caído: no se registran operaciones';
        }

        return $lineas;
    }

    public static function paraFormulario(): array
    {
        return [
            'grupos' => collect(self::GRUPOS)->map(fn ($t, $k) => ['valor' => $k, 'texto' => $t])->values()->all(),
            'condiciones' => collect(self::CONDICIONES)->map(fn ($c, $k) => ['valor' => $k, 'texto' => $c['texto'], 'grupo' => $c['grupo'], 'eje' => self::eje($k),
                'descripcion' => $c['descripcion'], 'opciones' => isset($c['opciones']) ? collect($c['opciones'])->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values()->all() : null,
                // R11: antes se llamaba «valor» y pisaba la clave de la condición (mismo índice del
                // arreglo), por eso la interfaz mandaba el texto y el alta de escenarios daba 422.
                'campo_valor' => $c['valor'] ?? null])->values()->all(),
        ];
    }
}
