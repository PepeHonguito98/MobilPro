<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P01 — Experiencia técnica.
 *
 * - orden_checklist_tecnico: comprobaciones opcionales que el técnico agrega a una orden
 *   (texto, hecha o no, quién la agregó y quién la marcó). Nunca impide cerrar la orden.
 *   No reemplaza el checklist de ingreso (orden_checklist) ni el control de calidad.
 * - Falla «Cambio de FPC» en el catálogo de celulares y tablets, si no existe.
 *
 * Solo agrega: no modifica ni borra datos existentes.
 */
return new class extends Migration
{
    private const FALLA = 'Cambio de FPC';

    private const TIPOS_FPC = ['celular', 'tablet'];

    public function up(): void
    {
        Schema::create('orden_checklist_tecnico', function (Blueprint $t) {
            $t->id();
            $t->foreignId('orden_id')->constrained('ordenes_reparacion')->restrictOnDelete();
            $t->string('texto', 160);
            $t->boolean('hecho')->default(false);
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('hecho_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('hecho_at')->nullable();
            $t->timestamps();
            $t->index(['orden_id', 'id']);
        });

        if (! Schema::hasTable('fallas') || ! Schema::hasTable('tipos_equipo')) {
            return;
        }
        $ahora = now();
        foreach (DB::table('tipos_equipo')->whereIn('clave', self::TIPOS_FPC)->get(['id']) as $tipo) {
            $existe = DB::table('fallas')->where('tipo_equipo_id', $tipo->id)->whereRaw('LOWER(nombre) = ?', [mb_strtolower(self::FALLA)])->exists();
            if ($existe) {
                continue;
            }
            $orden = (int) DB::table('fallas')->where('tipo_equipo_id', $tipo->id)->max('orden') + 10;
            DB::table('fallas')->insert(['tipo_equipo_id' => $tipo->id, 'nombre' => self::FALLA, 'activo' => true, 'orden' => $orden,
                'created_at' => $ahora, 'updated_at' => $ahora]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_checklist_tecnico');
        if (Schema::hasTable('fallas')) {
            // Solo se quita si ninguna orden la usa (nunca se borran datos en uso).
            $ids = DB::table('fallas')->where('nombre', self::FALLA)->pluck('id');
            foreach ($ids as $id) {
                if (! Schema::hasTable('orden_fallas') || DB::table('orden_fallas')->where('falla_id', $id)->doesntExist()) {
                    DB::table('fallas')->where('id', $id)->delete();
                }
            }
        }
    }
};
