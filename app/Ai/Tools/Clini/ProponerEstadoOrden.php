<?php

namespace App\Ai\Tools\Clini;

use App\Models\OrdenReparacion;
use App\Support\Clini\Propuestas;
use App\Support\Ordenes\FlujoOrden;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Propone pasar una orden a otro estado, con las mismas transiciones y requisitos que los botones de la ficha. */
class ProponerEstadoOrden extends Proponer
{
    protected function capacidad(): string
    {
        return 'ordenes.trabajar';
    }

    public function description(): Stringable|string
    {
        return 'Propone cambiar el estado de una orden (por ejemplo, "En reparación" o "Listo para retirar"). Solo se puede pasar a los estados '
            .'que la ficha permite en ese momento; si falta algo, la herramienta dice qué. La entrega al cliente no se hace desde acá. '
            .'No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'orden' => $schema->string()->required()->description('Número de la orden, ej. "OR-F-000123" o "123".'),
            'estado' => $schema->string()->enum(array_keys(OrdenReparacion::ESTADOS))->required(),
            'observacion' => $schema->string()->description('Motivo u observación (opcional).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $ordenes = OrdenReparacion::query()->buscar((string) ($datos['orden'] ?? ''), 'orden')->limit(3)->get();
        if ($ordenes->count() !== 1) {
            return $ordenes->isEmpty() ? 'No encontré esa orden.' : 'Hay varias órdenes con ese número: '.$ordenes->pluck('numero')->implode(', ').'. Pedí el número completo.';
        }
        $o = $ordenes->first();
        $estado = (string) ($datos['estado'] ?? '');
        $posibles = collect(FlujoOrden::disponibles($o, $this->usuario))->keyBy('estado');
        if (! $posibles->has($estado)) {
            return "La orden {$o->numero} está «".(OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado).'» y no puede pasar a «'
                .(OrdenReparacion::ESTADOS[$estado] ?? $estado).'». Puede pasar a: '.($posibles->pluck('texto')->implode(', ') ?: 'ninguno desde acá').'.';
        }
        if ($posibles[$estado]['bloqueo'] !== null) {
            return "Todavía no se puede: {$posibles[$estado]['bloqueo']}";
        }
        $obs = trim((string) ($datos['observacion'] ?? ''));
        Propuestas::crear($this->conversacion, $this->usuario, 'estado_orden',
            ['orden_id' => $o->id, 'estado_anterior' => $o->estado, 'estado' => $estado, 'observacion' => $obs === '' ? null : mb_substr($obs, 0, 2000)],
            "Pasar la orden {$o->numero} ({$o->nombreEquipoActual()}) de «".OrdenReparacion::ESTADOS[$o->estado].'» a «'.OrdenReparacion::ESTADOS[$estado].'»'
            .($obs !== '' ? ". Observación: {$obs}" : '').'.');

        return self::LISTO;
    }
}
