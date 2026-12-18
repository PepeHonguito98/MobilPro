<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenReparacion;
use App\Support\Esquema\Estrellas as EsquemaEstrellas;
use App\Support\Ordenes\Estrellas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/** Estrellas del taller (poner, cambiar la fecha y quitar). La lógica está en App\Support\Ordenes\Estrellas. */
#[Middleware('auth')]
#[Middleware('verified')]
class EstrellaController extends Controller
{
    public function store(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        abort_unless(EsquemaEstrellas::migrada(), 404);
        $datos = $request->validate(
            ['fecha' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.Estrellas::hoy()]],
            ['fecha.after_or_equal' => 'La fecha no puede ser anterior a hoy.'],
        );
        Estrellas::poner($orden, $request->user(), $datos['fecha'] ?? null);

        return back()->with('success', "Estrella puesta en {$orden->numero}.");
    }

    public function destroy(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        abort_unless(EsquemaEstrellas::migrada(), 404);
        Estrellas::quitar($orden, $request->user());

        return back()->with('success', "Estrella quitada de {$orden->numero}.");
    }
}
