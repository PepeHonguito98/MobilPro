<?php

namespace App\Http\Requests;

use App\Models\ClienteMovimiento;
use App\Models\MedioPago;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Movimiento manual de cuenta corriente. Acá se valida el formulario; las reglas que
 * dependen del saldo (pago sin deuda, devolución mayor al saldo a favor) las controla
 * CuentaCorriente::registrar() dentro de la transacción.
 */
class MovimientoRequest extends FormRequest
{
    /**
     * Etapa 16A: la ruta exige "cuentas.cobrar" (registrar un pago). Créditos, cargos,
     * devoluciones y ajustes manuales exigen además "cuentas.ajustar" (403 antes de validar).
     */
    public function authorize(): bool
    {
        $usuario = $this->user();

        return $usuario !== null && ($this->input('tipo') === 'pago' || $usuario->can('cuentas.ajustar'));
    }

    protected function prepareForValidation(): void
    {
        $observaciones = $this->input('observaciones');
        $this->merge([
            'importe' => Dinero::desdeEntrada($this->input('importe')) ?? $this->input('importe'),
            'concepto' => is_string($this->input('concepto')) ? trim($this->input('concepto')) : $this->input('concepto'),
            'observaciones' => is_string($observaciones) && trim($observaciones) !== '' ? trim($observaciones) : null,
        ]);
    }

    public function rules(): array
    {
        return [
            'tipo' => ['required', Rule::in(ClienteMovimiento::MANUALES)],
            'importe' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'fecha' => ['required', 'date_format:Y-m-d\TH:i'],
            'concepto' => ['required', 'string', 'min:3', 'max:160'],
            'observaciones' => ['nullable', 'string', 'max:2000', Rule::requiredIf($this->input('tipo') === 'ajuste')],
            'sentido' => ['nullable', Rule::requiredIf($this->input('tipo') === 'ajuste'), Rule::in(['a_favor', 'en_contra'])],
            // Etapa 17A: un pago o una devolución mueven dinero: se indica por qué medio.
            'medio' => ['nullable', Rule::requiredIf(in_array($this->input('tipo'), ['pago', 'devolucion'], true)), Rule::in(MedioPago::claves())],
            // Cuenta elegida (vacío = la por defecto del medio). Que esté activa y sea del medio lo controla Caja::registrar.
            'cuenta_financiera_id' => ['nullable', 'integer'],
        ];
    }

    public function attributes(): array
    {
        return ['importe' => 'importe', 'concepto' => 'concepto', 'observaciones' => 'motivo u observaciones', 'sentido' => 'sentido del ajuste'];
    }

    public function messages(): array
    {
        return [
            'importe.regex' => 'Escribí un importe válido (ej.: 15000 o 15000,50).',
            'observaciones.required' => 'Explicá el motivo del ajuste.',
            'sentido.required' => 'Elegí si el ajuste es a favor o en contra del cliente.',
            'medio.required' => 'Elegí el medio de pago.',
        ];
    }

    /** Importe mayor que cero y fecha no futura (en la hora del negocio). */
    public function after(): array
    {
        return [function (Validator $v) {
            if (! $v->errors()->has('importe') && ! Dinero::esPositivo((string) $this->input('importe'))) {
                $v->errors()->add('importe', 'El importe tiene que ser mayor que cero.');
            }
            if (! $v->errors()->has('fecha')) {
                $fecha = Carbon::createFromFormat('Y-m-d\TH:i', $this->input('fecha'), CuentaCorriente::ZONA);
                if ($fecha->greaterThan(Carbon::now(CuentaCorriente::ZONA)->addMinutes(5))) {
                    $v->errors()->add('fecha', 'La fecha no puede ser futura.');
                } elseif ($fecha->year < 2000) {
                    $v->errors()->add('fecha', 'Revisá la fecha.');
                }
            }
        }];
    }
}
