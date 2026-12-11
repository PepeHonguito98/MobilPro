<?php

namespace App\Http\Controllers\Panel\Proveedores;

use App\Http\Controllers\Controller;
use App\Models\Proveedor;
use App\Support\Catalogo\Normalizador;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Proveedores (/panel/proveedores). Alta y edición en la misma página.
 * No se borran: se desactivan.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ProveedorController extends Controller
{
    /** Lista de proveedores con la cantidad de artículos de cada uno. */
    public function index(Request $request): Response
    {
        // Búsqueda por nombre y paginación (como los demás listados); 50 por página por defecto.
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'por_pagina' => in_array((int) $request->query('por_pagina'), [10, 25, 50, 100], true) ? (int) $request->query('por_pagina') : 50,
        ];

        return Inertia::render('Proveedores/Index', [
            'proveedores' => Proveedor::query()
                ->withCount('articulos')
                ->when($filtros['buscar'] !== '', fn ($q) => $q->whereRaw('LOWER(nombre) LIKE ? ESCAPE \'!\'', [Normalizador::contiene($filtros['buscar'])]))
                ->orderBy('nombre')
                ->orderBy('id')
                ->paginate($filtros['por_pagina'])
                ->withQueryString()
                ->through(fn (Proveedor $p) => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'activo' => $p->activo,
                    'articulos' => $p->articulos_count,
                ]),
            'filtros' => $filtros,
        ]);
    }

    /** Alta desde el formulario de arriba de la lista. */
    public function store(Request $request): RedirectResponse
    {
        Proveedor::create($this->validar($request));

        return back()->with('success', 'Proveedor creado.');
    }

    /** Cambio de nombre (edición en la misma fila). */
    public function update(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $proveedor->update($this->validar($request, $proveedor));

        return back()->with('success', 'Proveedor actualizado.');
    }

    /** Activa o desactiva. Los inactivos no aparecen al elegir proveedor en un artículo. */
    public function toggle(Proveedor $proveedor): RedirectResponse
    {
        $proveedor->update(['activo' => ! $proveedor->activo]);

        return back()->with('success', $proveedor->activo ? 'Proveedor activado.' : 'Proveedor desactivado.');
    }

    /** Nombre en mayúsculas y único (sin distinguir mayúsculas). */
    private function validar(Request $request, ?Proveedor $proveedor = null): array
    {
        app()->setLocale('es'); // mensajes de validación en español
        // "  sally  " → "SALLY" antes de validar, así "Sally" y "SALLY" no quedan duplicados.
        $request->merge(['nombre' => mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string) $request->input('nombre'))))]);

        return $request->validate([
            'nombre' => ['required', 'string', 'max:100', Rule::unique('proveedores', 'nombre')->ignore($proveedor?->id)],
        ], [], ['nombre' => 'nombre']);
    }
}
