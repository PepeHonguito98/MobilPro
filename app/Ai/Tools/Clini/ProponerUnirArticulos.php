<?php

namespace App\Ai\Tools\Clini;

use App\Models\ArticuloInventario;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Propuestas;
use App\Support\Inventario\UnirArticulos;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Propone unir dos artículos repetidos con el servicio de siempre (UnirArticulos). Criterio vigente del propietario:
 * queda el precio más alto. Si algo lo impide, lo dice y no propone nada.
 */
class ProponerUnirArticulos extends Proponer
{
    protected function capacidad(): string
    {
        return 'inventario.editar';
    }

    public function description(): Stringable|string
    {
        return 'Propone unir dos artículos repetidos del inventario: el stock, los proveedores y las compatibilidades de la copia pasan al que queda, '
            .'y queda el precio de venta más alto. Usá buscar_articulos para obtener los ids. No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'queda_id' => $schema->integer()->required()->description('Id del artículo que queda.'),
            'copia_id' => $schema->integer()->required()->description('Id del repetido, que desaparece.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $queda = ArticuloInventario::query()->find((int) ($datos['queda_id'] ?? 0));
        $copia = ArticuloInventario::query()->find((int) ($datos['copia_id'] ?? 0));
        if ($queda === null || $copia === null || $queda->is($copia)) {
            return 'Necesito los ids de dos artículos distintos que existan. Buscalos con buscar_articulos.';
        }
        $precios = array_filter([(string) $queda->getRawOriginal('precio_venta'), (string) $copia->getRawOriginal('precio_venta')], fn ($p) => $p !== '');
        $precio = $precios === [] ? null : array_reduce($precios, fn (?string $max, string $p) => $max === null || Dinero::comparar($p, $max) > 0 ? $p : $max);
        $plan = UnirArticulos::simular($queda, $copia, $precio);
        if ($plan['impedimentos'] !== []) {
            return 'No se pueden unir: '.implode(' ', $plan['impedimentos']);
        }
        $nombre = fn (ArticuloInventario $a) => trim(($a->marcaCatalogo?->nombre ?? $a->marca).' '.$a->modelo.' '.$a->calidad." (id {$a->id}, stock {$a->stock})");
        Propuestas::crear($this->conversacion, $this->usuario, 'unir_articulos', ['queda_id' => $queda->id, 'copia_id' => $copia->id, 'precio' => $precio],
            "Unir «{$nombre($copia)}» dentro de «{$nombre($queda)}». Queda con stock {$plan['stock']}"
            .($precio !== null ? ' y precio $'.number_format((float) $precio, 0, ',', '.') : '').'.'
            .($plan['avisos'] !== [] ? ' Avisos: '.implode(' ', $plan['avisos']) : ''));

        return self::LISTO;
    }
}
