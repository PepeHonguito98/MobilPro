<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenPausa;
use App\Models\OrdenReparacion;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Ordenes\ClienteInformado;
use App\Support\Ordenes\DatosProtegidos;
use App\Support\Ordenes\Pausas;
use App\Support\Ordenes\Tecnicos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Seguimiento de una orden: pausar y retomar, pasarla a otro técnico, riesgo de apagado y cliente informado.
 * Las reglas (quién puede y cuándo) están en App\Support\Ordenes.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class OrdenSeguimientoController extends Controller
{
    public function pausar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'motivo' => ['required', Rule::in(array_keys(OrdenPausa::MOTIVOS))],
            'detalle' => ['nullable', 'string', 'max:300'],
            'material' => ['nullable', 'required_if:motivo,repuesto', 'string', 'min:2', 'max:160'],
            'cantidad' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'articulo_inventario_id' => ['nullable', 'integer', 'exists:articulos_inventario,id'],
        ], ['motivo.required' => 'Elegí el motivo de la pausa.', 'material.required_if' => 'Indicá qué repuesto o material falta.']);

        return back()->with('success', Pausas::pausar($orden, $d['motivo'], $d['detalle'] ?? null, $d, $request->user()));
    }

    public function retomar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate(['nota' => ['nullable', 'string', 'max:2000']]);

        return back()->with('success', Pausas::retomar($orden, $d['nota'] ?? null, $request->user()));
    }

    public function traspasar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'tecnico_id' => ['required', 'integer'],
            'con_trabajo' => ['boolean'],
            'trabajo' => ['nullable', 'required_if_accepted:con_trabajo', 'string', 'min:3', 'max:1500'],
        ], ['tecnico_id.required' => 'Elegí a quién le pasás la orden.', 'trabajo.required_if_accepted' => 'Contá qué trabajo se hizo.']);

        return back()->with('success', Tecnicos::traspasar($orden, (int) $d['tecnico_id'], $request->user(),
            ($d['con_trabajo'] ?? false) ? $d['trabajo'] : null));
    }

    public function riesgoApagado(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        MejorasOrdenes::exigir();
        abort_unless($request->user()->can('ordenes.editar') || $request->user()->can('ordenes.trabajar'), 403);
        $acepta = $request->validate(['acepta' => ['required', 'boolean']])['acepta'];
        if ((bool) $orden->acepta_riesgo_apagado !== (bool) $acepta) {
            $orden->forceFill(['acepta_riesgo_apagado' => (bool) $acepta])->save();
            DatosProtegidos::registrarCambio($orden, 'acepta_riesgo_apagado', $acepta ? 'No' : 'Sí', $acepta ? 'Sí' : 'No', $request->user());
        }

        return back()->with('success', $acepta ? 'Quedó registrado: el cliente acepta los riesgos de apagado.' : 'Se quitó la aceptación del riesgo de apagado.');
    }

    public function clienteInformado(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        abort_unless(ClienteInformado::puede($request->user()), 403);
        $informado = (bool) $request->validate(['informado' => ['required', 'boolean']])['informado'];
        ClienteInformado::marcar($orden, $informado, $request->user());

        return back()->with('success', $informado ? 'Cliente informado.' : 'Se quitó la marca «Cliente informado».');
    }
}
