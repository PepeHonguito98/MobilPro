<?php

namespace App\Support\Inventario;

use Illuminate\Support\Facades\DB;

/**
 * Huella de los datos originales del inventario.
 *
 * Sirve para comprobar que una migración no modificó ningún artículo:
 * se calcula antes y después y se comparan. Solo incluye las columnas
 * que existían antes del catálogo de dispositivos.
 */
class IntegridadInventario
{
    public const COLUMNAS = [
        'id', 'marca', 'modelo', 'codigo', 'descripcion',
        'precio_venta', 'stock', 'stock_minimo', 'en_camino', 'activo',
    ];

    /** @return array{total: int, hash: string} */
    public static function huella(): array
    {
        $contexto = hash_init('sha256');
        $total = 0;

        DB::table('articulos_inventario')
            ->select(self::COLUMNAS)
            ->orderBy('id')
            ->chunk(500, function ($filas) use ($contexto, &$total) {
                foreach ($filas as $fila) {
                    hash_update($contexto, json_encode([
                        (int) $fila->id,
                        $fila->marca,
                        $fila->modelo,
                        $fila->codigo,
                        $fila->descripcion,
                        number_format((float) $fila->precio_venta, 2, '.', ''),
                        (int) $fila->stock,
                        (int) $fila->stock_minimo,
                        (int) $fila->en_camino,
                        (bool) $fila->activo,
                    ], JSON_UNESCAPED_UNICODE)."\n");
                    $total++;
                }
            });

        return ['total' => $total, 'hash' => hash_final($contexto)];
    }
}
