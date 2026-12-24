<?php

namespace App\Ai\Tools\Clini;

use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Propuestas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Stringable;

/**
 * Propone una cotización para una orden. Al confirmarla queda en borrador (Cotizaciones::guardarBorrador), como si la
 * persona la hubiera cargado a mano: después se revisa, se envía y se registra la respuesta del cliente desde la ficha.
 * No mueve stock ni genera deuda.
 */
class ProponerCotizacion extends Proponer
{
    protected function capacidad(): string
    {
        return 'cotizaciones.crear';
    }

    public function description(): Stringable|string
    {
        return 'Propone una cotización para una orden: conceptos (mano de obra, repuesto, insumo, servicio u otro) con cantidad y precio '
            .'unitario en pesos. Usá los precios que devolvió datos_para_cotizar (precio sugerido y precio de venta de los repuestos); '
            .'si un precio no lo tenés, preguntalo, no lo inventes. Al confirmarla queda como borrador en la orden. No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'orden' => $schema->string()->required()->description('Número de la orden, ej. "OR-F-000123" o "123".'),
            'lineas' => $schema->array()->required()->items($schema->object([
                'tipo' => $schema->string()->enum(array_keys(OrdenCotizacion::TIPOS_LINEA))->required(),
                'descripcion' => $schema->string()->required()->description('Concepto, hasta 200 caracteres.'),
                'cantidad' => $schema->string()->description('Cantidad, por defecto 1.'),
                'precio_unitario' => $schema->string()->required()->description('Precio unitario en pesos, ej. "45000".'),
            ])),
            'observaciones' => $schema->string()->description('Observaciones para el cliente (opcional).'),
        ];
    }

    /**
     * Las mismas reglas que el formulario de la ficha (OrdenAccionController::cotizacion).
     *
     * @param  array<string, mixed>  $datos
     * @return array{lineas: list<array{tipo: string, descripcion: string, cantidad: string, precio_unitario: string}>, descuento: string, sena: string, fecha: string, vencimiento: null, observaciones: ?string}
     */
    public static function validar(array $datos): array
    {
        $lineas = collect(is_array($datos['lineas'] ?? null) ? $datos['lineas'] : [])->map(fn ($l) => is_array($l) ? [
            'tipo' => $l['tipo'] ?? null,
            'descripcion' => is_string($l['descripcion'] ?? null) ? trim($l['descripcion']) : null,
            'cantidad' => Dinero::desdeEntrada((string) ($l['cantidad'] ?? '1') ?: '1') ?? ($l['cantidad'] ?? null),
            'precio_unitario' => Dinero::desdeEntrada((string) ($l['precio_unitario'] ?? '')) ?? ($l['precio_unitario'] ?? null),
        ] : $l)->values()->all();
        $obs = trim((string) ($datos['observaciones'] ?? ''));

        return Validator::make(['lineas' => $lineas, 'observaciones' => $obs === '' ? null : $obs], [
            'lineas' => ['required', 'array', 'min:1', 'max:50'],
            'lineas.*.tipo' => ['required', Rule::in(array_keys(OrdenCotizacion::TIPOS_LINEA))],
            'lineas.*.descripcion' => ['required', 'string', 'max:200'],
            'lineas.*.cantidad' => ['required', 'regex:/^\d{1,8}\.\d{2}$/', 'not_in:0.00'],
            'lineas.*.precio_unitario' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [], ['lineas.*.precio_unitario' => 'precio unitario', 'lineas.*.descripcion' => 'descripción'])->validate()
            + ['descuento' => '0.00', 'sena' => '0.00', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'), 'vencimiento' => null];
    }

    protected function ejecutar(array $datos): string
    {
        $ordenes = OrdenReparacion::query()->buscar((string) ($datos['orden'] ?? ''), 'orden')->limit(3)->get();
        if ($ordenes->count() !== 1) {
            return $ordenes->isEmpty() ? 'No encontré esa orden.' : 'Hay varias órdenes con ese número: '.$ordenes->pluck('numero')->implode(', ').'. Pedí el número completo.';
        }
        $o = $ordenes->first();
        if (in_array($o->estado, ['entregado', 'cancelado', 'abandonada'], true)) {
            return "La orden {$o->numero} está «".(OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado).'»: no se puede cotizar.';
        }
        if ($o->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->exists()) {
            return "La orden {$o->numero} ya tiene una cotización sin respuesta del cliente: hay que editar esa desde la ficha o registrar la respuesta.";
        }
        $v = self::validar($datos);
        $total = array_reduce($v['lineas'], fn (string $s, array $l) => Dinero::sumar($s, Dinero::multiplicar($l['cantidad'], $l['precio_unitario'])), '0.00');
        Propuestas::crear($this->conversacion, $this->usuario, 'cotizacion', ['orden_id' => $o->id] + $v,
            "Cotización para la orden {$o->numero} ({$o->nombreEquipoActual()}): "
            .collect($v['lineas'])->map(fn ($l) => ($l['cantidad'] !== '1.00' ? rtrim(rtrim($l['cantidad'], '0'), '.').' × ' : '')."{$l['descripcion']} \${$l['precio_unitario']}")->implode('; ')
            .". Total \${$total}. Queda en borrador para revisarla y enviarla.");

        return self::LISTO;
    }
}
