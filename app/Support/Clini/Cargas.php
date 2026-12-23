<?php

namespace App\Support\Clini;

use App\Models\ArticuloInventario;
use App\Models\CliniCarga;
use App\Models\InventarioMovimiento;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Stock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cargas de stock de Clini. Clini propone y una persona confirma: hasta ese momento no se mueve nada.
 *
 * - compra: Tesoreria::movimientoProveedor con sus ítems (deuda, costos e ingreso al stock). Se paga desde Proveedores.
 * - ingreso: solo suma unidades (Stock::mover); no cambia costos ni deudas.
 * Cada carga es de quien la creó; el Programador ve todas. Revertir hace el movimiento inverso y no borra nada.
 */
final class Cargas
{
    /** Carpeta del disco «local» con los PDF. */
    public const CARPETA = 'clini';

    public static function ve(User $u, CliniCarga $c): bool
    {
        return $c->user_id === $u->id || self::supervisa($u);
    }

    /** Quien puede revertir movimientos de proveedores ve y revierte las cargas de todos: hoy, solo el Programador. */
    public static function supervisa(User $u): bool
    {
        return $u->can('finanzas.anular');
    }

    /**
     * Vincula un artículo recién creado con el proveedor de la carga, como preferido. El costo leído se guarda solo si está
     * en la moneda del proveedor (pesos con un proveedor en pesos; dólares con uno en USD o USDT): nunca se convierte.
     * Devuelve si quedó el costo.
     */
    public static function vincularProveedor(ArticuloInventario $articulo, int $proveedorId, ?string $costo, string $moneda): bool
    {
        $monedaProveedor = Proveedor::query()->whereKey($proveedorId)->value('moneda');
        $coincide = $moneda === 'USD' ? in_array($monedaProveedor, ['USD', 'USDT'], true) : $monedaProveedor === null;
        $valor = $costo === null || trim($costo) === '' ? null : Dinero::desdeEntrada(trim($costo));
        $guardado = $coincide && $valor !== null && Dinero::esPositivo($valor) ? $valor : null;
        $articulo->proveedores()->syncWithoutDetaching([$proveedorId => ['preferido' => true, 'coste_usdt' => $guardado]
            + (StockProveedores::migrada() ? ['precio_venta' => $articulo->precio_venta] : [])]);

        return $guardado !== null;
    }

    /** @param  array{proveedor: ?string, comprobante: ?string, aviso: ?string, renglones: list<array<string, mixed>>}  $leido */
    public static function crear(array $leido, ?string $texto, ?UploadedFile $pdf, User $u): CliniCarga
    {
        $encontrados = Coincidencias::buscar($leido['renglones']);
        $proveedor = $leido['proveedor'] === null ? null
            : Proveedor::query()->where('activo', true)->whereRaw('UPPER(nombre) = ?', [mb_strtoupper($leido['proveedor'])])->value('id');
        $ruta = $pdf?->store(self::CARPETA, 'local') ?: null;
        try {
            return DB::transaction(function () use ($leido, $encontrados, $proveedor, $texto, $pdf, $ruta, $u) {
                $c = CliniCarga::create(['user_id' => $u->id, 'estado' => 'borrador', 'texto' => $texto, 'archivo_ruta' => $ruta,
                    'archivo_nombre' => $pdf === null ? null : mb_substr($pdf->getClientOriginalName(), 0, 200), 'proveedor_leido' => $leido['proveedor'],
                    'comprobante_leido' => $leido['comprobante'], 'aviso' => $leido['aviso'], 'proveedor_id' => $proveedor]);
                foreach ($leido['renglones'] as $i => $r) {
                    $c->renglones()->create(['orden' => $i, 'leido' => $r, 'coincidencia' => $encontrados[$i]['coincidencia'], 'candidatos' => $encontrados[$i]['candidatos'],
                        'articulo_inventario_id' => $encontrados[$i]['articulo_id'], 'cantidad' => $r['cantidad'],
                        // El costo en dólares no se convierte: lo carga la persona en pesos.
                        'costo' => $r['moneda'] === 'ARS' ? $r['costo'] : null]);
                }

                return $c;
            });
        } catch (Throwable $e) {
            if ($ruta !== null) {
                Storage::disk('local')->delete($ruta);
            }
            throw $e;
        }
    }

    /**
     * Guarda el borrador como lo dejó la persona: los renglones que no llegan se quitan y los que no tienen id se agregan.
     *
     * @param  list<array{id?: ?int, articulo_id?: ?int, cantidad?: mixed, costo?: mixed, precio_venta?: mixed}>  $renglones
     */
    public static function guardar(CliniCarga $carga, array $renglones): CliniCarga
    {
        return DB::transaction(function () use ($carga, $renglones) {
            $c = self::bloquear($carga, 'borrador');
            if (count($renglones) > config('clini.renglones')) {
                throw ValidationException::withMessages(['renglones' => 'Cada carga admite '.config('clini.renglones').' renglones.']);
            }
            $actuales = $c->renglones()->get()->keyBy('id');
            $quedan = [];
            foreach (array_values($renglones) as $i => $r) {
                $articulo = ($r['articulo_id'] ?? null) === null ? null : (int) $r['articulo_id'];
                if ($articulo !== null && ! ArticuloInventario::query()->whereKey($articulo)->exists()) {
                    throw ValidationException::withMessages(["renglones.{$i}.articulo_id" => 'Ese artículo ya no existe: elegí otro.']);
                }
                $escrito = trim((string) ($r['costo'] ?? ''));
                $costo = $escrito === '' ? null : Dinero::desdeEntrada($escrito);
                if ($escrito !== '' && ($costo === null || ! Dinero::esPositivo($costo))) {
                    throw ValidationException::withMessages(["renglones.{$i}.costo" => 'El costo no es válido.']);
                }
                $datos = ['orden' => $i, 'articulo_inventario_id' => $articulo, 'cantidad' => ($r['cantidad'] ?? '') === '' ? null : (int) $r['cantidad'], 'costo' => $costo];
                // Precio de venta con el proveedor de la compra (opcional): se aplica al confirmarla.
                if (StockProveedores::cliniConPrecio()) {
                    $precio = trim((string) ($r['precio_venta'] ?? ''));
                    $datos['precio_venta'] = $precio === '' ? null : (Dinero::desdeEntrada($precio)
                        ?? throw ValidationException::withMessages(["renglones.{$i}.precio_venta" => 'El precio de venta no es válido.']));
                }
                $fila = $actuales[(int) ($r['id'] ?? 0)] ?? null;
                if ($fila === null) {
                    $fila = $c->renglones()->create($datos);
                } else {
                    $fila->update($datos);
                }
                $quedan[] = $fila->id;
            }
            $c->renglones()->whereNotIn('id', $quedan)->delete();
            $c->touch();

            return $c;
        });
    }

    /**
     * @param  list<array{id?: ?int, articulo_id?: ?int, cantidad?: mixed, costo?: mixed}>  $renglones
     * @param  array<string, mixed>  $d  destino y, en una compra, proveedor_id, comprobante_tipo, comprobante_numero y vencimiento
     */
    public static function confirmar(CliniCarga $carga, array $renglones, array $d, User $u): CliniCarga
    {
        return DB::transaction(function () use ($carga, $renglones, $d, $u) {
            $c = self::guardar($carga, $renglones);
            $filas = $c->renglones()->with('articulo')->get();
            if ($filas->isEmpty()) {
                throw ValidationException::withMessages(['renglones' => 'La carga no tiene renglones.']);
            }
            $esCompra = $d['destino'] === 'compra';
            self::exigirResuelta($filas, $esCompra);

            $compra = null;
            if ($esCompra) {
                $p = Proveedor::query()->find($d['proveedor_id'] ?? null) ?? throw ValidationException::withMessages(['proveedor_id' => 'Elegí el proveedor.']);
                $total = $filas->reduce(fn (string $t, $f) => Dinero::sumar($t, Dinero::multiplicar(Dinero::normalizar($f->costo), (string) $f->cantidad)), '0.00');
                $compra = Tesoreria::movimientoProveedor($p, ['tipo' => 'compra', 'importe' => $total, 'descripcion' => "Compra cargada con Clini (n.º {$c->id})", 'ingresar_stock' => true,
                    'comprobante_tipo' => $d['comprobante_tipo'] ?? null, 'comprobante_numero' => $d['comprobante_numero'] ?? null, 'vencimiento' => $d['vencimiento'] ?? null,
                    'lineas' => $filas->map(fn ($f) => ['tipo' => 'articulo', 'id' => $f->articulo_inventario_id, 'descripcion' => Stock::nombre($f->articulo),
                        'cantidad' => $f->cantidad, 'costo_unitario' => Dinero::normalizar($f->costo),
                        'precio_venta' => ($f->precio_venta ?? null) === null ? null : Dinero::normalizar((string) $f->precio_venta)])->all()], $u);
            } else {
                foreach ($filas as $f) {
                    Stock::mover($f->articulo, $f->cantidad, 'ingreso_mercaderia', $c, $u, "Carga con Clini (n.º {$c->id})", 'renglones');
                }
            }
            $c->update(['estado' => 'confirmada', 'destino' => $d['destino'], 'proveedor_id' => $compra?->proveedor_id, 'compra_id' => $compra?->id,
                'confirmada_por' => $u->id, 'confirmada_at' => now()]);
            RegistroActividad::registrar('inventario', 'clini_confirmada', 'info', 'Carga de stock con Clini confirmada', [
                'descripcion' => "N.º {$c->id}: {$filas->sum('cantidad')} unidades · ".CliniCarga::DESTINOS[$d['destino']], 'usuario' => $u]);

            return $c;
        });
    }

    public static function descartar(CliniCarga $carga): void
    {
        $ruta = DB::transaction(function () use ($carga) {
            $c = self::bloquear($carga, 'borrador');
            $ruta = $c->archivo_ruta;
            $c->update(['estado' => 'descartada', 'archivo_ruta' => null]);

            return $ruta;
        });
        // El archivo, recién con el cambio confirmado.
        if ($ruta !== null) {
            Storage::disk('local')->delete($ruta);
        }
    }

    public static function revertir(CliniCarga $carga, string $motivo, User $u): CliniCarga
    {
        return DB::transaction(function () use ($carga, $motivo, $u) {
            $c = self::bloquear($carga, 'confirmada');
            if ($c->destino === 'compra') {
                // Si la compra ya se revirtió desde Proveedores, el stock ya salió: solo falta la marca.
                if (! self::compraRevertida($c)) {
                    Tesoreria::revertirProveedor(ProveedorMovimiento::query()->findOrFail($c->compra_id), $motivo, $u);
                }
            } else {
                // Por artículo, el saldo de esta carga: si se reabrió y volvió a confirmar, lo anterior ya está compensado.
                $movimientos = InventarioMovimiento::query()->where('origen_type', $c->getMorphClass())->where('origen_id', $c->id)->orderBy('id')->get();
                foreach ($movimientos->groupBy('inventariable_id') as $articulo => $suyos) {
                    $unidades = (int) $suyos->sum('cantidad');
                    if ($unidades !== 0) {
                        Stock::mover(ArticuloInventario::query()->findOrFail($articulo), -$unidades, 'ajuste_manual', $c, $u,
                            mb_substr("Reversión de la carga con Clini (n.º {$c->id}): {$motivo}", 0, 255), 'motivo', deshace: $suyos->where('cantidad', '>', 0));
                    }
                }
            }
            $c->update(['estado' => 'revertida', 'revertida_por' => $u->id, 'revertida_at' => now(), 'motivo_reversion' => mb_substr($motivo, 0, 500)]);

            return $c;
        });
    }

    public static function compraRevertida(CliniCarga $c): bool
    {
        return $c->compra_id !== null && ProveedorMovimiento::query()->where('revierte_id', $c->compra_id)->exists();
    }

    private static function exigirResuelta(Collection $filas, bool $esCompra): void
    {
        $errores = [];
        foreach ($filas as $i => $f) {
            if ($f->articulo === null) {
                $errores["renglones.{$i}.articulo_id"] = 'Elegí el artículo, crealo o quitá el renglón.';
            } elseif (! $f->articulo->activo) {
                $errores["renglones.{$i}.articulo_id"] = 'Ese artículo está dado de baja: elegí otro.';
            }
            if (($f->cantidad ?? 0) < 1) {
                $errores["renglones.{$i}.cantidad"] = 'Falta la cantidad.';
            }
            if ($esCompra && $f->costo === null) {
                $errores["renglones.{$i}.costo"] = 'Falta el costo en pesos.';
            }
        }
        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }
    }

    private static function bloquear(CliniCarga $carga, string $estado): CliniCarga
    {
        $c = CliniCarga::query()->lockForUpdate()->findOrFail($carga->id);
        if ($c->estado !== $estado) {
            $mensaje = 'Esta carga figura «'.CliniCarga::ESTADOS[$c->estado].'»: actualizá la página.';
            throw ValidationException::withMessages(['renglones' => $mensaje, 'motivo' => $mensaje]);
        }

        return $c;
    }
}
