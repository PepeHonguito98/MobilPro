<?php

namespace App\Ai\Tools\Clini;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa0Contable;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Informes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Stringable;

/**
 * Informe del período (`analisis.ver`), con los mismos cálculos que Análisis e Informes: presupuestado, cotizado,
 * aprobado, realizado y facturado; lo cobrado por medio; entradas y salidas de dinero; con `finanzas.costos` el margen de
 * ventas y reparaciones, y con `contabilidad.ver` el estado de resultados.
 */
class InformePeriodo extends Herramienta
{
    protected function capacidad(): string
    {
        return 'analisis.ver';
    }

    public function description(): Stringable|string
    {
        return 'Informe de un período (sin fechas, este mes): presupuestado, cotizado, aprobado, reparaciones entregadas y facturado; lo '
            .'cobrado por medio de pago; entradas y salidas de dinero; el margen de ventas y reparaciones (si la persona ve costos) y el '
            .'resultado contable (si ve la contabilidad). Para comparar, pedí dos períodos por separado.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'desde' => $schema->string()->description('Fecha inicial, AAAA-MM-DD.'),
            'hasta' => $schema->string()->description('Fecha final, AAAA-MM-DD.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $hoy = now(CuentaCorriente::ZONA);
        $desde = Carbon::parse(self::fecha($datos['desde'] ?? null) ?? $hoy->copy()->startOfMonth()->format('Y-m-d'), CuentaCorriente::ZONA);
        $hasta = Carbon::parse(self::fecha($datos['hasta'] ?? null) ?? $hoy->format('Y-m-d'), CuentaCorriente::ZONA);
        if ($hasta->lt($desde)) {
            return 'La fecha final es anterior a la inicial.';
        }
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $f = fn (string $v) => Dinero::formatear($v);
        $p = Indicadores::periodo($desde, $hasta);

        $lineas = ['Informe del '.$desde->format('d/m/Y').' al '.$hasta->format('d/m/Y').':'];
        $lineas[] = "- Presupuestado al recibir: {$p['presupuestado']['ordenes']} órdenes, entre {$f($p['presupuestado']['minimo'])} y {$f($p['presupuestado']['maximo'])}";
        $lineas[] = "- Cotizado: {$p['cotizado']['cantidad']} cotizaciones, {$f($p['cotizado']['total'])} · aprobado: {$p['aprobado']['cantidad']}, {$f($p['aprobado']['total'])}";
        $lineas[] = "- Reparaciones entregadas: {$p['realizado']['cantidad']}, {$f($p['realizado']['total'])}";
        $lineas[] = "- Facturado: {$f($p['facturado']['total'])} (ventas {$f($p['facturado']['ventas'])} en {$p['facturado']['cantidad_ventas']} ventas, "
            ."devoluciones {$f($p['facturado']['devoluciones_ventas'])}; reparaciones {$f($p['facturado']['ordenes'])})";
        $lineas[] = "- Cobrado: {$f($p['cobrado'])}, devuelto {$f($p['devuelto'])}, neto {$f($p['neto'])}"
            .($p['por_medio'] !== [] ? ' · por medio: '.collect($p['por_medio'])->map(fn ($m) => "{$m['nombre']} {$f($m['neto'])}")->implode(', ') : '');

        $flujo = Informes::flujo($ini, $fin);
        $lineas[] = "- Dinero: entró {$f($flujo['entradas'])}, salió {$f($flujo['salidas'])}, neto {$f($flujo['neto'])}"
            .($flujo['por_tipo'] !== [] ? ' · '.collect($flujo['por_tipo'])->map(fn ($t) => "{$t['texto']} {$f($t['neto'])}")->implode(', ') : '');

        if ($this->usuario->can('finanzas.costos')) {
            $m = Informes::margenes($ini, $fin);
            foreach (['ventas' => 'Margen de ventas', 'reparaciones' => 'Margen de reparaciones'] as $clave => $titulo) {
                $x = $m[$clave];
                $lineas[] = "- {$titulo}: ingreso {$f($x['ingreso'])}, costo {$f($x['costo'])}, margen {$f($x['margen'])} ({$x['cantidad']} operaciones"
                    .($x['sin_costo'] > 0 ? ", {$x['sin_costo']} sin costo registrado: el margen real es menor" : '').')';
            }
        }
        if ($this->usuario->can('contabilidad.ver') && Etapa0Contable::migrada()) {
            $r = Contabilidad::resultado($desde->format('Y-m-d'), $hasta->format('Y-m-d'));
            $lineas[] = "- Resultado contable: ingresos {$f($r['ingresos_operativos'])}, costos {$f($r['costos'])}, bruto {$f($r['resultado_bruto'])}, "
                ."gastos {$f($r['gastos'])}, neto {$f($r['resultado_neto'])} (solo lo ya asentado)";
        }

        return implode("\n", $lineas);
    }
}
