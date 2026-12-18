<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\RecuentoStock;
use App\Models\RecuentoStockItem;
use App\Support\Demo\FotosDemo;
use App\Support\Inventario\NombreArticulo;
use App\Support\Inventario\Recuentos;
use App\Support\Inventario\ValoresArticulo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

/**
 * Recuento general de stock desde el inventario: abrir y cerrar («inventario.recuento»: socio y Programador); recorrer
 * los artículos (JSON) y contar uno por uno, en el recorrido o en el Modo edición de la tabla («inventario.contar»:
 * también el vendedor). La lógica está en App\Support\Inventario\Recuentos.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class RecuentoController extends Controller
{
    public function abrir(Request $request): RedirectResponse
    {
        Recuentos::abrir(Recuentos::GENERAL, $request->user());

        return back()->with('success', 'Recuento general abierto: todos los artículos están en rojo hasta contarlos.');
    }

    public function cerrar(Request $request, RecuentoStock $recuento): RedirectResponse
    {
        $r = Recuentos::cerrar($recuento, $request->user());

        return back()->with('success', 'Recuento de '.Recuentos::nombre($recuento->categoria)." cerrado: {$r['contados']} contados, {$r['pendientes']} sin contar, "
            ."{$r['con_diferencia']} con diferencia.");
    }

    /** Artículos pendientes (en el orden del recorrido) y los ya contados, con su diferencia. */
    public function show(Request $request, RecuentoStock $recuento): JsonResponse
    {
        $contados = $recuento->items()->with(['articulo.marcaCatalogo', 'articulo.dispositivos.marca', 'articulo.dispositivos.codigos', 'articulo.proveedores', 'usuario:id,name'])
            ->orderByDesc('id')->get();
        $pendientes = Recuentos::articulos($recuento->categoria)->whereNotIn('id', $contados->pluck('articulo_inventario_id'))
            ->with(['marcaCatalogo', 'dispositivos.marca', 'dispositivos.codigos', 'proveedores'])
            ->orderBy('marca')->orderBy('modelo')->orderBy('id')->get();

        return response()->json([
            'id' => $recuento->id,
            'categoria' => Recuentos::nombre($recuento->categoria),
            'abierto' => $recuento->estado === 'abierto',
            'resumen' => Recuentos::resumen($recuento),
            // Socio y Programador («inventario.valores»): precio y costo actuales para cargarlos al contar.
            'pendientes' => (function () use ($request, $pendientes) {
                $valores = $request->user()->can('inventario.valores') ? ValoresArticulo::edicion($pendientes->pluck('id')->all()) : [];

                return $pendientes->map(fn (ArticuloInventario $a) => self::articulo($a) + (isset($valores[$a->id]) ? ['valores' => $valores[$a->id]] : []))->values();
            })(),
            'contados' => $contados->map(fn (RecuentoStockItem $i) => [
                'id' => $i->id, 'articulo' => self::articulo($i->articulo), 'stock_sistema' => $i->stock_sistema, 'cantidad' => $i->cantidad_contada,
                'diferencia' => $i->diferencia, 'origen' => $i->origen, 'usuario' => $i->usuario?->name, 'fecha' => $i->created_at?->format('d/m H:i'),
            ])->values(),
        ]);
    }

    public function contar(Request $request, RecuentoStock $recuento): JsonResponse
    {
        $datos = $request->validate([
            'articulo_id' => ['required', 'integer'],
            'cantidad' => ['required', 'integer', 'min:0', 'max:999999'],
            'precio' => ['nullable'],
            'costo' => ['nullable'],
        ], ['cantidad.*' => 'Indicá cuántas unidades hay (un número entero desde 0).']);
        // Precio y costo solo para Socio y Programador.
        $conValores = ($datos['precio'] ?? null) !== null || ($datos['costo'] ?? null) !== null;
        abort_if($conValores && ! $request->user()->can('inventario.valores'), 403, 'Solo Socio y Programador cargan precio y costo.');
        $articulo = ArticuloInventario::query()->findOrFail($datos['articulo_id']);
        $item = DB::transaction(function () use ($recuento, $articulo, $datos, $request) {
            $item = Recuentos::contar($recuento, $articulo, (int) $datos['cantidad'], $request->user());
            if (($datos['precio'] ?? null) !== null) {
                ValoresArticulo::precio($articulo, $datos['precio'], $request->user(), 'precio');
            }
            if (($datos['costo'] ?? null) !== null) {
                ValoresArticulo::costo($articulo, $datos['costo'], $request->user(), 'costo');
            }

            return $item;
        });

        return response()->json([
            'diferencia' => $item->diferencia,
            'stock' => (int) $articulo->fresh()?->stock,
            'info' => Recuentos::info([$articulo->id])[$articulo->id] ?? null,
            'resumen' => Recuentos::resumen($recuento),
        ]);
    }

    /** @return array{id: int, nombre: string, foto: string|null} */
    private static function articulo(?ArticuloInventario $a): array
    {
        if ($a === null) {
            return ['id' => 0, 'nombre' => 'Artículo eliminado', 'foto' => null];
        }

        return ['id' => $a->id, 'nombre' => NombreArticulo::para($a)['texto'],
            'foto' => FotosDemo::para('modulo', $a->marcaCatalogo?->nombre ?? (string) $a->marca, $a->id)['url'] ?? null];
    }
}
