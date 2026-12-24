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
        return 'Busca modelos de celular o equipo en el catálogo por marca, modelo o código técnico ("a13", "SM-A135"), o lista los de una '
            .'marca (marca, sin texto). Devuelve el id que piden proponer_orden_nueva y proponer_precios_reparacion.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'buscar' => $schema->string()->description('Marca, modelo o código. Vacío = todos los de la marca.'),
            'marca' => $schema->string()->description('Solo los de esta marca (ej. "Samsung").'),
            'limite' => $schema->integer()->description('Cuántos devolver, hasta 200 (por defecto 20).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $texto = trim((string) ($datos['buscar'] ?? ''));
        $marca = trim((string) ($datos['marca'] ?? ''));
        if ($texto === '' && $marca === '') {
            return 'Decime qué modelo o qué marca buscar.';
        }
        $limite = max(1, min(200, (int) ($datos['limite'] ?? 20) ?: 20));
        $q = Dispositivo::query()->with('marca:id,nombre')
            ->when($texto !== '', fn ($q) => $q->buscar($texto))
            ->when($marca !== '', fn ($q) => $q->whereHas('marca', fn ($m) => $m->whereRaw('LOWER(nombre) = ?', [mb_strtolower($marca)])));
        $total = (clone $q)->count();
        $modelos = $q->orderBy('modelo')->limit($limite)->get();

        return $modelos->isEmpty() ? 'No está en el catálogo. Para una orden se puede escribir marca y modelo como «equipo no catalogado».'
            : "Modelos ({$modelos->count()}".($total > $modelos->count() ? " de {$total}; pedí más con «limite»" : '')."):\n"
                .$modelos->map(fn (Dispositivo $d) => "- id {$d->id}: ".Dispositivo::nombreVisible($d->marca?->nombre, $d->modelo))->implode("\n");
    }
}
