<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Registra los proveedores ITECNICO y CROWN, que aparecen en los modelos
 * del inventario original. NO los vincula a ningún artículo: eso se hace
 * a mano o con autorización expresa.
 */
return new class extends Migration
{
    private const PROVEEDORES = ['ITECNICO', 'CROWN'];

    public function up(): void
    {
        foreach (self::PROVEEDORES as $nombre) {
            if (! DB::table('proveedores')->where('nombre', $nombre)->exists()) {
                DB::table('proveedores')->insert([
                    'nombre' => $nombre,
                    'activo' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Solo se borran si nadie los usa.
        DB::table('proveedores')
            ->whereIn('nombre', self::PROVEEDORES)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('articulo_proveedor')
                ->whereColumn('articulo_proveedor.proveedor_id', 'proveedores.id'))
            ->delete();
    }
};
