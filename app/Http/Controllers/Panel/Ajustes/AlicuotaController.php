<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Models\Alicuota;
use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\Etapa3A;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Alícuotas del desglose impositivo (plan maestro económico, etapa 3A). Son configuración
 * neutral: no hay ninguna precargada y no se decide cuál corresponde (eso es del contador).
 * Se agregan, se renombran, cambian su tasa y se desactivan; nunca se borran. Un cambio de tasa
 * no altera lo ya desglosado (cada línea guarda la tasa que tenía). Exige «ajustes.impuestos».
 */
#[Middleware('auth')]
#[Middleware('verified')]
class AlicuotaController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $this->exigirEsquema();
        $datos = $this->validar($request);
        $alicuota = Alicuota::create($datos + ['activa' => true]);
        $this->registrar('alicuota_creada', "Alícuota «{$alicuota->nombre}» creada ({$datos['tasa']} %)", $request);

        return back()->with('success', 'Alícuota agregada.');
    }

    public function update(Request $request, int $alicuota): RedirectResponse
    {
        $this->exigirEsquema();
        $alicuota = Alicuota::query()->findOrFail($alicuota);
        $datos = $this->validar($request, $alicuota) + $request->validate(['activa' => ['required', 'boolean']]);
        $alicuota->update($datos);
        $this->registrar('alicuota_modificada', "Alícuota «{$alicuota->nombre}»: {$datos['tasa']} %".($datos['activa'] ? '' : ' (desactivada)'), $request);

        return back()->with('success', 'Alícuota guardada.');
    }

    /** @return array{nombre: string, tasa: string} */
    private function validar(Request $request, ?Alicuota $actual = null): array
    {
        $request->merge(['tasa' => str_replace(',', '.', trim((string) $request->input('tasa')))]);
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:2', 'max:60', Rule::unique('alicuotas', 'nombre')->ignore($actual?->id)],
            'tasa' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/', 'numeric', 'between:0,100'],
        ], ['nombre.unique' => 'Ya existe una alícuota con ese nombre.', 'tasa.regex' => 'La tasa es un porcentaje con hasta dos decimales.', 'tasa.between' => 'La tasa tiene que estar entre 0 y 100.']);

        return ['nombre' => trim($datos['nombre']), 'tasa' => number_format((float) $datos['tasa'], 2, '.', '')];
    }

    private function exigirEsquema(): void
    {
        if (! Etapa3A::migrada()) {
            throw ValidationException::withMessages(['nombre' => 'Esta base todavía no tiene el desglose impositivo.']);
        }
    }

    private function registrar(string $accion, string $texto, Request $request): void
    {
        RegistroActividad::registrar('sistema', $accion, 'advertencia', $texto, ['usuario' => $request->user(), 'solo_admin' => true]);
    }
}
