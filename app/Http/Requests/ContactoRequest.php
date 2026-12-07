<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Alta y edición de un contacto desde la ficha del cliente. */
class ContactoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $limpiar = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim(preg_replace('/[ \t]+/u', ' ', $v))) : $v;
        $this->merge([
            'valor' => $limpiar($this->input('valor')),
            'etiqueta' => $limpiar($this->input('etiqueta')),
            'observaciones' => $limpiar($this->input('observaciones')),
            'principal' => $this->boolean('principal'),
        ]);
    }

    public function rules(): array
    {
        return ClienteRequest::reglasContacto();
    }

    public function attributes(): array
    {
        return ['tipo' => 'tipo de contacto', 'valor' => 'contacto'];
    }
}
