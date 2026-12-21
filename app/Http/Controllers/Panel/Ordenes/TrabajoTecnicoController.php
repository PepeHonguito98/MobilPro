<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenChecklistTecnico;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Estadisticas\EstadisticasTaller;
use App\Support\Ordenes\TableroTaller;
use App\Support\Ordenes\TrabajoTecnico;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * P01 — Acciones del técnico sobre una orden: cerrar (OK / no reparada), falta repuesto,
 * y checklist opcional. Las reglas están en App\Support\Ordenes\TrabajoTecnico.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class TrabajoTecnicoController extends Controller
{
    /** Repuestos del inventario y los que no están en él (P01 v3), al terminar la orden o al guardarlos antes. */
    private const REGLAS_REPUESTOS = [
        'repuestos' => ['nullable', 'array', 'max:20'],
        'repuestos.*.articulo_inventario_id' => ['required', 'integer'],
        'repuestos.*.cantidad' => ['required', 'integer', 'min:1', 'max:100'],
        // Complemento P01: proveedor opcional de cada repuesto (del registro general).
        'repuestos.*.proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
        'externos' => ['nullable', 'array', 'max:20'],
        'externos.*.descripcion' => ['required', 'string', 'max:150'],
        'externos.*.costo' => ['required', 'numeric', 'min:0', 'max:999999999999'],
        'externos.*.cantidad' => ['nullable', 'integer', 'min:1', 'max:100'],
        'externos.*.proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
    ];

    private const MENSAJES_REPUESTOS = [
        'externos.*.descripcion.required' => 'Escribí qué repuesto se usó.',
        'externos.*.costo.required' => 'Indicá el costo del repuesto.',
        'externos.*.costo.numeric' => 'Costo no válido (ej.: 15000 o 15000.50).',
        'repuestos.*.proveedor_id.exists' => 'El proveedor elegido ya no existe: elegí otro o dejalo vacío.',
        'externos.*.proveedor_id.exists' => 'El proveedor elegido ya no existe: elegí otro o dejalo vacío.',
    ];

    /** P01c: «ORDEN LISTA» — repuestos, trabajo realizado, resultado y control de calidad opcional. */
    public function cerrar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        return $this->terminar($request, $orden, false);
    }

    /** Cierra como lista la orden que tomó otro técnico, con el control de calidad de quien cierra («ordenes.control_calidad»). */
    public function cerrarConControl(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        return $this->terminar($request, $orden, true);
    }

    private function terminar(Request $request, OrdenReparacion $orden, bool $conControl): RedirectResponse
    {
        self::leerCostos($request);
        $d = $request->validate([
            'reparacion_mia' => ['nullable', 'boolean'],
            'resultado' => ['required', Rule::in(array_keys(TrabajoTecnico::RESULTADOS))],
            // El texto lo controla el servicio, junto con el resto de los faltantes (Requisitos).
            'trabajo' => ['nullable', 'string', 'max:5000'],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'control' => ['nullable', 'array'],
            'control.*.resultado' => ['nullable', 'string'],
            'control.*.observacion' => ['nullable', 'string', 'max:250'],
            'control_observaciones' => ['nullable', 'string', 'max:2000'],
            'confirmar_equipo' => ['nullable', 'boolean'],
            // P01 v3: mensaje con el que se informó el trabajo.
            'mensaje_cliente_id' => ['nullable', 'integer'],
            ...self::REGLAS_REPUESTOS,
        ], [
            'resultado.required' => 'Elegí el resultado: OK o No reparado.',
            ...self::MENSAJES_REPUESTOS,
        ]);
        // Del control solo cuentan los ítems respondidos (si no se respondió ninguno, no hubo control).
        $control = collect($d['control'] ?? [])->filter(fn ($r) => is_array($r) && ($r['resultado'] ?? '') !== '')->all();

        return back()->with('success', TrabajoTecnico::cerrar($orden, $d['resultado'], (string) ($d['trabajo'] ?? ''), $d['observacion'] ?? null,
            $request->user(), array_values($d['repuestos'] ?? []), $control === [] ? null : $control, $d['control_observaciones'] ?? null,
            (bool) ($d['confirmar_equipo'] ?? true), array_values($d['externos'] ?? []),
            isset($d['mensaje_cliente_id']) ? (int) $d['mensaje_cliente_id'] : null, $conControl, (bool) ($d['reparacion_mia'] ?? false)));
    }

    /** Asigna a la orden los repuestos elegidos, sin terminarla (en prueba no cuentan en el costo hasta confirmarlos). */
    public function guardarRepuestos(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        self::leerCostos($request);
        $d = $request->validate(self::REGLAS_REPUESTOS + ['prueba' => ['nullable', 'boolean']], self::MENSAJES_REPUESTOS);

        return back()->with('success', TrabajoTecnico::guardarRepuestos($orden, array_values($d['repuestos'] ?? []), array_values($d['externos'] ?? []),
            (bool) ($d['prueba'] ?? false), $request->user()));
    }

    private static function leerCostos(Request $request): void
    {
        // P01 v3: el costo de un repuesto externo se escribe como en el mostrador («15000», «15.000» o «15.000,50»).
        if (is_array($request->input('externos'))) {
            $request->merge(['externos' => collect($request->input('externos'))->map(function ($e) {
                if (is_array($e) && isset($e['costo']) && is_scalar($e['costo'])) {
                    $c = trim((string) $e['costo']);
                    if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $c)) {
                        $c = str_replace('.', '', $c);
                    }
                    $e['costo'] = $c === '' ? null : (Dinero::desdeEntrada($c) ?? $c);
                }

                return $e;
            })->all()]);
        }
    }

    /** P01c: diagnóstico / trabajo a realizar y precio, en un solo paso. */
    public function diagnosticoPrecio(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $precio = trim((string) $request->input('precio'));
        // Se escribe como en el mostrador: «30000», «30.000» o «30.000,50».
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $precio)) {
            $precio = str_replace('.', '', $precio);
        }
        $request->merge(['precio' => $precio === '' ? null : (Dinero::desdeEntrada($precio) ?? $precio)]);
        $d = $request->validate([
            'diagnostico' => ['nullable', 'string', 'max:5000'],
            'precio' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            'confirmar_equipo' => ['nullable', 'boolean'],
        ], ['precio.regex' => 'Precio no válido (ej.: 15000 o 15000,50).']);

        return back()->with('success', TrabajoTecnico::diagnosticoYPrecio($orden, (string) ($d['diagnostico'] ?? ''), $d['precio'] ?? null,
            (bool) ($d['confirmar_equipo'] ?? false), $request->user()));
    }

    /** P01c: «REPARACIÓN APROBADA» (el cliente aceptó el precio). */
    public function aprobar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate(['medio' => ['nullable', Rule::in(array_keys(OrdenCotizacion::MEDIOS_AUTORIZACION))]]);

        return back()->with('success', TrabajoTecnico::aprobar($orden, $d['medio'] ?? 'presencial', $request->user()));
    }

    public function faltaRepuesto(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'material' => ['required', 'string', 'min:2', 'max:160'],
            'nota' => ['nullable', 'string', 'max:2000'],
        ], ['material.required' => 'Indicá qué repuesto o material falta.']);

        return back()->with('success', TrabajoTecnico::faltaRepuesto($orden, $d['material'], $d['nota'] ?? null, $request->user()));
    }

    public function comprobacion(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate(['texto' => ['required', 'string', 'min:2', 'max:160']], ['texto.required' => 'Escribí la comprobación.']);
        TrabajoTecnico::agregarComprobacion($orden, $d['texto'], $request->user());

        return back()->with('success', 'Comprobación agregada al checklist.');
    }

    public function marcar(Request $request, OrdenReparacion $orden, int $item): RedirectResponse
    {
        $d = $request->validate(['hecho' => ['required', 'boolean']]);
        $c = OrdenChecklistTecnico::query()->where('orden_id', $orden->id)->findOrFail($item);
        TrabajoTecnico::marcarComprobacion($c, (bool) $d['hecho'], $request->user());

        return back();
    }

    /** Estructura de estadísticas del taller (JSON) para quien supervisa. */
    public function estadisticas(Request $request): JsonResponse
    {
        abort_unless(TableroTaller::supervisa($request->user()), 403);
        $d = $request->validate(['desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde']]);
        $tz = CuentaCorriente::ZONA;
        $desde = isset($d['desde']) ? Carbon::parse($d['desde'], $tz)->startOfDay() : Carbon::now($tz)->startOfMonth();
        $hasta = isset($d['hasta']) ? Carbon::parse($d['hasta'], $tz)->endOfDay() : Carbon::now($tz)->endOfDay();
        $app = config('app.timezone');

        return response()->json(['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')]
            + EstadisticasTaller::resumen($desde->copy()->setTimezone($app), $hasta->copy()->setTimezone($app)));
    }
}
