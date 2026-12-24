<?php

namespace App\Ai\Tools\Clini;

use App\Models\ArticuloInventario;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Support\Clientes\Dinero;
use App\Support\Ordenes\PreciosReparacion;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Lo que hace falta para diagnosticar y cotizar una orden: equipo, falla, último diagnóstico, trabajos asignados, precio
 * sugerido de la lista de precios, repuestos compatibles del inventario (stock y precio de venta, el que cuenta en la
 * orden) y las cotizaciones que ya tiene. Importes y precios, solo a quien los ve. Patrón, PIN y contraseña nunca.
 */
class DatosParaCotizar extends Herramienta
{
    private const REPUESTOS = 15;

    protected function capacidad(): string
    {
        return 'ordenes.ver';
    }

    public function description(): Stringable|string
    {
        return 'Junta los datos para diagnosticar y cotizar una orden: equipo, falla declarada, último diagnóstico, trabajos asignados, '
            .'precio sugerido de la lista de precios, repuestos compatibles del inventario con su stock y precio de venta, y las '
            .'cotizaciones que ya tiene. Usala antes de proponer_cotizacion.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['orden' => $schema->string()->required()->description('Número de la orden, ej. "OR-F-000123" o "123".')];
    }

    protected function ejecutar(array $datos): string
    {
        $ordenes = OrdenReparacion::query()->buscar((string) ($datos['orden'] ?? ''), 'orden')->limit(3)->get();
        if ($ordenes->count() !== 1) {
            return $ordenes->isEmpty() ? 'No encontré esa orden.' : 'Hay varias órdenes con ese número: '.$ordenes->pluck('numero')->implode(', ').'. Pedí el número completo.';
        }
        /** @var OrdenReparacion $o */
        $o = $ordenes->first()->load(['dispositivo.marca', 'tiposTrabajo:id,nombre', 'diagnosticos', 'cotizaciones.detalles']);
        $importes = DatosEconomicos::verImportes($this->usuario);
        $precios = DatosEconomicos::verPrecios($this->usuario);
        $limpio = fn (?string $v) => str((string) $v)->squish()->limit(300)->toString();

        $lineas = [
            "Orden {$o->numero} · ".(OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado).' · equipo '.$o->nombreEquipoActual()
                .($o->categoria_cliente ? " · cliente {$o->categoria_cliente}" : ''),
            'Falla declarada: '.($limpio($o->falla_declarada) ?: 'sin dato'),
        ];
        if (($d = $o->diagnosticos->first()) !== null) {
            $lineas[] = 'Último diagnóstico: '.$limpio($d->diagnostico)
                .($d->falla_encontrada ? ' · falla encontrada: '.$limpio($d->falla_encontrada) : '')
                .($d->repuestos_necesarios ? ' · repuestos necesarios: '.$limpio($d->repuestos_necesarios) : '');
        } else {
            $lineas[] = 'Sin diagnóstico cargado.';
        }
        $tipos = $o->tiposTrabajo->pluck('id')->map(fn ($id) => (int) $id)->all();
        $lineas[] = 'Trabajos asignados: '.($o->tiposTrabajo->pluck('nombre')->implode(', ') ?: 'ninguno');
        if ($importes) {
            $lista = fn (?array $s) => '$'.$s['total'].' — '
                .collect($s['detalle'])->map(fn ($x) => "{$x['tipo']} \${$x['precio']}".($x['del_modelo'] ? ' (del modelo)' : ''))->implode(', ')
                .($s['sin_precio'] !== [] ? ' · sin precio cargado: '.implode(', ', $s['sin_precio']) : '');
            $total = $o->categoria_cliente !== null ? PreciosReparacion::sugerido($tipos, $o->dispositivo_id, $o->categoria_cliente) : null;
            $mano = $o->categoria_cliente !== null ? PreciosReparacion::manoObra($tipos, $o->dispositivo_id, $o->categoria_cliente) : null;
            $lineas[] = $mano !== null ? 'Mano de obra de lista (solo el trabajo; el repuesto va aparte): '.$lista($mano)
                : 'No hay mano de obra de lista para esos trabajos.';
            $lineas[] = $total !== null ? 'Precio total de lista (repuesto incluido, el que se propone al recibir): '.$lista($total)
                : 'No hay precio total de lista para esos trabajos.';
        }

        $repuestos = $o->dispositivo_id === null ? collect() : ArticuloInventario::query()->where('activo', true)
            ->whereHas('dispositivos', fn ($q) => $q->where('dispositivos.id', $o->dispositivo_id))
            ->orderByDesc('stock')->limit(self::REPUESTOS)->get();
        $lineas[] = $repuestos->isEmpty() ? 'No hay repuestos del inventario marcados como compatibles con este modelo.'
            : "Repuestos compatibles del inventario (cotizarlos no los saca del stock):\n".$repuestos->map(fn (ArticuloInventario $a) => "- id {$a->id}: "
                .trim(($a->categoria ? (ArticuloInventario::CATEGORIA_SINGULAR[$a->categoria] ?? $a->categoria).' ' : '')."{$a->marca} {$a->modelo}")
                ." · stock {$a->stock}"
                .($precios && $a->getRawOriginal('precio_venta') !== null ? ' · precio de venta $'.Dinero::normalizar((string) $a->getRawOriginal('precio_venta')) : ''))->implode("\n");

        $cotizaciones = $o->cotizaciones->where('estado', '!=', 'reemplazada');
        $lineas[] = $cotizaciones->isEmpty() ? 'Todavía no tiene cotizaciones.'
            : "Cotizaciones:\n".$cotizaciones->map(fn (OrdenCotizacion $c) => "- v{$c->version} ".(OrdenCotizacion::ESTADOS[$c->estado] ?? $c->estado)
                .($importes ? ' · total $'.Dinero::normalizar((string) $c->getRawOriginal('total')) : '').' · '
                .$c->detalles->map(fn ($l) => $l->descripcion)->implode('; '))->implode("\n");

        return implode("\n", $lineas);
    }
}
