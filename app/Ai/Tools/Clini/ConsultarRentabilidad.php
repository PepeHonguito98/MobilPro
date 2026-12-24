<?php

namespace App\Ai\Tools\Clini;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Rentabilidad;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Stringable;

/**
 * Rentabilidad (pantalla Rentabilidad, `finanzas.costos`): margen de contribución de las reparaciones entregadas por
 * técnico, por orden y por cliente, y de las ventas por vendedor. El nombre de los clientes, solo con «Tiene datos de
 * clientes».
 */
class ConsultarRentabilidad extends Herramienta
{
    private const LIMITE = 10;

    protected function capacidad(): string
    {
        return 'finanzas.costos';
    }

    public function description(): Stringable|string
    {
        return 'Rentabilidad de un período (sin fechas, este mes): margen de contribución (ingreso menos repuestos y costos) de las '
            .'reparaciones entregadas por técnico, las órdenes y los clientes que más dejaron, y el de las ventas por vendedor. No '
            .'descuenta gastos generales ni sueldos.';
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
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $r = Rentabilidad::resumen($ini, $fin, self::LIMITE);
        $v = Rentabilidad::ventasPorVendedor($ini, $fin);
        $f = fn (string $x) => Dinero::formatear($x);
        $fila = fn (array $x, string $nombre) => "- {$nombre}: {$x['cantidad']} · ingreso {$f($x['ingreso'])}, costo {$f($x['costo'])}, margen {$f($x['margen'])}";

        $lineas = ['Rentabilidad del '.$desde->format('d/m/Y').' al '.$hasta->format('d/m/Y').' (margen de contribución, sin gastos generales ni sueldos):'];
        $lineas[] = $r['tecnicos'] === [] ? 'No hubo reparaciones entregadas.' : 'Reparaciones por técnico (cantidad de órdenes):';
        foreach ($r['tecnicos'] as $t) {
            $lineas[] = $fila($t, $t['nombre']);
        }
        if ($r['ordenes'] !== []) {
            $lineas[] = 'Órdenes que más dejaron:';
            foreach ($r['ordenes'] as $o) {
                $lineas[] = "- {$o['numero']}: ingreso {$f($o['ingreso'])}, costo {$f($o['costo'])}, margen {$f($o['margen'])}".($o['sin_costo'] ? ' (algún repuesto sin costo)' : '');
            }
        }
        if ($r['clientes'] !== []) {
            $lineas[] = 'Clientes que más dejaron en reparaciones:';
            foreach ($r['clientes'] as $c) {
                $lineas[] = $fila($c, $this->privado ? $c['nombre'] : 'cliente id '.($c['id'] ?? '—'));
            }
        }
        $lineas[] = $v['vendedores'] === [] ? 'No hubo ventas.' : 'Ventas por vendedor (cantidad de ventas):';
        foreach ($v['vendedores'] as $x) {
            $lineas[] = $fila($x, $x['nombre']);
        }
        if ($r['sin_costo'] > 0 || $v['sin_costo'] > 0) {
            $lineas[] = "Sin costo registrado: {$r['sin_costo']} órdenes y {$v['sin_costo']} ventas (su margen real es menor; no se estima).";
        }

        return implode("\n", $lineas);
    }
}
