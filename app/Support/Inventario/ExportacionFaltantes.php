<?php

namespace App\Support\Inventario;

use App\Models\Faltante;
use App\Models\Proveedor;
use App\Support\Clientes\CuentaCorriente;

/**
 * Exportación de los faltantes abiertos («Para pedir» y «Pedido») para imprimir, guardar como PDF o abrir en Excel: el
 * pedido a los proveedores, ordenado por proveedor. Con el mismo filtro de la pantalla (?proveedor= id o «sin»).
 * No lleva precios ni costos.
 */
final class ExportacionFaltantes
{
    /**
     * @return array{columnas: list<array{clave: string, titulo: string, numero: bool}>, filas: list<array<string, string>>, totales: array{renglones: int, unidades: int}, aplicados: list<string>, generado: string}
     */
    public static function armar(string $proveedor): array
    {
        $faltantes = Faltante::query()->with(['proveedor:id,nombre', 'orden:id,numero'])->whereIn('estado', Faltante::ABIERTOS)
            ->when($proveedor === 'sin', fn ($q) => $q->whereNull('proveedor_id'))
            ->when(ctype_digit($proveedor), fn ($q) => $q->where('proveedor_id', (int) $proveedor))
            ->orderBy('id')->get()
            // Por proveedor (los sin proveedor al final) y, dentro de cada uno, en el orden en que se anotaron.
            ->sortBy(fn (Faltante $f) => [$f->proveedor === null ? 1 : 0, mb_strtolower((string) $f->proveedor?->nombre), $f->id])->values();

        $columnas = [
            ['clave' => 'proveedor', 'titulo' => 'Proveedor', 'numero' => false],
            ['clave' => 'cantidad', 'titulo' => 'Cantidad', 'numero' => true],
            ['clave' => 'articulo', 'titulo' => 'Artículo', 'numero' => false],
            ['clave' => 'estado', 'titulo' => 'Estado', 'numero' => false],
            ['clave' => 'orden', 'titulo' => 'Orden', 'numero' => false],
            ['clave' => 'nota', 'titulo' => 'Nota', 'numero' => false],
        ];
        $filas = $faltantes->map(fn (Faltante $f) => [
            'proveedor' => $f->proveedor?->nombre ?? 'Sin proveedor',
            'cantidad' => (string) $f->cantidad,
            'articulo' => $f->descripcion,
            'estado' => Faltante::ESTADOS[$f->estado] ?? $f->estado,
            'orden' => (string) $f->orden?->numero,
            'nota' => (string) $f->nota,
        ])->all();

        $nombre = ctype_digit($proveedor) ? Proveedor::query()->whereKey((int) $proveedor)->value('nombre') : null;

        return [
            'columnas' => $columnas,
            'filas' => $filas,
            'totales' => ['renglones' => count($filas), 'unidades' => (int) $faltantes->sum('cantidad')],
            'aplicados' => [match (true) {
                $proveedor === 'sin' => 'Sin proveedor',
                $nombre !== null => 'Proveedor: '.$nombre,
                default => 'Todos los proveedores',
            }],
            'generado' => now(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
        ];
    }
}
