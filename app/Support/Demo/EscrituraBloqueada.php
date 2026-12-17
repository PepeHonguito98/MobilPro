<?php

namespace App\Support\Demo;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Trabajando en DEMO o en PRUEBA se intentó escribir en la base real: la consulta no se ejecutó. */
final class EscrituraBloqueada extends RuntimeException
{
    public const MENSAJE = 'Estás en una base de prueba: este cambio es de la configuración real y no se guardó. Para hacerlo hay que trabajar en PRODUCCIÓN (la base la elige el Programador en Preferencias).';

    public function render(Request $request): Response
    {
        return self::respuesta($request);
    }

    /** 303: con Inertia, un PUT o DELETE rechazado tiene que volver con GET. */
    public static function respuesta(Request $request): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => self::MENSAJE], 409);
        }

        // En un GET, volver atrás podría ser la misma dirección (bucle).
        $destino = $request->isMethodSafe() ? redirect()->route('panel.ajustes.preferencias', status: 303) : back(303);

        return $destino->with('error', self::MENSAJE);
    }
}
