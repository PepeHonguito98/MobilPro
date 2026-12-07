<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenReparacion;
use App\Support\Ordenes\ControlCalidad;
use App\Support\Ordenes\Finalizacion;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\VerificacionEquipo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

/**
 * Correcciones funcionales: verificación técnica del equipo, checklist de control de
 * calidad y «Orden lista». Cada acción vuelve a validar sus reglas en el servidor.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class OrdenControlController extends Controller
{
    /** El técnico confirma marca, modelo, versión e identificadores tal como están. */
    public function confirmarEquipo(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        VerificacionEquipo::confirmar($orden, $request->user());

        return back()->with('success', 'Datos del equipo verificados.');
    }

    /** El técnico completa o corrige datos del equipo (queda el valor anterior y el nuevo). */
    public function modificarEquipo(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'dispositivo_id' => ['nullable', 'integer'],
            'equipo_no_catalogado' => ['nullable', 'string', 'max:150'],
            'variante' => ['nullable', 'in:4G,5G'],
            'codigo_tecnico' => ['nullable', 'string', 'max:50'],
            'imei1' => ['nullable', 'string', 'max:20'],
            'imei2' => ['nullable', 'string', 'max:20'],
            'serie' => ['nullable', 'string', 'max:60'],
            'identificacion_adicional' => ['nullable', 'string', 'max:100'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);
        $motivo = $datos['motivo'] ?? null;
        unset($datos['motivo']);
        // Solo los campos que llegaron (validate() devuelve los presentes, también los vacíos).
        // Etapa 22: lo que fijó alguien de mayor nivel queda como solicitud de aprobación.
        $solicitudes = VerificacionEquipo::modificar($orden, $datos, $request->user(), $motivo);

        return back()->with('success', $solicitudes > 0
            ? "Se aplicó lo que podías cambiar. {$solicitudes} ".($solicitudes === 1 ? 'dato quedó' : 'datos quedaron').' pendiente de aprobación (lo fijó alguien con más autoridad).'
            : 'Datos del equipo corregidos y verificados.');
    }

    /** Checklist de control de calidad (primer o segundo control). */
    public function controlCalidad(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate([
            'items' => ['required', 'array'],
            'items.*.resultado' => ['nullable', 'string', 'in:verificado,no_verificado,no_corresponde'],
            'items.*.observacion' => ['nullable', 'string', 'max:250'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'token' => ['nullable', 'string', 'size:40'],
        ]);
        $control = ControlCalidad::registrar($orden, $datos['items'], $datos['observaciones'] ?? null, $request->user(), $datos['token'] ?? null);

        return back()->with('success', $control->resultado === 'aprobado'
            ? ($control->numero > 1 ? 'Segundo control de calidad aprobado.' : 'Control de calidad aprobado: ya se puede marcar la orden como lista.')
            : 'Control de calidad registrado con observaciones: la orden no puede pasar a lista todavía.');
    }

    /** «Orden lista»: pasa a «Listo para retirar» si el checklist y la verificación lo permiten. */
    public function lista(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate(['observacion' => ['nullable', 'string', 'max:2000']]);
        if (($faltan = Finalizacion::pendientesLista($orden)) !== []) {
            throw ValidationException::withMessages(['estado' => 'Todavía no se puede marcar lista: '.implode(' ', $faltan)]);
        }
        FlujoOrden::cambiar($orden, 'listo_para_retirar', $datos['observacion'] ?? 'Orden lista', $request->user());

        return back()->with('success', "Orden {$orden->numero} lista para retirar.");
    }

    /** «Sin reparación»: con motivo obligatorio (queda en el historial con usuario y fecha). */
    public function sinReparacion(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:'.Finalizacion::MINIMO_MOTIVO, 'max:2000']], [
            'motivo.*' => 'Escribí el motivo por el que el equipo queda sin reparación (al menos '.Finalizacion::MINIMO_MOTIVO.' caracteres).',
        ]);
        FlujoOrden::cambiar($orden, 'sin_reparacion', $datos['motivo'], $request->user());

        return back()->with('success', "Orden {$orden->numero}: sin reparación.");
    }
}
