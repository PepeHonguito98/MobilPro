<?php

namespace App\Http\Controllers\Panel\Ventas;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\P01Complemento;
use App\Support\Inventario\PreciosProveedor;
use App\Support\Inventario\Recuentos;
use App\Support\Inventario\Stock;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Buscador de productos para ventas y repuestos: módulos (articulos_inventario) y
 * equipos (equipos_venta), cada uno desde su propia tabla. Devuelve precio y stock
 * actuales; el precio definitivo lo vuelve a leer el servidor al confirmar.
 *
 *   /panel/buscar/productos?q=a13            módulos y equipos
 *   /panel/buscar/productos?q=a13&tipo=articulo  solo módulos (repuestos de una orden)
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ProductoBusquedaController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $texto = trim((string) $request->query('q', ''));
        $tipo = (string) $request->query('tipo', '');
        // Complemento P01: categoría del inventario (módulo, glass, batería, subplaca, tapa); solo artículos.
        $categoria = P01Complemento::migrada() && array_key_exists((string) $request->query('categoria'), ArticuloInventario::CATEGORIAS)
            ? (string) $request->query('categoria') : null;
        if ($categoria !== null) {
            $tipo = 'articulo';
        }
        if (mb_strlen($texto) < 2) {
            return response()->json([]);
        }
        $like = Normalizador::contiene($texto);
        // Etapa 16B: el técnico busca repuestos sin recibir precios.
        $precios = DatosEconomicos::verPrecios($request->user());

        $articulos = $tipo === 'equipo' ? collect() : ArticuloInventario::query()
            ->where('activo', true)
            ->when($categoria !== null, fn ($q) => $q->where('categoria', $categoria))
            ->where(fn (Builder $q) => $q
                ->whereRaw(Normalizador::columna('modelo').' LIKE ? ESCAPE \'!\'', [$like])
                ->orWhereRaw(Normalizador::columna('codigo').' LIKE ? ESCAPE \'!\'', [$like])
                ->orWhereRaw(Normalizador::columna("COALESCE(marca, '') || ' ' || COALESCE(modelo, '')")." LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('marcaCatalogo', fn ($m) => $m->whereRaw(Normalizador::columna('nombre').' LIKE ? ESCAPE \'!\'', [$like]))
                ->orWhereHas('dispositivos', fn ($d) => $d->buscar($texto)))
            ->with('marcaCatalogo', 'dispositivos.marca', 'proveedores')
            ->orderByDesc('stock')->orderBy('id')->limit(25)->get();
        // Stock y precio con cada proveedor (sin costos): con más de uno, la venta deja elegir de cuál sale.
        $porProveedor = PreciosProveedor::de($articulos, $precios, null);
        $articulos = $articulos->map(fn (ArticuloInventario $a) => self::fila('articulo', $a, $precios)
            + (count($porProveedor[$a->id] ?? []) > 1 ? ['proveedores' => $porProveedor[$a->id]] : []));
        // Recuento de stock en curso: los artículos todavía sin contar piden la cantidad existente al venderlos
        // (y se pueden agregar aunque el sistema diga 0: el conteo corrige el stock).
        $recuento = Recuentos::estados($articulos->pluck('id')->all());
        $articulos = $articulos->map(fn (array $f) => ($recuento[$f['id']] ?? true) === false
            ? array_merge($f, ['recuento_pendiente' => true, 'disponible' => $f['stock'] !== null, 'aviso' => 'Recuento en curso: al venderlo, contá cuántos hay.'])
            : $f);

        $equipos = $tipo === 'articulo' ? collect() : EquipoVenta::query()
            ->whereHas('dispositivo', fn ($d) => $d->buscar($texto))
            ->with('dispositivo.marca')
            ->orderBy('id')->limit(15)->get()
            ->map(fn (EquipoVenta $e) => self::fila('equipo', $e, $precios));

        return response()->json($articulos->concat($equipos)->values());
    }

    private static function fila(string $tipo, ArticuloInventario|EquipoVenta $p, bool $precios): array
    {
        $stock = $p->stock;

        return [
            'clave' => "{$tipo}:{$p->id}",
            'tipo' => $tipo,
            'id' => $p->id,
            'nombre' => Stock::nombre($p),
            // Complemento P01: etiqueta corta (Módulo, Glass, Batería, Subplaca, Tapa o Equipo).
            'categoria' => $p instanceof ArticuloInventario
                ? (ArticuloInventario::CATEGORIA_SINGULAR[$p->getAttribute('categoria') ?? 'modulo'] ?? 'Módulo')
                : 'Equipo',
            'detalle' => $p instanceof ArticuloInventario
                ? collect([$p->calidad, $p->color, $p->con_marco ? 'con marco' : null, $p->codigo ? "Cód. {$p->codigo}" : null])->filter()->implode(' · ')
                : collect([$p->condicion ? ucfirst($p->condicion) : null, $p->estado_fisico])->filter()->implode(' · '),
            'precio' => $precios && $p->getRawOriginal('precio_venta') !== null ? Dinero::normalizar($p->getRawOriginal('precio_venta')) : null,
            'ver_precio' => $precios,
            'stock' => $stock,
            'disponible' => $stock !== null && $stock > 0,
            'aviso' => match (true) {
                $stock === null => 'Stock sin cargar: no se puede vender hasta cargarlo.',
                $stock <= 0 => 'Sin stock.',
                $p->stock_minimo !== null && $stock <= $p->stock_minimo => 'Stock bajo.',
                default => null,
            },
        ];
    }
}
