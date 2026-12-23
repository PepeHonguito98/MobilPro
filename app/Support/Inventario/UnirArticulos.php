<?php

namespace App\Support\Inventario;

use App\Models\ArticuloFoto;
use App\Models\ArticuloInventario;
use App\Models\OrdenReparacion;
use App\Models\PedidoImportador;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\ArticuloFotos;
use App\Support\Esquema\Pedidos as EsquemaPedidos;
use App\Support\Esquema\PedidosImportador;
use App\Support\Esquema\PreciosCompetencia;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Costos;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Une un producto cargado dos veces (ej. uno por proveedor) en un solo artículo:
 * - el stock de la copia pasa con dos movimientos (Stock::mover): salida de una, ingreso en el otro;
 * - se suma lo que está en camino y se juntan proveedores y modelos compatibles;
 * - la copia NO se borra: queda inactiva. Ventas, órdenes y movimientos anteriores la siguen mostrando.
 *
 * simular() dice qué haría y qué lo impide, sin escribir nada.
 */
final class UnirArticulos
{
    /** Órdenes que ya no pueden devolver un repuesto al stock. */
    private const ORDENES_TERMINADAS = ['entregado', 'cancelado'];

    /**
     * @return array{impedimentos: list<string>, avisos: list<string>, precio: ?string, stock: int, en_camino: int, stock_minimo: int,
     *     elegido: ?int, proveedores: array<int, array{nombre: string, coste_usdt: ?string, referencia: ?string, observaciones: ?string}>,
     *     principal: ?int, dispositivos: array<int, string>}
     */
    public static function simular(ArticuloInventario $queda, ArticuloInventario $copia, ?string $precio = null): array
    {
        $precios = [self::precio($queda), self::precio($copia)];
        $nuevo = $precio === null ? ($precios[0] === $precios[1] ? $precios[0] : null) : Dinero::desdeEntrada($precio);
        $proveedores = self::proveedores($queda) + self::proveedores($copia);
        foreach (self::proveedores($copia) as $id => $p) {
            $proveedores[$id]['coste_usdt'] ??= $p['coste_usdt'];
        }

        return [
            'impedimentos' => self::impedimentos($queda, $copia, $nuevo, $precio),
            'avisos' => self::avisos($queda, $copia),
            'precio' => $nuevo,
            'stock' => $queda->stock + $copia->stock,
            'en_camino' => $queda->en_camino + $copia->en_camino,
            'stock_minimo' => max($queda->stock_minimo, $copia->stock_minimo),
            'elegido' => self::elegido($queda, $copia, $proveedores),
            'proveedores' => $proveedores,
            'principal' => self::principal($queda) ?? self::principal($copia),
            'dispositivos' => $queda->dispositivos->pluck('modelo', 'id')->all() + $copia->dispositivos->pluck('modelo', 'id')->all(),
        ];
    }

    /** @throws ValidationException si algo impide unirlos (no cambia nada) */
    public static function unir(ArticuloInventario $queda, ArticuloInventario $copia, ?string $precio, ?User $usuario = null): ArticuloInventario
    {
        return DB::transaction(function () use ($queda, $copia, $precio, $usuario) {
            $filas = ArticuloInventario::query()->whereIn('id', [$queda->id, $copia->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $q = $filas[$queda->id];
            $c = $filas[$copia->id];
            $plan = self::simular($q, $c, $precio);
            if ($plan['impedimentos'] !== []) {
                throw ValidationException::withMessages(['articulo' => $plan['impedimentos']]);
            }

            if ($c->stock > 0) {
                // Stock por proveedor: cada renglón de la copia pasa al mismo proveedor del que queda.
                $renglones = StockProveedores::migrada() ? Stock::porProveedor($c->id, (int) $c->stock) : [Stock::AUTOMATICO => (int) $c->stock];
                foreach ($renglones as $clave => $cantidad) {
                    if ($cantidad <= 0) {
                        continue;
                    }
                    $proveedor = StockProveedores::migrada() ? Stock::proveedorDeClave((string) $clave) : Stock::AUTOMATICO;
                    Stock::mover($c, -$cantidad, 'ajuste_manual', null, $usuario, "Unido al artículo n.º {$q->id}: era el mismo producto", proveedor: $proveedor);
                    Stock::mover($q, $cantidad, 'ajuste_manual', null, $usuario, "Stock del artículo n.º {$c->id}, que era el mismo producto", proveedor: $proveedor);
                }
            }
            $anterior = self::precio($q);
            $q->update(['precio_venta' => $plan['precio'], 'en_camino' => $plan['en_camino'], 'stock_minimo' => $plan['stock_minimo']]);
            $c->update(['en_camino' => 0, 'activo' => false]);
            // Las listas de la competencia comparan con el que queda.
            if (PreciosCompetencia::migrada()) {
                DB::table('precios_competencia')->where('articulo_inventario_id', $c->id)->update(['articulo_inventario_id' => $q->id]);
            }
            // Lo que la copia tenía pedido a importadores (su «En camino», que ya pasó al que queda) llega al que queda.
            if (PedidosImportador::migrada()) {
                DB::table('pedido_importador_items')->where('articulo_inventario_id', $c->id)
                    ->whereIn('pedido_id', DB::table('pedidos_importador')->whereIn('estado', PedidoImportador::ABIERTOS)->select('id'))
                    ->update(['articulo_inventario_id' => $q->id]);
            }
            $q->proveedores()->sync(collect($plan['proveedores'])->map(fn (array $p, int $id) => [
                'coste_usdt' => $p['coste_usdt'], 'referencia' => $p['referencia'], 'observaciones' => $p['observaciones'], 'preferido' => $id === $plan['elegido'],
            ])->all());
            $q->guardarCompatibilidades($plan['principal'], array_keys($plan['dispositivos']), 'union');

            $q->unsetRelations();
            RegistroActividad::registrar('inventario', 'articulos_unidos', 'info', 'Producto repetido unido: '.NombreArticulo::para($q)['texto'], [
                'usuario' => $usuario, 'sujeto' => $q,
                'descripcion' => "El n.º {$c->id} pasó al n.º {$q->id} y quedó inactivo. Precio: \${$anterior} → \${$plan['precio']}. Stock: {$q->stock}.",
            ]);

            return $q;
        });
    }

    /** @return list<string> */
    private static function impedimentos(ArticuloInventario $queda, ArticuloInventario $copia, ?string $nuevo, ?string $pedido): array
    {
        if ($queda->id === $copia->id) {
            return ['Son el mismo artículo.'];
        }
        $mismosModelos = $queda->dispositivos->pluck('id')->intersect($copia->dispositivos->pluck('id'))->isNotEmpty();

        return array_keys(array_filter([
            'Los dos artículos tienen que estar activos.' => ! $queda->activo || ! $copia->activo,
            'No son el mismo producto: cambia la categoría, la calidad, el color o el marco.' => ($queda->categoria ?? 'modulo') !== ($copia->categoria ?? 'modulo')
                || $queda->calidad !== $copia->calidad || $queda->color !== $copia->color || $queda->con_marco !== $copia->con_marco,
            'No comparten ningún modelo compatible.' => ! $mismosModelos,
            'Alguno tiene stock negativo: corregilo antes.' => $queda->stock < 0 || $copia->stock < 0,
            'Hay un recuento de stock abierto en esa categoría: cerralo antes.' => Recuentos::abierto($queda->categoria ?? 'modulo') !== null,
            'La copia está en una orden sin terminar.' => OrdenReparacion::query()->whereNotIn('estado', self::ORDENES_TERMINADAS)
                ->whereHas('repuestos', fn ($r) => $r->where('articulo_inventario_id', $copia->id)->whereNull('devuelto_at'))->exists(),
            'La copia está en un pedido abierto de un cliente.' => EsquemaPedidos::migrada() && DB::table('pedido_items')->join('pedidos', 'pedidos.id', '=', 'pedido_items.pedido_id')
                ->where('pedidos.estado', 'abierto')->where('pedido_items.articulo_inventario_id', $copia->id)->exists(),
            'Tienen distinto precio de venta: indicá cuál queda con --precio.' => $pedido === null && $nuevo === null,
            'Precio inválido: un número de hasta 2 decimales.' => $pedido !== null && $nuevo === null,
        ]));
    }

    /** Lo que no se pasa solo y conviene mirar. @return list<string> */
    private static function avisos(ArticuloInventario $queda, ArticuloInventario $copia): array
    {
        $costos = Costos::actuales('articulo', [$queda->id, $copia->id]);

        return array_keys(array_filter([
            'La copia tiene un costo en pesos cargado a mano, que no se pasa.' => isset($costos[$copia->id]) && ! isset($costos[$queda->id]),
            'La copia tiene fotos, que no se pasan.' => ArticuloFotos::migrada() && ArticuloFoto::query()->where('articulo_inventario_id', $copia->id)->exists(),
        ]));
    }

    /** El que ya estaba elegido; si no tiene costo cargado, el elegido de la copia cuando sí lo tiene. */
    private static function elegido(ArticuloInventario $queda, ArticuloInventario $copia, array $proveedores): ?int
    {
        $elegidos = array_values(array_filter(array_map(
            fn (ArticuloInventario $a) => $a->proveedores->first(fn ($p) => (bool) $p->pivot->preferido)?->id, [$queda, $copia])));
        foreach ($elegidos as $id) {
            if ($proveedores[$id]['coste_usdt'] !== null) {
                return $id;
            }
        }

        return $elegidos[0] ?? null;
    }

    /** @return array<int, array{nombre: string, coste_usdt: ?string, referencia: ?string, observaciones: ?string}> */
    private static function proveedores(ArticuloInventario $a): array
    {
        return $a->proveedores->mapWithKeys(fn ($p) => [$p->id => [
            'nombre' => $p->nombre, 'coste_usdt' => $p->pivot->coste_usdt === null ? null : Dinero::normalizar((string) $p->pivot->coste_usdt),
            'referencia' => $p->pivot->referencia, 'observaciones' => $p->pivot->observaciones,
        ]])->all();
    }

    private static function principal(ArticuloInventario $a): ?int
    {
        return $a->dispositivos->first(fn ($d) => (bool) $d->pivot->principal)?->id;
    }

    private static function precio(ArticuloInventario $a): string
    {
        return Dinero::normalizar((string) ($a->getRawOriginal('precio_venta') ?? '0'));
    }
}
