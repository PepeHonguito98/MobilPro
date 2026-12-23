<?php

namespace App\Ai\Tools\Clini;

use App\Models\ArticuloInventario;
use App\Models\Proveedor;
use App\Support\Clini\Propuestas;
use App\Support\Esquema\PedidosImportador;
use App\Support\Inventario\Stock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Propone cargar un pedido a un importador (lo pedido suma «En camino»; no registra deuda). */
class ProponerPedidoImportador extends Proponer
{
    private const MAXIMO = 200;

    protected function capacidad(): string
    {
        return 'compras.registrar';
    }

    public function permitida(): bool
    {
        return parent::permitida() && PedidosImportador::migrada();
    }

    public function description(): Stringable|string
    {
        return 'Propone cargar un pedido hecho a un importador (mercadería que llega en unos días), por ejemplo desde la lista o el PDF del pedido. '
            .'Cada renglón: el id del artículo (buscar_articulos) o, si no está en el inventario, la descripción tal cual; la cantidad; y el costo si figura. '
            .'Copiá solo lo que está escrito. No registra deuda. No cambia nada hasta que la persona confirma.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'proveedor' => $schema->string()->required()->description('Nombre del importador (tiene que existir en Proveedores).'),
            'renglones' => $schema->array()->required()->items($schema->object([
                'articulo_id' => $schema->integer()->description('Id del artículo, si está en el inventario.'),
                'descripcion' => $schema->string()->description('Lo pedido, como está escrito.'),
                'cantidad' => $schema->integer()->min(1)->required(),
                'costo' => $schema->string()->description('Costo unitario, solo si figura, en la moneda del importador.'),
            ])),
            'nota' => $schema->string(),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $nombre = trim((string) ($datos['proveedor'] ?? ''));
        $proveedores = Proveedor::query()->where('activo', true)->whereRaw('UPPER(nombre) LIKE ?', ['%'.mb_strtoupper($nombre).'%'])->limit(5)->get(['id', 'nombre', 'moneda']);
        if ($nombre === '' || $proveedores->count() !== 1) {
            return $proveedores->isEmpty() ? "No encontré el proveedor «{$nombre}». Pedile a la persona que lo cree en Proveedores o que te diga el nombre exacto."
                : 'Hay varios proveedores con ese nombre: '.$proveedores->pluck('nombre')->implode(', ').'. Preguntá cuál.';
        }
        $p = $proveedores->first();
        $items = [];
        $lineas = [];
        foreach (array_slice(is_array($datos['renglones'] ?? null) ? $datos['renglones'] : [], 0, self::MAXIMO) as $r) {
            $cantidad = (int) ($r['cantidad'] ?? 0);
            $articulo = empty($r['articulo_id']) ? null : ArticuloInventario::query()->find((int) $r['articulo_id']);
            $descripcion = trim((string) ($r['descripcion'] ?? ''));
            if ($cantidad < 1 || ($articulo === null && $descripcion === '')) {
                continue;
            }
            $costo = trim((string) ($r['costo'] ?? ''));
            $costo = preg_match('/^\d{1,10}([.,]\d{1,2})?$/', $costo) ? $costo : null;
            $items[] = ['articulo_id' => $articulo?->id, 'descripcion' => $articulo ? null : mb_substr($descripcion, 0, 255), 'cantidad' => $cantidad, 'costo' => $costo];
            $lineas[] = "• {$cantidad} × ".($articulo ? Stock::nombre($articulo)." (id {$articulo->id})" : "«{$descripcion}» (no está en el inventario: se elige o crea al llegar)")
                .($costo !== null ? ' · '.($p->moneda ?? 'ARS')." {$costo} c/u" : '');
        }
        if ($items === []) {
            return 'No hay renglones válidos: cada uno necesita cantidad y un artículo o descripción.';
        }
        Propuestas::crear($this->conversacion, $this->usuario, 'pedido_importador',
            ['proveedor_id' => $p->id, 'items' => $items, 'nota' => mb_substr(trim((string) ($datos['nota'] ?? '')), 0, 2000) ?: null],
            "Cargar un pedido a {$p->nombre} con ".count($items).' renglones (se suma a «En camino», sin deuda):'."\n".implode("\n", $lineas));

        return self::LISTO;
    }
}
