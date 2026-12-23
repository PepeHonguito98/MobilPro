<?php

namespace App\Http\Controllers\Panel\Proveedores;

use App\Http\Controllers\Controller;
use App\Models\Proveedor;
use App\Support\Catalogo\Normalizador;
use App\Support\Esquema\OrdenesCompra as OrdenesCompraEsquema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Complemento P01: proveedor del repuesto desde la orden (JSON), sin salir de la pantalla.
 *
 * - buscar: proveedores activos cuyo nombre contiene el texto (todos si no se escribe nada).
 * - crear: alta rápida en el REGISTRO GENERAL de proveedores (la misma tabla de /panel/proveedores),
 *   con la misma regla de nombre: espacios de más fuera y mayúsculas. Nunca duplica: si ya existe
 *   ("byte " = "BYTE"), devuelve el existente con `creado: false` (si estaba desactivado se usa igual,
 *   sin reactivarlo: eso se decide en /panel/proveedores).
 *
 * Lo usa quien registra repuestos en una orden (ruta con «ordenes.trabajar») y quien carga lo comprado con un retiro de
 * caja (rutas de Caja del día, con «inventario.ver»).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ProveedorRapidoController extends Controller
{
    public function buscar(Request $request): JsonResponse
    {
        $texto = mb_strtolower(trim((string) $request->query('q', '')));

        return response()->json(Proveedor::query()
            ->where('activo', true)
            // Lista de compras: solo proveedores locales.
            ->when($request->boolean('locales') && OrdenesCompraEsquema::categoriaProveedores(), fn ($q) => $q->where('categoria', 'local'))
            ->when($texto !== '', fn ($q) => $q->whereRaw(Normalizador::columna('nombre').' LIKE ? ESCAPE \'!\'', [Normalizador::contiene($texto)]))
            ->orderBy('nombre')->limit(30)->get(['id', 'nombre']));
    }

    public function crear(Request $request): JsonResponse
    {
        app()->setLocale('es');
        $request->merge(['nombre' => self::normalizar((string) $request->input('nombre'))]);
        $datos = $request->validate(['nombre' => ['required', 'string', 'max:100']], [], ['nombre' => 'nombre del proveedor']);

        $existente = Proveedor::query()->whereRaw('UPPER(nombre) = ?', [$datos['nombre']])->first();
        $proveedor = $existente ?? Proveedor::create(['nombre' => $datos['nombre'], 'activo' => true]);

        return response()->json(['id' => $proveedor->id, 'nombre' => $proveedor->nombre, 'creado' => $existente === null, 'activo' => (bool) $proveedor->activo],
            $existente === null ? 201 : 200);
    }

    /** Misma regla que ProveedorController: "  byte  sa " → "BYTE SA". */
    public static function normalizar(string $nombre): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($nombre)));
    }
}
