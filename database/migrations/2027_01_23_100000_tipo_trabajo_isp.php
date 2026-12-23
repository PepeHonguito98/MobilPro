<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tipo de trabajo «ISP» (decisión del propietario, diciembre de 2026): para contar cuántos hace cada técnico en las
 * estadísticas. Va con el software, después de «Flasheo». Solo se agrega si no existe; las órdenes viejas no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('tipos_trabajo')->whereRaw('UPPER(nombre) = ?', ['ISP'])->exists()) {
            return;
        }
        $flasheo = DB::table('tipos_trabajo')->where('nombre', 'Flasheo')->value('orden');
        DB::table('tipos_trabajo')->insert(['nombre' => 'ISP', 'grupo' => 'software', 'activo' => true, 'orden' => $flasheo !== null ? (int) $flasheo + 5 : 235,
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $id = DB::table('tipos_trabajo')->where('nombre', 'ISP')->value('id');
        if ($id !== null && ! DB::table('orden_tipo_trabajo')->where('tipo_trabajo_id', $id)->exists()) {
            DB::table('tipos_trabajo')->where('id', $id)->delete();
        }
    }
};
