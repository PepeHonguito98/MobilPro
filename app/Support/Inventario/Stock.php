<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\User;
use App\Support\Esquema\StockProveedores;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Único lugar donde las operaciones (ventas, reparaciones, devoluciones) cambian stock.
 *
 * Cada cambio: bloquea la fila del artículo o equipo (SELECT … FOR UPDATE), controla que
 * el stock no quede negativo, actualiza el stock y registra el movimiento en
 * inventario_movimientos con stock anterior y posterior, usuario y operación de origen.
 * Debe llamarse dentro de una transacción: si algo falla después, se deshace todo.
 *
 * Módulos (articulos_inventario) y equipos (equipos_venta) se descuentan de su propia
 * tabla: nunca de otra. Un equipo con stock "sin cargar" (NULL) no se puede vender.
 *
 * Stock por proveedor (artículos, con la migración): el artículo guarda el TOTAL y stock_proveedor cuántas unidades
 * hay de cada proveedor (NULL = «Sin proveedor»); el total es siempre la suma. Cada movimiento deja su reparto en
 * inventario_movimiento_proveedores.
 * - Con un proveedor elegido: se mueve solo ese renglón.
 * - Sin elegir: se descuenta del preferido, después de «Sin proveedor» y después de los demás; se suma al preferido.
 * - Al deshacer (devoluciones, anulaciones, reversiones) se pasan los movimientos originales: vuelve a los mismos
 *   renglones de los que salió (o sale de los que entró), descontando lo que ya se deshizo antes.
 * - Lo que todavía no está repartido (artículos anteriores al cambio) se toma como del preferido.
 */
final class Stock
{
    /** Sin proveedor elegido: Stock::mover reparte solo (ver la descripción de la clase). */
    public const AUTOMATICO = false;

    private const SIN = 'sin';

    /**
     * @param  int  $cantidad  con signo: negativo descuenta, positivo reintegra
     * @param  int|false|null  $proveedor  renglón a mover: id del proveedor, null = «Sin proveedor», AUTOMATICO = reparto solo
     * @param  iterable<InventarioMovimiento>  $deshace  movimientos originales que este deshace (vuelve a sus renglones)
     *
     * @throws ValidationException si no hay stock suficiente o no está cargado
     */
    public static function mover(Model $item, int $cantidad, string $tipo, ?Model $origen, ?User $usuario, ?string $observaciones = null, string $campoError = 'stock',
        int|false|null $proveedor = self::AUTOMATICO, iterable $deshace = []): InventarioMovimiento
    {
        if (! $item instanceof ArticuloInventario && ! $item instanceof EquipoVenta) {
            throw new InvalidArgumentException('Solo se mueve stock de módulos o equipos.');
        }
        if ($cantidad === 0 || ! array_key_exists($tipo, InventarioMovimiento::TIPOS)) {
            throw new InvalidArgumentException('Movimiento de stock no válido.');
        }

        return DB::transaction(function () use ($item, $cantidad, $tipo, $origen, $usuario, $observaciones, $campoError, $proveedor, $deshace) {
            $fila = DB::table($item->getTable())->where('id', $item->getKey())->lockForUpdate()->first(['id', 'stock']);
            if ($fila === null) {
                throw ValidationException::withMessages([$campoError => 'El producto ya no existe.']);
            }
            $nombre = self::nombre($item);
            if ($fila->stock === null) {
                throw ValidationException::withMessages([$campoError => "«{$nombre}» tiene el stock sin cargar: cargalo antes de usarlo."]);
            }
            $antes = (int) $fila->stock;
            $despues = $antes + $cantidad;
            if ($despues < 0) {
                throw ValidationException::withMessages([$campoError => "Stock insuficiente de «{$nombre}»: hay {$antes} y se necesitan ".(-$cantidad).'.']);
            }

            // Reparto por proveedor (antes de tocar el total: con la fila del artículo ya bloqueada).
            $reparto = $item instanceof ArticuloInventario && StockProveedores::migrada()
                ? self::repartir((int) $item->getKey(), $antes, $cantidad, $proveedor, $deshace, $nombre, $campoError)
                : [];

            DB::table($item->getTable())->where('id', $item->getKey())->update(['stock' => $despues, 'updated_at' => now()]);
            $item->setRawAttributes(array_merge($item->getAttributes(), ['stock' => $despues]), true);

            $movimiento = InventarioMovimiento::create([
                'inventariable_type' => $item->getMorphClass(),
                'inventariable_id' => $item->getKey(),
                'tipo' => $tipo,
                'cantidad' => $cantidad,
                'stock_anterior' => $antes,
                'stock_posterior' => $despues,
                'origen_type' => $origen?->getMorphClass(),
                'origen_id' => $origen?->getKey(),
                'user_id' => $usuario?->id,
                'observaciones' => $observaciones,
            ]);
            foreach ($reparto as $r) {
                DB::table('inventario_movimiento_proveedores')->insert(['movimiento_id' => $movimiento->id] + $r);
            }

            return $movimiento;
        });
    }

    /**
     * Reparto de un cambio hecho fuera de mover() (formulario del artículo, RegistroStockManual): automático.
     * Si los renglones no alcanzan para descontar, se ajustan igual al total (el formulario manda).
     */
    public static function repartirManual(ArticuloInventario $articulo, int $antes, int $cantidad, InventarioMovimiento $movimiento): void
    {
        if (! StockProveedores::migrada() || $cantidad === 0) {
            return;
        }
        try {
            $reparto = self::repartir((int) $articulo->id, $antes, $cantidad, self::AUTOMATICO, [], Stock::nombre($articulo), 'stock');
        } catch (ValidationException) {
            // Los renglones no cuadraban: se rehacen con el total nuevo en el principal.
            DB::table('stock_proveedor')->where('articulo_inventario_id', $articulo->id)->update(['cantidad' => 0]);
            $reparto = self::repartir((int) $articulo->id, 0, $antes + $cantidad, self::AUTOMATICO, [], Stock::nombre($articulo), 'stock');
        }
        foreach ($reparto as $r) {
            DB::table('inventario_movimiento_proveedores')->insert(['movimiento_id' => $movimiento->id] + $r);
        }
    }

    /**
     * Deja la suma de los renglones igual al total del artículo: lo que falta va al principal y lo que sobra se quita en
     * el orden de descuento. Para correcciones fuera de mover() (reseteo de datos). Devuelve si cambió algo.
     */
    public static function cuadrar(int $articuloId): bool
    {
        if (! StockProveedores::migrada()) {
            return false;
        }
        $total = (int) DB::table('articulos_inventario')->where('id', $articuloId)->value('stock');
        $stock = self::porProveedor($articuloId, $total); // ya suma lo que falta al principal
        $sobra = array_sum($stock) - $total;
        if ($sobra > 0) {
            $principal = self::clave(self::proveedorPrincipal($articuloId));
            $orden = array_keys($stock);
            usort($orden, fn ($a, $b) => [$a !== $principal, $a !== self::SIN, (int) self::proveedorDe($a)] <=> [$b !== $principal, $b !== self::SIN, (int) self::proveedorDe($b)]);
            foreach (array_reverse($orden) as $clave) {
                $va = min($sobra, $stock[$clave]);
                $stock[$clave] -= $va;
                $sobra -= $va;
            }
        }
        $antes = DB::table('stock_proveedor')->where('articulo_inventario_id', $articuloId)->get(['proveedor_id', 'cantidad'])
            ->mapWithKeys(fn ($r) => [self::clave($r->proveedor_id) => (int) $r->cantidad])->all();
        if ($antes == $stock) {
            return false;
        }
        self::guardarRenglones($articuloId, $stock);

        return true;
    }

    /**
     * Proveedor por defecto del artículo: el preferido o, si tiene uno solo, ese. null = «Sin proveedor».
     */
    public static function proveedorPrincipal(int $articuloId): ?int
    {
        $vinculos = DB::table('articulo_proveedor')->where('articulo_inventario_id', $articuloId)->orderByDesc('preferido')->orderBy('id')
            ->get(['proveedor_id', 'preferido']);
        $preferido = $vinculos->firstWhere('preferido', true);

        return $preferido !== null ? (int) $preferido->proveedor_id : ($vinculos->count() === 1 ? (int) $vinculos->first()->proveedor_id : null);
    }

    /**
     * Stock del artículo por proveedor (sin escribir): lo no repartido todavía se suma al principal.
     *
     * @return array<string, int> clave «p<id>» o «sin» para «Sin proveedor» (ver clave())
     */
    public static function porProveedor(int $articuloId, ?int $total = null): array
    {
        $renglones = DB::table('stock_proveedor')->where('articulo_inventario_id', $articuloId)->get(['proveedor_id', 'cantidad']);
        $stock = [];
        foreach ($renglones as $r) {
            $stock[self::clave($r->proveedor_id)] = (int) $r->cantidad;
        }
        $total ??= (int) DB::table('articulos_inventario')->where('id', $articuloId)->value('stock');
        $falta = $total - array_sum($stock);
        if ($falta > 0) {
            $principal = self::clave(self::proveedorPrincipal($articuloId));
            $stock[$principal] = ($stock[$principal] ?? 0) + $falta;
        }

        return $stock;
    }

    /**
     * Calcula y escribe el reparto de un movimiento en stock_proveedor. Devuelve las filas del reparto.
     *
     * @param  iterable<InventarioMovimiento>  $deshace
     * @return list<array{proveedor_id: ?int, cantidad: int, revierte_id: ?int}>
     */
    private static function repartir(int $articuloId, int $antes, int $cantidad, int|false|null $proveedor, iterable $deshace, string $nombre, string $campoError): array
    {
        $stock = self::porProveedor($articuloId, $antes);
        $partes = []; // [clave, cantidad con signo, revierte_id]
        $resto = abs($cantidad);
        $signo = $cantidad > 0 ? 1 : -1;

        // 1. Deshacer: a los renglones del original, sin pasar lo que ya se deshizo.
        foreach ($deshace as $original) {
            if ($resto === 0) {
                break;
            }
            foreach (self::pendienteDeDeshacer($original) as $clave => $pendiente) {
                // Original que salió (pendiente < 0) se deshace sumando; uno que entró, restando.
                if ($resto === 0 || ($pendiente < 0 ? 1 : -1) !== $signo) {
                    continue;
                }
                $va = min($resto, abs($pendiente), $signo < 0 ? ($stock[$clave] ?? 0) : PHP_INT_MAX);
                if ($va > 0) {
                    $partes[] = [$clave, $signo * $va, (int) $original->id];
                    $stock[$clave] = ($stock[$clave] ?? 0) + $signo * $va;
                    $resto -= $va;
                }
            }
        }

        // 2. Un proveedor elegido: solo ese renglón.
        if ($resto > 0 && $proveedor !== self::AUTOMATICO) {
            $clave = self::clave($proveedor);
            if ($signo < 0 && ($stock[$clave] ?? 0) < $resto) {
                $deQuien = $proveedor === null ? 'sin proveedor' : 'de '.(DB::table('proveedores')->where('id', $proveedor)->value('nombre') ?? 'ese proveedor');
                throw ValidationException::withMessages([$campoError => "Stock insuficiente de «{$nombre}» {$deQuien}: hay ".($stock[$clave] ?? 0)." y se necesitan {$resto}."]);
            }
            $partes[] = [$clave, $signo * $resto, null];
            $stock[$clave] = ($stock[$clave] ?? 0) + $signo * $resto;
            $resto = 0;
        }

        // 3. Automático: suma al principal; descuenta del principal, «Sin proveedor» y los demás.
        if ($resto > 0) {
            $principal = self::clave(self::proveedorPrincipal($articuloId));
            if ($signo > 0) {
                $partes[] = [$principal, $resto, null];
                $stock[$principal] = ($stock[$principal] ?? 0) + $resto;
            } else {
                $orden = array_keys($stock);
                usort($orden, fn ($a, $b) => [$a !== $principal, $a !== self::SIN, (int) self::proveedorDe($a)] <=> [$b !== $principal, $b !== self::SIN, (int) self::proveedorDe($b)]);
                foreach ($orden as $clave) {
                    $va = min($resto, $stock[$clave]);
                    if ($va > 0) {
                        $partes[] = [$clave, -$va, null];
                        $stock[$clave] -= $va;
                        $resto -= $va;
                    }
                }
                // El total ya se controló: no puede faltar (si falta, los renglones no cuadran con el total).
                if ($resto > 0) {
                    throw ValidationException::withMessages([$campoError => "El stock por proveedor de «{$nombre}» no cuadra con el total: revisalo en el inventario."]);
                }
            }
        }

        // Escribe todos los renglones (también lo que todavía no estaba repartido: así la suma cuadra con el total).
        self::guardarRenglones($articuloId, $stock);

        return array_map(fn ($p) => ['proveedor_id' => self::proveedorDe($p[0]), 'cantidad' => $p[1], 'revierte_id' => $p[2]], $partes);
    }

    /**
     * Escribe stock_proveedor de un artículo con estas cantidades (crea los renglones que falten).
     *
     * @param  array<string, int>  $stock
     */
    private static function guardarRenglones(int $articuloId, array $stock): void
    {
        $ahora = now();
        foreach ($stock as $clave => $cantidad) {
            $proveedorId = self::proveedorDe($clave);
            $consulta = DB::table('stock_proveedor')->where('articulo_inventario_id', $articuloId)
                ->when($proveedorId === null, fn ($q) => $q->whereNull('proveedor_id'), fn ($q) => $q->where('proveedor_id', $proveedorId));
            if ($consulta->exists()) {
                $consulta->update(['cantidad' => $cantidad, 'updated_at' => $ahora]);
            } else {
                DB::table('stock_proveedor')->insert(['articulo_inventario_id' => $articuloId, 'proveedor_id' => $proveedorId,
                    'cantidad' => $cantidad, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }
    }

    /**
     * Lo que queda por deshacer de un movimiento, por renglón (con el signo del original).
     *
     * @return array<string, int>
     */
    private static function pendienteDeDeshacer(InventarioMovimiento $original): array
    {
        $pendiente = [];
        foreach (DB::table('inventario_movimiento_proveedores')->where('movimiento_id', $original->id)->get(['proveedor_id', 'cantidad']) as $r) {
            $pendiente[self::clave($r->proveedor_id)] = ($pendiente[self::clave($r->proveedor_id)] ?? 0) + (int) $r->cantidad;
        }
        foreach (DB::table('inventario_movimiento_proveedores')->where('revierte_id', $original->id)->get(['proveedor_id', 'cantidad']) as $r) {
            $clave = self::clave($r->proveedor_id);
            $pendiente[$clave] = ($pendiente[$clave] ?? 0) + (int) $r->cantidad;
        }

        return array_filter($pendiente, fn ($c) => $c !== 0);
    }

    /** Clave de un renglón: «p5» = proveedor 5, «sin» = «Sin proveedor» (nunca numérica: PHP la volvería entero). */
    private static function clave(int|string|null $proveedorId): string
    {
        return $proveedorId === null || $proveedorId === '' ? self::SIN : 'p'.(int) $proveedorId;
    }

    /** Proveedor de una clave de porProveedor() (null = «Sin proveedor»). */
    public static function proveedorDeClave(string $clave): ?int
    {
        return self::proveedorDe($clave);
    }

    private static function proveedorDe(string $clave): ?int
    {
        return $clave === self::SIN ? null : (int) substr($clave, 1);
    }

    /**
     * Movimientos originales de un producto en una operación (para deshacerlos en sus mismos renglones).
     *
     * @param  list<string>  $tipos
     * @return Collection<int, InventarioMovimiento>
     */
    public static function originales(Model $item, Model $origen, array $tipos): Collection
    {
        return InventarioMovimiento::query()->where('inventariable_type', $item->getMorphClass())->where('inventariable_id', $item->getKey())
            ->where('origen_type', $origen->getMorphClass())->where('origen_id', $origen->getKey())->whereIn('tipo', $tipos)->orderBy('id')->get();
    }

    /** Nombre legible del módulo o equipo (para mensajes y descripciones históricas). */
    public static function nombre(Model $item): string
    {
        if ($item instanceof ArticuloInventario) {
            // Complemento P01: glass, baterías, subplacas y tapas llevan la categoría delante
            // («Batería SAMSUNG Galaxy A13»); los módulos conservan su nombre de siempre.
            $categoria = $item->getAttribute('categoria');
            $prefijo = $categoria && $categoria !== 'modulo' ? (ArticuloInventario::CATEGORIA_SINGULAR[$categoria] ?? null) : null;

            return ($prefijo ? "{$prefijo} " : '').NombreArticulo::para($item)['texto'];
        }
        $item->loadMissing('dispositivo.marca');
        $marca = $item->dispositivo->marca->nombre;
        $modelo = $item->dispositivo->modelo;
        $nombre = NombreArticulo::empiezaCon($modelo, $marca) ? $modelo : "{$marca} {$modelo}";
        $variante = array_filter([
            $item->almacenamiento_gb ? ($item->almacenamiento_gb >= 1024 && $item->almacenamiento_gb % 1024 === 0 ? ($item->almacenamiento_gb / 1024).' TB' : "{$item->almacenamiento_gb} GB") : null,
            $item->ram_gb ? "{$item->ram_gb} GB RAM" : null,
            $item->condicion ? ucfirst($item->condicion) : null,
        ]);

        return trim($nombre.($variante ? ' '.implode(' · ', $variante) : ''));
    }

    /**
     * Control de integridad: para cada producto con movimientos, el último movimiento
     * debe terminar en el stock actual. Devuelve las diferencias (vacío = todo cuadra).
     */
    public static function diferencias(): array
    {
        $diferencias = [];
        $ultimos = DB::table('inventario_movimientos')
            ->select('inventariable_type', 'inventariable_id', DB::raw('MAX(id) AS ultimo'))
            ->groupBy('inventariable_type', 'inventariable_id')->get();
        foreach ($ultimos as $u) {
            $mov = DB::table('inventario_movimientos')->where('id', $u->ultimo)->first();
            $tabla = $u->inventariable_type === 'equipo' ? 'equipos_venta' : 'articulos_inventario';
            $actual = DB::table($tabla)->where('id', $u->inventariable_id)->value('stock');
            if ((int) $actual !== (int) $mov->stock_posterior) {
                $diferencias[] = ['tipo' => $u->inventariable_type, 'id' => $u->inventariable_id, 'stock' => $actual, 'segun_movimientos' => $mov->stock_posterior];
            }
        }

        return $diferencias;
    }
}
