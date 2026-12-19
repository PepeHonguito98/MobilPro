<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Esquema\StockProveedores;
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
 *
 * Precio por proveedor (con la migración de stock por proveedor): cada proveedor tiene su precio de venta
 * (articulo_proveedor.precio_venta). El del proveedor principal (preferido) es el precio del artículo: cambiar uno
 * cambia el otro, y elegir otro preferido trae su precio.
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
            // El precio del artículo es el de su proveedor principal: se guarda también ahí.
            if (StockProveedores::migrada() && ($principal = Stock::proveedorPrincipal($a->id)) !== null) {
                DB::table('articulo_proveedor')->where('articulo_inventario_id', $a->id)->where('proveedor_id', $principal)
                    ->update(['precio_venta' => $nuevo, 'updated_at' => now()]);
            }
            RegistroActividad::registrar('inventario', 'precio_cambiado', 'info', 'Precio de '.NombreArticulo::para($a)['texto'].": \${$anterior} → \${$nuevo}",
                ['usuario' => $usuario, 'sujeto' => $a]);
        });
    }

    /**
     * Precio de venta con un proveedor del artículo. Si es el principal, también es el precio del artículo.
     */
    public static function precioProveedor(ArticuloInventario $articulo, int $proveedorId, mixed $valor, User $usuario, string $campo = 'precio'): void
    {
        StockProveedores::migrada() ?: throw ValidationException::withMessages([$campo => 'Esta base todavía no tiene los precios por proveedor.']);
        $nuevo = Dinero::desdeEntrada($valor);
        if ($nuevo === null) {
            throw ValidationException::withMessages([$campo => 'Precio inválido: un número de hasta 2 decimales (ej. 15000 o 15000,50).']);
        }
        DB::transaction(function () use ($articulo, $proveedorId, $nuevo, $usuario, $campo) {
            $a = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            $vinculo = DB::table('articulo_proveedor')->where('articulo_inventario_id', $a->id)->where('proveedor_id', $proveedorId)->first()
                ?? throw ValidationException::withMessages([$campo => 'Ese proveedor no está cargado en el producto.']);
            $anterior = $vinculo->precio_venta !== null ? Dinero::normalizar((string) $vinculo->precio_venta) : null;
            if ($anterior !== null && Dinero::comparar($anterior, $nuevo) === 0) {
                return;
            }
            DB::table('articulo_proveedor')->where('id', $vinculo->id)->update(['precio_venta' => $nuevo, 'updated_at' => now()]);
            if (Stock::proveedorPrincipal($a->id) === $proveedorId) {
                $a->update(['precio_venta' => $nuevo]);
            }
            $proveedor = DB::table('proveedores')->where('id', $proveedorId)->value('nombre');
            RegistroActividad::registrar('inventario', 'precio_cambiado', 'info',
                'Precio de '.NombreArticulo::para($a)['texto']." con {$proveedor}: \$".($anterior ?? '—')." → \${$nuevo}", ['usuario' => $usuario, 'sujeto' => $a]);
        });
    }

    /**
     * Agrega al artículo cualquier proveedor del registro (o uno recién creado), con su precio de venta opcional. Si el
     * artículo no tenía proveedores, este queda como el preferido. El precio solo con «inventario.valores».
     */
    public static function agregarProveedor(ArticuloInventario $articulo, int $proveedorId, mixed $precio, User $usuario): string
    {
        StockProveedores::migrada() ?: throw ValidationException::withMessages(['proveedor_id' => 'Esta base todavía no tiene los precios por proveedor.']);
        $nombre = DB::table('proveedores')->where('id', $proveedorId)->value('nombre')
            ?? throw ValidationException::withMessages(['proveedor_id' => 'El proveedor elegido ya no existe: elegí otro.']);
        $conPrecio = $precio !== null && trim((string) $precio) !== '';
        if ($conPrecio && ! $usuario->can('inventario.valores')) {
            throw ValidationException::withMessages(['precio' => 'No tenés permiso para cambiar precios de venta: dejalo vacío.']);
        }
        DB::transaction(function () use ($articulo, $proveedorId, $precio, $conPrecio, $usuario, $nombre) {
            $a = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            if (DB::table('articulo_proveedor')->where('articulo_inventario_id', $a->id)->where('proveedor_id', $proveedorId)->exists()) {
                throw ValidationException::withMessages(['proveedor_id' => "«{$nombre}» ya es proveedor de este artículo."]);
            }
            $sinProveedores = ! DB::table('articulo_proveedor')->where('articulo_inventario_id', $a->id)->exists();
            DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $a->id, 'proveedor_id' => $proveedorId, 'preferido' => $sinProveedores,
                'created_at' => now(), 'updated_at' => now()]);
            if ($conPrecio) {
                self::precioProveedor($a, $proveedorId, $precio, $usuario);
            }
            RegistroActividad::registrar('inventario', 'proveedor_agregado', 'info', 'Proveedor agregado a '.NombreArticulo::para($a)['texto'].": {$nombre}",
                ['usuario' => $usuario, 'sujeto' => $a]);
        });

        return $nombre;
    }

    /**
     * Pasa unidades de un proveedor a otro del mismo artículo (null = «Sin proveedor»): una salida y una entrada
     * «Cambio de proveedor». El total no cambia.
     */
    public static function pasarStock(ArticuloInventario $articulo, ?int $de, ?int $a, int $cantidad, string $motivo, User $usuario): void
    {
        StockProveedores::migrada() ?: throw ValidationException::withMessages(['cantidad' => 'Esta base todavía no tiene el stock por proveedor.']);
        $motivo = trim($motivo);
        if ($de === $a) {
            throw ValidationException::withMessages(['a' => 'Elegí otro proveedor: es el mismo.']);
        }
        if ($cantidad < 1) {
            throw ValidationException::withMessages(['cantidad' => 'Indicá cuántas unidades pasan.']);
        }
        if ($motivo === '') {
            throw ValidationException::withMessages(['motivo' => 'Indicá el motivo.']);
        }
        foreach ([$de, $a] as $id) {
            if ($id !== null && ! DB::table('proveedores')->where('id', $id)->exists()) {
                throw ValidationException::withMessages(['a' => 'Ese proveedor no existe.']);
            }
        }
        DB::transaction(function () use ($articulo, $de, $a, $cantidad, $motivo, $usuario) {
            $art = ArticuloInventario::query()->lockForUpdate()->findOrFail($articulo->id);
            $nombre = fn (?int $id) => $id === null ? 'Sin proveedor' : (string) DB::table('proveedores')->where('id', $id)->value('nombre');
            $texto = mb_substr("{$nombre($de)} → {$nombre($a)}: {$motivo}", 0, 255);
            Stock::mover($art, -$cantidad, 'cambio_proveedor', null, $usuario, $texto, 'cantidad', $de);
            Stock::mover($art, $cantidad, 'cambio_proveedor', null, $usuario, $texto, 'cantidad', $a);
            // Si el destino es un proveedor que el artículo no tenía, queda vinculado (sin costo ni precio todavía).
            if ($a !== null && ! DB::table('articulo_proveedor')->where('articulo_inventario_id', $art->id)->where('proveedor_id', $a)->exists()) {
                DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $art->id, 'proveedor_id' => $a, 'preferido' => false,
                    'created_at' => now(), 'updated_at' => now()]);
            }
            RegistroActividad::registrar('inventario', 'stock_cambio_proveedor', 'info',
                "{$cantidad} × ".NombreArticulo::para($art)['texto'].": {$texto}", ['usuario' => $usuario, 'sujeto' => $art]);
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
            // El precio del artículo pasa a ser el de este proveedor (si tiene uno cargado).
            if (StockProveedores::migrada() && $elegido->pivot->precio_venta !== null
                && Dinero::comparar(Dinero::normalizar((string) $elegido->pivot->precio_venta), Dinero::normalizar((string) ($a->getRawOriginal('precio_venta') ?? '0'))) !== 0) {
                $a->update(['precio_venta' => Dinero::normalizar((string) $elegido->pivot->precio_venta)]);
            }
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
