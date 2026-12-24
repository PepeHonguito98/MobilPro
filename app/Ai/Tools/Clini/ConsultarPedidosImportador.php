<?php

namespace App\Ai\Tools\Clini;

use App\Models\PedidoImportador;
use App\Models\PedidoImportadorItem;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\PedidosImportador as Esquema;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Pedidos hechos a importadores: los que esperan llegar (con lo que falta de cada renglón) o el detalle de uno. */
class ConsultarPedidosImportador extends Herramienta
{
    private const PEDIDOS = 20;

    protected function capacidad(): string
    {
        return 'compras.registrar';
    }

    public function description(): Stringable|string
    {
        return 'Consulta los pedidos hechos a importadores: por defecto los que todavía esperan mercadería (enviado o llegó una parte), con '
            .'lo que falta de cada renglón; con «todos», también los recibidos y cancelados; con «pedido» (número), el detalle de uno.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'pedido' => $schema->integer()->description('Número del pedido: su detalle.'),
            'todos' => $schema->boolean()->description('Incluir los recibidos y cancelados.'),
            'proveedor' => $schema->string()->description('Solo los de un importador (parte del nombre).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        if (! Esquema::migrada()) {
            return 'Esta base todavía no tiene pedidos a importadores.';
        }
        $proveedor = trim((string) ($datos['proveedor'] ?? ''));
        $pedidos = PedidoImportador::query()->with(['proveedor:id,nombre', 'items'])
            ->when(is_numeric($datos['pedido'] ?? null), fn ($q) => $q->whereKey((int) $datos['pedido']),
                fn ($q) => $q->when(! ($datos['todos'] ?? false), fn ($q) => $q->whereIn('estado', PedidoImportador::ABIERTOS)))
            ->when($proveedor !== '', fn ($q) => $q->whereHas('proveedor', fn ($p) => $p->whereRaw('UPPER(nombre) LIKE ?', ['%'.mb_strtoupper($proveedor).'%'])))
            ->orderByDesc('id')->limit(self::PEDIDOS)->get();
        if ($pedidos->isEmpty()) {
            return is_numeric($datos['pedido'] ?? null) ? 'No hay un pedido con ese número.' : 'No hay pedidos a importadores esperando mercadería.';
        }
        $costos = $this->usuario->can('inventario.costos');
        $lineas = [];
        foreach ($pedidos as $p) {
            $lineas[] = "Pedido n.º {$p->id} · ".($p->proveedor?->nombre ?? 'importador').' · '.$p->fecha?->format('d/m/Y').' · '.(PedidoImportador::ESTADOS[$p->estado] ?? $p->estado)
                .($p->nota ? " · {$p->nota}" : '').($p->motivo_cancelacion ? " · cancelado: {$p->motivo_cancelacion}" : '');
            foreach ($p->items as $i) {
                /** @var PedidoImportadorItem $i */
                $lineas[] = "- {$i->descripcion}: pedidas {$i->cantidad}, llegaron {$i->recibida}".($i->cancelada ? ", canceladas {$i->cancelada}" : '')
                    .', faltan '.$i->pendiente().($costos && $i->costo !== null ? ' · costo '.Dinero::normalizar((string) $i->getRawOriginal('costo')) : '');
            }
        }

        return implode("\n", $lineas);
    }
}
