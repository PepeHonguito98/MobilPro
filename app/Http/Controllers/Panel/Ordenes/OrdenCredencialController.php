<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenReparacion;
use App\Support\Ordenes\CredencialesEquipo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Credencial de desbloqueo de una orden (etapa 13). Ver App\Support\Ordenes\CredencialesEquipo.
 *
 * "ver" es la ÚNICA respuesta que lleva el dato: JSON sin caché, para quien ve la orden. Cada
 * intento (también los rechazados) queda registrado.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class OrdenCredencialController extends Controller
{
    public function registrar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'metodo' => ['required', Rule::in(CredencialesEquipo::METODOS_CON_DATO)],
            'credencial_valor' => ['required', 'string', 'max:128'],
            'credencial_consentimiento' => ['accepted'],
        ], ['credencial_consentimiento.accepted' => 'Hace falta el consentimiento del cliente para registrar el desbloqueo.']);
        abort_unless(CredencialesEquipo::puedeRegistrar($request->user()), 403);
        if ($error = CredencialesEquipo::errorDeValor($datos['metodo'], $datos['credencial_valor'])) {
            return back()->withErrors(['credencial_valor' => $error]);
        }
        CredencialesEquipo::registrar($orden, $datos['metodo'], $datos['credencial_valor'], true, $request->user(), $request->ip());

        return back()->with('success', 'Desbloqueo registrado (guardado cifrado).');
    }

    public function ver(Request $request, OrdenReparacion $orden): JsonResponse
    {
        $usuario = $request->user();
        if (! CredencialesEquipo::puedeVer($usuario)) {
            CredencialesEquipo::anotar($orden, $usuario, 'denegado', $request->ip());

            return self::sinCache(response()->json(['message' => 'No tenés permiso para ver credenciales de equipos.'], 403));
        }

        $dato = CredencialesEquipo::revelar($orden->load('credencial'), $usuario, $request->ip());

        return self::sinCache(response()->json(['metodo' => $dato['metodo'], 'credencial_valor' => $dato['valor']]));
    }

    public function eliminar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        CredencialesEquipo::eliminar($orden, $request->user(), 'Eliminada a mano', false, $request->ip());

        return back()->with('success', 'Credencial eliminada.');
    }

    private static function sinCache(JsonResponse $r): JsonResponse
    {
        $r->headers->set('Cache-Control', 'no-store, private');
        $r->headers->set('Pragma', 'no-cache');

        return $r;
    }
}
