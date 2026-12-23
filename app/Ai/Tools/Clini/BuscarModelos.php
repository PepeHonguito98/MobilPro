<?php

namespace App\Ai\Tools\Clini;

use App\Models\Dispositivo;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Busca modelos de equipo en el catálogo (para el id de una orden nueva). */
class BuscarModelos extends Herramienta
{
    protected function capacidad(): string
    {
        return 'catalogo.ver';
    }

    public function description(): Stringable|string
    {
        return 'Busca modelos de celular o equipo en el catálogo por marca, modelo o código técnico ("a13", "SM-A135"). Devuelve el id que pide proponer_orden_nueva.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['buscar' => $schema->string()->required()->description('Marca, modelo o código.')];
    }

    protected function ejecutar(array $datos): string
    {
        $texto = trim((string) ($datos['buscar'] ?? ''));
        if ($texto === '') {
            return 'Decime qué modelo buscar.';
        }
        $modelos = Dispositivo::query()->with('marca:id,nombre')->buscar($texto)->orderBy('modelo')->limit(20)->get();

        return $modelos->isEmpty() ? 'No está en el catálogo. Para una orden se puede escribir marca y modelo como «equipo no catalogado».'
            : "Modelos ({$modelos->count()}):\n".$modelos->map(fn (Dispositivo $d) => "- id {$d->id}: ".Dispositivo::nombreVisible($d->marca?->nombre, $d->modelo))->implode("\n");
    }
}
