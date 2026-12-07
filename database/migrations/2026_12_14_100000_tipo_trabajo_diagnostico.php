<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agrega el tipo de trabajo «Diagnóstico» (grupo Generales), independiente de
 * «Mojado / Daño por humedad». Solo inserta si no existe (no duplica ni toca órdenes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('tipos_trabajo')->where('nombre', 'Diagnóstico')->exists()) {
            DB::table('tipos_trabajo')->where('nombre', 'Diagnóstico')->update(['activo' => true, 'grupo' => 'generales']);

            return;
        }
        // Antes de «Otro» (misma posición; a igual orden se ordena por nombre). Sin tocar las demás filas.
        $orden = DB::table('tipos_trabajo')->where('nombre', 'Otro')->value('orden')
            ?? ((int) DB::table('tipos_trabajo')->where('grupo', 'generales')->max('orden') + 1);
        DB::table('tipos_trabajo')->insert(['nombre' => 'Diagnóstico', 'grupo' => 'generales', 'detalle' => null, 'activo' => true,
            'orden' => $orden, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Solo se quita si ninguna orden lo usa.
        $id = DB::table('tipos_trabajo')->where('nombre', 'Diagnóstico')->value('id');
        if ($id && DB::table('orden_tipo_trabajo')->where('tipo_trabajo_id', $id)->doesntExist()) {
            DB::table('tipos_trabajo')->where('id', $id)->delete();
        }
    }
};
