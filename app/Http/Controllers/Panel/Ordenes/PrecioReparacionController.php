<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\PreciosReparacion as Esquema;
use App\Support\Ordenes\PreciosReparacion;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** O4: lista de precios estándar de reparaciones y el precio que se propone al cargar una orden. */
#[Middleware('auth')]
#[Middleware('verified')]
class PrecioReparacionController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Ordenes/PreciosReparacion', [
            'migrada' => Esquema::migrada(),
            'mano_obra' => Esquema::conManoObra(),
            'lista' => Esquema::migrada() ? PreciosReparacion::lista() : ['tipos' => [], 'modelos' => []],
        ]);
    }

    public function guardar(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'tipo_trabajo_id' => ['required', 'integer', 'exists:tipos_trabajo,id'],
            'dispositivo_id' => ['nullable', 'integer', 'exists:dispositivos,id'],
            'categoria' => ['required', Rule::in(array_keys(Cliente::CATEGORIAS))],
            'precio' => ['nullable', 'string', 'max:20'],
            'concepto' => ['nullable', Rule::in(array_keys(PreciosReparacion::CONCEPTOS))],
        ]);
        $texto = trim((string) ($d['precio'] ?? ''));
        $precio = $texto === '' ? null : Dinero::desdeEntrada($texto);
        if ($texto !== '' && $precio === null) {
            throw ValidationException::withMessages(['precio' => 'Escribí un importe válido (ej.: 45000 o 45000,50).']);
        }
        PreciosReparacion::guardar((int) $d['tipo_trabajo_id'], isset($d['dispositivo_id']) ? (int) $d['dispositivo_id'] : null, $d['categoria'], $precio, $request->user(), $d['concepto'] ?? 'total');

        return back()->with('success', 'Precio de lista guardado.');
    }

    /** Precio que se propone en la recepción (solo para quien carga importes). */
    public function sugerencia(Request $request): JsonResponse
    {
        abort_unless(DatosEconomicos::mostrarImportes($request->user()), 403);
        $d = $request->validate([
            'tipos' => ['array', 'max:6'],
            'tipos.*' => ['integer'],
            'dispositivo_id' => ['nullable', 'integer'],
            'categoria' => ['required', Rule::in(array_keys(Cliente::CATEGORIAS))],
        ]);

        return response()->json(['sugerido' => PreciosReparacion::sugerido(array_map('intval', $d['tipos'] ?? []),
            isset($d['dispositivo_id']) ? (int) $d['dispositivo_id'] : null, $d['categoria'])]);
    }
}
