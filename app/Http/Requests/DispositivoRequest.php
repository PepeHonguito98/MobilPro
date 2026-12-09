<?php

namespace App\Http\Requests;

use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\Marca;
use App\Support\Ordenes\TiposEquipo;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alta / edición de un dispositivo del catálogo.
 *
 * La marca llega como marca_id (existente) o marca_nueva (se crea, sin duplicar).
 * Evita duplicados:
 * - el modelo es único por marca (sin distinguir mayúsculas);
 * - tampoco se acepta el "mismo modelo escrito distinto": "A13" choca con
 *   "Galaxy A13" porque los dos tienen la clave "a13" (Dispositivo::claveDe);
 * - cada código técnico es único en todo el catálogo.
 * "activo" no se recibe: es automático (activo = algún módulo lo usa).
 */
class DispositivoRequest extends FormRequest
{
    /** Limpia los datos antes de validar: códigos en mayúsculas sin espacios, modelo y marca prolijos. */
    protected function prepareForValidation(): void
    {
        app()->setLocale('es');

        $codigos = collect($this->input('codigos', []))
            ->map(fn ($c) => DispositivoCodigo::normalizar((string) $c))
            ->filter()
            ->values()
            ->all();

        $this->merge([
            'modelo' => Dispositivo::normalizarModelo((string) $this->input('modelo')),
            'marca_nueva' => $this->filled('marca_nueva') ? Marca::normalizar($this->input('marca_nueva')) : null,
            'codigos' => $codigos,
        ]);
        if ($this->has('tipo_equipo')) {
            $this->merge(['tipo_equipo' => $this->filled('tipo_equipo') ? (string) $this->input('tipo_equipo') : null]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'marca_id' => ['nullable', 'required_without:marca_nueva', 'integer', 'exists:marcas,id'],
            'marca_nueva' => ['nullable', 'required_without:marca_id', 'string', 'max:100'],
            'modelo' => ['required', 'string', 'max:150'],
            'codigos' => ['array'],
            'codigos.*' => ['string', 'max:50', 'distinct'],
            'observaciones' => ['nullable', 'string'],
            // P01 v3: tipo de equipo del catálogo de tipos (también uno desactivado); vacío = se infiere del nombre.
            'tipo_equipo' => ['nullable', 'string', Rule::in(array_column(TiposEquipo::lista(false), 'clave'))],
        ];
    }

    public function attributes(): array
    {
        return [
            'marca_id' => 'marca',
            'marca_nueva' => 'marca nueva',
            'modelo' => 'modelo comercial',
            'codigos.*' => 'código técnico',
        ];
    }

    public function messages(): array
    {
        return [
            'codigos.*.distinct' => 'El código técnico está repetido.',
        ];
    }

    /** Validaciones que necesitan consultar la base (se ejecutan después de las reglas simples). */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $actual = $this->route('dispositivo');
                $marcaId = $this->marcaId();

                // Modelo duplicado dentro de la misma marca: igual, o igual una vez normalizado.
                if ($marcaId !== null) {
                    $existente = Dispositivo::deMarcaYModelo($marcaId, $this->input('modelo'));
                    if ($existente && $existente->id !== $actual?->id) {
                        $validator->errors()->add('modelo', 'Ese modelo ya existe en el catálogo para esta marca.');
                    } else {
                        $marca = Marca::find($marcaId)->nombre;
                        $parecido = Dispositivo::deMarcaYClave($marcaId, Dispositivo::claveDe($marca, $this->input('modelo')));
                        if ($parecido && $parecido->id !== $actual?->id) {
                            $validator->errors()->add('modelo', "Ese modelo ya existe en el catálogo como \"{$parecido->modelo}\".");
                        }
                    }
                }

                // Códigos técnicos usados por otro dispositivo.
                $usados = DispositivoCodigo::query()
                    ->whereIn('codigo', $this->input('codigos', []))
                    ->when($actual, fn ($q) => $q->where('dispositivo_id', '!=', $actual->id))
                    ->with('dispositivo:id,modelo')
                    ->get();

                foreach ($usados as $codigo) {
                    $validator->errors()->add('codigos', "El código {$codigo->codigo} ya pertenece a {$codigo->dispositivo->modelo}.");
                }
            },
        ];
    }

    /** Id de la marca elegida, o de la marca nueva si ya existía con ese nombre. */
    public function marcaId(): ?int
    {
        if ($this->filled('marca_id')) {
            return (int) $this->input('marca_id');
        }

        return Marca::where('nombre', $this->input('marca_nueva'))->value('id');
    }
}
