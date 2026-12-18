<?php

namespace App\Http\Controllers\Panel\Novedades;

use App\Http\Controllers\Controller;
use App\Support\Novedades\Novedades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use InvalidArgumentException;

/**
 * Novedades del sistema (modal con capturas): marcar como vistas, volver a verlas y activarlas en Ajustes.
 * La lógica vive en App\Support\Novedades.
 */
#[Middleware('auth')]
class NovedadesController extends Controller
{
    /** Todas las activas que la persona puede ver (opción «Novedades» del menú de usuario). */
    public function index(Request $request): JsonResponse
    {
        return response()->json(Novedades::visibles($request->user()));
    }

    /** Al cerrar el modal: las mostradas quedan vistas y no vuelven a aparecer (hasta que se reactiven). */
    public function vistas(Request $request): RedirectResponse
    {
        $datos = $request->validate(['claves' => ['required', 'array', 'max:50'], 'claves.*' => ['string', 'max:80']]);
        Novedades::marcarVistas($request->user(), $datos['claves']);

        return back();
    }

    /** Ajustes → Novedades: activar (se muestra una vez a cada uno) o desactivar. */
    public function cambiar(Request $request, string $clave): RedirectResponse
    {
        $activa = $request->validate(['activa' => ['required', 'boolean']])['activa'];
        try {
            Novedades::cambiar($clave, (bool) $activa, $request->user());
        } catch (InvalidArgumentException $e) {
            abort(404, $e->getMessage());
        }

        return back()->with('success', $activa ? 'Novedad activada: se mostrará una vez a cada persona.' : 'Novedad desactivada.');
    }
}
