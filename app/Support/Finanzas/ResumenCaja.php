<?php

namespace App\Support\Finanzas;

use App\Models\CajaMovimiento;
use App\Support\Avatar\Huerfanos;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\DivisasDinero;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Resumen de la caja de un período (vista normal de Caja). Agrupa los movimientos por su efecto real:
 *
 * - Ingresos reales: cobros de ventas, órdenes y cuentas corrientes.
 * - Cobros de órdenes eliminadas: cobros vigentes de órdenes en la papelera o inexistentes (Huerfanos).
 *   Van aparte de los ingresos reales, pero siguen en el saldo hasta que se reviertan.
 * - Costos de repuestos, mercadería y gastos: todos los gastos y los pagos a proveedores (decisión del
 *   propietario), con el detalle por categoría de gasto.
 * - Retiros del personal (neto de lo devuelto al rendirlos), devoluciones, otros ingresos, otras salidas y
 *   movimientos entre cuentas.
 *
 * Una reversión se suma en el grupo del movimiento que revierte: lo anulado se compensa dentro de su
 * grupo y la suma de los grupos coincide siempre con el resultado del período. Solo lee.
 */
final class ResumenCaja
{
    /** grupo => texto, en el orden en que se muestran. */
    public const GRUPOS = [
        'ingresos_reales' => 'Ingresos reales (cobros)',
        'cobros_eliminadas' => 'Cobros de órdenes eliminadas',
        'otros_ingresos' => 'Otros ingresos',
        'devoluciones' => 'Devoluciones a clientes',
        'costos' => 'Costos de repuestos, mercadería y gastos',
        'retiros' => 'Retiros del personal (a rendir)',
        'otras_salidas' => 'Otras salidas',
        'entre_cuentas' => 'Movimientos entre cuentas',
    ];

    /** Tipos que cuentan como costo de repuestos, mercadería y gastos. */
    public const COSTOS = ['gasto', 'pago_proveedor'];

    /** Grupo de un tipo de movimiento (el del original, si es una reversión). */
    public static function grupoDe(string $tipo, int $sentido): string
    {
        return match (true) {
            in_array($tipo, Caja::COBROS, true) => 'ingresos_reales',
            in_array($tipo, Caja::DEVOLUCIONES, true) => 'devoluciones',
            in_array($tipo, self::COSTOS, true) => 'costos',
            in_array($tipo, ['transferencia', 'acreditacion'], true) => 'entre_cuentas',
            in_array($tipo, ['retiro_personal', 'rendicion_fondos'], true) => 'retiros',
            $sentido > 0 => 'otros_ingresos',
            default => 'otras_salidas',
        };
    }

    /**
     * @param  array{medio: string, tipo: string, usuario: string}  $filtros
     * @return array{grupos: list<array{clave: string, texto: string, entradas: string, salidas: string, neto: string, detalle: list<array{texto: string, neto: string}>}>,
     *     entradas: string, salidas: string, resultado: string}
     */
    public static function calcular(string $ini, string $fin, array $filtros): array
    {
        $grupos = [];
        foreach (self::GRUPOS as $clave => $texto) {
            $grupos[$clave] = ['clave' => $clave, 'texto' => $texto, 'entradas' => '0.00', 'salidas' => '0.00', 'neto' => '0.00', 'detalle' => []];
        }
        $sumar = function (string $grupo, string $entradas, string $salidas) use (&$grupos): void {
            $grupos[$grupo]['entradas'] = Dinero::sumar($grupos[$grupo]['entradas'], $entradas);
            $grupos[$grupo]['salidas'] = Dinero::sumar($grupos[$grupo]['salidas'], $salidas);
        };

        $filas = self::base($ini, $fin, $filtros)
            ->selectRaw('COALESCE(o.tipo, m.tipo) AS tipo_efectivo, COALESCE(o.sentido, m.sentido) AS sentido_original')
            ->selectRaw('SUM(CASE WHEN m.sentido > 0 THEN m.importe ELSE 0 END) AS entradas, SUM(CASE WHEN m.sentido < 0 THEN m.importe ELSE 0 END) AS salidas')
            ->groupByRaw('COALESCE(o.tipo, m.tipo), COALESCE(o.sentido, m.sentido)')->get();
        foreach ($filas as $f) {
            $sumar(self::grupoDe((string) $f->tipo_efectivo, (int) $f->sentido_original), Dinero::normalizar((string) $f->entradas), Dinero::normalizar((string) $f->salidas));
        }

        // Los cobros vigentes de órdenes eliminadas pasan de su grupo al suyo propio (no cambian el total).
        $huerfanos = Huerfanos::consulta()->whereBetween('fecha', [$ini, $fin])
            ->when($filtros['medio'] === 'sin', fn ($w) => $w->whereNull('medio'))
            ->when($filtros['medio'] !== '' && $filtros['medio'] !== 'sin', fn ($w) => $w->where('medio', $filtros['medio']))
            ->when($filtros['tipo'] !== '', fn ($w) => $w->where('tipo', $filtros['tipo']))
            ->when($filtros['usuario'] !== '', fn ($w) => $w->where('user_id', (int) $filtros['usuario']))
            ->toBase()->selectRaw('tipo, SUM(CASE WHEN sentido > 0 THEN importe ELSE 0 END) AS entradas, SUM(CASE WHEN sentido < 0 THEN importe ELSE 0 END) AS salidas')
            ->groupBy('tipo')->get();
        foreach ($huerfanos as $h) {
            $entradas = Dinero::normalizar((string) $h->entradas);
            $salidas = Dinero::normalizar((string) $h->salidas);
            $origen = self::grupoDe((string) $h->tipo, $entradas !== '0.00' ? 1 : -1);
            $sumar($origen, Dinero::negar($entradas), Dinero::negar($salidas));
            $sumar('cobros_eliminadas', $entradas, $salidas);
        }

        $grupos['costos']['detalle'] = self::detalleCostos($ini, $fin, $filtros);

        $entradas = $salidas = '0.00';
        foreach ($grupos as $clave => $g) {
            $grupos[$clave]['neto'] = Dinero::restar($g['entradas'], $g['salidas']);
            $entradas = Dinero::sumar($entradas, $g['entradas']);
            $salidas = Dinero::sumar($salidas, $g['salidas']);
        }

        return ['grupos' => array_values($grupos), 'entradas' => $entradas, 'salidas' => $salidas, 'resultado' => Dinero::restar($entradas, $salidas)];
    }

    /**
     * Costos por categoría de gasto y pagos a proveedores, en neto (lo anulado se compensa).
     *
     * @param  array{medio: string, tipo: string, usuario: string}  $filtros
     * @return list<array{texto: string, neto: string}>
     */
    private static function detalleCostos(string $ini, string $fin, array $filtros): array
    {
        $filas = self::base($ini, $fin, $filtros)
            ->whereRaw('COALESCE(o.tipo, m.tipo) IN (?, ?)', self::COSTOS)
            ->leftJoin('gastos as g', fn ($j) => $j->on(DB::raw('COALESCE(o.id, m.id)'), '=', 'g.caja_movimiento_id'))
            ->leftJoin('gasto_categorias as c', 'c.id', '=', 'g.categoria_id')
            ->selectRaw('COALESCE(o.tipo, m.tipo) AS tipo_efectivo, c.nombre AS categoria')
            ->selectRaw('SUM(CASE WHEN m.sentido > 0 THEN m.importe ELSE 0 END) AS entradas, SUM(CASE WHEN m.sentido < 0 THEN m.importe ELSE 0 END) AS salidas')
            ->groupByRaw('COALESCE(o.tipo, m.tipo), c.nombre')->get();
        $detalle = [];
        foreach ($filas as $f) {
            $texto = $f->tipo_efectivo === 'pago_proveedor' ? 'Pagos a proveedores' : ($f->categoria ?? 'Gastos sin categoría');
            $neto = Dinero::restar(Dinero::normalizar((string) $f->entradas), Dinero::normalizar((string) $f->salidas));
            $detalle[$texto] = Dinero::sumar($detalle[$texto] ?? '0.00', $neto);
        }
        // De mayor a menor salida; lo que quedó en cero (todo anulado) no se muestra.
        $detalle = array_filter($detalle, fn ($neto) => Dinero::comparar($neto, '0') !== 0);
        uasort($detalle, fn ($a, $b) => Dinero::comparar($a, $b));

        return array_map(fn ($texto, $neto) => ['texto' => (string) $texto, 'neto' => $neto], array_keys($detalle), array_values($detalle));
    }

    /** @param  array{medio: string, tipo: string, usuario: string}  $filtros */
    private static function base(string $ini, string $fin, array $filtros): Builder
    {
        $tabla = (new CajaMovimiento)->getTable();

        // En pesos: el dinero en divisa se informa aparte, en su moneda.
        return DivisasDinero::soloPesos(DB::table("{$tabla} as m"), 'm.')->leftJoin("{$tabla} as o", 'o.id', '=', 'm.revierte_id')
            ->whereBetween('m.fecha', [$ini, $fin])
            ->when($filtros['medio'] === 'sin', fn ($w) => $w->whereNull('m.medio'))
            ->when($filtros['medio'] !== '' && $filtros['medio'] !== 'sin', fn ($w) => $w->where('m.medio', $filtros['medio']))
            ->when($filtros['tipo'] !== '', fn ($w) => $w->whereRaw('COALESCE(o.tipo, m.tipo) = ?', [$filtros['tipo']]))
            ->when($filtros['usuario'] !== '', fn ($w) => $w->where('m.user_id', (int) $filtros['usuario']));
    }
}
