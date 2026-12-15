<?php

namespace App\Support\Proveedores;

use App\Models\Divisa;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Divisas as EsquemaDivisas;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Divisas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Costo en pesos de un artículo a partir de su proveedor:
 *   precio del proveedor (en su moneda) × valor actual de la divisa en pesos × Π (1 + gasto % / 100)
 * Los gastos se encadenan en orden (envío, después la comisión sobre producto + envío). Moneda null = pesos.
 * Se calcula en vivo: cambia cuando se carga un valor nuevo de la divisa. Sin precio de proveedor (o sin valor de la
 * divisa) se usa el último costo del historial (App\Support\Finanzas\Costos). Nunca float: bcmath.
 */
final class CostosProveedor
{
    private const ESCALA = 10;

    /** Factor de los gastos encadenados («1.1810…»). @param iterable<array{porcentaje: mixed}|object> $gastos */
    public static function factor(iterable $gastos): string
    {
        $factor = '1';
        foreach ($gastos as $g) {
            $porcentaje = (string) (is_array($g) ? $g['porcentaje'] : $g->porcentaje);
            $factor = bcmul($factor, bcadd('1', bcdiv($porcentaje, '100', self::ESCALA), self::ESCALA), self::ESCALA);
        }

        return $factor;
    }

    /** Pesos por 1 unidad de la moneda (null = la divisa no existe, está inactiva o no tiene valor). */
    public static function cotizacion(?string $moneda): ?string
    {
        if ($moneda === null || $moneda === '' || $moneda === Divisas::PRINCIPAL) {
            return '1';
        }
        if (! EsquemaDivisas::migrada()) {
            return null;
        }
        $divisa = Divisa::query()->where('codigo', $moneda)->where('activa', true)->first();

        return $divisa ? Divisas::valorActual($divisa) : null;
    }

    /** precio × cotización × factor, redondeado a centavos. */
    public static function aPesos(string $precio, string $cotizacion, string $factor): string
    {
        $exacto = bcmul(bcmul($precio, $cotizacion, self::ESCALA), $factor, self::ESCALA);

        return bcadd($exacto, bccomp($exacto, '0', self::ESCALA) < 0 ? '-0.005' : '0.005', 2);
    }

    /**
     * Costo actual en pesos de cada artículo: el del proveedor preferido (o el único con precio) convertido; si no
     * hay, el último del historial.
     *
     * @param  list<int>  $ids
     * @return array<int, string> id => costo en pesos
     */
    public static function actuales(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $historial = Costos::actuales('articulo', $ids);
        if (! ProveedoresMoneda::migrada()) {
            return $historial;
        }

        $costos = $historial;
        foreach (self::vinculos($ids)->unique('articulo') as $v) {
            if ($v->pesos !== null) {
                $costos[(int) $v->articulo] = $v->pesos;
            }
        }

        return $costos;
    }

    /**
     * Costo de cada proveedor con precio cargado: en su moneda y en pesos (null = falta el valor de la divisa).
     *
     * @param  list<int>  $ids
     * @return array<int, array<int, array{moneda: string, precio: string, pesos: ?string}>> artículo => proveedor => costo
     */
    public static function porProveedor(array $ids): array
    {
        if ($ids === [] || ! ProveedoresMoneda::migrada()) {
            return [];
        }
        $costos = [];
        foreach (self::vinculos($ids) as $v) {
            $costos[(int) $v->articulo][(int) $v->proveedor] = ['moneda' => $v->moneda ?: Divisas::PRINCIPAL, 'precio' => Dinero::normalizar($v->precio), 'pesos' => $v->pesos];
        }

        return $costos;
    }

    /**
     * Vínculos con precio de cada artículo, el preferido primero, con el costo en pesos.
     *
     * @param  list<int>  $ids
     * @return Collection<int, object{articulo: int, proveedor: int, moneda: ?string, precio: string, pesos: ?string}>
     */
    private static function vinculos(array $ids): Collection
    {
        $vinculos = DB::table('articulo_proveedor')->join('proveedores', 'proveedores.id', '=', 'articulo_proveedor.proveedor_id')
            ->whereIn('articulo_proveedor.articulo_inventario_id', $ids)->whereNotNull('articulo_proveedor.coste_usdt')
            ->orderByDesc('articulo_proveedor.preferido')->orderBy('articulo_proveedor.id')
            ->get(['articulo_proveedor.articulo_inventario_id as articulo', 'articulo_proveedor.coste_usdt as precio', 'proveedores.id as proveedor', 'proveedores.moneda']);

        $proveedores = $vinculos->pluck('moneda', 'proveedor');
        $factores = DB::table('proveedor_gastos')->whereIn('proveedor_id', $proveedores->keys())->orderBy('orden')->orderBy('id')->get()
            ->groupBy('proveedor_id')->map(fn ($g) => self::factor($g));
        $cotizaciones = $proveedores->unique()->mapWithKeys(fn ($m) => [(string) $m => self::cotizacion($m)]);

        return $vinculos->each(function (object $v) use ($cotizaciones, $factores) {
            $cotizacion = $cotizaciones[(string) $v->moneda] ?? null;
            $v->pesos = $cotizacion === null ? null : self::aPesos(Dinero::normalizar($v->precio), $cotizacion, $factores[$v->proveedor] ?? '1');
        });
    }
}
