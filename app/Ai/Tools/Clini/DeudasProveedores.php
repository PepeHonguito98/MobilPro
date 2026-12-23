<?php

namespace App\Ai\Tools\Clini;

use App\Models\Proveedor;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Lo que se le debe a cada proveedor (y lo vencido), en la moneda de cada uno. */
class DeudasProveedores extends Herramienta
{
    protected function capacidad(): string
    {
        return 'finanzas.ver';
    }

    public function description(): Stringable|string
    {
        return 'Muestra cuánto se le debe a cada proveedor, cuánto está vencido, y el total comprado y pagado, en la moneda de cada proveedor.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'proveedor' => $schema->string()->description('Solo un proveedor (parte del nombre). Vacío = todos los que tienen deuda.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $buscado = trim((string) ($datos['proveedor'] ?? ''));
        $proveedores = Proveedor::query()->when($buscado !== '', fn ($q) => $q->whereRaw('UPPER(nombre) LIKE ?', ['%'.mb_strtoupper($buscado).'%']))
            ->orderBy('nombre')->get(['id', 'nombre', 'moneda']);
        if ($proveedores->isEmpty()) {
            return 'No encontré ese proveedor.';
        }
        $saldos = Tesoreria::saldosProveedores($proveedores->pluck('id')->all());
        $renglones = $proveedores->filter(fn (Proveedor $p) => $buscado !== '' || Dinero::esPositivo($saldos[$p->id]['deuda']))
            ->map(function (Proveedor $p) use ($saldos) {
                $s = $saldos[$p->id];
                $m = $p->moneda ?? 'ARS';

                return "- {$p->nombre}: debemos {$m} {$s['deuda']}".(Dinero::esPositivo($s['vencido']) ? " (vencido {$m} {$s['vencido']})" : '')
                    ." · comprado {$m} {$s['compras']} · pagado {$m} {$s['pagos']}";
            });

        return $renglones->isEmpty() ? 'No se le debe nada a ningún proveedor.' : "Deudas con proveedores:\n".$renglones->implode("\n");
    }
}
