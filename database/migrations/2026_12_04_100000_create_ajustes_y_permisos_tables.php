<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 13.
 * - ajustes: configuración central del sistema (logo, colores). Clave → valor JSON.
 * - usuario_permisos: permisos puntuales por usuario (ver credenciales de equipos,
 *   administrar ajustes). Los usuarios que ya existen reciben ambos: hoy hay un solo
 *   usuario y es quien administra MobilPro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ajustes', function (Blueprint $table) {
            $table->string('clave', 60)->primary();
            $table->json('valor')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('usuario_permisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('permiso', 40); // ver_credenciales | administrar
            $table->foreignId('otorgado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'permiso']);
        });

        $ahora = now();
        foreach (DB::table('users')->pluck('id') as $id) {
            foreach (['ver_credenciales', 'administrar'] as $permiso) {
                DB::table('usuario_permisos')->insert(['user_id' => $id, 'permiso' => $permiso, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('usuario_permisos');
        Schema::dropIfExists('ajustes');
    }
};
