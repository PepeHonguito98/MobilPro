<?php

namespace App\Ai\Tools\Clini;

use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\ProveedorEquipos;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/**
 * Equipos a la venta (celulares nuevos y usados), como en la pantalla Equipos: modelo, condición, memoria, stock y, con
 * `inventario.precios`, el precio de venta.
 */
class BuscarEquipos extends Herramienta
{
    private const MAXIMO = 40;

    protected function capacidad(): string
    {
        return 'equipos.ver';
    }

    public function description(): Stringable|string
    {
        return 'Busca equipos a la venta (celulares nuevos y usados) por marca o modelo, condición y estado del stock: devuelve el id, el '
            .'modelo, la memoria, la batería de los usados, el stock y el precio. Para repuestos y accesorios, buscar_articulos.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'buscar' => $schema->string()->description('Marca o modelo, ej. "iphone 13" o "samsung". Vacío = todos.'),
            'condicion' => $schema->string()->enum(['', 'nuevo', 'usado']),
            'estado' => $schema->string()->enum(['', 'disponible', 'bajo', 'sin_stock', 'sin_cargar'])->description('Estado del stock. Vacío = todos.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $texto = trim((string) ($datos['buscar'] ?? ''));
        $condicion = (string) ($datos['condicion'] ?? '');
        $q = EquipoVenta::query()->with(['dispositivo.marca:id,nombre', ...(ProveedorEquipos::migrada() ? ['proveedor:id,nombre'] : [])])
            ->when($texto !== '', fn ($q) => $q->whereHas('dispositivo', fn ($d) => $d->buscar($texto)))
            ->when(in_array($condicion, EquipoVenta::CONDICIONES, true), fn ($q) => $q->where('condicion', $condicion))
            ->when(($datos['estado'] ?? '') !== '', fn ($q) => $q->estadoStock((string) $datos['estado']));
        $total = (clone $q)->count();
        $equipos = $q->orderByDesc('stock')->orderBy('id')->limit(self::MAXIMO)->get();
        if ($equipos->isEmpty()) {
            return 'No hay equipos a la venta que coincidan.';
        }
        $precios = DatosEconomicos::verPrecios($this->usuario);

        return "Equipos a la venta ({$equipos->count()}".($total > $equipos->count() ? " de {$total}" : '')."):\n".$equipos->map(fn (EquipoVenta $e) => "- id {$e->id}: "
            .Dispositivo::nombreVisible($e->dispositivo?->marca?->nombre, $e->dispositivo?->modelo ?? 'Equipo')
            .($e->condicion ? " · {$e->condicion}" : '')
            .($e->almacenamiento_gb ? " · {$e->almacenamiento_gb} GB" : '').($e->ram_gb ? " / {$e->ram_gb} GB RAM" : '')
            .($e->bateria_porcentaje ? " · batería {$e->bateria_porcentaje} %" : '')
            .' · stock '.($e->stock ?? 'sin cargar')
            .($precios && $e->precio_venta !== null ? ' · precio '.Dinero::formatear(Dinero::normalizar((string) $e->getRawOriginal('precio_venta'))) : '')
            .($e->requiere_revision ? ' · a revisar' : '')
            .($e->relationLoaded('proveedor') && $e->proveedor ? " · proveedor {$e->proveedor->nombre}" : ''))->implode("\n");
    }
}
