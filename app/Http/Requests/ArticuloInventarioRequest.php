<?php

namespace App\Http\Requests;

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Support\Esquema\CodigosCaja;
use App\Support\Inventario\Cajas\CodigoCaja;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validación del formulario de artículo (crear y editar).
 *
 * - marca_id: marca del catálogo (obligatoria).
 * - dispositivo_principal_id: modelo principal, de esa marca. Obligatorio al crear y
 *   en los artículos que ya tienen principal; los migrados que todavía no tienen uno
 *   (pendientes) se pueden guardar sin él, para no bloquear cambios de precio o stock.
 * - dispositivos: compatibles adicionales (de cualquier marca).
 * Las compatibilidades y los proveedores llegan como listas.
 */
class ArticuloInventarioRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        app()->setLocale('es');

        $this->merge([
            'calidad' => $this->input('calidad') ?: null,
            'categoria' => $this->input('categoria') ?: null,
            'nombre' => trim((string) $this->input('nombre')) ?: null,
            'color' => ArticuloInventario::normalizarColor($this->input('color')),
            ...($this->has('codigo_caja') ? ['codigo_caja' => CodigoCaja::normalizar($this->input('codigo_caja'))] : []),
        ]);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $libre = ArticuloInventario::esLibre($this->categoriaFinal());

        return [
            // Insumos, accesorios y otros: nombre propio; marca y modelo opcionales.
            'nombre' => [$libre ? 'required' : 'nullable', 'string', 'max:120'],
            'marca_id' => [$libre ? 'nullable' : 'required', 'integer', 'exists:marcas,id'],
            'dispositivo_principal_id' => [! $libre && $this->principalObligatorio() ? 'required' : 'nullable', 'integer', 'exists:dispositivos,id'],
            'descripcion' => ['nullable', 'string'],
            'precio_venta' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'stock' => ['required', 'integer', 'min:0'],
            'stock_minimo' => ['required', 'integer', 'min:0'],
            'en_camino' => ['required', 'integer', 'min:0'],
            'activo' => ['boolean'],
            'con_marco' => ['boolean'],
            'color' => ['nullable', 'string', 'max:50'],
            'calidad' => ['nullable', Rule::in(ArticuloInventario::CALIDADES)],
            // Complemento P01: vacío = no se cambia (al crear queda «modulo», el valor por defecto de la base).
            'categoria' => ['nullable', Rule::in(array_keys(ArticuloInventario::CATEGORIAS))],
            // Código de caja (SAM-001/OM). Vacío = se asigna solo.
            'codigo_caja' => CodigosCaja::migrada() ? ['nullable', 'string', 'max:20', 'regex:'.CodigoCaja::PATRON,
                Rule::unique('articulos_inventario', 'codigo_caja')->ignore($this->route('articulo') instanceof ArticuloInventario ? $this->route('articulo')->id : null)] : ['prohibited'],

            'dispositivos' => ['array'],
            'dispositivos.*' => ['integer', 'distinct', 'exists:dispositivos,id'],

            'proveedores' => ['array'],
            'proveedores.*.proveedor_id' => ['required', 'integer', 'distinct', 'exists:proveedores,id'],
            'proveedores.*.coste_usdt' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'proveedores.*.referencia' => ['nullable', 'string', 'max:100'],
            'proveedores.*.observaciones' => ['nullable', 'string'],
            'proveedores.*.preferido' => ['boolean'],

            // Al editar: unidades de cada proveedor (null = «Sin proveedor»). Con ellas el total es la suma y el campo
            // «stock» no se usa (StockPorProveedorFicha).
            'stock_proveedores' => ['sometimes', 'array', 'max:50'],
            'stock_proveedores.*.proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
            'stock_proveedores.*.cantidad' => ['required', 'integer', 'min:0', 'max:999999'],

            // URL del listado al que se vuelve después de guardar. No se guarda en la base;
            // el controlador la valida con RetornoInventario::seguro().
            'volver' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** Categoría con la que queda el artículo: la enviada o (vacía) la que ya tenía. */
    public function categoriaFinal(): string
    {
        $articulo = $this->route('articulo');

        return (string) ($this->input('categoria')
            ?: ($articulo instanceof ArticuloInventario ? ($articulo->categoria ?? 'modulo') : 'modulo'));
    }

    /** Al crear, siempre; al editar, si el artículo ya tenía un modelo principal. */
    private function principalObligatorio(): bool
    {
        $articulo = $this->route('articulo');

        return ! $articulo instanceof ArticuloInventario
            || $articulo->dispositivos()->wherePivot('principal', true)->exists();
    }

    public function attributes(): array
    {
        return [
            'marca_id' => 'marca',
            'dispositivo_principal_id' => 'modelo principal',
            'precio_venta' => 'precio de venta',
            'stock_minimo' => 'stock mínimo',
            'en_camino' => 'en camino',
            'dispositivos.*' => 'dispositivo',
            'proveedores.*.proveedor_id' => 'proveedor',
            'proveedores.*.coste_usdt' => 'precio del proveedor',
        ];
    }

    public function messages(): array
    {
        return [
            'dispositivos.*.distinct' => 'El dispositivo ya está en la lista de compatibilidades.',
            'proveedores.*.proveedor_id.distinct' => 'El proveedor está repetido.',
            'calidad.in' => 'La calidad debe ser ORIGINAL, OLED o INCELL.',
            'categoria.in' => 'Elegí una categoría de la lista.',
            'codigo_caja.regex' => 'El código de caja se escribe como SAM-001, SAM-001/M o SAM-001/OM.',
            'codigo_caja.unique' => 'Ese código de caja ya es de otro artículo.',
            'marca_id.required' => 'Elegí la marca (o creala si no existe).',
            'nombre.required' => 'Escribí el nombre del artículo.',
            'dispositivo_principal_id.required' => 'Elegí el modelo principal (o crealo si no existe).',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $preferidos = collect($this->input('proveedores', []))
                    ->filter(fn ($p) => filter_var($p['preferido'] ?? false, FILTER_VALIDATE_BOOL))
                    ->count();

                if ($preferidos > 1) {
                    $validator->errors()->add('proveedores', 'Solo puede haber un proveedor preferido.');
                }

                // Un renglón por proveedor (también uno solo «Sin proveedor»).
                $renglones = collect($this->input('stock_proveedores', []))->map(fn ($r) => (string) ($r['proveedor_id'] ?? ''));
                if ($renglones->count() !== $renglones->unique()->count()) {
                    $validator->errors()->add('stock_proveedores', 'Hay un proveedor repetido en el stock por proveedor.');
                }

                // El modelo principal tiene que ser de la marca del artículo.
                $principal = $this->input('dispositivo_principal_id');
                if ($principal && $this->input('marca_id')
                    && (int) Dispositivo::whereKey($principal)->value('marca_id') !== (int) $this->input('marca_id')) {
                    $validator->errors()->add('dispositivo_principal_id', 'El modelo principal tiene que ser de la marca elegida.');
                }
            },
        ];
    }
}
