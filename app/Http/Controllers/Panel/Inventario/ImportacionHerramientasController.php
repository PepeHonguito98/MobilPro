<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Support\Demo\ModoDemo;
use App\Support\Inventario\ImportadorHerramientas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Importación del catálogo de herramientas: vista previa con foto, duplicados y correcciones, y
 * confirmación manual. Toda la lógica está en ImportadorHerramientas; acá solo se valida y delega.
 * Escribe en la base en uso (en modo simulación, la demo). Exige «inventario.editar».
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ImportacionHerramientasController extends Controller
{
    public function index(): Response
    {
        $disponible = ImportadorHerramientas::disponible();
        $error = null;
        $previa = null;
        if ($disponible) {
            try {
                $previa = ImportadorHerramientas::vistaPrevia();
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }

        return Inertia::render('Inventario/ImportarHerramientas', [
            'disponible' => $disponible,
            'error' => $error,
            'previa' => $previa,
            'categorias' => collect(ArticuloInventario::CATEGORIAS_LIBRES)
                ->map(fn ($c) => ['valor' => $c, 'texto' => ArticuloInventario::CATEGORIAS[$c]])->values(),
            'categoria_inicial' => ImportadorHerramientas::CATEGORIA_INICIAL,
            'base' => ModoDemo::activo() ? 'demo' : 'real',
            'nombre_base' => DB::connection()->getDatabaseName(),
        ]);
    }

    public function corregir(Request $request, string $id): RedirectResponse
    {
        $datos = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:120'],
            'precio' => ['sometimes', 'nullable', 'string', 'max:20'],
            'decision' => ['sometimes', 'nullable', Rule::in(['crear', 'omitir'])],
        ], [
            'nombre.max' => 'El nombre admite hasta 120 caracteres.',
        ]);

        return $this->intentar(fn () => ImportadorHerramientas::corregir($id, $datos));
    }

    public function subirFoto(Request $request, string $id): RedirectResponse
    {
        $request->validate(['foto' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096']], [
            'foto.required' => 'Elegí una fotografía.',
            'foto.image' => 'El archivo tiene que ser una imagen.',
            'foto.mimes' => 'La foto tiene que ser JPG, PNG o WEBP.',
            'foto.max' => 'La foto admite hasta 4 MB.',
        ]);

        return $this->intentar(fn () => ImportadorHerramientas::subirFoto($id, $request->file('foto')), 'Foto cargada.');
    }

    public function quitarFoto(string $id): RedirectResponse
    {
        return $this->intentar(fn () => ImportadorHerramientas::quitarFoto($id), 'Foto quitada del artículo.');
    }

    public function restaurarFoto(string $id): RedirectResponse
    {
        return $this->intentar(fn () => ImportadorHerramientas::restaurarFoto($id), 'Se volvió a la foto original.');
    }

    public function foto(string $id): BinaryFileResponse
    {
        try {
            $ruta = ImportadorHerramientas::rutaFoto($id);
        } catch (RuntimeException) {
            abort(404);
        }
        abort_if($ruta === null || ! is_file($ruta), 404);

        return response()->file($ruta, [
            'Cache-Control' => 'private, no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function restablecer(): RedirectResponse
    {
        return $this->intentar(fn () => ImportadorHerramientas::restablecer(), 'Se descartaron las correcciones del borrador.');
    }

    public function confirmar(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'categoria' => ['required', Rule::in(ArticuloInventario::CATEGORIAS_LIBRES)],
            'confirmo' => ['accepted'],
        ], ['confirmo.accepted' => 'Tildá la confirmación para importar.']);

        try {
            $informe = ImportadorHerramientas::confirmar($request->user(), $datos['categoria']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['importacion' => $e->getMessage()]);
        }

        return redirect()->route('panel.inventario.importar-herramientas')
            ->with('success', count($informe['creados']).' artículo/s creados con stock 0 y '.$informe['omitidos'].' omitidos. El stock no se tocó.');
    }

    private function intentar(callable $accion, ?string $exito = null): RedirectResponse
    {
        try {
            $accion();
        } catch (RuntimeException $e) {
            return back()->withErrors(['importacion' => $e->getMessage()]);
        }

        return $exito === null ? back() : back()->with('success', $exito);
    }
}
