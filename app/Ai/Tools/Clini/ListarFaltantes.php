<?php

namespace App\Ai\Tools\Clini;

use App\Models\Faltante;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Lista de faltantes abiertos (para pedir y pedidos), con su proveedor. */
class ListarFaltantes extends Herramienta
{
    protected function capacidad(): string
    {
        return 'inventario.ver';
    }

    public function description(): Stringable|string
    {
        return 'Lista los faltantes abiertos (lo que hay que pedir o ya se pidió y no llegó), con cantidad, proveedor y orden asociada.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'proveedor' => $schema->string()->description('Solo los de un proveedor (parte del nombre).'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $proveedor = trim((string) ($datos['proveedor'] ?? ''));
        $filas = Faltante::query()->with(['proveedor:id,nombre', 'orden:id,numero'])->whereIn('estado', Faltante::ABIERTOS)
            ->when($proveedor !== '', fn ($q) => $q->whereHas('proveedor', fn ($p) => $p->whereRaw('UPPER(nombre) LIKE ?', ['%'.mb_strtoupper($proveedor).'%'])))
            ->orderBy('id')->limit(80)->get();
        if ($filas->isEmpty()) {
            return 'No hay faltantes abiertos'.($proveedor !== '' ? " de «{$proveedor}»" : '').'.';
        }

        return "Faltantes abiertos ({$filas->count()}):\n".$filas->map(fn (Faltante $f) => "- {$f->descripcion} × {$f->cantidad} · "
            .(Faltante::ESTADOS[$f->estado] ?? $f->estado).' · '.($f->proveedor?->nombre ?? 'sin proveedor')
            .($f->orden ? " · orden {$f->orden->numero}" : '').($f->nota ? ' · '.str($f->nota)->limit(60) : ''))->implode("\n");
    }
}
