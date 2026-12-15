<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Support\Inventario\FotosArticulo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Fotos opcionales de un artículo: ver, agregar, elegir la principal y quitar. La lógica está en FotosArticulo. */
#[Middleware('auth')]
#[Middleware('verified')]
class FotoArticuloController extends Controller
{
    public function store(Request $request, ArticuloInventario $articulo): RedirectResponse
    {
        $datos = $request->validate(FotosArticulo::reglas(), FotosArticulo::mensajes());
        FotosArticulo::agregar($articulo, $datos['fotos'], $request->user());

        return back()->with('success', count($datos['fotos']) === 1 ? 'Foto agregada.' : count($datos['fotos']).' fotos agregadas.');
    }

    public function show(ArticuloInventario $articulo, int $foto): StreamedResponse
    {
        $f = FotosArticulo::de($articulo, $foto);
        abort_unless(Storage::disk('local')->exists($f->ruta), 404);

        // El archivo de una foto nunca cambia (se quita y se sube otra): el navegador puede reutilizarlo.
        return Storage::disk('local')->response($f->ruta, $f->nombre_original, [
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function principal(ArticuloInventario $articulo, int $foto): RedirectResponse
    {
        FotosArticulo::hacerPrincipal($articulo, $foto);

        return back()->with('success', 'Foto principal cambiada.');
    }

    public function destroy(Request $request, ArticuloInventario $articulo, int $foto): RedirectResponse
    {
        FotosArticulo::quitar($articulo, $foto, $request->user());

        return back()->with('success', 'Foto quitada.');
    }
}
