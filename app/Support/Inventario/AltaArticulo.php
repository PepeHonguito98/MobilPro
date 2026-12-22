<?php

namespace App\Support\Inventario;

use App\Http\Requests\ArticuloInventarioRequest;
use App\Models\ArticuloInventario;
use App\Support\Esquema\CodigosCaja;
use App\Support\Esquema\P01Complemento;
use App\Support\Inventario\Cajas\AsignadorCodigos;
use Illuminate\Support\Facades\DB;

/**
 * Datos de un artículo del inventario tal como los valida el formulario (ArticuloInventarioRequest), compartidos por
 * el alta normal y el alta rápida de una compra con un retiro de caja.
 */
final class AltaArticulo
{
    /** @return array<string, mixed> */
    public static function datos(ArticuloInventarioRequest $request): array
    {
        $datos = collect($request->validated())
            // `marca` y `modelo` (texto original) no se reciben: la marca es marca_id.
            ->only([
                'marca_id', 'descripcion', 'precio_venta', 'stock', 'stock_minimo',
                'en_camino', 'activo', 'con_marco', 'color', 'calidad', 'categoria',
            ])
            // Complemento P01: la categoría solo se guarda en bases migradas y si llegó (vacía = no cambia).
            ->reject(fn ($v, $k) => $k === 'categoria' && ($v === null || ! P01Complemento::migrada()))
            ->all();

        // Código de caja: solo si el formulario lo envía (vacío = se asigna solo, ver AsignadorCodigos).
        if (CodigosCaja::migrada() && $request->has('codigo_caja')) {
            $datos['codigo_caja'] = $request->validated('codigo_caja');
        }

        // Insumos, accesorios y otros: el nombre escrito se guarda como texto del artículo.
        if (P01Complemento::migrada() && ArticuloInventario::esLibre($request->categoriaFinal())) {
            $datos['modelo'] = $request->validated('nombre');
        }

        return $datos;
    }

    /**
     * Alta rápida (compra con un retiro): el artículo nace con stock 0 (el ingreso lo hace la compra, con su
     * movimiento) y con su modelo principal y compatibilidades; los proveedores se cargan después desde Inventario.
     *
     * Desde una venta (V1) nace con las unidades que hay en el local: queda como «Carga inicial de stock», igual que
     * en el alta normal (RegistroStockManual).
     */
    public static function crearRapido(ArticuloInventarioRequest $request, int $stock = 0): ArticuloInventario
    {
        return DB::transaction(function () use ($request, $stock) {
            $articulo = ArticuloInventario::create(['stock' => $stock, 'en_camino' => 0] + self::datos($request));
            $principal = $request->validated('dispositivo_principal_id');
            $articulo->guardarCompatibilidades($principal !== null ? (int) $principal : null, $request->validated('dispositivos', []));
            AsignadorCodigos::asignarSiCorresponde($articulo);

            return $articulo;
        });
    }
}
