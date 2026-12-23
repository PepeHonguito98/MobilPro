<?php

namespace App\Ai\Tools\Clini;

use App\Models\ArticuloInventario;
use App\Support\Clini\Propuestas;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Propone dejar el stock de un artículo en una cantidad (con Stock::mover al confirmar, como un ajuste manual). */
class ProponerAjusteStock extends Proponer
{
    protected function capacidad(): string
    {
        return 'inventario.editar';
    }

    public function description(): Stringable|string
    {
        return 'Propone cambiar el stock de un artículo del inventario a una cantidad nueva (por ejemplo, después de contarlo). '
            .'Usá primero buscar_articulos para obtener el id. No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'articulo_id' => $schema->integer()->required()->description('Id del artículo (de buscar_articulos).'),
            'stock_nuevo' => $schema->integer()->min(0)->required()->description('Cantidad que debe quedar.'),
            'motivo' => $schema->string()->required()->description('Por qué, ej. "recuento del estante".'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $a = ArticuloInventario::query()->find((int) ($datos['articulo_id'] ?? 0));
        if ($a === null) {
            return 'No existe un artículo con ese id. Buscalo primero con buscar_articulos.';
        }
        $nuevo = (int) ($datos['stock_nuevo'] ?? -1);
        if ($nuevo < 0) {
            return 'El stock nuevo tiene que ser 0 o más.';
        }
        if ($nuevo === (int) $a->stock) {
            return "El artículo ya tiene stock {$nuevo}: no hace falta cambiarlo.";
        }
        $motivo = trim((string) ($datos['motivo'] ?? '')) ?: 'ajuste pedido a Clini';
        $nombre = trim(($a->marcaCatalogo?->nombre ?? $a->marca).' '.$a->modelo.' '.$a->calidad);
        Propuestas::crear($this->conversacion, $this->usuario, 'ajuste_stock',
            ['articulo_id' => $a->id, 'stock_anterior' => (int) $a->stock, 'stock_nuevo' => $nuevo, 'motivo' => mb_substr($motivo, 0, 200)],
            "Cambiar el stock de «{$nombre}» (id {$a->id}) de {$a->stock} a {$nuevo}. Motivo: {$motivo}.");

        return self::LISTO;
    }
}
