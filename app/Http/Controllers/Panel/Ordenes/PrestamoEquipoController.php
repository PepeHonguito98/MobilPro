<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenReparacion;
use App\Models\PrestamoEquipo;
use App\Support\Ordenes\PrestamosEquipo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/** O3: prestar al cliente de una orden un equipo de «Equipos en venta» y registrar que lo devolvió. */
#[Middleware('auth')]
#[Middleware('verified')]
class PrestamoEquipoController extends Controller
{
    public function store(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'equipo_venta_id' => ['required', 'integer', 'exists:equipos_venta,id'],
            'nota' => ['nullable', 'string', 'max:300'],
        ], ['equipo_venta_id.required' => 'Elegí el equipo que se presta.']);
        PrestamosEquipo::prestar($orden, (int) $d['equipo_venta_id'], $d['nota'] ?? null, $request->user());

        return back()->with('success', 'Equipo prestado: salió del stock hasta que lo devuelva.');
    }

    public function devolver(Request $request, OrdenReparacion $orden, PrestamoEquipo $prestamo): RedirectResponse
    {
        abort_unless($prestamo->orden_id === $orden->id, 404);
        $d = $request->validate(['nota_devolucion' => ['nullable', 'string', 'max:300']]);
        PrestamosEquipo::devolver($prestamo, $d['nota_devolucion'] ?? null, $request->user());

        return back()->with('success', 'El equipo prestado volvió al stock.');
    }
}
