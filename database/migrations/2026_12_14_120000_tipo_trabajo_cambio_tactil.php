<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agrega el tipo de trabajo «Cambio de táctil» (grupo Hardware), junto a «Cambio de módulo» (110)
 * y «Cambio de glass» (115). Distinto de ambos. Solo inserta si no existe (no duplica ni toca órdenes).
 */
return new class extends Migration
{
    public function up(): void
    {
        $existente = DB::table('tipos_trabajo')->whereIn(DB::raw('LOWER(nombre)'), ['cambio de táctil', 'cambio de tactil'])->first();
        if ($existente) {
            DB::table('tipos_trabajo')->where('id', $existente->id)->update(['activo' => true, 'grupo' => 'hardware', 'updated_at' => now()]);

            return;
        }
        // Después de «Cambio de glass» (115) y antes de «Cambio de pin de carga» (120); sin mover las demás filas.
        $glass = DB::table('tipos_trabajo')->where('nombre', 'Cambio de glass')->value('orden');
        $orden = $glass !== null ? (int) $glass + 2 : 117;
        DB::table('tipos_trabajo')->insert(['nombre' => 'Cambio de táctil', 'grupo' => 'hardware', 'detalle' => null, 'activo' => true,
            'orden' => $orden, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Solo se quita si ninguna orden lo usa.
        $id = DB::table('tipos_trabajo')->where('nombre', 'Cambio de táctil')->value('id');
        if ($id && DB::table('orden_tipo_trabajo')->where('tipo_trabajo_id', $id)->doesntExist()) {
            DB::table('tipos_trabajo')->where('id', $id)->delete();
        }
    }
};
