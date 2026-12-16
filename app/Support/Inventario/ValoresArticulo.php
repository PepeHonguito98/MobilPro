<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Divisas;
use App\Support\Proveedores\CostosProveedor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Precio de venta y costo de un artículo cargados desde el «Modo edición» de la tabla o desde el recuento (Socio y
 * Programador, «inventario.valores»).
 *
 * El costo se carga según el proveedor: si el artículo tiene un proveedor preferido con moneda (una divisa, ej. CHINA
 * en USDT) se guarda su precio en esa moneda (articulo_proveedor.coste_usdt) y el costo en pesos se calcula en vivo
 * (CostosProveedor); si no, se registra en pesos en el historial de costos (Costos).
 */
final class ValoresArticulo
{
    public static function precio(ArticuloInventario $articulo, mixed $valor, User $usuario, string $campo = 'valor'): void
    {
        $nuevo = Dinero::desdeEntrada($valor);
        if ($nuevo === null) {
            throw ValidationException::withMessages([$campo => 'Precio inválido: un número de hasta 2 decimales (ej. 15000 o 15000,50).']);
        }
        DB::transaction(function () use ($articulo, $nuevo, $usuario) {
            $a = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            $anterior = Dinero::normalizar((string) ($a->getRawOriginal('precio_venta') ?? '0'));
            if (Dinero::comparar($anterior, $nuevo) === 0) {
                return;
            }
            $a->update(['precio_venta' => $nuevo]);
            RegistroActividad::registrar('inventario', 'precio_cambiado', 'info', 'Precio de '.NombreArticulo::para($a)['texto'].": \${$anterior} → \${$nuevo}",
                ['usuario' => $usuario, 'sujeto' => $a]);
        });
    }

    public static function costo(ArticuloInventario $articulo, mixed $valor, User $usuario, string $campo = 'valor'): void
    {
        $nuevo = Dinero::desdeEntrada($valor);
        if ($nuevo === null) {
            throw ValidationException::withMessages([$campo => 'Costo inválido: un número de hasta 2 decimales (ej. 6,27).']);
        }
        DB::transaction(function () use ($articulo, $nuevo, $usuario) {
            $a = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            $vinculo = self::vinculos([$a->id])[$a->id] ?? null;
            $nombre = NombreArticulo::para($a)['texto'];
            if ($vinculo !== null) {
                $anterior = $vinculo['valor'] ?? '—';
                DB::table('articulo_proveedor')->where('id', $vinculo['id'])->update(['coste_usdt' => $nuevo, 'updated_at' => now()]);
                RegistroActividad::registrar('inventario', 'costo_cambiado', 'info',
                    "Costo de {$nombre} ({$vinculo['proveedor']}): {$vinculo['moneda']} {$anterior} → {$vinculo['moneda']} {$nuevo}", ['usuario' => $usuario, 'sujeto' => $a]);

                return;
            }
            $anterior = Costos::actuales('articulo', [$a->id])[$a->id] ?? null;
            if ($anterior !== null && Dinero::comparar($anterior, $nuevo) === 0) {
                return;
            }
            Costos::registrar('articulo', $a->id, $nuevo, $usuario);
            RegistroActividad::registrar('inventario', 'costo_cambiado', 'info', "Costo de {$nombre}: \$".($anterior ?? '—')." → \${$nuevo}",
                ['usuario' => $usuario, 'sujeto' => $a]);
        });
    }

    /** Elige de qué proveedor sale el costo del artículo (uno de los que ya tiene cargados). */
    public static function elegirProveedor(ArticuloInventario $articulo, int $proveedorId, User $usuario): string
    {
        return DB::transaction(function () use ($articulo, $proveedorId, $usuario) {
            $a = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            $elegido = $a->proveedores->firstWhere('id', $proveedorId)
                ?? throw ValidationException::withMessages(['proveedor_id' => 'Ese proveedor no está cargado en el producto.']);
            if ((bool) $elegido->pivot->preferido && $a->proveedores->where('pivot.preferido', true)->count() === 1) {
                return $elegido->nombre;
            }
            DB::table('articulo_proveedor')->where('articulo_inventario_id', $a->id)
                ->update(['preferido' => DB::raw('CASE WHEN proveedor_id = '.$proveedorId.' THEN TRUE ELSE FALSE END'), 'updated_at' => now()]);
            $a->unsetRelations();
            RegistroActividad::registrar('inventario', 'proveedor_elegido', 'info', 'Proveedor elegido: '.NombreArticulo::para($a)['texto'],
                ['usuario' => $usuario, 'sujeto' => $a]);

            return $elegido->nombre;
        });
    }

    /**
     * Datos para editar: precio, costo en la moneda en que se carga (la del proveedor o pesos), costo en pesos y ganancia.
     *
     * @param  list<int>  $ids
     * @return array<int, array{precio: ?string, costo_moneda: string, costo_valor: ?string, costo_proveedor: ?string, costo: ?string, ganancia: ?string, ganancia_pct: ?string, aviso: ?string}>
     */
    public static function edicion(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $vinculos = self::vinculos($ids);
        $pesos = CostosProveedor::actuales($ids);
        $historial = Costos::actuales('articulo', $ids);
        $precios = DB::table('articulos_inventario')->whereIn('id', $ids)->pluck('precio_venta', 'id');
        $cotizaciones = collect($vinculos)->pluck('moneda')->unique()->mapWithKeys(fn (string $m) => [$m => CostosProveedor::cotizacion($m)]);
        $res = [];
        foreach ($ids as $id) {
            $v = $vinculos[$id] ?? null;
            $precio = isset($precios[$id]) ? Dinero::normalizar((string) $precios[$id]) : null;
            $costo = $pesos[$id] ?? null;
            // Con proveedor en divisa sin precio cargado o sin valor de la divisa, el costo en pesos no es el del proveedor.
            $sinCotizacion = $v !== null && $v['valor'] !== null && $cotizaciones[$v['moneda']] === null;
            $res[$id] = [
                'precio' => $precio,
                'costo_moneda' => $v['moneda'] ?? Divisas::PRINCIPAL,
                'costo_valor' => $v !== null ? $v['valor'] : ($historial[$id] ?? null),
                'costo_proveedor' => $v['proveedor'] ?? null,
                ...self::ganancia($precio, $costo),
                'aviso' => $sinCotizacion ? "Cargá el valor de {$v['moneda']} en Divisas para ver el costo en pesos." : null,
            ];
        }

        return $res;
    }

    /** @return array{costo: ?string, ganancia: ?string, ganancia_pct: ?string} ganancia % sobre el costo */
    public static function ganancia(mixed $precio, ?string $costo): array
    {
        if ($costo === null || $precio === null) {
            return ['costo' => $costo, 'ganancia' => null, 'ganancia_pct' => null];
        }
        $ganancia = Dinero::restar(Dinero::normalizar((string) $precio), $costo);

        return ['costo' => $costo, 'ganancia' => $ganancia,
            'ganancia_pct' => Dinero::esPositivo($costo) ? bcdiv(bcmul($ganancia, '100', 4), $costo, 1) : null];
    }

    /**
     * Vínculo preferido con un proveedor en divisa, por artículo.
     *
     * @param  list<int>  $ids
     * @return array<int, array{id: int, moneda: string, valor: ?string, proveedor: string}>
     */
    private static function vinculos(array $ids): array
    {
        if (! ProveedoresMoneda::migrada()) {
            return [];
        }

        return DB::table('articulo_proveedor')->join('proveedores', 'proveedores.id', '=', 'articulo_proveedor.proveedor_id')
            ->whereIn('articulo_proveedor.articulo_inventario_id', $ids)->where('articulo_proveedor.preferido', true)
            ->whereNotNull('proveedores.moneda')->where('proveedores.moneda', '!=', Divisas::PRINCIPAL)
            ->orderBy('articulo_proveedor.id')
            ->get(['articulo_proveedor.id', 'articulo_proveedor.articulo_inventario_id as articulo', 'articulo_proveedor.coste_usdt', 'proveedores.moneda', 'proveedores.nombre'])
            ->unique('articulo')
            ->mapWithKeys(fn ($v) => [(int) $v->articulo => ['id' => (int) $v->id, 'moneda' => (string) $v->moneda,
                'valor' => $v->coste_usdt !== null ? Dinero::normalizar((string) $v->coste_usdt) : null, 'proveedor' => (string) $v->nombre]])
            ->all();
    }
}
