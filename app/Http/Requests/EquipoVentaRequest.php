<?php

namespace App\Http\Requests;

use App\Models\EquipoVenta;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validación del formulario de equipo para la venta (alta y edición).
 *
 * Solo el modelo del catálogo es obligatorio: lo demás puede quedar vacío
 * mientras no se conozca (vacío ≠ 0: stock vacío = "sin cargar").
 * No permite duplicar una variante nueva (mismo modelo, condición, almacenamiento y RAM).
 */
class EquipoVentaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** Campos vacíos del formulario ("") se guardan como NULL (sin informar). */
    protected function prepareForValidation(): void
    {
        $nulos = ['condicion', 'ram_gb', 'almacenamiento_gb', 'precio_venta', 'stock', 'stock_minimo', 'estado_fisico',
            'bateria_porcentaje', 'accesorios', 'descripcion', 'observaciones', 'motivo_revision', 'proveedor_id'];
        $limpio = [];
        foreach ($nulos as $campo) {
            $valor = $this->input($campo);
            $limpio[$campo] = is_string($valor) && trim($valor) === '' ? null : (is_string($valor) ? trim($valor) : $valor);
        }
        $this->merge($limpio + ['requiere_revision' => $this->boolean('requiere_revision')]);
    }

    public function rules(): array
    {
        return [
            'dispositivo_id' => ['required', 'integer', 'exists:dispositivos,id'],
            'condicion' => ['nullable', Rule::in(EquipoVenta::CONDICIONES)],
            'ram_gb' => ['nullable', 'integer', 'min:1', 'max:64'],
            'almacenamiento_gb' => ['nullable', 'integer', 'min:1', 'max:4096'],
            'precio_venta' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'stock' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'stock_minimo' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'estado_fisico' => ['nullable', 'string', 'max:120'],
            'bateria_porcentaje' => ['nullable', 'integer', 'min:0', 'max:100'],
            'accesorios' => ['nullable', 'string', 'max:255'],
            'descripcion' => ['nullable', 'string', 'max:5000'],
            'observaciones' => ['nullable', 'string', 'max:5000'],
            'requiere_revision' => ['boolean'],
            'motivo_revision' => ['nullable', 'string', 'max:255'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'dispositivo_id.required' => 'Elegí el modelo del catálogo (o crealo si no existe).',
            'bateria_porcentaje.max' => 'La batería va de 0 a 100 %.',
        ];
    }

    /** Una variante nueva (o sin condición) no se repite: se edita la existente. */
    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $igual = EquipoVenta::varianteExistente(
                (int) $this->input('dispositivo_id'),
                $this->input('condicion'),
                $this->input('almacenamiento_gb') === null ? null : (int) $this->input('almacenamiento_gb'),
                $this->input('ram_gb') === null ? null : (int) $this->input('ram_gb'),
                $this->route('equipo')?->id,
            );
            if ($igual) {
                $v->errors()->add('dispositivo_id', "Ya existe esta variante (equipo #{$igual->id}): editá esa en lugar de crear otra.");
            }
        }];
    }
}
