<?php

namespace App\Ai\Tools\Clini;

use App\Models\Faltante;
use App\Models\OrdenCompra;
use App\Models\OrdenCompraItem;
use App\Support\Clientes\Dinero;
use App\Support\Compras\OrdenesCompra;
use App\Support\Esquema\OrdenesCompra as Esquema;
use App\Support\Numerador;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Lista de compras y órdenes de compra (pantalla «Lista de compras»): lo anotado para salir a comprar, las órdenes de
 * compra (en curso, cerradas y anuladas) y el detalle de una. El costo de lo comprado, solo para quien ve costos.
 */
class ConsultarCompras extends Herramienta
{
    private const ORDENES = 20;

    protected function capacidad(): string
    {
        return 'compras.registrar';
    }

    public function description(): Stringable|string
    {
        return 'Consulta la lista de compras (lo anotado para salir a comprar a proveedores locales, con su id, unidades, proveedor y la '
            .'orden que lo pidió) y las órdenes de compra (OC-…): las últimas, o el detalle de una por su número con qué se compró, '
            .'a quién y qué no se consiguió.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ver' => $schema->string()->enum(['lista', 'ordenes'])->description('lista = lo anotado para comprar (por defecto); ordenes = las órdenes de compra.'),
            'numero' => $schema->string()->description('Número de una orden de compra (ej. "OC-000012" o "12"): su detalle.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $numero = trim((string) ($datos['numero'] ?? ''));
        if ($numero !== '' || ($datos['ver'] ?? 'lista') === 'ordenes') {
            if (! Esquema::migrada()) {
                return 'Esta base todavía no tiene órdenes de compra (falta una migración).';
            }

            return $numero !== '' ? $this->detalle($numero) : $this->ordenes();
        }

        $filas = OrdenesCompra::abierta();
        if ($filas->isEmpty()) {
            return 'La lista de compras está vacía.';
        }

        return "Lista de compras ({$filas->count()} renglones):\n".$filas->map(fn (Faltante $f) => "- id {$f->id}: {$f->cantidad} × {$f->descripcion}"
            .' · '.($f->proveedor?->nombre ?? 'sin proveedor')
            .($f->orden ? " · para la orden {$f->orden->numero}" : ' · para el stock')
            .(($pedido = $f->getRelationValue('pedidoItem')?->pedido) ? " · pedido de cliente {$pedido->numero}" : '')
            .($f->nota ? ' · '.str($f->nota)->limit(80) : '')
            .($f->usuario ? " · anotó {$f->usuario->name}" : ''))->implode("\n");
    }

    private function ordenes(): string
    {
        $ordenes = OrdenCompra::query()->with('tomadaPor:id,name')->withCount('items')
            ->orderByRaw("CASE WHEN estado = 'en_curso' THEN 0 ELSE 1 END")->orderByDesc('id')->limit(self::ORDENES)->get();
        if ($ordenes->isEmpty()) {
            return 'Todavía no hay órdenes de compra.';
        }

        return 'Órdenes de compra (en curso primero, después las últimas):'."\n".$ordenes->map(fn (OrdenCompra $oc) => "- {$oc->numero} · "
            .(OrdenCompra::ESTADOS[$oc->estado] ?? $oc->estado).' · '.($oc->tomadaPor?->name ?? '—').' · '.$oc->tomada_at?->format('d/m/Y H:i')
            ." · {$oc->items_count} renglones".($oc->cerrada_at ? ' · cerrada '.$oc->cerrada_at->format('d/m/Y') : ''))->implode("\n");
    }

    private function detalle(string $numero): string
    {
        $digitos = ltrim(preg_replace('/\D/', '', $numero) ?? '', '0');
        $oc = $digitos === '' ? null : OrdenCompra::query()->with(['tomadaPor:id,name', 'items.proveedor:id,nombre', 'items.orden:id,numero'])
            ->where('numero', Numerador::formato(Numerador::COMPRA, (int) $digitos))->first();
        if ($oc === null) {
            return "No encontré la orden de compra «{$numero}».";
        }
        $costos = DatosEconomicos::mostrarCostos($this->usuario);
        $lineas = ["{$oc->numero} · ".(OrdenCompra::ESTADOS[$oc->estado] ?? $oc->estado).' · la tomó '.($oc->tomadaPor?->name ?? '—').' el '.$oc->tomada_at?->format('d/m/Y H:i')
            .($oc->motivo_anulacion ? " · anulada: {$oc->motivo_anulacion}" : '').($oc->observaciones ? " · {$oc->observaciones}" : '')];
        foreach ($oc->items as $i) {
            /** @var OrdenCompraItem $i */
            $lineas[] = "- {$i->cantidad_pedida} × {$i->descripcion}".($i->orden ? " (orden {$i->orden->numero})" : '').' · '.match ($i->resultado) {
                'comprado' => "comprado {$i->cantidad} a ".($i->proveedor?->nombre ?? 'sin proveedor')
                    .($costos && $i->costo_unitario !== null ? ' a '.Dinero::formatear((string) $i->getRawOriginal('costo_unitario')).' c/u' : '')
                    .($i->destino === 'orden' ? ' · para la orden' : ' · al inventario'),
                'no_comprado' => 'no se consiguió',
                default => 'pendiente',
            }.($i->nota ? ' · '.str($i->nota)->limit(80) : '');
        }

        return implode("\n", $lineas);
    }
}
