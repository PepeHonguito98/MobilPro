<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Support\Inventario\ColumnasInventario;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Guarda las columnas visibles del listado de módulos para el usuario actual
 * (menú "Columnas visibles" de /panel/inventario).
 *
 * Solo cambia users.preferencias: no toca artículos ni ningún otro dato.
 * Acepta únicamente claves conocidas; la columna "Artículo" se agrega siempre.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ColumnasInventarioController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'columnas' => ['present', 'array'],
            'columnas.*' => ['string', Rule::in(array_keys(ColumnasInventario::COLUMNAS))],
        ]);

        ColumnasInventario::guardar($request->user(), $datos['columnas']);

        // Vuelve al listado tal como estaba (mismos filtros y página).
        return back();
    }
}
