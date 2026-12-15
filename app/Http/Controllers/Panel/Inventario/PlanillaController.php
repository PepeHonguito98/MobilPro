<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Support\Inventario\Planilla\GoogleSheets;
use App\Support\Inventario\Planilla\Sincronizador;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use RuntimeException;

/** Planillas de Google para clientes: enviarlas en el momento y encender o apagar la actualización automática. */
#[Middleware('auth')]
#[Middleware('verified')]
class PlanillaController extends Controller
{
    public function enviar(Sincronizador $sincronizador): RedirectResponse
    {
        abort_if(Sincronizador::resumen() === null, 404);
        set_time_limit(180); // Google puede tardar
        try {
            $r = $sincronizador->enviar(forzar: true);
        } catch (RuntimeException $e) {
            return $this->fallo($e);
        }
        if ($r['errores'] !== []) {
            return back()->with('error', collect($r['errores'])->map(fn ($m, $d) => GoogleSheets::DOCUMENTOS[$d]['nombre'].": {$m}")->implode(' '));
        }

        return back()->with('success', count($r['enviados']) === 1 ? 'Planilla actualizada.' : 'Planillas actualizadas.');
    }

    public function automatica(Request $request): RedirectResponse
    {
        abort_if(Sincronizador::resumen() === null, 404);
        $encender = (bool) $request->validate(['encendida' => ['required', 'boolean']])['encendida'];
        if (! $encender) {
            Sincronizador::apagar($request->user());

            return back()->with('success', 'Actualización automática apagada.');
        }
        set_time_limit(120);
        try {
            Sincronizador::encender($request->user());
        } catch (RuntimeException $e) {
            return $this->fallo($e);
        }

        return back()->with('success', 'Actualización automática encendida.');
    }

    /** Un error inesperado (la base de datos, por ejemplo) sigue su curso normal: no se muestra su detalle. */
    private function fallo(RuntimeException $e): RedirectResponse
    {
        throw_if($e::class !== RuntimeException::class, $e);

        return back()->with('error', $e->getMessage());
    }
}
