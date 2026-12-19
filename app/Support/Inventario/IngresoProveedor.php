<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Divisas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ingreso de mercadería de un artículo con su proveedor (compra, compra con un retiro de caja, Clini).
 *
 * - El stock entra al renglón de ese proveedor (sin proveedor: al de «Sin proveedor»).
 * - Si el artículo no tenía ese proveedor, queda vinculado. Si tenía uno solo sin preferido, ese pasa a ser el
 *   preferido, para que el precio del artículo no cambie de golpe.
 * - El costo de ese proveedor pasa a ser el de la compra cuando el proveedor trabaja en pesos (en divisa el costo
 *   de la compra queda en el historial y el del proveedor no se toca: no se inventa una conversión).
 * - El precio de venta escrito queda como el de ese proveedor (y del artículo si es el preferido).
 * Sin la migración del stock por proveedor, solo mueve el stock como siempre.
 */
final class IngresoProveedor
{
    /**
     * Vincula el proveedor y deja su costo y su precio. Devuelve el renglón al que entra el stock (para Stock::mover).
     */
    public static function preparar(ArticuloInventario $articulo, ?int $proveedorId, ?string $costo, ?string $precioVenta, User $u, string $campoPrecio): int|false|null
    {
        if (! StockProveedores::migrada()) {
            return Stock::AUTOMATICO;
        }
        if ($proveedorId === null) {
            return null;
        }
        $vinculos = DB::table('articulo_proveedor')->where('articulo_inventario_id', $articulo->id)->get(['id', 'proveedor_id', 'preferido']);
        $vinculo = $vinculos->firstWhere('proveedor_id', $proveedorId);
        if ($vinculo === null) {
            if ($vinculos->count() === 1 && ! $vinculos->first()->preferido) {
                DB::table('articulo_proveedor')->where('id', $vinculos->first()->id)->update(['preferido' => true, 'updated_at' => now()]);
            }
            DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $articulo->id, 'proveedor_id' => $proveedorId,
                'preferido' => $vinculos->isEmpty(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $moneda = ProveedoresMoneda::migrada() ? DB::table('proveedores')->where('id', $proveedorId)->value('moneda') : null;
        if ($costo !== null && ($moneda === null || $moneda === '' || $moneda === Divisas::PRINCIPAL)) {
            DB::table('articulo_proveedor')->where('articulo_inventario_id', $articulo->id)->where('proveedor_id', $proveedorId)
                ->update(['coste_usdt' => Dinero::normalizar($costo), 'updated_at' => now()]);
        }
        if ($precioVenta !== null) {
            ValoresArticulo::precioProveedor($articulo, $proveedorId, $precioVenta, $u, $campoPrecio);
        }

        return $proveedorId;
    }

    /**
     * Precio de venta opcional de una línea: null si está vacío; error si no es un importe válido o si quien carga
     * no puede cambiar precios («inventario.valores»).
     */
    public static function precioDeLinea(mixed $valor, string $campo, User $u): ?string
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        if (! $u->can('inventario.valores')) {
            throw ValidationException::withMessages([$campo => 'No tenés permiso para cambiar precios de venta: dejalo vacío.']);
        }
        $precio = Dinero::desdeEntrada($valor);
        if ($precio === null || ! Dinero::esPositivo($precio)) {
            throw ValidationException::withMessages([$campo => 'Precio de venta inválido: un número mayor que cero (ej. 15000 o 15000,50).']);
        }

        return $precio;
    }
}
