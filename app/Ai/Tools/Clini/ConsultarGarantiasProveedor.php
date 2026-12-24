<?php

namespace App\Ai\Tools\Clini;

use App\Support\Inventario\GarantiasProveedor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Garantías al proveedor (pantalla Faltantes): lo apartado para devolver y las últimas resueltas. */
class ConsultarGarantiasProveedor extends Herramienta
{
    protected function capacidad(): string
    {
        return 'inventario.ver';
    }

    public function description(): Stringable|string
    {
        return 'Muestra las garantías al proveedor: los repuestos apartados para devolver (con su proveedor, la falla y de dónde salieron) '
            .'y las últimas resueltas (lo repuso, nota de crédito o rechazada).';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['proveedor' => $schema->string()->description('Solo las de un proveedor (parte del nombre).')];
    }

    protected function ejecutar(array $datos): string
    {
        $buscar = mb_strtolower(trim((string) ($datos['proveedor'] ?? '')));
        $lista = GarantiasProveedor::paraMostrar();
        $filtrar = fn (array $filas) => array_values(array_filter($filas, fn ($g) => $buscar === '' || str_contains(mb_strtolower($g['proveedor']['nombre'] ?? ''), $buscar)));
        [$abiertas, $resueltas] = [$filtrar($lista['abiertas']), $filtrar($lista['resueltas'])];
        if ($abiertas === [] && $resueltas === []) {
            return 'No hay garantías al proveedor'.($buscar !== '' ? " de «{$buscar}»" : '').'.';
        }
        $fila = fn (array $g) => "- {$g['cantidad']} × {$g['articulo']} · ".($g['proveedor']['nombre'] ?? 'sin proveedor')." · {$g['origen']}"
            .($g['orden'] ? " (orden {$g['orden']['numero']})" : '')." · falla: {$g['motivo']} · desde {$g['fecha']}";
        $lineas = [$abiertas === [] ? 'Nada apartado para devolver.' : 'Para devolver al proveedor ('.count($abiertas).'):'];
        foreach ($abiertas as $g) {
            $lineas[] = $fila($g);
        }
        if ($resueltas !== []) {
            $lineas[] = 'Últimas resueltas:';
            foreach ($resueltas as $g) {
                $lineas[] = $fila($g)." · {$g['estado_texto']} el {$g['resuelta_el']}".($g['resolucion'] ? ": {$g['resolucion']}" : '');
            }
        }

        return implode("\n", $lineas);
    }
}
