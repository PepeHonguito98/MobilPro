<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenReparacion;
use App\Support\Esquema\Correcciones;
use App\Support\Ordenes\Cronometro;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

/**
 * Cronómetro de una orden (etapa 17D): iniciar, pausar, reanudar y finalizar.
 *
 * Correcciones funcionales: con la base actualizada el reloj es automático (RelojOrden):
 * arranca al tomar la orden y se detiene solo; no se maneja a mano. Los tramos manuales
 * anteriores se conservan como historial.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CronometroController extends Controller
{
    public const ACCIONES = ['iniciar', 'pausar', 'reanudar', 'finalizar'];

    public function __invoke(Request $request, OrdenReparacion $orden, string $accion): RedirectResponse
    {
        abort_unless(in_array($accion, self::ACCIONES, true), 404);
        if (Correcciones::migrada()) {
            throw ValidationException::withMessages(['cronometro' => 'El reloj de la orden es automático: arranca cuando un técnico toma la orden y se detiene solo.']);
        }
        match ($accion) {
            'iniciar', 'reanudar' => Cronometro::iniciar($orden, $request->user()),
            'pausar' => Cronometro::detener($orden, $request->user(), 'pausa'),
            'finalizar' => Cronometro::detener($orden, $request->user(), 'fin'),
        };

        return back()->with('success', match ($accion) {
            'iniciar' => "Cronómetro iniciado en {$orden->numero}.",
            'reanudar' => "Cronómetro reanudado en {$orden->numero}.",
            'pausar' => 'Cronómetro en pausa.',
            'finalizar' => 'Trabajo finalizado: el tiempo quedó registrado.',
        });
    }
}
