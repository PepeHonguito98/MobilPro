<?php

namespace App\Http\Requests;

use App\Models\Cliente;
use App\Models\ClienteContacto;
use App\Models\ClienteDatosFiscales;
use App\Support\Clientes\Telefonos;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Alta y edición de cliente: datos personales, datos de facturación (todos opcionales)
 * y, solo en el alta, la lista inicial de contactos. Después los contactos se
 * administran desde la ficha (ClienteContactoController).
 */
class ClienteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** Textos sin espacios de más; los vacíos ("") pasan a NULL. */
    protected function prepareForValidation(): void
    {
        $limpiar = fn ($v) => is_string($v) ? (trim(preg_replace('/\s+/u', ' ', $v)) === '' ? null : trim(preg_replace('/[ \t]+/u', ' ', $v))) : $v;

        $fiscal = collect((array) $this->input('fiscal', []))->only(ClienteDatosFiscales::CAMPOS)->map($limpiar)->all();
        if (isset($fiscal['tipo_identificacion'])) {
            $fiscal['tipo_identificacion'] = mb_strtoupper($fiscal['tipo_identificacion']);
        }

        $datos = [
            'nombre' => $limpiar($this->input('nombre')),
            'apellido' => $limpiar($this->input('apellido')),
            'fecha_nacimiento' => $limpiar($this->input('fecha_nacimiento')),
            'observaciones' => is_string($this->input('observaciones')) && trim($this->input('observaciones')) !== '' ? trim($this->input('observaciones')) : null,
            'fiscal' => $fiscal,
        ];
        if (is_array($this->input('contactos'))) {
            $datos['contactos'] = array_values(array_map(fn ($c) => is_array($c) ? [
                'tipo' => $c['tipo'] ?? null,
                'valor' => $limpiar($c['valor'] ?? null),
                'etiqueta' => $limpiar($c['etiqueta'] ?? null),
                'observaciones' => $limpiar($c['observaciones'] ?? null),
                'principal' => filter_var($c['principal'] ?? false, FILTER_VALIDATE_BOOLEAN),
                // Correcciones funcionales: corrección manual del número (casos especiales).
                'numero_manual' => $limpiar($c['numero_manual'] ?? null),
            ] : $c, $this->input('contactos')));
        }
        $this->merge($datos);
    }

    public function rules(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:80'],
            'apellido' => ['required', 'string', 'max:80'],
            // Correcciones funcionales: obligatoria al crear el cliente (después se cambia desde la ficha).
            'categoria' => [$this->isMethod('POST') ? 'required' : 'nullable', Rule::in(array_keys(Cliente::CATEGORIAS))],
            'categoria_motivo' => ['nullable', 'string', 'max:250'],
            'fecha_nacimiento' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before_or_equal:today'],
            'observaciones' => ['nullable', 'string', 'max:5000'],

            'fiscal' => ['array'],
            'fiscal.tipo_identificacion' => ['nullable', Rule::in(array_keys(ClienteDatosFiscales::TIPOS_IDENTIFICACION)), 'required_with:fiscal.numero_identificacion'],
            'fiscal.numero_identificacion' => ['nullable', 'string', 'max:30'],
            'fiscal.razon_social' => ['nullable', 'string', 'max:150'],
            'fiscal.nombre_fiscal' => ['nullable', 'string', 'max:150'],
            'fiscal.domicilio_fiscal' => ['nullable', 'string', 'max:200'],
            'fiscal.localidad' => ['nullable', 'string', 'max:100'],
            'fiscal.provincia' => ['nullable', 'string', 'max:100'],
            'fiscal.codigo_postal' => ['nullable', 'string', 'max:12'],
            'fiscal.pais' => ['nullable', 'string', 'max:60'],
            'fiscal.condicion_iva' => ['nullable', Rule::in(array_keys(ClienteDatosFiscales::CONDICIONES_IVA))],
            'fiscal.email_facturacion' => ['nullable', 'email', 'max:150'],

            'contactos' => ['sometimes', 'array', 'max:20'],
            ...self::reglasContacto('contactos.*.'),
        ];
    }

    /** Reglas de un contacto (también las usa ContactoRequest, sin prefijo). */
    public static function reglasContacto(string $prefijo = ''): array
    {
        return [
            $prefijo.'tipo' => ['required', Rule::in(array_keys(ClienteContacto::TIPOS))],
            // El tipo vive al lado del valor: "contactos.2.valor" → "contactos.2.tipo" (o "valor" → "tipo").
            $prefijo.'valor' => ['required', 'string', 'max:255', function (string $atributo, mixed $valor, Closure $fallar) {
                $tipo = request()->input(preg_replace('/valor$/', 'tipo', $atributo));
                $manual = request()->input(preg_replace('/valor$/', 'numero_manual', $atributo));
                $error = ClienteContacto::errorDeValor(is_string($tipo) ? $tipo : null, $valor, is_string($manual) ? $manual : null);
                if ($error) {
                    $fallar($error);
                }
            }],
            // Corrección manual del número internacional para casos especiales (+ y de 8 a 15 dígitos).
            $prefijo.'numero_manual' => ['nullable', 'string', 'max:25', function (string $atributo, mixed $valor, Closure $fallar) {
                if (filled($valor) && Telefonos::manualValido((string) $valor) === null) {
                    $fallar('La corrección manual tiene que estar en formato internacional, ej.: +54 9 261 635-0112.');
                }
            }],
            $prefijo.'etiqueta' => ['nullable', 'string', 'max:80'],
            $prefijo.'observaciones' => ['nullable', 'string', 'max:1000'],
            $prefijo.'principal' => ['boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'nombre' => 'nombre',
            'apellido' => 'apellido',
            'fecha_nacimiento' => 'fecha de nacimiento',
            'fiscal.tipo_identificacion' => 'tipo de identificación',
            'fiscal.numero_identificacion' => 'número de identificación',
            'fiscal.email_facturacion' => 'correo de facturación',
            'fiscal.condicion_iva' => 'condición frente al IVA',
            'contactos.*.tipo' => 'tipo de contacto',
            'contactos.*.valor' => 'contacto',
        ];
    }

    public function messages(): array
    {
        return [
            'fecha_nacimiento.before_or_equal' => 'La fecha de nacimiento no puede ser futura.',
            'fiscal.tipo_identificacion.required_with' => 'Elegí el tipo de identificación (DNI, CUIT, CUIL u otro).',
        ];
    }

    /** DNI: 7 u 8 dígitos (puntos opcionales). CUIT/CUIL: 11 dígitos (guiones opcionales). */
    public function after(): array
    {
        return [function (Validator $v) {
            $tipo = $this->input('fiscal.tipo_identificacion');
            $numero = $this->input('fiscal.numero_identificacion');
            if ($numero === null || $v->errors()->has('fiscal.*')) {
                return;
            }
            $error = match ($tipo) {
                'DNI' => preg_match('/^\d{1,2}\.?\d{3}\.?\d{3}$/', $numero) ? null : 'El DNI tiene que tener 7 u 8 números (con o sin puntos).',
                'CUIT', 'CUIL' => preg_match('/^\d{2}[-\s]?\d{8}[-\s]?\d$/', $numero) ? null : "El {$tipo} tiene que tener 11 números (ej.: 20-12345678-9).",
                default => null,
            };
            if ($error) {
                $v->errors()->add('fiscal.numero_identificacion', $error);
            }
        }];
    }
}
